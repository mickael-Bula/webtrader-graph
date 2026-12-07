<?php

declare(strict_types=1);

namespace App\MarketData;

/**
 * Cours du sous-jacent et du véhicule lors d'une même séance.
 */
final readonly class MarketDay
{
    public function __construct(
        public \DateTimeImmutable $date,
        public QuoteData $underlying,
        public QuoteData $vehicle,
    ) {
    }
}
