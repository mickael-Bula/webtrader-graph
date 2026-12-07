<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\AccountType;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Réglages saisis par l'utilisateur pour créer son portefeuille.
 */
final class PortfolioSettings
{
    /** Montant alloué au portefeuille (€) */
    #[Assert\NotNull(message: 'Le montant du portefeuille est obligatoire.')]
    #[Assert\Positive]
    #[Assert\LessThan(1_000_000_000)]
    public ?float $capital = null;

    /** Montant d'une ligne (€) */
    #[Assert\NotNull(message: "Le montant d'une ligne est obligatoire.")]
    #[Assert\Positive]
    #[Assert\LessThanOrEqual(propertyPath: 'capital', message: "Le montant d'une ligne ne peut pas dépasser celui du portefeuille.")]
    public ?float $positionSize = null;

    /** Palier entre deux lignes (%) */
    #[Assert\Choice(choices: [1, 2, 3])]
    public int $spread = 2;

    /** Plus haut du sous-jacent ; par défaut, celui de la dernière séance */
    #[Assert\Positive]
    public ?float $referenceHigh = null;

    #[Assert\NotNull]
    public ?AccountType $accountType = AccountType::PEA;
}
