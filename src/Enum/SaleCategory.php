<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Nature d'une vente, pour ne comparer entre elles que des ventes semblables.
 */
enum SaleCategory: string
{
    /** Vente d'une ligne de trading, en tout ou en partie */
    case TRADING = 'trading';

    /** Vente de phase 2 : elle récupère le capital engagé et laisse des parts gratuites */
    case CAPITAL_RECOVERY = 'capital_recovery';

    /** Vente de parts achetées pour le CORE */
    case CORE = 'core';

    /** Vente de parts gratuites, laissées par une vente de phase 2 */
    case REMAINDER = 'remainder';

    public function label(): string
    {
        return match ($this) {
            self::TRADING => 'Trading',
            self::CAPITAL_RECOVERY => 'Récupération du capital',
            self::CORE => 'CORE',
            self::REMAINDER => 'Parts gratuites',
        };
    }
}
