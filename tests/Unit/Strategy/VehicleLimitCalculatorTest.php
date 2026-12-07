<?php

declare(strict_types=1);

namespace App\Tests\Unit\Strategy;

use App\Strategy\VehicleLimitCalculator;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class VehicleLimitCalculatorTest extends TestCase
{
    #[TestWith([7520.0, 8000.0, 22.0, 2.0, 19.36], 'seuil à -6 %, levier 2 : -12 %')]
    #[TestWith([7200.0, 8000.0, 22.0, 2.0, 17.6], 'seuil à -10 %, levier 2 : -20 %')]
    #[TestWith([7520.0, 8000.0, 100.0, 1.0, 94.0], 'sans levier : -6 %')]
    #[TestWith([7520.0, 7520.0, 19.5, 2.0, 19.5], 'cours égal au seuil')]
    #[TestWith([7520.0, 7400.0, 19.0, 2.0, 19.62], 'cours déjà sous le seuil : limite au-dessus du cours')]
    #[TestWith([7846.52, 8347.4004, 45.81, 2.0, 40.31], 'cours du 4 décembre 2026, arrondi à 2 décimales')]
    public function testConvertitLeSeuilEnLimite(float $threshold, float $underlyingClose, float $vehicleClose, float $leverage, float $expected): void
    {
        self::assertSame($expected, (new VehicleLimitCalculator())->calculate($threshold, $underlyingClose, $vehicleClose, $leverage));
    }

    public function testRefuseUnSeuilTropEloigne(): void
    {
        $this->expectException(\DomainException::class);

        // Seuil à -50 % : avec un levier 2, le véhicule vaudrait zéro
        (new VehicleLimitCalculator())->calculate(4000, 8000, 22, 2);
    }

    #[TestWith([0.0, 8000.0, 22.0, 2.0], 'seuil')]
    #[TestWith([7520.0, 0.0, 22.0, 2.0], 'cours du sous-jacent')]
    #[TestWith([7520.0, 8000.0, 0.0, 2.0], 'cours du véhicule')]
    #[TestWith([7520.0, 8000.0, 22.0, 0.0], 'levier')]
    public function testRefuseUneValeurNulle(float $threshold, float $underlyingClose, float $vehicleClose, float $leverage): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new VehicleLimitCalculator())->calculate($threshold, $underlyingClose, $vehicleClose, $leverage);
    }
}
