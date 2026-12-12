<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Execution;
use App\Entity\Instrument;
use App\Entity\Line;
use App\Entity\Portfolio;
use App\Entity\TradingPlan;
use App\Entity\User;
use App\Enum\AccountType;
use App\Enum\ExecutionSide;
use App\Enum\InstrumentType;
use App\Enum\LineStatus;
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
 * Portefeuille de 7 500 € : CORE de 100 parts achetées 18 € le 15/06/2026, ligne de trading de 40 parts achetées 20 €
 * le 01/10/2026 (cible 24 €). Dernière séance cotée le 04/12/2026 : CAC à 8 000, LVC à 22 €.
 */
final class ManualSaleControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private Line $core;
    private Line $trading;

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

        $manualTrade = self::getContainer()->get(ManualTrade::class);
        $this->core = $manualTrade->addPosition($plan, new ManualPosition(new \DateTimeImmutable('2026-06-15'), 100, 18.0, 7600.0, true, fees: 0.0));
        $this->trading = $manualTrade->addPosition($plan, new ManualPosition(new \DateTimeImmutable('2026-10-01'), 40, 20.0, 7800.0, false, fees: 0.0));

        $this->client->loginUser($user);
    }

    public function testLeDashboardProposeLaVenteDesLignesDeTradingEtDuCore(): void
    {
        $crawler = $this->client->request('GET', '/');

        self::assertSame(['/positions/'.$this->trading->getId().'/vendre'], $crawler->filter('#trading-lines a.line-sell')->each(static fn (Crawler $link): string => (string) $link->attr('href')));
        self::assertSame('/positions/core/vendre', $crawler->filter('#core-summary a#core-sell')->attr('href'));
        self::assertSame(['_top', '_top'], $crawler->filter('a.line-sell, a#core-sell')->each(static fn (Crawler $link): string => (string) $link->attr('data-turbo-frame')));
    }

    public function testProposeDeVendreToutLaLigneAuDernierCours(): void
    {
        $crawler = $this->client->request('GET', $this->lineUrl());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Vendre R1');
        self::assertSelectorTextSame('#sale-held', 'Ligne R1 : 40 parts, cible 24,00 €');
        self::assertSame('40', $crawler->filter('input[name="manual_sale[quantity]"]')->attr('value'));
        self::assertSame('22.0000', $crawler->filter('input[name="manual_sale[vehiclePrice]"]')->attr('value'));
        self::assertSame((new \DateTimeImmutable('today'))->format('Y-m-d'), $crawler->filter('input[name="manual_sale[tradeDate]"]')->attr('value'));
        self::assertSelectorTextSame('#manual_sale_quantity_help', '40 parts détenues ; le reste garde sa cible.');
        $form = $crawler->filter('form[name="manual_sale"]');
        self::assertSame('Enregistrer cette vente hors stratégie ?', $form->attr('data-turbo-confirm'));
        self::assertSame('Vendre', $form->attr('data-confirm-label'));
    }

    public function testEnregistreLaVentePartielleDUneLigne(): void
    {
        $this->submit($this->lineUrl(), ['tradeDate' => '2026-12-04', 'quantity' => '15', 'vehiclePrice' => '21.5']);

        self::assertResponseRedirects('/?onglet=positions', 303);
        $this->client->followRedirect();
        self::assertSelectorTextSame('.position-flash-success', 'Vente enregistrée : 15 LVC.PA à 21,50 € le 04/12/2026, frais 0,99 €.');

        $line = $this->reload($this->trading);
        self::assertSame([LineStatus::RUNNING, 25, 15], [$line->getStatus(), $line->getQuantity(), $line->getSoldQuantity()]);
        $sale = $this->lastSale($line);
        self::assertSame(['2026-12-04', 15, '21.5000', '8000.0000'], [$sale->getTradeDate()?->format('Y-m-d'), $sale->getQuantity(), $sale->getPrice(), $sale->getUnderlyingPrice()]);
    }

    public function testEnregistreLaVenteDePartsCore(): void
    {
        $crawler = $this->client->request('GET', '/positions/core/vendre');
        self::assertSelectorTextSame('h1', 'Vendre du CORE');
        self::assertSelectorTextSame('#sale-held', 'CORE : 100 parts');
        self::assertSame('100', $crawler->filter('input[name="manual_sale[quantity]"]')->attr('value'));

        $this->submit('/positions/core/vendre', ['tradeDate' => '2026-12-04', 'quantity' => '30', 'vehiclePrice' => '21.5']);

        $this->client->followRedirect();
        self::assertSelectorTextSame('.position-flash-success', 'Vente enregistrée : 30 LVC.PA du CORE à 21,50 € le 04/12/2026, frais 1,90 €.');
        self::assertSame(70, $this->reload($this->core)->getQuantity());
    }

    public function testDesFraisSaisisRemplacentLaGrille(): void
    {
        $this->submit($this->lineUrl(), ['tradeDate' => '2026-12-04', 'quantity' => '40', 'vehiclePrice' => '21.5', 'fees' => '0']);

        $this->client->followRedirect();
        self::assertSelectorTextSame('.position-flash-success', 'Vente enregistrée : 40 LVC.PA à 21,50 € le 04/12/2026.');
        self::assertSame('0.00', $this->lastSale($this->reload($this->trading))->getFees());
    }

    public function testUnCoursDuCacSaisiRemplaceLaCotation(): void
    {
        $this->submit($this->lineUrl(), ['tradeDate' => '2026-12-04', 'quantity' => '40', 'vehiclePrice' => '21.5', 'underlyingPrice' => '8050']);

        self::assertSame('8050.0000', $this->lastSale($this->reload($this->trading))->getUnderlyingPrice());
    }

    public function testDemandeLeCoursDuCacQuandIlNeFigurePasDansLesCotations(): void
    {
        $this->submit($this->lineUrl(), ['tradeDate' => '2026-10-15', 'quantity' => '40', 'vehiclePrice' => '21.5']);

        self::assertResponseIsUnprocessable();
        self::assertAnySelectorTextSame('[role="alert"]', 'Aucune cotation du CAC à cette date : saisissez son cours.');
        self::assertSame(40, $this->reload($this->trading)->getQuantity());
    }

    public function testAfficheLeRefusDuServiceSansPerdreLaSaisie(): void
    {
        $crawler = $this->submit($this->lineUrl(), ['tradeDate' => '2026-12-04', 'quantity' => '41', 'vehiclePrice' => '21.5']);

        self::assertResponseIsUnprocessable();
        self::assertAnySelectorTextSame('[role="alert"]', 'La ligne ne détient que 40 parts.');
        self::assertSame('41', $crawler->filter('input[name="manual_sale[quantity]"]')->attr('value'));
        self::assertSame(40, $this->reload($this->trading)->getQuantity());
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function invalidInputs(): iterable
    {
        $valid = ['tradeDate' => '2026-12-04', 'quantity' => '10', 'vehiclePrice' => '21.5'];

        yield 'quantité nulle' => [['quantity' => '0'] + $valid, 'La quantité doit être supérieure à zéro.'];
        yield 'prix absent' => [['vehiclePrice' => ''] + $valid, 'Le prix obtenu est obligatoire.'];
        yield 'frais négatifs' => [['fees' => '-1'] + $valid, 'Les frais ne peuvent pas être négatifs.'];
        yield 'date future' => [['tradeDate' => (new \DateTimeImmutable('tomorrow'))->format('Y-m-d')] + $valid, 'La date de vente ne peut pas être dans le futur.'];
    }

    /**
     * @param array<string, string> $values
     */
    #[DataProvider('invalidInputs')]
    public function testSignaleLesChampsMalRemplis(array $values, string $message): void
    {
        $this->submit($this->lineUrl(), $values);

        self::assertResponseIsUnprocessable();
        self::assertAnySelectorTextSame('[role="alert"]', $message);
        self::assertSame(40, $this->reload($this->trading)->getQuantity());
    }

    public function testUneLigneDejaVendueRenvoieAuxPositionsAvecUnMessage(): void
    {
        $this->submit($this->lineUrl(), ['tradeDate' => '2026-12-04', 'quantity' => '40', 'vehiclePrice' => '21.5']);

        $this->client->request('GET', $this->lineUrl());

        self::assertResponseRedirects('/?onglet=positions', 303);
        $this->client->followRedirect();
        self::assertSelectorTextSame('.position-flash-error', "Cette ligne n'est plus détenue.");
    }

    public function testUneLigneCoreSeVendDepuisLeCore(): void
    {
        $this->client->request('GET', '/positions/'.$this->core->getId().'/vendre');

        self::assertResponseRedirects('/?onglet=positions', 303);
    }

    public function testLaLigneDUnAutreUtilisateurEstIntrouvable(): void
    {
        $other = (new User())->setEmail('autre@example.com')->setPassword('inutilisé');
        $this->entityManager->persist($other);
        $this->entityManager->flush();
        $this->client->loginUser($other);

        $this->client->request('GET', $this->lineUrl());
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/positions/core/vendre');
        self::assertResponseStatusCodeSame(404);
    }

    public function testDemandeDEtreConnecte(): void
    {
        $this->client->getCookieJar()->clear();

        $this->client->request('GET', $this->lineUrl());

        self::assertResponseRedirects('/connexion');
    }

    private function lineUrl(): string
    {
        return '/positions/'.$this->trading->getId().'/vendre';
    }

    /**
     * @param array<string, string> $values Champs du formulaire, sans le préfixe manual_sale
     */
    private function submit(string $url, array $values): Crawler
    {
        $form = $this->client->request('GET', $url)->selectButton('Vendre')->form();
        foreach ($values as $field => $value) {
            $form['manual_sale['.$field.']'] = $value;
        }

        return $this->client->submit($form);
    }

    private function reload(Line $line): Line
    {
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Line::class, $line->getId());
        self::assertInstanceOf(Line::class, $reloaded);

        return $reloaded;
    }

    private function lastSale(Line $line): Execution
    {
        $sales = $line->getExecutions()->filter(static fn (Execution $execution): bool => ExecutionSide::SELL === $execution->getSide());
        $sale = $sales->last();
        self::assertInstanceOf(Execution::class, $sale);

        return $sale;
    }
}
