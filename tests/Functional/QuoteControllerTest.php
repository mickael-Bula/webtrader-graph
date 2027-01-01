<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Instrument;
use App\Entity\User;
use App\Enum\InstrumentType;
use App\MarketData\IntradayCandle;
use App\MarketData\IntradayDataProviderInterface;
use App\MarketData\MarketDataException;
use App\MarketData\QuoteData;
use App\MarketData\YahooFinanceProvider;
use App\Repository\QuoteRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class QuoteControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private Instrument $cac;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->cac = (new Instrument())->setSymbol('^FCHI')->setName('CAC 40')->setType(InstrumentType::INDEX);
        $this->persist($this->cac);
    }

    public function testFournitLesCotationsDuPlusAncienAuPlusRecent(): void
    {
        $lvc = (new Instrument())->setSymbol('LVC.PA')->setName('LVC')->setType(InstrumentType::ETF);
        $this->persist($lvc);
        $quoteRepository = self::getContainer()->get(QuoteRepository::class);
        $quoteRepository->upsert($this->cac, [
            new QuoteData(new \DateTimeImmutable('2026-12-07'), 8334.7695, 8388.8701, 8333.8896, 8346.75),
            new QuoteData(new \DateTimeImmutable('2026-12-04'), 8376.5195, 8402.9404, 8344.6104, 8347.4004, null, 55866900),
        ]);
        $quoteRepository->upsert($lvc, [new QuoteData(new \DateTimeImmutable('2026-12-04'), 46, 46.3, 45.7, 45.8)]);
        $this->logIn();

        $this->client->request('GET', '/api/quotes/%5EFCHI');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        // assertEquals : en JSON, 46.0 et 46 sont équivalents
        self::assertEquals([
            'symbol' => '^FCHI',
            'name' => 'CAC 40',
            'candles' => [
                ['time' => '2026-12-04', 'open' => 8376.5195, 'high' => 8402.9404, 'low' => 8344.6104, 'close' => 8347.4004, 'volume' => 55866900],
                ['time' => '2026-12-07', 'open' => 8334.7695, 'high' => 8388.8701, 'low' => 8333.8896, 'close' => 8346.75, 'volume' => 0],
            ],
        ], $this->responseData());
    }

    public function testAccepteUnInstrumentSansCotation(): void
    {
        $this->logIn();

        $this->client->request('GET', '/api/quotes/%5EFCHI');

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->responseData()['candles']);
    }

    public function testSignaleUnSymboleInconnu(): void
    {
        $this->logIn();

        $this->client->request('GET', '/api/quotes/INCONNU');

        self::assertResponseStatusCodeSame(404);
    }

    public function testNeFournitPasUnInstrumentInactif(): void
    {
        $this->cac->setIsActive(false);
        $this->persist($this->cac);
        $this->logIn();

        $this->client->request('GET', '/api/quotes/%5EFCHI');

        self::assertResponseStatusCodeSame(404);
    }

    #[TestWith(['/api/quotes/%5EFCHI'])]
    #[TestWith(['/api/quotes/%5EFCHI/intraday'])]
    public function testUnVisiteurEstRenvoyeVersLaConnexion(string $url): void
    {
        $this->client->request('GET', $url);

        self::assertResponseRedirects('/connexion');
    }

    public function testFournitLes15MinutesALHeureDeLaPlace(): void
    {
        $paris = new \DateTimeZone('Europe/Paris');
        $provider = self::createStub(IntradayDataProviderInterface::class);
        $provider->method('fetchIntradayCandles')->willReturn([
            new IntradayCandle(new \DateTimeImmutable('2026-10-23 17:15', $paris), 8300.5, 8310, 8295, 8305.25, 120),
            new IntradayCandle(new \DateTimeImmutable('2026-10-26 09:00', $paris), 8306, 8320, 8301, 8315.5),
        ]);
        self::getContainer()->set(YahooFinanceProvider::class, $provider);
        $this->logIn();

        $this->client->request('GET', '/api/quotes/%5EFCHI/intraday');

        self::assertResponseIsSuccessful();
        // Heures de Paris lues en UTC, de part et d'autre du passage à l'heure d'hiver
        self::assertEquals([
            'symbol' => '^FCHI',
            'name' => 'CAC 40',
            'candles' => [
                ['time' => strtotime('2026-10-23 17:15 UTC'), 'session' => '2026-10-23', 'open' => 8300.5, 'high' => 8310, 'low' => 8295, 'close' => 8305.25, 'volume' => 120],
                ['time' => strtotime('2026-10-26 09:00 UTC'), 'session' => '2026-10-26', 'open' => 8306, 'high' => 8320, 'low' => 8301, 'close' => 8315.5, 'volume' => 0],
            ],
        ], $this->responseData());
    }

    /**
     * Mi-mars, New York est déjà à l'heure d'été : il y a cinq heures d'écart avec Paris, au lieu de six.
     */
    public function testFournitLOrALHeureDeParisAvecLaDateDeSaSeance(): void
    {
        $newYork = new \DateTimeZone('America/New_York');
        $provider = self::createStub(IntradayDataProviderInterface::class);
        $provider->method('fetchIntradayCandles')->willReturn(array_map(
            static fn (string $time): IntradayCandle => new IntradayCandle(new \DateTimeImmutable($time, $newYork), 3500, 3510, 3490, 3505, 10),
            ['2026-02-26 16:45', '2026-02-26 18:00', '2026-03-13 16:45', '2026-03-15 18:00'],
        ));
        self::getContainer()->set(YahooFinanceProvider::class, $provider);
        $this->persist((new Instrument())->setSymbol('GC=F')->setName('Or')->setType(InstrumentType::COMMODITY));
        $this->logIn();

        $this->client->request('GET', '/api/quotes/GC%3DF/intraday');

        self::assertResponseIsSuccessful();
        self::assertSame(
            [
                ['2026-02-26 22:45', '2026-02-26'],
                ['2026-02-27 00:00', '2026-02-27'],
                ['2026-03-13 21:45', '2026-03-13'],
                ['2026-03-15 23:00', '2026-03-16'],
            ],
            array_map(
                static fn (array $candle): array => [gmdate('Y-m-d H:i', $candle['time']), $candle['session']],
                $this->responseData()['candles'],
            ),
        );
    }

    public function testSignaleUnePanneDeYahoo(): void
    {
        $provider = self::createStub(IntradayDataProviderInterface::class);
        $provider->method('fetchIntradayCandles')->willThrowException(new MarketDataException('Yahoo ne répond pas.'));
        self::getContainer()->set(YahooFinanceProvider::class, $provider);
        $this->logIn();

        $this->client->request('GET', '/api/quotes/%5EFCHI/intraday');

        self::assertResponseStatusCodeSame(503);
        self::assertSame(['error' => 'Yahoo ne répond pas.'], $this->responseData());
    }

    public function testReserveLes15MinutesAuxIndicesEtAuxMatieresPremieres(): void
    {
        $provider = $this->createMock(IntradayDataProviderInterface::class);
        $provider->expects(self::never())->method('fetchIntradayCandles');
        self::getContainer()->set(YahooFinanceProvider::class, $provider);
        $this->persist((new Instrument())->setSymbol('LVC.PA')->setName('LVC')->setType(InstrumentType::ETF));
        $this->logIn();

        $this->client->request('GET', '/api/quotes/LVC.PA/intraday');

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return array<string, mixed>
     */
    private function responseData(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function logIn(): void
    {
        $user = (new User())->setEmail('trader@example.com')->setPassword('inutilisé');
        $this->persist($user);
        $this->client->loginUser($user);
    }

    private function persist(object $entity): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($entity);
        $entityManager->flush();
    }
}
