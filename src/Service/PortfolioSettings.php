<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\TradingPlan;
use App\Enum\AccountType;
use App\Enum\PositionSizing;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Réglages saisis par l'utilisateur pour créer son portefeuille.
 *
 * Seul le champ de taille du mode choisi est contrôlé et enregistré : l'autre garde la valeur du plan.
 */
final class PortfolioSettings
{
    /** Taille d'une ligne conseillée en mode pourcentage (%) */
    public const DEFAULT_POSITION_SIZE_PERCENT = 5.0;

    /** Montant alloué au portefeuille (€) */
    #[Assert\NotNull(message: 'Le montant du portefeuille est obligatoire.')]
    #[Assert\Positive]
    #[Assert\LessThan(1_000_000_000)]
    public ?float $capital = null;

    #[Assert\NotNull(message: "Choisir comment fixer la taille d'une ligne.")]
    public ?PositionSizing $positionSizing = PositionSizing::PERCENT;

    /** Montant d'une ligne (€), en mode fixe */
    #[Assert\When(
        expression: 'this.positionSizing === enum("App\\\\Enum\\\\PositionSizing::FIXED")',
        constraints: [
            new Assert\NotNull(message: "Le montant d'une ligne est obligatoire."),
            new Assert\Positive(),
            new Assert\LessThanOrEqual(propertyPath: 'capital', message: "Le montant d'une ligne ne peut pas dépasser celui du portefeuille."),
        ],
    )]
    public ?float $positionSize = null;

    /** Taille d'une ligne en pourcentage du portefeuille (%), en mode pourcentage */
    #[Assert\When(
        expression: 'this.positionSizing === enum("App\\\\Enum\\\\PositionSizing::PERCENT")',
        constraints: [
            new Assert\NotNull(message: 'La part du portefeuille par ligne est obligatoire.'),
            new Assert\Positive(),
            new Assert\LessThanOrEqual(value: 100, message: 'Une ligne ne peut pas dépasser 100 % du portefeuille.'),
        ],
    )]
    public ?float $positionSizePercent = self::DEFAULT_POSITION_SIZE_PERCENT;

    /** Palier entre deux lignes (%) */
    #[Assert\Choice(choices: [1, 2, 3])]
    public int $spread = 2;

    /** Plus haut du sous-jacent ; par défaut, celui de la dernière séance */
    #[Assert\Positive]
    public ?float $referenceHigh = null;

    #[Assert\NotNull]
    public ?AccountType $accountType = AccountType::PEA;

    /**
     * Reprend les réglages d'un plan existant.
     */
    public static function fromPlan(TradingPlan $plan): self
    {
        $settings = new self();
        $settings->capital = (float) $plan->getPortfolio()?->getInitialCapital();
        $settings->positionSizing = $plan->getPositionSizing();
        $settings->positionSize = null === $plan->getPositionSize() ? null : (float) $plan->getPositionSize();
        $settings->positionSizePercent = (float) $plan->getPositionSizePercent();
        $settings->spread = $plan->getSpread();
        $settings->referenceHigh = null === $plan->getUpperRange() ? null : (float) $plan->getUpperRange();
        $settings->accountType = $plan->getPortfolio()?->getAccountType();

        return $settings;
    }
}
