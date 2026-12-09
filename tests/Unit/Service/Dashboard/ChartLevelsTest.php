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
use App\Service\Dashboard\CoreSummary;
use App\Service\Dashboard\Dashboard;
use App\Service\Dashboard\HeldLine;
use App\Service\PlanValuation;
use PHPUnit\Framework\TestCase;

/**
 * Cycle entamé (plus haut de 8 650) : une ligne de trading R1, une ligne CORE R2 et un ordre R3 en attente.
 * Prochain cycle (plus haut de 8 131) : un ordre R1 en attente.
 */
final class ChartLevelsTest extends TestCase
{
    private TradingPlan $plan;
    private HeldLine $trading;
    private HeldLine $core;

    /** @var list<Line> */
    private array $pendingOrders;

    protected function setUp(): void
    {
        $cac = (new Instrument())->setSymbol('^FCHI')->setName('CAC')->setType(InstrumentType::INDEX);
        $lvc = (new Instrument())->setSymbol('LVC.PA')->setName('LVC')->setType(InstrumentType::ETF)->setUnderlying($cac);
        $this->plan = (new TradingPlan())->setVehicle($lvc);

        $running = (new Cycle())->setReferenceHigh('8650')->setStatus(CycleStatus::RUNNING);
        $next = (new Cycle())->setReferenceHigh('8131')->setStatus(CycleStatus::WAITING);
        $this->plan->addCycle($running)->addCycle($next);

        $date = new \DateTimeImmutable('2026-12-04');
        $tradingLine = (new Line())->setRank(1)->setUnderlyingBuyLimit('7958')->setVehicleSellTarget('25.5000');
        $coreLine = (new Line())->setRank(2)->setIsCore(true)->setUnderlyingBuyLimit('7000');
        $running->addLine($tradingLine)->addLine($coreLine);
        $this->trading = new HeldLine($tradingLine, $date, 21.25, 22);
        $this->core = new HeldLine($coreLine, $date, 17.5, 22);

        $this->pendingOrders = [
            (new Line())->setRank(3)->setUnderlyingBuyLimit('7785')->setVehicleBuyLimit('20.2400'),
            (new Line())->setRank(1)->setUnderlyingBuyLimit('7643.14')->setVehicleBuyLimit('19.6400'),
        ];
        $running->addLine($this->pendingOrders[0]);
        $next->addLine($this->pendingOrders[1]);
    }

    public function testEnModeOrdresTraceLePlusHautDuProchainCycleEtLesOrdresEnAttente(): void
    {
        $levels = $this->levels()['pending'];

        self::assertSame([
            ['price' => 8131.0, 'title' => 'Plus haut', 'style' => 'reference'],
            ['price' => 7785.0, 'title' => 'Achat R3', 'style' => 'trigger'],
            ['price' => 7643.14, 'title' => 'Achat R1', 'style' => 'trigger'],
        ], $levels['^FCHI']);
        self::assertSame([
            ['price' => 20.24, 'title' => 'Achat R3', 'style' => 'trigger'],
            ['price' => 19.64, 'title' => 'Achat R1', 'style' => 'trigger'],
            ['price' => 20.5, 'title' => 'PRU', 'style' => 'pru'],
        ], $levels['LVC.PA']);
    }

    public function testEnModePositionsTraceLAchatEtLaCibleDesLignesDeTrading(): void
    {
        $levels = $this->levels()['held'];

        self::assertSame([
            ['price' => 7958.0, 'title' => 'Achat R1', 'style' => 'reference'],
        ], $levels['^FCHI']);
        self::assertSame([
            ['price' => 21.25, 'title' => 'Achat R1', 'style' => 'reference'],
            ['price' => 25.5, 'title' => 'Cible R1', 'style' => 'trigger'],
            ['price' => 20.5, 'title' => 'PRU', 'style' => 'pru'],
        ], $levels['LVC.PA']);
    }

    public function testNeTracePasLesLignesCore(): void
    {
        $prices = array_column(array_merge(...array_values($this->levels()['held'])), 'price');

        self::assertNotContains(7000.0, $prices);
        self::assertNotContains(17.5, $prices);
    }

    public function testSansPositionIlNYAPasDePru(): void
    {
        $levels = $this->levels(quantity: 0, tradingLines: []);

        self::assertSame([], $levels['held']);
        self::assertNotContains('PRU', array_column($levels['pending']['LVC.PA'], 'title'));
    }

    public function testSansCycleEnAttenteIlNYAPasDePlusHaut(): void
    {
        foreach ($this->plan->getCycles() as $cycle) {
            $cycle->setStatus(CycleStatus::RUNNING);
        }

        self::assertNotContains('Plus haut', array_column($this->levels()['pending']['^FCHI'], 'title'));
    }

    public function testUnVehiculeSansSousJacentPorteTousLesNiveaux(): void
    {
        $this->plan->getVehicle()?->setUnderlying(null);

        $levels = $this->levels()['pending'];

        self::assertSame(['LVC.PA'], array_keys($levels));
        self::assertCount(6, $levels['LVC.PA']);
    }

    /**
     * @param list<HeldLine>|null $tradingLines
     *
     * @return array{pending: array<string, list<array{price: float, title: string, style: string}>>, held: array<string, list<array{price: float, title: string, style: string}>>}
     */
    private function levels(int $quantity = 60, ?array $tradingLines = null): array
    {
        $date = new \DateTimeImmutable('2026-12-04');
        $quote = new QuoteData($date, 22, 22, 22, 22);
        $valuation = new PlanValuation(
            cash: 5000,
            equity: 6320,
            base: 6320,
            quantity: $quantity,
            coreQuantity: 0,
            pru: 0 === $quantity ? null : 20.5,
            exposureValue: $quantity * 22,
            coreValue: 0,
            exposurePercent: $quantity * 22 / 6320 * 100,
            phase: Phase::ONE,
            realizedPnl: 0,
            unrealizedPnl: 0,
        );
        $dashboard = new Dashboard($this->plan, new MarketDay($date, $quote, $quote), $valuation, new CoreSummary([$this->core]), $tradingLines ?? [$this->trading], $this->pendingOrders);

        return $dashboard->chartLevels()->jsonSerialize();
    }
}
