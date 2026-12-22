<?php

declare(strict_types=1);

namespace App\Tests\Integration\Engine;

use App\Engine\CycleOpener;
use App\Engine\DailyStrategyEngine;
use App\Entity\CashMovement;
use App\Entity\Cycle;
use App\Entity\Instrument;
use App\Entity\LogEntry;
use App\Entity\PortfolioSnapshot;
use App\Entity\QuoteGap;
use App\Entity\TradingPlanSnapshot;
use App\Enum\CashMovementType;
use App\Enum\CycleStatus;
use App\Enum\LogAction;
use App\Enum\LogContext;
use App\Enum\Phase;
use App\MarketData\QuoteData;
use App\Repository\QuoteGapRepository;
use App\Repository\QuoteRepository;
use App\Service\PlanValuator;

/**
 * Scénario complet : hausse, forte baisse, rebond au-delà du plus haut, puis nouveau repli.
 *
 * Le plan démarre le 4 décembre, après une clôture à 8 000 pour le CAC et 22 € pour le LVC.
 *
 * Performance à la clôture du 7 janvier, hors frais et fiscalité : le portefeuille passe de 7 500 € à 8 657,93 €, soit +15,4 %,
 * quand le CAC gagne 1,3 % et le LVC 0,6 %.
 * - plus-values réalisées : 572,05 € ;
 * - plus-values latentes : 585,88 € (149 parts, dont 115 CORE, au PRU de 18,21 €) ;
 * - trésorerie : 5 359,07 €, pour une exposition de 38,1 % (phase 2).
 *
 * Au plus bas du 21 décembre, le portefeuille valait environ 6 380 € (-15 %), quand le LVC perdait 35 %.
 */
final class DailyStrategyEngineTest extends EngineTestCase
{
    /**
     * Clôtures du CAC et du LVC. Chaque séance ouvre à la clôture précédente, et varie sans détour jusqu'à la suivante.
     */
    private const CLOSES = [
        '2026-12-04' => [8000, 22.00],
        // Hausse
        '2026-12-07' => [8200, 23.10],
        // Baisse
        '2026-12-08' => [7900, 21.41],
        '2026-12-09' => [7700, 20.33],
        '2026-12-10' => [7500, 19.27],
        '2026-12-11' => [7350, 18.50],
        '2026-12-14' => [7200, 17.74],
        '2026-12-15' => [7050, 17.00],
        '2026-12-16' => [6900, 16.28],
        '2026-12-17' => [6750, 15.57],
        '2026-12-18' => [6600, 14.88],
        '2026-12-21' => [6450, 14.20],
        // Rebond
        '2026-12-22' => [6650, 15.08],
        '2026-12-23' => [6900, 16.21],
        '2026-12-24' => [7150, 17.38],
        '2026-12-28' => [7400, 18.60],
        '2026-12-29' => [7650, 19.86],
        '2026-12-30' => [7900, 21.16],
        '2026-12-31' => [8150, 22.50],
        '2027-01-04' => [8400, 23.88],
        '2027-01-05' => [8650, 25.30],
        // Repli
        '2027-01-06' => [8400, 23.84],
        '2027-01-07' => [8100, 22.14],
    ];

    private const FIRST_DAY = '2026-12-04';
    private const LOWEST_DAY = '2026-12-21';
    private const LAST_DAY = '2027-01-07';

    private DailyStrategyEngine $engine;
    private PlanValuator $planValuator;

    protected function setUp(): void
    {
        parent::setUp();

        $container = self::getContainer();
        $this->engine = $container->get(DailyStrategyEngine::class);
        $this->planValuator = $container->get(PlanValuator::class);

        $container->get(CycleOpener::class)->open($this->plan, 8000, $this->marketDay());
        $this->plan->setLastProcessedDate(new \DateTimeImmutable(self::FIRST_DAY));
        $this->entityManager->flush();
    }

