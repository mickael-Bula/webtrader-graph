<?php

declare(strict_types=1);

namespace App\Tests\Unit\Strategy;

use App\Strategy\GridCalculator;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class GridCalculatorTest extends TestCase
{
    /**
     * @param array<int, float> $expected
     */
    #[TestWith([8000.0, 1, 3, [1 => 7760.0, 2 => 7680.0, 3 => 7600.0]], 'palier de 1 % : -3, -4 et -5 %')]
    #[TestWith([8000.0, 2, 3, [1 => 7520.0, 2 => 7360.0, 3 => 7200.0]], 'palier de 2 % : -6, -8 et -10 %')]
    #[TestWith([8000.0, 3, 3, [1 => 7280.0, 2 => 7040.0, 3 => 6800.0]], 'palier de 3 % : -9, -12 et -15 %')]
    #[TestWith([8000.0, 2, 1, [1 => 7520.0]], 'une seule ligne : toujours à -6 %')]
    #[TestWith([8402.9404, 2, 3, [1 => 7898.76, 2 => 7730.71, 3 => 7562.65]], 'arrondi à 2 décimales')]
    public function testCalculeLeSeuilDeChaqueLigne(float $high, int $spread, int $lineCount, array $expected): void
    {
        self::assertSame($expected, (new GridCalculator())->calculate($high, $spread, $lineCount));
    }

    public function testRefuseUnPlusHautNul(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new GridCalculator())->calculate(0, 2, 3);
    }
}
