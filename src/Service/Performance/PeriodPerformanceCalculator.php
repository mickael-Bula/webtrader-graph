<?php

declare(strict_types=1);

namespace App\Service\Performance;

/**
 * Compare la performance d'un portefeuille à celle d'un indice sur une même période.
 *
 * Le portefeuille est mesuré par la méthode de Dietz modifiée : un apport ou un retrait n'est pas une performance, et
 * il pèse d'autant plus dans le rendement qu'il est resté longtemps dans la période. Exemple : 10 000 € au départ,
 * 2 000 € apportés à mi-période et 13 000 € à la fin. Le gain est de 13 000 − 10 000 − 2 000 = 1 000 €, rapporté à
 * 10 000 + 2 000 × 50 % = 11 000 €, soit 9,09 %. Sans cette correction, on lirait 30 %.
 *
 * Les achats et les ventes ne sont pas des flux externes : ils changent la composition du portefeuille, pas sa valeur.
 */
final class PeriodPerformanceCalculator
{
    /**
     * @param list<array{date: \DateTimeImmutable, amount: float}> $flows Apports (positifs) et retraits (négatifs) après
     *                                                                    la date de départ, jusqu'à la date de fin incluse
     *
     * @throws \DomainException si les données ne permettent pas le calcul
     */
    public function calculate(
        \DateTimeImmutable $startDate,
        float $startEquity,
        float $startIndex,
        \DateTimeImmutable $endDate,
        float $endEquity,
        float $endIndex,
        array $flows,
    ): PeriodPerformance {
        $days = $this->daysBetween($startDate, $endDate);
        if ($days <= 0) {
            throw new \DomainException(sprintf('La période doit avoir au moins un jour : du %s au %s.', $startDate->format('d/m/Y'), $endDate->format('d/m/Y')));
        }
        if ($startIndex <= 0) {
            throw new \DomainException("La valeur de départ de l'indice doit être supérieure à zéro.");
        }

        $netFlows = 0.0;
        $weightedFlows = 0.0;
        foreach ($flows as $flow) {
            $elapsed = $this->daysBetween($startDate, $flow['date']);
            if ($elapsed <= 0 || $elapsed > $days) {
                throw new \DomainException(sprintf('Le mouvement du %s est hors de la période.', $flow['date']->format('d/m/Y')));
            }

            $netFlows += $flow['amount'];
            $weightedFlows += $flow['amount'] * ($days - $elapsed) / $days;
        }

        $base = $startEquity + $weightedFlows;
        if ($base <= 0) {
            throw new \DomainException('Le capital engagé sur la période doit être supérieur à zéro.');
        }

        $gain = $endEquity - $startEquity - $netFlows;

        return new PeriodPerformance(
            $startDate,
            $endDate,
            $startEquity,
            $endEquity,
            $netFlows,
            $gain,
            $gain / $base * 100,
            ($endIndex / $startIndex - 1) * 100,
        );
    }

    private function daysBetween(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        return (int) $from->setTime(0, 0)->diff($to->setTime(0, 0))->format('%r%a');
    }
}
