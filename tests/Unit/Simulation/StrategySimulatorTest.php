<?php

declare(strict_types=1);

namespace App\Tests\Unit\Simulation;

use App\Broker\BrokerageFeeCalculator;
use App\Enum\ExecutionSide;
use App\Enum\PositionSizing;
use App\MarketData\MarketDay;
use App\MarketData\QuoteData;
use App\Simulation\SimulationParameters;
use App\Simulation\SimulationResult;
use App\Simulation\StrategySimulator;
use App\Strategy\GridCalculator;
use App\Strategy\HoldingCalculator;
use App\Strategy\PhaseResolver;
use App\Strategy\QuantityCalculator;
use App\Strategy\Sale\PhaseFourSalesStrategy;
use App\Strategy\Sale\PhaseOneSalesStrategy;
use App\Strategy\Sale\PhaseThreeSalesStrategy;
use App\Strategy\Sale\PhaseTwoSalesStrategy;
use App\Strategy\Sale\SalesStrategySelector;
use App\Strategy\SellTargetCalculator;
use App\Strategy\VehicleLimitCalculator;
use PHPUnit\Framework\TestCase;

/**
 * La configuration se fait sur un CAC à 8 000 et un LVC à 20 € : avec un palier de 2 %, les seuils sont à 7 520, 7 360
 * et 7 200, et les limites à 17,60, 16,80 et 16,00 €.
 */
final class StrategySimulatorTest extends TestCase
{
    public function testUnGapAOuvertureAchetePlusieursLignesAuMemeCours(): void
    {
        // Lignes de 500 € : 28 parts à 17,60 €, 30 à 16,80 €, 31 à 16,00 €
        $result = $this->simulate($this->parameters(), [
            $this->day('2020-03-02', [7300, 7350, 7250, 7300], [16.5, 16.6, 16.4, 16.5]),
        ]);

        self::assertSame([
            [ExecutionSide::BUY, 28, 16.5, 0.99],
            [ExecutionSide::BUY, 30, 16.5, 0.99],
        ], $this->trades($result));
        self::assertSame(0, $result->refusedDayCount);
    }

    public function testUnAchatSansTresorerieArreteLesAchatsDeLaSeance(): void
    {
        // Lignes de 6 000 € : 341 parts, puis 357 et 375
        $result = $this->simulate($this->parameters(positionSize: 60), [
            $this->day('2020-03-02', [7100, 7150, 7050, 7100], [15.9, 16.0, 15.8, 15.9]),
        ]);

        // 341 × 15,90 = 5 421,90 €, frais 0,09 % : il reste 4 573,22 €, moins que les 357 × 15,90 € suivants
        self::assertSame([[ExecutionSide::BUY, 341, 15.9, 4.88]], $this->trades($result));
        self::assertSame(1, $result->refusedDayCount);
        self::assertEqualsWithDelta(10_000 - 5421.9 - 4.88, $result->points[0]->cash, 1e-6);
    }

    public function testEnPhaseDeuxLaVenteRecupereLeCapitalEtGardeLeResteEnCore(): void
    {
        $result = $this->simulate($this->parameters(positionSize: 30, coreTargetPercent: 0), [
            // 170 parts achetées à 17,60 €, cible à 21,12 € (+10 % × 2)
            $this->day('2020-03-02', [7600, 7600, 7500, 7550], [18.0, 18.0, 17.5, 17.8]),
            // Exposition de 3 590,40 € sur 10 594,60 € : phase 2, 2 992 / 21,12 = 141,7, soit 142 parts vendues
            $this->day('2020-03-03', [8000, 8100, 7950, 8050], [21.0, 21.5, 20.9, 21.2]),
        ]);

        self::assertSame([
            [ExecutionSide::BUY, 170, 17.6, 3.8],
            [ExecutionSide::SELL, 142, 21.12, 3.8],
        ], $this->trades($result));
        self::assertCount(2, $result->points);
        self::assertEqualsWithDelta(7004.2 + 170 * 17.8, $result->points[0]->equity, 1e-6);
        // 28 parts conservées dans le CORE
        self::assertEqualsWithDelta(9999.44 + 28 * 21.2, $result->points[1]->equity, 1e-6);
        self::assertSame(1, $result->buyCount());
        self::assertSame(1, $result->saleCount());
        self::assertEqualsWithDelta(7.6, $result->fees(), 1e-9);
    }

