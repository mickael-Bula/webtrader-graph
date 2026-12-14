<?php

declare(strict_types=1);

namespace App\Service\Performance;

/**
 * Performance du portefeuille face à celle d'un indice sur une même période.
 */
final readonly class PeriodPerformance
{
    /**
     * @param \DateTimeImmutable $startDate        Clôture de départ : les opérations de ce jour sont déjà dans sa valeur
     * @param \DateTimeImmutable $endDate          Dernière clôture
     * @param float              $startEquity      Valeur du portefeuille au départ (€)
     * @param float              $endEquity        Valeur du portefeuille à la fin (€)
     * @param float              $netFlows         Apports moins retraits de la période (€)
     * @param float              $gain             Gain du portefeuille hors apports et retraits (€)
     * @param float              $portfolioPercent Performance du portefeuille (%)
     * @param float              $indexPercent     Performance de l'indice (%)
     */
    public function __construct(
        public \DateTimeImmutable $startDate,
        public \DateTimeImmutable $endDate,
        public float $startEquity,
        public float $endEquity,
        public float $netFlows,
        public float $gain,
        public float $portfolioPercent,
        public float $indexPercent,
    ) {
    }

    /**
     * Écart du portefeuille avec l'indice, en points de pourcentage.
     */
    public function gapPoints(): float
    {
        return $this->portfolioPercent - $this->indexPercent;
    }
}
