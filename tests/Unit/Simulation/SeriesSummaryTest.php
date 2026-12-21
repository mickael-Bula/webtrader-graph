<?php

declare(strict_types=1);

namespace App\Tests\Unit\Simulation;

use App\Simulation\SeriesSummary;
use PHPUnit\Framework\TestCase;

final class SeriesSummaryTest extends TestCase
{
    public function testResumeUneCourbeDePlusDUnAn(): void
    {
        $summary = SeriesSummary::of(['2020-01-01' => 100.0, '2020-06-01' => 120.0, '2020-09-01' => 90.0, '2021-01-01' => 110.0]);

        self::assertSame(110.0, $summary->finalValue);
        self::assertEqualsWithDelta(10, $summary->totalReturnPercent, 1e-9);
        // 366 jours : un peu moins de 10 % par an
        self::assertEqualsWithDelta((1.1 ** (365.25 / 366) - 1) * 100, $summary->annualizedReturnPercent, 1e-9);
        // De 120 à 90
        self::assertEqualsWithDelta(-25, $summary->maxDrawdownPercent, 1e-9);
    }

    public function testSurMoinsDUnAnLaPerformanceNEstPasAnnualisee(): void
    {
        $summary = SeriesSummary::of(['2026-01-02' => 100.0, '2026-12-17' => 105.0]);

        self::assertEqualsWithDelta(5, $summary->totalReturnPercent, 1e-9);
        self::assertNull($summary->annualizedReturnPercent);
    }

    public function testUneCourbeQuiNeBaisseJamaisNAPasDeRepli(): void
    {
        self::assertSame(0.0, SeriesSummary::of(['2020-01-01' => 100.0, '2020-01-02' => 101.0, '2020-01-03' => 103.0])->maxDrawdownPercent);
    }

    public function testRefuseUneCourbeVide(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SeriesSummary::of([]);
    }

    public function testRefuseUneValeurNulle(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SeriesSummary::of(['2020-01-01' => 100.0, '2020-01-02' => 0.0]);
    }
}
