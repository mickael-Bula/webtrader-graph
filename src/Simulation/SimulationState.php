<?php

declare(strict_types=1);

namespace App\Simulation;

use App\Enum\CycleStatus;
use App\Enum\ExecutionSide;
use App\Enum\LineStatus;
use App\Service\PlanValuation;
use App\Strategy\Holding;
use App\Strategy\HoldingCalculator;
use App\Strategy\PhaseResolver;

/**
 * Portefeuille d'une simulation, tenu en mémoire : un seul plan, sans apport ni retrait.
 *
 * Remplace les dépôts et PlanValuator pour le simulateur : les recherches donnent les mêmes lignes, dans le même ordre,
 * que celles du moteur (LineRepository, CycleRepository), et la valorisation suit les mêmes règles. Les cours sont
 * arrondis à 4 décimales et les frais au centime, comme en base.
 */
final class SimulationState
{
    private int $sequence = 0;

    /** @var list<SimulatedCycle> Par ordre de création */
    private array $cycles = [];

    /** @var list<array{side: ExecutionSide, quantity: int, price: float, fees: float, date: \DateTimeImmutable}> */
    private array $trades = [];

    /** Somme des ventes, moins celle des achats et des frais (€) */
    private float $cashFlows = 0.0;

    /** Recalculé après chaque opération seulement */
    private ?Holding $holding = null;

    /**
     * @param float     $initialCapital    Capital de départ (€)
     * @param float     $allocationPercent Part du portefeuille allouée au plan (%)
     * @param list<int> $phaseThresholds   Seuils des phases 2, 3 et 4 (%)
     */
    public function __construct(
        private readonly float $initialCapital,
        private readonly float $allocationPercent,
        private readonly array $phaseThresholds,
        private readonly HoldingCalculator $holdingCalculator,
        private readonly PhaseResolver $phaseResolver,
    ) {
        if ($initialCapital <= 0) {
            throw new \InvalidArgumentException('Le capital de départ doit être supérieur à zéro.');
        }

        if ($allocationPercent <= 0 || $allocationPercent > 100) {
            throw new \InvalidArgumentException('La part allouée au plan doit être comprise entre 0 (exclu) et 100 %.');
        }
    }

    public function openCycle(float $referenceHigh, float $entrypoint): SimulatedCycle
    {
        $cycle = new SimulatedCycle(++$this->sequence, self::price($referenceHigh), self::price($entrypoint));
        $this->cycles[] = $cycle;

        return $cycle;
    }

    /**
     * Ajoute un ordre d'achat en attente au cycle.
     */
    public function addLine(SimulatedCycle $cycle, int $rank, float $underlyingBuyLimit, float $vehicleBuyLimit, int $initialQuantity, bool $isCore): SimulatedLine
    {
        $line = new SimulatedLine(++$this->sequence, $cycle, $rank, self::price($underlyingBuyLimit), self::price($vehicleBuyLimit), $initialQuantity, $isCore);
        $cycle->addLine($line);

        return $line;
    }

    /**
     * Supprime un ordre d'achat en attente. Aucun ordre n'est saisi chez un courtier : il n'y a rien à annuler.
     */
    public function removePendingOrder(SimulatedLine $line): void
    {
        if (LineStatus::WAITING !== $line->status) {
            throw new \LogicException('Seul un ordre en attente peut être retiré.');
        }

        $line->cycle->removeLine($line);
    }

    /**
     * @return list<SimulatedCycle> Par ordre de création
     */
    public function cycles(): array
    {
        return $this->cycles;
    }

    /**
     * Équivalent de CycleRepository::findWaiting().
     */
    public function waitingCycle(): ?SimulatedCycle
    {
        foreach ($this->cycles as $cycle) {
            if (CycleStatus::WAITING === $cycle->status) {
                return $cycle;
            }
        }

        return null;
    }

