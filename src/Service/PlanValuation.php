<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\Phase;

/**
 * Situation d'un plan pour un cours donné de son véhicule. Les montants sont en euros.
 */
final readonly class PlanValuation
{
    /**
     * @param float      $cash            Trésorerie du portefeuille, commune à tous ses plans
     * @param float      $equity          Valeur totale du portefeuille : trésorerie et parts de tous ses plans
     * @param float      $base            Part de cette valeur allouée au plan
     * @param int        $quantity        Parts détenues par le plan, CORE compris
     * @param int        $coreQuantity    Parts CORE détenues par le plan
     * @param float|null $pru             Prix de revient d'une part ; null si le plan n'en détient aucune
     * @param float      $exposureValue   Valeur des parts détenues
     * @param float      $coreValue       Valeur des parts CORE
     * @param float      $exposurePercent Valeur des parts détenues rapportée à la base (%) ; peut dépasser 100
     * @param Phase      $phase           Phase correspondant à cette exposition
     * @param float      $realizedPnl     Plus-values déjà encaissées par le plan
     * @param float      $unrealizedPnl   Plus-value latente des parts détenues
     */
    public function __construct(
        public float $cash,
        public float $equity,
        public float $base,
        public int $quantity,
        public int $coreQuantity,
        public ?float $pru,
        public float $exposureValue,
        public float $coreValue,
        public float $exposurePercent,
        public Phase $phase,
        public float $realizedPnl,
        public float $unrealizedPnl,
    ) {
    }

    /**
     * Indique si le CORE n'a pas encore atteint la part du plan qui lui est réservée (%).
     */
    public function isCoreBelow(float $targetPercent): bool
    {
        return $this->coreValue < $this->base * $targetPercent / 100;
    }
}
