<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Broker\BrokerOrderStateResolver;
use App\Engine\CycleOpener;
use App\Engine\PendingOrderRemover;
use App\Engine\SaleProcessor;
use App\Entity\Cycle;
use App\Entity\Line;
use App\Entity\LogEntry;
use App\Enum\BrokerOrderState;
use App\Enum\CycleOrigin;
use App\Enum\CycleStatus;
use App\Enum\ExecutionSide;
use App\Enum\LineStatus;
use App\Enum\LogAction;
use App\Enum\LogOrigin;
use App\MarketData\QuoteData;
use App\Repository\QuoteRepository;
use App\Service\ManualPosition;
use App\Service\ManualTrade;
use App\Service\PlanValuator;
use App\Service\TradeLogger;
use App\Strategy\SellTargetCalculator;
use App\Tests\Integration\Engine\EngineTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\MockClock;

final class ManualTradeTest extends EngineTestCase
{
    private ManualTrade $manualTrade;

    protected function setUp(): void
    {
        parent::setUp();

        $container = self::getContainer();
        $this->manualTrade = new ManualTrade(
            $container->get(PlanValuator::class),
            $container->get(SellTargetCalculator::class),
            $container->get(QuoteRepository::class),
            $container->get(TradeLogger::class),
            $this->entityManager,
            new MockClock('2026-12-11 10:00:00'),
            $container->get(PendingOrderRemover::class),
        );
    }

    public function testEnregistreUnePositionCoreDansUnCycleManuelClos(): void
    {
        $line = $this->manualTrade->addPosition($this->plan, $this->core());

        $cycle = $line->getCycle();
        self::assertInstanceOf(Cycle::class, $cycle);
        self::assertSame(CycleOrigin::MANUAL, $cycle->getOrigin());
        self::assertSame(CycleStatus::CLOSED, $cycle->getStatus());
        self::assertFalse($cycle->isActive());
        self::assertSame('7600.0000', $cycle->getEntrypoint());
        self::assertSame('2026-06-15', $cycle->getTriggeredOn()?->format('Y-m-d'));
        self::assertSame('2026-06-15', $cycle->getClosedOn()?->format('Y-m-d'));

        self::assertSame(1, $line->getRank());
        self::assertTrue($line->isCore());
        self::assertSame(LineStatus::RUNNING, $line->getStatus());
        self::assertSame(100, $line->getInitialQuantity());
        self::assertSame(100, $line->getQuantity());
        self::assertSame('18.0000', $line->getVehicleBuyLimit());
        self::assertSame('7600.0000', $line->getUnderlyingBuyLimit());
        self::assertNull($line->getVehicleSellTarget());

        self::assertCount(1, $line->getExecutions());
        $execution = $line->getExecutions()->first();
        self::assertNotFalse($execution);
        self::assertSame(ExecutionSide::BUY, $execution->getSide());
        self::assertSame(LogOrigin::USER, $execution->getOrigin());
        self::assertSame('2026-06-15', $execution->getTradeDate()?->format('Y-m-d'));
        self::assertSame(100, $execution->getQuantity());
        self::assertSame('18.0000', $execution->getPrice());
        self::assertSame('7600.0000', $execution->getUnderlyingPrice());
        self::assertSame('0.00', $execution->getExposureBefore());
        self::assertNull($execution->getPhase());

        $entries = $this->logEntries();
        self::assertCount(1, $entries);
        self::assertSame(LogAction::BUY, $entries[0]->getAction());
        self::assertSame(LogOrigin::USER, $entries[0]->getOrigin());
        self::assertSame('2026-06-15', $entries[0]->getMarketDate()?->format('Y-m-d'));
        self::assertSame('Position ajoutée à la main : achat de 100 LVC.PA à 18,00 € le 15/06/2026, en CORE', $entries[0]->getMessage());
    }

