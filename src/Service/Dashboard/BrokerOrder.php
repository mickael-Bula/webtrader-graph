<?php

declare(strict_types=1);

namespace App\Service\Dashboard;

use App\Entity\Line;
use App\Enum\BrokerOrderState;

/**
 * Ordre d'achat affiché avec son état chez le courtier.
 */
final readonly class BrokerOrder
{
    public function __construct(
        public Line $line,
        public BrokerOrderState $state,
        public bool $withdrawable = false,
    ) {
    }
}
