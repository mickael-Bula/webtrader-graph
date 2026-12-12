<?php

declare(strict_types=1);

namespace App\Tests\Integration\Broker;

use App\Broker\BrokerOrderStateResolver;
use App\Broker\OrderPlacement;
use App\Engine\CycleOpener;
use App\Entity\Cycle;
use App\Entity\Line;
use App\Entity\LogEntry;
use App\Enum\LineStatus;
use App\Enum\LogAction;
use App\Enum\LogOrigin;
use App\Repository\LineRepository;
use App\Service\TradeLogger;
use App\Tests\Integration\Engine\EngineTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Nous sommes le 10 décembre 2026. Trois ordres en attente : 39 parts à 19,36 €, 41 à 18,48 € et 43 à 17,60 €.
 */
final class OrderPlacementTest extends EngineTestCase
{
    private OrderPlacement $orderPlacement;
    private Cycle $cycle;

    protected function setUp(): void
    {
        parent::setUp();

        $container = self::getContainer();
        $this->orderPlacement = new OrderPlacement(
            $container->get(BrokerOrderStateResolver::class),
            $container->get(LineRepository::class),
            $container->get(TradeLogger::class),
            $this->entityManager,
            new MockClock('2026-12-10 18:50:00'),
            validityMonths: 3,
        );
        $this->cycle = $container->get(CycleOpener::class)->open($this->plan, 8000, $this->marketDay());
        $this->entityManager->flush();
    }

    public function testProposeUneValiditeDeTroisMois(): void
    {
        self::assertSame('2027-03-10', $this->orderPlacement->defaultExpiry()->format('Y-m-d'));
    }

    public function testEnregistreLOrdreSaisiEtLeJournalise(): void
    {
        $order = $this->order(1);

        self::assertTrue($this->orderPlacement->markPlaced($order, new \DateTimeImmutable('2027-03-10')));

        self::assertSame('19.3600', $order->getPlacedVehicleLimit());
        self::assertSame(39, $order->getPlacedQuantity());
        self::assertSame('2027-03-10', $order->getExpiresAt()?->format('Y-m-d'));
        $entry = $this->lastEntry();
        self::assertSame(LogAction::PENDING_ORDER_CREATE, $entry->getAction());
        self::assertSame(LogOrigin::USER, $entry->getOrigin());
        self::assertSame("Ordre d'achat saisi chez le courtier : 39 LVC.PA à 19,36 €, valable jusqu'au 10/03/2027", $entry->getMessage());
        self::assertSame('2026-12-10', $entry->getMarketDate()?->format('Y-m-d'));
        self::assertSame($order, $entry->getLine());
    }

    public function testRenouvelerUnOrdreRemplaceSaDateDeValidite(): void
    {
        $order = $this->order(1)->markPlaced(new \DateTimeImmutable('2026-12-31'));

        $this->orderPlacement->markPlaced($order, new \DateTimeImmutable('2027-03-31'));

        self::assertSame('2027-03-31', $order->getExpiresAt()?->format('Y-m-d'));
    }

    public function testRefuseUneDateDeValiditeDejaPassee(): void
    {
        $this->expectExceptionObject(new \DomainException('La date de validité est déjà passée.'));

        $this->orderPlacement->markPlaced($this->order(1), new \DateTimeImmutable('2026-12-09'));
    }

    /**
     * Un formulaire envoyé deux fois : l'ordre déjà à jour garde sa saisie, sans nouvelle entrée au journal.
     */
    public function testUnOrdreDejaAJourEstLaisseTelQuel(): void
    {
        $order = $this->order(1)->markPlaced(new \DateTimeImmutable('2027-06-30'));
        $this->entityManager->flush();
        $entries = $this->entityManager->getRepository(LogEntry::class)->count([]);

        self::assertFalse($this->orderPlacement->markPlaced($order, new \DateTimeImmutable('2027-03-10')));

        self::assertSame('2027-06-30', $order->getExpiresAt()?->format('Y-m-d'));
        self::assertSame($entries, $this->entityManager->getRepository(LogEntry::class)->count([]));
    }

    public function testRefuseDeSaisirUnOrdreAAnnuler(): void
    {
        $order = $this->order(2)->markPlaced(new \DateTimeImmutable('2027-03-10'))->setStatus(LineStatus::CANCELLED);
        $this->entityManager->flush();

        $this->expectExceptionObject(new \DomainException("Cet ordre n'est pas à saisir chez le courtier."));

        $this->orderPlacement->markPlaced($order, new \DateTimeImmutable('2027-03-10'));
    }

    /**
     * R1 est à jour, R2 à modifier et R3 jamais saisi : seuls R2 et R3 sont confirmés.
     */
    public function testConfirmeEnUneFoisLesOrdresQuiLeDemandent(): void
    {
        $this->order(1)->markPlaced(new \DateTimeImmutable('2027-06-30'));
        $this->order(2)->markPlaced(new \DateTimeImmutable('2027-06-30'))->setVehicleBuyLimit('18.0000');
        $this->entityManager->flush();

        $count = $this->orderPlacement->markAllPlaced($this->plan, new \DateTimeImmutable('2027-03-10'));

        self::assertSame(2, $count);
        self::assertSame('2027-06-30', $this->order(1)->getExpiresAt()?->format('Y-m-d'));
        self::assertSame(['18.0000', '2027-03-10'], [$this->order(2)->getPlacedVehicleLimit(), $this->order(2)->getExpiresAt()?->format('Y-m-d')]);
        self::assertSame('2027-03-10', $this->order(3)->getExpiresAt()?->format('Y-m-d'));
    }

    public function testConfirmeLAnnulationDUnOrdreSaisi(): void
    {
        $order = $this->order(2)->markPlaced(new \DateTimeImmutable('2027-03-10'))->setStatus(LineStatus::CANCELLED);
        $this->entityManager->flush();

        $this->orderPlacement->confirmCancellation($order);

        self::assertNull($order->getPlacedQuantity());
        self::assertNull($order->getExpiresAt());
        self::assertSame(LineStatus::CANCELLED, $order->getStatus());
        $entry = $this->lastEntry();
        self::assertSame(LogAction::POSITION_CLEANUP, $entry->getAction());
        self::assertSame(LogOrigin::USER, $entry->getOrigin());
        self::assertSame("Ordre d'achat annulé chez le courtier : 41 LVC.PA à 18,48 €", $entry->getMessage());
    }

    public function testRefuseDAnnulerUnOrdreQuiNEstPasAAnnuler(): void
    {
        $this->expectExceptionObject(new \DomainException("Cet ordre n'est pas à annuler chez le courtier."));

        $this->orderPlacement->confirmCancellation($this->order(1));
    }

    private function order(int $rank): Line
    {
        foreach ($this->cycle->getLines() as $line) {
            if ($rank === $line->getRank()) {
                return $line;
            }
        }

        self::fail(sprintf('La ligne %d est absente.', $rank));
    }

    private function lastEntry(): LogEntry
    {
        $entries = $this->logEntries();

        return $entries[\count($entries) - 1] ?? self::fail('Le journal est vide.');
    }
}
