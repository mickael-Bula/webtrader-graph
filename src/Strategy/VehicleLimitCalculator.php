<?php

declare(strict_types=1);

namespace App\Strategy;

/**
 * Convertit un seuil d'achat du sous-jacent en limite sur le véhicule, à saisir chez le courtier.
 */
final class VehicleLimitCalculator
{
    /**
     * Exemple avec un CAC à 8 000, un LVC à 22 € (levier 2) et un seuil à 7 520 (-6 %) : 22 x (1 - 2 x 6 %) = 19,36 €.
     *
     * @throws ThresholdTooFarException si le seuil est trop éloigné pour être converti (baisse du véhicule de 100 % ou plus)
     */
    public function calculate(float $underlyingThreshold, float $underlyingClose, float $vehicleClose, float $leverage): float
    {
        if ($underlyingThreshold <= 0 || $underlyingClose <= 0 || $vehicleClose <= 0 || $leverage <= 0) {
            throw new \InvalidArgumentException('Le seuil, les cours et le levier doivent être supérieurs à zéro.');
        }

        $underlyingChange = $underlyingThreshold / $underlyingClose - 1;
        $limit = round($vehicleClose * (1 + $leverage * $underlyingChange), 2);

        if ($limit <= 0) {
            throw new ThresholdTooFarException(sprintf('Le seuil %.2f est trop éloigné du cours %.2f pour être converti en limite.', $underlyingThreshold, $underlyingClose));
        }

        return $limit;
    }
}
