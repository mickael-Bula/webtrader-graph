<?php

declare(strict_types=1);

namespace App\Strategy;

/**
 * Calcule la cible de revente d'une ligne, sur son véhicule. Elle est fixée à l'achat.
 */
final class SellTargetCalculator
{
    /**
     * Exemple avec un achat à 20 € et un objectif de 10 % : 24 € pour le LVC (levier 2), 22 € pour un ETF sans levier.
     *
     * @param float $buyPrice      Prix d'achat réel (€)
     * @param float $targetPercent Objectif de revente avant levier (%)
     */
    public function calculate(float $buyPrice, float $targetPercent, float $leverage): float
    {
        if ($buyPrice <= 0 || $targetPercent <= 0 || $leverage <= 0) {
            throw new \InvalidArgumentException("Le prix d'achat, l'objectif et le levier doivent être supérieurs à zéro.");
        }

        return round($buyPrice * (1 + $targetPercent / 100 * $leverage), 2);
    }
}
