<?php

declare(strict_types=1);

namespace App\Simulation;

/**
 * Met en forme les simulations pour le graphique de la page Performance.
 *
 * Les trois courbes d'un départ ont les mêmes dates : elles sont données une fois, suivies des valeurs de chaque courbe,
 * dans le même ordre. La courbe de la stratégie est vide si sa simulation a échoué.
 */
final class SimulationJson
{
    /**
     * @param list<YearSimulation> $simulations
     *
     * @return array{parameters: array<string, mixed>, simulations: list<array<string, mixed>>}
     */
    public function format(SimulationParameters $parameters, array $simulations): array
    {
        return [
            'parameters' => [
                'initialCapital' => $parameters->initialCapital,
                'leverage' => $parameters->leverage,
                'spread' => $parameters->spread,
                'linesPerCycle' => $parameters->linesPerCycle,
                'sellTargetPercent' => $parameters->sellTargetPercent,
                'coreTargetPercent' => $parameters->coreTargetPercent,
                'phaseThresholds' => $parameters->phaseThresholds,
                'positionSizePercent' => $parameters->positionSize,
            ],
            'simulations' => array_map($this->simulation(...), $simulations),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function simulation(YearSimulation $simulation): array
    {
        return [
            'year' => $simulation->year,
            'setupDate' => $simulation->setupDate->format('Y-m-d'),
            'error' => $simulation->error,
            'dates' => array_keys($simulation->cac),
            'series' => [
                'strategy' => array_values($simulation->strategy),
                'cac' => array_values($simulation->cac),
                'lvc' => array_values($simulation->lvc),
            ],
            'summary' => [
                'strategy' => $this->summary($simulation->strategySummary()),
                'cac' => $this->summary($simulation->cacSummary()),
                'lvc' => $this->summary($simulation->lvcSummary()),
            ],
            'activity' => [
                'buyCount' => $simulation->buyCount,
                'saleCount' => $simulation->saleCount,
                'fees' => $simulation->fees,
                'refusedDayCount' => $simulation->refusedDayCount,
            ],
        ];
    }

    /**
     * @return array<string, float|null>|null
     */
    private function summary(?SeriesSummary $summary): ?array
    {
        if (null === $summary) {
            return null;
        }

        return [
            'finalValue' => round($summary->finalValue, 2),
            'totalReturnPercent' => round($summary->totalReturnPercent, 2),
            'annualizedReturnPercent' => null === $summary->annualizedReturnPercent ? null : round($summary->annualizedReturnPercent, 2),
            'maxDrawdownPercent' => round($summary->maxDrawdownPercent, 2),
        ];
    }
}
