<?php

declare(strict_types=1);

namespace App\Tests\Unit\Simulation;

use App\Enum\CycleStatus;
use App\Enum\ExecutionSide;
use App\Enum\LineStatus;
use App\Enum\Phase;
use App\Simulation\SimulatedCycle;
use App\Simulation\SimulatedLine;
use App\Simulation\SimulationState;
use App\Strategy\HoldingCalculator;
use App\Strategy\PhaseResolver;
use PHPUnit\Framework\TestCase;

final class SimulationStateTest extends TestCase
{
    public function testLeCapitalDoitEtrePositif(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->state(0);
    }

    public function testLaPartAlloueeNePeutDepasserCentPourCent(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->state(10_000, 101);
    }

    public function testLesCoursSontArrondisAQuatreDecimales(): void
    {
        $state = $this->state();
        $cycle = $state->openCycle(8000.123456, 7840.123456);
        $line = $state->addLine($cycle, 1, 7840.123456, 19.876543, 25, false);

        self::assertSame(8000.1235, $cycle->referenceHigh);
        self::assertSame(7840.1235, $line->underlyingBuyLimit);
        self::assertSame(19.8765, $line->vehicleBuyLimit);
    }

    public function testLesOrdresEnAttenteVontDuSeuilLePlusHautAuPlusBas(): void
    {
        $state = $this->state();
        $first = $state->openCycle(8000, 7840);
        $r2 = $state->addLine($first, 2, 7680, 18, 10, false);
        $r1 = $state->addLine($first, 1, 7840, 19, 10, false);
        $bought = $state->addLine($first, 3, 7520, 17, 10, false);
        $state->buy($bought, 17, 1, new \DateTimeImmutable('2020-03-02'));
        $second = $state->openCycle(7840, 7683.2);
        $sameThreshold = $state->addLine($second, 1, 7840, 19, 10, false);

        // À seuil égal, la ligne créée la première passe d'abord
        self::assertSame([$r1, $sameThreshold, $r2], $state->pendingOrders());
    }

    public function testLesCiblesAtteintesExcluentLeCoreEtLesAchatsDuJour(): void
    {
        $state = $this->state();
        $cycle = $state->openCycle(8000, 7840);
        $high = $this->held($state, $cycle, 1, 22.0, '2020-03-02');
        $low = $this->held($state, $cycle, 2, 21.0, '2020-03-02');
        $sameTarget = $this->held($state, $cycle, 3, 21.0, '2020-03-02');
        $this->held($state, $cycle, 4, 30.0, '2020-03-02');
        $this->held($state, $cycle, 5, 20.0, '2020-03-05');
        $core = $this->held($state, $cycle, 6, 20.0, '2020-03-02');
        $core->isCore = true;

        // Cible la plus basse d'abord ; à cible égale, la ligne créée la dernière
        self::assertSame([$sameTarget, $low, $high], $state->reachedTargets(25.0, new \DateTimeImmutable('2020-03-05')));
    }

    public function testLeCycleEnAttenteEtLeJourDeDeclenchement(): void
    {
        $state = $this->state();
        $running = $state->openCycle(8000, 7840);
        $running->status = CycleStatus::RUNNING;
        $running->triggeredOn = new \DateTimeImmutable('2020-03-02');
        $waiting = $state->openCycle(7840, 7683.2);

        self::assertSame($waiting, $state->waitingCycle());
        self::assertTrue($state->wasTriggeredOn(new \DateTimeImmutable('2020-03-02')));
        self::assertFalse($state->wasTriggeredOn(new \DateTimeImmutable('2020-03-03')));
    }

    public function testUnCycleEstTermineQuandIlNeGardeQueDuCore(): void
    {
        $state = $this->state();
        $completed = $state->openCycle(8000, 7840);
        $completed->status = CycleStatus::RUNNING;
        $this->held($state, $completed, 1, null, '2020-03-02')->isCore = true;
        $withOrder = $state->openCycle(7900, 7742);
        $withOrder->status = CycleStatus::RUNNING;
        $this->held($state, $withOrder, 1, null, '2020-03-03')->isCore = true;
        $state->addLine($withOrder, 2, 7584, 18, 10, false);
        $withTrading = $state->openCycle(7800, 7644);
        $withTrading->status = CycleStatus::RUNNING;
        $this->held($state, $withTrading, 1, 22.0, '2020-03-04');

        self::assertSame([$completed], $state->completedCycles());
    }

    public function testUnAchatDebiteLaTresorerieFraisCompris(): void
    {
        $state = $this->state();
        $cycle = $state->openCycle(8000, 7840);
        $line = $state->addLine($cycle, 1, 7840, 20, 25, false);

        $state->buy($line, 19.5, 1.9, new \DateTimeImmutable('2020-03-02'));

        self::assertSame(LineStatus::RUNNING, $line->status);
        self::assertSame(25, $line->quantity);
        self::assertSame(19.5, $line->buyPrice);
        self::assertEqualsWithDelta(10_000 - 487.5 - 1.9, $state->cash(), 1e-9);
    }

    public function testUneVentePartielleGardeLeResteDansUneLigneCore(): void
    {
        $state = $this->state();
        $cycle = $state->openCycle(8000, 7840);
        $line = $this->held($state, $cycle, 1, 24.0, '2020-03-02', quantity: 10, price: 20.0);

        $coreLine = $state->sellLine($line, 8, 2, 24.0, 1.0, new \DateTimeImmutable('2020-04-01'));

        self::assertSame(LineStatus::CLOSED, $line->status);
        self::assertSame(0, $line->quantity);
        self::assertNotNull($coreLine);
        self::assertTrue($coreLine->isCore);
        self::assertSame(2, $coreLine->quantity);
        self::assertSame(20.0, $coreLine->buyPrice);
        self::assertEquals(new \DateTimeImmutable('2020-03-02'), $coreLine->purchaseDate);
        self::assertContains($coreLine, $cycle->lines());
        self::assertEqualsWithDelta(10_000 - 200 + 192 - 1, $state->cash(), 1e-9);
    }

