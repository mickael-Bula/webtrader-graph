<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * État d'une ligne d'achat.
 */
enum LineStatus: string
{
    case WAITING = 'waiting';
    case RUNNING = 'running';
    case CLOSED = 'closed';
    case CANCELLED = 'cancelled';
}
