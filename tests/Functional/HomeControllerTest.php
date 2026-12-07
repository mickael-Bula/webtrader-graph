<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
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
        self::assertSelectorExists('main #positions-tbody', 'Le panneau inférieur est absent.');
        self::assertSelectorExists('aside #watchlist-container', 'La watchlist est absente.');
        self::assertSelectorExists('aside #rsi-value', "L'analyse technique est absente.");
        self::assertSelectorExists('aside #sim-entry', 'Le simulateur est absent.');
    }

    private function logIn(): void
    {
        $user = (new User())->setEmail('trader@example.com')->setPassword('inutilisé');

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($user);
        $entityManager->flush();

        $this->client->loginUser($user);
    }
}
