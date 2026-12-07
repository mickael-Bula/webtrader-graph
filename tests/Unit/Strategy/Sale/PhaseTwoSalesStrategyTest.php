<?php

declare(strict_types=1);

namespace App\Tests\Unit\Strategy\Sale;

use App\Enum\Phase;
use App\Strategy\Sale\PhaseTwoSalesStrategy;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PhaseTwoSalesStrategyTest extends TestCase
{
    public function testNeConcerneQueLaPhase2(): void
    {
        $strategy = new PhaseTwoSalesStrategy();

        foreach (Phase::cases() as $phase) {
            self::assertSame(Phase::TWO === $phase, $strategy->supports($phase), $phase->name);
        }
    }

    #[TestWith([10, 20.0, 24.0, 8, 2], 'arrondi au-dessous : 8,3')]
    #[TestWith([39, 19.36, 23.23, 33, 6], 'arrondi au-dessus : 32,5')]
    #[TestWith([10, 20.0, 40.0, 5, 5], 'ouverture bien au-dessus de la cible')]
    #[TestWith([3, 20.0, 24.0, 3, 0], 'plus-value d\'une demi-part : tout est vendu')]
    #[TestWith([2, 20.0, 24.0, 2, 0], 'plus-value inférieure à une demi-part : tout est vendu')]
    #[TestWith([1, 20.0, 24.0, 1, 0], 'une seule part')]
    #[TestWith([1, 20.0, 50.0, 1, 0], 'une seule part dont le cours a plus que doublé')]
    #[TestWith([10, 20.0, 18.0, 10, 0], 'ligne en perte : pas plus que les parts détenues')]
    public function testVendLeCapitalEngageEtConserveLaPlusValue(int $quantity, float $buyPrice, float $sellPrice, int $sold, int $kept): void
    {
        $context = SaleContextFactory::create(phase: Phase::TWO, quantity: $quantity, buyPrice: $buyPrice, sellPrice: $sellPrice, coreQuantity: 100);

        $decision = (new PhaseTwoSalesStrategy())->decide($context);

        self::assertSame($sold, $decision->soldQuantity);
        self::assertSame($kept, $decision->keptQuantity);
        self::assertSame(0, $decision->soldCoreQuantity);
    }
}
