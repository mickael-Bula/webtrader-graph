<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\FeeSplitter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FeeSplitterTest extends TestCase
{
    /**
     * @param list<int>   $quantities
     * @param list<float> $expected
     */
    #[DataProvider('splits')]
    public function testRepartitLesFraisSelonLesParts(float $fees, array $quantities, array $expected): void
    {
        $shares = (new FeeSplitter())->split($fees, $quantities);

        self::assertEqualsWithDelta($expected, $shares, 1e-9);
        self::assertEqualsWithDelta($fees, array_sum($shares), 1e-9);
    }

    /**
     * @return iterable<string, array{float, list<int>, list<float>}>
     */
    public static function splits(): iterable
    {
        yield 'une seule ligne' => [1.90, [100], [1.90]];
        yield 'deux lignes inégales' => [1.90, [50, 70], [0.79, 1.11]];
        // Arrondir chaque part à 0,01 € en répartirait 0,07 € sur 0,04 € : la dernière ligne serait négative
        yield 'huit lignes, arrondi par excès' => [0.04, [1, 1, 1, 1, 1, 1, 1, 1], [0.01, 0.0, 0.01, 0.0, 0.01, 0.0, 0.01, 0.0]];
        yield 'frais nuls' => [0.0, [3, 5], [0.0, 0.0]];
    }

    public function testAucuneLigneNEstNegative(): void
    {
        $splitter = new FeeSplitter();

        for ($lines = 2; $lines <= 12; ++$lines) {
            foreach ([0.01, 0.04, 0.07, 1.90, 2.45, 9.99] as $fees) {
                $shares = $splitter->split($fees, array_fill(0, $lines, 1));

                self::assertSame([], array_filter($shares, static fn (float $share): bool => $share < 0), sprintf('%d lignes, %.2f € de frais', $lines, $fees));
                self::assertEqualsWithDelta($fees, array_sum($shares), 1e-9);
            }
        }
    }

    public function testRefuseUnOrdreSansPart(): void
    {
        $this->expectExceptionObject(new \InvalidArgumentException("L'ordre doit porter sur au moins une part."));

        (new FeeSplitter())->split(1.0, []);
    }

    public function testRefuseDesFraisNegatifs(): void
    {
        $this->expectExceptionObject(new \InvalidArgumentException('Les frais ne peuvent pas être négatifs.'));

        (new FeeSplitter())->split(-1.0, [10]);
    }
}
