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

    /**
     * Règle appliquée à une ligne de trading qui atteint sa cible.
     */
    public function rule(): string
    {
        return match ($this) {
            self::ONE => 'Pas de vente : les lignes qui atteignent leur cible sont conservées.',
            self::TWO => 'La vente récupère le capital engagé ; le reste devient CORE.',
            self::THREE => 'La ligne est vendue en totalité.',
            self::FOUR => 'La ligne est vendue en totalité, puis des lignes CORE pour repasser sous le dernier seuil.',
        };
    }
}
