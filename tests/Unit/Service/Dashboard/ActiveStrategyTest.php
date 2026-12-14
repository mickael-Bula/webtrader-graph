<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Dashboard;

use App\Entity\Cycle;
use App\Entity\Instrument;
use App\Entity\Line;
use App\Entity\TradingPlan;
use App\Enum\CycleStatus;
use App\Enum\InstrumentType;
use App\Enum\Phase;
use App\MarketData\MarketDay;
use App\MarketData\QuoteData;
use App\Service\Dashboard\ActiveStrategy;
use App\Service\Dashboard\CoreSummary;
use App\Service\Dashboard\Dashboard;
use App\Service\Dashboard\HeldLine;
use App\Service\PlanValuation;
use PHPUnit\Framework\TestCase;

/**
 * Cycle entamé (entrée à 8 000) : deux lignes de trading R1 (achetée le 2 et le 4 décembre) et R2, et une ligne CORE.
 * Prochain cycle (plus haut de 8 131 points, 21,50 €) : un ordre R1 en attente. Dernier cours du véhicule : 20 €.
 */
final class ActiveStrategyTest extends TestCase
{
    private TradingPlan $plan;

    /** @var list<HeldLine> */
    private array $tradingLines;

    /** @var list<Line> */
    private array $pendingOrders;

    protected function setUp(): void
    {
        $cac = (new Instrument())->setSymbol('^FCHI')->setName('CAC')->setType(InstrumentType::INDEX);
        $lvc = (new Instrument())->setSymbol('LVC.PA')->setName('LVC')->setType(InstrumentType::ETF)->setUnderlying($cac);
        $this->plan = (new TradingPlan())->setVehicle($lvc);

        $running = (new Cycle())->setEntrypoint('8000')->setReferenceHigh('8650')->setStatus(CycleStatus::RUNNING);
        $next = (new Cycle())->setReferenceHigh('8131')->setReferenceHighVehicle('21.5000')->setStatus(CycleStatus::WAITING);
        $this->plan->addCycle($running)->addCycle($next);

        $first = (new Line())->setRank(1)->setUnderlyingSellTarget('8400')->setVehicleSellTarget('25.0000');
        $second = (new Line())->setRank(2)->setUnderlyingSellTarget('8300')->setVehicleSellTarget('19.0000');
        $running->addLine($first)->addLine($second);
        $this->tradingLines = [
            new HeldLine($second, new \DateTimeImmutable('2026-12-04'), 18.0, 20),
            new HeldLine($first, new \DateTimeImmutable('2026-12-02'), 21.0, 20),
        ];

        $this->pendingOrders = [(new Line())->setRank(1)->setUnderlyingBuyLimit('7643.14')->setVehicleBuyLimit('19.0000')];
        $next->addLine($this->pendingOrders[0]);
    }

    public function testLaVueParDefautEstCelleDesPositionsEnCoursQuandIlYEnA(): void
    {
        self::assertSame(ActiveStrategy::HELD, $this->strategy()->defaultView());
    }

    public function testLaVueParDefautBasculeSurLesOrdresEnAttenteSansPosition(): void
    {
        self::assertSame(ActiveStrategy::PENDING, $this->strategy(tradingLines: [])->defaultView());
    }

    public function testLEcartDUneCibleEstCeQuiManquePourLAtteindre(): void
    {
        $rows = $this->strategy()->heldRows();

        self::assertCount(2, $rows);
        self::assertSame('Cible R2', $rows[0]->label);
        self::assertSame(19.0, $rows[0]->level);
        self::assertEqualsWithDelta(-5.0, $rows[0]->gapPercent, 0.0001);
        self::assertTrue($rows[0]->isReached());
        self::assertSame(8300.0, $rows[0]->underlyingLevel);
        self::assertSame(18.0, $rows[0]->buyPrice);
        self::assertSame('Cible R1', $rows[1]->label);
        self::assertEqualsWithDelta(25.0, $rows[1]->gapPercent, 0.0001);
        self::assertFalse($rows[1]->isReached());
    }

    public function testLEcartDUneLimiteDAchatEstSaDistanceSousLeCours(): void
    {
        $rows = $this->strategy()->pendingRows();

        self::assertCount(1, $rows);
        self::assertSame('Achat R1', $rows[0]->label);
        self::assertSame(19.0, $rows[0]->level);
        self::assertEqualsWithDelta(5.0, $rows[0]->gapPercent, 0.0001);
        self::assertSame(7643.14, $rows[0]->underlyingLevel);
        self::assertNull($rows[0]->buyPrice);
        self::assertNull($rows[0]->buyDate);
    }

    public function testSansLimiteSurLeVehiculeIlNYAPasDEcart(): void
    {
        $this->pendingOrders[0]->setVehicleBuyLimit(null);

        $row = $this->strategy()->pendingRows()[0];

        self::assertNull($row->level);
        self::assertNull($row->gapPercent);
        self::assertFalse($row->isReached());
    }

    public function testLePlusHautEstCeluiDuProchainCycle(): void
    {
        self::assertSame(8131.0, $this->strategy()->lastHigh());
        self::assertSame(21.5, $this->strategy()->lastHighVehicle());
    }

    public function testSansCycleEnAttenteIlNYAPasDePlusHaut(): void
    {
        foreach ($this->plan->getCycles() as $cycle) {
            $cycle->setStatus(CycleStatus::RUNNING);
        }

        self::assertNull($this->strategy()->lastHigh());
        self::assertNull($this->strategy()->lastHighVehicle());
    }

    public function testLEntreeEstCelleDuCycleEnCoursALaDatedeSonPlusAncienAchat(): void
    {
        self::assertSame(8000.0, $this->strategy()->entryLevel());
        self::assertEquals(new \DateTimeImmutable('2026-12-02'), $this->strategy()->entryDate());
    }

    public function testSansPositionIlNYAPasDEntree(): void
    {
        $strategy = $this->strategy(tradingLines: []);

        self::assertNull($strategy->entryLevel());
        self::assertNull($strategy->entryDate());
        self::assertSame([], $strategy->heldRows());
    }

    /**
     * @param list<HeldLine>|null $tradingLines
     */
    private function strategy(?array $tradingLines = null): ActiveStrategy
    {
        $date = new \DateTimeImmutable('2026-12-04');
        $quote = new QuoteData($date, 20, 20, 20, 20);
        $valuation = new PlanValuation(
            cash: 5000,
            equity: 6000,
            base: 6000,
            quantity: 40,
            coreQuantity: 0,
            pru: 19.5,
            exposureValue: 800,
            coreValue: 0,
            exposurePercent: 13.3,
            phase: Phase::ONE,
            realizedPnl: 0,
            unrealizedPnl: 0,
        );
        $dashboard = new Dashboard($this->plan, new MarketDay($date, $quote, $quote), $valuation, new CoreSummary([]), $tradingLines ?? $this->tradingLines, $this->pendingOrders);

        return $dashboard->activeStrategy();
    }
}
