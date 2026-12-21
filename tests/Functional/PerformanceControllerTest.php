<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Engine\SaleProcessor;
use App\Entity\Instrument;
use App\Entity\Portfolio;
use App\Entity\TradingPlan;
use App\Entity\User;
use App\Enum\AccountType;
use App\Enum\InstrumentType;
use App\MarketData\MarketDay;
use App\MarketData\QuoteData;
use App\Repository\ExecutionRepository;
use App\Repository\QuoteRepository;
use App\Service\ManualPosition;
use App\Service\ManualSale;
use App\Service\ManualTrade;
use App\Service\Performance\PerformanceData;
use App\Simulation\CachedSimulations;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Portefeuille de 2 900 € : 10 parts CORE achetées 18 € le 15/06/2026 et 40 parts de trading achetées 20 € le 01/10/2026.
 * Dernière séance cotée le 04/12/2026 : LVC à 23 €.
 */
final class PerformanceControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private ManualTrade $manualTrade;
    private TradingPlan $plan;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->manualTrade = $container->get(ManualTrade::class);

        $user = (new User())->setEmail('trader@example.com')->setPassword('inutilisé');
        $cac = (new Instrument())->setSymbol('^FCHI')->setName('CAC')->setType(InstrumentType::INDEX);
        $lvc = (new Instrument())->setSymbol('LVC.PA')->setName('LVC')->setType(InstrumentType::ETF)->setLeverage('2.00')->setUnderlying($cac);
        $this->plan = (new TradingPlan())->setVehicle($lvc)->setPositionSize('750.00')->setLastProcessedDate(new \DateTimeImmutable('2026-12-04'));
        $portfolio = (new Portfolio())->setName('Portefeuille')->setInitialCapital('2900.00')->setAccountType(AccountType::PEA)->addTradingPlan($this->plan);
        $user->addPortfolio($portfolio);
        foreach ([$user, $cac, $lvc, $portfolio, $this->plan] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $date = new \DateTimeImmutable('2026-12-04');
        $quoteRepository = $container->get(QuoteRepository::class);
        $quoteRepository->upsert($cac, [new QuoteData($date, 8000, 8000, 8000, 8000)]);
        $quoteRepository->upsert($lvc, [new QuoteData($date, 23, 23, 23, 23)]);

        $this->manualTrade->addPosition($this->plan, new ManualPosition(new \DateTimeImmutable('2026-06-15'), 10, 18.0, 7600.0, true, fees: 0.0));
        $this->manualTrade->addPosition($this->plan, new ManualPosition(new \DateTimeImmutable('2026-10-01'), 40, 20.0, 7800.0, false));
        $this->client->loginUser($user);
    }

    public function testSansVenteAfficheLesLotsDetenus(): void
    {
        $crawler = $this->client->request('GET', '/performance');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#no-sales', "Aucune vente pour l'instant");
        self::assertSelectorNotExists('#performance-summary, #sale-groups, #sales');
        self::assertSame(
            [['01/10/2026', 'Trading', '40', '20,00 €', '23,00 €', '920,00 €', '+15,00 %', '+118,10 €'], ['15/06/2026', 'CORE', '10', '18,00 €', '23,00 €', '230,00 €', '+27,78 %', '+50,00 €']],
            $this->rows($crawler, '#held-lots .held-lot', except: 2),
        );
        self::assertSelectorTextSame('#held-total', 'Total 50 1 150,00 € +168,10 €');
    }

    /**
     * Les simulations sont chargées après la page, par le contrôleur simulation : la page ne fait qu'en préparer la place,
     * avec l'adresse de leur version courante, que le navigateur peut garder.
     */
    public function testPrepareLaSimulationSansLaCalculer(): void
    {
        $crawler = $this->client->request('GET', '/performance');

        self::assertResponseIsSuccessful();
        $section = $crawler->filter('#strategy-simulation');
        self::assertSame('simulation', $section->attr('data-controller'));
        $version = self::getContainer()->get(CachedSimulations::class)->version($this->plan);
        self::assertNotNull($version);
        self::assertSame('/performance/simulation?v='.$version, $section->attr('data-simulation-url-value'));
        self::assertSelectorTextSame('#simulation-status', 'Chargement des simulations…');
        self::assertSelectorTextContains('#strategy-simulation noscript', 'La simulation a besoin de JavaScript.');
        // Après la comparaison avec le CAC 40
        self::assertCount(1, $crawler->filter('#period-performance + #strategy-simulation'));
    }

    /**
     * Le jeu de base n'a qu'un cours du CAC, celui de la dernière séance : rien ne permet de comparer au départ.
     */
    public function testSansCoursDeLIndiceAuDepartLaComparaisonEstIndisponible(): void
    {
        $this->client->request('GET', '/performance');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#period-performance-missing', 'Comparaison indisponible');
        self::assertSelectorNotExists('#period-portfolio');
    }

    /**
     * Portefeuille créé le jour du premier achat : départ le 14/06/2026, CAC à 7 500 puis 8 000 : +6,67 %. Le portefeuille passe de 2 900 € à
     * 3 068,10 € (espèces 1 918,10 € et 50 parts à 23 €) : +168,10 €, soit +5,80 %.
     */
    public function testComparePortefeuilleEtIndice(): void
    {
        $portfolio = $this->plan->getPortfolio();
        self::assertNotNull($portfolio);
        // La date de création est celle de l'horloge : on la fixe pour que l'essai ne dépende pas du jour où il tourne
        (new \ReflectionProperty($portfolio, 'createdAt'))->setValue($portfolio, new \DateTimeImmutable('2026-06-15 12:00'));
        $this->entityManager->flush();
        $cac = $this->plan->getVehicle()?->getUnderlying();
        self::assertNotNull($cac);
        self::getContainer()->get(QuoteRepository::class)->upsert($cac, [new QuoteData(new \DateTimeImmutable('2026-06-14'), 7500, 7500, 7500, 7500)]);

        $this->client->request('GET', '/performance');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('#period-performance-title', 'Portefeuille et CAC 40 depuis le 14/06/2026');
        self::assertSelectorTextSame('#period-portfolio', '+5,80 %');
        self::assertSelectorTextSame('#period-gain', '+168,10 €');
        self::assertSelectorTextSame('#period-index', '+6,67 %');
        self::assertSelectorTextSame('#period-gap', '-0,87 pts');
        self::assertSelectorExists('#period-portfolio.text-tv-green');
        self::assertSelectorExists('#period-gap.text-tv-red');
        self::assertSelectorNotExists('#period-performance-missing');
    }

    public function testAfficheLaVenteDePhase2EtSesPartsGratuites(): void
    {
        $this->sellInPhaseTwo();

        $crawler = $this->client->request('GET', '/performance');

        self::assertSame(
            [['04/12/2026', 'Récupération du capital', '2', '01/10/2026', '64 j', '33', '20,00 €', '24,00 €', '+20,00 %', '-11,80 €', '7 (168,00 €)', 'Gagnante', 'Corriger']],
            $this->rows($crawler, '#sales .sale'),
        );
        self::assertSelectorTextSame('#total-gain', '-11,80 €');
        self::assertSelectorNotExists('#performance-summary .text-tv-red, #sale-groups .text-tv-red, #sales .text-tv-red');
        self::assertSelectorTextSame('#winning-rate', '100 %');
        self::assertSelectorTextSame('#average-performance', '+20,00 %');
        self::assertSelectorTextSame('#average-days', '64 j');
        self::assertSelectorTextSame('#free-shares', '7');
        // PRU de (180 + 801,90) / 50 = 19,638 € : 33 × (24 − 19,638) − 1,90 €
        self::assertSelectorTextContains('#fiscal-gain', '+142,05 €');
        // Les 7 parts gratuites n'ont pas de coût : tout leur cours est un gain
        self::assertSame(['01/10/2026', 'Parts gratuites', '7', '20,00 €', '23,00 €', '161,00 €', '+15,00 %', '+161,00 €'], $this->rows($crawler, '#held-lots .held-lot', except: 2)[0]);
    }

    /**
     * @param list<string> $labels
     */
    #[TestWith(['', 'Catégorie', ['Parts gratuites', 'Récupération du capital'], true], 'par défaut')]
    #[TestWith(['?groupe=phase', 'Phase', ['Phase 2'], false], 'phase')]
    #[TestWith(['?groupe=annee', 'Année', ['2026'], false], 'année')]
    #[TestWith(['?groupe=mois', 'Mois', ['12/2026'], false], 'mois')]
    #[TestWith(['?groupe=inconnu', 'Catégorie', ['Parts gratuites', 'Récupération du capital'], true], 'valeur inconnue')]
    public function testRegroupeLesStatistiques(string $query, string $current, array $labels, bool $hasAverageGain): void
    {
        $this->sellInPhaseTwo();
        $this->manualTrade->sellCore($this->plan, new ManualSale(new \DateTimeImmutable('2026-12-08'), 17, 25.0, 8100.0));

        $crawler = $this->client->request('GET', '/performance'.$query);

        self::assertSelectorTextSame('#performance-groups nav [aria-current]', $current);
        $shown = array_column($this->rows($crawler, '#sale-groups tbody tr'), 0);
        foreach ($labels as $label) {
            self::assertContains($label, $shown);
        }
        self::assertSame($hasAverageGain, str_contains($crawler->filter('#sale-groups thead')->text(), 'Gain moyen'));
    }

    /**
     * Les deux calculs partagent autrement le réalisé et le latent, mais leur total est le même.
     */
    public function testLeGainTotalEstLeMemeQuAuPru(): void
    {
        $this->sellInPhaseTwo();
        $this->manualTrade->sellCore($this->plan, new ManualSale(new \DateTimeImmutable('2026-12-08'), 12, 25.0, 8100.0));

        $performance = self::getContainer()->get(PerformanceData::class)->build($this->plan);

        self::assertNotNull($performance);
        self::assertGreaterThan(0, $performance->heldQuantity());
        self::assertEqualsWithDelta($performance->valuation->realizedPnl + $performance->valuation->unrealizedPnl, $performance->report->overall()->totalGain() + $performance->unrealizedGain(), 1e-6);
    }

    public function testCorrigeLePrixDeVenteDepuisLeTableau(): void
    {
        $this->sellInPhaseTwo();
        $this->client->request('GET', '/performance');

        $crawler = $this->client->clickLink('Corriger');

        self::assertSelectorTextSame('#sale-order', 'Ligne R1 : 33 parts vendues le 04/12/2026');
        self::assertSelectorNotExists('#sale-lines');
        self::assertSame(['24.0000', '1.90'], [$crawler->filter('input[name="sale_price[price]"]')->attr('value'), $crawler->filter('input[name="sale_price[fees]"]')->attr('value')]);

        $this->client->submitForm('Enregistrer', ['sale_price[price]' => '24.15', 'sale_price[fees]' => '']);

        self::assertResponseRedirects('/performance', 303);
        $this->client->followRedirect();
        self::assertSelectorTextSame('.performance-flash-success', 'Prix de vente corrigé : 24,00 € → 24,15 €.');
        // 33 × 24,15 − 800 − 1,90 − 1,90 €
        self::assertSelectorTextSame('#total-gain', '-6,85 €');
    }

    public function testPrevientQuUnOrdreDeCoreCorrigePlusieursLignes(): void
    {
        $this->sellInPhaseTwo();
        $this->manualTrade->sellCore($this->plan, new ManualSale(new \DateTimeImmutable('2026-12-08'), 17, 25.0, 8100.0));
        $this->client->request('GET', '/performance');

        $this->client->clickLink('Corriger');

        self::assertSelectorTextSame('#sale-order', 'CORE : 17 parts vendues le 08/12/2026');
        self::assertSelectorTextContains('#sale-lines', 'Cet ordre a vendu les parts de 2 lignes');
    }

    #[TestWith(['', 'Le prix obtenu est obligatoire.'], 'prix absent')]
    #[TestWith(['0', 'Le prix doit être supérieur à zéro.'], 'prix nul')]
    #[TestWith(['24', 'Ce prix et ces frais sont déjà ceux qui sont enregistrés.'], 'rien ne change')]
    public function testAfficheLeRefusDUneCorrection(string $price, string $message): void
    {
        $this->sellInPhaseTwo();
        $this->client->request('GET', '/performance');
        $this->client->clickLink('Corriger');

        $this->client->submitForm('Enregistrer', ['sale_price[price]' => $price]);

        self::assertResponseIsUnprocessable();
        self::assertAnySelectorTextSame('[role="alert"]', $message);
    }

    public function testUnAchatOuLaVenteDUnAutreUtilisateurEstIntrouvable(): void
    {
        $this->sellInPhaseTwo();
        [$purchase, , $sale] = self::getContainer()->get(ExecutionRepository::class)->findChronological($this->plan);

        $this->client->request('GET', '/ventes/'.$purchase->getId().'/prix');
        self::assertResponseStatusCodeSame(404);

        $other = (new User())->setEmail('autre@example.com')->setPassword('inutilisé');
        $this->entityManager->persist($other);
        $this->entityManager->flush();
        $this->client->loginUser($other);

        $this->client->request('GET', '/ventes/'.$sale->getId().'/prix');
        self::assertResponseStatusCodeSame(404);
    }

    public function testLesMenusMenentALaPage(): void
    {
        $this->client->request('GET', '/');
        $this->client->clickLink('Performance');

        self::assertSelectorTextSame('h1', 'Performance');
        self::assertSelectorTextSame('header [aria-current="page"]', 'Performance');
    }

    public function testRenvoieVersLaConfigurationSansPortefeuille(): void
    {
        $newcomer = (new User())->setEmail('nouveau@example.com')->setPassword('inutilisé');
        $this->entityManager->persist($newcomer);
        $this->entityManager->flush();
        $this->client->loginUser($newcomer);

        $this->client->request('GET', '/performance');

        self::assertResponseRedirects('/configuration');
    }

    public function testDemandeDEtreConnecte(): void
    {
        $this->client->getCookieJar()->clear();

        $this->client->request('GET', '/performance');

        self::assertResponseRedirects('/connexion');
    }

    /**
     * Le moteur vend 33 parts à 24 € le 04/12/2026, et en garde 7 gratuites.
     */
    private function sellInPhaseTwo(): void
    {
        $date = new \DateTimeImmutable('2026-12-04');
        $marketDay = new MarketDay($date, new QuoteData($date, 8000, 8000, 8000, 8000), new QuoteData($date, 23, 24, 23, 23));

        self::assertCount(1, self::getContainer()->get(SaleProcessor::class)->process($this->plan, $marketDay));
    }

    /**
     * @param int|null $except Colonne à ignorer : la durée de détention d'un lot dépend de la date du jour
     *
     * @return list<list<string>>
     */
    private function rows(Crawler $crawler, string $selector, ?int $except = null): array
    {
        return $crawler->filter($selector)->each(static function (Crawler $row) use ($except): array {
            $cells = $row->filter('td')->each(static fn (Crawler $cell): string => $cell->text());
            if (null !== $except) {
                unset($cells[$except]);
            }

            return array_values($cells);
        });
    }
}
