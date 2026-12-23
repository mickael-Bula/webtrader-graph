<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Remplace le mot de passe d'un compte, y compris s'il est oublié : l'ancien n'est pas demandé.
 *
 * Symfony déconnecte ensuite les sessions ouvertes de ce compte, car le mot de passe haché a changé.
 */
#[AsCommand(name: 'app:user:password', description: "Remplace le mot de passe d'un compte, en demandant son email et le nouveau mot de passe")]
final class ChangePasswordCommand extends Command
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly PasswordPrompt $passwordPrompt,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$input->isInteractive()) {
            $io->error('Cette commande demande une saisie : la lancer dans un terminal, sans --no-interaction.');

            return Command::FAILURE;
        }

        $user = $this->userRepository->loadUserByIdentifier((string) $io->ask('Email'));
        if (null === $user) {
            $io->error('Aucun compte avec cet email.');

            return Command::FAILURE;
        }

        $password = $this->passwordPrompt->ask($io, 'Nouveau mot de passe');
        if (null === $password) {
            return Command::FAILURE;
        }

        $user->setPassword($this->passwordHasher->hashPassword($user, $password));
        $this->entityManager->flush();

        $io->success(sprintf('Le mot de passe de %s est remplacé. Ses sessions ouvertes sont déconnectées.', $user->getUserIdentifier()));

        return Command::SUCCESS;
    }
}
