<?php

declare(strict_types=1);

namespace App\Simulation;

/**
 * Situation du portefeuille simulé à la clôture d'une séance.
 */
final readonly class SimulationPoint
{
    /**
     * @param float $equity          Valeur du portefeuille : trésorerie et parts au cours de clôture (€)
     * @param float $cash            Trésorerie (€)
     * @param float $exposurePercent Valeur des parts rapportée à la part allouée au plan (%)
     */
    public function __construct(
        public \DateTimeImmutable $date,
        public float $equity,
        public float $cash,
        public float $exposurePercent,
    ) {
    }
}
