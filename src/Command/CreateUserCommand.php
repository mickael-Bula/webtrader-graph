<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use App\Validator\AccountPassword;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\ConstraintViolationListInterface;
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
        if ($this->hasErrors($this->validator->validate($user), $io)) {
            return Command::FAILURE;
        }

        $password = $this->askPassword($io, sprintf('Mot de passe (au moins %d caractères)', AccountPassword::MIN_LENGTH));
        if ($this->hasErrors($this->validator->validate($password, new AccountPassword()), $io)) {
            return Command::FAILURE;
        }
        if ($password !== $this->askPassword($io, 'Confirmation du mot de passe')) {
            $io->error('Les deux mots de passe sont différents.');

            return Command::FAILURE;
        }

        $user->setPassword($this->passwordHasher->hashPassword($user, $password));
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $io->success(sprintf('Le compte %s est créé.', $user->getUserIdentifier()));

        return Command::SUCCESS;
    }

    private function askPassword(SymfonyStyle $io, string $label): string
    {
        $question = (new Question($label))
            ->setHidden(true)
            // Échoue plutôt que d'afficher le mot de passe si le terminal ne sait pas le masquer
            ->setHiddenFallback(false)
            // Comme à la connexion, les espaces font partie du mot de passe : seul le retour à la ligne est retiré
            ->setTrimmable(false)
            ->setNormalizer(static fn (?string $answer): string => rtrim((string) $answer, "\r\n"));

        return (string) $io->askQuestion($question);
    }

    private function hasErrors(ConstraintViolationListInterface $violations, SymfonyStyle $io): bool
    {
        foreach ($violations as $violation) {
            $io->error((string) $violation->getMessage());
        }

        return \count($violations) > 0;
    }
}
