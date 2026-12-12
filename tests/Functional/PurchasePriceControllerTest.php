<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Instrument;
use App\Entity\Line;
use App\Entity\Portfolio;
use App\Entity\TradingPlan;
use App\Entity\User;
use App\Enum\AccountType;
use App\Enum\CycleOrigin;
use App\Enum\ExecutionSide;
use App\Enum\InstrumentType;
use App\Enum\LineStatus;
use App\MarketData\QuoteData;
use App\Repository\QuoteRepository;
use App\Service\ManualPosition;
use App\Service\ManualSale;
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
final class PurchasePriceControllerTest extends WebTestCase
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

    public function testLeDashboardProposeLaCorrectionDeChaqueLigneDetenue(): void
    {
        $crawler = $this->client->request('GET', '/');

        self::assertSame([$this->url($this->trading)], $crawler->filter('#trading-lines a.line-price')->each(static fn (Crawler $link): string => (string) $link->attr('href')));
        self::assertSame([$this->url($this->core)], $crawler->filter('#core-details a.line-price')->each(static fn (Crawler $link): string => (string) $link->attr('href')));
        self::assertSame(['_top', '_top'], $crawler->filter('a.line-price')->each(static fn (Crawler $link): string => (string) $link->attr('data-turbo-frame')));
    }

    public function testProposeLePrixEnregistre(): void
    {
        $crawler = $this->client->request('GET', $this->url($this->trading));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', "Corriger le prix d'achat");
        self::assertSelectorTextSame('#price-purchase', 'Ligne R1 : 40 parts achetées le 01/10/2026');
        self::assertSelectorTextContains('#price-effect', 'Cible actuelle : 24,00 €.');
        self::assertSame('20.0000', $crawler->filter('input[name="purchase_price[price]"]')->attr('value'));
        self::assertSame('0.00', $crawler->filter('input[name="purchase_price[fees]"]')->attr('value'));
    }

    public function testAfficheLeCapitalMobiliseMemePourUnAchatDuMoteur(): void
    {
        $this->client->request('GET', $this->url($this->core));
        self::assertSelectorTextSame('#price-cost', "Capital mobilisé à l'achat : 1 800,00 €");

        $trading = $this->reload($this->trading);
        $trading->getCycle()?->setOrigin(CycleOrigin::WORKFLOW);
        self::getContainer()->get(ManualTrade::class)->findPurchase($trading)?->setFees('1.90');
        $this->entityManager->flush();

        $this->client->request('GET', $this->url($this->trading));
        self::assertSelectorNotExists('#position-removal');
        self::assertSelectorTextSame('#price-cost', "Capital mobilisé à l'achat : 801,90 €, dont 1,90 € de frais");
    }

    public function testCorrigeLePrixEtRappelleDeModifierLOrdreDeVente(): void
    {
        $this->submit($this->trading, '20.125');

        self::assertResponseRedirects('/?onglet=positions', 303);
        $this->client->followRedirect();
        self::assertSelectorTextSame('.position-flash-success', "Prix d'achat corrigé : 20,00 € → 20,125 €.");
        self::assertSelectorTextSame('.position-flash-warning', "Cible de revente : 24,00 € → 24,15 €. Modifiez l'ordre de vente chez le courtier.");
        // Contrairement à la réussite, ce rappel ne disparaît pas tout seul
        self::assertSelectorNotExists('[data-flash-auto-hide-value] .position-flash-warning');
        self::assertSame(['20.1250', '24.1500'], $this->priceAndTarget($this->trading));
    }

    public function testCorrigeLesFraisSeulsSansParlerDeLaCible(): void
    {
        $this->submit($this->trading, '20', '1.90');

        $this->client->followRedirect();
        self::assertSelectorTextSame('.position-flash-success', "Frais d'achat corrigés : 0,00 € → 1,90 €.");
        self::assertSelectorNotExists('.position-flash-warning');
        self::assertSame(['20.0000', '24.0000'], $this->priceAndTarget($this->trading));
    }

    public function testDesFraisVidesRestentInchanges(): void
    {
        $this->submit($this->trading, '19.5', '');

        $this->client->followRedirect();
        self::assertSelectorTextSame('.position-flash-success', "Prix d'achat corrigé : 20,00 € → 19,50 €.");
    }

    public function testPrevientQuandLaNouvelleCibleEstDejaAtteinte(): void
    {
        // 18 € × 1,2 = 21,60 €, sous le dernier cours de 22 €
        $this->submit($this->trading, '18');

        $this->client->followRedirect();
        self::assertSelectorTextContains('.position-flash-warning', 'Elle est déjà atteinte par le dernier cours : le moteur peut vendre la ligne dès la prochaine séance.');
    }

    public function testCorrigeUneLigneCoreSansParlerDeCible(): void
    {
        $this->client->request('GET', $this->url($this->core));
        self::assertSelectorTextSame('#price-purchase', 'CORE : 100 parts achetées le 15/06/2026');
        self::assertSelectorTextSame('#price-effect', "Une ligne CORE n'a pas de cible de revente.");

        $this->submit($this->core, '17.5');

        $this->client->followRedirect();
        self::assertSelectorTextSame('.position-flash-success', "Prix d'achat corrigé : 18,00 € → 17,50 €.");
        self::assertSelectorNotExists('.position-flash-warning');
        self::assertSame(['17.5000', null], $this->priceAndTarget($this->core));
    }

    public function testUnReliquatCorrigeLAchatDOrigine(): void
    {
        $trading = $this->reload($this->trading);
        $trading->setQuantity(33);
        $remainder = (new Line())->setParentLine($trading)->setIsCore(true)->setStatus(LineStatus::RUNNING)
            ->setUnderlyingBuyLimit('7800.0000')->setInitialQuantity(7)->setQuantity(7);
        $trading->getCycle()?->addLine($remainder);
        $this->entityManager->persist($remainder);
        $this->entityManager->flush();

        $this->client->request('GET', $this->url($remainder));
        self::assertSelectorTextSame('#price-purchase', 'CORE : 40 parts achetées le 01/10/2026');
        // Capital de l'achat entier, et non des 7 parts restantes
        self::assertSelectorTextSame('#price-cost', "Capital mobilisé à l'achat : 800,00 €");
        self::assertSelectorTextContains('#price-effect', "c'est l'achat d'origine qui est corrigé");

        $this->submit($remainder, '19.5');

        self::assertResponseRedirects('/?onglet=positions', 303);
        self::assertSame('19.5000', $this->priceAndTarget($this->trading)[0]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidPrices(): iterable
    {
        yield 'prix absent' => ['', 'Le prix payé est obligatoire.'];
        yield 'prix nul' => ['0', 'Le prix doit être supérieur à zéro.'];
        yield 'prix inchangé' => ['20', 'Ce prix et ces frais sont déjà ceux qui sont enregistrés.'];
        // 7 500 − 1 800 − 800 = 4 900 € d'espèces, pour un surcoût de 40 × 180 €
        yield 'espèces insuffisantes' => ['200', 'Espèces insuffisantes : 4 900,00 € disponibles pour un surcoût de 7 200,00 €.'];
    }

    #[DataProvider('invalidPrices')]
    public function testAfficheLeRefusSansPerdreLaSaisie(string $price, string $message): void
    {
        $this->submit($this->trading, $price);

        self::assertResponseIsUnprocessable();
        self::assertAnySelectorTextSame('[role="alert"]', $message);
        self::assertSame(['20.0000', '24.0000'], $this->priceAndTarget($this->trading));
    }

    public function testUneLigneVendueRenvoieAuxPositionsAvecUnMessage(): void
    {
        $this->reload($this->trading)->setQuantity(0)->setStatus(LineStatus::CLOSED);
        $this->entityManager->flush();

        $this->client->request('GET', $this->url($this->trading));

        self::assertResponseRedirects('/?onglet=positions', 303);
    }

    public function testLaLigneDUnAutreUtilisateurEstIntrouvable(): void
    {
        $other = (new User())->setEmail('autre@example.com')->setPassword('inutilisé');
        $this->entityManager->persist($other);
        $this->entityManager->flush();
        $this->client->loginUser($other);

        $this->client->request('GET', $this->url($this->trading));

        self::assertResponseStatusCodeSame(404);
    }

    public function testDemandeDEtreConnecte(): void
    {
        $this->client->getCookieJar()->clear();

        $this->client->request('GET', $this->url($this->trading));

        self::assertResponseRedirects('/connexion');
    }

    public function testSupprimeUnePositionSaisieParErreur(): void
    {
        $crawler = $this->client->request('GET', $this->url($this->trading));
        self::assertSelectorTextContains('#position-removal', '800,00 € reviennent dans les espèces');
        self::assertSame('Supprimer la position de 40 parts achetées 20,00 € le 01/10/2026 ?', $crawler->filter('#position-removal form')->attr('data-turbo-confirm'));

        $this->client->submitForm('Supprimer la position');

        self::assertResponseRedirects('/?onglet=positions', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextSame('.position-flash-success', 'Position supprimée.');
        self::assertCount(0, $crawler->filter('#trading-lines tr'));
        self::assertSelectorTextContains('#plan-total', '100');
    }

    public function testNeProposePasDeSupprimerUnAchatDuMoteur(): void
    {
        $this->reload($this->trading)->getCycle()?->setOrigin(CycleOrigin::WORKFLOW);
        $this->entityManager->flush();

        $this->client->request('GET', $this->url($this->trading));

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#position-removal');
    }

    public function testUnePositionVendueEnPartieNePeutPlusEtreSupprimee(): void
    {
        $crawler = $this->client->request('GET', $this->url($this->trading));
        $form = $crawler->selectButton('Supprimer la position')->form();
        self::getContainer()->get(ManualTrade::class)->sellLine($this->reload($this->trading), new ManualSale(new \DateTimeImmutable('2026-12-04'), 10, 21.5, 8000.0));

        $this->client->request('GET', $this->url($this->trading));
        self::assertSelectorTextContains('#position-removal', 'elle ne peut plus être supprimée');
        self::assertSelectorNotExists('#position-removal form');

        // Page restée ouverte avant la vente
        $this->client->submit($form);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.position-flash-error', 'Cette position a déjà été vendue');
        self::assertSame(30, $this->reload($this->trading)->getQuantity());
    }

    public function testLaSuppressionExigeLeJetonEtLeProprietaire(): void
    {
        $this->client->request('POST', '/positions/'.$this->trading->getId().'/supprimer');
        self::assertResponseStatusCodeSame(403);

        $other = (new User())->setEmail('autre@example.com')->setPassword('inutilisé');
        $this->entityManager->persist($other);
        $this->entityManager->flush();
        $this->client->loginUser($other);
        $this->client->request('POST', '/positions/'.$this->trading->getId().'/supprimer');
        self::assertResponseStatusCodeSame(404);

        self::assertSame(40, $this->reload($this->trading)->getQuantity());
    }

    private function url(Line $line): string
    {
        return '/positions/'.$line->getId().'/prix-achat';
    }

    private function submit(Line $line, string $price, ?string $fees = null): void
    {
        $form = $this->client->request('GET', $this->url($line))->selectButton('Enregistrer')->form();
        $form['purchase_price[price]'] = $price;
        if (null !== $fees) {
            $form['purchase_price[fees]'] = $fees;
        }
        $this->client->submit($form);
    }

    private function reload(Line $line): Line
    {
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Line::class, $line->getId());
        self::assertInstanceOf(Line::class, $reloaded);

        return $reloaded;
    }

    /**
     * @return array{?string, ?string}
     */
    private function priceAndTarget(Line $line): array
    {
        $line = $this->reload($line);
        foreach ($line->getExecutions() as $execution) {
            if (ExecutionSide::BUY === $execution->getSide()) {
                return [$execution->getPrice(), $line->getVehicleSellTarget()];
            }
        }

        throw new \LogicException("La ligne n'a pas d'achat.");
    }
}
