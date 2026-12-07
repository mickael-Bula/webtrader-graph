<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Instrument;
use App\Entity\User;
use App\Enum\InstrumentType;
use App\MarketData\QuoteData;
use App\Repository\QuoteRepository;
use Doctrine\ORM\EntityManagerInterface;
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

    public function testUnVisiteurEstRenvoyeVersLaConnexion(): void
    {
        $this->client->request('GET', '/api/quotes/%5EFCHI');

        self::assertResponseRedirects('/connexion');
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
