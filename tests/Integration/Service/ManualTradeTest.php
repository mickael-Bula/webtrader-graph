<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Broker\BrokerageFeeCalculator;
use App\Broker\BrokerOrderStateResolver;
use App\Engine\CycleOpener;
use App\Engine\PendingCoreRefresher;
use App\Engine\PendingOrderRemover;
use App\Engine\PurchaseProcessor;
use App\Engine\SaleProcessor;
use App\Engine\SaleRecorder;
use App\Entity\Cycle;
use App\Entity\Execution;
use App\Entity\Instrument;
use App\Entity\Line;
use App\Entity\LogEntry;
use App\Entity\TradingPlan;
use App\Enum\BrokerOrderState;
use App\Enum\CycleOrigin;
use App\Enum\CycleStatus;
use App\Enum\ExecutionSide;
use App\Enum\InstrumentType;
use App\Enum\LineStatus;
use App\Enum\LogAction;
use App\Enum\LogOrigin;
use App\Enum\Phase;
use App\MarketData\QuoteData;
use App\Repository\LineRepository;
use App\Repository\QuoteRepository;
use App\Service\ManualPosition;
use App\Service\ManualSale;
use App\Service\ManualTrade;
use App\Service\PlanValuation;
use App\Service\PlanValuator;
use App\Service\SaleRecalculator;
use App\Service\TradeLogger;
use App\Strategy\SellTargetCalculator;
use App\Tests\Integration\Engine\EngineTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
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
            $container->get(SaleRecorder::class),
            $container->get(LineRepository::class),
            $container->get(SaleRecalculator::class),
            $container->get(BrokerageFeeCalculator::class),
            $container->get(PendingCoreRefresher::class),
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
        yield 'espèces insuffisantes' => [new ManualPosition($date, 400, 20.0, 7800.0, true), 'Espèces insuffisantes : 7 500,00 € disponibles pour un achat de 8 007,20 €, frais compris.'];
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
     * A1 puis A2, du même cycle d'achat : A2 rejoint le cycle de A1 au premier rang libre.
     */
    public function testUnePositionRejointUnCycleManuelAuPremierRangLibre(): void
    {
        $a1 = $this->manualTrade->addPosition($this->plan, $this->a1());
        $cycle = $a1->getCycle();
        self::assertInstanceOf(Cycle::class, $cycle);

        $a2 = $this->manualTrade->addPosition($this->plan, $this->a2($cycle));

        self::assertSame($cycle, $a2->getCycle());
        self::assertSame([1, 2], [$a1->getRank(), $a2->getRank()]);
        self::assertSame(CycleStatus::RUNNING, $cycle->getStatus());
        self::assertFalse($cycle->isActive());
        self::assertSame(['2026-09-09', '8229.0000', '8229.0000'], [$cycle->getTriggeredOn()?->format('Y-m-d'), $cycle->getEntrypoint(), $cycle->getReferenceHigh()]);
        self::assertSame('Position ajoutée à la main : achat de 20 LVC.PA à 42,93 € le 15/09/2026, R2 du cycle du 09/09/2026, cible 51,51 €', $this->logEntries()[1]->getMessage());
        self::assertSame(1, $this->entityManager->getRepository(Cycle::class)->count(['origin' => CycleOrigin::MANUAL]));
    }

    public function testUnRangChoisiEstGarde(): void
    {
        $a1 = $this->manualTrade->addPosition($this->plan, $this->a1());
        $cycle = $a1->getCycle();
        self::assertInstanceOf(Cycle::class, $cycle);

        self::assertSame(3, $this->manualTrade->addPosition($this->plan, $this->a2($cycle, rank: 3))->getRank());
    }

    public function testUnNouveauCyclePeutCommencerAUnAutreRang(): void
    {
        $line = $this->manualTrade->addPosition($this->plan, $this->a2(rank: 2));

        self::assertSame(2, $line->getRank());
        self::assertSame('Position ajoutée à la main : achat de 20 LVC.PA à 42,93 € le 15/09/2026, R2, cible 51,51 €', $this->logEntries()[0]->getMessage());
    }

    /**
     * A2 saisi d'abord au rang 2, puis A1 au rang 1 : le cycle commence à l'achat de A1, à son cours du CAC.
     */
    public function testUnRang1PlusAncienFixeLeDebutDuCycle(): void
    {
        $a2 = $this->manualTrade->addPosition($this->plan, $this->a2(rank: 2));
        $cycle = $a2->getCycle();
        self::assertInstanceOf(Cycle::class, $cycle);

        $this->manualTrade->addPosition($this->plan, $this->a1($cycle));

        self::assertSame(['2026-09-09', '8229.0000', '8229.0000'], [$cycle->getTriggeredOn()?->format('Y-m-d'), $cycle->getEntrypoint(), $cycle->getReferenceHigh()]);
    }

    public function testRefuseUnRangDejaPris(): void
    {
        $a1 = $this->manualTrade->addPosition($this->plan, $this->a1());
        $cycle = $a1->getCycle();
        self::assertInstanceOf(Cycle::class, $cycle);

        try {
            $this->manualTrade->addPosition($this->plan, $this->a2($cycle, rank: 1));
            self::fail('Le rang devait être refusé.');
        } catch (\DomainException $exception) {
            self::assertSame('Le rang 1 est déjà pris dans ce cycle.', $exception->getMessage());
        }
        self::assertCount(1, $cycle->getLines());
    }

    public function testRefuseLeCycleEnAttenteDuMoteur(): void
    {
        $this->expectExceptionObject(new \DomainException('Seul un cycle manuel en cours de ce plan peut recevoir une position.'));

        $this->manualTrade->addPosition($this->plan, $this->a2($this->waitingCycle()));
    }

    public function testRefuseUnCycleManuelClos(): void
    {
        $coreCycle = $this->manualTrade->addPosition($this->plan, $this->core())->getCycle();
        self::assertInstanceOf(Cycle::class, $coreCycle);

        $this->expectExceptionObject(new \DomainException('Seul un cycle manuel en cours de ce plan peut recevoir une position.'));

        $this->manualTrade->addPosition($this->plan, $this->a2($coreCycle));
    }

    public function testRefuseLeCycleDUnAutrePlan(): void
    {
        // Un portefeuille n'a qu'un plan par véhicule
        $otherVehicle = (new Instrument())->setSymbol('CL2.PA')->setName('CL2')->setType(InstrumentType::ETF)->setLeverage('2.00');
        $otherPlan = (new TradingPlan())->setVehicle($otherVehicle)->setPositionSize('750.00');
        ($this->plan->getPortfolio() ?? self::fail())->addTradingPlan($otherPlan);
        $this->entityManager->persist($otherVehicle);
        $this->entityManager->persist($otherPlan);
        $this->entityManager->flush();
        $otherCycle = $this->manualTrade->addPosition($otherPlan, $this->a1())->getCycle();
        self::assertInstanceOf(Cycle::class, $otherCycle);

        $this->expectExceptionObject(new \DomainException('Seul un cycle manuel en cours de ce plan peut recevoir une position.'));

        $this->manualTrade->addPosition($this->plan, $this->a2($otherCycle));
    }

    public function testUnePositionCoreNeChoisitNiCycleNiRang(): void
    {
        $this->expectExceptionObject(new \DomainException('Une position CORE a son propre cycle : ni cycle ni rang à choisir.'));

        $this->manualTrade->addPosition($this->plan, new ManualPosition(new \DateTimeImmutable('2026-06-15'), 100, 18.0, 7600.0, true, rank: 2));
    }

    public function testRefuseUnRangNul(): void
    {
        $this->expectExceptionObject(new \DomainException('Le rang doit être supérieur à zéro.'));

        $this->manualTrade->addPosition($this->plan, $this->a2(rank: 0));
    }

    /**
     * CORE de 100 parts à 18 € et ligne de trading de 40 parts à 20 € : PRU de 2 600 € / 140 parts.
     */
    public function testVendUneLigneDeTradingHorsStrategie(): void
    {
        $this->manualTrade->addPosition($this->plan, $this->core());
        $line = $this->manualTrade->addPosition($this->plan, $this->trading());

        $this->manualTrade->sellLine($line, $this->sale(40));

        self::assertSame(LineStatus::CLOSED, $line->getStatus());
        self::assertSame(0, $line->getQuantity());
        self::assertSame(40, $line->getSoldQuantity());

        $execution = $line->getExecutions()->last();
        self::assertNotFalse($execution);
        self::assertSame(ExecutionSide::SELL, $execution->getSide());
        self::assertSame(LogOrigin::USER, $execution->getOrigin());
        self::assertSame('2026-12-10', $execution->getTradeDate()?->format('Y-m-d'));
        self::assertSame(40, $execution->getQuantity());
        self::assertSame('21.5000', $execution->getPrice());
        self::assertSame('8100.0000', $execution->getUnderlyingPrice());
        // Plus-value au PRU global : 40 × (21,50 € - 2 600 € / 140)
        self::assertSame('18.5714', $execution->getPruBefore());
        self::assertSame(number_format(40 * (21.5 - 2600 / 140), 2, '.', ''), $execution->getRealizedPnl());
        $phase = $execution->getPhase();
        self::assertNotNull($phase);
        self::assertNotNull($execution->getExposureBefore());

        $entry = $this->logEntries()[2];
        self::assertSame(LogAction::SELL, $entry->getAction());
        self::assertSame(LogOrigin::USER, $entry->getOrigin());
        self::assertSame('2026-12-10', $entry->getMarketDate()?->format('Y-m-d'));
        self::assertSame(sprintf('Vente hors stratégie de 40 LVC.PA à 21,50 € (phase %d)', $phase->value), $entry->getMessage());

        // 7 500 € - 1 800 € - 800 € + 40 × 21,50 €
        $valuation = self::getContainer()->get(PlanValuator::class)->valuate($this->plan, 21.5, new \DateTimeImmutable('2026-12-11'));
        self::assertSame(5760.0, $valuation->cash);
        self::assertSame(100, $valuation->quantity);
    }

    public function testUneVentePartielleGardeLeResteEtSaCible(): void
    {
        $line = $this->manualTrade->addPosition($this->plan, $this->trading());

        $this->manualTrade->sellLine($line, $this->sale(15));

        self::assertSame(LineStatus::RUNNING, $line->getStatus());
        self::assertSame(25, $line->getQuantity());
        self::assertSame(15, $line->getSoldQuantity());
        self::assertSame('24.0000', $line->getVehicleSellTarget());
        self::assertSame(25, self::getContainer()->get(PlanValuator::class)->valuate($this->plan, 21.5, new \DateTimeImmutable('2026-12-11'))->quantity);
    }

    /**
     * Une vente de l'utilisateur ne signifie pas un rebond du marché : la stratégie garde les ordres suivants du cycle.
     */
    public function testGardeLesOrdresEnAttenteDuCycle(): void
    {
        // CORE déjà constitué : le moteur achète des lignes de trading
        $this->manualTrade->addPosition($this->plan, new ManualPosition(new \DateTimeImmutable('2026-06-15'), 150, 18.0, 7600.0, true));
        $cycle = $this->waitingCycle();
        // R1 (limite 19,36 €) est acheté, R2 et R3 restent en attente
        self::getContainer()->get(PurchaseProcessor::class)->process($this->plan, $this->marketDay(7600, 19.3, date: '2026-12-07', vehicleLow: 19.2));
        $this->entityManager->flush();
        $r1 = $this->rank($cycle, 1);
        self::assertSame([LineStatus::RUNNING, false], [$r1->getStatus(), $r1->isCore()]);

        $this->manualTrade->sellLine($r1, $this->sale($r1->getQuantity(), date: '2026-12-09'));

        self::assertSame(LineStatus::CLOSED, $r1->getStatus());
        self::assertSame([LineStatus::WAITING, LineStatus::WAITING], [$this->rank($cycle, 2)->getStatus(), $this->rank($cycle, 3)->getStatus()]);
        self::assertSame(CycleStatus::RUNNING, $cycle->getStatus());
    }

    /**
     * Le CORE de mars est vendu avant celui de juin, même saisi après lui.
     */
    public function testVendLeCoreDuPlusAncienAuPlusRecent(): void
    {
        $june = $this->manualTrade->addPosition($this->plan, $this->core());
        $march = $this->manualTrade->addPosition($this->plan, new ManualPosition(new \DateTimeImmutable('2026-03-02'), 50, 19.0, 7700.0, true));

        $this->manualTrade->sellCore($this->plan, $this->sale(120));

        self::assertSame([LineStatus::CLOSED, 0, 50], [$march->getStatus(), $march->getQuantity(), $march->getSoldQuantity()]);
        self::assertSame([LineStatus::RUNNING, 30, 70], [$june->getStatus(), $june->getQuantity(), $june->getSoldQuantity()]);
        $sales = array_values(array_filter($this->logEntries(), static fn (LogEntry $entry): bool => LogAction::SELL === $entry->getAction()));
        self::assertCount(2, $sales);
        self::assertStringStartsWith('Vente hors stratégie de 50 LVC.PA du CORE à 21,50 €', (string) $sales[0]->getMessage());
        self::assertStringStartsWith('Vente hors stratégie de 70 LVC.PA du CORE à 21,50 €', (string) $sales[1]->getMessage());
        self::assertSame([LogOrigin::USER, LogOrigin::USER], [$sales[0]->getOrigin(), $sales[1]->getOrigin()]);
    }

    /**
     * Seules les lignes CORE vendues doivent avoir été achetées avant la vente.
     */
    /**
     * 8 lignes d'une part, 0,04 € de frais : arrondir chaque part à 0,01 € en répartirait 0,07 €, et la dernière ligne
     * aurait des frais négatifs, que la base refuse.
     */
    public function testRepartitLesFraisDUneVenteCoreSansFraisNegatifs(): void
    {
        $lines = [];
        for ($day = 1; $day <= 8; ++$day) {
            $lines[] = $this->manualTrade->addPosition($this->plan, new ManualPosition(new \DateTimeImmutable(sprintf('2026-03-%02d', $day)), 1, 19.0, 7700.0, true, fees: 0.0));
        }

        $this->manualTrade->sellCore($this->plan, $this->sale(8, fees: 0.04));

        $fees = [];
        foreach ($lines as $line) {
            foreach ($line->getExecutions() as $execution) {
                if (ExecutionSide::SELL === $execution->getSide()) {
                    $fees[] = (float) $execution->getFees();
                }
            }
        }
        self::assertCount(8, $fees);
        self::assertSame([], array_filter($fees, static fn (float $fee): bool => $fee < 0));
        self::assertEqualsWithDelta(0.04, array_sum($fees), 1e-9);
    }

    public function testUneVenteDuCoreNeDependQueDesLignesVendues(): void
    {
        $june = $this->manualTrade->addPosition($this->plan, $this->core());
        $november = $this->manualTrade->addPosition($this->plan, new ManualPosition(new \DateTimeImmutable('2026-11-02'), 50, 19.0, 7700.0, true));

        $this->manualTrade->sellCore($this->plan, $this->sale(60, date: '2026-07-01'));

        self::assertSame([40, 50], [$june->getQuantity(), $november->getQuantity()]);
    }

    /**
     * @return iterable<string, array{ManualSale, string}>
     */
    public static function invalidSales(): iterable
    {
        $date = new \DateTimeImmutable('2026-12-10');
        yield 'quantité nulle' => [new ManualSale($date, 0, 21.5, 8100), 'La quantité doit être supérieure à zéro.'];
        yield 'plus que la ligne' => [new ManualSale($date, 41, 21.5, 8100), 'La ligne ne détient que 40 parts.'];
        yield 'prix nul' => [new ManualSale($date, 10, 0, 8100), 'Les cours doivent être supérieurs à zéro.'];
        yield 'date future' => [new ManualSale(new \DateTimeImmutable('2026-12-12'), 10, 21.5, 8100), 'La date de vente ne peut pas être dans le futur.'];
        yield "avant l'achat" => [new ManualSale(new \DateTimeImmutable('2026-09-30'), 10, 21.5, 8100), "La date de vente précède l'achat des parts vendues, le 01/10/2026."];
    }

    #[DataProvider('invalidSales')]
    public function testRefuseUneVenteIncoherente(ManualSale $sale, string $message): void
    {
        $line = $this->manualTrade->addPosition($this->plan, $this->trading());

        try {
            $this->manualTrade->sellLine($line, $sale);
            self::fail('La vente devait être refusée.');
        } catch (\DomainException $exception) {
            self::assertSame($message, $exception->getMessage());
        }
        self::assertSame([40, 0], [$line->getQuantity(), $line->getSoldQuantity()]);
    }

    public function testRefuseDeVendreUneLigneCoreCommeUneLigneDeTrading(): void
    {
        $line = $this->manualTrade->addPosition($this->plan, $this->core());

        $this->expectExceptionObject(new \DomainException('Les parts CORE se vendent par quantité, depuis la ligne du CORE.'));

        $this->manualTrade->sellLine($line, $this->sale(10));
    }

    public function testRefuseDeVendreUneLigneDejaVendue(): void
    {
        $line = $this->manualTrade->addPosition($this->plan, $this->trading());
        $this->manualTrade->sellLine($line, $this->sale(40));

        $this->expectExceptionObject(new \DomainException("Cette ligne n'est plus détenue."));

        $this->manualTrade->sellLine($line, $this->sale(1));
    }

    public function testRefuseDeVendrePlusQueLeCore(): void
    {
        $this->manualTrade->addPosition($this->plan, $this->core());

        $this->expectExceptionObject(new \DomainException('Le CORE ne détient que 100 parts.'));

        $this->manualTrade->sellCore($this->plan, $this->sale(101));
    }

    public function testRefuseDeVendreLeCoreAvantSonAchat(): void
    {
        $this->manualTrade->addPosition($this->plan, $this->core());

        $this->expectExceptionObject(new \DomainException("La date de vente précède l'achat des parts vendues, le 15/06/2026."));

        $this->manualTrade->sellCore($this->plan, $this->sale(10, date: '2026-06-14'));
    }

    public function testCorrigeLePrixDUnAchatDuMoteurEtSaCible(): void
    {
        // Sans part CORE à constituer, le moteur achète une ligne de trading
        $this->plan->setCoreTargetPercent('0.00');
        $line = $this->rank($this->waitingCycle(), 1);
        self::getContainer()->get(PurchaseProcessor::class)->process($this->plan, $this->marketDay(7520, 19.36, date: '2026-12-07'));
        self::assertSame('23.2300', $line->getVehicleSellTarget());

        $correction = $this->manualTrade->correctPurchasePrice($line, 19.31);

        self::assertSame('19.3100', $this->purchase($line)->getPrice());
        self::assertSame('23.1700', $line->getVehicleSellTarget());
        // La limite reste celle de l'ordre calculé par le moteur
        self::assertSame('19.3600', $line->getVehicleBuyLimit());
        self::assertSame([19.36, 19.31, 23.23, 23.17], [$correction->formerPrice, $correction->price, $correction->formerTarget, $correction->target]);
        self::assertTrue($correction->isTargetChanged());
        self::assertFalse($correction->isTargetReached);

        $valuation = $this->valuate(20.0);
        // Les 1,90 € de frais enregistrés à l'achat ne changent pas
        self::assertSame('1.90', $this->purchase($line)->getFees());
        self::assertEqualsWithDelta(7500 - 39 * 19.31 - 1.90, $valuation->cash, 0.001);
        self::assertEqualsWithDelta(19.31 + 1.90 / 39, $valuation->pru, 0.0001);

        $entry = $this->lastEntry();
        self::assertSame([LogAction::BUY, LogOrigin::USER], [$entry->getAction(), $entry->getOrigin()]);
        self::assertSame('2026-12-11', $entry->getMarketDate()?->format('Y-m-d'));
        self::assertSame("Prix d'achat corrigé : 39 LVC.PA du 07/12/2026, 19,36 € → 19,31 €, cible 23,23 € → 23,17 €", $entry->getMessage());
    }

    public function testLaLimiteDUnePositionManuelleSuitSonPrixCorrige(): void
    {
        $line = $this->manualTrade->addPosition($this->plan, $this->trading());

        $this->manualTrade->correctPurchasePrice($line, 20.125);

        self::assertSame(['20.1250', '20.1250'], [$this->purchase($line)->getPrice(), $line->getVehicleBuyLimit()]);
        self::assertSame("Prix d'achat corrigé : 40 LVC.PA du 01/10/2026, 20,00 € → 20,125 €, cible 24,00 € → 24,15 €", $this->lastEntry()->getMessage());
    }

    public function testCorrigeLePrixDUnePositionCoreSansLuiDonnerDeCible(): void
    {
        $line = $this->manualTrade->addPosition($this->plan, $this->core());

        $correction = $this->manualTrade->correctPurchasePrice($line, 17.5);

        self::assertNull($line->getVehicleSellTarget());
        self::assertFalse($correction->isTargetChanged());
        self::assertSame("Prix d'achat corrigé : 100 LVC.PA du 15/06/2026, 18,00 € → 17,50 €", $this->lastEntry()->getMessage());
    }

    public function testGardeUneCibleSaisieALaMain(): void
    {
        $line = $this->manualTrade->addPosition($this->plan, $this->trading(target: 26.5));

        $correction = $this->manualTrade->correctPurchasePrice($line, 19.5);

        self::assertSame('26.5000', $line->getVehicleSellTarget());
        self::assertFalse($correction->isTargetChanged());
    }

    public function testRecalculeUneCibleSaisieQuiNeDepassePlusLePrix(): void
    {
        $line = $this->manualTrade->addPosition($this->plan, $this->trading(target: 21.0));

        $this->manualTrade->correctPurchasePrice($line, 21.0);

        self::assertSame('25.2000', $line->getVehicleSellTarget());
    }

    /**
     * Le CORE à 18 € et 40 parts à 20 € donnent un PRU de 18,5714 € ; à 21,40 €, il passe à 18,9714 €.
     */
    public function testRecalculeLesVentesPosterieuresEtLaCibleDuReste(): void
    {
        $this->manualTrade->addPosition($this->plan, $this->core());
        $line = $this->manualTrade->addPosition($this->plan, $this->trading());
        $this->manualTrade->sellLine($line, $this->sale(10));
        $sale = $line->getExecutions()->last();
        self::assertNotFalse($sale);
        self::assertSame(['18.5714', '29.29'], [$sale->getPruBefore(), $sale->getRealizedPnl()]);
        $phase = $sale->getPhase();

        $this->manualTrade->correctPurchasePrice($line, 21.4);

        self::assertSame(['18.9714', '25.29'], [$sale->getPruBefore(), $sale->getRealizedPnl()]);
        self::assertSame($phase, $sale->getPhase());
        self::assertSame([30, '25.6800'], [$line->getQuantity(), $line->getVehicleSellTarget()]);
        // La plus-value enregistrée rejoint celle que le plan recalcule
        self::assertEqualsWithDelta(25.29, $this->valuate(21.0)->realizedPnl, 0.005);
    }

    public function testNeRecalculePasUneVenteAnterieureALAchatCorrige(): void
    {
        $this->manualTrade->addPosition($this->plan, $this->core());
        $this->manualTrade->sellCore($this->plan, $this->sale(10, date: '2026-07-01'));
        $line = $this->manualTrade->addPosition($this->plan, $this->trading());

        $this->manualTrade->correctPurchasePrice($line, 21.4);

        self::assertSame(0, $this->lastEntry()->getPayload()['recalculatedSales'] ?? null);
    }

    /**
     * CORE de 100 parts à 18 €, dont 10 vendues le 1er juillet au PRU de 18 € ; 40 parts à 20 € saisies ensuite, mais
     * achetées le 20 juin : le PRU de la vente devient 18,5714 €, comme si l'achat avait été saisi à temps.
     */
    public function testUnAchatAntidateRecalculeLesVentesQuiLeSuivent(): void
    {
        $this->manualTrade->addPosition($this->plan, $this->core());
        $this->manualTrade->sellCore($this->plan, $this->sale(10, date: '2026-07-01'));
        $sale = $this->lastSale();
        self::assertSame(['18.0000', '35.00'], [$sale->getPruBefore(), $sale->getRealizedPnl()]);
        $phase = $sale->getPhase();

        $this->manualTrade->addPosition($this->plan, new ManualPosition(new \DateTimeImmutable('2026-06-20'), 40, 20.0, 7800.0, false, fees: 0.0));

        self::assertSame(['18.5714', '29.29'], [$sale->getPruBefore(), $sale->getRealizedPnl()]);
        self::assertSame($phase, $sale->getPhase());
        self::assertSame(1, $this->lastEntry()->getPayload()['recalculatedSales'] ?? null);
        self::assertStringContainsString('1 vente recalculée', (string) $this->lastEntry()->getMessage());
        // La plus-value enregistrée rejoint celle que le plan recalcule
        self::assertEqualsWithDelta(29.29, $this->valuate(21.0)->realizedPnl, 0.005);
    }

    public function testUnAchatPosterieurALaVenteNeLaRecalculePas(): void
    {
        $this->manualTrade->addPosition($this->plan, $this->core());
        $this->manualTrade->sellCore($this->plan, $this->sale(10, date: '2026-07-01'));
        $sale = $this->lastSale();

        $this->manualTrade->addPosition($this->plan, $this->trading());

        self::assertSame(['18.0000', '35.00'], [$sale->getPruBefore(), $sale->getRealizedPnl()]);
        self::assertSame(0, $this->lastEntry()->getPayload()['recalculatedSales'] ?? null);
        self::assertStringNotContainsString('recalculée', (string) $this->lastEntry()->getMessage());
    }

    /**
     * À date égale, l'ordre de saisie départage : un achat saisi après une vente du même jour est rangé après elle.
     */
    public function testUnAchatDuJourDeLaVenteSaisiApresElleNeLaRecalculePas(): void
    {
        $this->manualTrade->addPosition($this->plan, $this->core());
        $this->manualTrade->sellCore($this->plan, $this->sale(10, date: '2026-07-01'));
        $sale = $this->lastSale();

        $this->manualTrade->addPosition($this->plan, new ManualPosition(new \DateTimeImmutable('2026-07-01'), 40, 20.0, 7800.0, false, fees: 0.0));

        self::assertSame(['18.0000', '35.00'], [$sale->getPruBefore(), $sale->getRealizedPnl()]);
        self::assertSame(0, $this->lastEntry()->getPayload()['recalculatedSales'] ?? null);
    }

    /**
     * Capital de 7 500 €. 40 parts à 18 € le 1er septembre (L1), puis 160 parts à 22 € le 15 octobre (L2) : le PRU actuel
     * est de 21,20 €. Dix parts de L1 sont vendues à 21 € le 20 septembre, saisies après coup.
     */
    public function testUneVenteAntidateeUtiliseLePruLaPhaseEtLExpositionDeSaDate(): void
    {
        $l1 = $this->addTradingLine('2026-09-01', 40, 18.0);
        $this->addTradingLine('2026-10-15', 160, 22.0);

        $this->manualTrade->sellLine($l1, $this->antedatedSale(10, '2026-09-20'));

        $sale = $this->lastSale();
        // Au 20 septembre, le plan détient 40 parts à 18 € : 10 × (21 − 18) = 30 € (21,20 € donnerait −2 €)
        self::assertSame(['18.0000', '30.00'], [$sale->getPruBefore(), $sale->getRealizedPnl()]);
        // 840 € de parts pour 7 620 € de valeur (6 780 € d'espèces) : 11,02 %, phase 1 ; aujourd'hui, 56 %, phase 3
        self::assertSame([Phase::ONE, '11.02'], [$sale->getPhase(), $sale->getExposureBefore()]);
        self::assertSame(Phase::THREE, $this->valuate(21.0)->phase);
        self::assertEqualsWithDelta(30.0, $this->valuate(21.0)->realizedPnl, 0.005);
    }

    /**
     * Même situation, avec une vente de 10 parts de L2 à 23 € le 1er novembre, enregistrée avant : son PRU était de 21,20 €.
     * La vente antidatée retire 10 parts de L1 avant l'achat de L2 : le PRU du 15 octobre devient 4 060 € / 190 parts.
     */
    public function testUneVenteAntidateeRecalculeLesVentesEnregistreesApresElle(): void
    {
        $l1 = $this->addTradingLine('2026-09-01', 40, 18.0);
        $l2 = $this->addTradingLine('2026-10-15', 160, 22.0);
        $this->manualTrade->sellLine($l2, new ManualSale(new \DateTimeImmutable('2026-11-01'), 10, 23.0, 8100.0, 0.0));
        $later = $this->lastSale();
        self::assertSame(['21.2000', '18.00'], [$later->getPruBefore(), $later->getRealizedPnl()]);
        $phase = $later->getPhase();

        $this->manualTrade->sellLine($l1, $this->antedatedSale(10, '2026-09-20'));

        self::assertSame(['21.3684', '16.32'], [$later->getPruBefore(), $later->getRealizedPnl()]);
        self::assertSame($phase, $later->getPhase());
        $entry = $this->lastEntry();
        self::assertSame(1, $entry->getPayload()['recalculatedSales'] ?? null);
        self::assertSame('Vente antidatée du 20/09/2026 : PRU et plus-value de 1 vente postérieure recalculés', $entry->getMessage());
        // La plus-value enregistrée rejoint celle que le plan recalcule : 30 € + 16,32 €
        self::assertEqualsWithDelta(46.32, $this->valuate(23.0)->realizedPnl, 0.005);
    }

    public function testUneVenteNonAntidateeNeRecalculeRienEtNeJournaliseQueLaVente(): void
    {
        $l1 = $this->addTradingLine('2026-09-01', 40, 18.0);
        $this->addTradingLine('2026-10-15', 160, 22.0);

        $this->manualTrade->sellLine($l1, new ManualSale(new \DateTimeImmutable('2026-11-01'), 10, 21.0, 8100.0, 0.0));

        $sale = $this->lastSale();
        self::assertSame(['21.2000', '-2.00'], [$sale->getPruBefore(), $sale->getRealizedPnl()]);
        self::assertStringStartsWith('Vente hors stratégie de 10 LVC.PA', (string) $this->lastEntry()->getMessage());
    }

    /**
     * Une vente de CORE antidatée utilise aussi la situation de sa date, et ne recalcule pas les ventes de son propre ordre.
     */
    public function testUneVenteCoreAntidateeUtiliseLaSituationDeSaDate(): void
    {
        $this->manualTrade->addPosition($this->plan, new ManualPosition(new \DateTimeImmutable('2026-03-02'), 50, 19.0, 7700.0, true, fees: 0.0));
        $this->manualTrade->addPosition($this->plan, new ManualPosition(new \DateTimeImmutable('2026-06-15'), 50, 17.0, 7600.0, true, fees: 0.0));

        // Au 1er avril, seules les 50 parts de mars sont détenues, à 19 € ; le PRU de ce jour-là est donc 19 €, pas 18 €
        $this->manualTrade->sellCore($this->plan, new ManualSale(new \DateTimeImmutable('2026-04-01'), 20, 21.0, 8100.0, 0.0));

        $sale = $this->lastSale();
        self::assertSame(['19.0000', '40.00'], [$sale->getPruBefore(), $sale->getRealizedPnl()]);
        self::assertSame(0, $this->lastEntry()->getPayload()['recalculatedSales'] ?? 0);
    }

    /**
     * L'exposition enregistrée avec un achat antidaté est celle de sa date ; les espèces restent vérifiées à l'état actuel.
     */
    public function testUnAchatAntidateEnregistreLExpositionDeSaDate(): void
    {
        $this->addTradingLine('2026-09-01', 40, 18.0);
        $this->addTradingLine('2026-10-15', 160, 22.0);

        $line = $this->addTradingLine('2026-09-10', 40, 19.0);

        // Au 10 septembre : 40 parts de L1 à 19 € = 760 € pour 7 540 € de valeur ; aujourd'hui, plus de 50 %
        self::assertSame('10.08', $this->manualTrade->findPurchase($line)?->getExposureBefore());
    }

    public function testUneLigneVendueGardeSaCible(): void
    {
        $line = $this->manualTrade->addPosition($this->plan, $this->trading());
        $this->manualTrade->sellLine($line, $this->sale(40));

        $this->manualTrade->correctPurchasePrice($line, 19.5);

        self::assertSame('24.0000', $line->getVehicleSellTarget());
        $sale = $line->getExecutions()->last();
        self::assertNotFalse($sale);
        self::assertSame(['19.5000', '80.00'], [$sale->getPruBefore(), $sale->getRealizedPnl()]);
    }

    public function testLeReliquatCorrigeLAchatDeSaLigneDOrigine(): void
    {
        $line = $this->manualTrade->addPosition($this->plan, $this->trading());
        $this->manualTrade->sellLine($line, $this->sale(33));
        // Même résultat qu'une vente du moteur en phase 2 : les 7 parts restantes passent dans une ligne CORE
        $line->setQuantity(0)->setStatus(LineStatus::CLOSED);
        $remainder = (new Line())->setParentLine($line)->setIsCore(true)->setStatus(LineStatus::RUNNING)
            ->setUnderlyingBuyLimit('7800.0000')->setInitialQuantity(7)->setQuantity(7);
        $line->getCycle()?->addLine($remainder);
        $this->entityManager->persist($remainder);
        $this->entityManager->flush();

        $this->manualTrade->correctPurchasePrice($remainder, 19.5);

        self::assertSame('19.5000', $this->purchase($line)->getPrice());
        self::assertCount(0, $remainder->getExecutions());
        self::assertNull($remainder->getVehicleSellTarget());
        self::assertSame($line, $this->lastEntry()->getLine());
    }

    public function testSignaleUneNouvelleCibleDejaAtteinte(): void
    {
        $this->quote('2026-12-10', 23.5);
        $line = $this->manualTrade->addPosition($this->plan, $this->trading());

        $correction = $this->manualTrade->correctPurchasePrice($line, 19.5);

        self::assertSame(23.4, $correction->target);
        self::assertTrue($correction->isTargetReached);
    }

    /**
     * @return iterable<string, array{float, string}>
     */
    public static function invalidPrices(): iterable
    {
        yield 'prix nul' => [0.0, 'Le prix doit être supérieur à zéro.'];
        yield 'prix négatif' => [-1.0, 'Le prix doit être supérieur à zéro.'];
        yield 'prix inchangé' => [20.0, 'Ce prix et ces frais sont déjà ceux qui sont enregistrés.'];
        // 7 500 € de capital pour 40 parts : 187,50 € au plus
        yield 'espèces insuffisantes' => [187.51, 'Espèces insuffisantes : 6 700,00 € disponibles pour un surcoût de 6 700,40 €.'];
    }

    #[DataProvider('invalidPrices')]
    public function testRefuseUnPrixIncoherent(float $price, string $message): void
    {
        $line = $this->manualTrade->addPosition($this->plan, $this->trading());

        try {
            $this->manualTrade->correctPurchasePrice($line, $price);
            self::fail('Le prix aurait dû être refusé.');
        } catch (\DomainException $exception) {
            self::assertSame($message, $exception->getMessage());
        }
        self::assertSame(['20.0000', '24.0000'], [$this->purchase($line)->getPrice(), $line->getVehicleSellTarget()]);
        self::assertCount(1, $this->logEntries());
    }

    public function testAccepteUnPrixQuiEpuiseLesEspeces(): void
    {
        $line = $this->manualTrade->addPosition($this->plan, $this->trading());

        $this->manualTrade->correctPurchasePrice($line, 187.5);

        self::assertEqualsWithDelta(0.0, $this->valuate(20.0)->cash, 0.001);
    }

    public function testRefuseDeCorrigerUnOrdreEnAttente(): void
    {
        $line = $this->rank($this->waitingCycle(), 1);

        $this->expectExceptionObject(new \DomainException("Cette ligne n'a pas encore été achetée."));

        $this->manualTrade->correctPurchasePrice($line, 19.0);
    }

    private function purchase(Line $line): Execution
    {
        foreach ($line->getExecutions() as $execution) {
            if (ExecutionSide::BUY === $execution->getSide()) {
                return $execution;
            }
        }

        throw new \LogicException("La ligne n'a pas d'achat.");
    }

    private function addTradingLine(string $date, int $quantity, float $price): Line
    {
        return $this->manualTrade->addPosition($this->plan, new ManualPosition(new \DateTimeImmutable($date), $quantity, $price, 7800.0, false, 30.0, fees: 0.0));
    }

    private function antedatedSale(int $quantity, string $date): ManualSale
    {
        return new ManualSale(new \DateTimeImmutable($date), $quantity, 21.0, 8100.0, 0.0);
    }

    private function lastSale(): Execution
    {
        $sales = $this->entityManager->getRepository(Execution::class)->findBy(['side' => ExecutionSide::SELL], ['id' => 'DESC'], 1);

        return $sales[0] ?? throw new \LogicException("Aucune vente n'est enregistrée.");
    }

    private function lastEntry(): LogEntry
    {
        $entries = $this->logEntries();

        return end($entries) ?: throw new \LogicException('Le journal est vide.');
    }

    private function valuate(float $vehiclePrice): PlanValuation
    {
        return self::getContainer()->get(PlanValuator::class)->valuate($this->plan, $vehiclePrice, new \DateTimeImmutable('2026-12-11'));
    }

    /**
     * 40 parts à 20 € : 800 €, dans la tranche à 1,90 €.
     */
    public function testLaGrilleDonneLesFraisDUnePositionSaisieSansFrais(): void
    {
        $line = $this->manualTrade->addPosition($this->plan, $this->trading(fees: null));

        self::assertSame('1.90', $this->purchase($line)->getFees());
        $valuation = $this->valuate(20.0);
        self::assertEqualsWithDelta(7500 - 801.90, $valuation->cash, 0.001);
        self::assertEqualsWithDelta(801.90 / 40, $valuation->pru, 0.0001);
        // La cible part du prix, hors frais
        self::assertSame('24.0000', $line->getVehicleSellTarget());
        self::assertSame('Position ajoutée à la main : achat de 40 LVC.PA à 20,00 € le 01/10/2026, frais 1,90 €, cible 24,00 €', $this->lastEntry()->getMessage());
    }

    #[TestWith([0.0, '0.00'], 'prix tiré du PRU, qui comprend déjà les frais')]
    #[TestWith([2.5, '2.50'], 'frais différents de la grille')]
    public function testLesFraisSaisisRemplacentLaGrille(float $fees, string $expected): void
    {
        $line = $this->manualTrade->addPosition($this->plan, $this->trading(fees: $fees));

        self::assertSame($expected, $this->purchase($line)->getFees());
        self::assertEqualsWithDelta(7500 - 800 - $fees, $this->valuate(20.0)->cash, 0.001);
    }

    /**
     * 40 parts à 21,50 € : 860 €, dans la tranche à 1,90 €.
     */
    #[TestWith([null, 1.90, '58.10'], 'grille du courtier')]
    #[TestWith([3.0, 3.0, '57.00'], 'frais saisis')]
    public function testLesFraisDiminuentLaPlusValueDUneVente(?float $fees, float $expectedFees, string $expectedPnl): void
    {
        $line = $this->manualTrade->addPosition($this->plan, $this->trading());

        self::assertSame($expectedFees, $this->manualTrade->sellLine($line, $this->sale(40, fees: $fees)));

        $sale = $line->getExecutions()->last();
        self::assertNotFalse($sale);
        self::assertSame($expectedPnl, $sale->getRealizedPnl());
        self::assertEqualsWithDelta(7500 - 800 + 860 - $expectedFees, $this->valuate(20.0)->cash, 0.001);
    }

    /**
     * 120 parts à 21,50 € : un seul ordre de 2 580 €, à 3,80 €, pour deux lignes de 100 et 20 parts.
     */
    public function testUneVenteDeCoreSurPlusieursLignesEstUnSeulOrdre(): void
    {
        $first = $this->manualTrade->addPosition($this->plan, $this->core());
        $second = $this->manualTrade->addPosition($this->plan, new ManualPosition(new \DateTimeImmutable('2026-07-01'), 50, 18.0, 7600.0, true, fees: 0.0));

        self::assertSame(3.80, $this->manualTrade->sellCore($this->plan, $this->sale(120, fees: null)));

        $fees = $this->each([$first, $second], static fn (Line $line) => ($line->getExecutions()->last() ?: null)?->getFees());
        self::assertSame(['3.17', '0.63'], $fees);
    }

    public function testCorrigeLesFraisSeuls(): void
    {
        $line = $this->manualTrade->addPosition($this->plan, $this->trading(fees: null));

        $correction = $this->manualTrade->correctPurchasePrice($line, 20.0, 2.5);

        self::assertFalse($correction->isPriceChanged());
        self::assertSame(['20.0000', '2.50', '24.0000'], [$this->purchase($line)->getPrice(), $this->purchase($line)->getFees(), $line->getVehicleSellTarget()]);
        self::assertEqualsWithDelta(7500 - 802.50, $this->valuate(20.0)->cash, 0.001);
        self::assertSame("Frais d'achat corrigés : 40 LVC.PA du 01/10/2026, 1,90 € → 2,50 €", $this->lastEntry()->getMessage());
    }

    public function testCorrigeLePrixEtLesFrais(): void
    {
        $line = $this->manualTrade->addPosition($this->plan, $this->trading(fees: null));

        $this->manualTrade->correctPurchasePrice($line, 19.5, 2.5);

        self::assertEqualsWithDelta(7500 - 782.50, $this->valuate(20.0)->cash, 0.001);
        self::assertSame("Prix d'achat corrigé : 40 LVC.PA du 01/10/2026, 20,00 € → 19,50 €, frais 1,90 € → 2,50 €, cible 24,00 € → 23,40 €", $this->lastEntry()->getMessage());
    }

    /**
     * À 30 €, l'achat passe de 800 à 1 200 €, dans la tranche à 2,90 € : sans saisie, les frais enregistrés sont gardés.
     */
    public function testLesFraisNeChangentPasSansSaisie(): void
    {
        $line = $this->manualTrade->addPosition($this->plan, $this->trading(fees: null));

        $this->manualTrade->correctPurchasePrice($line, 30.0);

        self::assertSame('1.90', $this->purchase($line)->getFees());
    }

    public function testRefuseDesFraisNegatifs(): void
    {
        $line = $this->manualTrade->addPosition($this->plan, $this->trading());
        $actions = [
            fn () => $this->manualTrade->addPosition($this->plan, $this->trading(fees: -1.0)),
            fn () => $this->manualTrade->sellLine($line, $this->sale(10, fees: -1.0)),
            fn () => $this->manualTrade->correctPurchasePrice($line, 19.5, -1.0),
        ];

        foreach ($actions as $action) {
            try {
                $action();
                self::fail('Les frais négatifs auraient dû être refusés.');
            } catch (\DomainException $exception) {
                self::assertSame('Les frais ne peuvent pas être négatifs.', $exception->getMessage());
            }
        }
        self::assertCount(1, $this->logEntries());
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

    /**
     * Cotations du 04/12/2026 (CAC 8 000, LVC 22 €) : sans elles, il n'y a pas de dernière séance où valoriser le plan.
     */
    private function lastMarketDay(): void
    {
        $vehicle = $this->plan->getVehicle();
        $underlying = $vehicle?->getUnderlying();
        self::assertNotNull($vehicle);
        self::assertNotNull($underlying);
        $date = new \DateTimeImmutable('2026-12-04');
        $quotes = self::getContainer()->get(QuoteRepository::class);
        $quotes->upsert($underlying, [new QuoteData($date, 8000, 8000, 8000, 8000)]);
        $quotes->upsert($vehicle, [new QuoteData($date, 22, 22, 22, 22)]);
    }

    /**
     * Cent parts CORE achetées 18 € valent 2 200 € au dernier cours, soit 27,8 % d'un plan de 7 900 € : le CORE est complet.
     * Cinquante parts n'en valent que 1 100 € sur 7 700 €, soit environ 14 %.
     */
    #[TestWith([100, false], 'CORE complété')]
    #[TestWith([50, true], 'CORE encore incomplet')]
    public function testUnePositionCoreRetireLEtiquetCoreDesOrdresEnAttenteSiElleCompleteLeCore(int $quantity, bool $expectedCore): void
    {
        $this->lastMarketDay();
        $cycle = self::getContainer()->get(CycleOpener::class)->open($this->plan, 8000, $this->marketDay());
        $this->entityManager->flush();
        self::assertSame([true, true, true], $this->each($cycle->getLines(), static fn (Line $line) => $line->isCore()));

        $this->manualTrade->addPosition($this->plan, new ManualPosition(new \DateTimeImmutable('2026-06-15'), $quantity, 18.0, 7600.0, true, fees: 0.0));

        self::assertSame([$expectedCore, $expectedCore, $expectedCore], $this->each($cycle->getLines(), static fn (Line $line) => $line->isCore()));
    }

    private function core(): ManualPosition
    {
        return new ManualPosition(new \DateTimeImmutable('2026-06-15'), 100, 18.0, 7600.0, true, fees: 0.0);
    }

    private function trading(?float $target = null, ?float $fees = 0.0): ManualPosition
    {
        return new ManualPosition(new \DateTimeImmutable('2026-10-01'), 40, 20.0, 7800.0, false, $target, fees: $fees);
    }

    private function a1(?Cycle $cycle = null): ManualPosition
    {
        return new ManualPosition(new \DateTimeImmutable('2026-09-09'), 18, 44.67, 8229.0, false, cycle: $cycle, fees: 0.0);
    }

    private function a2(?Cycle $cycle = null, ?int $rank = null): ManualPosition
    {
        return new ManualPosition(new \DateTimeImmutable('2026-09-15'), 20, 42.925, 8080.0, false, cycle: $cycle, rank: $rank, fees: 0.0);
    }

    private function sale(int $quantity, string $date = '2026-12-10', ?float $fees = 0.0): ManualSale
    {
        return new ManualSale(new \DateTimeImmutable($date), $quantity, 21.5, 8100.0, $fees);
    }

    private function quote(string $date, float $close): void
    {
        $vehicle = $this->plan->getVehicle();
        self::assertNotNull($vehicle);
        self::getContainer()->get(QuoteRepository::class)->upsert($vehicle, [new QuoteData(new \DateTimeImmutable($date), $close, $close, $close, $close)]);
    }
}
