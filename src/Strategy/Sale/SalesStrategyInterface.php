<?php

declare(strict_types=1);

namespace App\Strategy\Sale;

use App\Enum\Phase;

/**
 * Décide de ce qu'il faut vendre quand une ligne atteint sa cible de revente.
 */
interface SalesStrategyInterface
{
    public function supports(Phase $phase): bool;

    public function decide(SaleContext $context): SaleDecision;
}
