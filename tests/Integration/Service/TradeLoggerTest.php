<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Entity\Cycle;
use App\Entity\Instrument;
use App\Entity\Line;
use App\Entity\LogEntry;
use App\Entity\Portfolio;
use App\Entity\TradingPlan;
use App\Entity\User;
use App\Enum\AccountType;
use App\Enum\InstrumentType;
use App\Enum\LogAction;
use App\Enum\LogContext;
use App\Enum\LogOrigin;
use App\Repository\LogEntryRepository;
use App\Service\TradeLogger;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TradeLoggerTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private LogEntryRepository $logEntryRepository;
    private TradeLogger $tradeLogger;
    private Portfolio $portfolio;
    private TradingPlan $plan;
    private Cycle $cycle;
    private Line $line;

    protected function setUp(): void
    {
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->logEntryRepository = self::getContainer()->get(LogEntryRepository::class);
        $this->tradeLogger = new TradeLogger($this->entityManager);

        $user = (new User())->setEmail('trader@example.com')->setPassword('inutilisé');
        $cac = (new Instrument())->setSymbol('^FCHI')->setName('CAC')->setType(InstrumentType::INDEX);
        $lvc = (new Instrument())->setSymbol('LVC.PA')->setName('LVC')->setType(InstrumentType::ETF)->setLeverage('2.00')->setUnderlying($cac);
        $this->plan = (new TradingPlan())->setVehicle($lvc)->setPositionSize('750.00');
        $this->portfolio = (new Portfolio())->setName('Portefeuille')->setInitialCapital('7500.00')->setAccountType(AccountType::PEA)->addTradingPlan($this->plan);
        $user->addPortfolio($this->portfolio);
        $this->cycle = (new Cycle())->setTradingPlan($this->plan)->setEntrypoint('7896')->setReferenceHigh('8400');
        $this->line = $this->newLine(1);

        foreach ([$user, $cac, $lvc, $this->portfolio, $this->plan, $this->cycle, $this->line] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
    }

    public function testEnregistreUneActionComplete(): void
    {
        $this->tradeLogger->log(
            LogAction::BUY,
            'Achat de 18 LVC à 40,83 €',
            $this->line,
            LogContext::RUNNING,
            new \DateTimeImmutable('2026-12-07'),
            ['quantity' => 18, 'price' => '40.8300'],
            LogOrigin::USER,
        );

        $entry = $this->reload();
        self::assertSame(LogAction::BUY, $entry->getAction());
        self::assertSame('Achat de 18 LVC à 40,83 €', $entry->getMessage());
        self::assertSame(LogContext::RUNNING, $entry->getContext());
        self::assertSame('2026-12-07', $entry->getMarketDate()?->format('Y-m-d'));
        // JSONB ne conserve pas l'ordre des clés
        self::assertEquals(['quantity' => 18, 'price' => '40.8300'], $entry->getPayload());
        self::assertSame(LogOrigin::USER, $entry->getOrigin());
    }

    public function testLesInformationsFacultativesOntUneValeurParDefaut(): void
    {
        $this->tradeLogger->log(LogAction::SETUP, 'Configuration', $this->plan);

        $entry = $this->reload();
        self::assertNull($entry->getContext());
        self::assertNull($entry->getMarketDate());
        self::assertNull($entry->getPayload());
        self::assertSame(LogOrigin::WORKFLOW, $entry->getOrigin());
    }

    #[TestWith(['portfolio', true, false, false, false])]
    #[TestWith(['plan', true, true, false, false])]
    #[TestWith(['cycle', true, true, true, false])]
    #[TestWith(['line', true, true, true, true])]
    public function testRattacheLEntreeAuxParentsDeLObjet(string $subject, bool $portfolio, bool $plan, bool $cycle, bool $line): void
    {
        $subjects = ['portfolio' => $this->portfolio, 'plan' => $this->plan, 'cycle' => $this->cycle, 'line' => $this->line];

        $this->tradeLogger->log(LogAction::SETUP, 'Message', $subjects[$subject]);

        $entry = $this->reload();
        self::assertSame($portfolio ? $this->portfolio->getId() : null, $entry->getPortfolio()?->getId());
        self::assertSame($plan ? $this->plan->getId() : null, $entry->getTradingPlan()?->getId());
        self::assertSame($cycle ? $this->cycle->getId() : null, $entry->getCycle()?->getId());
        self::assertSame($line ? $this->line->getId() : null, $entry->getLine()?->getId());
    }

    public function testJournaliseUneLigneQuiVientDEtreCreee(): void
    {
        $line = $this->newLine(2);
        $this->entityManager->persist($line);
        $this->tradeLogger->log(LogAction::PENDING_ORDER_CREATE, 'Nouvel ordre', $line);

        $entry = $this->reload();
        self::assertNotNull($line->getId());
        self::assertSame($line->getId(), $entry->getLine()?->getId());
    }

    public function testLaisseLAppelantEnregistrer(): void
    {
        $this->tradeLogger->log(LogAction::SETUP, 'Message', $this->plan);

        self::assertSame(0, $this->logEntryRepository->count());
    }

    public function testRefuseUnObjetNonPersiste(): void
    {
        $this->expectException(\LogicException::class);

        $this->tradeLogger->log(LogAction::PENDING_ORDER_CREATE, 'Message', $this->newLine(2));
    }

    public function testRefuseUneLigneSupprimee(): void
    {
        $this->entityManager->remove($this->line);
        $this->expectException(\LogicException::class);

        $this->tradeLogger->log(LogAction::POSITION_CLEANUP, 'Message', $this->line);
    }

    public function testLaSuppressionDUneLigneSeJournaliseSurSonCycle(): void
    {
        $this->entityManager->remove($this->line);
        $this->tradeLogger->log(LogAction::POSITION_CLEANUP, 'Ordre supprimé', $this->cycle);

        $entry = $this->reload();
        self::assertSame($this->cycle->getId(), $entry->getCycle()?->getId());
        self::assertNull($entry->getLine());
    }

    public function testUneEntreeSurvitALaSuppressionUlterieureDeSaLigne(): void
    {
        $this->tradeLogger->log(LogAction::PENDING_ORDER_CREATE, 'Nouvel ordre', $this->line);
        $this->reload();
        $line = $this->entityManager->find(Line::class, $this->line->getId());
        self::assertNotNull($line);
        $this->entityManager->remove($line);
        $this->entityManager->flush();

        $entry = $this->reload();
        self::assertSame('Nouvel ordre', $entry->getMessage());
        self::assertNull($entry->getLine());
        self::assertSame($this->cycle->getId(), $entry->getCycle()?->getId());
    }

    private function newLine(int $rank): Line
    {
        return (new Line())->setCycle($this->cycle)->setRank($rank)->setUnderlyingBuyLimit('7896');
    }

    /**
     * Enregistre, puis relit en base l'unique entrée du journal.
     */
    private function reload(): LogEntry
    {
        $this->entityManager->flush();
        $this->entityManager->clear();
        $entries = $this->logEntryRepository->findAll();
        self::assertCount(1, $entries);

        return $entries[0];
    }
}
