<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Compound;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Règles du mot de passe d'un compte, communes au formulaire d'inscription et aux commandes.
 */
final class AccountPassword extends Compound
{
    public const MIN_LENGTH = 12;

    /** Longueur maximale acceptée par Symfony lors de la connexion */
    private const MAX_LENGTH = 4096;

    /**
     * @param array<string, mixed> $options
     *
     * @return list<Constraint>
     */
    protected function getConstraints(array $options): array
    {
        return [
            new NotBlank(message: 'Le mot de passe est obligatoire.'),
            new Length(
                min: self::MIN_LENGTH,
                max: self::MAX_LENGTH,
                minMessage: 'Le mot de passe doit contenir au moins {{ limit }} caractères.',
            ),
        ];
    }
}