    public function testUneVenteDoitRepartirToutesLesParts(): void
    {
        $state = $this->state();
        $line = $this->held($state, $state->openCycle(8000, 7840), 1, 24.0, '2020-03-02', quantity: 10);

        $this->expectException(\InvalidArgumentException::class);

        $state->sellLine($line, 8, 1, 24.0, 1.0, new \DateTimeImmutable('2020-04-01'));
    }

    public function testLeCoreEstVenduDesPlusAnciennesPartsAuxPlusRecentes(): void
    {
        $state = $this->state();
        $recent = $this->held($state, $state->openCycle(8000, 7840), 1, null, '2020-05-04', quantity: 5);
        $recent->isCore = true;
        $origin = $this->held($state, $state->openCycle(7900, 7742), 1, 24.0, '2020-03-02', quantity: 10);
        // Le reliquat est créé après la ligne récente, mais garde la date d'achat de sa ligne d'origine
        $remainder = $state->sellLine($origin, 7, 3, 24.0, 0.0, new \DateTimeImmutable('2020-06-01'));

        $state->sellCore(4, 25.0, 1.5, new \DateTimeImmutable('2020-07-01'));

        self::assertNotNull($remainder);
        self::assertSame(LineStatus::CLOSED, $remainder->status);
        self::assertSame(0, $remainder->quantity);
        self::assertSame(4, $recent->quantity);
        self::assertSame([$recent], $state->coreOldestFirst());
        self::assertSame(['side' => ExecutionSide::SELL, 'quantity' => 4, 'price' => 25.0, 'fees' => 1.5], array_diff_key($state->trades()[3], ['date' => true]));
    }

    public function testUnManqueDePartsCoreNeVendRien(): void
    {
        $state = $this->state();
        $core = $this->held($state, $state->openCycle(8000, 7840), 1, null, '2020-03-02', quantity: 5);
        $core->isCore = true;
        $cash = $state->cash();

        try {
            $state->sellCore(6, 25.0, 1.5, new \DateTimeImmutable('2020-07-01'));
            self::fail('Une exception était attendue.');
        } catch (\LogicException) {
            self::assertSame(5, $core->quantity);
            self::assertSame($cash, $state->cash());
        }
    }

    public function testUnOrdreEnAttentePeutEtreRetire(): void
    {
        $state = $this->state();
        $cycle = $state->openCycle(8000, 7840);
        $line = $state->addLine($cycle, 1, 7840, 19, 10, false);

        $state->removePendingOrder($line);

        self::assertSame([], $cycle->lines());
        self::assertSame([], $state->pendingOrders());
    }

    public function testUneLigneAcheteeNePeutEtreRetiree(): void
    {
        $state = $this->state();
        $line = $this->held($state, $state->openCycle(8000, 7840), 1, 24.0, '2020-03-02');

        $this->expectException(\LogicException::class);

        $state->removePendingOrder($line);
    }

    public function testLaValorisationSuitLesReglesDuMoteur(): void
    {
        $state = $this->state(10_000, 50);
        $cycle = $state->openCycle(8000, 7840);
        $this->held($state, $cycle, 1, 24.0, '2020-03-02', quantity: 50, price: 20.0, fees: 2.0);
        $this->held($state, $cycle, 2, null, '2020-03-03', quantity: 30, price: 18.0, fees: 2.0)->isCore = true;

        $valuation = $state->valuate(22.0);

        // 10 000 - 1 000 - 540 - 4 = 8 456 € de trésorerie, 80 parts à 22 € = 1 760 €
        self::assertEqualsWithDelta(8456, $valuation->cash, 1e-9);
        self::assertEqualsWithDelta(10_216, $valuation->equity, 1e-9);
        self::assertEqualsWithDelta(5108, $valuation->base, 1e-9);
        self::assertSame(80, $valuation->quantity);
        self::assertSame(30, $valuation->coreQuantity);
        self::assertEqualsWithDelta(660, $valuation->coreValue, 1e-9);
        self::assertEqualsWithDelta(round(1760 / 5108 * 100, 6), $valuation->exposurePercent, 1e-9);
        self::assertSame(Phase::TWO, $valuation->phase);
        self::assertEqualsWithDelta(1544 / 80, $valuation->pru, 1e-9);
        self::assertTrue($valuation->isCoreBelow(25));
    }

    public function testSansPartLExpositionEstNulle(): void
    {
        $valuation = $this->state()->valuate(22.0);

        self::assertSame(0.0, $valuation->exposurePercent);
        self::assertSame(Phase::ONE, $valuation->phase);
        self::assertNull($valuation->pru);
    }

    private function state(float $capital = 10_000, float $allocationPercent = 100): SimulationState
    {
        return new SimulationState($capital, $allocationPercent, [25, 50, 75], new HoldingCalculator(), new PhaseResolver());
    }

    /**
     * Ligne achetée, de trading si elle a une cible.
     */
    private function held(SimulationState $state, SimulatedCycle $cycle, int $rank, ?float $target, string $date, int $quantity = 10, float $price = 20.0, float $fees = 0.0): SimulatedLine
    {
        $line = $state->addLine($cycle, $rank, 8000 - 100 * $rank, $price, $quantity, false);
        $state->buy($line, $price, $fees, new \DateTimeImmutable($date));
        $line->vehicleSellTarget = $target;

        return $line;
    }
}