    public function testDerouleLaStrategie(): void
    {
        $this->importUntil(self::LAST_DAY);

        self::assertSame(22, $this->engine->run($this->plan));

        self::assertSame([
            // Les seuils suivent la hausse jusqu'à 8 200 : 7 708, 7 544 et 7 380
            '09/12 Achat de 37 LVC.PA à 20,33 €, frais 1,90 €',
            '10/12 Achat de 39 LVC.PA à 19,40 €, frais 1,90 €',
            '14/12 Achat de 41 LVC.PA à 18,48 €, frais 1,90 €',
            // Deuxième cycle : 6 % sous 7 708. Le CORE dépasse 25 %, ce sont des lignes de trading
            '14/12 Achat de 42 LVC.PA à 17,93 €, frais 1,90 €',
            // Le premier cycle n'a plus que du CORE
            '14/12 Cycle clôturé (plus haut de 8 200,00)',
            '15/12 Achat de 44 LVC.PA à 17,12 €, frais 1,90 €',
            '16/12 Achat de 46 LVC.PA à 16,30 €, frais 1,90 €',
            '17/12 Achat de 47 LVC.PA à 15,82 €, frais 1,90 €',
            '18/12 Achat de 50 LVC.PA à 15,11 €, frais 1,90 €',
            '21/12 Achat de 52 LVC.PA à 14,39 €, frais 1,90 €',
            // Rebond, avec 90 % d'exposition : il faut vendre 68 parts pour repasser sous 75 %
            '24/12 Vente de 52 LVC.PA à 17,27 € (phase 4), frais 1,90 €',
            '24/12 Vente de 17 LVC.PA du CORE à 17,27 € (phase 4), frais 0,99 €',
            // 76 % d'exposition : la ligne suffit
            '28/12 Vente de 50 LVC.PA à 18,13 € (phase 4), frais 1,90 €',
            '29/12 Vente de 47 LVC.PA à 18,98 € (phase 3), frais 1,90 €',
            '29/12 Vente de 46 LVC.PA à 19,56 € (phase 3), frais 1,90 €',
            '29/12 Cycle clôturé (plus haut de 7 245,52)',
            // Capital engagé : 44 x 17,12 € = 36,7 parts à 20,54 €
            '30/12 Vente de 37 LVC.PA à 20,54 € (phase 2), frais 1,90 €',
            '30/12 7 LVC.PA conservées dans le CORE',
            '31/12 Vente de 35 LVC.PA à 21,52 € (phase 2), frais 1,90 €',
            '31/12 7 LVC.PA conservées dans le CORE',
            '31/12 Cycle clôturé (plus haut de 7 708,00)',
            // Les seuils ont suivi la hausse jusqu'à 8 650 : 8 131
            '07/01 Achat de 34 LVC.PA à 22,26 €, frais 1,90 €',
        ], $this->journal());

        self::assertSame(self::LAST_DAY, $this->plan->getLastProcessedDate()?->format('Y-m-d'));
    }

    public function testLePlanResteCoherentAChaqueSeance(): void
    {
        $phases = [];
        foreach ($this->dates() as $date) {
            $this->importUntil($date);
            self::assertSame(1, $this->engine->run($this->plan), $date);

            $valuation = $this->planValuator->valuate($this->plan, self::CLOSES[$date][1], new \DateTimeImmutable($date));
            self::assertGreaterThanOrEqual(0, $valuation->cash, $date);
            self::assertEqualsWithDelta(7500 + $valuation->realizedPnl + $valuation->unrealizedPnl, $valuation->equity, 0.01, $date);
            $phases[$valuation->phase->value] = true;

            $waiting = $this->entityManager->getRepository(Cycle::class)->findBy(['status' => CycleStatus::WAITING]);
            self::assertCount(1, $waiting, $date);
            self::assertTrue($waiting[0]->isActive(), $date);
            self::assertCount(3, $waiting[0]->getLines(), $date);
        }

        self::assertEqualsCanonicalizing([1, 2, 3, 4], array_keys($phases));
    }

