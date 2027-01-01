<?php

declare(strict_types=1);

namespace App\MarketData;

use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Bougies de 15 minutes gardées quelques minutes : recharger la page ou changer d'actif n'interroge pas Yahoo à chaque
 * fois. Un échec n'est pas gardé : la demande suivante réessaie.
 */
final readonly class CachedIntradayCandles
{
    /** Durée de conservation, en secondes */
    public const LIFETIME = 300;

    public function __construct(
        private IntradayDataProviderInterface $provider,
        #[Target('cache.intraday')]
        private CacheInterface $cacheIntraday,
    ) {
    }

    /**
     * Laisse passer la MarketDataException du fournisseur, si les cotations n'ont pas pu être obtenues.
     *
     * @return list<IntradayCandle> De la plus ancienne à la plus récente
     */
    public function get(string $symbol): array
    {
        // Un symbole peut contenir des caractères interdits dans une clé de cache
        return $this->cacheIntraday->get('intraday_'.hash('xxh128', $symbol), function (ItemInterface $item) use ($symbol): array {
            $item->expiresAfter(self::LIFETIME);

            return $this->provider->fetchIntradayCandles($symbol);
        });
    }
}
