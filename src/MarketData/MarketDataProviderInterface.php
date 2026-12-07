<?php

declare(strict_types=1);

namespace App\MarketData;

/**
 * Source de cotations journalières.
 */
interface MarketDataProviderInterface
{
    /**
     * Retourne les cotations des séances terminées, de la plus ancienne à la plus récente.
     * Les séances sans cours et la séance en cours sont exclues.
     *
     * @param string             $symbol Symbole de l'instrument chez le fournisseur
     * @param \DateTimeImmutable $from   Première date de séance, incluse
     * @param \DateTimeImmutable $to     Dernière date de séance, incluse
     *
     * @throws MarketDataException si les cotations n'ont pas pu être obtenues
     */
    public function fetchDailyQuotes(string $symbol, \DateTimeImmutable $from, \DateTimeImmutable $to): QuoteHistory;
}
