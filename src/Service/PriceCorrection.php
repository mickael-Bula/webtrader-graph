<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Effet de la correction d'un prix d'achat, pour en informer l'utilisateur.
 */
final readonly class PriceCorrection
{
    /**
     * @param float      $formerPrice     Prix enregistré avant la correction
     * @param float      $price           Prix payé chez le courtier
     * @param float|null $formerTarget    Cible de revente avant la correction ; null sans cible (CORE)
     * @param float|null $target          Cible de revente après la correction ; null sans cible (CORE)
     * @param bool       $isTargetReached Vrai si la nouvelle cible est déjà atteinte par le dernier cours : le moteur
     *                                    peut vendre dès la prochaine séance
     */
    public function __construct(
        public float $formerPrice,
        public float $price,
        public ?float $formerTarget,
        public ?float $target,
        public bool $isTargetReached,
    ) {
    }

    /**
     * Si la cible change, l'ordre de vente est à modifier chez le courtier.
     */
    public function isTargetChanged(): bool
    {
        return $this->formerTarget !== $this->target;
    }
}
