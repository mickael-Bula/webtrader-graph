<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Vente passée chez le courtier en dehors de la stratégie, à enregistrer à la main.
 */
final readonly class ManualSale
{
    /**
     * @param \DateTimeImmutable $tradeDate       Date de la vente
     * @param int                $quantity        Nombre de parts vendues
     * @param float              $vehiclePrice    Prix obtenu par part
     * @param float              $underlyingPrice Cours du sous-jacent le jour de la vente
     */
    public function __construct(
        public \DateTimeImmutable $tradeDate,
        public int $quantity,
        public float $vehiclePrice,
        public float $underlyingPrice,
    ) {
    }
}
