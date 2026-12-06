<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Cycle calculé par le workflow ou saisi manuellement.
 */
enum CycleOrigin: string
{
    case WORKFLOW = 'workflow';
    case MANUAL = 'manual';
}
