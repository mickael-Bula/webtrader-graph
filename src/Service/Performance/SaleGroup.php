<?php

declare(strict_types=1);

namespace App\Service\Performance;

/**
 * Ventes d'une même année, d'un même mois, d'une même phase ou d'une même catégorie.
 */
final readonly class SaleGroup
{
    public function __construct(
        public string $label,
        public SaleStatistics $statistics,
    ) {
    }
}
