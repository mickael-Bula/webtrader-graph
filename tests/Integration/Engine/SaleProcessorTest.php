<?php

declare(strict_types=1);

namespace App\Tests\Integration\Engine;

use App\Broker\BrokerageFeeCalculator;
use App\Engine\PendingOrderRemover;
use App\Engine\SaleProcessor;
use App\Engine\SaleRecorder;
use App\Entity\Cycle;
use App\Entity\Execution;
use App\Entity\Line;
use App\Entity\LogEntry;
use App\Enum\CycleStatus;
use App\Enum\ExecutionSide;
use App\Enum\LineStatus;
use App\Enum\LogAction;
use App\Enum\Phase;
use App\MarketData\MarketDay;
use App\Repository\LineRepository;
use App\Repository\LogEntryRepository;
use App\Service\FeeSplitter;
use App\Service\PlanValuator;
use App\Service\TradeLogger;
use App\Strategy\Sale\SalesStrategySelector;

/**
 * Parts achetées 20 €, avec une cible à 24 €. Le capital est choisi pour que l'exposition place le plan dans la phase voulue.
 */
final class SaleProcessorTest extends EngineTestCase
{
    private SaleProcessor $saleProcessor;
    private Cycle $cycle;
    private int $rank = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $container = self::getContainer();
        $tradeLogger = $container->get(TradeLogger::class);
        $this->saleProcessor = new SaleProcessor(
            $container->get(LineRepository::class),
            $container->get(PlanValuator::class),
            $container->get(SalesStrategySelector::class),
            new PendingOrderRemover($container->get(LogEntryRepository::class), $tradeLogger, $this->entityManager),
            new SaleRecorder($container->get(LineRepository::class), $tradeLogger, new FeeSplitter()),
            $tradeLogger,
            $this->entityManager,
            $container->get(BrokerageFeeCalculator::class),
        );
        $this->cycle = $this->addCycle();
    }

    public function testNeVendPasSiLaCibleNEstPasAtteinte(): void
    {
        $line = $this->hold(40);

        self::assertSame([], $this->process(1000, high: 23.99));
        self::assertSame(LineStatus::RUNNING, $line->getStatus());
    }

    /**
     * 40 parts valent 960 € à 24 € : 960 / (3 680 + 160) = 25 %.
     */
    public function testLaPhase2CommenceAuSeuil(): void
    {
        $line = $this->hold(40);

        $this->process(3680);

        self::assertSame(Phase::TWO, $this->sales($line)[0]->getPhase());
    }

    public function testEnPhase1LaLigneEstConservee(): void
    {
        $this->addWaiting();
        $line = $this->hold(40);

        self::assertSame([], $this->process(5000));
        self::assertSame(LineStatus::RUNNING, $line->getStatus());
        self::assertSame(40, $line->getQuantity());
        self::assertCount(2, $this->cycle->getLines());
    }

    public function testUneLigneConserveeEnPhase1EstVendueDansUneAutrePhase(): void
    {
        $line = $this->hold(40);
        $this->process(5000);

        self::assertSame([$line], $this->process(1600, date: '2026-12-08'));
    }

    /**
     * 800 € engagés / 24 € = 33 parts vendues et 7 conservées.
     */
    public function testEnPhase2LeReliquatDevientCore(): void
    {
        $line = $this->hold(40);

        self::assertSame([$line], $this->process(2500));

        $this->assertClosed($line, 33);
        $sale = $this->sales($line)[0];
        self::assertSame(33, $sale->getQuantity());
        self::assertSame('24.0000', $sale->getPrice());
        self::assertSame('20.0000', $sale->getPruBefore());
        // 33 × 4 €, moins les frais d'une vente de 792 €
        self::assertSame('1.90', $sale->getFees());
        self::assertSame('130.10', $sale->getRealizedPnl());
        self::assertSame(Phase::TWO, $sale->getPhase());
        // 960 / (2 500 + 160) €
        self::assertSame('36.09', $sale->getExposureBefore());
        self::assertSame('2026-12-07', $sale->getTradeDate()?->format('Y-m-d'));

        $coreLine = $this->coreLines()[0];
        self::assertSame($line, $coreLine->getParentLine());
        self::assertSame($this->cycle, $coreLine->getCycle());
        self::assertSame(LineStatus::RUNNING, $coreLine->getStatus());
        self::assertSame(7, $coreLine->getQuantity());
        self::assertSame(7, $coreLine->getInitialQuantity());
        self::assertNull($coreLine->getRank());
        self::assertNull($coreLine->getVehicleSellTarget());
        $this->assertConsistent(7);
    }

    public function testEnPhase2LeReliquatDevientCoreMemeSiLeCoreEstComplet(): void
    {
        $this->hold(30, isCore: true);
        $line = $this->hold(10);

        // 720 € de CORE sur 2 660 € : 27 %
        $this->process(2500);

        self::assertSame(Phase::TWO, $this->sales($line)[0]->getPhase());
        // Même date d'achat : la ligne CORE déjà détenue passe avant le reliquat
        self::assertSame([30, 2], $this->each($this->coreLines(), static fn (Line $core) => $core->getQuantity()));
    }

    public function testEnPhase3TouteLaLigneEstVendue(): void
    {
        $line = $this->hold(40);

        $this->process(1600);

        self::assertSame(Phase::THREE, $this->sales($line)[0]->getPhase());
        $this->assertClosed($line, 40);
        self::assertSame([], $this->coreLines());
        $this->assertConsistent(0);
    }

    /**
     * 100 parts à 24 € pour un portefeuille de 2 900 € : 82,8 %. Il faut vendre 10 parts pour repasser sous 75 % (2 175 €).
     */
    public function testEnPhase4LeCoreCompleteLaVenteEnCommencantParLePlusAncien(): void
    {
        $oldCore = $this->hold(3, isCore: true, date: '2026-10-01');
        $middleCore = $this->hold(50, isCore: true, date: '2026-11-02');
        $recentCore = $this->hold(40, isCore: true, date: '2026-12-01');
        $line = $this->hold(7);

        $this->process(2500);

        // 7 parts de la ligne, 3 du CORE le plus ancien
        $sale = $this->sales($line)[0];
        self::assertSame(Phase::FOUR, $sale->getPhase());
        $this->assertClosed($line, 7);
        $this->assertClosed($oldCore, 3);
        self::assertSame(Phase::FOUR, $this->sales($oldCore)[0]->getPhase());
        // Deux ordres distincts, de moins de 198 € : 0,5 % de 7 × 24 € et de 3 × 24 €
        self::assertSame(['0.84', '0.36'], [$sale->getFees(), $this->sales($oldCore)[0]->getFees()]);
        self::assertSame('11.64', $this->sales($oldCore)[0]->getRealizedPnl());
        self::assertSame([50, 40], [$middleCore->getQuantity(), $recentCore->getQuantity()]);
        $this->assertConsistent(90);
    }

    /**
     * Une position ajoutée à la main peut être antérieure aux lignes déjà enregistrées : seule la date d'achat compte.
     */
    public function testEnPhase4LeCoreSaisiApresCoupEstVenduSelonSaDateDAchat(): void
    {
        $recentCore = $this->hold(50, isCore: true, date: '2026-12-01');
        $oldCore = $this->hold(40, isCore: true, date: '2026-06-15');
        $line = $this->hold(5);

        $this->process(2500);

        // Sans la ligne, 90 parts à 24 € font 2 160 €, soit 75 % de 2 880 € : une part de CORE passe l'exposition sous 75 %
        $this->assertClosed($line, 5);
        self::assertSame(39, $oldCore->getQuantity());
        self::assertSame(1, $oldCore->getSoldQuantity());
        self::assertSame([], $this->sales($recentCore));
        $this->assertConsistent(89);
    }

    public function testLeReliquatDePhase2EstClasseSelonLAchatDeSaLigneDOrigine(): void
    {
        $recentCore = $this->hold(50, isCore: true, date: '2026-12-01');
        $parent = $this->hold(10, date: '2026-06-15');
        $parent->setQuantity(0)->setSoldQuantity(10)->setStatus(LineStatus::CLOSED);
        $remainder = (new Line())
            ->setIsCore(true)
            ->setParentLine($parent)
            ->setStatus(LineStatus::RUNNING)
            ->setUnderlyingBuyLimit('7520')
            ->setVehicleBuyLimit('20.0000')
            ->setInitialQuantity(4)
            ->setQuantity(4);
        $this->cycle->addLine($remainder);
        $this->entityManager->persist($remainder);
        $this->entityManager->flush();

        self::assertSame([$remainder, $recentCore], $this->coreLines());
    }

    public function testEnPhase4UneLigneCorePeutEtreVendueEnPartie(): void
    {
        $oldCore = $this->hold(50, isCore: true, date: '2026-11-02');
        $recentCore = $this->hold(45, isCore: true);
        $line = $this->hold(5);

        $this->process(2500);

        $this->assertClosed($line, 5);
        self::assertSame(LineStatus::RUNNING, $oldCore->getStatus());
        self::assertSame(45, $oldCore->getQuantity());
        self::assertSame(5, $oldCore->getSoldQuantity());
        self::assertSame([], $this->sales($recentCore));
        $this->assertConsistent(90);
    }

    /**
     * Un seul ordre de 25 parts CORE à 24 € : 1,90 € de frais, répartis entre trois lignes de 7, 7 et 11 parts.
     */
    public function testLesFraisDUneVenteDeCoreSontRepartisEntreSesLignes(): void
    {
        $lines = [$this->hold(7, isCore: true, date: '2026-10-01'), $this->hold(7, isCore: true, date: '2026-10-02'), $this->hold(60, isCore: true, date: '2026-10-05')];
        $date = new \DateTimeImmutable('2026-12-07');
        $valuation = self::getContainer()->get(PlanValuator::class)->valuate($this->plan, 24, $date);

        $saleRecorder = new SaleRecorder(self::getContainer()->get(LineRepository::class), self::getContainer()->get(TradeLogger::class), new FeeSplitter());
        $saleRecorder->recordCore($this->plan, 25, 24, $valuation, $date, fees: 1.90);

        // 0,53 + 0,53 + le reste : la somme est bien de 1,90 €
        self::assertSame(['0.53', '0.53', '0.84'], $this->each($lines, fn (Line $line) => $this->sales($line)[0]->getFees()));
        self::assertSame(['27.47', '27.47', '43.16'], $this->each($lines, fn (Line $line) => $this->sales($line)[0]->getRealizedPnl()));
        $this->assertConsistent(49);
    }

    public function testVendALOuvertureSiElleDepasseLaCible(): void
    {
        $line = $this->hold(40);

        $this->process(1600, high: 26, open: 25);

        self::assertSame('25.0000', $this->sales($line)[0]->getPrice());
        self::assertSame('198.10', $this->sales($line)[0]->getRealizedPnl());
    }

    public function testNeVendPasLeJourDeLAchat(): void
    {
        $line = $this->hold(40, date: '2026-12-07');

        self::assertSame([], $this->process(1600));
        self::assertSame([$line], $this->process(1600, date: '2026-12-08'));
    }

    public function testNeVendPasUneLigneCoreSeule(): void
    {
        $this->hold(40, isCore: true);

        self::assertSame([], $this->process(1600, high: 100));
    }

    /**
     * Deux lignes de 40 parts valent 1 920 € sur 2 620 € : 73 %, phase 3. Après une vente, il reste 960 € : 37 %, phase 2.
     */
    public function testLaPhaseEstReevalueeAvantChaqueVente(): void
    {
        $first = $this->hold(40);
        $second = $this->hold(40);

        self::assertSame([$second, $first], $this->process(2300));

        self::assertSame(Phase::THREE, $this->sales($second)[0]->getPhase());
        self::assertSame(Phase::TWO, $this->sales($first)[0]->getPhase());
        $this->assertClosed($second, 40);
        $this->assertClosed($first, 33);
    }

    public function testLaPlusValueEstCalculeeAvecLePruDuPlan(): void
    {
        // PRU : (40 x 20 + 40 x 22) / 80 = 21 €
        $line = $this->hold(40);
        $other = $this->hold(40, price: 22);
        $other->setVehicleSellTarget('26.4000');
        $this->entityManager->flush();

        self::assertSame([$line], $this->process(2400));
        self::assertSame('21.0000', $this->sales($line)[0]->getPruBefore());
        self::assertSame('118.10', $this->sales($line)[0]->getRealizedPnl());
    }

    public function testUneVenteSupprimeLesOrdresEnAttenteDuMemeCycle(): void
    {
        $line = $this->hold(40);
        $running = $this->hold(1, price: 30);
        $running->setVehicleSellTarget('36.0000');
        $this->addWaiting();
        $otherCycle = $this->addCycle();
        $this->addWaiting($otherCycle);

        $this->process(1600);

        self::assertSame([LineStatus::CLOSED, LineStatus::RUNNING], array_values(array_filter(
            $this->each($this->cycle->getLines(), static fn (Line $cycleLine) => $cycleLine->isCore() ? null : $cycleLine->getStatus()),
        )));
        self::assertCount(1, $otherCycle->getLines());
        $cleanups = $this->entityManager->getRepository(LogEntry::class)->findBy(['action' => LogAction::POSITION_CLEANUP]);
        self::assertCount(1, $cleanups);
        self::assertStringContainsString('cible de revente atteinte', (string) $cleanups[0]->getMessage());
        self::assertSame(LineStatus::CLOSED, $line->getStatus());
    }

    public function testJournaliseLesVentes(): void
    {
        $this->hold(40);

        $this->process(2500);

        $messages = array_map(static fn (LogEntry $entry): ?string => $entry->getMessage(), $this->logEntries());
        self::assertSame(['Vente de 33 LVC.PA à 24,00 € (phase 2), frais 1,90 €', '7 LVC.PA conservées dans le CORE'], $messages);
    }

    /**
     * @return list<Line>
     */
    private function process(float $capital, float $high = 24, float $open = 23, string $date = '2026-12-07'): array
    {
        $this->plan->getPortfolio()?->setInitialCapital(number_format($capital, 2, '.', ''));
        $this->entityManager->flush();

        return $this->saleProcessor->process($this->plan, $this->day($high, $open, $date));
    }

    private function day(float $high, float $open, string $date): MarketDay
    {
        return $this->marketDay(8000, $open, date: $date, vehicleOpen: $open, vehicleHigh: $high, vehicleLow: $open);
    }

    private function addCycle(): Cycle
    {
        $cycle = (new Cycle())->setEntrypoint('7520')->setReferenceHigh('8000')->setStatus(CycleStatus::RUNNING)->setIsActive(false);
        $this->plan->addCycle($cycle);
        $this->entityManager->persist($cycle);
        $this->entityManager->flush();

        return $cycle;
    }

    private function addWaiting(?Cycle $cycle = null): void
    {
        $line = (new Line())->setRank(++$this->rank)->setUnderlyingBuyLimit('7200')->setVehicleBuyLimit('17.6000')->setInitialQuantity(43);
        ($cycle ?? $this->cycle)->addLine($line);
        $this->entityManager->flush();
    }

    private function hold(int $quantity, bool $isCore = false, float $price = 20, string $date = '2026-12-01'): Line
    {
        $line = (new Line())
            ->setRank(++$this->rank)
            ->setUnderlyingBuyLimit('7520')
            ->setVehicleBuyLimit('20.0000')
            ->setStatus(LineStatus::RUNNING)
            ->setIsCore($isCore)
            ->setInitialQuantity($quantity)
            ->setQuantity($quantity)
            ->setVehicleSellTarget($isCore ? null : '24.0000');
        $line->addExecution(
            (new Execution())->setSide(ExecutionSide::BUY)->setQuantity($quantity)->setPrice(number_format($price, 4, '.', ''))->setTradeDate(new \DateTimeImmutable($date)),
        );
        $this->cycle->addLine($line);
        $this->entityManager->persist($line);
        $this->entityManager->flush();

        return $line;
    }

    /**
     * @return list<Execution>
     */
    private function sales(Line $line): array
    {
        return array_values($line->getExecutions()->filter(static fn (Execution $execution): bool => ExecutionSide::SELL === $execution->getSide())->toArray());
    }

    /**
     * @return list<Line>
     */
    private function coreLines(): array
    {
        return self::getContainer()->get(LineRepository::class)->findCoreOldestFirst($this->plan);
    }

    private function assertClosed(Line $line, int $soldQuantity): void
    {
        self::assertSame(LineStatus::CLOSED, $line->getStatus());
        self::assertSame(0, $line->getQuantity());
        self::assertSame($soldQuantity, $line->getSoldQuantity());
    }

    /**
     * Les lignes et les opérations enregistrées doivent donner le même nombre de parts.
     */
    private function assertConsistent(int $quantity): void
    {
        $this->entityManager->flush();
        self::assertSame($quantity, self::getContainer()->get(PlanValuator::class)->valuate($this->plan, 24, new \DateTimeImmutable('2026-12-07'))->quantity);
    }
}
