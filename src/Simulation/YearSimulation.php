<?php

declare(strict_types=1);

namespace App\Simulation;

/**
 * Simulation partant d'un 1er janvier, comparée au CAC et au LVC achetés et conservés.
 *
 * Les trois courbes partent de la même valeur, à la clôture de la séance de configuration (la dernière avant le 1er janvier),
 * puis donnent la valeur à chaque clôture, en euros, par date (Y-m-d).
 */
final readonly class YearSimulation
{
    /**
     * @param int                  $year            Année de départ
     * @param \DateTimeImmutable   $setupDate       Séance de configuration
     * @param array<string, float> $strategy        Portefeuille simulé ; vide si la simulation a échoué
     * @param array<string, float> $cac             CAC acheté et conservé
     * @param array<string, float> $lvc             LVC acheté et conservé, en parts fractionnées et sans frais
     * @param string|null          $error           Motif de l'échec de la simulation
     * @param int                  $refusedDayCount Séances où un achat a été refusé faute de trésorerie
     */
    public function __construct(
        public int $year,
        public \DateTimeImmutable $setupDate,
        public array $strategy,
        public array $cac,
        public array $lvc,
        public ?string $error = null,
        public int $buyCount = 0,
        public int $saleCount = 0,
        public float $fees = 0.0,
        public int $refusedDayCount = 0,
    ) {
    }

    public function strategySummary(): ?SeriesSummary
    {
        return [] === $this->strategy ? null : SeriesSummary::of($this->strategy);
    }

    public function cacSummary(): SeriesSummary
    {
        return SeriesSummary::of($this->cac);
    }

    public function lvcSummary(): SeriesSummary
    {
        return SeriesSummary::of($this->lvc);
    }
}
