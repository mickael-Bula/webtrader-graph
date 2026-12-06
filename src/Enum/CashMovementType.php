<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Sens d'un mouvement de trésorerie.
 */
enum CashMovementType: string
{
    case DEPOSIT = 'deposit';
    case WITHDRAWAL = 'withdrawal';
}
