<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class HomeControllerTest extends WebTestCase
{
    public function testLaPageAccueilAfficheLeDashboard(): void
    {
        $client = static::createClient();

        $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertPageTitleSame('WebTrader');
        self::assertSelectorCount(1, 'body > [data-controller="dashboard"]');
    }

    public function testLeDashboardContientTousSesBlocs(): void
    {
        $client = static::createClient();

        $client->request('GET', '/');

        self::assertSelectorExists('header #asset-selector', "L'en-tête est absent.");
        self::assertSelectorExists('main #tv-chart-container', 'Le graphique est absent.');
        self::assertSelectorExists('main #positions-tbody', 'Le panneau inférieur est absent.');
        self::assertSelectorExists('aside #watchlist-container', 'La watchlist est absente.');
        self::assertSelectorExists('aside #rsi-value', "L'analyse technique est absente.");
        self::assertSelectorExists('aside #sim-entry', 'Le simulateur est absent.');
    }
}
