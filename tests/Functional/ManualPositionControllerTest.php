<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Cycle;
use App\Entity\Instrument;
use App\Entity\Line;
use App\Entity\Portfolio;
use App\Entity\TradingPlan;
use App\Entity\User;
use App\Enum\AccountType;
use App\Enum\InstrumentType;
use App\MarketData\QuoteData;
use App\Repository\QuoteRepository;
use App\Service\ManualPosition;
use App\Service\ManualTrade;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Portefeuille de 7 500 €, sans achat ; dernière séance cotée le 04/12/2026 : CAC à 8 000, LVC à 22 €.
 */
final class ManualPositionControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $user = (new User())->setEmail('trader@example.com')->setPassword('inutilisé');
        $cac = (new Instrument())->setSymbol('^FCHI')->setName('CAC')->setType(InstrumentType::INDEX);
        $lvc = (new Instrument())->setSymbol('LVC.PA')->setName('LVC')->setType(InstrumentType::ETF)->setLeverage('2.00')->setUnderlying($cac);
        $plan = (new TradingPlan())->setVehicle($lvc)->setPositionSize('750.00')->setLastProcessedDate(new \DateTimeImmutable('2026-12-04'));
        $portfolio = (new Portfolio())->setName('Portefeuille')->setInitialCapital('7500.00')->setAccountType(AccountType::PEA)->addTradingPlan($plan);
        $user->addPortfolio($portfolio);
        foreach ([$user, $cac, $lvc, $portfolio, $plan] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $date = new \DateTimeImmutable('2026-12-04');
        $quoteRepository = self::getContainer()->get(QuoteRepository::class);
        $quoteRepository->upsert($cac, [new QuoteData($date, 8000, 8000, 8000, 8000)]);
        $quoteRepository->upsert($lvc, [new QuoteData($date, 22, 22, 22, 22)]);

        $this->client->loginUser($user);
    }

    public function testAfficheLeFormulaire(): void
    {
        $this->client->request('GET', '/positions/ajouter');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Ajouter une position');
        self::assertSelectorTextSame('#position-cash', 'Espèces disponibles : 7 500,00 €');
        self::assertSelectorTextSame('#manual_position_vehicleSellTarget_help', "Par défaut : prix d'achat + 20 % (10 % × levier 2).");
        self::assertSelectorNotExists('input[name="manual_position[type]"][checked]', 'Le type doit être choisi explicitement.');
    }

    public function testLesChampsDuTradingSontDesactivablesEnCore(): void
    {
        $crawler = $this->client->request('GET', '/positions/ajouter');

        self::assertSelectorExists('form[data-controller="position-type"]');
        self::assertSelectorExists('[data-position-type-target="type"][data-action="change->position-type#toggle"] input[value="core"]');
        $fields = $crawler->filter('[data-position-type-target="tradingOnly"]')->each(static fn (Crawler $field): ?string => $field->attr('name'));
        self::assertEqualsCanonicalizing(['manual_position[cycle]', 'manual_position[rank]', 'manual_position[vehicleSellTarget]'], $fields);
    }

    public function testLeBoutonDuDashboardMeneAuFormulaire(): void
    {
        $crawler = $this->client->request('GET', '/');

        self::assertSame('/positions/ajouter', $crawler->filter('#add-position')->attr('href'));
    }

    public function testEnregistreUnePositionCoreAvecLeCoursDuCacDesCotations(): void
    {
        $this->submit(['tradeDate' => '2026-12-04', 'quantity' => '100', 'vehiclePrice' => '18', 'type' => 'core']);

        self::assertResponseRedirects('/?onglet=positions', 303);
        $this->client->followRedirect();
        self::assertSelectorTextSame('.position-flash-success', 'Position enregistrée : 100 LVC.PA à 18,00 € le 04/12/2026, frais 2,90 €, en CORE.');

        $line = $this->onlyLine();
        self::assertTrue($line->isCore());
        self::assertSame(100, $line->getQuantity());
        self::assertSame('8000.0000', $line->getCycle()?->getEntrypoint());
    }

    public function testDesFraisSaisisRemplacentLaGrille(): void
    {
        $this->submit(['tradeDate' => '2026-12-04', 'quantity' => '100', 'vehiclePrice' => '18', 'fees' => '0', 'type' => 'core']);

        $this->client->followRedirect();
        self::assertSelectorTextSame('.position-flash-success', 'Position enregistrée : 100 LVC.PA à 18,00 € le 04/12/2026, en CORE.');
        $purchase = $this->onlyLine()->getExecutions()->first();
        self::assertNotFalse($purchase);
        self::assertSame('0.00', $purchase->getFees());
    }

    public function testUnCoursDuCacSaisiRemplaceLaCotation(): void
    {
        $this->submit(['tradeDate' => '2026-12-04', 'quantity' => '40', 'vehiclePrice' => '20', 'type' => 'trading', 'underlyingPrice' => '7900']);

        self::assertResponseRedirects('/?onglet=positions', 303);
        $line = $this->onlyLine();
        self::assertFalse($line->isCore());
        self::assertSame('7900.0000', $line->getCycle()?->getEntrypoint());
        self::assertSame('24.0000', $line->getVehicleSellTarget());
    }

    public function testDemandeLeCoursDuCacQuandIlNeFigurePasDansLesCotations(): void
    {
        $this->submit(['tradeDate' => '2026-06-15', 'quantity' => '100', 'vehiclePrice' => '18', 'type' => 'core']);

        self::assertResponseIsUnprocessable();
        self::assertAnySelectorTextSame('[role="alert"]', 'Aucune cotation du CAC à cette date : saisissez son cours.');
        self::assertSame(0, $this->entityManager->getRepository(Line::class)->count());
    }

    public function testAfficheLeRefusDuServiceSansPerdreLaSaisie(): void
    {
        $crawler = $this->submit(['tradeDate' => '2026-12-04', 'quantity' => '400', 'vehiclePrice' => '20', 'type' => 'core']);

        self::assertResponseIsUnprocessable();
        self::assertAnySelectorTextSame('[role="alert"]', 'Espèces insuffisantes : 7 500,00 € disponibles pour un achat de 8 007,20 €, frais compris.');
        self::assertSame('400', $crawler->filter('input[name="manual_position[quantity]"]')->attr('value'));
        self::assertSame(0, $this->entityManager->getRepository(Line::class)->count());
    }

    public function testProposeLesCyclesManuelsEnCours(): void
    {
        $this->a1();
        // Le CORE a un cycle clos : il ne peut pas recevoir de position
        $this->manualTrade()->addPosition($this->plan(), new ManualPosition(new \DateTimeImmutable('2026-06-15'), 100, 18.0, 7600.0, true));

        $crawler = $this->client->request('GET', '/positions/ajouter');

        self::assertSame(['Nouveau cycle', 'Cycle du 09/09/2026 : R1 18 à 44,67 €'], $crawler->filter('select[name="manual_position[cycle]"] option')->each(static fn (Crawler $option): string => trim($option->text())));
        // Aucune option marquée : le navigateur affiche la première, « Nouveau cycle », de valeur vide
        self::assertSame('', $crawler->filter('select[name="manual_position[cycle]"] option')->first()->attr('value'));
        self::assertSelectorNotExists('select[name="manual_position[cycle]"] option[selected]');
    }

    public function testAjouteUnePositionAuCycleDUnAchatDejaSaisi(): void
    {
        $a1 = $this->a1();
        $cycleId = (string) $a1->getCycle()?->getId();

        $this->submit(['tradeDate' => '2026-09-15', 'quantity' => '20', 'vehiclePrice' => '42.925', 'underlyingPrice' => '8080', 'type' => 'trading', 'cycle' => $cycleId]);

        self::assertResponseRedirects('/?onglet=positions', 303);
        $this->client->followRedirect();
        self::assertSelectorTextSame('.position-flash-success', 'Position enregistrée : 20 LVC.PA à 42,93 € le 15/09/2026, frais 1,90 €, R2 du cycle du 09/09/2026.');
        $a2 = $this->entityManager->getRepository(Line::class)->findOneBy(['quantity' => 20]);
        self::assertSame([$cycleId, 2], [(string) $a2?->getCycle()?->getId(), $a2?->getRank()]);
    }

    public function testGardeLeRangChoisi(): void
    {
        $this->submit(['tradeDate' => '2026-09-15', 'quantity' => '20', 'vehiclePrice' => '42.925', 'underlyingPrice' => '8080', 'type' => 'trading', 'rank' => '2']);

        self::assertResponseRedirects('/?onglet=positions', 303);
        $this->client->followRedirect();
        self::assertSelectorTextSame('.position-flash-success', 'Position enregistrée : 20 LVC.PA à 42,93 € le 15/09/2026, frais 1,90 €, R2.');
        self::assertSame(2, $this->onlyLine()->getRank());
    }

    public function testAfficheLeRefusDUnRangDejaPris(): void
    {
        $a1 = $this->a1();

        $crawler = $this->submit(['tradeDate' => '2026-09-15', 'quantity' => '20', 'vehiclePrice' => '42.925', 'underlyingPrice' => '8080', 'type' => 'trading', 'cycle' => (string) $a1->getCycle()?->getId(), 'rank' => '1']);

        self::assertResponseIsUnprocessable();
        self::assertAnySelectorTextSame('[role="alert"]', 'Le rang 1 est déjà pris dans ce cycle.');
        self::assertSame('1', $crawler->filter('input[name="manual_position[rank]"]')->attr('value'));
        self::assertSame(1, $this->entityManager->getRepository(Line::class)->count());
    }

    /**
     * Le cycle en attente du moteur n'est pas proposé : envoyé quand même, il est refusé par le formulaire.
     */
    public function testRefuseUnCycleHorsDeLaListe(): void
    {
        $waiting = (new Cycle())->setReferenceHigh('8400.0000')->setEntrypoint('7900.0000');
        $this->plan()->addCycle($waiting);
        $this->entityManager->persist($waiting);
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', '/positions/ajouter');
        $form = $crawler->selectButton('Enregistrer')->form()->disableValidation();
        foreach (['tradeDate' => '2026-09-15', 'quantity' => '20', 'vehiclePrice' => '42.925', 'underlyingPrice' => '8080', 'type' => 'trading', 'cycle' => (string) $waiting->getId()] as $field => $value) {
            $form['manual_position['.$field.']'] = $value;
        }
        $this->client->submit($form);

        self::assertResponseIsUnprocessable();
        self::assertSame(0, $this->entityManager->getRepository(Line::class)->count());
        self::assertCount(0, $waiting->getLines());
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function invalidInputs(): iterable
    {
        $valid = ['tradeDate' => '2026-12-04', 'quantity' => '100', 'vehiclePrice' => '18', 'type' => 'core'];

        yield 'quantité nulle' => [['quantity' => '0'] + $valid, 'La quantité doit être supérieure à zéro.'];
        yield 'frais négatifs' => [['fees' => '-1'] + $valid, 'Les frais ne peuvent pas être négatifs.'];
        yield 'date future' => [['tradeDate' => (new \DateTimeImmutable('tomorrow'))->format('Y-m-d')] + $valid, "La date d'achat ne peut pas être dans le futur."];
        yield 'type absent' => [array_diff_key($valid, ['type' => true]), 'Choisissez CORE ou trading.'];
        yield 'CORE avec cible' => [['vehicleSellTarget' => '25'] + $valid, "Une position CORE n'a pas de cible de revente."];
        yield 'CORE avec rang' => [['rank' => '2'] + $valid, "Une position CORE n'a pas de rang."];
        yield 'rang nul' => [['rank' => '0', 'type' => 'trading'] + $valid, 'Le rang doit être supérieur à zéro.'];
    }

    /**
     * @param array<string, string> $values
     */
    #[DataProvider('invalidInputs')]
    public function testSignaleLesChampsMalRemplis(array $values, string $message): void
    {
        $this->submit($values);

        self::assertResponseIsUnprocessable();
        self::assertAnySelectorTextSame('[role="alert"]', $message);
        self::assertSame(0, $this->entityManager->getRepository(Line::class)->count());
    }

    public function testRenvoieVersLaConfigurationSansPortefeuille(): void
    {
        $newcomer = (new User())->setEmail('nouveau@example.com')->setPassword('inutilisé');
        $this->entityManager->persist($newcomer);
        $this->entityManager->flush();
        $this->client->loginUser($newcomer);

        $this->client->request('GET', '/positions/ajouter');

        self::assertResponseRedirects('/configuration');
    }

    public function testDemandeDEtreConnecte(): void
    {
        $this->client->getCookieJar()->clear();

        $this->client->request('GET', '/positions/ajouter');

        self::assertResponseRedirects('/connexion');
    }

    /**
     * @param array<string, string> $values Champs du formulaire, sans le préfixe manual_position
     */
    private function submit(array $values): Crawler
    {
        $crawler = $this->client->request('GET', '/positions/ajouter');
        $form = $crawler->selectButton('Enregistrer')->form();
        foreach ($values as $field => $value) {
            $form['manual_position['.$field.']'] = $value;
        }

        return $this->client->submit($form);
    }

    /**
     * A1 : 18 parts à 44,67 € le 09/09/2026, en trading, dans son propre cycle manuel.
     */
    private function a1(): Line
    {
        return $this->manualTrade()->addPosition($this->plan(), new ManualPosition(new \DateTimeImmutable('2026-09-09'), 18, 44.67, 8229.0, false));
    }

    private function manualTrade(): ManualTrade
    {
        return self::getContainer()->get(ManualTrade::class);
    }

    private function plan(): TradingPlan
    {
        return $this->entityManager->getRepository(TradingPlan::class)->findOneBy([]) ?? self::fail('Le plan doit exister.');
    }

    private function onlyLine(): Line
    {
        $lines = $this->entityManager->getRepository(Line::class)->findAll();
        self::assertCount(1, $lines);

        return $lines[0];
    }
}
