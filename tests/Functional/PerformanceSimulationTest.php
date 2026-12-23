<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Instrument;
use App\Entity\Portfolio;
use App\Entity\TradingPlan;
use App\Entity\User;
use App\Enum\AccountType;
use App\Enum\InstrumentType;
use App\MarketData\QuoteData;
use App\Repository\QuoteRepository;
use App\Simulation\CachedSimulations;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Quelques séances de fin 2025 à début 2026 : un seul départ, 2026.
 */
final class PerformanceSimulationTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private User $user;
    private Instrument $lvc;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $this->user = (new User())->setEmail('trader@example.com')->setPassword('inutilisé');
        $cac = (new Instrument())->setSymbol('^FCHI')->setName('CAC')->setType(InstrumentType::INDEX);
        $this->lvc = (new Instrument())->setSymbol('LVC.PA')->setName('LVC')->setType(InstrumentType::ETF)->setLeverage('2.00')->setUnderlying($cac);
        foreach ([$this->user, $cac, $this->lvc] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $cacQuotes = [];
        $lvcQuotes = [];
        foreach (['2025-12-31' => [8000, 20.0], '2026-01-02' => [8100, 20.5], '2026-01-05' => [7900, 19.5]] as $date => [$cacClose, $lvcClose]) {
            $tradingDate = new \DateTimeImmutable($date);
            $cacQuotes[] = new QuoteData($tradingDate, $cacClose, $cacClose, $cacClose, $cacClose);
            $lvcQuotes[] = new QuoteData($tradingDate, $lvcClose, $lvcClose, $lvcClose, $lvcClose);
        }
        $quoteRepository = self::getContainer()->get(QuoteRepository::class);
        $quoteRepository->upsert($cac, $cacQuotes);
        $quoteRepository->upsert($this->lvc, $lvcQuotes);
    }

    public function testDonneLesSimulationsDuPlan(): void
    {
        $this->createPlan((new TradingPlan())->setSpread(3));
        $this->client->loginUser($this->user);

        $this->client->request('GET', '/performance/simulation');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $json = $this->json();
        // Réglages du plan, sauf le capital et la taille des lignes, imposés
        self::assertSame(3, $json['parameters']['spread']);
        self::assertEquals(10_000, $json['parameters']['initialCapital']);
        self::assertEquals(5, $json['parameters']['positionSizePercent']);
        self::assertCount(1, $json['simulations']);
        self::assertSame(2026, $json['simulations'][0]['year']);
        self::assertSame(['2025-12-31', '2026-01-02', '2026-01-05'], $json['simulations'][0]['dates']);
        self::assertEquals([10_000, 10_125, 9875], $json['simulations'][0]['series']['cac']);
        self::assertEquals([10_000, 10_000, 10_000], $json['simulations'][0]['series']['strategy']);
    }

    public function testLeNavigateurGardeLaVersionCourante(): void
    {
        $plan = new TradingPlan();
        $this->createPlan($plan);
        $version = self::getContainer()->get(CachedSimulations::class)->version($plan);
        self::assertNotNull($version);
        $this->client->loginUser($this->user);

        $this->client->request('GET', '/performance/simulation?v='.$version);

        self::assertResponseIsSuccessful();
        $cacheControl = (string) $this->client->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringContainsString('max-age=604800', $cacheControl);
        self::assertStringContainsString('immutable', $cacheControl);
        self::assertStringNotContainsString('no-cache', $cacheControl);
    }

    public function testLeNavigateurNeGardePasUneAutreVersion(): void
    {
        $this->createPlan(new TradingPlan());
        $this->client->loginUser($this->user);

        foreach (['/performance/simulation', '/performance/simulation?v=ancienne'] as $url) {
            $this->client->request('GET', $url);

            self::assertResponseIsSuccessful();
            self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'), $url);
        }
    }

    public function testLaPagePresenteLEtudeDesAchatsMensuels(): void
    {
        $this->createPlan(new TradingPlan());
        $this->client->loginUser($this->user);

        $this->client->request('GET', '/performance');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#strategy-simulation #monthly-purchase-study h3', 'sans résultat significatif');
        self::assertSelectorCount(6, '#monthly-purchase-study tbody tr');
        self::assertSelectorTextSame('#monthly-purchase-study tbody tr:first-child', 'Rendement annuel moyen +10,0 % +9,8 % +10,4 %');
    }

    public function testSansPlanLaSimulationEstImpossible(): void
    {
        $this->client->loginUser($this->user);

        $this->client->request('GET', '/performance/simulation');

        self::assertResponseStatusCodeSame(404);
        self::assertSame(['error' => 'Configurez votre portefeuille avant de lancer une simulation.'], $this->json());
    }

    public function testSansLvcLaSimulationEstImpossible(): void
    {
        $this->createPlan(new TradingPlan());
        $this->lvc->setSymbol('AUTRE.PA');
        $this->entityManager->flush();
        $this->client->loginUser($this->user);

        $this->client->request('GET', '/performance/simulation');

        self::assertResponseStatusCodeSame(404);
        self::assertStringContainsString("L'instrument LVC.PA n'existe pas", (string) $this->json()['error']);
    }

    public function testDemandeDeSeConnecter(): void
    {
        $this->client->request('GET', '/performance/simulation');

        self::assertResponseRedirects('/connexion');
    }

    private function createPlan(TradingPlan $plan): void
    {
        $plan->setVehicle($this->lvc)->setPositionSize('750.00');
        $portfolio = (new Portfolio())->setName('Portefeuille')->setInitialCapital('7500.00')->setAccountType(AccountType::PEA)->addTradingPlan($plan);
        $this->user->addPortfolio($portfolio);
        $this->entityManager->persist($portfolio);
        $this->entityManager->persist($plan);
        $this->entityManager->flush();
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $json = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($json);

        return $json;
    }
}
