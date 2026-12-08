<?php

declare(strict_types=1);

namespace App\Tests\Integration\Engine;

use App\Engine\CycleOpener;
use App\Engine\LimitRefresher;
use App\Engine\PurchaseOrderCalculator;
use App\Entity\Cycle;
use App\Entity\Line;
use App\Enum\CycleOrigin;
use App\Enum\CycleStatus;
use App\Enum\LineStatus;
use App\Enum\LogAction;
use App\Enum\LogContext;
use App\MarketData\MarketDay;
use App\Repository\LineRepository;
use App\Service\TradeLogger;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Trois ordres en attente, calculés pour une clôture à 8 000 et 22 € : 39 parts à 19,36 €, 41 à 18,48 € et 43 à 17,60 €.
 */
final class LimitRefresherTest extends EngineTestCase
{
    private LimitRefresher $limitRefresher;
    private Cycle $cycle;

    protected function setUp(): void
    {
        parent::setUp();

        $container = self::getContainer();
        $this->limitRefresher = new LimitRefresher(
            $container->get(LineRepository::class),
            $container->get(PurchaseOrderCalculator::class),
            $container->get(TradeLogger::class),
            tolerancePercent: 1,
        );
        $this->cycle = $container->get(CycleOpener::class)->open($this->plan, 8000, $this->marketDay());
        $this->entityManager->flush();
    }

    /**
     * Le CAC n'a pas bougé mais le LVC a dérivé : toutes les limites varient comme lui.
     *
     * @param list<int> $expectedRanks
     */
    #[TestWith([22.0, []], 'aucune dérive')]
    #[TestWith([22.18, []], 'dérive de 0,8 %')]
    #[TestWith([22.3, [1, 2, 3]], 'dérive de 1,4 %')]
    #[TestWith([21.7, [1, 2, 3]], 'dérive de -1,4 %')]
    public function testModifieLesOrdresQuiOntDerive(float $vehicleClose, array $expectedRanks): void
    {
        $lines = $this->refresh($this->marketDay(vehicleClose: $vehicleClose));

        self::assertSame($expectedRanks, $this->each($lines, static fn (Line $line) => $line->getRank()));
    }

    public function testUnEcartEgalALaToleranceSuffit(): void
    {
        // 19,36 € est la limite recalculée : 0,8 % et 1 % d'écart avec l'ordre
        $line = $this->cycle->getLines()->first();
        self::assertInstanceOf(Line::class, $line);
        $line->setVehicleBuyLimit('19.2063');
        self::assertSame([], $this->refresh($this->marketDay()));

        $line->setVehicleBuyLimit('20.0000');
        $line->setUnderlyingBuyLimit('7672.7273');
        // 22 x (1 - 2 x 4,0909 %) = 20,20 €, soit 1 % de plus
        self::assertSame([$line], $this->refresh($this->marketDay()));
        self::assertSame('20.2000', $line->getVehicleBuyLimit());
    }

    public function testRecalculeLaLimiteEtLaQuantite(): void
    {
        $this->refresh($this->marketDay(vehicleClose: 20));

        $this->entityManager->clear();
        $cycle = $this->entityManager->find(Cycle::class, $this->cycle->getId());
        self::assertNotNull($cycle);
        self::assertSame(['17.6000', '16.8000', '16.0000'], $this->each($cycle->getLines(), static fn (Line $line) => $line->getVehicleBuyLimit()));
        self::assertSame([43, 45, 47], $this->each($cycle->getLines(), static fn (Line $line) => $line->getInitialQuantity()));
        self::assertSame([0, 0, 0], $this->each($cycle->getLines(), static fn (Line $line) => $line->getQuantity()));
    }

    public function testModifieLesOrdresDUnCycleRemonteMemeSansDerive(): void
    {
        // Une dérive de 0,8 % ne suffit pas sans nouveau plus haut
        $lines = $this->refresh($this->marketDay(vehicleClose: 22.18), $this->cycle);

        self::assertCount(3, $lines);
    }

    public function testNeModifiePasUnOrdreDontLaLimiteEstIdentique(): void
    {
        self::assertSame([], $this->refresh($this->marketDay(), $this->cycle));
    }

    public function testActualiseLesLignesRestantesDUnCycleEntame(): void
    {
        $this->cycle->setStatus(CycleStatus::RUNNING);
        foreach ($this->cycle->getLines() as $line) {
            if (1 === $line->getRank()) {
                $line->setStatus(LineStatus::RUNNING)->setQuantity(39);
            }
        }

        $lines = $this->refresh($this->marketDay(vehicleClose: 20));

        self::assertSame([2, 3], $this->each($lines, static fn (Line $line) => $line->getRank()));
        self::assertSame(['7360.0000', '7200.0000'], $this->each($lines, static fn (Line $line) => $line->getUnderlyingBuyLimit()));
    }

    public function testNeModifiePasUnOrdreManuel(): void
    {
        $this->cycle->setOrigin(CycleOrigin::MANUAL);

        self::assertSame([], $this->refresh($this->marketDay(vehicleClose: 20)));
    }

    public function testJournaliseLesOrdresAModifier(): void
    {
        $lines = $this->refresh($this->marketDay(vehicleClose: 20, date: '2026-12-07'));

        $entries = $this->logEntries();
        self::assertCount(6, $entries);
        $entry = $entries[3];
        self::assertSame(LogAction::TRAILING_ADJUSTMENT, $entry->getAction());
        self::assertSame(LogContext::WAITING, $entry->getContext());
        self::assertSame("Ordre d'achat à modifier : 43 LVC.PA à 17,60 € (au lieu de 39 à 19,36 €)", $entry->getMessage());
        self::assertSame('2026-12-07', $entry->getMarketDate()?->format('Y-m-d'));
        self::assertSame($lines[0], $entry->getLine());
        self::assertSame('19.3600', $entry->getPayload()['formerVehicleBuyLimit'] ?? null);
        self::assertSame('17.6000', $entry->getPayload()['vehicleBuyLimit'] ?? null);
    }

    /**
     * @return list<Line>
     */
    private function refresh(MarketDay $marketDay, ?Cycle $raisedCycle = null): array
    {
        $this->entityManager->flush();
        $lines = $this->limitRefresher->refresh($this->plan, $marketDay, $raisedCycle);
        $this->entityManager->flush();

        return $lines;
    }
}
