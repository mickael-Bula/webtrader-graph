<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Performance;

use App\Entity\Execution;
use App\Enum\SaleCategory;
use App\Service\Performance\SalePerformance;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class SalePerformanceTest extends TestCase
{
    public function testCalculeLeGainFraisComprisEtLaPerformanceParPart(): void
    {
        $performance = $this->performance(SaleCategory::TRADING, 40, 24.0, 800.0);

        self::assertEqualsWithDelta(960.0, $performance->proceeds(), 1e-9);
        // 960 − 800 − 1,90 − 1,90 €
        self::assertEqualsWithDelta(156.20, $performance->gain(), 1e-9);
        self::assertEqualsWithDelta(20.0, $performance->pricePerformance(), 1e-9);
        self::assertSame(30, $performance->holdingDays());
        self::assertTrue($performance->isWinning());
    }

    /**
     * 40 parts à 20 €, dont 33 vendues à 24 € : il manque 8 €, plus les frais, mais 7 parts sont gratuites.
     */
    public function testUneVenteDePhase2EstGagnanteMalgreLEcartDArrondi(): void
    {
        $performance = $this->performance(SaleCategory::CAPITAL_RECOVERY, 33, 24.0, 800.0, freeShares: 7);

        self::assertEqualsWithDelta(-11.80, $performance->gain(), 1e-9);
        self::assertEqualsWithDelta(20.0, $performance->pricePerformance(), 1e-9);
        self::assertEqualsWithDelta(168.0, $performance->freeSharesValue(), 1e-9);
        self::assertTrue($performance->isWinning());
    }

    /**
     * Capital de 800 € : le critère est l'écart avec le montant vendu, comparé au prix d'une part.
     */
    #[TestWith([23.53, 7, true], '776,49 € : il manque 23,51 €, moins d\'une part')]
    #[TestWith([23.52, 7, false], '776,16 € : il manque 23,84 €, plus d\'une part')]
    #[TestWith([24.0, 0, false], 'aucune part gratuite')]
    public function testUneVenteDePhase2DoitRecupererLeCapitalAUnePartPres(float $salePrice, int $freeShares, bool $isWinning): void
    {
        self::assertSame($isWinning, $this->performance(SaleCategory::CAPITAL_RECOVERY, 33, $salePrice, 800.0, freeShares: $freeShares)->isWinning());
    }

    #[TestWith([20.10, true], 'gain de 0,20 € une fois les 3,80 € de frais déduits')]
    #[TestWith([20.095, false], 'vente blanche : le gain couvre tout juste les frais')]
    #[TestWith([20.05, false], 'les frais dépassent la hausse')]
    public function testLesAutresVentesSontGagnantesSiLeurGainNetEstPositif(float $salePrice, bool $isWinning): void
    {
        self::assertSame($isWinning, $this->performance(SaleCategory::TRADING, 40, $salePrice, 800.0)->isWinning());
    }

    private function performance(SaleCategory $category, int $quantity, float $salePrice, float $cost, int $freeShares = 0): SalePerformance
    {
        return new SalePerformance(new Execution(), $category, new \DateTimeImmutable('2026-11-01'), new \DateTimeImmutable('2026-12-01'), $quantity, 20.0, $salePrice, $cost, 1.90, 1.90, $freeShares);
    }
}
