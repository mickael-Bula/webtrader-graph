<?php

declare(strict_types=1);

namespace App\Service\Dashboard;

use App\Entity\Line;
use App\Entity\TradingPlan;
use App\Enum\Phase;
use App\Service\PlanValuation;
use App\Service\PlanValuator;
use App\Strategy\Sale\SaleContext;
use App\Strategy\Sale\SaleDecision;
use App\Strategy\Sale\SalesStrategySelector;

/**
 * Prévoit les parts à revendre quand une ligne atteindra sa cible, avec les règles de vente du moteur.
 *
 * Chaque ligne est traitée séparément, dans la situation actuelle du plan : les ventes des autres lignes ne sont pas anticipées.
 */
final readonly class SaleForecaster
{
    public function __construct(
        private PlanValuator $planValuator,
        private SalesStrategySelector $salesStrategySelector,
    ) {
    }

    /**
     * @param float              $buyPrice     Prix d'achat d'une part (€)
     * @param float              $close        Dernier cours du véhicule (€)
     * @param Phase              $currentPhase Phase du plan à ce cours
     * @param \DateTimeImmutable $date         Date de valorisation du plan
     *
     * @return ExpectedSale|null null pour une ligne sans cible, comme les lignes CORE
     */
    public function forecast(TradingPlan $plan, Line $line, float $buyPrice, float $close, Phase $currentPhase, \DateTimeImmutable $date): ?ExpectedSale
    {
        $target = $line->getVehicleSellTarget();
        if ($line->isCore() || null === $target) {
            return null;
        }

        // Une cible déjà dépassée (ligne conservée en phase 1) se vendrait au cours du marché, pas à la cible
        $price = max((float) $target, $close);
        $valuation = $this->planValuator->valuate($plan, $price, $date);

        return new ExpectedSale(
            $this->decide($currentPhase, $plan, $line, $buyPrice, $price, $valuation),
            $valuation->phase,
            $this->decide($valuation->phase, $plan, $line, $buyPrice, $price, $valuation),
        );
    }

    private function decide(Phase $phase, TradingPlan $plan, Line $line, float $buyPrice, float $price, PlanValuation $valuation): SaleDecision
    {
        return $this->salesStrategySelector->select($phase)->decide(new SaleContext(
            phase: $phase,
            quantity: $line->getQuantity(),
            buyPrice: $buyPrice,
            sellPrice: $price,
            coreQuantity: $valuation->coreQuantity,
            exposureValue: $valuation->exposureValue,
            planBase: $valuation->base,
            exposureLimitPercent: $plan->getPhaseThresholds()[2],
        ));
    }
}
