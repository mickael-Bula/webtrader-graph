<?php

declare(strict_types=1);

namespace App\Tests\Integration\Engine;

use App\Engine\CycleOpener;
use App\Engine\LimitRefresher;
use App\Engine\PositionSizer;
use App\Engine\PurchaseOrderCalculator;
use App\Entity\Cycle;
use App\Entity\Line;
use App\Entity\LogEntry;
use App\Enum\CycleOrigin;
use App\Enum\CycleStatus;
use App\Enum\LineStatus;
use App\Enum\LogAction;
use App\Enum\LogContext;
use App\Enum\PositionSizing;
use App\MarketData\MarketDay;
use App\Repository\LineRepository;
use App\Service\TradeLogger;
use App\Strategy\ThresholdTooFarException;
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
            $container->get(PositionSizer::class),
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

    /**
     * Passé à 5 % de 7 500 €, soit 375 € : 21 parts à 17,60 €, 22 à 16,80 € et 23 à 16 €.
     */
    public function testEnPourcentageRecalculeLaQuantiteAvecLaLimite(): void
    {
        $this->plan->setPositionSizing(PositionSizing::PERCENT);

        $lines = $this->refresh($this->marketDay(vehicleClose: 20));

        self::assertSame(['17.6000', '16.8000', '16.0000'], $this->each($lines, static fn (Line $line) => $line->getVehicleBuyLimit()));
        self::assertSame([21, 22, 23], $this->each($lines, static fn (Line $line) => $line->getInitialQuantity()));
    }

    /**
     * Sans dérive de la limite, un ordre calculé sur 750 € garde sa quantité, même si la ligne ne vaut plus que 375 €.
     */
    public function testEnPourcentageUneVariationDuPortefeuilleSeuleNeModifiePasLesOrdres(): void
    {
        $this->plan->setPositionSizing(PositionSizing::PERCENT);

        self::assertSame([], $this->refresh($this->marketDay(vehicleClose: 22.18)));
        self::assertSame([39, 41, 43], $this->each($this->cycle->getLines(), static fn (Line $line) => $line->getInitialQuantity()));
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

    /**
     * À 14 560, la limite de R3 (seuil à 7 200) n'est plus calculable, avec un levier 2. Elle le redevient à 14 300.
     */
    public function testLaisseUnOrdreTropLointainTelQuelJusquACeQueSaLimiteSoitDeNouveauCalculable(): void
    {
        $lines = $this->refresh($this->marketDay(14560, 66));

        self::assertSame([1, 2], $this->each($lines, static fn (Line $line) => $line->getRank()));
        self::assertSame(['2.1800', '0.7300', '17.6000'], $this->each($this->cycle->getLines(), static fn (Line $line) => $line->getVehicleBuyLimit()));
        self::assertSame(43, $this->cycle->getLines()->last() ? $this->cycle->getLines()->last()->getInitialQuantity() : null);
        // Trois ordres créés et deux recalculés : l'ordre laissé tel quel n'est pas journalisé
        self::assertCount(5, $this->logEntries());

        $lines = $this->refresh($this->marketDay(14300, 66, date: '2026-12-07'));

        self::assertSame([1, 2, 3], $this->each($lines, static fn (Line $line) => $line->getRank()));
        self::assertSame('0.4600', $lines[2]->getVehicleBuyLimit());
    }

    /**
     * Des seuils qui viennent de remonter sont proches du cours : une limite incalculable viendrait d'un mauvais réglage.
     */
    public function testRefuseUneLimiteIncalculableSurUnCycleRemonte(): void
    {
        $this->expectException(ThresholdTooFarException::class);

        $this->refresh($this->marketDay(14560, 66), $this->cycle);
    }

    public function testUnMontantFixeTropPetitBloqueToujoursLeRecalcul(): void
    {
        $this->plan->setPositionSize('5.00');

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage("ne permet pas d'acheter une part");
        $this->refresh($this->marketDay(vehicleClose: 20));
    }

    public function testJournaliseUnOrdreRecalculeQuiNAPasEteSaisi(): void
    {
        $lines = $this->refresh($this->marketDay(vehicleClose: 20, date: '2026-12-07'));

        $entries = $this->logEntries();
        self::assertCount(6, $entries);
        $entry = $entries[3];
        self::assertSame(LogAction::TRAILING_ADJUSTMENT, $entry->getAction());
        self::assertSame(LogContext::WAITING, $entry->getContext());
        self::assertSame("Ordre d'achat recalculé, à saisir : 43 LVC.PA à 17,60 € (au lieu de 39 à 19,36 €)", $entry->getMessage());
        self::assertSame('2026-12-07', $entry->getMarketDate()?->format('Y-m-d'));
        self::assertSame($lines[0], $entry->getLine());
        self::assertSame('19.3600', $entry->getPayload()['formerVehicleBuyLimit'] ?? null);
        self::assertSame('17.6000', $entry->getPayload()['vehicleBuyLimit'] ?? null);
        self::assertFalse($entry->getPayload()['placed'] ?? null);
    }

    public function testUnOrdreSaisiEstAModifierChezLeCourtier(): void
    {
        $this->firstLine()->markPlaced(new \DateTimeImmutable('2027-03-04'));

        $this->refresh($this->marketDay(vehicleClose: 20, date: '2026-12-07'));

        $entry = $this->firstLineEntry();
        self::assertSame("Ordre d'achat à modifier chez le courtier : 43 LVC.PA à 17,60 € (saisi : 39 à 19,36 €)", $entry->getMessage());
        self::assertTrue($entry->getPayload()['placed'] ?? null);
    }

    public function testUnOrdreSaisiPuisExpireEstASaisirDeNouveau(): void
    {
        // Valable jusqu'au 4 décembre : le courtier l'a supprimé avant la séance du 7
        $this->firstLine()->markPlaced(new \DateTimeImmutable('2026-12-04'));

        $this->refresh($this->marketDay(vehicleClose: 20, date: '2026-12-07'));

        self::assertSame("Ordre d'achat recalculé, à saisir : 43 LVC.PA à 17,60 € (au lieu de 39 à 19,36 €)", $this->firstLineEntry()->getMessage());
    }

    /**
     * Le LVC baisse à 20 €, puis revient à 22 € : l'ordre recalculé retrouve les valeurs saisies.
     */
    public function testUnOrdreRevenuALOrdreSaisiNEstPlusAModifier(): void
    {
        $this->firstLine()->markPlaced(new \DateTimeImmutable('2027-03-04'));
        $this->refresh($this->marketDay(vehicleClose: 20, date: '2026-12-07'));

        $this->refresh($this->marketDay(vehicleClose: 22, date: '2026-12-08'));

        self::assertSame("Ordre d'achat revenu à l'ordre saisi : 39 LVC.PA à 19,36 €, rien à modifier chez le courtier", $this->firstLineEntry()->getMessage());
        self::assertFalse($this->firstLine()->differsFromPlacement());
    }

    /**
     * Passé à 5 % de 7 500 €, soit 375 € : 19 parts à 19,36 €, 20 à 18,48 € et 21 à 17,60 €. Les limites ne changent pas.
     */
    public function testUnChangementDeTailleRecalculeLaQuantiteSeule(): void
    {
        $this->plan->setPositionSizing(PositionSizing::PERCENT);

        $lines = $this->requantify();

        self::assertSame([1, 2, 3], $this->each($lines, static fn (Line $line) => $line->getRank()));
        self::assertSame([19, 20, 21], $this->each($lines, static fn (Line $line) => $line->getInitialQuantity()));
        self::assertSame(['19.3600', '18.4800', '17.6000'], $this->each($lines, static fn (Line $line) => $line->getVehicleBuyLimit()));
        self::assertSame("Ordre d'achat recalculé, à saisir : 19 LVC.PA à 19,36 € (au lieu de 39 à 19,36 €)", $this->firstLineEntry()->getMessage());
    }

    public function testUnChangementDeTailleSignaleLesOrdresSaisis(): void
    {
        $this->firstLine()->markPlaced(new \DateTimeImmutable('2027-03-04'));
        $this->plan->setPositionSize('1500.00');

        $this->requantify();

        self::assertSame("Ordre d'achat à modifier chez le courtier : 77 LVC.PA à 19,36 € (saisi : 39 à 19,36 €)", $this->firstLineEntry()->getMessage());
    }

    public function testUneTailleInchangeeNeModifieRien(): void
    {
        self::assertSame([], $this->requantify());
    }

    public function testUnChangementDeTailleNeModifiePasUnOrdreManuel(): void
    {
        $this->cycle->setOrigin(CycleOrigin::MANUAL);
        $this->plan->setPositionSize('1500.00');

        self::assertSame([], $this->requantify());
    }

    public function testUnMontantFixeTropPetitEstRefuse(): void
    {
        $this->plan->setPositionSize('5.00');

        $this->expectException(\DomainException::class);
        $this->requantify();
    }

    private function firstLine(): Line
    {
        foreach ($this->cycle->getLines() as $line) {
            if (1 === $line->getRank()) {
                return $line;
            }
        }

        self::fail('La ligne 1 est absente.');
    }

    /**
     * Dernière entrée du journal portant sur la ligne 1.
     */
    private function firstLineEntry(): LogEntry
    {
        $entries = array_values(array_filter($this->logEntries(), fn (LogEntry $entry): bool => $entry->getLine() === $this->firstLine() && LogAction::TRAILING_ADJUSTMENT === $entry->getAction()));

        return $entries[\count($entries) - 1] ?? self::fail("La ligne 1 n'a pas été recalculée.");
    }

    /**
     * @return list<Line>
     */
    private function requantify(): array
    {
        $this->entityManager->flush();
        $lines = $this->limitRefresher->requantify($this->plan, $this->marketDay());
        $this->entityManager->flush();

        return $lines;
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
