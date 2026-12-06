<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Action journalisée.
 */
enum LogAction: string
{
    case PENDING_ORDER_CREATE = 'pending_order_create';
    case BUY = 'buy';
    case SELL = 'sell';
    case TRAILING_ADJUSTMENT = 'trailing_adjustment';
    case POSITION_CLEANUP = 'position_cleanup';
    case SETUP = 'setup';
}
