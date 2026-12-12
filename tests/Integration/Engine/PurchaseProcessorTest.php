<?php

declare(strict_types=1);

namespace App\Tests\Integration\Engine;

use App\Broker\BrokerageFeeCalculator;
use App\Engine\CycleOpener;
use App\Engine\PendingOrderRemover;
use App\Engine\PurchaseProcessor;
use App\Entity\Cycle;
use App\Entity\Execution;
use App\Entity\Line;
use App\Entity\LogEntry;
use App\Enum\CycleStatus;
use App\Enum\ExecutionSide;
use App\Enum\LineStatus;
use App\Enum\LogAction;
use App\Enum\LogContext;
use App\Enum\LogOrigin;
use App\MarketData\MarketDay;
use App\Repository\LineRepository;
use App\Repository\LogEntryRepository;
use App\Service\PlanValuator;
use App\Service\TradeLogger;
use App\Strategy\SellTargetCalculator;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Trois ordres en attente : 39 parts à 19,36 €, 41 à 18,48 € et 43 à 17,60 €. Les lignes sont CORE, sauf mention contraire.
 */
final class PurchaseProcessorTest extends EngineTestCase
{
    private PurchaseProcessor $purchaseProcessor;
    private Cycle $cycle;

    protected function setUp(): void
    {
        parent::setUp();

        $container = self::getContainer();
        $cycleOpener = $container->get(CycleOpener::class);
        $this->purchaseProcessor = new PurchaseProcessor(
            $container->get(LineRepository::class),
            $container->get(PlanValuator::class),
            new SellTargetCalculator(),
            $cycleOpener,
            new PendingOrderRemover($container->get(LogEntryRepository::class), $container->get(TradeLogger::class), $this->entityManager),
            $container->get(TradeLogger::class),
            $this->entityManager,
            $container->get(BrokerageFeeCalculator::class),
        );
        $this->cycle = $cycleOpener->open($this->plan, 8000, $this->marketDay());
        $this->entityManager->flush();
    }

    public function testNAchetePasSiLaLimiteNEstPasAtteinte(): void
    {
        self::assertSame([], $this->process($this->day(open: 20, low: 19.37, close: 19.8)));
        self::assertSame(CycleStatus::WAITING, $this->cycle->getStatus());
        self::assertCount(1, $this->cycles());
    }

    public function testAcheteALaLimite(): void
    {
        $this->makeTrading();

        $lines = $this->process($this->day(open: 20, low: 19.36, close: 19.8));

        self::assertCount(1, $lines);
        self::assertSame(1, $lines[0]->getRank());
        self::assertSame(LineStatus::RUNNING, $lines[0]->getStatus());
        self::assertSame(39, $lines[0]->getQuantity());
        self::assertSame('23.2300', $lines[0]->getVehicleSellTarget());

        $execution = $this->execution($lines[0]);
        self::assertSame(ExecutionSide::BUY, $execution->getSide());
        self::assertSame('2026-12-07', $execution->getTradeDate()?->format('Y-m-d'));
        self::assertSame(39, $execution->getQuantity());
        self::assertSame('19.3600', $execution->getPrice());
        // 755,04 € : tranche de 500 à 1 000 €
        self::assertSame('1.90', $execution->getFees());
        self::assertSame('0.00', $execution->getExposureBefore());
        self::assertSame(LogOrigin::WORKFLOW, $execution->getOrigin());
    }

    public function testAcheteALOuvertureSiElleEstSousLaLimite(): void
    {
        $this->makeTrading();

        $lines = $this->process($this->day(open: 19, low: 18.9, close: 19.5));

        self::assertCount(1, $lines);
        self::assertSame('19.0000', $this->execution($lines[0])->getPrice());
        self::assertSame(39, $lines[0]->getQuantity());
        // La cible part du prix payé, et non de la limite
        self::assertSame('22.8000', $lines[0]->getVehicleSellTarget());
    }

    public function testAchetePlusieursLignesLeMemeJour(): void
    {
        $this->makeTrading();

        $lines = $this->process($this->day(open: 19, low: 18, close: 18.2));

        self::assertSame([1, 2], $this->each($lines, static fn (Line $line) => $line->getRank()));
        self::assertSame(['19.0000', '18.4800'], $this->each($lines, fn (Line $line) => $this->execution($line)->getPrice()));
        // 39 parts à 18,48 € (720,72 €) pour un portefeuille de 7 500 - 741 + 720,72 €
        self::assertSame('9.64', $this->execution($lines[1])->getExposureBefore());
    }

