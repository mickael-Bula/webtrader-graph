<?php

declare(strict_types=1);

namespace App\MarketData;

/**
 * Jours fériés d'Euronext Paris, calculés sans source externe.
 *
 * Le marché est fermé le 1er janvier, le Vendredi saint, le lundi de Pâques, le 1er mai, le 25 et le 26 décembre.
 * Les autres fériés français (8 mai, Ascension, lundi de Pentecôte, 14 juillet…) sont des jours de cotation,
 * comme le 24 et le 31 décembre, où la séance est seulement écourtée.
 */
final class EuronextCalendar
{
    /** Code de la place, comme dans la colonne `exchange` des instruments */
    public const EXCHANGE = 'PAR';

    /**
     * Retourne les jours fériés d'une année, week-ends compris, du premier au dernier.
     *
     * @return array<string, string> Libellé de chaque férié, indexé par date (AAAA-MM-JJ)
     */
    public function holidays(int $year): array
    {
        $easter = $this->easter($year);

        $holidays = [
            sprintf('%d-01-01', $year) => "Jour de l'an",
            $easter->modify('-2 days')->format('Y-m-d') => 'Vendredi saint',
            $easter->modify('+1 day')->format('Y-m-d') => 'Lundi de Pâques',
            sprintf('%d-05-01', $year) => 'Fête du travail',
            sprintf('%d-12-25', $year) => 'Noël',
            sprintf('%d-12-26', $year) => 'Lendemain de Noël',
        ];
        ksort($holidays);

        return $holidays;
    }

    /**
     * Calcule le dimanche de Pâques du calendrier grégorien (algorithme de Meeus, Jones et Butcher).
     * L'extension PHP calendar (easter_date()) n'est pas requise.
     */
    private function easter(int $year): \DateTimeImmutable
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return new \DateTimeImmutable(sprintf('%d-%02d-%02d', $year, $month, $day));
    }
}
