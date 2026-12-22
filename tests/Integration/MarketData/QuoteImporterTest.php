<?php

declare(strict_types=1);

namespace App\Tests\Integration\MarketData;

use App\Entity\Instrument;
use App\Entity\QuoteGap;
use App\Entity\QuoteImport;
use App\Enum\GapStatus;
use App\Enum\ImportStatus;
use App\Enum\InstrumentType;
use App\MarketData\EuronextCalendar;
use App\MarketData\MarketDataException;
use App\MarketData\QuoteData;
use App\MarketData\QuoteHistory;
use App\MarketData\QuoteImporter;
use App\Repository\MarketHolidayRepository;
use App\Repository\QuoteGapRepository;
use App\Repository\QuoteImportRepository;
use App\Repository\QuoteRepository;
use App\Tests\Double\FakeMarketDataProvider;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class QuoteImporterTest extends KernelTestCase
{
    private QuoteRepository $quoteRepository;
    private QuoteImportRepository $quoteImportRepository;
    private EntityManagerInterface $entityManager;
    private Instrument $lvc;

    protected function setUp(): void
    {
        $this->quoteRepository = self::getContainer()->get(QuoteRepository::class);
        $this->quoteImportRepository = self::getContainer()->get(QuoteImportRepository::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $this->lvc = (new Instrument())
            ->setSymbol('LVC.PA')
            ->setName('LVC')
            ->setType(InstrumentType::ETF)
            ->setFirstQuoteDate(new \DateTimeImmutable('2015-01-01'));
        $this->entityManager->persist($this->lvc);
        $this->entityManager->flush();
    }

    public function testLePremierImportReprendToutLHistorique(): void
    {
        $provider = new FakeMarketDataProvider(new QuoteHistory([$this->quote('2026-12-04', 45), $this->quote('2026-12-07', 46)]));

        $this->importer($provider)->import($this->lvc);

        self::assertSame(['LVC.PA 2015-01-01 2026-12-07'], $provider->requests);
        self::assertSame(2, $this->quoteRepository->count());

        $import = $this->savedImport();
        self::assertSame($this->lvc->getId(), $import->getInstrument()?->getId());
        self::assertSame(ImportStatus::SUCCESS, $import->getStatus());
        self::assertSame(2, $import->getRowsUpserted());
        self::assertSame('2015-01-01', $import->getRequestedFrom()?->format('Y-m-d'));
        self::assertSame('2026-12-07', $import->getRequestedTo()?->format('Y-m-d'));
        self::assertNull($import->getError());
        self::assertNotNull($import->getFinishedAt());
    }

    public function testLImportSuivantRepartDeLaDerniereSeance(): void
    {
        $this->quoteRepository->upsert($this->lvc, [$this->quote('2026-11-30', 44), $this->quote('2026-12-04', 45)]);
        $provider = new FakeMarketDataProvider(new QuoteHistory([$this->quote('2026-12-04', 45), $this->quote('2026-12-07', 46)]));

        $import = $this->importer($provider)->import($this->lvc);

        self::assertSame(['LVC.PA 2026-11-27 2026-12-07'], $provider->requests);
        self::assertSame(1, $import->getRowsUpserted());
        self::assertSame(3, $this->quoteRepository->count());
    }

    public function testLaDateDeDebutPeutEtreImposee(): void
    {
        $provider = new FakeMarketDataProvider(new QuoteHistory([]));

        $import = $this->importer($provider)->import($this->lvc, new \DateTimeImmutable('2026-01-01'));

        self::assertSame(['LVC.PA 2026-01-01 2026-12-07'], $provider->requests);
        self::assertSame(ImportStatus::SUCCESS, $import->getStatus());
        self::assertSame(0, $import->getRowsUpserted());
    }

    public function testLaDateDuJourEstCelleDeLaPlaceDeCotation(): void
    {
        $this->lvc->setExchangeTimezone('America/New_York');
        $provider = new FakeMarketDataProvider(new QuoteHistory([]));

        // 2 h du matin à Paris : encore la veille à New York
        $this->importer($provider, '2026-12-08 02:00')->import($this->lvc);

        self::assertSame(['LVC.PA 2015-01-01 2026-12-07'], $provider->requests);
    }

    public function testUnSplitFaitReprendreToutLHistorique(): void
    {
        $this->quoteRepository->upsert($this->lvc, [$this->quote('2026-11-30', 4400), $this->quote('2026-12-04', 4500)]);
        $provider = new FakeMarketDataProvider(
            new QuoteHistory([$this->quote('2026-12-04', 45), $this->quote('2026-12-07', 46)], [new \DateTimeImmutable('2026-12-07')]),
            new QuoteHistory([$this->quote('2026-11-30', 44), $this->quote('2026-12-04', 45), $this->quote('2026-12-07', 46)]),
        );

        $this->importer($provider)->import($this->lvc);

        self::assertSame(['LVC.PA 2026-11-27 2026-12-07', 'LVC.PA 2015-01-01 2026-12-07'], $provider->requests);
        self::assertSame(['44.0000', '45.0000', '46.0000'], $this->closes());
        self::assertSame('2015-01-01', $this->savedImport()->getRequestedFrom()?->format('Y-m-d'));
    }

    public function testUnSplitAncienNeRelancePasUnImportComplet(): void
    {
        $provider = new FakeMarketDataProvider(
            new QuoteHistory([$this->quote('2026-12-04', 45)], [new \DateTimeImmutable('2020-01-01')]),
        );

        $this->importer($provider)->import($this->lvc);

        self::assertCount(1, $provider->requests);
    }

    public function testLesCoursIncoherentsSontEcartesEtSignales(): void
    {
        $provider = new FakeMarketDataProvider(new QuoteHistory([
            $this->quote('2026-12-03', 44),
            // La clôture dépasse le plus haut
            new QuoteData(new \DateTimeImmutable('2026-12-04'), 45, 45, 45, 50),
            $this->quote('2026-12-07', 46),
        ]));

        $this->importer($provider)->import($this->lvc);

        self::assertSame(['44.0000', '46.0000'], $this->closes());
        $import = $this->savedImport();
        self::assertSame(ImportStatus::PARTIAL, $import->getStatus());
        self::assertSame(2, $import->getRowsUpserted());
        self::assertSame('Cours incohérents écartés : 04/12/2026', $import->getError());
    }

    public function testLesSeancesSansEchangeSontEcarteesEtSignalees(): void
    {
        $provider = new FakeMarketDataProvider(new QuoteHistory([
            $this->quote('2026-12-03', 44),
            // Cours fixe sans volume : valeur indicative publiée par Yahoo, comme le 24/10/2025
            new QuoteData(new \DateTimeImmutable('2026-12-04'), 44.4513, 44.4513, 44.4513, 44.4513, volume: 0),
            $this->quote('2026-12-07', 46),
        ]));

        $this->importer($provider)->import($this->lvc);

        self::assertSame(['44.0000', '46.0000'], $this->closes());
        $import = $this->savedImport();
        self::assertSame(ImportStatus::PARTIAL, $import->getStatus());
        self::assertSame(2, $import->getRowsUpserted());
        self::assertSame('Séances sans échange écartées : 04/12/2026', $import->getError());
    }

    public function testLesMotifsDeRejetSontCumules(): void
    {
        $provider = new FakeMarketDataProvider(new QuoteHistory([
            new QuoteData(new \DateTimeImmutable('2026-12-03'), 45, 45, 45, 50),
            new QuoteData(new \DateTimeImmutable('2026-12-04'), 44.4513, 44.4513, 44.4513, 44.4513, volume: 0),
            $this->quote('2026-12-07', 46),
        ]));

        $this->importer($provider)->import($this->lvc);

        self::assertSame(['46.0000'], $this->closes());
        self::assertSame(
            'Cours incohérents écartés : 03/12/2026 ; Séances sans échange écartées : 04/12/2026',
            $this->savedImport()->getError(),
        );
    }

    public function testUnTelechargementImpossibleEstTrace(): void
    {
        $provider = new FakeMarketDataProvider(new MarketDataException('Yahoo ne répond pas.'));

        $this->importer($provider)->import($this->lvc);

        self::assertSame(0, $this->quoteRepository->count());
        $import = $this->savedImport();
        self::assertSame(ImportStatus::FAILED, $import->getStatus());
        self::assertSame('Yahoo ne répond pas.', $import->getError());
        self::assertNotNull($import->getFinishedAt());
    }

    public function testUnEnregistrementRefuseParLaBaseEstTrace(): void
    {
        // Cours trop grand pour la colonne
        $provider = new FakeMarketDataProvider(new QuoteHistory([$this->quote('2026-12-04', 45), $this->quote('2026-12-07', 1e12)]));

        $this->importer($provider)->import($this->lvc);

        self::assertSame(0, $this->quoteRepository->count());
        $import = $this->savedImport();
        self::assertSame(ImportStatus::FAILED, $import->getStatus());
        self::assertNotNull($import->getError());
    }

    public function testRefuseUneDateDeDebutFuture(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('08/12/2026');

        $this->importer(new FakeMarketDataProvider())->import($this->lvc, new \DateTimeImmutable('2026-12-08'));
    }

    public function testRefuseUnInstrumentSansDateDeDebut(): void
    {
        $this->lvc->setFirstQuoteDate(null);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('premier cours de LVC.PA');

        $this->importer(new FakeMarketDataProvider())->import($this->lvc);
    }

    public function testEnregistreLesSeancesManquantes(): void
    {
        $this->useParisCalendar();
        // Le 15/12 manque ; reprise le 11/12, 7 jours avant la dernière séance connue
        $this->quoteRepository->upsert($this->lvc, $this->quotes('2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11', '2026-12-14', '2026-12-16', '2026-12-17', '2026-12-18'));
        $provider = new FakeMarketDataProvider(new QuoteHistory(
            $this->quotes('2026-12-21', '2026-12-22', '2026-12-23', '2026-12-24', '2026-12-28'),
        ));

        // Ni le 25/12 (férié), ni le 26/12 (samedi), ni la séance du jour ne sont manquants
        $import = $this->importer($provider, '2026-12-29 19:00')->import($this->lvc);

        self::assertSame(['LVC.PA 2026-12-11 2026-12-29'], $provider->requests);
        self::assertSame(ImportStatus::PARTIAL, $import->getStatus());
        self::assertSame('Séances manquantes : 15/12/2026', $import->getError());
        self::assertSame(['2026-12-15' => GapStatus::OPEN], $this->gaps());
    }

    public function testUneSeanceManquanteEstRetenteeJusquACeQuElleSoitComblee(): void
    {
        $this->useParisCalendar();
        $this->quoteRepository->upsert($this->lvc, $this->quotes('2026-12-14', '2026-12-16', '2026-12-17', '2026-12-18'));
        $provider = new FakeMarketDataProvider(
            new QuoteHistory($this->quotes('2026-12-21')),
            new QuoteHistory($this->quotes('2026-12-15', '2026-12-22')),
        );

        $this->importer($provider, '2026-12-22 19:00')->import($this->lvc);
        // Sans la séance manquante, l'import reprendrait le 14/12, 7 jours avant la dernière séance
        $import = $this->importer($provider, '2026-12-23 19:00')->import($this->lvc);

        self::assertSame('LVC.PA 2026-12-11 2026-12-22', $provider->requests[0]);
        self::assertSame('LVC.PA 2026-12-11 2026-12-23', $provider->requests[1]);
        self::assertSame('Séances manquantes : 11/12/2026', $import->getError());
        self::assertSame(['2026-12-11' => GapStatus::OPEN, '2026-12-15' => GapStatus::FILLED], $this->gaps());
    }

    public function testLImportReprendALaPlusAncienneSeanceManquante(): void
    {
        $this->useParisCalendar();
        $this->quoteRepository->upsert($this->lvc, $this->quotes('2026-12-21', '2026-12-22'));
        $this->entityManager->persist((new QuoteGap())->setInstrument($this->lvc)->setTradingDate(new \DateTimeImmutable('2026-11-02')));
        $this->entityManager->flush();
        $provider = new FakeMarketDataProvider(new QuoteHistory([]));

        $this->importer($provider, '2026-12-23 19:00')->import($this->lvc);

        self::assertSame(['LVC.PA 2026-11-02 2026-12-23'], $provider->requests);
    }

    public function testUneSeanceEcarteeNEstPlusRetenteeNiSignalee(): void
    {
        $this->useParisCalendar();
        $this->quoteRepository->upsert($this->lvc, $this->quotes('2026-12-14', '2026-12-16', '2026-12-17', '2026-12-18'));
        $gap = (new QuoteGap())
            ->setInstrument($this->lvc)
            ->setTradingDate(new \DateTimeImmutable('2026-12-15'))
            ->ignore('Aucune source', new \DateTimeImmutable('2026-12-19'));
        $this->entityManager->persist($gap);
        $this->entityManager->flush();
        $provider = new FakeMarketDataProvider(new QuoteHistory($this->quotes('2026-12-21', '2026-12-22')));

        $import = $this->importer($provider, '2026-12-23 19:00')->import($this->lvc);

        self::assertSame(['LVC.PA 2026-12-11 2026-12-23'], $provider->requests);
        self::assertSame('Séances manquantes : 11/12/2026', $import->getError());
        self::assertSame(['2026-12-11' => GapStatus::OPEN, '2026-12-15' => GapStatus::IGNORED], $this->gaps());
    }

    public function testSansCalendrierLesSeancesManquantesNeSontPasCherchees(): void
    {
        $this->lvc->setExchange(EuronextCalendar::EXCHANGE);
        $this->quoteRepository->upsert($this->lvc, $this->quotes('2026-12-14'));
        $provider = new FakeMarketDataProvider(new QuoteHistory([]));

        $import = $this->importer($provider, '2026-12-23 19:00')->import($this->lvc);

        self::assertSame(ImportStatus::PARTIAL, $import->getStatus());
        self::assertSame('Séances manquantes non cherchées : fériés de PAR absents pour 2026 (lancer app:calendar:init)', $import->getError());
        self::assertSame([], $this->gaps());
    }

    public function testUnInstrumentSansPlaceDeCotationNEstPasControle(): void
    {
        $this->quoteRepository->upsert($this->lvc, $this->quotes('2026-12-14'));
        $provider = new FakeMarketDataProvider(new QuoteHistory($this->quotes('2026-12-22')));

        $import = $this->importer($provider, '2026-12-23 19:00')->import($this->lvc);

        self::assertSame(ImportStatus::SUCCESS, $import->getStatus());
        self::assertSame([], $this->gaps());
    }

    public function testUneSeanceManquanteEstCombleeParEuronext(): void
    {
        $this->useParisCalendar('FR0010592014');
        $this->quoteRepository->upsert($this->lvc, $this->quotes('2026-12-14', '2026-12-16', '2026-12-17', '2026-12-18'));
        $yahoo = new FakeMarketDataProvider(new QuoteHistory($this->quotes('2026-12-21')));
        $euronext = new FakeMarketDataProvider(new QuoteHistory([
            new QuoteData(new \DateTimeImmutable('2026-12-15'), 44.17, 44.21, 43.10, 43.31, volume: 106220),
            // Séance déjà fournie par Yahoo : Euronext ne la remplace pas
            new QuoteData(new \DateTimeImmutable('2026-12-16'), 42.50, 42.80, 42.02, 42.13, volume: 273072),
        ]));

        $import = $this->importer($yahoo, '2026-12-22 19:00', $euronext)->import($this->lvc);

        self::assertSame(['FR0010592014-XPAR 2026-12-11 2026-12-15'], $euronext->requests);
        self::assertSame(ImportStatus::PARTIAL, $import->getStatus());
        self::assertSame('Séances comblées par Euronext : 15/12/2026 ; Séances manquantes : 11/12/2026', $import->getError());
        self::assertSame(2, $import->getRowsUpserted());
        self::assertSame(['2026-12-11' => GapStatus::OPEN, '2026-12-15' => GapStatus::FILLED], $this->gaps());
        self::assertSame([
            '2026-12-14' => '45.0000 yahoo',
            '2026-12-15' => '43.3100 euronext',
            '2026-12-16' => '45.0000 yahoo',
            '2026-12-17' => '45.0000 yahoo',
            '2026-12-18' => '45.0000 yahoo',
            '2026-12-21' => '45.0000 yahoo',
        ], $this->closesWithSource());
    }

    public function testEuronextNeComblePasUneSeanceSansEchange(): void
    {
        $this->useParisCalendar('FR0010592014');
        $this->quoteRepository->upsert($this->lvc, $this->quotes('2026-12-14', '2026-12-16', '2026-12-17', '2026-12-18'));
        $euronext = new FakeMarketDataProvider(new QuoteHistory([
            new QuoteData(new \DateTimeImmutable('2026-12-15'), 44.4513, 44.4513, 44.4513, 44.4513, volume: 0),
        ]));

        $import = $this->importer(new FakeMarketDataProvider(new QuoteHistory($this->quotes('2026-12-21'))), '2026-12-22 19:00', $euronext)
            ->import($this->lvc);

        self::assertSame('Séances manquantes : 11/12/2026, 15/12/2026', $import->getError());
        self::assertSame(['2026-12-11' => GapStatus::OPEN, '2026-12-15' => GapStatus::OPEN], $this->gaps());
    }

    public function testEuronextIndisponibleNEmpechePasLImport(): void
    {
        $this->useParisCalendar('FR0010592014');
        $this->quoteRepository->upsert($this->lvc, $this->quotes('2026-12-14', '2026-12-16', '2026-12-17', '2026-12-18'));
        $euronext = new FakeMarketDataProvider(new MarketDataException('Euronext ne répond pas.'));

        $import = $this->importer(new FakeMarketDataProvider(new QuoteHistory($this->quotes('2026-12-21'))), '2026-12-22 19:00', $euronext)
            ->import($this->lvc);

        self::assertSame(ImportStatus::PARTIAL, $import->getStatus());
        self::assertSame('Euronext indisponible : Euronext ne répond pas. ; Séances manquantes : 11/12/2026, 15/12/2026', $import->getError());
        self::assertSame(1, $import->getRowsUpserted());
        self::assertArrayHasKey('2026-12-21', $this->closesWithSource());
    }

    private function importer(FakeMarketDataProvider $provider, string $now = '2026-12-07 19:00', ?FakeMarketDataProvider $euronext = null): QuoteImporter
    {
        return new QuoteImporter(
            $provider,
            // Sans réponse prévue : un appel inattendu à Euronext fait échouer le test
            $euronext ?? new FakeMarketDataProvider(),
            $this->quoteRepository,
            self::getContainer()->get(QuoteGapRepository::class),
            self::getContainer()->get(MarketHolidayRepository::class),
            $this->entityManager,
            new MockClock($now, 'Europe/Paris'),
        );
    }

    private function savedImport(): QuoteImport
    {
        $this->entityManager->clear();
        $imports = $this->quoteImportRepository->findAll();
        self::assertCount(1, $imports);

        return $imports[0];
    }

    /**
     * Place le LVC sur Euronext Paris et enregistre les fériés de 2026.
     *
     * @param string|null $isin Avec un ISIN, les séances manquantes sont demandées à Euronext
     */
    private function useParisCalendar(?string $isin = null): void
    {
        $this->lvc->setExchange(EuronextCalendar::EXCHANGE)->setIsin($isin);
        $this->entityManager->flush();
        self::getContainer()->get(MarketHolidayRepository::class)
            ->insertMissing(EuronextCalendar::EXCHANGE, (new EuronextCalendar())->holidays(2026));
    }

    /**
     * Retourne l'état des séances manquantes du LVC, indexé par date.
     *
     * @return array<string, GapStatus>
     */
    private function gaps(): array
    {
        $gaps = [];
        foreach (self::getContainer()->get(QuoteGapRepository::class)->findBy(['instrument' => $this->lvc->getId()], ['tradingDate' => 'ASC']) as $gap) {
            // Les séances sont mises à jour en SQL : l'entité déjà chargée serait périmée
            $this->entityManager->refresh($gap);
            $gaps[(string) $gap->getTradingDate()?->format('Y-m-d')] = $gap->getStatus();
        }

        return $gaps;
    }

    private function quote(string $date, float $price): QuoteData
    {
        return new QuoteData(new \DateTimeImmutable($date), $price, $price, $price, $price);
    }

    /**
     * Retourne la clôture et la provenance des cours du LVC, indexées par date.
     *
     * @return array<string, string>
     */
    private function closesWithSource(): array
    {
        // Les cours sont écrits en SQL : les entités déjà chargées seraient périmées
        $this->entityManager->clear();
        $closes = [];
        foreach ($this->quoteRepository->findBy(['instrument' => $this->lvc->getId()], ['tradingDate' => 'ASC']) as $quote) {
            $closes[(string) $quote->getTradingDate()?->format('Y-m-d')] = sprintf('%s %s', $quote->getClose(), $quote->getSource()->value);
        }

        return $closes;
    }

    /**
     * @return list<QuoteData>
     */
    private function quotes(string ...$dates): array
    {
        return array_map(fn (string $date): QuoteData => $this->quote($date, 45), array_values($dates));
    }

    /**
     * @return list<string|null>
     */
    private function closes(): array
    {
        return array_map(
            static fn ($quote): ?string => $quote->getClose(),
            $this->quoteRepository->findBy(['instrument' => $this->lvc->getId()], ['tradingDate' => 'ASC']),
        );
    }
}
