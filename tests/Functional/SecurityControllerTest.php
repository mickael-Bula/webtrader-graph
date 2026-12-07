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

    private function submitLogin(string $email, string $password): void
    {
        $this->client->request('GET', '/connexion');
        self::assertResponseIsSuccessful();

        $this->client->submitForm('Se connecter', ['_username' => $email, '_password' => $password]);
    }
}
