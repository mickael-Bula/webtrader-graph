<?php

declare(strict_types=1);

namespace App\Tests\Unit\Strategy\Sale;

use App\Enum\Phase;
use App\Strategy\Sale\PhaseFourSalesStrategy;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Le plan dispose de 7 500 €, soit une limite d'exposition de 5 625 € (75 %). La ligne détient 39 parts, vendues 24 € (936 €).
 */
final class PhaseFourSalesStrategyTest extends TestCase
{
    public function testNeConcerneQueLaPhase4(): void
    {
        $strategy = new PhaseFourSalesStrategy();

        foreach (Phase::cases() as $phase) {
            self::assertSame(Phase::FOUR === $phase, $strategy->supports($phase), $phase->name);
        }
    }

    #[TestWith([5700.0, 100, 0], 'la vente de la ligne suffit')]
    #[TestWith([6560.0, 100, 0], 'la vente de la ligne suffit de peu : 5 624 €')]
    #[TestWith([6561.0, 100, 1], 'limite atteinte sans être franchie : une part CORE')]
    #[TestWith([6600.0, 100, 2], 'deux parts CORE')]
    #[TestWith([9000.0, 200, 102], 'forte exposition')]
    #[TestWith([9000.0, 100, 100], 'CORE insuffisant : tout est vendu')]
    #[TestWith([9000.0, 0, 0], 'aucun CORE')]
    #[TestWith([5000.0, 100, 0], 'exposition déjà sous la limite')]
    public function testVendLaLigneEtLeCoreNecessaire(float $exposureValue, int $coreQuantity, int $expectedCore): void
    {
        $context = SaleContextFactory::create(
            phase: Phase::FOUR,
            quantity: 39,
            sellPrice: 24,
            coreQuantity: $coreQuantity,
            exposureValue: $exposureValue,
            planBase: 7500,
            exposureLimitPercent: 75,
        );

        $decision = (new PhaseFourSalesStrategy())->decide($context);

        self::assertSame(39, $decision->soldQuantity);
        self::assertSame(0, $decision->keptQuantity);
        self::assertSame($expectedCore, $decision->soldCoreQuantity);
    }

    /**
     * Compare le calcul à une recherche part par part.
     */
    public function testVendLeMinimumPourRepasserSousLaLimite(): void
    {
        foreach ([0.1, 7.852, 19.36, 24.0, 45.81] as $sellPrice) {
            foreach ([5625.0, 5625.7, 5700.0, 6233.3, 7000.0] as $exposureValue) {
                $context = SaleContextFactory::create(
                    phase: Phase::FOUR,
                    quantity: 1,
                    sellPrice: $sellPrice,
                    coreQuantity: 100000,
                    exposureValue: $exposureValue,
                    planBase: 7500,
                    exposureLimitPercent: 75,
                );
                $expected = 1;
                while (round($exposureValue - $expected * $sellPrice, 4) >= 5625) {
                    ++$expected;
                }

                $decision = (new PhaseFourSalesStrategy())->decide($context);

                self::assertSame($expected, $decision->soldQuantity + $decision->soldCoreQuantity, sprintf('%.2f € à %.3f €', $exposureValue, $sellPrice));
            }
        }
    }
}
