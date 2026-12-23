<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class SecurityControllerTest extends WebTestCase
{
    private const EMAIL = 'trader@example.com';
    private const PASSWORD = 'mot-de-passe';

    private KernelBrowser $client;
    private User $user;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // Les tentatives comptées sont gardées sur le disque, d'un test et d'un lancement à l'autre
        self::getContainer()->get('cache.rate_limiter')->clear();

        $this->user = (new User())->setEmail(self::EMAIL);
        $this->user->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($this->user, self::PASSWORD));

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($this->user);
        $entityManager->flush();
    }

    #[TestWith([self::EMAIL])]
    #[TestWith(['Trader@Example.com'], 'email avec des majuscules')]
    public function testSeConnecte(string $email): void
    {
        $this->submitLogin($email, self::PASSWORD);

        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertSelectorExists('form[action="/deconnexion"]');
    }

    #[TestWith([self::EMAIL, 'mauvais'], 'mauvais mot de passe')]
    #[TestWith(['inconnu@example.com', self::PASSWORD], 'email inconnu')]
    public function testRefuseDeMauvaisIdentifiants(string $email, string $password): void
    {
        $this->submitLogin($email, $password);

        self::assertResponseRedirects('/connexion');
        $this->client->followRedirect();
        // Le même message dans les deux cas, pour ne pas révéler les comptes existants
        self::assertSelectorTextSame('[role="alert"]', 'Identifiants invalides.');
        self::assertInputValueSame('_username', $email);
    }

    public function testBloqueUnCompteApresCinqEchecs(): void
    {
        $this->failLogin(self::EMAIL, 5);
        self::assertSelectorTextSame('[role="alert"]', 'Identifiants invalides.');

        // Même le bon mot de passe est refusé, sinon le blocage ne ralentirait pas une recherche
        $this->submitLogin(self::EMAIL, self::PASSWORD);

        self::assertResponseRedirects('/connexion');
        $this->client->followRedirect();
        self::assertSelectorTextSame('[role="alert"]', 'Trop de tentatives de connexion échouées, veuillez réessayer dans 15 minutes.');
    }

    public function testLeBlocageNeConcernePasUneAutreAdresseIp(): void
    {
        $this->failLogin(self::EMAIL, 6);

        $this->client->setServerParameter('REMOTE_ADDR', '203.0.113.7');
        $this->submitLogin(self::EMAIL, self::PASSWORD);

        self::assertResponseRedirects('/');
    }

    public function testBloqueUneAdresseIpQuiEssaieDeNombreuxComptes(): void
    {
        for ($i = 1; $i <= 25; ++$i) {
            $this->failLogin(sprintf('inconnu%d@example.com', $i), 1);
        }
        self::assertSelectorTextSame('[role="alert"]', 'Identifiants invalides.');

        $this->submitLogin(self::EMAIL, self::PASSWORD);

        self::assertResponseRedirects('/connexion');
        $this->client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'Trop de tentatives de connexion échouées');
    }

    public function testUneConnexionReussieRemetLeCompteurAZero(): void
    {
        $this->failLogin(self::EMAIL, 4);
        $this->submitLogin(self::EMAIL, self::PASSWORD);
        self::assertResponseRedirects('/');
        $this->client->getCookieJar()->clear();

        $this->failLogin(self::EMAIL, 4);
        $this->submitLogin(self::EMAIL, self::PASSWORD);

        self::assertResponseRedirects('/');
    }

    public function testRefuseUnFormulaireEnvoyeDepuisUnAutreSite(): void
    {
        $this->client->request('POST', '/connexion', [
            '_username' => self::EMAIL,
            '_password' => self::PASSWORD,
            '_csrf_token' => 'csrf-token',
        ], server: ['HTTP_ORIGIN' => 'https://autre-site.example']);

        self::assertResponseRedirects('/connexion');
        $this->client->followRedirect();
        self::assertSelectorTextSame('[role="alert"]', 'Jeton CSRF invalide.');
    }

    public function testUnUtilisateurConnecteEstRenvoyeALAccueil(): void
    {
        $this->client->loginUser($this->user);

        $this->client->request('GET', '/connexion');

        self::assertResponseRedirects('/');
    }

    public function testSeDeconnecte(): void
    {
        $this->client->loginUser($this->user);
        $this->client->request('GET', '/');

        $this->client->submitForm('Se déconnecter');

        self::assertResponseRedirects('/connexion');
        $this->client->followRedirect();
        self::assertSelectorTextSame('h1', 'Connexion');
    }

    private function failLogin(string $email, int $times): void
    {
        for ($i = 0; $i < $times; ++$i) {
            $this->submitLogin($email, 'mauvais');
            self::assertResponseRedirects('/connexion');
            $this->client->followRedirect();
        }
    }

    private function submitLogin(string $email, string $password): void
    {
        $this->client->request('GET', '/connexion');
        self::assertResponseIsSuccessful();

        $this->client->submitForm('Se connecter', ['_username' => $email, '_password' => $password]);
    }
}
