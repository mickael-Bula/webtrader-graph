<?php

declare(strict_types=1);

namespace App\Strategy;

/**
 * Calcule le nombre de parts du véhicule à acheter pour une ligne.
 */
final class QuantityCalculator
{
    /**
     * Exemple avec 750 € et une limite à 19,36 € : 750 / 19,36 = 38,7, soit 39 parts (755,04 €).
     *
     * @param float $positionSize Montant alloué à la ligne (€)
     * @param float $vehicleLimit Limite d'achat du véhicule (€)
     *
     * @return int Nombre de parts, arrondi au plus proche ; 0 si le montant est inférieur à la moitié d'une part
     */
    public function calculate(float $positionSize, float $vehicleLimit): int
    {
        if ($positionSize <= 0 || $vehicleLimit <= 0) {
            throw new \InvalidArgumentException('Le montant de la ligne et la limite doivent être supérieurs à zéro.');
        }

        return (int) round($positionSize / $vehicleLimit);
    }
}