    public function testUnePositionDeTradingGardeUneCibleCalculeeEtUnCycleEnCours(): void
    {
        $line = $this->manualTrade->addPosition($this->plan, $this->trading());

        // 20 € × (1 + 10 % × levier 2)
        self::assertSame('24.0000', $line->getVehicleSellTarget());
        self::assertFalse($line->isCore());
        $cycle = $line->getCycle();
        self::assertInstanceOf(Cycle::class, $cycle);
        self::assertSame(CycleStatus::RUNNING, $cycle->getStatus());
        self::assertNull($cycle->getClosedOn());
        self::assertSame('Position ajoutée à la main : achat de 40 LVC.PA à 20,00 € le 01/10/2026, cible 24,00 €', $this->logEntries()[0]->getMessage());
    }

    public function testUneCibleSaisieRemplaceLaCibleCalculee(): void
    {
        $line = $this->manualTrade->addPosition($this->plan, $this->trading(target: 26.5));

        self::assertSame('26.5000', $line->getVehicleSellTarget());
    }

    public function testLePruEtLesEspecesTiennentCompteDesPositionsSaisies(): void
    {
        $this->manualTrade->addPosition($this->plan, $this->core());
        $this->manualTrade->addPosition($this->plan, $this->trading());

        $valuation = self::getContainer()->get(PlanValuator::class)->valuate($this->plan, 21.0, new \DateTimeImmutable('2026-12-11'));

        // 7 500 € - 100 × 18 € - 40 × 20 €
        self::assertSame(4900.0, $valuation->cash);
        self::assertSame(140, $valuation->quantity);
        self::assertSame(100, $valuation->coreQuantity);
        // (1 800 € + 800 €) / 140 parts
        self::assertSame(round(2600 / 140, 4), round((float) $valuation->pru, 4));
    }

    public function testLaSecondePositionEnregistreLExpositionDeLaPremiere(): void
    {
        $this->manualTrade->addPosition($this->plan, $this->core());
        $line = $this->manualTrade->addPosition($this->plan, $this->trading());

        $execution = $line->getExecutions()->first();
        self::assertNotFalse($execution);
        self::assertNotSame('0.00', $execution->getExposureBefore());
    }

    /**
     * @return iterable<string, array{ManualPosition, string}>
     */
    public static function invalidPositions(): iterable
    {
        $date = new \DateTimeImmutable('2026-10-01');

        yield 'quantité nulle' => [new ManualPosition($date, 0, 20.0, 7800.0, false), 'La quantité doit être supérieure à zéro.'];
        yield 'prix nul' => [new ManualPosition($date, 40, 0.0, 7800.0, false), 'Les cours doivent être supérieurs à zéro.'];
        yield 'cours du sous-jacent négatif' => [new ManualPosition($date, 40, 20.0, -1.0, false), 'Les cours doivent être supérieurs à zéro.'];
        yield 'date future' => [new ManualPosition(new \DateTimeImmutable('2026-12-12'), 40, 20.0, 7800.0, false), "La date d'achat ne peut pas être dans le futur."];
        yield 'CORE avec cible' => [new ManualPosition($date, 40, 20.0, 7800.0, true, 25.0), "Une position CORE n'a pas de cible de revente."];
        yield 'cible sous le prix' => [new ManualPosition($date, 40, 20.0, 7800.0, false, 20.0), "La cible de revente doit dépasser le prix d'achat."];
        yield 'espèces insuffisantes' => [new ManualPosition($date, 400, 20.0, 7800.0, true), 'Espèces insuffisantes : 7 500,00 € disponibles pour un achat de 8 000,00 €.'];
    }

    #[DataProvider('invalidPositions')]
    public function testRefuseUneSaisieIncoherente(ManualPosition $position, string $message): void
    {
        try {
            $this->manualTrade->addPosition($this->plan, $position);
            self::fail('La saisie aurait dû être refusée.');
        } catch (\DomainException $exception) {
            self::assertSame($message, $exception->getMessage());
        }

        self::assertSame(0, $this->entityManager->getRepository(Line::class)->count());
        self::assertSame([], $this->logEntries());
    }

    public function testAccepteUnAchatDuJourMeme(): void
    {
        $line = $this->manualTrade->addPosition($this->plan, new ManualPosition(new \DateTimeImmutable('2026-12-11'), 10, 20.0, 7800.0, true));

        self::assertSame(LineStatus::RUNNING, $line->getStatus());
    }

