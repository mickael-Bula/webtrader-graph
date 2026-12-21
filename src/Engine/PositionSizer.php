<?php

declare(strict_types=1);

namespace App\Engine;

use App\Entity\TradingPlan;
use App\Enum\PositionSizing;
use App\MarketData\MarketDay;
use App\Service\PlanValuator;

/**
 * Calcule le montant d'une ligne d'achat : montant fixe du plan, ou pourcentage de la part du portefeuille allouée au plan.
 */
final readonly class PositionSizer
{
    public function __construct(
        private PlanValuator $planValuator,
    ) {
    }

    /**
     * En mode pourcentage, le portefeuille est valorisé à la clôture de la séance : tout est relu en base, appeler flush()
     * avant pour tenir compte des dernières opérations.
     *
     * @return float Montant d'une ligne (€), arrondi au centime
     *
     * @throws \DomainException si la valorisation du plan est impossible
     */
    public function amount(TradingPlan $plan, MarketDay $marketDay): float
    {
        if (PositionSizing::FIXED === $plan->getPositionSizing()) {
            $positionSize = $plan->getPositionSize() ?? throw new \LogicException('Le plan doit avoir un montant de ligne en mode fixe.');

            return (float) $positionSize;
        }

        $base = $this->planValuator
            ->valuate($plan, (float) $marketDay->vehicle->close, $marketDay->date)
            ->base;

        return round($base * (float) $plan->getPositionSizePercent() / 100, 2);
    }
}
