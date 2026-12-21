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
        $sizing = $plan->getPositionSizing();
        if (PositionSizing::PERCENT === $sizing) {
            return $this->amountFor($plan, $marketDay, $sizing, (float) $plan->getPositionSizePercent());
        }

        $positionSize = $plan->getPositionSize() ?? throw new \LogicException('Le plan doit avoir un montant de ligne en mode fixe.');

        return $this->amountFor($plan, $marketDay, $sizing, (float) $positionSize);
    }

    /**
     * Montant qu'aurait une ligne avec une autre taille, sans modifier le plan : sert à contrôler une nouvelle taille.
     *
     * @param float $size Montant (€) en mode fixe, pourcentage en mode pourcentage
     *
     * @throws \DomainException si la valorisation du plan est impossible
     */
    public function amountFor(TradingPlan $plan, MarketDay $marketDay, PositionSizing $sizing, float $size): float
    {
        if (PositionSizing::FIXED === $sizing) {
            return $size;
        }

        $base = $this->planValuator
            ->valuate($plan, (float) $marketDay->vehicle->close, $marketDay->date)
            ->base;

        return round($base * $size / 100, 2);
    }
}