    public function testLePremierAchatOuvreLeCycleSuivant(): void
    {
        $this->process($this->day(open: 20, low: 19.3, close: 19.36, underlyingClose: 7520));

        self::assertSame(CycleStatus::RUNNING, $this->cycle->getStatus());
        self::assertFalse($this->cycle->isActive());
        self::assertSame('2026-12-07', $this->cycle->getTriggeredOn()?->format('Y-m-d'));

        $cycles = $this->cycles();
        self::assertCount(2, $cycles);
        self::assertSame(CycleStatus::WAITING, $cycles[1]->getStatus());
        self::assertTrue($cycles[1]->isActive());
        self::assertSame('7520.0000', $cycles[1]->getReferenceHigh());
        self::assertSame('7068.8000', $cycles[1]->getEntrypoint());
        self::assertSame('7520.0000', $this->plan->getUpperRange());
    }

    public function testLeCycleSuivantNEstPasAcheteLeMemeJour(): void
    {
        // Effondrement : le plus bas passe très en dessous des limites du cycle suivant
        $lines = $this->process($this->day(open: 20, low: 10, close: 19.36, underlyingClose: 7520));

        self::assertSame([1, 2, 3], $this->each($lines, static fn (Line $line) => $line->getRank()));
        $cycles = $this->cycles();
        self::assertCount(2, $cycles);
        self::assertSame(CycleStatus::WAITING, $cycles[1]->getStatus());
    }

    public function testUnAchatSuivantNOuvrePasDeCycle(): void
    {
        $this->process($this->day(open: 20, low: 19.3, close: 19.36, underlyingClose: 7520));

        $lines = $this->process($this->day(open: 19, low: 18.4, close: 18.5, underlyingClose: 7360, date: '2026-12-08'));

        self::assertSame([2], $this->each($lines, static fn (Line $line) => $line->getRank()));
        self::assertCount(2, $this->cycles());
        self::assertSame('2026-12-07', $this->cycle->getTriggeredOn()?->format('Y-m-d'));
    }

    /**
     * La ligne 1 du premier cycle est achetée, puis le CAC rebondit à 7 900 : le deuxième cycle remonte à 7 426, au-dessus
     * des lignes 2 (7 360) et 3 (7 200) du premier.
     */
    public function testLePremierAchatDUnCycleSupprimeLesOrdresDesCyclesPrecedents(): void
    {
        $secondCycle = $this->raiseSecondCycle();

        $lines = $this->process($this->day(open: 19.2, low: 18.9, close: 19, underlyingClose: 7420, date: '2026-12-09'));

        self::assertSame([$secondCycle], $this->each($lines, static fn (Line $line) => $line->getCycle()));
        $this->entityManager->clear();
        [$first, $second, $third] = $this->cycles();
        self::assertSame([[1, LineStatus::RUNNING]], $this->each($first->getLines(), static fn (Line $line) => [$line->getRank(), $line->getStatus()]));
        self::assertSame([LineStatus::RUNNING, LineStatus::WAITING, LineStatus::WAITING], $this->each($second->getLines(), static fn (Line $line) => $line->getStatus()));
        self::assertCount(3, $third->getLines());

        $messages = [];
        foreach ($this->entityManager->getRepository(LogEntry::class)->findBy(['action' => LogAction::POSITION_CLEANUP], ['id' => 'ASC']) as $entry) {
            self::assertSame($first, $entry->getCycle());
            $messages[] = $entry->getMessage();
        }
        self::assertSame([
            "Ordre d'achat supprimé : 41 LVC.PA à 18,48 € (nouveau cycle acheté)",
            "Ordre d'achat supprimé : 43 LVC.PA à 17,60 € (nouveau cycle acheté)",
        ], $messages);
    }

