<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Performance;

use App\Service\Performance\PeriodPerformance;
use App\Service\Performance\PeriodPerformanceCalculator;
use PHPUnit\Framework\TestCase;

/**
 * Période de 100 jours : du 1er janvier au 11 avril 2026.
 */
final class PeriodPerformanceCalculatorTest extends TestCase
{
    private const START = '2026-01-01';
    private const END = '2026-04-11';

    public function testSansMouvementLaPerformanceEstLaVariationDeLaValeur(): void
    {
        $result = $this->calculate(10000, 11000, 7000, 7350);

        self::assertEqualsWithDelta(10.0, $result->portfolioPercent, 1e-9);
        self::assertEqualsWithDelta(5.0, $result->indexPercent, 1e-9);
        self::assertEqualsWithDelta(5.0, $result->gapPoints(), 1e-9);
        self::assertEqualsWithDelta(1000.0, $result->gain, 1e-9);
        self::assertSame(0.0, $result->netFlows);
        self::assertSame(self::START, $result->startDate->format('Y-m-d'));
        self::assertSame(self::END, $result->endDate->format('Y-m-d'));
    }

    public function testUnApportNEstPasUnePerformance(): void
    {
        // 2 000 € apportés au 50e jour : 1 000 € de gain pour 11 000 € engagés en moyenne
        $result = $this->calculate(10000, 13000, 7000, 7000, [['date' => '2026-02-20', 'amount' => 2000.0]]);

        self::assertEqualsWithDelta(1000.0, $result->gain, 1e-9);
        self::assertEqualsWithDelta(2000.0, $result->netFlows, 1e-9);
        self::assertEqualsWithDelta(1000 / 11000 * 100, $result->portfolioPercent, 1e-9);
        self::assertEqualsWithDelta(0.0, $result->indexPercent, 1e-9);
    }

    public function testUnRetraitNEstPasUnePerte(): void
    {
        // 1 000 € retirés au 25e jour : 500 € perdus pour 9 250 € engagés en moyenne
        $result = $this->calculate(10000, 8500, 7000, 6930, [['date' => '2026-01-26', 'amount' => -1000.0]]);

        self::assertEqualsWithDelta(-500.0, $result->gain, 1e-9);
        self::assertEqualsWithDelta(-500 / 9250 * 100, $result->portfolioPercent, 1e-9);
        self::assertEqualsWithDelta(-1.0, $result->indexPercent, 1e-9);
    }

    public function testPlusieursMouvementsSePondereChacunParSaDuree(): void
    {
        $result = $this->calculate(10000, 12500, 7000, 7000, [
            ['date' => '2026-01-11', 'amount' => 1000.0],  // 10e jour, poids 0,9
            ['date' => '2026-03-02', 'amount' => -400.0],  // 60e jour, poids 0,4
        ]);

        self::assertEqualsWithDelta(12500 - 10000 - 600, $result->gain, 1e-9);
        self::assertEqualsWithDelta(1900 / (10000 + 900 - 160) * 100, $result->portfolioPercent, 1e-9);
    }

    public function testUnMouvementDuDernierJourNePesePas(): void
    {
        $result = $this->calculate(10000, 12000, 7000, 7000, [['date' => self::END, 'amount' => 1000.0]]);

        self::assertEqualsWithDelta(1000.0, $result->gain, 1e-9);
        self::assertEqualsWithDelta(10.0, $result->portfolioPercent, 1e-9);
    }

    public function testUneBaisseDeLIndiceEstNegative(): void
    {
        self::assertEqualsWithDelta(-10.0, $this->calculate(10000, 10000, 8000, 7200)->indexPercent, 1e-9);
    }

    public function testRefuseUnePeriodeSansJour(): void
    {
        $this->expectException(\DomainException::class);

        (new PeriodPerformanceCalculator())->calculate(new \DateTimeImmutable(self::END), 10000, 7000, new \DateTimeImmutable(self::END), 10000, 7000, []);
    }

    public function testRefuseUnMouvementDuJourDeDepart(): void
    {
        $this->expectException(\DomainException::class);

        $this->calculate(10000, 10000, 7000, 7000, [['date' => self::START, 'amount' => 100.0]]);
    }

    public function testRefuseUnMouvementPosterieurALaFin(): void
    {
        $this->expectException(\DomainException::class);

        $this->calculate(10000, 10000, 7000, 7000, [['date' => '2026-04-12', 'amount' => 100.0]]);
    }

    public function testRefuseUnCapitalEngageNul(): void
    {
        $this->expectException(\DomainException::class);

        $this->calculate(0, 0, 7000, 7000);
    }

    public function testRefuseUnIndiceDeDepartNul(): void
    {
        $this->expectException(\DomainException::class);

        $this->calculate(10000, 10000, 0, 7000);
    }

    /**
     * @param list<array{date: string, amount: float}> $flows
     */
    private function calculate(float $startEquity, float $endEquity, float $startIndex, float $endIndex, array $flows = []): PeriodPerformance
    {
        return (new PeriodPerformanceCalculator())->calculate(
            new \DateTimeImmutable(self::START),
            $startEquity,
            $startIndex,
            new \DateTimeImmutable(self::END),
            $endEquity,
            $endIndex,
            array_map(static fn (array $flow): array => ['date' => new \DateTimeImmutable($flow['date']), 'amount' => $flow['amount']], $flows),
        );
    }
}
