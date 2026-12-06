<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Type de compte : conditionne le traitement fiscal.
 */
enum AccountType: string
{
    case PEA = 'pea';
    case CTO = 'cto';
}
