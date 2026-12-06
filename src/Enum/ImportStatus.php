<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Résultat d'un import de cotations.
 */
enum ImportStatus: string
{
    case RUNNING = 'running';
    case SUCCESS = 'success';
    case PARTIAL = 'partial';
    case FAILED = 'failed';
}
