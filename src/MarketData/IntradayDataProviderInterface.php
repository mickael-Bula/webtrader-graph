<?php

declare(strict_types=1);

namespace App\MarketData;

/**
 * Source de cotations en cours de séance.
 */
interface IntradayDataProviderInterface
{
    /**
     * Retourne les bougies de 15 minutes des 60 dernières séances, de la plus ancienne à la plus récente.
     * La bougie en cours est incluse : ses cours peuvent encore changer.
     *
     * @param string $symbol Symbole de l'instrument chez le fournisseur
     *
     * @return list<IntradayCandle>
     *
     * @throws MarketDataException si les cotations n'ont pas pu être obtenues
     */
    public function fetchIntradayCandles(string $symbol): array;
}
