<?php

declare(strict_types=1);

namespace App\Tests\Unit\Strategy\Sale;

use App\Strategy\Sale\SaleDecision;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class SaleDecisionTest extends TestCase
{
    public function testAucuneVente(): void
    {
        $decision = SaleDecision::none();

        self::assertFalse($decision->isSale());
        self::assertSame(0, $decision->soldQuantity);
        self::assertSame(0, $decision->keptQuantity);
        self::assertSame(0, $decision->soldCoreQuantity);
    }

    public function testVenteTotale(): void
    {
        $decision = SaleDecision::total(SaleContextFactory::create(quantity: 39));

        self::assertTrue($decision->isSale());
        self::assertSame(39, $decision->soldQuantity);
        self::assertSame(0, $decision->keptQuantity);
        self::assertSame(0, $decision->soldCoreQuantity);
    }

    public function testVenteTotaleAvecToutLeCore(): void
    {
        $decision = SaleDecision::total(SaleContextFactory::create(quantity: 39, coreQuantity: 100), 100);

        self::assertSame(39, $decision->soldQuantity);
        self::assertSame(100, $decision->soldCoreQuantity);
    }

    public function testVentePartielle(): void
    {
        $decision = SaleDecision::partial(SaleContextFactory::create(quantity: 39), 33);

        self::assertTrue($decision->isSale());
        self::assertSame(33, $decision->soldQuantity);
        self::assertSame(6, $decision->keptQuantity);
        self::assertSame(0, $decision->soldCoreQuantity);
    }

    #[TestWith([-1])]
    #[TestWith([101])]
    public function testRefuseDeVendrePlusDeCoreQueDetenu(int $soldCoreQuantity): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SaleDecision::total(SaleContextFactory::create(coreQuantity: 100), $soldCoreQuantity);
    }

    #[TestWith([0])]
    #[TestWith([39])]
    #[TestWith([40])]
    public function testRefuseUneVentePartielleSansReliquat(int $soldQuantity): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SaleDecision::partial(SaleContextFactory::create(quantity: 39), $soldQuantity);
    }
}
