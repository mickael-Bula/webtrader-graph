<?php

declare(strict_types=1);

namespace App\Tests\Unit\Simulation;

use App\Enum\PositionSizing;
use App\Simulation\SimulationJson;
use App\Simulation\SimulationParameters;
use App\Simulation\YearSimulation;
use PHPUnit\Framework\TestCase;

final class SimulationJsonTest extends TestCase
{
    public function testDonneLesDatesUneFoisPuisLesValeursDeChaqueCourbe(): void
    {
        $simulation = new YearSimulation(
            year: 2026,
            setupDate: new \DateTimeImmutable('2025-12-31'),
            strategy: ['2025-12-31' => 10_000.0, '2026-01-02' => 10_050.0, '2026-01-05' => 9900.0],
            cac: ['2025-12-31' => 10_000.0, '2026-01-02' => 10_100.0, '2026-01-05' => 9800.0],
            lvc: ['2025-12-31' => 10_000.0, '2026-01-02' => 10_200.0, '2026-01-05' => 9600.0],
            buyCount: 2,
            saleCount: 1,
            fees: 5.7,
            refusedDayCount: 0,
        );

        $json = (new SimulationJson())->format($this->parameters(), [$simulation]);

        self::assertSame([
            'initialCapital' => 10_000.0,
            'leverage' => 2.0,
            'spread' => 2,
            'linesPerCycle' => 3,
            'sellTargetPercent' => 10.0,
            'coreTargetPercent' => 25.0,
            'phaseThresholds' => [25, 50, 75],
            'positionSizePercent' => 5.0,
        ], $json['parameters']);
        self::assertSame([
            'year' => 2026,
            'setupDate' => '2025-12-31',
            'error' => null,
            'dates' => ['2025-12-31', '2026-01-02', '2026-01-05'],
            'series' => [
                'strategy' => [10_000.0, 10_050.0, 9900.0],
                'cac' => [10_000.0, 10_100.0, 9800.0],
                'lvc' => [10_000.0, 10_200.0, 9600.0],
            ],
            'summary' => [
                // De 10 050 à 9 900 : -1,49 % ; moins d'un an, pas de performance annualisée
                'strategy' => ['finalValue' => 9900.0, 'totalReturnPercent' => -1.0, 'annualizedReturnPercent' => null, 'maxDrawdownPercent' => -1.49],
                'cac' => ['finalValue' => 9800.0, 'totalReturnPercent' => -2.0, 'annualizedReturnPercent' => null, 'maxDrawdownPercent' => -2.97],
                'lvc' => ['finalValue' => 9600.0, 'totalReturnPercent' => -4.0, 'annualizedReturnPercent' => null, 'maxDrawdownPercent' => -5.88],
            ],
            'activity' => ['buyCount' => 2, 'saleCount' => 1, 'fees' => 5.7, 'refusedDayCount' => 0],
        ], $json['simulations'][0]);
    }

    public function testUneSimulationEchoueeGardeLaComparaison(): void
    {
        $simulation = new YearSimulation(
            year: 2026,
            setupDate: new \DateTimeImmutable('2025-12-31'),
            strategy: [],
            cac: ['2025-12-31' => 10_000.0, '2026-01-02' => 10_100.0],
            lvc: ['2025-12-31' => 10_000.0, '2026-01-02' => 10_200.0],
            error: 'Le seuil est trop éloigné.',
        );

        $json = (new SimulationJson())->format($this->parameters(), [$simulation])['simulations'][0];

        self::assertSame('Le seuil est trop éloigné.', $json['error']);
        self::assertSame(['strategy' => [], 'cac' => [10_000.0, 10_100.0], 'lvc' => [10_000.0, 10_200.0]], $json['series']);
        self::assertIsArray($json['summary']);
        self::assertNull($json['summary']['strategy']);
        self::assertNotNull($json['summary']['cac']);
    }

    private function parameters(): SimulationParameters
    {
        return new SimulationParameters(10_000, 2, 2, 3, 10, 25, [25, 50, 75], PositionSizing::PERCENT, 5);
    }
}
