<?php

declare(strict_types=1);

namespace App\Tests\Unit\Strategy;

use App\Enum\Phase;
use App\Strategy\PhaseResolver;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PhaseResolverTest extends TestCase
{
    #[TestWith([0.0, Phase::ONE])]
    #[TestWith([24.99, Phase::ONE])]
    #[TestWith([25.0, Phase::TWO])]
    #[TestWith([49.99, Phase::TWO])]
    #[TestWith([50.0, Phase::THREE])]
    #[TestWith([74.99, Phase::THREE])]
    #[TestWith([75.0, Phase::FOUR])]
    #[TestWith([120.0, Phase::FOUR])]
    public function testDetermineLaPhase(float $exposurePercent, Phase $expected): void
    {
        self::assertSame($expected, (new PhaseResolver())->resolve($exposurePercent, [25, 50, 75]));
    }

    public function testTientCompteDesSeuilsDuPlan(): void
    {
        self::assertSame(Phase::TWO, (new PhaseResolver())->resolve(30, [30, 60, 90]));
        self::assertSame(Phase::THREE, (new PhaseResolver())->resolve(75, [30, 60, 90]));
    }

    /**
     * @param list<int> $thresholds
     */
    #[TestWith([[25, 50]], 'seuil manquant')]
    #[TestWith([[25, 75, 50]], 'seuils en désordre')]
    #[TestWith([[25, 25, 75]], 'seuils égaux')]
    public function testRefuseDesSeuilsInvalides(array $thresholds): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new PhaseResolver())->resolve(30, $thresholds);
    }
}
