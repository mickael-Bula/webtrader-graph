<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Performance;

use App\Entity\Execution;
use App\Enum\Phase;
use App\Enum\SaleCategory;
use App\Service\Performance\SaleGroup;
use App\Service\Performance\SalePerformance;
use App\Service\Performance\SaleReport;
use PHPUnit\Framework\TestCase;

/**
 * Cinq ventes de parts achetées 20 €, avec 1 € de frais d'achat et 1 € de frais de vente chacune.
 */
final class SaleReportTest extends TestCase
{
    private SaleReport $report;

    protected function setUp(): void
    {
        $this->report = new SaleReport([
            // 40 × 4 € − 2 € = +158 €, en 30 jours
            $this->sale(SaleCategory::TRADING, Phase::THREE, '2026-12-08', 30, 40, 24.0, 800.0),
            // 10 × −1 € − 2 € = −12 €, en 10 jours
            $this->sale(SaleCategory::TRADING, Phase::ONE, '2026-12-03', 10, 10, 19.0, 200.0),
            // 33 × 24 € − 800 € − 2 € = −10 €, en 20 jours, avec 7 parts gratuites
            $this->sale(SaleCategory::CAPITAL_RECOVERY, Phase::TWO, '2026-11-20', 20, 33, 24.0, 800.0, 7),
            // 7 × 26 € − 2 € = +180 €, en 100 jours
            $this->sale(SaleCategory::REMAINDER, Phase::FOUR, '2026-11-02', 100, 7, 26.0, 0.0),
            // 10 × 2 € − 2 € = +18 €, en 200 jours
            $this->sale(SaleCategory::CORE, Phase::FOUR, '2025-12-30', 200, 10, 22.0, 200.0),
        ]);
    }

    public function testCalculeLesTotauxDeToutesLesVentes(): void
    {
        $overall = $this->report->overall();

        self::assertSame([5, 100, 7], [$overall->count(), $overall->quantity(), $overall->freeShares()]);
        self::assertEqualsWithDelta(334.0, $overall->totalGain(), 1e-9);
        self::assertEqualsWithDelta(10.0, $overall->totalFees(), 1e-9);
        self::assertEqualsWithDelta(66.80, $overall->averageGain(), 1e-9);
    }

    /**
     * La vente de phase 2 est gagnante malgré son gain négatif : seule la vente à 19 € est perdante.
     */
    public function testLeTauxDeReussiteCompteLaPhase2CommeGagnante(): void
    {
        self::assertSame(4, $this->report->overall()->winningCount());
        self::assertEqualsWithDelta(80.0, $this->report->overall()->winningPercent(), 1e-9);
    }

    public function testUnTotalNegatifDeVentesGagnantesNEstQuUnEcartDArrondi(): void
    {
        [$trading, $recovery] = $this->report->byCategory();
        $losing = new SaleReport([$this->sale(SaleCategory::TRADING, Phase::ONE, '2026-12-03', 10, 10, 19.0, 200.0)]);

        self::assertTrue($recovery->statistics->isRoundingGap());
        self::assertFalse($trading->statistics->isRoundingGap());
        self::assertFalse($losing->overall()->isRoundingGap());
    }

    public function testLaPerformanceEtLaDureeSontDesMoyennesParPart(): void
    {
        // (40 × 20 % + 10 × −5 % + 33 × 20 % + 7 × 30 % + 10 × 10 %) / 100 parts
        self::assertEqualsWithDelta(17.20, $this->report->overall()->averagePricePerformance(), 1e-9);
        // (40 × 30 + 10 × 10 + 33 × 20 + 7 × 100 + 10 × 200) / 100 parts
        self::assertEqualsWithDelta(46.60, $this->report->overall()->averageHoldingDays(), 1e-9);
    }

    public function testRegroupeParCategorie(): void
    {
        $groups = $this->report->byCategory();

        self::assertSame(['Trading' => 2, 'Récupération du capital' => 1, 'CORE' => 1, 'Parts gratuites' => 1], $this->counts($groups));
        self::assertEqualsWithDelta(73.0, $groups[0]->statistics->averageGain(), 1e-9);
        self::assertEqualsWithDelta(50.0, $groups[0]->statistics->winningPercent(), 1e-9);
        // (40 × 20 % + 10 × −5 %) / 50 parts
        self::assertEqualsWithDelta(15.0, $groups[0]->statistics->averagePricePerformance(), 1e-9);
    }

    public function testRegroupeParPhase(): void
    {
        self::assertSame(['Phase 1' => 1, 'Phase 2' => 1, 'Phase 3' => 1, 'Phase 4' => 2], $this->counts($this->report->byPhase()));
    }

    public function testRegroupeParPeriodeDeLaPlusRecenteALaPlusAncienne(): void
    {
        self::assertSame([['2026', 4], ['2025', 1]], $this->pairs($this->report->byYear()));
        // Décembre 2025 ne se mêle pas à décembre 2026
        self::assertSame([['12/2026', 2], ['11/2026', 2], ['12/2025', 1]], $this->pairs($this->report->byMonth()));
    }

    public function testChaqueRegroupementReprendLeGainTotal(): void
    {
        foreach ([$this->report->byCategory(), $this->report->byPhase(), $this->report->byYear(), $this->report->byMonth()] as $groups) {
            self::assertEqualsWithDelta(334.0, array_sum(array_map(static fn (SaleGroup $group): float => $group->statistics->totalGain(), $groups)), 1e-9);
        }
    }

    public function testSansVenteLesMoyennesSontAbsentes(): void
    {
        $report = new SaleReport([]);
        $overall = $report->overall();

        self::assertSame([0, 0, 0, 0.0, 0.0], [$overall->count(), $overall->winningCount(), $overall->freeShares(), $overall->totalGain(), $overall->totalFees()]);
        self::assertSame([null, null, null, null], [$overall->winningPercent(), $overall->averageGain(), $overall->averagePricePerformance(), $overall->averageHoldingDays()]);
        self::assertSame([[], [], [], []], [$report->byCategory(), $report->byPhase(), $report->byYear(), $report->byMonth()]);
    }

    /**
     * @param list<SaleGroup> $groups
     *
     * @return array<string, int>
     */
    private function counts(array $groups): array
    {
        return array_column($this->pairs($groups), 1, 0);
    }

    /**
     * @param list<SaleGroup> $groups
     *
     * @return list<array{string, int}>
     */
    private function pairs(array $groups): array
    {
        return array_map(static fn (SaleGroup $group): array => [$group->label, $group->statistics->count()], $groups);
    }

    private function sale(SaleCategory $category, Phase $phase, string $date, int $holdingDays, int $quantity, float $salePrice, float $cost, int $freeShares = 0): SalePerformance
    {
        $saleDate = new \DateTimeImmutable($date);

        return new SalePerformance((new Execution())->setPhase($phase), $category, $saleDate->modify(sprintf('-%d days', $holdingDays)), $saleDate, $quantity, 20.0, $salePrice, $cost, 1.0, 1.0, $freeShares);
    }
}
