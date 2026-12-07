<?php

declare(strict_types=1);

namespace App\Strategy\Sale;

use App\Enum\Phase;

/**
 * Phase 1 : le plan constitue son investissement, rien n'est vendu.
 */
final class PhaseOneSalesStrategy implements SalesStrategyInterface
{
    public function supports(Phase $phase): bool
    {
        return Phase::ONE === $phase;
    }

    public function decide(SaleContext $context): SaleDecision
    {
        return SaleDecision::none();
    }
}
