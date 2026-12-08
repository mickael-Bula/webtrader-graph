<?php

declare(strict_types=1);

namespace App\Tests\Integration\Engine;

use App\Engine\CycleOpener;
use App\Engine\TrailingProcessor;
use App\Entity\Cycle;
use App\Entity\Line;
use App\Enum\CycleStatus;
use App\Enum\LogAction;
use App\Enum\LogContext;
use App\MarketData\MarketDay;
use App\Repository\CycleRepository;
use App\Service\TradeLogger;
use App\Strategy\GridCalculator;

/**
 * Cycle en attente, calculé à partir d'un plus haut de 8 000.
 */
final class TrailingProcessorTest extends EngineTestCase
{
    private TrailingProcessor $trailingProcessor;
    private Cycle $cycle;

    protected function setUp(): void
    {
        parent::setUp();

        $container = self::getContainer();
        $this->trailingProcessor = new TrailingProcessor(
            $container->get(CycleRepository::class),
            new GridCalculator(),
            $container->get(TradeLogger::class),
        );
        $this->cycle = $container->get(CycleOpener::class)->open($this->plan, 8000, $this->marketDay());
        $this->entityManager->flush();
    }

    public function testRemonteLesSeuils(): void
    {
        self::assertSame($this->cycle, $this->process($this->marketDay(underlyingHigh: 8100)));

        $this->reload();
        self::assertSame('8100.0000', $this->cycle->getReferenceHigh());
        self::assertSame('7614.0000', $this->cycle->getEntrypoint());
        self::assertSame('8100.0000', $this->cycle->getTradingPlan()?->getUpperRange());
        self::assertSame('7614.0000', $this->cycle->getTradingPlan()->getBuyLimit());
        self::assertSame(['7614.0000', '7452.0000', '7290.0000'], $this->each($this->cycle->getLines(), static fn (Line $line) => $line->getUnderlyingBuyLimit()));
    }

    public function testLaisseLesLimitesDuVehiculeInchangees(): void
    {
        $this->process($this->marketDay(underlyingHigh: 8100));

        $this->reload();
        self::assertSame(['19.3600', '18.4800', '17.6000'], $this->each($this->cycle->getLines(), static fn (Line $line) => $line->getVehicleBuyLimit()));
    }

    public function testJournaliseLeNouveauPlusHaut(): void
    {
        $this->process($this->marketDay(underlyingHigh: 8100));

        $entries = $this->logEntries();
        $entry = end($entries);
        self::assertNotFalse($entry);
        self::assertSame(LogAction::TRAILING_ADJUSTMENT, $entry->getAction());
        self::assertSame(LogContext::ENTRYPOINT, $entry->getContext());
        self::assertSame('Nouveau plus haut : 8 100,00', $entry->getMessage());
        self::assertSame('8000.0000', $entry->getPayload()['formerReferenceHigh'] ?? null);
        self::assertNull($entry->getLine());
    }

    public function testNeFaitRienSansNouveauPlusHaut(): void
    {
        self::assertNull($this->process($this->marketDay(underlyingHigh: 8000)));

        $this->reload();
        self::assertSame('8000.0000', $this->cycle->getReferenceHigh());
    }

    public function testNeRemontePasUnCycleDejaAchete(): void
    {
        $this->cycle->setStatus(CycleStatus::RUNNING)->setTriggeredOn(new \DateTimeImmutable('2026-12-01'));
        $this->entityManager->flush();

        self::assertNull($this->process($this->marketDay(underlyingHigh: 8100)));
    }

    public function testNeRemontePasLeNouveauCycleLeJourDeLAchatDuPrecedent(): void
    {
        $this->cycle->setStatus(CycleStatus::RUNNING)->setIsActive(false)->setTriggeredOn(new \DateTimeImmutable('2026-12-07'));
        $this->entityManager->flush();
        $newCycle = self::getContainer()->get(CycleOpener::class)->open($this->plan, 7520, $this->marketDay(7500, 19, date: '2026-12-07'));
        $this->entityManager->flush();

        self::assertNull($this->process($this->marketDay(7500, 19, 7700, '2026-12-07')));
        self::assertSame($newCycle, $this->process($this->marketDay(7600, 19.5, 7650, '2026-12-08')));
        self::assertSame('7650.0000', $newCycle->getReferenceHigh());
        self::assertSame('8000.0000', $this->cycle->getReferenceHigh());
    }

    private function process(MarketDay $marketDay): ?Cycle
    {
        $cycle = $this->trailingProcessor->process($this->plan, $marketDay);
        $this->entityManager->flush();

        return $cycle;
    }

    private function reload(): void
    {
        $id = $this->cycle->getId();
        $this->entityManager->clear();
        $cycle = $this->entityManager->find(Cycle::class, $id);
        self::assertNotNull($cycle);
        $this->cycle = $cycle;
    }
}
