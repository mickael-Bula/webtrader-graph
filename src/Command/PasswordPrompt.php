<?php

declare(strict_types=1);

namespace App\Command;

use App\Validator\AccountPassword;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Demande un nouveau mot de passe dans le terminal, puis sa confirmation, en saisie masquée.
 */
final class PasswordPrompt
{
    public function __construct(
        private readonly ValidatorInterface $validator,
    ) {
    }

    /**
     * @return string|null Null si la saisie est refusée : l'erreur est alors déjà affichée
     */
    public function ask(SymfonyStyle $io, string $label): ?string
    {
        $password = $this->askHidden($io, sprintf('%s (au moins %d caractères)', $label, AccountPassword::MIN_LENGTH));

        $violations = $this->validator->validate($password, new AccountPassword());
        foreach ($violations as $violation) {
            $io->error((string) $violation->getMessage());
        }
        if (\count($violations) > 0) {
            return null;
        }

        if ($password !== $this->askHidden($io, 'Confirmation du mot de passe')) {
            $io->error('Les deux mots de passe sont différents.');

            return null;
        }

        return $password;
    }

    private function askHidden(SymfonyStyle $io, string $label): string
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
}
