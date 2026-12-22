<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Provenance d'une cotation.
 */
enum QuoteSource: string
{
    /** Source principale */
    case YAHOO = 'yahoo';

    /** Source de secours, pour les séances que Yahoo ne fournit pas (environ deux ans d'historique) */
    case EURONEXT = 'euronext';
}
