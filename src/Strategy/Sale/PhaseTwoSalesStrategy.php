<?php

declare(strict_types=1);

namespace App\Strategy\Sale;

use App\Enum\Phase;

/**
 * Phase 2 : la vente récupère le capital engagé, la plus-value reste investie dans le CORE.
 *
 * Exemple avec 10 parts achetées 20 € et vendues 24 € : 200 / 24 = 8,3, soit 8 parts vendues et 2 conservées.
 */
final class PhaseTwoSalesStrategy implements SalesStrategyInterface
{
    public function supports(Phase $phase): bool
    {
        return Phase::TWO === $phase;
    }

    public function decide(SaleContext $context): SaleDecision
    {
        $engagedCapital = $context->quantity * $context->buyPrice;

        // Au moins une part est vendue, même si le cours a plus que doublé
        $soldQuantity = max(1, (int) round($engagedCapital / $context->sellPrice));

        // La plus-value ne suffit pas à conserver une part entière
        if ($soldQuantity >= $context->quantity) {
            return SaleDecision::total($context);
        }

        return SaleDecision::partial($context, $soldQuantity);
    }
}
