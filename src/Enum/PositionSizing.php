<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Manière de fixer la taille d'une ligne d'achat.
 */
enum PositionSizing: string
{
    /** Montant fixe en euros */
    case FIXED = 'fixed';

    /** Pourcentage de la part du portefeuille allouée au plan */
    case PERCENT = 'percent';

    public function label(): string
    {
        return match ($this) {
            self::FIXED => 'Montant fixe',
            self::PERCENT => 'Pourcentage du portefeuille',
        };
    }
}
