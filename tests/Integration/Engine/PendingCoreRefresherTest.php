<?php

declare(strict_types=1);

namespace App\Tests\Integration\Engine;

use App\Engine\CycleOpener;
use App\Engine\PendingCoreRefresher;
use App\Entity\Cycle;
use App\Entity\Execution;
use App\Entity\Line;
use App\Entity\LogEntry;
use App\Enum\CycleStatus;
use App\Enum\ExecutionSide;
use App\Enum\LineStatus;
use App\Enum\LogAction;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Le CORE vise 25 % d'un portefeuille qui reste à 7 500 €, les parts valant leur prix d'achat : 85 parts valent 1 870 €,
 * 86 parts valent 1 892 €.
 */
final class PendingCoreRefresherTest extends EngineTestCase
{
    private PendingCoreRefresher $refresher;
    private CycleOpener $cycleOpener;

    protected function setUp(): void
    {
        parent::setUp();

        $this->refresher = self::getContainer()->get(PendingCoreRefresher::class);
        $this->cycleOpener = self::getContainer()->get(CycleOpener::class);
    }

    #[TestWith([85, true, true], 'CORE à 24,9 % : les ordres restent CORE')]
    #[TestWith([86, true, false], 'CORE à 25,2 % : les ordres passent en trading')]
    #[TestWith([86, false, true], 'parts de trading : le CORE reste vide')]
    public function testLesOrdresSuiventLaPartDuCore(int $heldQuantity, bool $heldAsCore, bool $expectedCore): void
    {
        $cycle = $this->open();
        self::assertSame([true, true, true], $this->each($cycle->getLines(), static fn (Line $line) => $line->isCore()), 'Un plan sans CORE ouvre des lignes CORE.');
        $this->hold($heldQuantity, $heldAsCore);

        $changed = $this->refresh();

        self::assertSame([$expectedCore, $expectedCore, $expectedCore], $this->each($cycle->getLines(), static fn (Line $line) => $line->isCore()));
        self::assertCount($expectedCore ? 0 : 3, $changed);
    }

    public function testJournaliseChaqueOrdreRetire(): void
    {
        $this->open();
        $this->hold(86, true);

        $this->refresh();

        $entries = array_values(array_filter($this->logEntries(), static fn (LogEntry $entry): bool => LogAction::TRAILING_ADJUSTMENT === $entry->getAction()));
        self::assertCount(3, $entries);
        $message = $entries[0]->getMessage();
        self::assertNotNull($message);
        self::assertStringStartsWith('Ordre R1 destiné au trading : le CORE a atteint sa part du plan (cible 25,00 %)', $message);
    }

    public function testNeToucheNiAuxOrdresDeTradingNiAuJournal(): void
    {
        $this->hold(86, true);
        $cycle = $this->open();
        self::assertSame([false, false, false], $this->each($cycle->getLines(), static fn (Line $line) => $line->isCore()), 'Un CORE complet ouvre des lignes de trading.');

        self::assertSame([], $this->refresh());
        self::assertSame([], array_filter($this->logEntries(), static fn (LogEntry $entry): bool => LogAction::TRAILING_ADJUSTMENT === $entry->getAction()));
    }

    public function testUnSecondPassageNeChangeRien(): void
    {
        $this->open();
        $this->hold(86, true);
        $this->refresh();

        self::assertSame([], $this->refresh());
    }

    /**
     * @return list<Line>
     */
    private function refresh(): array
    {
        $this->entityManager->flush();
        $lines = $this->refresher->refresh($this->plan, $this->marketDay());
        $this->entityManager->flush();

        return $lines;
    }

    private function open(): Cycle
    {
        $cycle = $this->cycleOpener->open($this->plan, 8000, $this->marketDay());
        $this->entityManager->flush();

        return $cycle;
    }

    private function hold(int $quantity, bool $isCore): void
    {
        $line = (new Line())->setRank(1)->setUnderlyingBuyLimit('7900')->setStatus(LineStatus::RUNNING)->setIsCore($isCore)->setInitialQuantity($quantity)->setQuantity($quantity);
        $cycle = (new Cycle())->setEntrypoint('7900')->setReferenceHigh('8400')->setStatus(CycleStatus::RUNNING)->setIsActive(false)->addLine($line);
        $this->plan->addCycle($cycle);
        $execution = (new Execution())->setLine($line)->setSide(ExecutionSide::BUY)->setQuantity($quantity)->setPrice('22')->setTradeDate(new \DateTimeImmutable('2026-12-01'));
        $this->entityManager->persist($execution);
        $this->entityManager->flush();
    }
}
