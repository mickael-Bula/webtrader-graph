<?php

declare(strict_types=1);

namespace App\Tests\Unit\Strategy\Sale;

use App\Enum\Phase;
use App\Strategy\Sale\SaleContext;

/**
 * Crée une situation de vente, par défaut une ligne de 39 parts achetées 20 € et vendues 24 €.
 */
final class SaleContextFactory
{
    public static function create(
        Phase $phase = Phase::THREE,
        int $quantity = 39,
        float $buyPrice = 20,
        float $sellPrice = 24,
        int $coreQuantity = 100,
        float $exposureValue = 4500,
        float $planBase = 7500,
        float $exposureLimitPercent = 75,
    ): SaleContext {
        return new SaleContext($phase, $quantity, $buyPrice, $sellPrice, $coreQuantity, $exposureValue, $planBase, $exposureLimitPercent);
    }
}
