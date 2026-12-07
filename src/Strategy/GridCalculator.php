<?php

declare(strict_types=1);

namespace App\Strategy;

/**
 * Calcule les seuils d'achat d'un cycle, exprimés sur le sous-jacent.
 */
final class GridCalculator
{
    /** La première ligne est placée à 3 paliers sous le plus haut */
    private const FIRST_LINE_STEPS = 3;

    /**
     * Exemple avec un plus haut à 8 000 et un palier de 2 % : 7 520 (-6 %), 7 360 (-8 %) et 7 200 (-10 %).
     *
     * @param float $referenceHigh Plus haut du sous-jacent
     * @param int   $spread        Palier entre deux lignes (%)
     * @param int   $lineCount     Nombre de lignes du cycle
     *
     * @return array<int, float> Seuil de chaque ligne, indexé par son rang (à partir de 1)
     */
    public function calculate(float $referenceHigh, int $spread, int $lineCount): array
    {
        if ($referenceHigh <= 0) {
            throw new \InvalidArgumentException('Le plus haut doit être supérieur à zéro.');
        }

        $thresholds = [];
        for ($rank = 1; $rank <= $lineCount; ++$rank) {
            $declinePercent = (self::FIRST_LINE_STEPS + $rank - 1) * $spread;
            $thresholds[$rank] = round($referenceHigh * (1 - $declinePercent / 100), 2);
        }

        return $thresholds;
    }
}