    /**
     * L'ordre de la ligne 2 du premier cycle a été saisi chez le courtier : il est annulé, mais conservé jusqu'à ce que
     * son annulation y soit confirmée.
     */
    public function testUnOrdreSaisiDUnCyclePrecedentEstAAnnulerChezLeCourtier(): void
    {
        $this->raiseSecondCycle();
        foreach ($this->cycle->getLines() as $line) {
            if (2 === $line->getRank()) {
                $line->markPlaced(new \DateTimeImmutable('2027-03-04'));
            }
        }
        $this->entityManager->flush();

        $this->process($this->day(open: 19.2, low: 18.9, close: 19, underlyingClose: 7420, date: '2026-12-09'));

        $this->entityManager->clear();
        [$first] = $this->cycles();
        self::assertSame([[1, LineStatus::RUNNING], [2, LineStatus::CANCELLED]], $this->each($first->getLines(), static fn (Line $line) => [$line->getRank(), $line->getStatus()]));
        $messages = array_map(
            static fn (LogEntry $entry): ?string => $entry->getMessage(),
            $this->entityManager->getRepository(LogEntry::class)->findBy(['action' => LogAction::POSITION_CLEANUP], ['id' => 'ASC']),
        );
        self::assertSame([
            "Ordre d'achat à annuler chez le courtier : 41 LVC.PA à 18,48 € (nouveau cycle acheté)",
            "Ordre d'achat supprimé : 43 LVC.PA à 17,60 € (nouveau cycle acheté)",
        ], $messages);
    }

    public function testUnOrdrePrecedentAtteintLeMemeJourEstAchete(): void
    {
        $this->raiseSecondCycle();

        // La limite de la ligne 2 du premier cycle (18,48 €) est atteinte elle aussi
        $this->process($this->day(open: 19.2, low: 18.48, close: 18.6, underlyingClose: 7380, date: '2026-12-09'));

        $this->entityManager->clear();
        $first = $this->cycles()[0];
        self::assertSame([[1, LineStatus::RUNNING], [2, LineStatus::RUNNING]], $this->each($first->getLines(), static fn (Line $line) => [$line->getRank(), $line->getStatus()]));
    }

    public function testLesOrdresPrecedentsSontConservesTantQueLeNouveauCycleAttend(): void
    {
        $this->raiseSecondCycle();

        self::assertSame([], $this->process($this->day(open: 20, low: 19.1, close: 19.5, date: '2026-12-09')));

        $this->entityManager->clear();
        self::assertCount(3, $this->cycles()[0]->getLines());
    }

    public function testUneLigneCoreNAPasDeCible(): void
    {
        $lines = $this->process($this->day(open: 20, low: 19.3, close: 19.5));

        self::assertTrue($lines[0]->isCore());
        self::assertNull($lines[0]->getVehicleSellTarget());
    }

    /**
     * Chaque ligne vaut environ 10 % du portefeuille : le CORE dépasse 25 % après le troisième achat.
     */
    public function testUneLigneDevientDuTradingSiLeCoreEstComplet(): void
    {
        $this->process($this->day(open: 20, low: 17, close: 17.6, underlyingClose: 7200));
        $nextLines = $this->cycles()[1]->getLines();
        self::assertCount(3, $nextLines);
        foreach ($nextLines as $line) {
            $line->setIsCore(true);
        }
        $this->entityManager->flush();

        $lines = $this->process($this->day(open: 17.5, low: 16.9, close: 17, underlyingClose: 7060, date: '2026-12-08'));

        self::assertNotEmpty($lines);
        self::assertFalse($lines[0]->isCore());
        self::assertNotNull($lines[0]->getVehicleSellTarget());
    }

    public function testNAchetePasSansTresorerie(): void
    {
        // De quoi payer les deux premières lignes (755,04 + 757,68 €, et 1,90 € de frais chacune), mais pas la troisième
        $this->plan->getPortfolio()?->setInitialCapital('1600.00');
        $this->entityManager->flush();

        $lines = $this->process($this->day(open: 20, low: 17, close: 18));

        self::assertSame([1, 2], $this->each($lines, static fn (Line $line) => $line->getRank()));
        $third = $this->cycle->getLines()->last();
        self::assertInstanceOf(Line::class, $third);
        self::assertSame(LineStatus::WAITING, $third->getStatus());
        $refusals = array_values(array_filter($this->logEntries(), static fn (LogEntry $entry): bool => LogAction::BUY === $entry->getAction() && LogContext::WAITING === $entry->getContext()));
        self::assertCount(1, $refusals);
        self::assertSame('Achat impossible de 43 LVC.PA à 17,60 €, frais 1,90 € : il ne reste que 83,48 € de trésorerie', $refusals[0]->getMessage());
    }

