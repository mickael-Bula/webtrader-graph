<?php

declare(strict_types=1);

namespace App\Tests\Unit\Strategy\Sale;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class SaleContextTest extends TestCase
{
    #[TestWith([0, 20.0, 24.0, 100], 'ligne sans part')]
    #[TestWith([39, 0.0, 24.0, 100], 'prix d\'achat nul')]
    #[TestWith([39, 20.0, 0.0, 100], 'prix de vente nul')]
    #[TestWith([39, 20.0, 24.0, -1], 'CORE négatif')]
    public function testRefuseUneValeurInvalide(int $quantity, float $buyPrice, float $sellPrice, int $coreQuantity): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SaleContextFactory::create(quantity: $quantity, buyPrice: $buyPrice, sellPrice: $sellPrice, coreQuantity: $coreQuantity);
    }
}
