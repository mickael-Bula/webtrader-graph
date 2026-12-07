<?php

declare(strict_types=1);

namespace App\Tests\Unit\Strategy;

use App\Strategy\SellTargetCalculator;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class SellTargetCalculatorTest extends TestCase
{
    #[TestWith([20.0, 10.0, 2.0, 24.0], 'levier 2 : +20 %')]
    #[TestWith([20.0, 10.0, 1.0, 22.0], 'sans levier : +10 %')]
    #[TestWith([20.0, 7.5, 2.0, 23.0], 'objectif de 7,5 % : +15 %')]
    #[TestWith([45.655, 10.0, 2.0, 54.79], 'arrondi à 2 décimales')]
    public function testCalculeLaCibleDeRevente(float $buyPrice, float $targetPercent, float $leverage, float $expected): void
    {
        self::assertSame($expected, (new SellTargetCalculator())->calculate($buyPrice, $targetPercent, $leverage));
    }

    #[TestWith([0.0, 10.0, 2.0], 'prix')]
    #[TestWith([20.0, 0.0, 2.0], 'objectif')]
    #[TestWith([20.0, 10.0, 0.0], 'levier')]
    public function testRefuseUneValeurNulle(float $buyPrice, float $targetPercent, float $leverage): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new SellTargetCalculator())->calculate($buyPrice, $targetPercent, $leverage);
    }
}
