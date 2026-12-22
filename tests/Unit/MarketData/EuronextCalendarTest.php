<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketData;

use App\MarketData\EuronextCalendar;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class EuronextCalendarTest extends TestCase
{
    public function testDonneLesSixFeriesDeLAnnee(): void
    {
        self::assertSame([
            '2026-01-01' => "Jour de l'an",
            '2026-04-03' => 'Vendredi saint',
            '2026-04-06' => 'Lundi de Pâques',
            '2026-05-01' => 'Fête du travail',
            '2026-12-25' => 'Noël',
            '2026-12-26' => 'Lendemain de Noël',
        ], (new EuronextCalendar())->holidays(2026));
    }

    #[TestWith([2008, '2008-03-21', '2008-03-24'], 'Pâques très tôt')]
    #[TestWith([2015, '2015-04-03', '2015-04-06'])]
    #[TestWith([2019, '2019-04-19', '2019-04-22'])]
    #[TestWith([2024, '2024-03-29', '2024-04-01'], 'Vendredi saint en mars')]
    #[TestWith([2025, '2025-04-18', '2025-04-21'])]
    #[TestWith([2027, '2027-03-26', '2027-03-29'])]
    #[TestWith([2038, '2038-04-23', '2038-04-26'], 'Pâques très tard')]
    public function testPlaceLesFeriesDePaques(int $year, string $goodFriday, string $easterMonday): void
    {
        $holidays = (new EuronextCalendar())->holidays($year);

        self::assertSame('Vendredi saint', $holidays[$goodFriday] ?? null);
        self::assertSame('Lundi de Pâques', $holidays[$easterMonday] ?? null);
    }

    #[TestWith(['2026-12-24'], 'veille de Noël, séance écourtée')]
    #[TestWith(['2026-12-31'], 'Saint-Sylvestre, séance écourtée')]
    #[TestWith(['2015-05-25'], 'lundi de Pentecôte')]
    #[TestWith(['2026-05-14'], 'Ascension')]
    #[TestWith(['2026-05-08'], 'Victoire 1945')]
    #[TestWith(['2026-07-14'], 'Fête nationale')]
    #[TestWith(['2026-08-15'], 'Assomption')]
    public function testLaisseOuvertsLesAutresFeriesFrancais(string $date): void
    {
        $holidays = (new EuronextCalendar())->holidays((int) substr($date, 0, 4));

        self::assertArrayNotHasKey($date, $holidays);
    }
}
