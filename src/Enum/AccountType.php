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

    public function label(): string
    {
        return match ($this) {
            self::PEA => 'PEA',
            self::CTO => 'Compte-titres',
        };
    }
}