    public function testUneLigneCoreNEstPasVendueEtLesOrdresSuivantsPassentAuTrading(): void
    {
        $result = $this->simulate($this->parameters(positionSize: 30), [
            // R1, CORE, achetée : 170 × 17,80 = 3 026 € dépassent 25 % du plan, R2 et R3 deviennent des lignes de trading
            $this->day('2020-03-02', [7600, 7600, 7500, 7550], [18.0, 18.0, 17.5, 17.8]),
            // R2 achetée à 16,80 € (179 parts), cible à 20,16 €
            $this->day('2020-03-03', [7400, 7450, 7350, 7400], [17.0, 17.0, 16.7, 16.9]),
            // Seule R2 est vendue, en totalité : 349 parts à 20,16 € sur 11 029,04 €, phase 3
            $this->day('2020-03-04', [7700, 7750, 7650, 7700], [20.0, 20.5, 19.9, 20.2]),
        ]);

        self::assertSame([
            [ExecutionSide::BUY, 170, 17.6, 3.8],
            [ExecutionSide::BUY, 179, 16.8, 3.8],
            [ExecutionSide::SELL, 179, 20.16, 3.8],
        ], $this->trades($result));
    }

    public function testUnOrdrePasseAuTradingResteDuTradingSiLeCoreRepasseSousSaPart(): void
    {
        $result = $this->simulate($this->parameters(positionSize: 30), [
            // R1, CORE, achetée : le CORE atteint sa part à la clôture, R2 et R3 deviennent des lignes de trading
            $this->day('2020-03-02', [7600, 7600, 7500, 7550], [18.0, 18.0, 17.5, 17.8]),
            // Gap à 13 € : le CORE repasse sous sa part, mais R2 et R3 restent du trading, cible à 15,60 € ;
            // R1 du cycle suivant est refusée faute de trésorerie
            $this->day('2020-03-03', [6300, 6350, 6280, 6320], [13.0, 13.2, 12.9, 13.1]),
            // R3 puis R2 vendues (à cible égale, la ligne créée la dernière d'abord), puis deux achats du cycle suivant
            $this->day('2020-03-04', [6700, 6750, 6650, 6700], [15.5, 16.0, 15.4, 15.9]),
        ]);

        self::assertSame([
            [ExecutionSide::BUY, 170, 17.6, 3.8],
            [ExecutionSide::BUY, 179, 13.0, 3.8],
            [ExecutionSide::BUY, 188, 13.0, 3.8],
            [ExecutionSide::SELL, 188, 15.6, 3.8],
            [ExecutionSide::SELL, 179, 15.6, 3.8],
            [ExecutionSide::BUY, 171, 15.5, 3.8],
            [ExecutionSide::BUY, 178, 15.5, 3.8],
        ], $this->trades($result));
        self::assertSame(1, $result->refusedDayCount);
    }

    public function testUnNouveauPlusHautRemonteLesSeuils(): void
    {
        $result = $this->simulate($this->parameters(), [
            // Seuils remontés à 7 708, 7 544 et 7 380 : R1 revient à 17,60 € (elle serait à 16,68 € sans le suivi)
            $this->day('2020-03-02', [8100, 8200, 8050, 8200], [20.0, 20.2, 19.9, 20.0]),
            $this->day('2020-03-03', [7800, 7850, 7700, 7750], [18.0, 18.0, 17.5, 17.6]),
        ]);

        self::assertSame([[ExecutionSide::BUY, 28, 17.6, 0.99]], $this->trades($result));
    }

