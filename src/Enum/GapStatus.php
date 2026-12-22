<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * État d'une séance manquante dans l'historique d'un instrument.
 */
enum GapStatus: string
{
    /** Cours absent : retenté à chaque import */
    case OPEN = 'open';

    /** Cours reçu depuis la détection */
    case FILLED = 'filled';

    /** Cours qu'aucune source ne fournira, écarté à la main avec un motif */
    case IGNORED = 'ignored';
}
