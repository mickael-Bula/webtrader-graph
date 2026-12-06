<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * État d'un cycle d'achat.
 */
enum CycleStatus: string
{
    case WAITING = 'waiting';
    case RUNNING = 'running';
    case CLOSED = 'closed';
}
