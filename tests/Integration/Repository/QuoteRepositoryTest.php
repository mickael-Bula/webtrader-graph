<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\Instrument;
use App\Entity\Quote;
use App\Enum\InstrumentType;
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
