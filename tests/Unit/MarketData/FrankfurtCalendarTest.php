<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketData;

use App\MarketData\FrankfurtCalendar;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class FrankfurtCalendarTest extends TestCase
{
    public function testDonneLesHuitFeriesDeLAnnee(): void
    {
        self::assertSame([
            '2026-01-01' => "Jour de l'an",
            '2026-04-03' => 'Vendredi saint',
            '2026-04-06' => 'Lundi de Pâques',
            '2026-05-01' => 'Fête du travail',
            '2026-12-24' => 'Veille de Noël',
            '2026-12-25' => 'Noël',
            '2026-12-26' => 'Lendemain de Noël',
            '2026-12-31' => 'Saint-Sylvestre',
        ], (new FrankfurtCalendar())->holidays(2026));
    }

    public function testAjouteLesFeriesAllemandsDe2017(): void
    {
        self::assertSame([
            '2017-01-01' => "Jour de l'an",
            '2017-04-14' => 'Vendredi saint',
            '2017-04-17' => 'Lundi de Pâques',
            '2017-05-01' => 'Fête du travail',
            '2017-06-05' => 'Lundi de Pentecôte',
            '2017-10-03' => "Jour de l'Unité allemande",
            '2017-10-31' => 'Jour de la Réforme',
            '2017-12-24' => 'Veille de Noël',
            '2017-12-25' => 'Noël',
            '2017-12-26' => 'Lendemain de Noël',
            '2017-12-31' => 'Saint-Sylvestre',
        ], (new FrankfurtCalendar())->holidays(2017));
    }

    #[TestWith(['2015-05-25', true])]
    #[TestWith(['2021-05-24', true], 'dernière Pentecôte fermée')]
    #[TestWith(['2022-06-06', false], 'première Pentecôte ouverte')]
    #[TestWith(['2019-10-03', true], 'dernier 3 octobre fermé en semaine')]
    #[TestWith(['2022-10-03', false], 'premier 3 octobre ouvert')]
    #[TestWith(['2018-10-31', false], 'Réforme fériée en 2017 seulement')]
    #[TestWith(['2026-05-14', false], 'Ascension')]
    public function testSuitLesReglesDeChaqueAnnee(string $date, bool $isClosed): void
    {
        $holidays = (new FrankfurtCalendar())->holidays((int) substr($date, 0, 4));

        self::assertSame($isClosed, \array_key_exists($date, $holidays));
    }
}
