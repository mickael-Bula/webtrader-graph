<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * WebTestCase : un des tests vérifie l'effet de la commande sur une session ouverte.
 */
final class ChangePasswordCommandTest extends WebTestCase
{
    private const EMAIL = 'trader@example.com';
    private const OLD_PASSWORD = 'court';
    private const NEW_PASSWORD = 'nouveau-mot-de-passe';

    private KernelBrowser $client;
    private User $user;

    protected function setUp(): void
    {
        $this->client = self::createClient();

        $this->user = (new User())->setEmail(self::EMAIL);
        $this->user->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($this->user, self::OLD_PASSWORD));

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($this->user);
        $entityManager->flush();
    }

    #[TestWith([self::EMAIL, self::NEW_PASSWORD])]
    #[TestWith(['Trader@Example.com', ' nouveau mot de passe '], 'email avec des majuscules, espaces dans le mot de passe')]
    public function testRemplaceLeMotDePasse(string $email, string $password): void
    {
        $commandTester = $this->executeCommand([$email, $password, $password]);

        $commandTester->assertCommandIsSuccessful();
        self::assertStringContainsString('Le mot de passe de trader@example.com est remplacé.', $commandTester->getDisplay());
        self::assertStringNotContainsString($password, $commandTester->getDisplay());
        $this->assertPassword($password);
    }

    /**
     * @param list<string> $inputs
     */
    #[TestWith([['inconnu@example.com'], 'Aucun compte avec cet email.'], 'email inconnu')]
    #[TestWith([[''], 'Aucun compte avec cet email.'], 'email absent')]
    #[TestWith([[self::EMAIL, 'trop-court'], 'Le mot de passe doit contenir au moins 12 caractères.'], 'mot de passe trop court')]
    #[TestWith([[self::EMAIL, self::NEW_PASSWORD, 'autre-mot-de-passe'], 'Les deux mots de passe sont différents.'], 'confirmation différente')]
    public function testRefuseUneSaisieInvalide(array $inputs, string $message): void
    {
        $this->assertFailure($this->executeCommand($inputs), $message);
    }

    public function testRefuseDeTournerSansSaisie(): void
    {
        $this->assertFailure($this->executeCommand([], false), 'Cette commande demande une saisie');
    }

    public function testDeconnecteLesSessionsOuvertes(): void
    {
        $this->client->loginUser($this->user);
        $this->client->request('GET', '/strategie');
        self::assertResponseIsSuccessful();

        $this->executeCommand([self::EMAIL, self::NEW_PASSWORD, self::NEW_PASSWORD])->assertCommandIsSuccessful();

        $this->client->request('GET', '/strategie');
        self::assertResponseRedirects('/connexion');
    }

    /**
     * @param list<string> $inputs
     */
    private function executeCommand(array $inputs, bool $interactive = true): CommandTester
    {
        $commandTester = new CommandTester((new Application($this->client->getKernel()))->find('app:user:password'));
        $commandTester->setInputs($inputs);
        $commandTester->execute([], ['interactive' => $interactive]);

        return $commandTester;
    }

    private function assertFailure(CommandTester $commandTester, string $message): void
    {
        self::assertSame(Command::FAILURE, $commandTester->getStatusCode());
        self::assertStringContainsString($message, $commandTester->getDisplay());
        $this->assertPassword(self::OLD_PASSWORD);
    }

    /**
     * Vérifie le mot de passe enregistré en base.
     */
    private function assertPassword(string $expected): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['email' => self::EMAIL]);
        self::assertNotNull($user);
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, $expected));
    }
}
