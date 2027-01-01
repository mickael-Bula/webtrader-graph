<?php

declare(strict_types=1);

namespace App\MarketData;

/**
 * Jours fériés de la Bourse de Francfort (Xetra), calculés sans source externe.
 *
 * Le marché est fermé les mêmes jours qu'Euronext Paris, ainsi que le 24 et le 31 décembre. Jusqu'en 2021, il l'était
 * aussi le lundi de Pentecôte et le 3 octobre, et en 2017 le 31 octobre (500 ans de la Réforme).
 *
 * Règles vérifiées avec les cours du DAX de 2015 à 2026 ; elles peuvent être fausses pour les années antérieures.
 */
final class FrankfurtCalendar
{
    /** Code de la place, comme dans la colonne `exchange` des instruments */
    public const EXCHANGE = 'GER';

    /** Dernière année où la place a fermé pour la Pentecôte et la fête nationale allemande */
    private const LAST_YEAR_WITH_GERMAN_HOLIDAYS = 2021;

    /**
     * Retourne les jours fériés d'une année, week-ends compris, du premier au dernier.
     *
     * @return array<string, string> Libellé de chaque férié, indexé par date (AAAA-MM-JJ)
     */
    public function holidays(int $year): array
    {
        $easter = EasterCalculator::sunday($year);

        $holidays = [
            sprintf('%d-01-01', $year) => "Jour de l'an",
            $easter->modify('-2 days')->format('Y-m-d') => 'Vendredi saint',
            $easter->modify('+1 day')->format('Y-m-d') => 'Lundi de Pâques',
            sprintf('%d-05-01', $year) => 'Fête du travail',
            sprintf('%d-12-24', $year) => 'Veille de Noël',
            sprintf('%d-12-25', $year) => 'Noël',
            sprintf('%d-12-26', $year) => 'Lendemain de Noël',
            sprintf('%d-12-31', $year) => 'Saint-Sylvestre',
        ];

        if ($year <= self::LAST_YEAR_WITH_GERMAN_HOLIDAYS) {
            $holidays[$easter->modify('+50 days')->format('Y-m-d')] = 'Lundi de Pentecôte';
            $holidays[sprintf('%d-10-03', $year)] = "Jour de l'Unité allemande";
        }
        if (2017 === $year) {
            $holidays['2017-10-31'] = 'Jour de la Réforme';
        }
        ksort($holidays);

        return $holidays;
    }
}
