<?php

declare(strict_types=1);

namespace App\Tests\Integration\MarketData;

use App\Entity\Instrument;
use App\Entity\QuoteImport;
use App\Enum\ImportStatus;
use App\Enum\InstrumentType;
use App\MarketData\MarketDataException;
use App\MarketData\QuoteData;
use App\MarketData\QuoteHistory;
use App\MarketData\QuoteImporter;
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

    private function importer(FakeMarketDataProvider $provider, string $now = '2026-12-07 19:00'): QuoteImporter
    {
        return new QuoteImporter($provider, $this->quoteRepository, $this->entityManager, new MockClock($now, 'Europe/Paris'));
    }

    private function savedImport(): QuoteImport
    {
        $this->entityManager->clear();
        $imports = $this->quoteImportRepository->findAll();
        self::assertCount(1, $imports);

        return $imports[0];
    }

    private function quote(string $date, float $price): QuoteData
    {
        return new QuoteData(new \DateTimeImmutable($date), $price, $price, $price, $price);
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
