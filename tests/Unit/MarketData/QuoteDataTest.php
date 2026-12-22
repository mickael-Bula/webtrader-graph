<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketData;

use App\MarketData\QuoteData;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class QuoteDataTest extends TestCase
{
    public function testArronditLesCoursAQuatreDecimales(): void
    {
        $quote = new QuoteData(
            new \DateTimeImmutable('2026-11-20'),
            open: 42.27000045776367,
            high: 8402.9404296875,
            low: 41.0,
            close: 45.775051525878906,
            adjClose: 45.775001525878906,
        );

        self::assertSame('42.2700', $quote->open);
        self::assertSame('8402.9404', $quote->high);
        self::assertSame('41.0000', $quote->low);
        self::assertSame('45.7751', $quote->close);
        self::assertSame('45.7750', $quote->adjClose);
    }

    #[TestWith([10.0, 12.0, 9.0, 11.0, true], 'cours normaux')]
    #[TestWith([10.0, 10.0, 10.0, 10.0, true], 'cours fixe')]
    #[TestWith([10.0, 10.00001, 9.0, 10.00002, true], 'écart effacé par l\'arrondi')]
    #[TestWith([10.0, 10.5, 9.0, 11.0, false], 'clôture au-dessus du plus haut')]
    #[TestWith([12.5, 12.0, 9.0, 11.0, false], 'ouverture au-dessus du plus haut')]
    #[TestWith([10.0, 12.0, 9.0, 8.0, false], 'clôture sous le plus bas')]
    #[TestWith([8.0, 12.0, 9.0, 11.0, false], 'ouverture sous le plus bas')]
    #[TestWith([10.0, 12.0, 0.0, 11.0, false], 'plus bas nul')]
    public function testVerifieLaCoherenceDesCours(float $open, float $high, float $low, float $close, bool $expected): void
    {
        $quote = new QuoteData(new \DateTimeImmutable('2026-11-20'), $open, $high, $low, $close);

        self::assertSame($expected, $quote->isConsistent());
    }

    #[TestWith([44.4513, 44.4513, 44.4513, 44.4513, 0, false], 'cours fixe sans volume (LVC le 24/10/2025)')]
    #[TestWith([10.0, 10.00001, 9.99999, 10.0, 0, false], 'cours fixe après arrondi, sans volume')]
    #[TestWith([10.0, 10.0, 10.0, 10.0, 150, true], 'cours fixe avec volume')]
    #[TestWith([10.0, 10.0, 10.0, 10.0, null, true], 'cours fixe, volume inconnu')]
    #[TestWith([8072.31, 8168.9, 8057.04, 8154.31, 0, true], 'indice le jour même : cours variés, volume nul')]
    public function testDetecteUneSeanceSansEchange(float $open, float $high, float $low, float $close, ?int $volume, bool $expected): void
    {
        $quote = new QuoteData(new \DateTimeImmutable('2025-10-24'), $open, $high, $low, $close, volume: $volume);

        self::assertSame($expected, $quote->isTraded());
    }
}
