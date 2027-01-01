<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Cycle;
use App\Entity\Execution;
use App\Entity\Instrument;
use App\Entity\Line;
use App\Entity\Portfolio;
use App\Entity\TradingPlan;
use App\Entity\User;
use App\Enum\AccountType;
use App\Enum\CycleStatus;
use App\Enum\ExecutionSide;
use App\Enum\InstrumentType;
use App\Enum\LineStatus;
use App\Enum\LogAction;
use App\Enum\LogContext;
use App\Enum\LogOrigin;
use App\MarketData\QuoteData;
use App\Repository\QuoteRepository;
use App\Service\TradeLogger;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class HomeControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testUnVisiteurEstRenvoyeVersLaConnexion(): void
    {
        $this->client->request('GET', '/');

        self::assertResponseRedirects('/connexion');
    }

    public function testLaPageAccueilAfficheLeDashboard(): void
    {
        $this->logIn();

        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertPageTitleSame('WebTrader');
        self::assertSelectorCount(1, 'body > [data-controller="dashboard"]');
    }

    public function testLeDashboardContientTousSesBlocs(): void
    {
        $this->logIn();

        $this->client->request('GET', '/');

        self::assertSelectorExists('header #asset-selector', "L'en-tête est absent.");
        self::assertSelectorExists('main #tv-chart-container', 'Le graphique est absent.');
        self::assertSelectorExists('main #tab-positions', 'Le panneau inférieur est absent.');
        self::assertSelectorExists('aside #watchlist-container', 'La watchlist est absente.');
        self::assertSelectorExists('aside #period-portfolio', 'La comparaison de performance est absente.');
    }

    /**
     * Le JavaScript lit et enregistre les tracés à cette adresse, et affiche ses échecs dans le bandeau.
     */
    public function testLeGraphiqueSaitOuEnregistrerLesTraces(): void
    {
        $this->logIn();

        $dashboard = $this->client->request('GET', '/')->filter('[data-controller="dashboard"]');

        self::assertSame('/api/drawings/SYMBOL', $dashboard->attr('data-dashboard-drawings-url-value'));
        self::assertNotEmpty($dashboard->attr('data-dashboard-drawings-token-value'));
        self::assertSelectorExists('#drawings-error.hidden[role="alert"] [data-dashboard-target="drawingsErrorText"]');
        self::assertSelectorExists('#drawings-error button[data-action="dashboard#hideDrawingsError"]');
    }

    /**
     * Le choix est masqué au départ : le JavaScript l'affiche pour l'or et le Brent seulement.
     */
    public function testLEnTeteProposeDAfficherLesMatieresPremieresEnEuros(): void
    {
        $this->logIn();

        $switch = $this->client->request('GET', '/')->filter('header #currency-switch.hidden');

        self::assertSame(
            [['USD', 'true', '$'], ['EUR', 'false', '€']],
            $switch->filter('button[data-action="dashboard#selectCurrency"]')->extract(['data-dashboard-currency-param', 'aria-pressed', '_text']),
        );
        self::assertSelectorCount(4, 'button[data-drawing-tool]');
    }

    public function testLEnTeteProposeLaCalculatriceAvecUnLevierDeDeux(): void
    {
        $this->logIn();

        $this->client->request('GET', '/');

        self::assertSelectorExists('header details#calculator summary', 'Le bouton de la calculatrice est absent.');
        self::assertSelectorExists('#calculator input[name="calculator-leverage"][value="2"]');
        self::assertCount(5, $this->client->getCrawler()->filter('#calculator input'));
    }

    public function testLeSimulateurDePositionEstRemplaceParLaStrategieActive(): void
    {
        $this->createPortfolio();

        $this->client->request('GET', '/');

        self::assertSelectorNotExists('#sim-entry');
        self::assertSelectorNotExists('#sim-rr-badge');
        self::assertSelectorExists('aside #active-strategy');
    }

    /**
     * Ligne de trading R2 achetée 22 € le 02/12 (cible de 26,40 €) et ordre R3 à 18,48 € ; dernier cours du LVC : 25 €.
     */
    public function testLaStrategieActiveMontreParDefautLesPositionsEnCours(): void
    {
        $this->createPortfolio();

        $this->client->request('GET', '/');

        self::assertSelectorExists('#active-strategy[data-default-view="held"]');
        self::assertSelectorNotExists('#active-strategy-held[hidden]');
        self::assertSelectorExists('#active-strategy-pending[hidden]');
        self::assertSame(
            ['Cible R2 acheté 22,00 € le 02/12/2026', '26,40 € conservée', '5,60 %'],
            $this->activeStrategyCells('held'),
        );
        self::assertSelectorTextSame('#active-strategy-entry', '7 520,00');
        self::assertSame('Écart avant revente', trim($this->client->getCrawler()->filter('#active-strategy-held thead th')->last()->text()));
    }

    /**
     * Mêmes situations que l'onglet des positions en cours.
     *
     * @param list<int> $phaseThresholds
     */
    #[DataProvider('strategySales')]
    public function testLaStrategieActiveIndiqueLesPartsARevendre(array $phaseThresholds, string $expected): void
    {
        $this->createPortfolio($phaseThresholds);

        $this->client->request('GET', '/');

        self::assertSame($expected, $this->activeStrategyCells('held')[1]);
        self::assertSelectorNotExists('#active-strategy-pending .strategy-to-sell');
    }

    /**
     * @return iterable<string, array{list<int>, string}>
     */
    public static function strategySales(): iterable
    {
        yield 'phase 2' => [[20, 50, 75], '26,40 € revendre 25 (5 en CORE)'];
        yield 'phase 3' => [[10, 20, 75], '26,40 € revendre 30'];
        yield 'phase 4' => [[1, 2, 3], '26,40 € revendre 30 (+ 32 CORE)'];
        yield 'phase 2, puis 3 à la cible' => [[10, 23, 75], '26,40 € revendre 25 (5 en CORE) 30 en phase 3'];
    }

    public function testLaStrategieActiveBasculeSurLesOrdresEnAttenteSansPositionEnCours(): void
    {
        $plan = $this->createPortfolio();
        // La ligne de trading R2 est vendue en entier
        foreach ($plan->getCycles() as $cycle) {
            foreach ($cycle->getLines() as $line) {
                if (!$line->isCore() && null !== $line->getId()) {
                    $line->addExecution((new Execution())->setSide(ExecutionSide::SELL)->setQuantity(30)->setPrice('26')->setPruBefore('22')->setRealizedPnl('120')->setTradeDate(new \DateTimeImmutable('2026-12-03')));
                    $line->setQuantity(0)->setSoldQuantity(30)->setStatus(LineStatus::CLOSED);
                }
            }
        }
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $this->client->request('GET', '/');

        self::assertSelectorExists('#active-strategy[data-default-view="pending"]');
        self::assertSelectorExists('#active-strategy-held[hidden]');
        self::assertSelectorNotExists('#active-strategy-pending[hidden]');
        self::assertSelectorExists('#strategy-levels input[name="strategy-levels"][value="pending"][checked]');
        self::assertSame(['Achat R3', '18,48 € CAC 7 360,00', '26,08 %'], $this->activeStrategyCells('pending'));
        self::assertSelectorTextContains('#active-strategy-last-high', '--');
        self::assertSelectorTextContains('#active-strategy-pending', 'Plus haut');
        self::assertSelectorTextSame('#active-strategy-pending thead th', "Cible d'achat");
        self::assertSame('Écart avant achat', trim($this->client->getCrawler()->filter('#active-strategy-pending thead th')->last()->text()));
    }

    public function testLeSwitchDeLaStrategieActiveProposeLesDeuxVues(): void
    {
        $this->createPortfolio();

        $this->client->request('GET', '/');

        $inputs = $this->client->getCrawler()->filter('#active-strategy-switch input[name="active-strategy-view"]');
        self::assertSame(['held', 'pending'], $inputs->each(static fn ($input): string => (string) $input->attr('value')));
        self::assertSelectorExists('#active-strategy-switch input[value="held"][checked]');
        self::assertSelectorNotExists('#active-strategy-switch input[value="pending"][checked]');
    }

    public function testSansPortefeuilleLaStrategieActiveEstAbsente(): void
    {
        $this->logIn();

        $this->client->request('GET', '/');

        self::assertSelectorNotExists('#active-strategy');
    }

    public function testLeMenuProposeLesOscillateurs(): void
    {
        $this->logIn();

        $this->client->request('GET', '/');

        // L'état par défaut (cases cochées, badge) n'est plus rendu par le serveur : state.js le définit
        // et le dashboard synchronise le menu au démarrage (voir tests/JavaScript/state.test.mjs)
        foreach (['chk-sma20', 'chk-sma50', 'chk-bb', 'chk-rsi', 'chk-macd'] as $id) {
            self::assertSelectorExists(sprintf('#indicators-menu input#%s[type="checkbox"]', $id), sprintf('La case %s est absente.', $id));
        }
        self::assertSelectorExists('#toggle-indicators-btn #active-ind-count', 'Le badge des indicateurs est absent.');
        self::assertSelectorExists('#legend-rsi-wrap #legend-rsi');
        self::assertSelectorExists('#legend-macd-wrap.hidden #legend-macd');
    }

    public function testInviteAConfigurerLePortefeuille(): void
    {
        $this->logIn();

        $this->client->request('GET', '/');

        self::assertSelectorTextContains('#tab-positions', 'Aucun portefeuille');
        self::assertSelectorExists('#tab-positions a[href="/configuration"]');
        self::assertSelectorNotExists('#portfolio-summary');
    }

    /**
     * Portefeuille de 7 500 € : 40 parts CORE achetées 20 €, 30 parts de trading achetées 22 €, LVC à 25 €.
     */
    public function testAfficheLesLignesDuPortefeuille(): void
    {
        $this->createPortfolio();

        $this->client->request('GET', '/');

        self::assertSelectorTextSame('#positions-count-badge', '2');
        self::assertSelectorTextContains('#portfolio-summary', 'Compte au 04/12/2026 : 7 790,00 €');
        self::assertSelectorTextContains('#portfolio-summary', 'Titres : 1 750,00 €');
        // Espèces de 6 040 €, moins l'ordre en attente : 757,68 € et 1,90 € de frais
        self::assertSelectorTextContains('#portfolio-summary', 'Disponible : 5 280,42 €');
        self::assertSame('Espèces : 6 040,00 €, dont 759,58 € bloqués par 1 ordre en attente, frais estimés compris', $this->client->getCrawler()->filter('#available-cash')->attr('title'));
        self::assertSelectorExists('#available-cash .decoration-dotted', 'Le soulignement qui invite au survol est absent.');
        self::assertSelectorTextContains('#portfolio-summary', '+/- latente : +290,00 €');

        $core = $this->client->getCrawler()->filter('#core-summary td');
        self::assertSame(['▸ CORE (1 ligne)', '40', '20,00 €', '25,00 €', '1 000,00 €', '+200,00 € (+25,00 %)', '—', '—', 'Vendre'], $core->each(static fn ($cell): string => trim(preg_replace('/\s+/', ' ', $cell->text()) ?? '')));
        self::assertSelectorExists('#core-details.hidden');
        self::assertSelectorTextContains('#core-details', 'Rang 1 · 01/12/2026');
        // Les parts CORE se vendent depuis la synthèse, pas ligne par ligne
        self::assertSelectorNotExists('#core-details a.line-sell');

        $trading = $this->client->getCrawler()->filter('#trading-lines td');
        self::assertSame(['Rang 2 · 02/12/2026', '30', '22,00 €', '25,00 €', '750,00 €', '+90,00 € (+13,64 %)', '26,40 €', '0 (conservée)', 'Corriger Vendre'], $trading->each(static fn ($cell): string => trim(preg_replace('/\s+/', ' ', $cell->text()) ?? '')));

        // PRU fiscal : (800 + 660) / 70 = 20,86 €
        self::assertSelectorTextContains('#plan-total', '20,86 € PRU');
        self::assertSelectorTextContains('#plan-total', '1 750,00 €');
    }

    /**
     * 30 parts achetées 22 €, cible à 26,40 €. Exposition de 22,5 % au dernier cours, et de 23,4 % à la cible.
     *
     * @param list<int> $phaseThresholds
     */
    #[DataProvider('quantitiesToSell')]
    public function testAfficheLaQuantiteARevendreSelonLaPhase(array $phaseThresholds, int $phase, string $expected): void
    {
        $this->createPortfolio($phaseThresholds);

        $crawler = $this->client->request('GET', '/');

        self::assertSame($expected, $crawler->filter('#trading-lines td.line-to-sell')->text());
        self::assertSame('—', $crawler->filter('#core-details td.line-to-sell')->text());
        self::assertStringContainsString(sprintf('(phase %d)', $phase), (string) $crawler->filter('#to-sell-header')->attr('title'));
        // Chaque ligne du tableau a autant de cellules que l'en-tête
        $headers = $crawler->filter('#tab-positions thead th')->count();
        foreach (['#core-summary', '#core-details', '#trading-lines', '#plan-total'] as $block) {
            self::assertCount($headers, $crawler->filter($block.' tr')->first()->filter('td'), $block);
        }
    }

    /**
     * @return iterable<string, array{list<int>, int, string}>
     */
    public static function quantitiesToSell(): iterable
    {
        yield 'phase 1' => [[25, 50, 75], 1, '0 (conservée)'];
        yield 'phase 2' => [[20, 50, 75], 2, '25 (5 en CORE)'];
        yield 'phase 3' => [[10, 20, 75], 3, '30'];
        // Exposition de 1 848 € pour une limite de 236,64 € : 62 parts, dont les 30 de la ligne
        yield 'phase 4' => [[1, 2, 3], 4, '30 (+ 32 CORE)'];
        yield 'phase 2, puis 3 à la cible' => [[10, 23, 75], 2, '25 (5 en CORE) 30 en phase 3'];
    }

    public function testSansOrdreEnAttenteToutesLesEspecesSontDisponibles(): void
    {
        $this->createPortfolio(withPendingOrder: false);

        $this->client->request('GET', '/');

        self::assertSelectorTextContains('#portfolio-summary', 'Disponible : 6 040,00 €');
        self::assertSame('Espèces : 6 040,00 €', $this->client->getCrawler()->filter('#available-cash')->attr('title'));
    }

    /**
     * L'ordre R4, saisi puis retiré, reste valable chez le courtier tant que son annulation n'y est pas confirmée.
     */
    public function testUnOrdreAAnnulerResteBloqueChezLeCourtier(): void
    {
        $this->addOrderToCancel($this->createPortfolio());

        $this->client->request('GET', '/');

        // 6 040 € d'espèces, moins 757,68 € pour R3, 43 × 17,60 € pour R4 et 1,90 € de frais par ordre
        self::assertSelectorTextContains('#portfolio-summary', 'Disponible : 4 521,72 €');
        self::assertSame('Espèces : 6 040,00 €, dont 1 518,28 € bloqués par 1 ordre en attente et 1 ordre à annuler chez le courtier, frais estimés compris', $this->client->getCrawler()->filter('#available-cash')->attr('title'));
    }

    public function testUnOrdreAAnnulerSeulBloqueSonMontant(): void
    {
        $this->addOrderToCancel($this->createPortfolio(withPendingOrder: false));

        $this->client->request('GET', '/');

        self::assertSelectorTextContains('#portfolio-summary', 'Disponible : 5 281,30 €');
        self::assertSame('Espèces : 6 040,00 €, dont 758,70 € bloqués par 1 ordre à annuler chez le courtier, frais estimés compris', $this->client->getCrawler()->filter('#available-cash')->attr('title'));
    }

    public function testAfficheLesOrdresEnAttente(): void
    {
        $this->createPortfolio();

        $this->client->request('GET', '/');

        self::assertSelectorTextSame('#orders-count-badge', '1');
        $cells = $this->client->getCrawler()->filter('#orders-tbody td');
        self::assertSame(['Rang 3 CORE', '8 000,00', '7 360,00', '18,48 €', '41', '757,68 €', 'À saisir', "Saisi Valable jusqu'au OK Annuler Retirer"], $cells->each(static fn ($cell): string => trim(preg_replace('/\s+/', ' ', $cell->text()) ?? '')));
    }

    private function logIn(): User
    {
        $user = (new User())->setEmail('trader@example.com')->setPassword('inutilisé');

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($user);
        $entityManager->flush();

        $this->client->loginUser($user);

        return $user;
    }

    /**
     * Exposition de 1 750 € sur 7 790 € : 22,46 %, en phase 1.
     */
    public function testAfficheLExpositionEtLaPhase(): void
    {
        $this->createPortfolio();

        $this->client->request('GET', '/');

        self::assertSelectorTextContains('#exposure-card', 'au 04/12/2026');
        self::assertSelectorTextSame('#exposure-phase', 'Phase 1 · Investissement');
        self::assertSelectorTextSame('#exposure-rule', 'Pas de vente : les lignes qui atteignent leur cible sont conservées.');
        self::assertSelectorTextSame('#exposure-value', '22,46 % (1 750,00 € sur 7 790,00 €)');
        self::assertSelectorTextSame('#exposure-next', "Phase 2 à 25 % : encore 197,50 € d'exposition");
        self::assertSame('width: 22.46%', $this->client->getCrawler()->filter('#exposure-bar')->attr('style'));
        // CORE : 1 000 € sur 7 790 €
        self::assertSelectorTextSame('#core-percent', '12,84 % du plan, pour une cible de 25 %');
        self::assertSelectorTextSame('#core-next-buys', 'Cible non atteinte : les prochains achats seront des lignes CORE.');
    }

    /**
     * Seuils à 5, 10 et 15 % : 1 750 € dépassent de 581,50 € les 1 168,50 € du dernier seuil.
     */
    public function testEnPhase4IndiqueLExpositionAAlleger(): void
    {
        $this->createPortfolio(phaseThresholds: [5, 10, 15]);

        $this->client->request('GET', '/');

        self::assertSelectorTextSame('#exposure-phase', "Phase 4 · Allègement de l'exposition");
        self::assertSelectorTextSame('#exposure-next', '581,50 € au-delà de 15 %, à alléger par les prochaines ventes');
    }

    /**
     * Plan doté de 10 % du portefeuille : 1 750 € pour une base de 779 €.
     */
    public function testUneExpositionAuDelaDe100PourcentRemplitLaJauge(): void
    {
        $this->createPortfolio(allocationPercent: '10.00');

        $this->client->request('GET', '/');

        self::assertSelectorTextSame('#exposure-value', '224,65 % (1 750,00 € sur 779,00 €)');
        self::assertSame('width: 100%', $this->client->getCrawler()->filter('#exposure-bar')->attr('style'));
        // CORE : 1 000 € pour une base de 779 €
        self::assertSelectorTextSame('#core-percent', '128,37 % du plan, pour une cible de 25 %');
        self::assertSelectorTextSame('#core-next-buys', 'Cible atteinte : les prochains achats seront des lignes de trading.');
    }

    /**
     * Portefeuille créé le 1er décembre, départ le 30 novembre avec le CAC à 7 500 : le portefeuille passe de 7 500 à
     * 7 790 € (+3,87 %), le CAC à 8 000 (+6,67 %).
     */
    public function testComparePortefeuilleEtCac(): void
    {
        $plan = $this->createPortfolio();
        $this->startPortfolioOn($plan, '2026-12-01', cacClose: 7500);

        $this->client->request('GET', '/');

        self::assertSelectorTextSame('#period-portfolio', '+3,87 %');
        self::assertSelectorExists('#period-portfolio.text-tv-green');
        self::assertSelectorTextSame('#period-start', 'depuis le 30/11/2026');
        self::assertSelectorTextSame('#period-index', '+6,67 %');
        self::assertSelectorTextSame('#period-gap', '-2,80 pts');
        self::assertSelectorExists('#period-gap.text-tv-red');
        self::assertSelectorNotExists('#period-missing');
    }

    public function testSansCoursDeLIndiceAuDepartLaComparaisonEstIndisponible(): void
    {
        $plan = $this->createPortfolio();
        $this->startPortfolioOn($plan, '2026-12-01');

        $this->client->request('GET', '/');

        self::assertSelectorTextSame('#period-portfolio', '--');
        self::assertSelectorTextSame('#period-index', '--');
        self::assertSelectorTextSame('#period-missing', 'comparaison indisponible');
    }

    public function testSansPortefeuilleLaComparaisonEstIndisponible(): void
    {
        $this->logIn();

        $this->client->request('GET', '/');

        self::assertSelectorTextSame('#period-portfolio', '--');
        self::assertSelectorTextSame('#period-index', '--');
    }

    /**
     * Les cartes de volatilité annualisée et d'amplitude du jour ont été remplacées par la comparaison.
     */
    public function testLaVolatiliteEtLAmplitudeNeSontPlusAffichees(): void
    {
        $this->logIn();

        $this->client->request('GET', '/');

        self::assertSelectorNotExists('#tech-volatility, #tech-range');
    }

    public function testSansPortefeuilleLaCarteDExpositionEstAbsente(): void
    {
        $this->logIn();

        $this->client->request('GET', '/');

        self::assertSelectorNotExists('#exposure-card');
    }

    /**
     * Ordre R3 en attente (7 360 / 18,48 €), ligne de trading R2 achetée 22 € (seuil de 7 520, cible de 26,40 €).
     */
    public function testTransmetLesNiveauxDeLaStrategieAuGraphique(): void
    {
        $this->createPortfolio();

        $this->client->request('GET', '/');

        // Dans le panneau du bas, pour être redessinés quand ses formulaires le remplacent
        $levels = json_decode($this->client->getCrawler()->filter('turbo-frame#bottom-panel [data-dashboard-target="levels"]')->attr('data-levels') ?? '', true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($levels);
        self::assertSame([['price' => 7360, 'title' => '+R3', 'style' => 'trigger']], $levels['pending']['^FCHI']);
        self::assertSame(['+R3', 'PRU'], array_column($levels['pending']['LVC.PA'], 'title'));
        self::assertSame([['price' => 7520, 'title' => '+R2', 'style' => 'reference']], $levels['held']['^FCHI']);
        self::assertSame(['+R2', '-R2', 'PRU'], array_column($levels['held']['LVC.PA'], 'title'));
        self::assertEqualsWithDelta(26.4, $levels['held']['LVC.PA'][1]['price'], 1e-9);
        // PRU fiscal : (800 + 660) / 70
        self::assertEqualsWithDelta(1460 / 70, $levels['held']['LVC.PA'][2]['price'], 1e-9);

        // Une ligne de trading est détenue : le graphique et la card montrent les positions en cours
        self::assertSelectorExists('#strategy-levels input[name="strategy-levels"][value="held"][checked]');
        self::assertCount(3, $this->client->getCrawler()->filter('#strategy-levels input[type="radio"]'));
    }

    /**
     * Les formulaires du panneau ne remplacent que lui ; les liens qui mènent à une autre page la chargent en entier.
     */
    public function testLePanneauDuBasSeMetAJourSansRechargerLaPage(): void
    {
        $this->createPortfolio();

        $crawler = $this->client->request('GET', '/');

        $panel = $crawler->filter('turbo-frame#bottom-panel');
        self::assertCount(1, $panel);
        self::assertCount(1, $panel->filter('#tab-orders form.order-withdraw'));
        self::assertCount(1, $panel->filter('#portfolio-summary #available-cash'));
        self::assertSame(['positions', 'orders', 'journal'], $panel->filter('.bottom-tab-btn')->each(static fn ($button): string => (string) $button->attr('data-dashboard-tab-param')));
        self::assertSame(['dashboard#showTab'], array_values(array_unique($panel->filter('.bottom-tab-btn')->each(static fn ($button): string => (string) $button->attr('data-action')))));
        self::assertSame('dashboard#toggleCore', $panel->filter('#core-toggle')->attr('data-action'));
        self::assertSame('_top', $panel->filter('#add-position')->attr('data-turbo-frame'));
    }

    public function testSansPortefeuilleAucunNiveauNiSelecteur(): void
    {
        $this->logIn();

        $this->client->request('GET', '/');

        self::assertSelectorNotExists('[data-dashboard-target="levels"]');
        self::assertSelectorExists('turbo-frame#bottom-panel a[href="/configuration"][data-turbo-frame="_top"]', 'Le lien vers la configuration doit charger toute la page.');
        self::assertSelectorNotExists('#strategy-levels');
    }

    public function testAfficheLeJournalParSeance(): void
    {
        $plan = $this->createPortfolio();
        $logger = self::getContainer()->get(TradeLogger::class);
        $cycle = $plan->getCycles()->first();
        $line = $cycle instanceof Cycle ? $cycle->getLines()->first() : null;
        self::assertInstanceOf(Line::class, $line);
        $logger->log(LogAction::SETUP, 'Configuration enregistrée', $plan, LogContext::PARAM, new \DateTimeImmutable('2026-12-01'), origin: LogOrigin::USER);
        $logger->log(LogAction::BUY, 'Achat de 40 LVC.PA à 20,00 €', $line, LogContext::RUNNING, new \DateTimeImmutable('2026-12-03'), ['rank' => 1]);
        $logger->log(LogAction::TRAILING_ADJUSTMENT, 'Nouveau plus haut : 8 000,00', $plan, LogContext::ENTRYPOINT, new \DateTimeImmutable('2026-12-03'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $this->client->request('GET', '/');

        self::assertSelectorTextSame('#journal-badge', '03/12');
        $crawler = $this->client->getCrawler();
        self::assertSame(['Jeudi 03/12/2026', 'Mardi 01/12/2026'], $crawler->filter('#tab-journal .journal-date')->each(static fn ($cell): string => trim($cell->text())));
        $rows = $crawler->filter('#tab-journal .journal-entry')->each(static fn ($row): string => trim(preg_replace('/\s+/', ' ', $row->text()) ?? ''));
        self::assertSame([
            'Ajustement Nouveau plus haut : 8 000,00',
            'Achat R1 Achat de 40 LVC.PA à 20,00 €',
            'Configuration Configuration enregistrée Manuel',
        ], $rows);
    }

    public function testUnJournalVideInviteAAttendreLaPremiereSeance(): void
    {
        $this->createPortfolio();

        $this->client->request('GET', '/');

        self::assertSelectorTextSame('#journal-badge', '—');
        self::assertSelectorTextContains('#tab-journal', 'Aucune entrée');
    }

    /**
     * R4 saisi à 43 parts à 17,60 €, puis recalculé à 17,00 € avant d'être retiré : le courtier bloque le montant saisi.
     */
    private function addOrderToCancel(TradingPlan $plan): void
    {
        $cycle = $plan->getCycles()->first();
        self::assertInstanceOf(Cycle::class, $cycle);
        $order = (new Line())->setRank(4)->setIsCore(true)->setUnderlyingBuyLimit('7200')->setVehicleBuyLimit('17.6000')->setInitialQuantity(43)
            ->markPlaced(new \DateTimeImmutable('+6 months'))
            ->setVehicleBuyLimit('17.0000')
            ->setStatus(LineStatus::CANCELLED);
        $cycle->addLine($order);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($order);
        $entityManager->flush();
    }

    /**
     * La date de création est celle de l'horloge : on la fixe pour que l'essai ne dépende pas du jour où il tourne.
     *
     * @param float|null $cacClose Cours du CAC la veille du départ ; aucun si absent
     */
    private function startPortfolioOn(TradingPlan $plan, string $createdOn, ?float $cacClose = null): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $portfolio = $plan->getPortfolio() ?? self::fail();
        (new \ReflectionProperty($portfolio, 'createdAt'))->setValue($portfolio, new \DateTimeImmutable($createdOn.' 12:00'));
        $entityManager->flush();

        if (null !== $cacClose) {
            $cac = $plan->getVehicle()?->getUnderlying() ?? self::fail();
            $eve = (new \DateTimeImmutable($createdOn))->modify('-1 day');
            self::getContainer()->get(QuoteRepository::class)->upsert($cac, [new QuoteData($eve, $cacClose, $cacClose, $cacClose, $cacClose)]);
        }
    }

    /**
     * @param list<int> $phaseThresholds
     */
    private function createPortfolio(array $phaseThresholds = [25, 50, 75], string $allocationPercent = '100.00', bool $withPendingOrder = true): TradingPlan
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $user = $this->logIn();

        $cac = (new Instrument())->setSymbol('^FCHI')->setName('CAC')->setType(InstrumentType::INDEX);
        $lvc = (new Instrument())->setSymbol('LVC.PA')->setName('LVC')->setType(InstrumentType::ETF)->setLeverage('2.00')->setUnderlying($cac);
        $plan = (new TradingPlan())->setVehicle($lvc)->setPositionSize('750.00')->setPhaseThresholds($phaseThresholds)->setAllocationPercent($allocationPercent)->setLastProcessedDate(new \DateTimeImmutable('2026-12-04'));
        $portfolio = (new Portfolio())->setName('Portefeuille')->setInitialCapital('7500.00')->setAccountType(AccountType::PEA)->addTradingPlan($plan);
        $user->addPortfolio($portfolio);
        $cycle = (new Cycle())->setEntrypoint('7520')->setReferenceHigh('8000')->setStatus(CycleStatus::RUNNING)->setIsActive(false);
        $plan->addCycle($cycle);
        foreach ([[1, 40, '20', '2026-12-01', true], [2, 30, '22', '2026-12-02', false]] as [$rank, $quantity, $price, $date, $isCore]) {
            $line = (new Line())->setRank($rank)->setUnderlyingBuyLimit('7520')->setStatus(LineStatus::RUNNING)->setIsCore($isCore)
                ->setInitialQuantity($quantity)->setQuantity($quantity)->setVehicleSellTarget($isCore ? null : '26.4000');
            $line->addExecution((new Execution())->setSide(ExecutionSide::BUY)->setQuantity($quantity)->setPrice($price)->setTradeDate(new \DateTimeImmutable($date)));
            $cycle->addLine($line);
        }
        if ($withPendingOrder) {
            $cycle->addLine((new Line())->setRank(3)->setIsCore(true)->setUnderlyingBuyLimit('7360')->setVehicleBuyLimit('18.4800')->setInitialQuantity(41));
        }
        foreach ([$cac, $lvc, $portfolio, $plan, $cycle] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();

        $date = new \DateTimeImmutable('2026-12-04');
        $quoteRepository = self::getContainer()->get(QuoteRepository::class);
        $quoteRepository->upsert($cac, [new QuoteData($date, 8000, 8000, 8000, 8000)]);
        $quoteRepository->upsert($lvc, [new QuoteData($date, 25, 25, 25, 25)]);

        return $plan;
    }

    /**
     * @return list<string>
     */
    private function activeStrategyCells(string $view): array
    {
        return $this->client->getCrawler()->filter(sprintf('#active-strategy-%s tbody td', $view))->each(static fn ($cell): string => trim(preg_replace('/\s+/', ' ', $cell->text()) ?? ''));
    }
}
