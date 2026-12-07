<?php

declare(strict_types=1);

namespace App\Strategy\Sale;

use App\Enum\Phase;

/**
 * Situation d'une ligne qui a atteint sa cible de revente, et du plan auquel elle appartient.
 */
final readonly class SaleContext
{
    /**
     * @param Phase $phase                Phase du plan
     * @param int   $quantity             Parts détenues par la ligne
     * @param float $buyPrice             Prix d'achat réel d'une part (€)
     * @param float $sellPrice            Prix de vente d'une part (€)
     * @param int   $coreQuantity         Parts CORE détenues par le plan
     * @param float $exposureValue        Valeur des lignes en cours du plan au prix de vente, CORE et ligne à vendre comprises (€)
     * @param float $planBase             Part du portefeuille allouée au plan (€)
     * @param float $exposureLimitPercent Exposition à partir de laquelle le plan est en phase 4 (%)
     */
    public function __construct(
        public Phase $phase,
        public int $quantity,
        public float $buyPrice,
        public float $sellPrice,
        public int $coreQuantity,
        public float $exposureValue,
        public float $planBase,
        public float $exposureLimitPercent,
    ) {
        if ($quantity <= 0) {
            throw new \InvalidArgumentException('La ligne à vendre doit détenir au moins une part.');
        }

        if ($buyPrice <= 0 || $sellPrice <= 0) {
            throw new \InvalidArgumentException("Les prix d'achat et de vente doivent être supérieurs à zéro.");
        }

        if ($coreQuantity < 0) {
            throw new \InvalidArgumentException('Le nombre de parts CORE ne peut pas être négatif.');
        }
    }
}
