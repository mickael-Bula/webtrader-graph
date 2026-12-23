<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class CreateUserCommandTest extends KernelTestCase
{
    private const PASSWORD = 'mot-de-passe-long';

    private CommandTester $commandTester;
    private UserRepository $userRepository;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $application = new Application(self::bootKernel());
        $this->commandTester = new CommandTester($application->find('app:user:create'));
        $this->userRepository = self::getContainer()->get(UserRepository::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    #[TestWith([self::PASSWORD])]
    #[TestWith([' mot de passe long '], 'espaces au début et à la fin')]
    public function testCreeUnCompte(string $password): void
    {
        $this->answer(['Trader@Example.com', $password, $password]);

        $this->commandTester->assertCommandIsSuccessful();
        self::assertStringContainsString('Le compte trader@example.com est créé.', $this->commandTester->getDisplay());
        self::assertStringNotContainsString($password, $this->commandTester->getDisplay());

        $this->entityManager->clear();
        $user = $this->userRepository->findOneBy(['email' => 'trader@example.com']);
        self::assertNotNull($user);
        self::assertSame(['ROLE_USER'], $user->getRoles());
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, $password));
    }

    /**
     * @param list<string> $inputs
     */
    #[TestWith([[''], 'Cette valeur ne doit pas être vide.'], 'email absent')]
    #[TestWith([['trader'], "Cette valeur n'est pas une adresse e-mail valide."], 'email invalide')]
    #[TestWith([['trader@example.com', ''], 'Le mot de passe est obligatoire.'], 'mot de passe absent')]
    #[TestWith([['trader@example.com', 'court'], 'Le mot de passe doit contenir au moins 12 caractères.'], 'mot de passe trop court')]
    #[TestWith([['trader@example.com', self::PASSWORD, 'autre-mot-de-passe'], 'Les deux mots de passe sont différents.'], 'confirmation différente')]
    public function testRefuseUneSaisieInvalide(array $inputs, string $message): void
    {
        $this->answer($inputs);

        $this->assertFailure($message);
        self::assertSame(0, $this->userRepository->count());
    }

    public function testRefuseUnEmailDejaUtilise(): void
    {
        $this->entityManager->persist((new User())->setEmail('trader@example.com')->setPassword('inutilisé'));
        $this->entityManager->flush();

        $this->answer(['TRADER@example.com']);

        $this->assertFailure('Un compte existe déjà avec cet email.');
        self::assertSame(1, $this->userRepository->count());
    }

    public function testRefuseDeTournerSansSaisie(): void
    {
        $this->commandTester->execute([], ['interactive' => false]);

        $this->assertFailure('Cette commande demande une saisie');
        self::assertSame(0, $this->userRepository->count());
    }

    /**
     * @param list<string> $inputs
     */
    private function answer(array $inputs): void
    {
        $this->commandTester->setInputs($inputs);
        $this->commandTester->execute([]);
    }

    private function assertFailure(string $message): void
    {
        self::assertSame(Command::FAILURE, $this->commandTester->getStatusCode());
        self::assertStringContainsString($message, $this->commandTester->getDisplay());
    }
}
