<?php

declare(strict_types=1);

namespace App\Service\Dashboard;

use App\Entity\Line;
use App\Entity\LogEntry;
use App\Entity\TradingPlan;
use App\Enum\BrokerOrderState;
use App\Enum\Phase;
use App\MarketData\MarketDay;
use App\Service\Performance\PeriodPerformance;
use App\Service\PlanValuation;

/**
 * Situation d'un plan à la dernière séance, telle qu'affichée par le dashboard.
 */
final readonly class Dashboard
{
    /**
     * @param list<HeldLine>          $tradingLines      Lignes de trading détenues, des plus récentes aux plus anciennes
     * @param list<Line>              $pendingOrders     Ordres d'achat en attente, du seuil le plus haut au plus bas
     * @param list<LogEntry>          $journal           Entrées des dernières séances journalisées, des plus récentes aux plus anciennes
     * @param list<BrokerOrder>       $brokerOrders      Ordres à annuler chez le courtier, puis ordres en attente, avec leur état
     * @param \DateTimeImmutable|null $defaultExpiry     Date de validité proposée pour un ordre saisi aujourd'hui
     * @param float                   $orderFees         Frais de courtage estimés des ordres qui bloquent des espèces (€)
     * @param PeriodPerformance|null  $periodPerformance Portefeuille face à l'indice ; null si l'historique ne permet pas la comparaison
     */
    public function __construct(
        public TradingPlan $plan,
        public MarketDay $marketDay,
        public PlanValuation $valuation,
        public CoreSummary $core,
        public array $tradingLines,
        public array $pendingOrders,
        public array $journal = [],
        public array $brokerOrders = [],
        public ?\DateTimeImmutable $defaultExpiry = null,
        public float $orderFees = 0.0,
        public ?PeriodPerformance $periodPerformance = null,
    ) {
    }

    public function heldLineCount(): int
    {
        return \count($this->core->lines) + \count($this->tradingLines);
    }

    /**
     * Nombre d'ordres qui demandent une action chez le courtier.
     */
    public function brokerActionCount(): int
    {
        return \count(array_filter($this->brokerOrders, static fn (BrokerOrder $order): bool => $order->state->requiresAction()));
    }

    /**
     * Indique si au moins un ordre est à saisir, à modifier, à renouveler ou expiré.
     */
    public function hasOrdersToPlace(): bool
    {
        foreach ($this->brokerOrders as $order) {
            if ($order->state->isSettledByPlacement()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Niveaux de la stratégie à tracer sur les graphiques.
     */
    public function chartLevels(): ChartLevels
    {
        return new ChartLevels($this);
    }

    /**
     * Stratégie active, pour la card du dashboard.
     */
    public function activeStrategy(): ActiveStrategy
    {
        return new ActiveStrategy($this);
    }

    /**
     * Valeur des titres détenus, tous plans confondus (€).
     */
    public function securitiesValue(): float
    {
        return $this->valuation->equity - $this->valuation->cash;
    }

    /**
     * Montant bloqué par les ordres d'achat en attente (€), hors frais.
     */
    public function pendingOrdersAmount(): float
    {
        return array_sum(array_map(
            static fn (Line $order): float => $order->getInitialQuantity() * (float) $order->getVehicleBuyLimit(),
            $this->pendingOrders,
        ));
    }

    /**
     * Ordres retirés par la stratégie ou l'utilisateur, encore valables chez le courtier faute d'y avoir été annulés.
     *
     * @return list<Line>
     */
    public function ordersToCancel(): array
    {
        return array_values(array_map(
            static fn (BrokerOrder $order): Line => $order->line,
            array_filter($this->brokerOrders, static fn (BrokerOrder $order): bool => BrokerOrderState::TO_CANCEL === $order->state),
        ));
    }

    /**
     * Montant que le courtier bloque encore pour les ordres à annuler (€), aux valeurs saisies chez lui, hors frais.
     */
    public function ordersToCancelAmount(): float
    {
        return array_sum(array_map(
            static fn (Line $order): float => (int) $order->getPlacedQuantity() * (float) $order->getPlacedVehicleLimit(),
            $this->ordersToCancel(),
        ));
    }

    /**
     * Montant bloqué chez le courtier (€), frais estimés compris : ordres en attente, et ordres à annuler tant que leur
     * annulation n'est pas confirmée.
     */
    public function blockedAmount(): float
    {
        return $this->pendingOrdersAmount() + $this->ordersToCancelAmount() + $this->orderFees;
    }

    /**
     * Espèces non bloquées par un ordre (€), comme le « disponible » d'un courtier.
     */
    public function availableCash(): float
    {
        return $this->valuation->cash - $this->blockedAmount();
    }

    /**
     * Seuils d'exposition qui séparent les phases (%).
     *
     * @return list<int>
     */
    public function phaseThresholds(): array
    {
        return $this->plan->getPhaseThresholds();
    }

    /**
     * Seuil d'exposition de la phase suivante (%), ou null en dernière phase.
     */
    public function nextThreshold(): ?int
    {
        return Phase::FOUR === $this->valuation->phase ? null : $this->phaseThresholds()[$this->valuation->phase->value - 1];
    }

    /**
     * Exposition supplémentaire qui ferait passer le plan à la phase suivante (€), ou null en dernière phase.
     */
    public function exposureToNextPhase(): ?float
    {
        $threshold = $this->nextThreshold();

        return null === $threshold ? null : max(0.0, $this->amountAt($threshold) - $this->valuation->exposureValue);
    }

    /**
     * Exposition au-delà du dernier seuil (€), que les ventes de la phase 4 cherchent à alléger ; null avant cette phase.
     */
    public function exposureAboveLastThreshold(): ?float
    {
        if (Phase::FOUR !== $this->valuation->phase) {
            return null;
        }
        $thresholds = $this->phaseThresholds();

        return $this->valuation->exposureValue - $this->amountAt($thresholds[\count($thresholds) - 1]);
    }

    /**
     * Part de la base du plan occupée par le CORE (%).
     */
    public function corePercent(): float
    {
        return $this->valuation->base > 0 ? $this->valuation->coreValue / $this->valuation->base * 100 : 0.0;
    }

    public function coreTargetPercent(): float
    {
        return (float) $this->plan->getCoreTargetPercent();
    }

    /**
     * Indique si les prochains achats iront au CORE.
     */
    public function isCoreBelowTarget(): bool
    {
        return $this->valuation->isCoreBelow($this->coreTargetPercent());
    }

    /**
     * Plus-value latente rapportée au coût des parts détenues, au PRU du plan (%).
     */
    public function unrealizedPnlPercent(): ?float
    {
        $cost = $this->valuation->quantity * ($this->valuation->pru ?? 0.0);

        return $cost > 0 ? $this->valuation->unrealizedPnl / $cost * 100 : null;
    }

    private function amountAt(int $thresholdPercent): float
    {
        return $this->valuation->base * $thresholdPercent / 100;
    }
}