    /**
     * Équivalent de CycleRepository::wasTriggeredOn().
     */
    public function wasTriggeredOn(\DateTimeImmutable $date): bool
    {
        foreach ($this->cycles as $cycle) {
            if ($cycle->triggeredOn == $date) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ordres d'achat en attente, du seuil le plus haut au plus bas : équivalent de LineRepository::findPendingOrders().
     *
     * @return list<SimulatedLine>
     */
    public function pendingOrders(): array
    {
        $lines = $this->lines(static fn (SimulatedLine $line): bool => LineStatus::WAITING === $line->status);
        usort($lines, static fn (SimulatedLine $a, SimulatedLine $b): int => [$b->underlyingBuyLimit, $a->sequence] <=> [$a->underlyingBuyLimit, $b->sequence]);

        return $lines;
    }

    /**
     * Lignes de trading dont la cible est atteinte, sauf celles achetées le jour même : équivalent de
     * LineRepository::findReachedTargets(). Les plus basses cibles d'abord.
     *
     * @param float $vehicleHigh Plus haut du véhicule pendant la séance
     *
     * @return list<SimulatedLine>
     */
    public function reachedTargets(float $vehicleHigh, \DateTimeImmutable $date): array
    {
        $lines = $this->lines(static fn (SimulatedLine $line): bool => LineStatus::RUNNING === $line->status
            && !$line->isCore
            && null !== $line->vehicleSellTarget
            && $line->vehicleSellTarget <= $vehicleHigh
            && $line->purchaseDate < $date);
        usort($lines, static fn (SimulatedLine $a, SimulatedLine $b): int => [$a->vehicleSellTarget, $b->sequence] <=> [$b->vehicleSellTarget, $a->sequence]);

        return $lines;
    }

    /**
     * Cycles en cours qui n'ont plus rien à acheter ni à vendre : équivalent de CycleRepository::findCompleted().
     *
     * @return list<SimulatedCycle>
     */
    public function completedCycles(): array
    {
        return array_values(array_filter($this->cycles, static function (SimulatedCycle $cycle): bool {
            if (CycleStatus::RUNNING !== $cycle->status) {
                return false;
            }

            foreach ($cycle->lines() as $line) {
                if (LineStatus::WAITING === $line->status || (LineStatus::RUNNING === $line->status && !$line->isCore)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * Lignes CORE détenues, de la plus ancienne à la plus récente : équivalent de LineRepository::findCoreOldestFirst().
     *
     * @return list<SimulatedLine>
     */
    public function coreOldestFirst(): array
    {
        $lines = $this->lines(static fn (SimulatedLine $line): bool => LineStatus::RUNNING === $line->status && $line->isCore);
        usort($lines, static fn (SimulatedLine $a, SimulatedLine $b): int => [$a->purchaseDate, $a->sequence] <=> [$b->purchaseDate, $b->sequence]);

        return $lines;
    }

    /**
     * Achète toute la quantité de l'ordre. La cible de revente et l'étiquette CORE sont fixées par l'appelant.
     */
    public function buy(SimulatedLine $line, float $price, float $fees, \DateTimeImmutable $date): void
    {
        if (LineStatus::WAITING !== $line->status) {
            throw new \LogicException('Seul un ordre en attente peut être acheté.');
        }

        $line->status = LineStatus::RUNNING;
        $line->quantity = $line->initialQuantity;
        $line->buyPrice = self::price($price);
        $line->purchaseDate = $date;
        $this->record(ExecutionSide::BUY, $line->quantity, $price, $fees, $date);
    }

    /**
     * Vend une ligne de trading, comme SaleProcessor : les parts conservées passent dans une nouvelle ligne CORE, qui garde
     * le prix et la date d'achat de la ligne d'origine.
     *
     * @return SimulatedLine|null Ligne CORE créée pour les parts conservées
     */
    public function sellLine(SimulatedLine $line, int $soldQuantity, int $keptQuantity, float $price, float $fees, \DateTimeImmutable $date): ?SimulatedLine
    {
        if (LineStatus::RUNNING !== $line->status || $line->isCore) {
            throw new \LogicException('Seule une ligne de trading détenue peut être vendue.');
        }

        if ($soldQuantity <= 0 || $keptQuantity < 0 || $soldQuantity + $keptQuantity !== $line->quantity) {
            throw new \InvalidArgumentException(sprintf('La ligne détient %d parts : %d vendues et %d conservées est impossible.', $line->quantity, $soldQuantity, $keptQuantity));
        }

        $this->record(ExecutionSide::SELL, $soldQuantity, $price, $fees, $date);

        $coreLine = null;
        if ($keptQuantity > 0) {
            $coreLine = new SimulatedLine(++$this->sequence, $line->cycle, 0, $line->underlyingBuyLimit, $line->vehicleBuyLimit, $keptQuantity, true);
            $coreLine->status = LineStatus::RUNNING;
            $coreLine->quantity = $keptQuantity;
            $coreLine->buyPrice = $line->buyPrice;
            $coreLine->purchaseDate = $line->purchaseDate;
            $line->cycle->addLine($coreLine);
        }

        $line->status = LineStatus::CLOSED;
        $line->quantity = 0;

        return $coreLine;
    }

    /**
     * Vend des parts CORE, des plus anciennes aux plus récentes, comme SaleRecorder::recordCore(). Une ligne vidée est close.
     *
     * @param float $fees Frais de l'ordre, unique pour toutes les lignes
     *
     * @throws \LogicException s'il n'y a pas assez de parts CORE
     */
    public function sellCore(int $quantity, float $price, float $fees, \DateTimeImmutable $date): void
    {
        if (0 === $quantity) {
            return;
        }

        // Les lignes vendues sont connues avant toute modification : un manque de parts ne laisse rien à moitié fait
        $sold = [];
        $remaining = $quantity;
        foreach ($this->coreOldestFirst() as $line) {
            $soldQuantity = min($remaining, $line->quantity);
            $sold[] = [$line, $soldQuantity];
            $remaining -= $soldQuantity;
            if (0 === $remaining) {
                break;
            }
        }
        if ($remaining > 0) {
            throw new \LogicException(sprintf('Il manque %d parts CORE à vendre.', $remaining));
        }

        // Une seule opération : le moteur répartit les frais entre les lignes, ce qui ne change ni la trésorerie ni le PRU
        $this->record(ExecutionSide::SELL, $quantity, $price, $fees, $date);
        foreach ($sold as [$line, $soldQuantity]) {
            $line->quantity -= $soldQuantity;
            if (0 === $line->quantity) {
                $line->status = LineStatus::CLOSED;
            }
        }
    }

    /**
     * Trésorerie (€).
     */
    public function cash(): float
    {
        return $this->initialCapital + $this->cashFlows;
    }

    /**
     * Achats et ventes, par ordre chronologique.
     *
     * @return list<array{side: ExecutionSide, quantity: int, price: float, fees: float, date: \DateTimeImmutable}>
     */
    public function trades(): array
    {
        return $this->trades;
    }

    /**
     * Situation du plan pour un cours du véhicule, calculée comme PlanValuator::valuate().
     *
     * @throws \LogicException si les lignes et les opérations ne donnent pas le même nombre de parts
     */
    public function valuate(float $vehiclePrice): PlanValuation
    {
        if ($vehiclePrice <= 0) {
            throw new \InvalidArgumentException('Le cours du véhicule doit être supérieur à zéro.');
        }

        $quantity = 0;
        $coreQuantity = 0;
        foreach ($this->lines(static fn (SimulatedLine $line): bool => LineStatus::RUNNING === $line->status) as $line) {
            $quantity += $line->quantity;
            $coreQuantity += $line->isCore ? $line->quantity : 0;
        }

        $holding = $this->holding ??= $this->holdingCalculator->calculate($this->trades);
        if ($quantity !== $holding->quantity) {
            throw new \LogicException(sprintf('Les lignes détiennent %d parts, mais les achats et les ventes en donnent %d.', $quantity, $holding->quantity));
        }

        $cash = $this->cash();
        $exposureValue = $quantity * $vehiclePrice;
        $equity = $cash + $exposureValue;
        $base = $equity * $this->allocationPercent / 100;
        $exposurePercent = $this->exposurePercent($exposureValue, $base);

        return new PlanValuation(
            cash: $cash,
            equity: $equity,
            base: $base,
            quantity: $quantity,
            coreQuantity: $coreQuantity,
            pru: $holding->pru,
            exposureValue: $exposureValue,
            coreValue: $coreQuantity * $vehiclePrice,
            exposurePercent: $exposurePercent,
            phase: $this->phaseResolver->resolve($exposurePercent, $this->phaseThresholds),
            realizedPnl: $holding->realizedPnl,
            unrealizedPnl: null === $holding->pru ? 0.0 : $quantity * ($vehiclePrice - $holding->pru),
        );
    }

    private function exposurePercent(float $exposureValue, float $base): float
    {
        if (0.0 === $exposureValue) {
            return 0.0;
        }

        if ($base <= 0) {
            throw new \DomainException('La valeur du portefeuille doit être supérieure à zéro.');
        }

        // Même arrondi que PlanValuator, pour qu'un seuil de phase exactement atteint ne soit pas manqué
        return round($exposureValue / $base * 100, 6);
    }

    private function record(ExecutionSide $side, int $quantity, float $price, float $fees, \DateTimeImmutable $date): void
    {
        $price = self::price($price);
        $fees = round($fees, 2);
        $amount = $quantity * $price;
        $this->cashFlows += (ExecutionSide::BUY === $side ? -$amount : $amount) - $fees;
        $this->trades[] = ['side' => $side, 'quantity' => $quantity, 'price' => $price, 'fees' => $fees, 'date' => $date];
        $this->holding = null;
    }

    /**
     * Lignes de tous les cycles, clos compris (ils peuvent garder des lignes CORE), retenues par le filtre.
     *
     * @param callable(SimulatedLine): bool $filter
     *
     * @return list<SimulatedLine>
     */
    private function lines(callable $filter): array
    {
        $lines = [];
        foreach ($this->cycles as $cycle) {
            foreach ($cycle->lines() as $line) {
                if ($filter($line)) {
                    $lines[] = $line;
                }
            }
        }

        return $lines;
    }

    /**
     * Arrondi à 4 décimales, comme les cours en base.
     */
    private static function price(float $value): float
    {
        return round($value, 4);
    }
}