    public function testTraiterLesSeancesUneParUneOuEnsembleRevientAuMeme(): void
    {
        foreach ($this->dates() as $date) {
            $this->importUntil($date);
            $this->engine->run($this->plan);
            // Chaque séance est normalement traitée par un processus différent
            $this->reload();
        }
        $oneByOne = $this->journal();

        $this->entityManager->getConnection()->executeStatement('DELETE FROM execution');
        $this->entityManager->getConnection()->executeStatement('DELETE FROM line');
        $this->entityManager->getConnection()->executeStatement('DELETE FROM cycle');
        $this->entityManager->getConnection()->executeStatement('DELETE FROM log_entry');
        $this->reload();
        self::getContainer()->get(CycleOpener::class)->open($this->plan, 8000, $this->marketDay());
        $this->plan->setLastProcessedDate(new \DateTimeImmutable(self::FIRST_DAY));
        $this->entityManager->flush();
        $this->engine->run($this->plan);

        self::assertNotEmpty($oneByOne);
        self::assertSame($oneByOne, $this->journal());
    }

    public function testEnregistreLaValeurDuPortefeuilleAChaqueSeance(): void
    {
        $this->importUntil(self::LAST_DAY);
        $this->engine->run($this->plan);

        $snapshots = $this->entityManager->getRepository(PortfolioSnapshot::class)->findBy([], ['snapshotDate' => 'ASC']);
        self::assertSame($this->dates(), array_map(static fn (PortfolioSnapshot $snapshot): ?string => $snapshot->getSnapshotDate()?->format('Y-m-d'), $snapshots));
        // Chaque valeur est celle du jour, même si toutes les séances sont traitées ensemble
        self::assertSame('7500.00', $snapshots[0]->getTotalEquity());
        self::assertSame('0.00', $snapshots[0]->getExposurePercent());
        self::assertSame('8621.67', $snapshots[21]->getTotalEquity());
        self::assertSame('547.72', $snapshots[21]->getRealizedPnlCumulative());
        self::assertSame('573.95', $snapshots[21]->getUnrealizedPnl());

        $planSnapshots = $this->entityManager->getRepository(TradingPlanSnapshot::class)->findBy([], ['snapshotDate' => 'ASC']);
        self::assertCount(22, $planSnapshots);
        self::assertSame(Phase::ONE, $planSnapshots[0]->getPhase());
        self::assertSame(Phase::FOUR, $planSnapshots[10]->getPhase());
        self::assertSame(Phase::TWO, $planSnapshots[21]->getPhase());
        self::assertSame('38.01', $planSnapshots[21]->getExposurePercent());
    }

    public function testRelancerLeMoteurNeChangeRien(): void
    {
        $this->importUntil(self::LAST_DAY);
        $this->engine->run($this->plan);
        $entryCount = \count($this->logEntries());

        self::assertSame(0, $this->engine->run($this->plan));
        self::assertCount($entryCount, $this->logEntries());
    }

    /**
     * Un apport ramène l'exposition sous 25 % avant le rebond.
     */
    public function testEnPhase1RienNEstVendu(): void
    {
        $this->importUntil(self::LOWEST_DAY);
        $this->engine->run($this->plan);
        $this->entityManager->persist(
            (new CashMovement())->setPortfolio($this->plan->getPortfolio() ?? self::fail())->setType(CashMovementType::DEPOSIT)->setAmount('50000.00')->setValueDate(new \DateTimeImmutable('2026-12-22')),
        );
        $this->entityManager->flush();

        $this->importUntil(self::LAST_DAY);
        $this->engine->run($this->plan);

        $valuation = $this->planValuator->valuate($this->plan, 22.14, new \DateTimeImmutable(self::LAST_DAY));
        self::assertSame(Phase::ONE, $valuation->phase);
        self::assertSame(0.0, $valuation->realizedPnl);
    }

