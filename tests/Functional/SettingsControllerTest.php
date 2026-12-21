<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Cycle;
use App\Entity\Instrument;
use App\Entity\TradingPlan;
use App\Entity\User;
use App\Enum\AccountType;
use App\Enum\CycleStatus;
use App\Enum\InstrumentType;
use App\Enum\PositionSizing;
use App\MarketData\QuoteData;
use App\Repository\PortfolioRepository;
use App\Repository\QuoteRepository;
use App\Repository\TradingPlanRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Dernière séance : CAC à 8 400 au plus haut et 8 350 en clôture, LVC à 45,80 € en clôture.
 */
final class SettingsControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();

        $user = (new User())->setEmail('trader@example.com')->setPassword('inutilisé');
        $this->entityManager()->persist($user);
        $this->entityManager()->flush();
        $this->client->loginUser($user);
    }

    public function testCreeLePortefeuille(): void
    {
        $this->createQuotes();

        $this->submit(['positionSizing' => 'fixed', 'capital' => '7500', 'positionSize' => '750.50', 'spread' => '3', 'referenceHigh' => '8500', 'accountType' => 'cto']);

        self::assertResponseRedirects('/configuration');
        $this->client->followRedirect();
        self::assertSelectorTextSame('[role="status"]', 'Votre configuration est enregistrée.');

        $plan = $this->savedPlan();
        self::assertSame('trader@example.com', $plan->getPortfolio()?->getOwner()?->getEmail());
        self::assertSame('7500.00', $plan->getPortfolio()->getInitialCapital());
        self::assertSame(AccountType::CTO, $plan->getPortfolio()->getAccountType());
        self::assertSame(PositionSizing::FIXED, $plan->getPositionSizing());
        self::assertSame('750.50', $plan->getPositionSize());
        self::assertSame(3, $plan->getSpread());
        self::assertSame('8500.0000', $plan->getUpperRange());
    }

    public function testProposeCinqPourcentDuPortefeuilleParDefaut(): void
    {
        $this->createQuotes();

        $this->client->request('GET', '/configuration');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="settings[positionSizing]"][value="percent"][checked]');
        self::assertInputValueSame('settings[positionSizePercent]', '5.00');
        self::assertSelectorTextContains('#settings_positionSizePercent_help', 'Déconseillé au-delà de 10 %');
        // Rangées que le contrôleur Stimulus affiche selon le mode, et avertissement masqué tant qu'il n'a rien calculé
        self::assertSelectorExists('form[data-controller="position-sizing"] [data-position-sizing-target="percentRow"] #settings_positionSizePercent');
        self::assertSelectorExists('[data-position-sizing-target="amountRow"] #settings_positionSize');
        self::assertSelectorExists('[data-position-sizing-target="warning"][hidden]');
    }

    public function testCreeLePortefeuilleEnPourcentage(): void
    {
        $this->createQuotes();

        $this->submit(['capital' => '7500', 'positionSizePercent' => '4']);

        self::assertResponseRedirects('/configuration');
        $plan = $this->savedPlan();
        self::assertSame(PositionSizing::PERCENT, $plan->getPositionSizing());
        self::assertSame('4.00', $plan->getPositionSizePercent());
        self::assertNull($plan->getPositionSize());

        $this->client->request('GET', '/configuration');
        self::assertSelectorExists('input[name="settings[positionSizing]"][value="percent"][checked]');
        self::assertInputValueSame('settings[positionSizePercent]', '4.00');
    }

    /**
     * Au-delà de 10 %, la ligne est déconseillée mais acceptée.
     */
    public function testAccepteUnPourcentageDeconseille(): void
    {
        $this->createQuotes();

        $this->submit(['capital' => '7500', 'positionSizePercent' => '15']);

        self::assertResponseRedirects('/configuration');
        self::assertSame('15.00', $this->savedPlan()->getPositionSizePercent());
    }

    public function testUtiliseLePlusHautDeLaDerniereSeanceParDefaut(): void
    {
        $this->createQuotes();

        $this->submit(['positionSizing' => 'fixed', 'capital' => '7500', 'positionSize' => '750']);

        self::assertResponseRedirects('/configuration');
        self::assertSame('8400.0000', $this->savedPlan()->getUpperRange());
    }

    public function testModifieLePortefeuille(): void
    {
        $this->createQuotes();
        $this->submit(['positionSizing' => 'fixed', 'capital' => '7500', 'positionSize' => '750']);

        $this->client->request('GET', '/configuration');
        self::assertInputValueSame('settings[capital]', '7500.00');
        self::assertInputValueSame('settings[positionSize]', '750.00');
        self::assertInputValueSame('settings[referenceHigh]', '8400.00');

        $this->submit(['positionSizing' => 'fixed', 'capital' => '9000', 'positionSize' => '900', 'spread' => '1']);

        self::assertResponseRedirects('/configuration');
        $plan = $this->savedPlan();
        self::assertSame('9000.00', $plan->getPortfolio()?->getInitialCapital());
        self::assertSame('900.00', $plan->getPositionSize());
        self::assertSame(1, $plan->getSpread());
        self::assertSame('8148.0000', $plan->getBuyLimit());
    }

    /**
     * @param array<string, string> $values
     */
    #[TestWith([['positionSizing' => 'fixed', 'capital' => '', 'positionSize' => '750'], 'Le montant du portefeuille est obligatoire.'], 'capital absent')]
    #[TestWith([['positionSizing' => 'fixed', 'capital' => '500', 'positionSize' => '750'], 'Le montant d\'une ligne ne peut pas dépasser celui du portefeuille.'], 'ligne trop grande')]
    #[TestWith([['positionSizing' => 'fixed', 'capital' => '7500', 'positionSize' => '40'], 'Le montant d\'une ligne doit permettre d\'acheter au moins une part (45,80 €).'], 'ligne trop petite')]
    #[TestWith([['capital' => '7500', 'positionSizePercent' => '0.5'], 'Une ligne de 0,50 % du portefeuille, soit 37,50 €, doit permettre d\'acheter au moins une part (45,80 €).'], 'pourcentage trop faible')]
    #[TestWith([['capital' => '7500', 'positionSizePercent' => '101'], 'Une ligne ne peut pas dépasser 100 % du portefeuille.'], 'pourcentage supérieur à 100')]
    #[TestWith([['capital' => '7500', 'positionSizePercent' => ''], 'La part du portefeuille par ligne est obligatoire.'], 'pourcentage absent')]
    #[TestWith([['positionSizing' => 'fixed', 'capital' => '7500', 'positionSize' => '750', 'referenceHigh' => '8900'], 'Ce plus haut place le premier seuil d\'achat à 8 366,00, au-dessus du dernier cours (8 350,00).'], 'plus haut trop élevé')]
    public function testRefuseUneSaisieInvalide(array $values, string $message): void
    {
        $this->createQuotes();

        $this->submit($values);

        self::assertResponseIsUnprocessable();
        self::assertAnySelectorTextSame('[role="alert"]', $message);
        self::assertSame(0, self::getContainer()->get(PortfolioRepository::class)->count());
    }

    public function testSeuleLaTailleDesLignesResteModifiableApresUnAchat(): void
    {
        $this->startPlan();

        $this->client->request('GET', '/configuration');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'seule la taille des lignes reste modifiable');
        foreach (['accountType', 'capital', 'spread', 'referenceHigh'] as $field) {
            self::assertSelectorExists("#settings_{$field}[disabled]");
        }
        foreach (['positionSizing_0', 'positionSizing_1', 'positionSizePercent', 'positionSize'] as $field) {
            self::assertSelectorNotExists("#settings_{$field}[disabled]");
        }
        self::assertSelectorExists('main button[type="submit"]');
    }

    /**
     * Passé de 750 € à 5 % du portefeuille : le cycle en cours est gardé.
     */
    public function testModifieLaTailleDesLignesApresUnAchat(): void
    {
        $this->startPlan();
        $cycle = $this->savedPlan()->getCycles()->first();
        self::assertInstanceOf(Cycle::class, $cycle);
        $cycleId = $cycle->getId();

        $this->submit(['positionSizing' => 'percent', 'positionSizePercent' => '5']);

        self::assertResponseRedirects('/configuration');
        $this->client->followRedirect();
        self::assertSelectorTextSame('[role="status"]', 'La taille des lignes est enregistrée.');
        $plan = $this->savedPlan();
        self::assertSame(PositionSizing::PERCENT, $plan->getPositionSizing());
        self::assertSame('5.00', $plan->getPositionSizePercent());
        self::assertSame('750.00', $plan->getPositionSize());
        self::assertSame([$cycleId], $plan->getCycles()->map(static fn (Cycle $cycle): ?int => $cycle->getId())->getValues());
    }

    /**
     * Un formulaire falsifié ne peut pas changer les autres réglages.
     */
    public function testIgnoreLesAutresReglagesApresUnAchat(): void
    {
        $this->startPlan();
        $crawler = $this->client->request('GET', '/configuration');
        $values = $crawler->selectButton('Enregistrer')->form()->getPhpValues();
        self::assertIsArray($values['settings']);
        $values['settings']['capital'] = '9000';
        $values['settings']['spread'] = '1';
        $values['settings']['positionSize'] = '900';

        $this->client->request('POST', '/configuration', $values);

        self::assertResponseRedirects('/configuration');
        $plan = $this->savedPlan();
        self::assertSame('900.00', $plan->getPositionSize());
        self::assertSame('7500.00', $plan->getPortfolio()?->getInitialCapital());
        self::assertSame(2, $plan->getSpread());
    }

    public function testRefuseUneTailleTropPetiteApresUnAchat(): void
    {
        $this->startPlan();

        $this->submit(['positionSize' => '40']);

        self::assertResponseIsUnprocessable();
        self::assertAnySelectorTextSame('[role="alert"]', 'Le montant d\'une ligne doit permettre d\'acheter au moins une part (45,80 €).');
        self::assertSame('750.00', $this->savedPlan()->getPositionSize());
    }

    public function testDemandeDImporterLesCours(): void
    {
        $this->client->request('GET', '/configuration');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('pre', 'app:quotes:import');
    }

    /**
     * @param array<string, string> $values
     */
    private function submit(array $values): void
    {
        $this->client->request('GET', '/configuration');
        self::assertResponseIsSuccessful();

        $fields = [];
        foreach ($values as $name => $value) {
            $fields["settings[$name]"] = $value;
        }
        $this->client->submitForm('Enregistrer', $fields);
    }

    /**
     * Plan en montant fixe de 750 €, dont le premier cycle a commencé.
     */
    private function startPlan(): void
    {
        $this->createQuotes();
        $this->submit(['positionSizing' => 'fixed', 'capital' => '7500', 'positionSize' => '750']);
        $cycle = $this->savedPlan()->getCycles()->first();
        self::assertInstanceOf(Cycle::class, $cycle);
        $cycle->setStatus(CycleStatus::RUNNING);
        $this->entityManager()->flush();
    }

    private function createQuotes(): void
    {
        $cac = (new Instrument())->setSymbol('^FCHI')->setName('CAC')->setType(InstrumentType::INDEX);
        $lvc = (new Instrument())->setSymbol('LVC.PA')->setName('LVC')->setType(InstrumentType::ETF)->setLeverage('2.00')->setUnderlying($cac);
        $this->entityManager()->persist($cac);
        $this->entityManager()->persist($lvc);
        $this->entityManager()->flush();

        $date = new \DateTimeImmutable('2026-12-04');
        $quoteRepository = self::getContainer()->get(QuoteRepository::class);
        $quoteRepository->upsert($cac, [new QuoteData($date, 8380, 8400, 8340, 8350)]);
        $quoteRepository->upsert($lvc, [new QuoteData($date, 46, 46.3, 45.7, 45.8)]);
    }

    private function savedPlan(): TradingPlan
    {
        $this->entityManager()->clear();
        $plans = self::getContainer()->get(TradingPlanRepository::class)->findAll();
        self::assertCount(1, $plans);

        return $plans[0];
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
