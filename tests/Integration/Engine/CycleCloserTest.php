<?php

declare(strict_types=1);

namespace App\Tests\Integration\Engine;

use App\Engine\CycleCloser;
use App\Entity\Cycle;
use App\Entity\Line;
use App\Enum\CycleStatus;
use App\Enum\LineStatus;
use App\Enum\LogAction;
use App\Enum\LogContext;
use App\Repository\CycleRepository;
use App\Service\TradeLogger;
use PHPUnit\Framework\Attributes\TestWith;

final class CycleCloserTest extends EngineTestCase
{
    private CycleCloser $cycleCloser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cycleCloser = new CycleCloser(self::getContainer()->get(CycleRepository::class), self::getContainer()->get(TradeLogger::class));
    }

    /**
     * @param list<array{LineStatus, bool}> $lines Statut de chaque ligne, et si elle est CORE
     */
    #[TestWith([[[LineStatus::CLOSED, false]], true], 'trading vendu')]
    #[TestWith([[[LineStatus::CLOSED, false], [LineStatus::RUNNING, true]], true], 'trading vendu et CORE conservé')]
    #[TestWith([[[LineStatus::RUNNING, true], [LineStatus::RUNNING, true]], true], 'CORE seul')]
    #[TestWith([[[LineStatus::CLOSED, false], [LineStatus::CANCELLED, false]], true], 'ordre annulé')]
    #[TestWith([[[LineStatus::CLOSED, false], [LineStatus::RUNNING, false]], false], 'trading en cours')]
    #[TestWith([[[LineStatus::CLOSED, false], [LineStatus::WAITING, false]], false], 'ordre en attente')]
    #[TestWith([[[LineStatus::RUNNING, true], [LineStatus::WAITING, true]], false], 'ordre CORE en attente')]
    public function testClotureUnCycleQuiNAPlusRienATraiter(array $lines, bool $expected): void
    {
        $cycle = $this->addCycle(CycleStatus::RUNNING, $lines);

        self::assertSame($expected ? [$cycle] : [], $this->close());

        $this->entityManager->clear();
        $saved = $this->entityManager->find(Cycle::class, $cycle->getId());
        self::assertSame($expected ? CycleStatus::CLOSED : CycleStatus::RUNNING, $saved?->getStatus());
        self::assertSame($expected ? '2026-12-07' : null, $saved->getClosedOn()?->format('Y-m-d'));
    }

    public function testNeClotureNiUnCycleEnAttenteNiUnCycleDejaCloture(): void
    {
        $waiting = $this->addCycle(CycleStatus::WAITING, [[LineStatus::WAITING, false]]);
        $closed = $this->addCycle(CycleStatus::CLOSED, [[LineStatus::CLOSED, false]]);

        self::assertSame([], $this->close());
        self::assertSame(CycleStatus::WAITING, $waiting->getStatus());
        self::assertNull($closed->getClosedOn());
    }

    public function testNeClotureQueLesCyclesTermines(): void
    {
        $first = $this->addCycle(CycleStatus::RUNNING, [[LineStatus::CLOSED, false]]);
        $this->addCycle(CycleStatus::RUNNING, [[LineStatus::RUNNING, false]]);
        $third = $this->addCycle(CycleStatus::RUNNING, [[LineStatus::RUNNING, true]]);

        self::assertSame([$first, $third], $this->close());
        self::assertSame([], $this->close());
    }

    public function testJournaliseLaCloture(): void
    {
        $cycle = $this->addCycle(CycleStatus::RUNNING, [[LineStatus::CLOSED, false]]);

        $this->close();

        $entries = $this->logEntries();
        self::assertCount(1, $entries);
        self::assertSame(LogAction::POSITION_CLEANUP, $entries[0]->getAction());
        self::assertSame(LogContext::CLOSED, $entries[0]->getContext());
        self::assertSame('Cycle clôturé (plus haut de 8 000,00)', $entries[0]->getMessage());
        self::assertSame($cycle, $entries[0]->getCycle());
    }

    /**
     * @return list<Cycle>
     */
    private function close(): array
    {
        $cycles = $this->cycleCloser->close($this->plan, $this->marketDay(date: '2026-12-07'));
        $this->entityManager->flush();

        return $cycles;
    }

    /**
     * @param list<array{LineStatus, bool}> $lines
     */
    private function addCycle(CycleStatus $status, array $lines): Cycle
    {
        $cycle = (new Cycle())->setEntrypoint('7520')->setReferenceHigh('8000')->setStatus($status)->setIsActive(CycleStatus::WAITING === $status);
        foreach ($lines as $index => [$lineStatus, $isCore]) {
            $cycle->addLine((new Line())->setRank($index + 1)->setUnderlyingBuyLimit('7520')->setStatus($lineStatus)->setIsCore($isCore));
        }
        $this->plan->addCycle($cycle);
        $this->entityManager->persist($cycle);
        $this->entityManager->flush();

        return $cycle;
    }
}
