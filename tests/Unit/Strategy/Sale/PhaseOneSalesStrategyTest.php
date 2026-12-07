<?php

declare(strict_types=1);

namespace App\Tests\Unit\Strategy\Sale;

use App\Enum\Phase;
use App\Strategy\Sale\PhaseOneSalesStrategy;
use PHPUnit\Framework\TestCase;

final class PhaseOneSalesStrategyTest extends TestCase
{
    public function testNeConcerneQueLaPhase1(): void
    {
        $strategy = new PhaseOneSalesStrategy();

        foreach (Phase::cases() as $phase) {
            self::assertSame(Phase::ONE === $phase, $strategy->supports($phase), $phase->name);
        }
    }

    public function testNeVendRien(): void
    {
        $decision = (new PhaseOneSalesStrategy())->decide(SaleContextFactory::create(phase: Phase::ONE));

        self::assertFalse($decision->isSale());
        self::assertSame(0, $decision->keptQuantity);
        self::assertSame(0, $decision->soldCoreQuantity);
    }
}
