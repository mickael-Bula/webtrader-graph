<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Sens d'une exécution.
 */
enum ExecutionSide: string
{
    case BUY = 'buy';
    case SELL = 'sell';
}
