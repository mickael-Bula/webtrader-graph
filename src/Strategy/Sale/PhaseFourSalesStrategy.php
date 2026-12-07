<?php

declare(strict_types=1);

namespace App\Strategy\Sale;

use App\Enum\Phase;

/**
 * Phase 4 : toute la ligne est vendue, complétée au besoin par des parts CORE pour repasser sous la limite d'exposition.
 *
 * Exemple avec une limite de 75 % de 7 500 € (5 625 €), une exposition de 6 600 € et un prix de 24 € :
 * il faut vendre 41 parts pour repasser sous la limite. Si la ligne en détient 39, 2 parts CORE sont vendues en plus.
 */
final class PhaseFourSalesStrategy implements SalesStrategyInterface
{
    public function supports(Phase $phase): bool
    {
        return Phase::FOUR === $phase;
    }

    public function decide(SaleContext $context): SaleDecision
    {
        $missingQuantity = max(0, $this->quantityToSell($context) - $context->quantity);

        return SaleDecision::total($context, min($missingQuantity, $context->coreQuantity));
    }

    /**
     * Nombre minimal de parts à vendre pour que l'exposition soit strictement inférieure à la limite.
     */
    private function quantityToSell(SaleContext $context): int
    {
        $excess = $context->exposureValue - $context->planBase * $context->exposureLimitPercent / 100;
        if ($excess < 0) {
            return 0;
        }

        // L'arrondi évite qu'une imprécision de calcul fasse perdre une part quand l'excès en vaut un nombre entier
        return (int) floor(round($excess / $context->sellPrice, 6)) + 1;
    }
}
