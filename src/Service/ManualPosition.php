<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Position déjà achetée chez le courtier, à enregistrer à la main.
 */
final readonly class ManualPosition
{
    /**
     * @param \DateTimeImmutable $tradeDate         Date de l'achat
     * @param int                $quantity          Nombre de parts achetées
     * @param float              $vehiclePrice      Prix payé par part
     * @param float              $underlyingPrice   Cours du sous-jacent le jour de l'achat (point d'entrée du cycle)
     * @param bool               $isCore            Ligne CORE, gardée jusqu'à la phase 4
     * @param float|null         $vehicleSellTarget Cible de revente ; calculée comme pour un achat du moteur si absente
     */
    public function __construct(
        public \DateTimeImmutable $tradeDate,
        public int $quantity,
        public float $vehiclePrice,
        public float $underlyingPrice,
        public bool $isCore,
        public ?float $vehicleSellTarget = null,
    ) {
    }
}
