<?php

declare(strict_types=1);

namespace App\Tests\Integration\Strategy;

use App\Enum\Phase;
use App\Strategy\Sale\PhaseFourSalesStrategy;
use App\Strategy\Sale\PhaseOneSalesStrategy;
use App\Strategy\Sale\PhaseThreeSalesStrategy;
use App\Strategy\Sale\PhaseTwoSalesStrategy;
use App\Strategy\Sale\SalesStrategySelector;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SalesStrategySelectorTest extends KernelTestCase
{
    /**
     * @param class-string $expected
     */
    #[TestWith([Phase::ONE, PhaseOneSalesStrategy::class])]
    #[TestWith([Phase::TWO, PhaseTwoSalesStrategy::class])]
    #[TestWith([Phase::THREE, PhaseThreeSalesStrategy::class])]
    #[TestWith([Phase::FOUR, PhaseFourSalesStrategy::class])]
    public function testChoisitLaStrategieDeLaPhase(Phase $phase, string $expected): void
    {
        $selector = self::getContainer()->get(SalesStrategySelector::class);

        self::assertInstanceOf($expected, $selector->select($phase));
    }

    public function testSignaleUnePhaseSansStrategie(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Aucune stratégie de vente pour la phase 2');

        (new SalesStrategySelector([new PhaseOneSalesStrategy()]))->select(Phase::TWO);
    }

    public function testSignaleUnePhaseAvecPlusieursStrategies(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Plusieurs stratégies de vente pour la phase 1');

        (new SalesStrategySelector([new PhaseOneSalesStrategy(), new PhaseOneSalesStrategy()]))->select(Phase::ONE);
    }
}
