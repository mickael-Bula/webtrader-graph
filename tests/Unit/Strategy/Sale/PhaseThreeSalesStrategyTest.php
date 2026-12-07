<?php

declare(strict_types=1);

namespace App\Tests\Unit\Strategy\Sale;

use App\Enum\Phase;
use App\Strategy\Sale\PhaseThreeSalesStrategy;
use PHPUnit\Framework\TestCase;

final class PhaseThreeSalesStrategyTest extends TestCase
{
    public function testNeConcerneQueLaPhase3(): void
    {
        $strategy = new PhaseThreeSalesStrategy();

        foreach (Phase::cases() as $phase) {
            self::assertSame(Phase::THREE === $phase, $strategy->supports($phase), $phase->name);
        }
    }

    public function testVendTouteLaLigneSansToucherAuCore(): void
    {
        $context = SaleContextFactory::create(phase: Phase::THREE, quantity: 39, coreQuantity: 100);

        $decision = (new PhaseThreeSalesStrategy())->decide($context);

        self::assertSame(39, $decision->soldQuantity);
        self::assertSame(0, $decision->keptQuantity);
        self::assertSame(0, $decision->soldCoreQuantity);
    }
}
