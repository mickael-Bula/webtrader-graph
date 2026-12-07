<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class StrategyControllerTest extends WebTestCase
{
    public function testLeDashboardMeneALaStrategieEtInversement(): void
    {
        $client = self::createClient();
        $user = (new User())->setEmail('trader@example.com')->setPassword('inutilisé');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($user);
        $entityManager->flush();
        $client->loginUser($user);

        $client->request('GET', '/');
        $client->clickLink('Stratégie');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'La stratégie : acheter sur repli');
        self::assertAnySelectorTextSame('td', "4. Allègement de l'exposition");

        $client->clickLink('Dashboard');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-controller="dashboard"]');
    }

    public function testUnVisiteurEstRenvoyeVersLaConnexion(): void
    {
        $client = self::createClient();

        $client->request('GET', '/strategie');

        self::assertResponseRedirects('/connexion');
    }
}
