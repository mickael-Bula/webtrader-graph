<?php

declare(strict_types=1);

namespace App\Strategy\Sale;

use App\Enum\Phase;

/**
 * Phase 3 : toute la ligne est vendue, plus-value comprise.
 */
final class PhaseThreeSalesStrategy implements SalesStrategyInterface
{
    public function supports(Phase $phase): bool
    {
        return Phase::THREE === $phase;
    }

    public function decide(SaleContext $context): SaleDecision
    {
        return SaleDecision::total($context);
    }
}
