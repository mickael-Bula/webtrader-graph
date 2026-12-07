<?php

declare(strict_types=1);

namespace App\Strategy;

use App\Enum\Phase;

/**
 * Détermine la phase de revente d'un plan selon son exposition.
 */
final class PhaseResolver
{
    /**
     * Un seuil atteint fait passer à la phase suivante : 25 % d'exposition correspond à la phase 2.
     *
     * @param float     $exposurePercent Exposition du plan (%), qui peut dépasser 100
     * @param list<int> $thresholds      Seuils des phases 2, 3 et 4 (%), par ordre croissant
     */
    public function resolve(float $exposurePercent, array $thresholds): Phase
    {
        if (3 !== \count($thresholds) || $thresholds[0] >= $thresholds[1] || $thresholds[1] >= $thresholds[2]) {
            throw new \InvalidArgumentException('Trois seuils croissants sont attendus.');
        }

        return match (true) {
            $exposurePercent >= $thresholds[2] => Phase::FOUR,
            $exposurePercent >= $thresholds[1] => Phase::THREE,
            $exposurePercent >= $thresholds[0] => Phase::TWO,
            default => Phase::ONE,
        };
    }
}
