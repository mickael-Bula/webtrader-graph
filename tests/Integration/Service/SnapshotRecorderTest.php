<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Entity\Cycle;
use App\Entity\Execution;
use App\Entity\Instrument;
use App\Entity\Line;
use App\Entity\PortfolioSnapshot;
use App\Entity\TradingPlan;
use App\Entity\TradingPlanSnapshot;
use App\Enum\CycleStatus;
use App\Enum\ExecutionSide;
use App\Enum\InstrumentType;
use App\Enum\LineStatus;
use App\Enum\Phase;
use App\MarketData\QuoteData;
use App\Repository\QuoteRepository;
use App\Service\SnapshotRecorder;
use App\Tests\Integration\Engine\EngineTestCase;

final class SnapshotRecorderTest extends EngineTestCase
{
    public function testEnregistreUnPortefeuilleVide(): void
    {
        $this->record($this->plan, 22);

        $snapshot = $this->portfolioSnapshot();
        self::assertSame('7500.00', $snapshot->getTotalEquity());
        self::assertSame('7500.00', $snapshot->getCashAmount());
        self::assertSame('0.00', $snapshot->getExposurePercent());
        self::assertSame(Phase::ONE, $this->planSnapshot($this->plan)->getPhase());
    }

    /**
     * 100 parts achetées 20 €, dont 40 CORE : elles valent 2 500 € à 25 €, pour un portefeuille de 8 000 €.
     */
    public function testEnregistreLaValeurALaCloture(): void
    {
        $this->hold($this->plan, 40, isCore: true);
        $this->hold($this->plan, 60);

        $this->record($this->plan, 25);

        $portfolio = $this->portfolioSnapshot();
        self::assertSame('2026-12-04', $portfolio->getSnapshotDate()?->format('Y-m-d'));
        self::assertSame('8000.00', $portfolio->getTotalEquity());
        self::assertSame('5500.00', $portfolio->getCashAmount());
        self::assertSame('2500.00', $portfolio->getExposureValue());
        self::assertSame('31.25', $portfolio->getExposurePercent());
        self::assertSame('500.00', $portfolio->getUnrealizedPnl());
        self::assertSame('0.00', $portfolio->getRealizedPnlCumulative());
        self::assertSame('1000.00', $portfolio->getCoreValue());

        $plan = $this->planSnapshot($this->plan);
        self::assertSame('100.00', $plan->getAllocationPercent());
        self::assertSame('2500.00', $plan->getExposureValue());
        self::assertSame('31.25', $plan->getExposurePercent());
        self::assertSame('500.00', $plan->getUnrealizedPnl());
        self::assertSame('1000.00', $plan->getCoreValue());
        self::assertSame(Phase::TWO, $plan->getPhase());
    }

    public function testUneNouvelleValorisationRemplaceCelleDuJour(): void
    {
        $this->hold($this->plan, 100);
        $this->record($this->plan, 20);

        $this->record($this->plan, 25);

        self::assertSame('8000.00', $this->portfolioSnapshot()->getTotalEquity());
        self::assertSame('500.00', $this->planSnapshot($this->plan)->getUnrealizedPnl());
    }

    /**
     * 100 parts de LVC à 25 € et 50 parts de LQQ à 30 €, toutes achetées 20 €.
     */
    public function testLePortefeuilleAdditionneSesPlans(): void
    {
        $lqq = (new Instrument())->setSymbol('LQQ.PA')->setName('LQQ')->setType(InstrumentType::ETF);
        $other = (new TradingPlan())->setVehicle($lqq)->setPositionSize('750.00')->setAllocationPercent('50.00');
        $this->plan->setAllocationPercent('50.00')->getPortfolio()?->addTradingPlan($other);
        $this->entityManager->persist($lqq);
        $this->entityManager->persist($other);
        $this->entityManager->flush();
        $quoteRepository = self::getContainer()->get(QuoteRepository::class);
        $quoteRepository->upsert($lqq, [new QuoteData(new \DateTimeImmutable('2026-12-03'), 30, 30, 30, 30)]);
        $quoteRepository->upsert($this->plan->getVehicle() ?? self::fail(), [$this->marketDay(vehicleClose: 25)->vehicle]);
        $this->hold($this->plan, 100);
        $this->hold($other, 50);

        $this->record($this->plan, 25);

        $portfolio = $this->portfolioSnapshot();
        self::assertSame('4500.00', $portfolio->getCashAmount());
        self::assertSame('4000.00', $portfolio->getExposureValue());
        self::assertSame('8500.00', $portfolio->getTotalEquity());
        self::assertSame('47.06', $portfolio->getExposurePercent());
        self::assertSame('1000.00', $portfolio->getUnrealizedPnl());

        // Le plan ne compte que ses parts, rapportées à la moitié du portefeuille
        $plan = $this->planSnapshot($this->plan);
        self::assertSame('50.00', $plan->getAllocationPercent());
        self::assertSame('2500.00', $plan->getExposureValue());
        self::assertSame('58.82', $plan->getExposurePercent());
        self::assertSame(Phase::THREE, $plan->getPhase());
        self::assertSame(1, $this->entityManager->getRepository(TradingPlanSnapshot::class)->count());
    }

    private function record(TradingPlan $plan, float $vehicleClose): void
    {
        self::getContainer()->get(SnapshotRecorder::class)->record($plan, $this->marketDay(vehicleClose: $vehicleClose));
        $this->entityManager->flush();
    }

    private function hold(TradingPlan $plan, int $quantity, bool $isCore = false): void
    {
        $line = (new Line())->setRank(1)->setUnderlyingBuyLimit('7520')->setStatus(LineStatus::RUNNING)->setIsCore($isCore)->setInitialQuantity($quantity)->setQuantity($quantity);
        $line->addExecution(
            (new Execution())->setSide(ExecutionSide::BUY)->setQuantity($quantity)->setPrice('20')->setTradeDate(new \DateTimeImmutable('2026-12-01')),
        );
        $plan->addCycle((new Cycle())->setEntrypoint('7520')->setReferenceHigh('8000')->setStatus(CycleStatus::RUNNING)->setIsActive(false)->addLine($line));
        $this->entityManager->flush();
    }

    private function portfolioSnapshot(): PortfolioSnapshot
    {
        $snapshots = $this->entityManager->getRepository(PortfolioSnapshot::class)->findAll();
        self::assertCount(1, $snapshots);
        $this->entityManager->refresh($snapshots[0]);

        return $snapshots[0];
    }

    private function planSnapshot(TradingPlan $plan): TradingPlanSnapshot
    {
        $snapshots = $this->entityManager->getRepository(TradingPlanSnapshot::class)->findBy(['tradingPlan' => $plan]);
        self::assertCount(1, $snapshots);
        $this->entityManager->refresh($snapshots[0]);

        return $snapshots[0];
    }
}
