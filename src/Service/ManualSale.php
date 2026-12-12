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
     * @param float|null         $fees            Frais de courtage de l'ordre (€) ; calculés par la grille du courtier si absents
     */
    public function __construct(
        public \DateTimeImmutable $tradeDate,
        public int $quantity,
        public float $vehiclePrice,
        public float $underlyingPrice,
        public ?float $fees = null,
    ) {
    }
}
