<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Portfolio;
use App\Entity\TradingPlan;
use App\Repository\CashMovementRepository;
use App\Repository\ExecutionRepository;
use App\Repository\LineRepository;
use App\Repository\QuoteRepository;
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
        if ($vehiclePrice <= 0) {
            throw new \InvalidArgumentException('Le cours du véhicule doit être supérieur à zéro.');
        }

        $portfolio = $plan->getPortfolio() ?? throw new \LogicException('Le plan doit avoir un portefeuille.');

        $held = $this->lineRepository->countHeldShares($plan);
        $quantity = $held['trading'] + $held['core'];
        $holding = $this->holdingCalculator->calculate($this->executionRepository->findTrades($plan));
        if ($quantity !== $holding->quantity) {
            throw new \DomainException(sprintf('Les lignes du plan détiennent %d parts, mais ses achats et ses ventes en donnent %d.', $quantity, $holding->quantity));
        }

        $cash = $this->cash($portfolio, $date);
        $exposureValue = $quantity * $vehiclePrice;
        $equity = $cash + $exposureValue + $this->otherPlansValue($portfolio, $plan, $date);
        $base = $equity * (float) $plan->getAllocationPercent() / 100;
        $exposurePercent = $this->exposurePercent($exposureValue, $base);

        return new PlanValuation(
            cash: $cash,
            equity: $equity,
            base: $base,
            quantity: $quantity,
            coreQuantity: $held['core'],
            pru: $holding->pru,
            exposureValue: $exposureValue,
            coreValue: $held['core'] * $vehiclePrice,
            exposurePercent: $exposurePercent,
            phase: $this->phaseResolver->resolve($exposurePercent, $plan->getPhaseThresholds()),
            realizedPnl: $holding->realizedPnl,
            unrealizedPnl: null === $holding->pru ? 0.0 : $quantity * ($vehiclePrice - $holding->pru),
        );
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

    private function otherPlansValue(Portfolio $portfolio, TradingPlan $valuatedPlan, \DateTimeImmutable $date): float
    {
        $value = 0.0;
        foreach ($portfolio->getTradingPlans() as $plan) {
            $vehicle = $plan->getVehicle();
            if ($plan === $valuatedPlan || null === $vehicle) {
                continue;
            }

            $quantity = array_sum($this->lineRepository->countHeldShares($plan));
            if (0 === $quantity) {
                continue;
            }

            $close = $this->quoteRepository->findLastClose($vehicle, $date)
                ?? throw new \DomainException(sprintf('Aucune cotation de %s au %s.', $vehicle->getSymbol(), $date->format('d/m/Y')));
            $value += $quantity * $close;
        }

        return $value;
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
