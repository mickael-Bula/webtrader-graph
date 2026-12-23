<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class RegistrationControllerTest extends WebTestCase
{
    private const PASSWORD = 'mot-de-passe-long';

    private KernelBrowser $client;
    private string $initialRegistrationEnabled;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->initialRegistrationEnabled = $_ENV['REGISTRATION_ENABLED'];
    }

    protected function tearDown(): void
    {
        $_ENV['REGISTRATION_ENABLED'] = $this->initialRegistrationEnabled;

        parent::tearDown();
    }

    public function testCreeUnCompteEtPresenteLaStrategie(): void
    {
        $this->submit('Trader@Example.com', self::PASSWORD, self::PASSWORD);

        self::assertResponseRedirects('/strategie');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'La stratégie : acheter sur repli');
        self::assertSelectorExists('form[action="/deconnexion"]');

        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'trader@example.com']);
        self::assertNotNull($user);
        self::assertSame(['ROLE_USER'], $user->getRoles());
        self::assertNotSame(self::PASSWORD, $user->getPassword());
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, self::PASSWORD));
    }

    #[TestWith(['', self::PASSWORD, self::PASSWORD, 'Cette valeur ne doit pas être vide.'], 'email absent')]
    #[TestWith(['trader', self::PASSWORD, self::PASSWORD, 'Cette valeur n\'est pas une adresse e-mail valide.'], 'email invalide')]
    #[TestWith(['trader@example.com', '', '', 'Le mot de passe est obligatoire.'], 'mot de passe absent')]
    #[TestWith(['trader@example.com', 'court', 'court', 'Le mot de passe doit contenir au moins 12 caractères.'], 'mot de passe trop court')]
    #[TestWith(['trader@example.com', self::PASSWORD, 'autre-mot-de-passe', 'Les deux mots de passe sont différents.'], 'confirmation différente')]
    public function testRefuseUneSaisieInvalide(string $email, string $password, string $confirmation, string $message): void
    {
        $this->submit($email, $password, $confirmation);

        self::assertResponseIsUnprocessable();
        self::assertAnySelectorTextSame('[role="alert"]', $message);
        self::assertSame(0, self::getContainer()->get(UserRepository::class)->count());
    }

    public function testRefuseUnEmailDejaUtilise(): void
    {
        $this->createUser('trader@example.com');

        $this->submit('TRADER@example.com', self::PASSWORD, self::PASSWORD);

        self::assertResponseIsUnprocessable();
        self::assertAnySelectorTextSame('[role="alert"]', 'Un compte existe déjà avec cet email.');
        self::assertSame(1, self::getContainer()->get(UserRepository::class)->count());
    }

    public function testUnUtilisateurConnecteEstRenvoyeALAccueil(): void
    {
        $this->client->loginUser($this->createUser('trader@example.com'));

        $this->client->request('GET', '/inscription');

        self::assertResponseRedirects('/');
    }

    #[TestWith(['GET'])]
    #[TestWith(['POST'])]
    public function testLInscriptionFermeeEstIntrouvable(string $method): void
    {
        // Lue au premier usage du contrôleur, donc après le démarrage du noyau
        $_ENV['REGISTRATION_ENABLED'] = '0';

        $this->client->request($method, '/inscription', 'POST' === $method ? [
            'registration' => [
                'email' => 'trader@example.com',
                'plainPassword' => ['first' => self::PASSWORD, 'second' => self::PASSWORD],
                '_token' => 'csrf-token',
            ],
        ] : [], server: ['HTTP_ORIGIN' => 'http://localhost']);

        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, self::getContainer()->get(UserRepository::class)->count());
    }

    public function testLaPageDeConnexionMeneALInscription(): void
    {
        $this->client->request('GET', '/connexion');

        $this->client->clickLink("S'inscrire");

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Inscription');
    }

    public function testLaPageDeConnexionNeProposePasUneInscriptionFermee(): void
    {
        $_ENV['REGISTRATION_ENABLED'] = '0';

        $this->client->request('GET', '/connexion');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[action="/connexion"]');
        self::assertSelectorNotExists('a[href="/inscription"]');
    }

    private function submit(string $email, string $password, string $confirmation): void
    {
        $this->client->request('GET', '/inscription');
        self::assertResponseIsSuccessful();

        $this->client->submitForm('Créer mon compte', [
            'registration[email]' => $email,
            'registration[plainPassword][first]' => $password,
            'registration[plainPassword][second]' => $confirmation,
        ]);
    }

    private function createUser(string $email): User
    {
        $user = (new User())->setEmail($email)->setPassword('inutilisé');

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }
}