    public function testRefuseUneCibleDejaAtteinteParLeDernierCours(): void
    {
        $this->quote('2026-12-10', 24.0);

        try {
            $this->manualTrade->addPosition($this->plan, $this->trading());
            self::fail('La saisie aurait dû être refusée.');
        } catch (\DomainException $exception) {
            self::assertSame('La cible de revente (24,00 €) est déjà atteinte par le dernier cours (24,00 €) : le moteur vendrait la position dès la prochaine séance. Saisis-la en CORE ou avec une cible plus haute.', $exception->getMessage());
        }

        self::assertSame(0, $this->entityManager->getRepository(Line::class)->count());
    }

    public function testAccepteUneCibleAuDessusDuDernierCours(): void
    {
        $this->quote('2026-12-10', 24.0);

        $line = $this->manualTrade->addPosition($this->plan, $this->trading(target: 24.01));

        self::assertSame('24.0100', $line->getVehicleSellTarget());
    }

    public function testNeTouchePasAuCycleDuMoteur(): void
    {
        $workflowCycle = self::getContainer()->get(CycleOpener::class)->open($this->plan, 8000, $this->marketDay());
        $this->entityManager->flush();
        $upperRange = $this->plan->getUpperRange();
        $buyLimit = $this->plan->getBuyLimit();

        $this->manualTrade->addPosition($this->plan, $this->trading());

        self::assertTrue($workflowCycle->isActive());
        self::assertSame(CycleStatus::WAITING, $workflowCycle->getStatus());
        self::assertSame($upperRange, $this->plan->getUpperRange());
        self::assertSame($buyLimit, $this->plan->getBuyLimit());
    }

    public function testLeMoteurRevendLaPositionDeTradingASaCible(): void
    {
        // 240 parts à 24 € pour 3 100 € d'espèces : plus de 50 % d'exposition, la phase 3 vend la ligne en totalité
        $this->manualTrade->addPosition($this->plan, new ManualPosition(new \DateTimeImmutable('2026-06-15'), 200, 18.0, 7600.0, true));
        $line = $this->manualTrade->addPosition($this->plan, $this->trading());

        $sold = self::getContainer()->get(SaleProcessor::class)->process($this->plan, $this->marketDay(8200, 23.5, date: '2026-12-14', vehicleHigh: 24.2));

        self::assertSame([$line], $sold);
        self::assertSame(LineStatus::CLOSED, $line->getStatus());
    }

    public function testLeMoteurNeRevendPasLaPositionCore(): void
    {
        $this->manualTrade->addPosition($this->plan, $this->core());

        $sold = self::getContainer()->get(SaleProcessor::class)->process($this->plan, $this->marketDay(9000, 30.0, date: '2026-12-14'));

        self::assertSame([], $sold);
    }

    public function testRetireUnOrdreJamaisSaisi(): void
    {
        $cycle = $this->waitingCycle();

        self::assertFalse($this->manualTrade->withdrawOrder($this->rank($cycle, 2)));

        self::assertSame([1, 3], $this->each($cycle->getLines(), static fn (Line $line) => $line->getRank()));
        self::assertSame(2, $this->entityManager->getRepository(Line::class)->count());
        $entries = $this->withdrawals();
        self::assertCount(1, $entries);
        $entry = $entries[0];
        self::assertSame("Ordre d'achat supprimé : 41 LVC.PA à 18,48 € (retiré par l'utilisateur)", $entry->getMessage());
        self::assertSame(LogAction::POSITION_CLEANUP, $entry->getAction());
        self::assertSame(LogOrigin::USER, $entry->getOrigin());
        self::assertSame('2026-12-11', $entry->getMarketDate()?->format('Y-m-d'));
    }

    public function testUnOrdreSaisiResteAAnnulerChezLeCourtier(): void
    {
        $order = $this->rank($this->waitingCycle(), 2)->markPlaced(new \DateTimeImmutable('2027-03-11'));
        $this->entityManager->flush();

        self::assertTrue($this->manualTrade->withdrawOrder($order));

        self::assertSame(LineStatus::CANCELLED, $order->getStatus());
        self::assertSame(BrokerOrderState::TO_CANCEL, self::getContainer()->get(BrokerOrderStateResolver::class)->resolve($order, new \DateTimeImmutable('2026-12-11')));
        self::assertSame("Ordre d'achat à annuler chez le courtier : 41 LVC.PA à 18,48 € (retiré par l'utilisateur)", $this->withdrawals()[0]->getMessage());
    }

