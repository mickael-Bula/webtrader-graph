<?php

declare(strict_types=1);

namespace App\Simulation;

use App\Enum\PositionSizing;

/**
 * Réglages d'une simulation : ceux d'un plan, sans entité Doctrine.
 */
final readonly class SimulationParameters
{
    /**
     * @param float          $initialCapital    Capital de départ (€)
     * @param float          $leverage          Levier du véhicule
     * @param int            $spread            Palier entre deux lignes (%)
     * @param int            $linesPerCycle     Nombre de lignes d'un cycle
     * @param float          $sellTargetPercent Objectif de revente avant levier (%)
     * @param float          $coreTargetPercent Part du plan réservée au CORE (%)
     * @param list<int>      $phaseThresholds   Seuils des phases 2, 3 et 4 (%)
     * @param PositionSizing $positionSizing    Mode de calcul de la taille des lignes
     * @param float          $positionSize      Montant d'une ligne (€) en mode fixe, pourcentage du plan en mode pourcentage
     * @param float          $allocationPercent Part du portefeuille allouée au plan (%)
     */
    public function __construct(
        public float $initialCapital,
        public float $leverage,
        public int $spread,
        public int $linesPerCycle,
        public float $sellTargetPercent,
        public float $coreTargetPercent,
        public array $phaseThresholds,
        public PositionSizing $positionSizing,
        public float $positionSize,
        public float $allocationPercent = 100.0,
    ) {
        if ($leverage <= 0 || $spread <= 0 || $linesPerCycle < 1 || $sellTargetPercent <= 0 || $positionSize <= 0) {
            throw new \InvalidArgumentException('Le levier, le palier, le nombre de lignes, la cible et la taille des lignes doivent être positifs.');
        }

        if ($coreTargetPercent < 0 || $coreTargetPercent > 100) {
            throw new \InvalidArgumentException('La part du CORE doit être comprise entre 0 et 100 %.');
        }
    }
}
