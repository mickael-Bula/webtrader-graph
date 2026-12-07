<?php

declare(strict_types=1);

namespace App\Tests\Unit\Strategy;

use App\Strategy\QuantityCalculator;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class QuantityCalculatorTest extends TestCase
{
    #[TestWith([750.0, 25.0, 30], 'montant exact')]
    #[TestWith([750.0, 19.36, 39], 'arrondi au-dessus : 38,7')]
    #[TestWith([750.0, 40.31, 19], 'arrondi au-dessus : 18,6')]
    #[TestWith([750.0, 45.81, 16], 'arrondi au-dessous : 16,4')]
    #[TestWith([45.81, 45.81, 1], 'une seule part')]
    #[TestWith([20.0, 45.81, 0], 'montant insuffisant')]
    public function testCalculeLeNombreDeParts(float $positionSize, float $vehicleLimit, int $expected): void
    {
        self::assertSame($expected, (new QuantityCalculator())->calculate($positionSize, $vehicleLimit));
    }

    #[TestWith([0.0, 20.0], 'montant')]
    #[TestWith([750.0, 0.0], 'limite')]
    public function testRefuseUneValeurNulle(float $positionSize, float $vehicleLimit): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new QuantityCalculator())->calculate($positionSize, $vehicleLimit);
    }
}
