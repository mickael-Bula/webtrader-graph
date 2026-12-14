<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Portfolio;
use App\Entity\TradingPlan;
use App\Repository\CashMovementRepository;
use App\Repository\ExecutionRepository;
use App\Repository\LineRepository;
use App\Repository\QuoteRepository;
use App\Strategy\Holding;
use App\Strategy\HoldingCalculator;
use App\Strategy\PhaseResolver;

/**
 * Calcule la trésorerie, le PRU, l'exposition et la phase d'un plan.
 *
 * Tout est relu en base : appeler flush() avant, pour tenir compte des dernières opérations.
 */
final readonly class PlanValuator
{
    public function __construct(
        private ExecutionRepository $executionRepository,
        private LineRepository $lineRepository,
        private CashMovementRepository $cashMovementRepository,
        private QuoteRepository $quoteRepository,
        private HoldingCalculator $holdingCalculator,
        private PhaseResolver $phaseResolver,
    ) {
    }

    /**
     * @param float              $vehiclePrice Cours auquel valoriser les parts du plan
     * @param \DateTimeImmutable $date         Séance concernée : les autres plans sont valorisés à leur dernière clôture connue,
     *                                         et les apports et retraits ultérieurs sont ignorés
     *
     * @throws \DomainException si les données ne permettent pas le calcul
     */
    public function valuate(TradingPlan $plan, float $vehiclePrice, \DateTimeImmutable $date): PlanValuation
    {
        $this->denyInvalidPrice($vehiclePrice);

        $held = $this->lineRepository->countHeldShares($plan);
        $quantity = $held['trading'] + $held['core'];
        $holding = $this->holdingCalculator->calculate($this->executionRepository->findTrades($plan));
        if ($quantity !== $holding->quantity) {
            throw new \DomainException(sprintf('Les lignes du plan détiennent %d parts, mais ses achats et ses ventes en donnent %d.', $quantity, $holding->quantity));
        }

        return $this->build($plan, $vehiclePrice, $date, $held['core'], $holding, $this->cash($this->portfolio($plan), $date), false);
    }

    /**
     * Situation du plan telle qu'elle était à une date, avant une opération de ce jour : seules les opérations jusqu'à
     * cette date comptent, pour les parts, le PRU et les espèces. À utiliser pour une opération antidatée ; sans
     * opération postérieure, le résultat est celui de valuate().
     *
     * Les parts CORE se déduisent des lignes, un reliquat de phase 2 prenant la date d'achat de sa ligne d'origine.
     *
     * @throws \DomainException si les données ne permettent pas le calcul
     */
    public function valuateAt(TradingPlan $plan, float $vehiclePrice, \DateTimeImmutable $date): PlanValuation
    {
        $this->denyInvalidPrice($vehiclePrice);

        $holding = $this->holdingCalculator->calculate($this->executionRepository->findTrades($plan, $date));
        $core = min($holding->quantity, $this->lineRepository->countCoreSharesAt($plan, $date));

        return $this->build($plan, $vehiclePrice, $date, $core, $holding, $this->cashAt($this->portfolio($plan), $date), true);
    }

    /**
     * Valeur totale du portefeuille à la clôture d'une séance : espèces et parts de tous les plans, chacun valorisé à sa
     * dernière clôture connue à cette date. Seules les opérations jusqu'à la date incluse comptent.
     *
     * @throws \DomainException si un plan détient des parts d'un véhicule sans cotation à cette date
     */
    public function equityAt(Portfolio $portfolio, \DateTimeImmutable $date): float
    {
        $equity = $this->cashAt($portfolio, $date);
        foreach ($portfolio->getTradingPlans() as $plan) {
            $equity += $this->sharesValueAt($plan, $date);
        }

        return $equity;
    }

    private function build(TradingPlan $plan, float $vehiclePrice, \DateTimeImmutable $date, int $coreQuantity, Holding $holding, float $cash, bool $isHistorical): PlanValuation
    {
        $quantity = $holding->quantity;
        $exposureValue = $quantity * $vehiclePrice;
        $equity = $cash + $exposureValue + $this->otherPlansValue($this->portfolio($plan), $plan, $date, $isHistorical);
        $base = $equity * (float) $plan->getAllocationPercent() / 100;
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
            phase: $this->phaseResolver->resolve($exposurePercent, $plan->getPhaseThresholds()),
            realizedPnl: $holding->realizedPnl,
            unrealizedPnl: null === $holding->pru ? 0.0 : $quantity * ($vehiclePrice - $holding->pru),
        );
    }

    private function denyInvalidPrice(float $vehiclePrice): void
    {
        if ($vehiclePrice <= 0) {
            throw new \InvalidArgumentException('Le cours du véhicule doit être supérieur à zéro.');
        }
    }

    private function portfolio(TradingPlan $plan): Portfolio
    {
        return $plan->getPortfolio() ?? throw new \LogicException('Le plan doit avoir un portefeuille.');
    }

    /**
     * Espèces du portefeuille (€) : capital initial, apports et retraits jusqu'à la date, et toutes les exécutions.
     */
    public function cash(Portfolio $portfolio, \DateTimeImmutable $date): float
    {
        return (float) $portfolio->getInitialCapital()
            + $this->cashMovementRepository->sumUntil($portfolio, $date)
            + $this->executionRepository->sumCashFlows($portfolio);
    }

    /**
     * Espèces du portefeuille (€) à une date : capital initial, apports et retraits, achats et ventes, tous jusqu'à cette date incluse.
     */
    private function cashAt(Portfolio $portfolio, \DateTimeImmutable $date): float
    {
        return (float) $portfolio->getInitialCapital()
            + $this->cashMovementRepository->sumUntil($portfolio, $date)
            + $this->executionRepository->sumCashFlows($portfolio, $date);
    }

    private function otherPlansValue(Portfolio $portfolio, TradingPlan $valuatedPlan, \DateTimeImmutable $date, bool $isHistorical): float
    {
        $value = 0.0;
        foreach ($portfolio->getTradingPlans() as $plan) {
            if ($plan !== $valuatedPlan) {
                $value += $isHistorical
                    ? $this->sharesValueAt($plan, $date)
                    : $this->sharesValue($plan, array_sum($this->lineRepository->countHeldShares($plan)), $date);
            }
        }

        return $value;
    }

    private function sharesValueAt(TradingPlan $plan, \DateTimeImmutable $date): float
    {
        return $this->sharesValue($plan, $this->holdingCalculator->calculate($this->executionRepository->findTrades($plan, $date))->quantity, $date);
    }

    private function sharesValue(TradingPlan $plan, int $quantity, \DateTimeImmutable $date): float
    {
        $vehicle = $plan->getVehicle();
        if (null === $vehicle || 0 === $quantity) {
            return 0.0;
        }

        $close = $this->quoteRepository->findLastClose($vehicle, $date)
            ?? throw new \DomainException(sprintf('Aucune cotation de %s au %s.', $vehicle->getSymbol(), $date->format('d/m/Y')));

        return $quantity * $close;
    }

    private function exposurePercent(float $exposureValue, float $base): float
    {
        if (0.0 === $exposureValue) {
            return 0.0;
        }

        if ($base <= 0) {
            throw new \DomainException('La valeur du portefeuille doit être supérieure à zéro.');
        }

        // L'arrondi évite qu'une imprécision de calcul fasse manquer un seuil de phase exactement atteint
        return round($exposureValue / $base * 100, 6);
    }
}
