<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Crée un compte quand l'inscription est fermée.
 *
 * Le mot de passe n'est accepté qu'en saisie masquée : en argument, il resterait dans l'historique du shell.
 */
#[AsCommand(name: 'app:user:create', description: 'Crée un compte utilisateur, en demandant son email et son mot de passe')]
final class CreateUserCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly ValidatorInterface $validator,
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

        $user = (new User())->setEmail((string) $io->ask('Email'));
        $violations = $this->validator->validate($user);
        foreach ($violations as $violation) {
            $io->error((string) $violation->getMessage());
        }
        if (\count($violations) > 0) {
            return Command::FAILURE;
        }

        $password = $this->passwordPrompt->ask($io, 'Mot de passe');
        if (null === $password) {
            return Command::FAILURE;
        }

        $user->setPassword($this->passwordHasher->hashPassword($user, $password));
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $io->success(sprintf('Le compte %s est créé.', $user->getUserIdentifier()));

        return Command::SUCCESS;
    }
}
