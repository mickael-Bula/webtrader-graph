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
    case CASH_MOVEMENT = 'cash_movement';

    public function label(): string
    {
        return match ($this) {
            self::PENDING_ORDER_CREATE => 'Ordre',
            self::BUY => 'Achat',
            self::SELL => 'Vente',
            self::TRAILING_ADJUSTMENT => 'Ajustement',
            self::POSITION_CLEANUP => 'Nettoyage',
            self::SETUP => 'Configuration',
            self::CASH_MOVEMENT => 'Espèces',
        };
    }
}
