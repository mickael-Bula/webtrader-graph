<?php

declare(strict_types=1);

namespace App\MarketData;

/**
 * Cotations d'un instrument sur une période.
 */
final readonly class QuoteHistory
{
    /**
     * @param list<QuoteData>          $quotes     De la plus ancienne à la plus récente
     * @param list<\DateTimeImmutable> $splitDates Dates des splits : les cours antérieurs déjà enregistrés sont à réimporter
     */
    public function __construct(
        public array $quotes,
        public array $splitDates = [],
    ) {
    }
}