    public function testRefuseDeTraiterDeuxFoisUneSeance(): void
    {
        $this->engine->process($this->plan, $this->marketDay(date: '2026-12-07'));
        $this->expectException(\DomainException::class);

        $this->engine->process($this->plan, $this->marketDay(date: '2026-12-07'));
    }

    public function testRefuseUnPlanSansDateDeDepart(): void
    {
        $this->plan->setLastProcessedDate(null);
        $this->expectException(\DomainException::class);

        $this->engine->run($this->plan);
    }

    public function testOuvreLeCycleDUnPlanQuiNEnAPas(): void
    {
        $this->entityManager->getConnection()->executeStatement('DELETE FROM line');
        $this->entityManager->getConnection()->executeStatement('DELETE FROM cycle');
        $this->reload();

        $this->engine->process($this->plan, $this->marketDay(date: '2026-12-07'));

        $cycles = $this->entityManager->getRepository(Cycle::class)->findAll();
        self::assertCount(1, $cycles);
        self::assertSame('8000.0000', $cycles[0]->getReferenceHigh());
    }

    public function testUneErreurAnnuleToutesLesActionsDeLaSeance(): void
    {
        $connection = $this->entityManager->getConnection();
        $countEntries = static fn (): mixed => $connection->fetchOne('SELECT COUNT(*) FROM log_entry');
        $entryCount = $countEntries();

        // Le nouveau plus haut est enregistré, puis le recalcul des ordres échoue : la ligne est trop petite
        $this->plan->setPositionSize('1.00');
        try {
            $this->engine->process($this->plan, $this->marketDay(underlyingHigh: 8200, date: '2026-12-07'));
            self::fail('Une exception était attendue.');
        } catch (\DomainException) {
        }

        self::assertSame($entryCount, $countEntries());
        self::assertSame(self::FIRST_DAY, $connection->fetchOne('SELECT last_processed_date FROM trading_plan'));
        self::assertEquals(8000, $connection->fetchOne('SELECT reference_high FROM cycle'));
    }

    public function testSArreteAvantUneSeanceManquanteDuVehicule(): void
    {
        $this->importUntil(self::LAST_DAY);
        $this->removeSession($this->vehicle(), '2026-12-18');

        // Du 7 au 17 décembre
        self::assertSame(9, $this->engine->run($this->plan));

        self::assertSame('2026-12-17', $this->plan->getLastProcessedDate()?->format('Y-m-d'));
        self::assertSame('2026-12-18', $this->engine->findBlockingGap($this->plan)?->getTradingDate()?->format('Y-m-d'));
    }

    public function testSArreteAvantUneSeanceManquanteDuSousJacent(): void
    {
        $this->importUntil(self::LAST_DAY);
        $this->removeSession($this->vehicle()->getUnderlying() ?? self::fail(), '2026-12-18');

        self::assertSame(9, $this->engine->run($this->plan));
        self::assertSame('^FCHI', $this->engine->findBlockingGap($this->plan)?->getInstrument()?->getSymbol());
    }

    public function testReprendLaOuIlSEtaitArreteUneFoisLaSeanceComblee(): void
    {
        $this->importUntil(self::LAST_DAY);
        $this->removeSession($this->vehicle(), '2026-12-18');
        $this->engine->run($this->plan);

        // Le cours arrive, et l'import marque la séance comblée
        $this->importUntil(self::LAST_DAY);
        self::getContainer()->get(QuoteGapRepository::class)->markFilled($this->vehicle(), new \DateTimeImmutable());

        self::assertSame(13, $this->engine->run($this->plan));
        self::assertSame(self::LAST_DAY, $this->plan->getLastProcessedDate()?->format('Y-m-d'));
        self::assertNull($this->engine->findBlockingGap($this->plan));
        // Même achat que dans le scénario sans interruption
        self::assertContains('18/12 Achat de 50 LVC.PA à 15,11 €, frais 1,90 €', $this->journal());
    }