    public function testUnOrdreTropLointainNInterromptPasLaSimulation(): void
    {
        $result = $this->simulate($this->parameters(), [
            // R1, CORE, achetée à 17,60 € ; R2 et R3 restent en attente, à 7 360 et 7 200
            $this->day('2020-03-02', [7600, 7600, 7500, 7550], [18.0, 18.0, 17.5, 17.8]),
            // Le CAC dépasse le double de leurs seuils : avec un levier 2, leur limite n'est plus calculable
            $this->day('2020-03-03', [14800, 15000, 14800, 15000], [60.0, 62.0, 60.0, 62.0]),
            $this->day('2020-03-04', [14900, 15000, 14800, 14900], [61.0, 62.0, 60.0, 61.0]),
        ]);

        self::assertCount(3, $result->points);
        self::assertSame([[ExecutionSide::BUY, 28, 17.6, 0.99]], $this->trades($result));
    }

    public function testEnModePourcentageUneLigneAchetteAuMoinsUnePart(): void
    {
        $result = $this->simulate($this->parameters(positionSize: 0.01), [
            $this->day('2020-03-02', [7300, 7350, 7250, 7300], [16.5, 16.6, 16.4, 16.5]),
        ]);

        self::assertSame([1, 1], array_column($this->trades($result), 1));
    }

    public function testEnModeFixeUnMontantTropPetitEstRefuse(): void
    {
        $this->expectException(\DomainException::class);

        $this->simulate($this->parameters(PositionSizing::FIXED, 5), []);
    }

    public function testLesSeancesDoiventSuivreLaConfiguration(): void
    {
        $this->expectException(\DomainException::class);

        $this->simulate($this->parameters(), [$this->day('2020-02-28', [8000, 8000, 8000, 8000], [20.0, 20.0, 20.0, 20.0])]);
    }

    /**
     * @param list<MarketDay> $marketDays
     */
    private function simulate(SimulationParameters $parameters, array $marketDays): SimulationResult
    {
        $simulator = new StrategySimulator(
            new GridCalculator(),
            new VehicleLimitCalculator(),
            new QuantityCalculator(),
            new SellTargetCalculator(),
            new SalesStrategySelector([new PhaseOneSalesStrategy(), new PhaseTwoSalesStrategy(), new PhaseThreeSalesStrategy(), new PhaseFourSalesStrategy()]),
            new BrokerageFeeCalculator([
                ['up_to' => 198, 'percent' => 0.5],
                ['up_to' => 500, 'fixed' => 0.99],
                ['up_to' => 1000, 'fixed' => 1.90],
                ['up_to' => 2000, 'fixed' => 2.90],
                ['up_to' => 4400, 'fixed' => 3.80],
                ['percent' => 0.09],
            ]),
            new HoldingCalculator(),
            new PhaseResolver(),
            1.0,
        );

        return $simulator->simulate($parameters, $this->day('2020-02-28', [8000, 8000, 8000, 8000], [20.0, 20.0, 20.0, 20.0]), $marketDays);
    }

    private function parameters(PositionSizing $sizing = PositionSizing::PERCENT, float $positionSize = 5, float $coreTargetPercent = 25): SimulationParameters
    {
        return new SimulationParameters(
            initialCapital: 10_000,
            leverage: 2,
            spread: 2,
            linesPerCycle: 3,
            sellTargetPercent: 10,
            coreTargetPercent: $coreTargetPercent,
            phaseThresholds: [25, 50, 75],
            positionSizing: $sizing,
            positionSize: $positionSize,
        );
    }

    /**
     * @param array{float, float, float, float} $cac Ouverture, plus haut, plus bas, clôture
     * @param array{float, float, float, float} $lvc
     */
    private function day(string $date, array $cac, array $lvc): MarketDay
    {
        $date = new \DateTimeImmutable($date);

        return new MarketDay($date, new QuoteData($date, ...$cac), new QuoteData($date, ...$lvc));
    }

    /**
     * @return list<array{ExecutionSide, int, float, float}> Sens, quantité, prix et frais de chaque ordre
     */
    private function trades(SimulationResult $result): array
    {
        return array_map(static fn (array $trade): array => [$trade['side'], $trade['quantity'], $trade['price'], $trade['fees']], $result->trades);
    }
}
