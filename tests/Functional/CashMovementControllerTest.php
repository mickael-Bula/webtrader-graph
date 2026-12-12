<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\CashMovement;
use App\Entity\Instrument;
use App\Entity\Portfolio;
use App\Entity\TradingPlan;
use App\Entity\User;
use App\Enum\AccountType;
use App\Enum\InstrumentType;
use App\MarketData\QuoteData;
use App\Repository\QuoteRepository;
use App\Service\CashMovementRecorder;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Portefeuille de 7 500 €, sans achat ni ordre ; dernière séance cotée le 04/12/2026 : CAC à 8 000, LVC à 22 €.
 */
final class CashMovementControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private Portfolio $portfolio;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $user = (new User())->setEmail('trader@example.com')->setPassword('inutilisé');
        $cac = (new Instrument())->setSymbol('^FCHI')->setName('CAC')->setType(InstrumentType::INDEX);
        $lvc = (new Instrument())->setSymbol('LVC.PA')->setName('LVC')->setType(InstrumentType::ETF)->setLeverage('2.00')->setUnderlying($cac);
        $plan = (new TradingPlan())->setVehicle($lvc)->setPositionSize('750.00')->setLastProcessedDate(new \DateTimeImmutable('2026-12-04'));
        $this->portfolio = (new Portfolio())->setName('Portefeuille')->setInitialCapital('7500.00')->setAccountType(AccountType::PEA)->addTradingPlan($plan);
        $user->addPortfolio($this->portfolio);
        foreach ([$user, $cac, $lvc, $this->portfolio, $plan] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $date = new \DateTimeImmutable('2026-12-04');
        $quoteRepository = self::getContainer()->get(QuoteRepository::class);
        $quoteRepository->upsert($cac, [new QuoteData($date, 8000, 8000, 8000, 8000)]);
        $quoteRepository->upsert($lvc, [new QuoteData($date, 22, 22, 22, 22)]);

        $this->client->loginUser($user);
    }

    public function testLeDashboardMeneALaPageDesEspeces(): void
    {
        $crawler = $this->client->request('GET', '/');

        $link = $crawler->filter('#portfolio-summary a#cash-link');
        self::assertSame('/especes', $link->attr('href'));
        self::assertSame('_top', $link->attr('data-turbo-frame'));
    }

    public function testAfficheLaPageSansMouvement(): void
    {
        $crawler = $this->client->request('GET', '/especes');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Apports et retraits');
        self::assertSelectorTextSame('#cash-summary', 'Capital initial : 7 500,00 € · Espèces : 7 500,00 € · Disponible : 7 500,00 €');
        self::assertSame((new \DateTimeImmutable('today'))->format('Y-m-d'), $crawler->filter('input[name="cash_movement_form[valueDate]"]')->attr('value'));
        self::assertSelectorNotExists('input[name="cash_movement_form[type]"][checked]', 'Le type doit être choisi explicitement.');
        self::assertSelectorTextSame('#cash-movements tbody', 'Aucun apport ni retrait');
        self::assertSelectorNotExists('#cash-total');
    }

    public function testEnregistreUnApport(): void
    {
        $this->submit(['type' => 'deposit', 'amount' => '1000', 'valueDate' => '2026-12-10', 'comment' => 'prime']);

        self::assertResponseRedirects('/especes', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextSame('.cash-flash-success', 'Apport enregistré.');
        self::assertSelectorTextSame('#cash-summary', 'Capital initial : 7 500,00 € · Espèces : 8 500,00 € · Disponible : 8 500,00 €');
        self::assertSame([['10/12/2026', 'Apport', '+1 000,00 €', 'prime', 'Supprimer']], $this->rows($crawler));
        self::assertSelectorTextSame('#cash-total', 'Total +1 000,00 €');
    }

    public function testEnregistreUnRetraitEtAfficheLHistoriqueDuPlusRecent(): void
    {
        $this->recorder()->deposit($this->portfolio, 1000, new \DateTimeImmutable('2026-12-01'));

        $this->submit(['type' => 'withdrawal', 'amount' => '250.5', 'valueDate' => '2026-12-10']);

        $crawler = $this->client->followRedirect();
        self::assertSelectorTextSame('.cash-flash-success', 'Retrait enregistré.');
        self::assertSame([['10/12/2026', 'Retrait', '-250,50 €', '', 'Supprimer'], ['01/12/2026', 'Apport', '+1 000,00 €', '', 'Supprimer']], $this->rows($crawler));
        self::assertSelectorTextSame('#cash-total', 'Total +749,50 €');
    }

    public function testAfficheLeRefusDuServiceSansPerdreLaSaisie(): void
    {
        $crawler = $this->submit(['type' => 'withdrawal', 'amount' => '8000', 'valueDate' => '2026-12-10']);

        self::assertResponseIsUnprocessable();
        self::assertAnySelectorTextSame('[role="alert"]', 'Retrait impossible : 7 500,00 € disponibles, une fois retirés les 0,00 € bloqués par les ordres en attente.');
        // Le champ réaffiche la saisie avec ses deux décimales
        self::assertSame('8000.00', $crawler->filter('input[name="cash_movement_form[amount]"]')->attr('value'));
        self::assertSame(0, $this->entityManager->getRepository(CashMovement::class)->count());
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function invalidInputs(): iterable
    {
        $valid = ['type' => 'deposit', 'amount' => '100', 'valueDate' => '2026-12-10'];

        yield 'type absent' => [array_diff_key($valid, ['type' => true]), 'Choisissez apport ou retrait.'];
        yield 'montant nul' => [['amount' => '0'] + $valid, 'Le montant doit être supérieur à zéro.'];
        yield 'date future' => [['valueDate' => (new \DateTimeImmutable('tomorrow'))->format('Y-m-d')] + $valid, 'La date ne peut pas être dans le futur.'];
        yield 'commentaire trop long' => [['comment' => str_repeat('a', 256)] + $valid, 'Le commentaire ne doit pas dépasser 255 caractères.'];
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
        self::assertSame(0, $this->entityManager->getRepository(CashMovement::class)->count());
    }

    public function testSupprimeUnMouvementApresConfirmation(): void
    {
        $this->recorder()->deposit($this->portfolio, 1000, new \DateTimeImmutable('2026-12-10'));
        $crawler = $this->client->request('GET', '/especes');

        $form = $crawler->filter('form.cash-delete');
        self::assertSame("Supprimer l'apport de 1 000,00 € du 10/12/2026 ?", $form->attr('data-turbo-confirm'));
        self::assertSame('Supprimer', $form->attr('data-confirm-label'));

        $this->client->submit($form->form());

        self::assertResponseRedirects('/especes', 303);
        $this->client->followRedirect();
        self::assertSelectorTextSame('.cash-flash-success', 'Mouvement supprimé.');
        self::assertSame(0, $this->entityManager->getRepository(CashMovement::class)->count());
    }

    public function testAfficheLeRefusDeSupprimerUnApportDejaDepense(): void
    {
        $this->recorder()->deposit($this->portfolio, 1000, new \DateTimeImmutable('2026-12-01'));
        $this->recorder()->withdraw($this->portfolio, 8000, new \DateTimeImmutable('2026-12-10'));
        $crawler = $this->client->request('GET', '/especes');

        // L'apport est la seconde ligne de l'historique
        $this->client->submit($crawler->filter('form.cash-delete')->eq(1)->form());

        $this->client->followRedirect();
        self::assertSelectorTextSame('.cash-flash-error', 'Suppression impossible : 500,00 € disponibles, une fois retirés les 0,00 € bloqués par les ordres en attente.');
        self::assertSame(2, $this->entityManager->getRepository(CashMovement::class)->count());
    }

    public function testRefuseUneSuppressionSansJetonValide(): void
    {
        $movement = $this->recorder()->deposit($this->portfolio, 1000, new \DateTimeImmutable('2026-12-10'));

        $this->client->request('POST', '/especes/'.$movement->getId().'/supprimer', ['_token' => 'invalide']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(1, $this->entityManager->getRepository(CashMovement::class)->count());
    }

    public function testLeMouvementDUnAutreUtilisateurEstIntrouvable(): void
    {
        $movement = $this->recorder()->deposit($this->portfolio, 1000, new \DateTimeImmutable('2026-12-10'));
        $other = (new User())->setEmail('autre@example.com')->setPassword('inutilisé');
        $this->entityManager->persist($other);
        $this->entityManager->flush();
        $this->client->loginUser($other);

        $this->client->request('POST', '/especes/'.$movement->getId().'/supprimer');

        self::assertResponseStatusCodeSame(404);
    }

    public function testRecaleLesEspecesSurLeCourtierEnCorrigeantLeCapital(): void
    {
        $crawler = $this->client->request('GET', '/especes');
        $form = $crawler->filter('#capital-correction form');
        self::assertSame('Corriger le capital initial pour que les espèces égalent ce solde ?', $form->attr('data-turbo-confirm'));
        self::assertSame('Corriger', $form->attr('data-confirm-label'));

        $this->client->submit($form->form(['brokerCash' => '5800']));

        self::assertResponseRedirects('/especes', 303);
        $this->client->followRedirect();
        self::assertSelectorTextSame('.cash-flash-success', 'Capital initial corrigé : 7 500,00 € → 5 800,00 €.');
        self::assertSelectorTextSame('#cash-summary', 'Capital initial : 5 800,00 € · Espèces : 5 800,00 € · Disponible : 5 800,00 €');
        self::assertSame(0, $this->entityManager->getRepository(CashMovement::class)->count());
    }

    public function testAccepteUnSoldeSaisiAvecUneVirgule(): void
    {
        $this->client->request('POST', '/especes/capital', ['_token' => $this->capitalToken(), 'brokerCash' => '5 800,50']);

        $this->client->followRedirect();
        self::assertSelectorTextSame('.cash-flash-success', 'Capital initial corrigé : 7 500,00 € → 5 800,50 €.');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedCorrections(): iterable
    {
        yield 'solde absent' => ['', 'Saisissez le solde espèces lu chez le courtier, en euros.'];
        yield 'solde illisible' => ['beaucoup', 'Saisissez le solde espèces lu chez le courtier, en euros.'];
        yield 'déjà égal' => ['7500', "Les espèces de l'application sont déjà de 7 500,00 € : rien à corriger."];
    }

    #[DataProvider('refusedCorrections')]
    public function testAfficheLeRefusDUneCorrection(string $brokerCash, string $message): void
    {
        $this->client->request('POST', '/especes/capital', ['_token' => $this->capitalToken(), 'brokerCash' => $brokerCash]);

        $this->client->followRedirect();
        self::assertSelectorTextSame('.cash-flash-error', $message);
        self::assertSelectorTextContains('#cash-summary', 'Capital initial : 7 500,00 €');
    }

    public function testRefuseUneCorrectionSansJetonValide(): void
    {
        $this->client->request('POST', '/especes/capital', ['_token' => 'invalide', 'brokerCash' => '5800']);

        self::assertResponseStatusCodeSame(403);
    }

    public function testRenvoieVersLaConfigurationSansPortefeuille(): void
    {
        $newcomer = (new User())->setEmail('nouveau@example.com')->setPassword('inutilisé');
        $this->entityManager->persist($newcomer);
        $this->entityManager->flush();
        $this->client->loginUser($newcomer);

        $this->client->request('GET', '/especes');

        self::assertResponseRedirects('/configuration');
    }

    public function testDemandeDEtreConnecte(): void
    {
        $this->client->getCookieJar()->clear();

        $this->client->request('GET', '/especes');

        self::assertResponseRedirects('/connexion');
    }

    /**
     * @param array<string, string> $values Champs du formulaire, sans le préfixe cash_movement_form
     */
    private function submit(array $values): Crawler
    {
        $form = $this->client->request('GET', '/especes')->selectButton('Enregistrer')->form();
        foreach ($values as $field => $value) {
            $form['cash_movement_form['.$field.']'] = $value;
        }

        return $this->client->submit($form);
    }

    /**
     * @return list<list<string>>
     */
    private function rows(Crawler $crawler): array
    {
        return $crawler->filter('#cash-movements tr.cash-movement')->each(
            static fn (Crawler $row): array => $row->filter('td')->each(static fn (Crawler $cell): string => trim(preg_replace('/\s+/', ' ', $cell->text()) ?? '')),
        );
    }

    /**
     * Jeton du formulaire de correction, lu sur la page comme le ferait le navigateur.
     */
    private function capitalToken(): string
    {
        return (string) $this->client->request('GET', '/especes')->filter('#capital-correction input[name="_token"]')->attr('value');
    }

    private function recorder(): CashMovementRecorder
    {
        return self::getContainer()->get(CashMovementRecorder::class);
    }
}