    public function testRefuseDeRetirerLeDernierOrdreDuCycleEnAttente(): void
    {
        $cycle = $this->waitingCycle();
        $this->manualTrade->withdrawOrder($this->rank($cycle, 1));
        $this->manualTrade->withdrawOrder($this->rank($cycle, 2));
        $last = $this->rank($cycle, 3);

        self::assertFalse($this->manualTrade->canWithdraw($last));
        try {
            $this->manualTrade->withdrawOrder($last);
            self::fail('Le retrait aurait dû être refusé.');
        } catch (\DomainException $exception) {
            self::assertSame("C'est le dernier ordre du cycle en attente : le moteur en a besoin pour suivre le marché.", $exception->getMessage());
        }

        self::assertSame(LineStatus::WAITING, $last->getStatus());
        self::assertCount(2, $this->withdrawals());
    }

    public function testRefuseDeRetirerUnOrdreQuiNEstPlusEnAttente(): void
    {
        $bought = $this->rank($this->waitingCycle(), 1)->setStatus(LineStatus::RUNNING)->setQuantity(39);
        $this->entityManager->flush();

        self::assertFalse($this->manualTrade->canWithdraw($bought));
        $this->expectExceptionObject(new \DomainException("Cet ordre n'est plus en attente."));

        $this->manualTrade->withdrawOrder($bought);
    }

    public function testLeDernierOrdreDUnCycleDejaDeclenchePeutEtreRetire(): void
    {
        $cycle = $this->waitingCycle()->setStatus(CycleStatus::RUNNING);
        $this->rank($cycle, 1)->setStatus(LineStatus::RUNNING)->setQuantity(39);
        $this->rank($cycle, 2)->setStatus(LineStatus::RUNNING)->setQuantity(41);
        $this->entityManager->flush();
        $last = $this->rank($cycle, 3);

        self::assertTrue($this->manualTrade->canWithdraw($last));
        $this->manualTrade->withdrawOrder($last);

        self::assertSame([1, 2], $this->each($cycle->getLines(), static fn (Line $line) => $line->getRank()));
    }

    /**
     * Cycle ouvert pour une clôture à 8 000 et 22 € : R1 (39 à 19,36 €), R2 (41 à 18,48 €) et R3 (43 à 17,60 €).
     */
    private function waitingCycle(): Cycle
    {
        $cycle = self::getContainer()->get(CycleOpener::class)->open($this->plan, 8000, $this->marketDay());
        $this->entityManager->flush();

        return $cycle;
    }

    /**
     * @return list<LogEntry> Entrées des ordres retirés, sans celles de l'ouverture du cycle
     */
    private function withdrawals(): array
    {
        return array_values(array_filter($this->logEntries(), static fn (LogEntry $entry): bool => LogAction::POSITION_CLEANUP === $entry->getAction()));
    }

    private function rank(Cycle $cycle, int $rank): Line
    {
        foreach ($cycle->getLines() as $line) {
            if ($rank === $line->getRank()) {
                return $line;
            }
        }

        throw new \LogicException(sprintf('Le cycle n\'a pas de ligne de rang %d.', $rank));
    }

    private function core(): ManualPosition
    {
        return new ManualPosition(new \DateTimeImmutable('2026-06-15'), 100, 18.0, 7600.0, true);
    }

    private function trading(?float $target = null): ManualPosition
    {
        return new ManualPosition(new \DateTimeImmutable('2026-10-01'), 40, 20.0, 7800.0, false, $target);
    }

    private function quote(string $date, float $close): void
    {
        $vehicle = $this->plan->getVehicle();
        self::assertNotNull($vehicle);
        self::getContainer()->get(QuoteRepository::class)->upsert($vehicle, [new QuoteData(new \DateTimeImmutable($date), $close, $close, $close, $close)]);
    }
}
