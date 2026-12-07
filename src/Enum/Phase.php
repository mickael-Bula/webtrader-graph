<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Phase de revente, déterminée par l'exposition du plan.
 */
enum Phase: int
{
    /** Pas de revente */
    case ONE = 1;

    /** Revente du capital engagé : la plus-value reste investie */
    case TWO = 2;

    /** Revente de toute la ligne */
    case THREE = 3;

    /** Revente de toute la ligne, complétée au besoin par des lignes CORE */
    case FOUR = 4;

    public function label(): string
    {
        return match ($this) {
            self::ONE => 'Investissement',
            self::TWO => 'Accumulation des plus-values',
            self::THREE => 'Récupération des plus-values',
            self::FOUR => "Allègement de l'exposition",
        };
    }
}
