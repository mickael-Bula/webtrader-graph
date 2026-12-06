<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Phase de revente, déterminée par l'exposition du portefeuille.
 */
enum Phase: int
{
    case ONE = 1;
    case TWO = 2;
    case THREE = 3;
    case FOUR = 4;
}
