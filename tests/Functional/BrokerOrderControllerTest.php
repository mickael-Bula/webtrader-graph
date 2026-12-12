<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Engine\CycleOpener;
use App\Entity\Instrument;
use App\Entity\Line;
use App\Entity\Portfolio;
use App\Entity\TradingPlan;
use App\Entity\User;
use App\Enum\AccountType;
use App\Enum\InstrumentType;
use App\Enum\LineStatus;
use App\MarketData\MarketDay;
use App\MarketData\QuoteData;
use App\Repository\QuoteRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Trois ordres en attente, calculés pour une clôture à 8 000 et 22 € : R1 (39 à 19,36 €), R2 (41 à 18,48 €) et R3 (43 à
 * 17,60 €). Les dates sont relatives au jour du test, car l'état d'un ordre dépend de la date du jour.
 */
final class BrokerOrderControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private User $user;

    /** @var array<int, Line> Ordres par rang */
    private array $orders = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $this->user = (new User())->setEmail('trader@example.com')->setPassword('inutilisé');
        $cac = (new Instrument())->setSymbol('^FCHI')->setName('CAC')->setType(InstrumentType::INDEX);
        $lvc = (new Instrument())->setSymbol('LVC.PA')->setName('LVC')->setType(InstrumentType::ETF)->setLeverage('2.00')->setUnderlying($cac);
        $plan = (new TradingPlan())->setVehicle($lvc)->setPositionSize('750.00')->setLastProcessedDate(new \DateTimeImmutable('2026-12-04'));
        $portfolio = (new Portfolio())->setName('Portefeuille')->setInitialCapital('7500.00')->setAccountType(AccountType::PEA)->addTradingPlan($plan);
        $this->user->addPortfolio($portfolio);
        foreach ([$this->user, $cac, $lvc, $portfolio, $plan] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $date = new \DateTimeImmutable('2026-12-04');
        $marketDay = new MarketDay($date, new QuoteData($date, 8000, 8000, 8000, 8000), new QuoteData($date, 22, 22, 22, 22));
        $quoteRepository = self::getContainer()->get(QuoteRepository::class);
        $quoteRepository->upsert($cac, [$marketDay->underlying]);
        $quoteRepository->upsert($lvc, [$marketDay->vehicle]);
        foreach (self::getContainer()->get(CycleOpener::class)->open($plan, 8000, $marketDay)->getLines() as $line) {
            $this->orders[(int) $line->getRank()] = $line;
        }
        $this->entityManager->flush();

        $this->client->loginUser($this->user);
    }

    /**
     * R1 est à jour, R2 à renouveler, R3 recalculé depuis sa saisie ; un ordre R4 saisi a été annulé par la stratégie.
     */
    public function testAfficheLEtatDeChaqueOrdreChezLeCourtier(): void
    {
        $this->orders[1]->markPlaced(new \DateTimeImmutable('+6 months'));
        $this->orders[2]->markPlaced(new \DateTimeImmutable('+10 days'));
        $this->orders[3]->markPlaced(new \DateTimeImmutable('+6 months'))->setVehicleBuyLimit('17.0000');
        $cancelled = (new Line())->setRank(4)->setUnderlyingBuyLimit('7040')->setVehicleBuyLimit('16.7200')->setInitialQuantity(44)
            ->markPlaced(new \DateTimeImmutable('+6 months'))->setStatus(LineStatus::CANCELLED);
        $this->orders[1]->getCycle()?->addLine($cancelled);
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', '/');

        self::assertSame(['À annuler', 'À jour', 'À renouveler', 'À modifier'], $this->states($crawler));
        self::assertSame('Saisi : 43 à 17,60 €', $crawler->filter('.broker-state span:first-child')->eq(3)->attr('title'));
        self::assertStringContainsString('line-through', $crawler->filter('.broker-order')->first()->filter('td')->eq(3)->attr('class') ?? '');
        self::assertSame(['Annulé', 'Retirer', "Saisi Valable jusqu'au OK Annuler Retirer", "Saisi Valable jusqu'au OK Annuler Retirer"], $crawler->filter('.broker-order td:last-child')->each(static fn (Crawler $cell): string => trim(preg_replace('/\s+/', ' ', $cell->text()) ?? '')));
        self::assertSelectorTextSame('#orders-count-badge', '3');
    }

    /**
     * Les formulaires « Saisi » s'ouvrent dans une fenêtre flottante, qui se referme sans enregistrer.
     */
    public function testLesFormulairesSaisiSOuvrentDansUneFenetreQuiSeReferme(): void
    {
        $crawler = $this->client->request('GET', '/');

        foreach (['#all-orders-placed', '.order-placed'] as $selector) {
            $popover = $crawler->filter($selector)->first();
            self::assertSame('popover', $popover->attr('data-controller'), $selector);
            self::assertStringContainsString('absolute', $popover->filter('form')->attr('class') ?? '', $selector);
            self::assertSame('Annuler', trim($popover->filter('button[data-action="popover#close"]')->text()), $selector);
            self::assertSame('button', $popover->filter('button[data-action="popover#close"]')->attr('type'), 'Le bouton Annuler ne doit pas envoyer le formulaire.');
        }
    }

    /**
     * Pendant l'envoi, le bouton l'indique : un clic ne semble plus perdu quand la réponse tarde.
     */
    public function testLesBoutonsDuPanneauIndiquentLEnvoiEnCours(): void
    {
        $crawler = $this->client->request('GET', '/');

        $buttons = $crawler->filter('#tab-orders form button[type="submit"]');
        self::assertGreaterThan(0, $buttons->count());
        self::assertSame(['Envoi…'], array_values(array_unique($buttons->each(static fn (Crawler $button): string => (string) $button->attr('data-turbo-submits-with')))));
    }

    public function testUnOrdreExpireEstASaisirDeNouveau(): void
    {
        $this->orders[1]->markPlaced(new \DateTimeImmutable('-1 day'));
        $this->entityManager->flush();

        self::assertSame('Expiré', $this->states($this->client->request('GET', '/'))[0]);
    }

    public function testSansActionLeBadgeCompteLesOrdres(): void
    {
        foreach ($this->orders as $order) {
            $order->markPlaced(new \DateTimeImmutable('+6 months'));
        }
        $this->entityManager->flush();

        $this->client->request('GET', '/');

        self::assertSelectorTextSame('#orders-count-badge', '3');
        self::assertSelectorNotExists('#all-orders-placed');
        self::assertSelectorNotExists('.order-placed');
    }

    public function testConfirmeLaSaisieDUnOrdre(): void
    {
        $crawler = $this->client->request('GET', '/');
        $expiresAt = (new \DateTimeImmutable('+3 months'))->format('Y-m-d');

        $this->client->submit($crawler->filter('.order-placed form')->first()->form(['expiresAt' => $expiresAt]));

        self::assertResponseRedirects('/?onglet=ordres', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextSame('.broker-flash-success', "L'ordre R1 est enregistré comme saisi.");
        self::assertSame(['À jour', 'À saisir', 'À saisir'], $this->states($crawler));
        $order = $this->reload(1);
        self::assertSame([39, '19.3600', $expiresAt], [$order->getPlacedQuantity(), $order->getPlacedVehicleLimit(), $order->getExpiresAt()?->format('Y-m-d')]);
    }

    /**
     * Le même formulaire envoyé deux fois, par exemple quand la réponse tarde : pas de message d'erreur.
     */
    public function testUnDeuxiemeEnvoiDeLaSaisieNEstPasUneErreur(): void
    {
        $form = $this->client->request('GET', '/')->filter('.order-placed form')->first()->form(['expiresAt' => (new \DateTimeImmutable('+3 months'))->format('Y-m-d')]);
        $this->client->submit($form);
        $this->client->followRedirect();

        $this->client->submit($form);

        $crawler = $this->client->followRedirect();
        self::assertSelectorTextSame('.broker-flash-success', "L'ordre R1 est déjà enregistré comme saisi.");
        self::assertSelectorNotExists('.broker-flash-error');
        self::assertSame(['À jour', 'À saisir', 'À saisir'], $this->states($crawler));
    }

    public function testUnDeuxiemeEnvoiDeLaSaisieGroupeeNEstPasUneErreur(): void
    {
        $form = $this->client->request('GET', '/')->filter('#all-orders-placed form')->form(['expiresAt' => (new \DateTimeImmutable('+3 months'))->format('Y-m-d')]);
        $this->client->submit($form);
        $this->client->followRedirect();

        $this->client->submit($form);

        $this->client->followRedirect();
        self::assertSelectorTextSame('.broker-flash-success', 'Les ordres sont déjà enregistrés comme saisis.');
        self::assertSelectorNotExists('.broker-flash-error');
    }

    /**
     * Une réussite disparaît seule ; une erreur reste jusqu'à ce qu'on la ferme. Les deux ont une croix.
     */
    public function testLesMessagesSeFermentEtSeulesLesReussitesDisparaissentSeules(): void
    {
        // Chaque message ne s'affiche qu'une fois : une saisie valide, puis une date passée
        foreach (['success' => ['+3 months', '5000'], 'error' => ['2020-01-01', '0']] as $type => [$expiresAt, $delay]) {
            $form = $this->client->request('GET', '/')->filter('.order-placed form')->first()->form(['expiresAt' => (new \DateTimeImmutable($expiresAt))->format('Y-m-d')]);
            $this->client->submit($form);

            $flash = $this->client->followRedirect()->filter(".broker-flash-{$type}")->closest('[data-controller="flash"]');
            self::assertNotNull($flash, $type);
            self::assertSame($delay, $flash->attr('data-flash-auto-hide-value'), $type);
            self::assertSame('button', $flash->filter('button[data-action="flash#close"]')->attr('type'), $type);
        }
    }

    public function testLaPageRevientSurLOngletDesOrdres(): void
    {
        $this->client->request('GET', '/?onglet=ordres');

        self::assertSelectorNotExists('#tab-orders.hidden');
        self::assertSelectorExists('#tab-positions.hidden');
        self::assertStringContainsString('border-tv-blue', $this->client->getCrawler()->filter('[data-tab="orders"]')->attr('class') ?? '');
    }

    public function testConfirmeLaSaisieDeTousLesOrdres(): void
    {
        $crawler = $this->client->request('GET', '/');

        $this->client->submit($crawler->filter('#all-orders-placed form')->form(['expiresAt' => (new \DateTimeImmutable('+3 months'))->format('Y-m-d')]));

        $crawler = $this->client->followRedirect();
        self::assertSelectorTextSame('.broker-flash-success', '3 ordres enregistrés comme saisis.');
        self::assertSame(['À jour', 'À jour', 'À jour'], $this->states($crawler));
    }

    public function testRefuseUneDateDeValiditePassee(): void
    {
        $crawler = $this->client->request('GET', '/');

        $this->client->submit($crawler->filter('.order-placed form')->first()->form(['expiresAt' => '2020-01-01']));

        $this->client->followRedirect();
        self::assertSelectorTextSame('.broker-flash-error', 'La date de validité est déjà passée.');
        self::assertNull($this->reload(1)->getPlacedQuantity());
    }

    public function testRefuseUneDateInvalide(): void
    {
        $crawler = $this->client->request('GET', '/');

        $this->client->submit($crawler->filter('.order-placed form')->first()->form(['expiresAt' => '31/12/2027']));

        $this->client->followRedirect();
        self::assertSelectorTextSame('.broker-flash-error', 'La date de validité est invalide.');
    }

    public function testConfirmeLAnnulationDUnOrdre(): void
    {
        $this->orders[2]->markPlaced(new \DateTimeImmutable('+6 months'))->setStatus(LineStatus::CANCELLED);
        $this->entityManager->flush();
        $crawler = $this->client->request('GET', '/');

        $this->client->submit($crawler->filter('form[action$="/annule"]')->form());

        $crawler = $this->client->followRedirect();
        self::assertSelectorTextSame('.broker-flash-success', "L'annulation de l'ordre R2 est enregistrée.");
        self::assertSame(['À saisir', 'À saisir'], $this->states($crawler));
        self::assertNull($this->reload(2)->getPlacedQuantity());
    }

    public function testRetireUnOrdreJamaisSaisi(): void
    {
        $crawler = $this->client->request('GET', '/');
        $form = $crawler->filter('form.order-withdraw')->eq(1);
        self::assertSame("Retirer l'ordre R2 ?", $form->attr('data-turbo-confirm'));
        self::assertSame('Retirer', $form->attr('data-confirm-label'));
        $id = $this->orders[2]->getId();

        $this->client->submit($form->form());

        self::assertResponseRedirects('/?onglet=ordres', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextSame('.broker-flash-success', "L'ordre R2 est retiré.");
        self::assertSame(['À saisir', 'À saisir'], $this->states($crawler));
        $this->entityManager->clear();
        self::assertNull($this->entityManager->find(Line::class, $id));
    }

    /**
     * La confirmation passe par une modale de la page, et non par la fenêtre du navigateur (assets/confirm_dialog.js).
     */
    public function testLaPageContientLaModaleDeConfirmation(): void
    {
        $crawler = $this->client->request('GET', '/');

        $dialog = $crawler->filter('dialog#confirm-dialog');
        self::assertCount(1, $dialog);
        self::assertSame('dialog', $dialog->filter('form')->attr('method'));
        self::assertCount(1, $dialog->filter('[data-confirm-message]'));
        self::assertSame(['cancel', 'confirm'], $dialog->filter('button')->each(static fn (Crawler $button): string => (string) $button->attr('value')));
        self::assertNotNull($dialog->filter('button[value="cancel"]')->attr('autofocus'), 'Le focus doit aller sur Annuler.');
    }

    public function testUnOrdreSaisiRetireResteAAnnulerChezLeCourtier(): void
    {
        $this->orders[2]->markPlaced(new \DateTimeImmutable('+6 months'));
        $this->entityManager->flush();
        $crawler = $this->client->request('GET', '/');

        $this->client->submit($crawler->filter('form.order-withdraw')->eq(1)->form());

        $crawler = $this->client->followRedirect();
        self::assertSelectorTextSame('.broker-flash-success', "L'ordre R2 est retiré : annulez-le chez le courtier, puis confirmez avec « Annulé ».");
        self::assertSame(['À annuler', 'À saisir', 'À saisir'], $this->states($crawler));
        self::assertSame(LineStatus::CANCELLED, $this->reload(2)->getStatus());
    }

    public function testLeDernierOrdreDuCycleEnAttenteNePeutPasEtreRetire(): void
    {
        $crawler = $this->client->request('GET', '/');
        $lastForm = $crawler->filter('form.order-withdraw')->eq(2)->form();
        $this->client->submit($crawler->filter('form.order-withdraw')->eq(0)->form());
        $crawler = $this->client->request('GET', '/');
        $this->client->submit($crawler->filter('form.order-withdraw')->eq(0)->form());

        $crawler = $this->client->request('GET', '/');
        self::assertCount(0, $crawler->filter('form.order-withdraw'));
        self::assertSame('Dernier ordre du cycle en attente : le moteur en a besoin pour suivre le marché.', $crawler->filter('.order-withdraw-disabled')->attr('title'));

        // Un formulaire affiché avant les deux retraits est refusé
        $this->client->submit($lastForm);
        $this->client->followRedirect();
        self::assertSelectorTextSame('.broker-flash-error', "C'est le dernier ordre du cycle en attente : le moteur en a besoin pour suivre le marché.");
        self::assertSame(LineStatus::WAITING, $this->reload(3)->getStatus());
    }

    public function testRefuseDeRetirerAvecUnJetonInvalide(): void
    {
        $this->client->request('POST', sprintf('/ordres/%d/retirer', $this->orders[1]->getId()), ['_token' => 'faux']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(LineStatus::WAITING, $this->reload(1)->getStatus());
    }

    public function testNePeutPasRetirerLOrdreDUnAutreUtilisateur(): void
    {
        $other = (new User())->setEmail('autre@example.com')->setPassword('inutilisé');
        $this->entityManager->persist($other);
        $this->entityManager->flush();
        $this->client->loginUser($other);

        $this->client->request('POST', sprintf('/ordres/%d/retirer', $this->orders[1]->getId()), ['_token' => 'faux']);

        self::assertResponseStatusCodeSame(404);
    }

    public function testRefuseUnJetonInvalide(): void
    {
        $this->client->request('POST', sprintf('/ordres/%d/saisi', $this->orders[1]->getId()), ['_token' => 'faux', 'expiresAt' => '2099-01-01']);

        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->reload(1)->getPlacedQuantity());
    }

    public function testUnOrdreDUnAutreUtilisateurEstIntrouvable(): void
    {
        $other = (new User())->setEmail('autre@example.com')->setPassword('inutilisé');
        $this->entityManager->persist($other);
        $this->entityManager->flush();
        $this->client->loginUser($other);

        $this->client->request('POST', sprintf('/ordres/%d/saisi', $this->orders[1]->getId()), ['_token' => 'faux', 'expiresAt' => '2099-01-01']);

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return list<string>
     */
    private function states(Crawler $crawler): array
    {
        return $crawler->filter('.broker-state span:first-child')->each(static fn (Crawler $badge): string => trim($badge->text()));
    }

    private function reload(int $rank): Line
    {
        $this->entityManager->clear();

        return $this->entityManager->find(Line::class, $this->orders[$rank]->getId()) ?? self::fail('Ordre introuvable.');
    }
}
