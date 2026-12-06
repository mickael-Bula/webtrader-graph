<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Contexte d'une entrée du journal.
 */
enum LogContext: string
{
    case WAITING = 'waiting';
    case RUNNING = 'running';
    case CLOSED = 'closed';
    case ENTRYPOINT = 'entrypoint';
    case PARAM = 'param';
}