    /**
     * La première ligne coûte 755,04 €, plus 1,90 € de frais.
     */
    #[TestWith(['756.93', 0], 'il manque un centime pour les frais')]
    #[TestWith(['756.94', 1], 'de quoi payer la ligne et ses frais')]
    public function testLaTresorerieDoitAussiCouvrirLesFrais(string $capital, int $boughtLines): void
    {
        $this->plan->getPortfolio()?->setInitialCapital($capital);
        $this->entityManager->flush();

        self::assertCount($boughtLines, $this->process($this->day(open: 20, low: 19.36, close: 19.8)));
    }

    public function testLesFraisEntrentDansLePruEtLesEspeces(): void
    {
        $this->process($this->day(open: 20, low: 19.36, close: 19.8));

        $valuation = self::getContainer()->get(PlanValuator::class)->valuate($this->plan, 19.8, new \DateTimeImmutable('2026-12-07'));
        self::assertEqualsWithDelta(7500 - 755.04 - 1.90, $valuation->cash, 0.001);
        self::assertEqualsWithDelta(756.94 / 39, $valuation->pru, 0.0001);
    }

    public function testNAchetePasUneLigneBasseSiLaPremiereEstTropChere(): void
    {
        $this->plan->getPortfolio()?->setInitialCapital('755.00');
        $this->entityManager->flush();
        foreach ($this->cycle->getLines() as $line) {
            if ($line->getRank() > 1) {
                $line->setInitialQuantity(1);
            }
        }
        $this->entityManager->flush();

        self::assertSame([], $this->process($this->day(open: 20, low: 17, close: 18)));
        self::assertSame(CycleStatus::WAITING, $this->cycle->getStatus());
    }

    public function testJournaliseLAchat(): void
    {
        $lines = $this->process($this->day(open: 20, low: 19.3, close: 19.5));

        $entry = $this->entityManager->getRepository(LogEntry::class)->findOneBy(['action' => LogAction::BUY]);
        self::assertNotNull($entry);
        self::assertSame(LogContext::RUNNING, $entry->getContext());
        self::assertSame('Achat de 39 LVC.PA à 19,36 €, frais 1,90 €', $entry->getMessage());
        self::assertSame('2026-12-07', $entry->getMarketDate()?->format('Y-m-d'));
        self::assertSame($lines[0], $entry->getLine());
    }

    /**
     * @return list<Line>
     */
    private function process(MarketDay $marketDay): array
    {
        return $this->purchaseProcessor->process($this->plan, $marketDay);
    }

    private function day(float $open, float $low, float $close, float $underlyingClose = 7600, string $date = '2026-12-07'): MarketDay
    {
        return $this->marketDay($underlyingClose, $close, date: $date, vehicleOpen: $open, vehicleHigh: max($open, $close), vehicleLow: $low);
    }

    /**
     * Achète la première ligne du premier cycle, puis remonte le deuxième : première ligne à 7 426 (19 €).
     */
    private function raiseSecondCycle(): Cycle
    {
        $this->process($this->day(open: 20, low: 19.3, close: 19.36, underlyingClose: 7520));
        $cycle = $this->cycles()[1];
        $cycle->setReferenceHigh('7900')->setEntrypoint('7426');
        foreach ($cycle->getLines() as $line) {
            [$threshold, $limit] = [1 => ['7426', '19.0000'], 2 => ['7268', '18.2000'], 3 => ['7110', '17.4000']][(int) $line->getRank()];
            $line->setUnderlyingBuyLimit($threshold)->setVehicleBuyLimit($limit);
        }
        $this->entityManager->flush();

        return $cycle;
    }

    private function makeTrading(): void
    {
        foreach ($this->cycle->getLines() as $line) {
            $line->setIsCore(false);
        }
        $this->entityManager->flush();
    }

    private function execution(Line $line): Execution
    {
        self::assertCount(1, $line->getExecutions());
        $execution = $line->getExecutions()->first();
        self::assertInstanceOf(Execution::class, $execution);

        return $execution;
    }

    /**
     * @return list<Cycle>
     */
    private function cycles(): array
    {
        return $this->entityManager->getRepository(Cycle::class)->findBy([], ['id' => 'ASC']);
    }
}
