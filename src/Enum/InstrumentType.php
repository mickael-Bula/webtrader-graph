<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Nature d'un instrument coté.
 */
enum InstrumentType: string
{
    case INDEX = 'index';
    case ETF = 'etf';
    case STOCK = 'stock';
    case COMMODITY = 'commodity';
    case CURRENCY = 'currency';
}
