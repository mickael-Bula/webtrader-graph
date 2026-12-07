<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\Instrument;
use App\Entity\Quote;
use App\Enum\InstrumentType;
use App\MarketData\MarketDay;
use App\MarketData\QuoteData;
use App\Repository\QuoteRepository;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class QuoteRepositoryTest extends KernelTestCase
{
    private QuoteRepository $quoteRepository;
    private EntityManagerInterface $entityManager;
    private Instrument $cac;

    protected function setUp(): void
    {
        $this->quoteRepository = self::getContainer()->get(QuoteRepository::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->cac = $this->createInstrument('^FCHI');
    }

    public function testAjouteUneCotation(): void
    {
        $quote = new QuoteData(
            new \DateTimeImmutable('2026-12-04'),
            8376.5195,
            8402.9404,
            8344.6104,
            8347.4004,
            8347.4004,
            55866900
        );

        self::assertSame(1, $this->quoteRepository->upsert($this->cac, [$quote]));

        $saved = $this->findQuote($this->cac, '2026-12-04');
        self::assertSame('8376.5195', $saved->getOpen());
        self::assertSame('8402.9404', $saved->getHigh());
        self::assertSame('8344.6104', $saved->getLow());
        self::assertSame('8347.4004', $saved->getClose());
        self::assertSame('8347.4004', $saved->getAdjClose());
        self::assertSame(55866900, $saved->getVolume());
    }

    public function testAccepteUneCotationSansVolumeNiClotureAjustee(): void
    {
        $this->quoteRepository->upsert($this->cac, [$this->quote('2026-12-04', 100)]);

        $saved = $this->findQuote($this->cac, '2026-12-04');
        self::assertNull($saved->getAdjClose());
        self::assertNull($saved->getVolume());
    }

    public function testMetAJourUneCotationModifiee(): void
    {
        $this->quoteRepository->upsert($this->cac, [$this->quote('2026-12-04', 100)]);

        self::assertSame(1, $this->quoteRepository->upsert($this->cac, [$this->quote('2026-12-04', 101)]));

        self::assertSame(1, $this->quoteRepository->count());
        self::assertSame('101.0000', $this->findQuote($this->cac, '2026-12-04')->getClose());
    }

    public function testNeReecritPasUneCotationInchangee(): void
    {
        $this->quoteRepository->upsert($this->cac, [
            $this->quote('2026-12-03', 100),
            $this->quote('2026-12-04', 100),
        ]);

        $count = $this->quoteRepository->upsert($this->cac, [
            $this->quote('2026-12-03', 100),
            $this->quote('2026-12-04', 101),
            $this->quote('2026-12-07', 102),
        ]);

        self::assertSame(2, $count);
        self::assertSame(3, $this->quoteRepository->count());
    }

    public function testNeModifiePasLesCotationsDUnAutreInstrument(): void
    {
        $lvc = $this->createInstrument('LVC.PA');
        $this->quoteRepository->upsert($this->cac, [$this->quote('2026-12-04', 100)]);
        $this->quoteRepository->upsert($lvc, [$this->quote('2026-12-04', 45)]);

        self::assertSame('100.0000', $this->findQuote($this->cac, '2026-12-04')->getClose());
        self::assertSame('45.0000', $this->findQuote($lvc, '2026-12-04')->getClose());
    }

    public function testEnregistreUnLongHistorique(): void
    {
        $date = new \DateTimeImmutable('2015-01-01');
        $quotes = [];
        for ($i = 0; $i < 1201; ++$i) {
            $quotes[] = $this->quote($date->modify("+$i days")->format('Y-m-d'), 100 + $i);
        }

        self::assertSame(1201, $this->quoteRepository->upsert($this->cac, $quotes));
        self::assertSame(1201, $this->quoteRepository->count());
    }

    public function testAccepteUneListeVide(): void
    {
        self::assertSame(0, $this->quoteRepository->upsert($this->cac, []));
    }

    public function testNEnregistreRienSiUneCotationEstRefusee(): void
    {
        $quotes = [];
        $date = new \DateTimeImmutable('2015-01-01');
        for ($i = 0; $i < 600; ++$i) {
            $quotes[] = $this->quote($date->modify("+$i days")->format('Y-m-d'), 100);
        }
        // Dans le second lot : le plus haut est inférieur à la clôture
        $quotes[] = new QuoteData(
            new \DateTimeImmutable('2026-12-04'),
            100,
            100,
            100,
            110
        );

        try {
            $this->quoteRepository->upsert($this->cac, $quotes);
            self::fail('La cotation incohérente aurait dû être refusée.');
        } catch (DriverException $e) {
            self::assertStringContainsString('chk_quote_ohlc', $e->getMessage());
        }

        self::assertSame(0, $this->quoteRepository->count());
    }

    public function testRefuseUnInstrumentNonEnregistre(): void
    {
        $this->expectException(\LogicException::class);

        $this->quoteRepository->upsert(new Instrument(), [$this->quote('2026-12-04', 100)]);
    }

    public function testAssocieLesCoursDuSousJacentEtDuVehicule(): void
    {
        $lvc = $this->createInstrument('LVC.PA')->setUnderlying($this->cac);
        $date = new \DateTimeImmutable('2026-12-04');
        $this->quoteRepository->upsert($this->cac, [new QuoteData($date, 8376.5195, 8402.9404, 8344.6104, 8347.4004)]);
        $this->quoteRepository->upsert($lvc, [new QuoteData($date, 45.95, 46.35, 45.775, 45.81)]);

        $days = $this->quoteRepository->findMarketDays($lvc);

        self::assertCount(1, $days);
        self::assertSame('2026-12-04', $days[0]->date->format('Y-m-d'));
        self::assertSame('8376.5195', $days[0]->underlying->open);
        self::assertSame('8402.9404', $days[0]->underlying->high);
        self::assertSame('8344.6104', $days[0]->underlying->low);
        self::assertSame('8347.4004', $days[0]->underlying->close);
        self::assertSame('45.9500', $days[0]->vehicle->open);
        self::assertSame('46.3500', $days[0]->vehicle->high);
        self::assertSame('45.7750', $days[0]->vehicle->low);
        self::assertSame('45.8100', $days[0]->vehicle->close);
    }

    public function testNeGardeQueLesSeancesCommunesDansLOrdre(): void
    {
        $lvc = $this->createInstrument('LVC.PA')->setUnderlying($this->cac);
        $lqq = $this->createInstrument('LQQ.PA');
        $this->quoteRepository->upsert($this->cac, [
            $this->quote('2026-12-07', 8300),
            $this->quote('2026-12-02', 8200),
            $this->quote('2026-12-03', 8250),
        ]);
        $this->quoteRepository->upsert($lvc, [
            $this->quote('2026-12-07', 46),
            $this->quote('2026-12-03', 45),
            $this->quote('2026-12-04', 45.5),
        ]);
        $this->quoteRepository->upsert($lqq, [$this->quote('2026-12-02', 8), $this->quote('2026-12-07', 8)]);

        self::assertSame(['2026-12-03', '2026-12-07'], $this->marketDates($lvc));
    }

    public function testLimiteLesSeancesAPartirDUneDate(): void
    {
        $lvc = $this->createInstrument('LVC.PA')->setUnderlying($this->cac);
        $quotes = [$this->quote('2026-12-03', 100), $this->quote('2026-12-04', 100), $this->quote('2026-12-07', 100)];
        $this->quoteRepository->upsert($this->cac, $quotes);
        $this->quoteRepository->upsert($lvc, $quotes);

        self::assertSame(['2026-12-04', '2026-12-07'], $this->marketDates($lvc, '2026-12-04'));
        self::assertSame([], $this->marketDates($lvc, '2026-12-08'));
    }

    public function testRefuseUnVehiculeSansSousJacent(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('^FCHI');

        $this->quoteRepository->findMarketDays($this->cac);
    }

    public function testTrouveLaDerniereSeanceCommune(): void
    {
        $lvc = $this->createInstrument('LVC.PA')->setUnderlying($this->cac);
        $this->quoteRepository->upsert($this->cac, [$this->quote('2026-12-03', 8200), $this->quote('2026-12-04', 8300)]);
        $this->quoteRepository->upsert($lvc, [$this->quote('2026-12-03', 45), $this->quote('2026-12-04', 46), $this->quote('2026-12-07', 47)]);

        self::assertSame('2026-12-04', $this->quoteRepository->findLastMarketDay($lvc)?->date->format('Y-m-d'));
    }

    public function testNeTrouvePasDeDerniereSeanceSansCotation(): void
    {
        $lvc = $this->createInstrument('LVC.PA')->setUnderlying($this->cac);

        self::assertNull($this->quoteRepository->findLastMarketDay($lvc));
    }

    public function testNeTrouvePasDeDerniereSeanceSansCotationDuSousJacent(): void
    {
        $lvc = $this->createInstrument('LVC.PA')->setUnderlying($this->cac);
        $this->quoteRepository->upsert($lvc, [$this->quote('2026-12-03', 45)]);

        self::assertNull($this->quoteRepository->findLastMarketDay($lvc));
    }

    /**
     * @return list<string>
     */
    private function marketDates(Instrument $vehicle, ?string $from = null): array
    {
        $days = $this->quoteRepository->findMarketDays($vehicle, null === $from ? null : new \DateTimeImmutable($from));

        return array_map(static fn (MarketDay $day): string => $day->date->format('Y-m-d'), $days);
    }

    private function createInstrument(string $symbol): Instrument
    {
        $instrument = (new Instrument())
            ->setSymbol($symbol)
            ->setName($symbol)
            ->setType(InstrumentType::INDEX);
        $this->entityManager->persist($instrument);
        $this->entityManager->flush();

        return $instrument;
    }

    /**
     * @throws \Exception
     */
    private function quote(string $date, float $price): QuoteData
    {
        return new QuoteData(new \DateTimeImmutable($date), $price, $price, $price, $price);
    }

    /**
     * @throws \Exception
     */
    private function findQuote(Instrument $instrument, string $date): Quote
    {
        $quote = $this->quoteRepository->findOneBy([
            'instrument' => $instrument,
            'tradingDate' => new \DateTimeImmutable($date),
        ]);
        self::assertNotNull($quote, sprintf('La cotation du %s est absente.', $date));

        return $quote;
    }
}