    public function testUneSeanceEcarteeNeBloquePas(): void
    {
        $this->importUntil(self::LAST_DAY);
        $this->removeSession($this->vehicle(), '2026-12-18', ignored: true);

        // Toutes les séances, sauf le 18 décembre
        self::assertSame(21, $this->engine->run($this->plan));
        self::assertNull($this->engine->findBlockingGap($this->plan));
    }

    public function testUneSeanceManquanteDejaDepasseeNeBloquePas(): void
    {
        $this->removeSession($this->vehicle(), '2026-12-02');
        $this->importUntil(self::LAST_DAY);

        self::assertSame(22, $this->engine->run($this->plan));
    }

    public function testRefuseDeTraiterUneSeanceApresUneSeanceManquante(): void
    {
        $this->removeSession($this->vehicle(), '2026-12-07');

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('La séance du 08/12/2026 ne peut pas être traitée : celle du 07/12/2026 manque encore pour LVC.PA.');

        $this->engine->process($this->plan, $this->marketDay(date: '2026-12-08'));
    }

    /**
     * Retire le cours d'une séance et l'enregistre comme manquante, comme le ferait l'import.
     */
    private function removeSession(Instrument $instrument, string $date, bool $ignored = false): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'DELETE FROM quote WHERE instrument_id = ? AND trading_date = ?',
            [$instrument->getId(), $date],
        );

        $gap = (new QuoteGap())->setInstrument($instrument)->setTradingDate(new \DateTimeImmutable($date));
        if ($ignored) {
            $gap->ignore('Aucune source', new \DateTimeImmutable());
        }
        $this->entityManager->persist($gap);
        $this->entityManager->flush();
    }

    private function vehicle(): Instrument
    {
        return $this->plan->getVehicle() ?? self::fail();
    }

    /**
     * Importe les cotations du scénario jusqu'à une séance incluse.
     */
    private function importUntil(string $lastDate): void
    {
        $vehicle = $this->plan->getVehicle() ?? self::fail();
        $underlying = $vehicle->getUnderlying() ?? self::fail();

        $underlyingQuotes = [];
        $vehicleQuotes = [];
        $former = self::CLOSES[self::FIRST_DAY];
        foreach (self::CLOSES as $date => $closes) {
            if ($date > $lastDate) {
                break;
            }
            $tradingDate = new \DateTimeImmutable($date);
            [$underlyingQuotes[], $vehicleQuotes[]] = array_map(
                static fn (float $open, float $close): QuoteData => new QuoteData($tradingDate, $open, max($open, $close), min($open, $close), $close),
                $former,
                $closes,
            );
            $former = $closes;
        }

        $quoteRepository = self::getContainer()->get(QuoteRepository::class);
        $quoteRepository->upsert($underlying, $underlyingQuotes);
        $quoteRepository->upsert($vehicle, $vehicleQuotes);
    }

    /**
     * @return list<string> Séances à traiter
     */
    private function dates(): array
    {
        return \array_slice(array_keys(self::CLOSES), 1);
    }

    /**
     * Achats, ventes et clôtures, sans les ordres à saisir ou à modifier.
     *
     * @return list<string>
     */
    private function journal(): array
    {
        $entries = array_filter(
            $this->logEntries(),
            static fn (LogEntry $entry): bool => \in_array($entry->getAction(), [LogAction::BUY, LogAction::SELL], true) || LogContext::CLOSED === $entry->getContext(),
        );

        return array_values(array_map(
            static fn (LogEntry $entry): string => $entry->getMarketDate()?->format('d/m').' '.$entry->getMessage(),
            $entries,
        ));
    }

    private function reload(): void
    {
        $id = $this->plan->getId();
        $this->entityManager->clear();
        $this->plan = $this->entityManager->find($this->plan::class, $id) ?? self::fail();
    }
}
