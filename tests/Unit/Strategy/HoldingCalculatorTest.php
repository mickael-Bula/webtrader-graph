<?php

declare(strict_types=1);

namespace App\Tests\Unit\Strategy;

use App\Enum\ExecutionSide;
use App\Strategy\HoldingCalculator;
use PHPUnit\Framework\TestCase;

final class HoldingCalculatorTest extends TestCase
{
    public function testSansOperationRienNEstDetenu(): void
    {
        $holding = (new HoldingCalculator())->calculate([]);

        self::assertSame(0, $holding->quantity);
        self::assertNull($holding->pru);
        self::assertSame(0.0, $holding->realizedPnl);
    }

    public function testLePruEstLaMoyennePondereeDesAchats(): void
    {
        $holding = (new HoldingCalculator())->calculate([$this->buy(10, 20), $this->buy(30, 24)]);

        self::assertSame(40, $holding->quantity);
        self::assertEqualsWithDelta(23, $holding->pru, 1e-9);
    }

    public function testUneVenteNeChangePasLePru(): void
    {
        $holding = (new HoldingCalculator())->calculate([$this->buy(10, 20), $this->buy(10, 30), $this->sell(5, 35)]);

        self::assertSame(15, $holding->quantity);
        self::assertEqualsWithDelta(25, $holding->pru, 1e-9);
        self::assertEqualsWithDelta(50, $holding->realizedPnl, 1e-9);
    }

    public function testLePruRepartDeZeroApresUneVenteTotale(): void
    {
        $holding = (new HoldingCalculator())->calculate([$this->buy(10, 20), $this->sell(10, 24), $this->buy(5, 30)]);

        self::assertEqualsWithDelta(30, $holding->pru, 1e-9);
        self::assertEqualsWithDelta(40, $holding->realizedPnl, 1e-9);
    }

    public function testLesFraisAugmententLePruEtReduisentLaPlusValue(): void
    {
        $holding = (new HoldingCalculator())->calculate([$this->buy(10, 20, 5), $this->sell(4, 24, 2)]);

        self::assertEqualsWithDelta(20.5, $holding->pru, 1e-9);
        self::assertEqualsWithDelta(4 * 3.5 - 2, $holding->realizedPnl, 1e-9);
    }

    public function testRefuseDeVendrePlusQueLaQuantiteDetenue(): void
    {
        $this->expectException(\DomainException::class);

        (new HoldingCalculator())->calculate([$this->buy(10, 20), $this->sell(11, 24)]);
    }

    /**
     * @return array{side: ExecutionSide, quantity: int, price: float, fees: float}
     */
    private function buy(int $quantity, float $price, float $fees = 0): array
    {
        return ['side' => ExecutionSide::BUY, 'quantity' => $quantity, 'price' => $price, 'fees' => $fees];
    }

    /**
     * @return array{side: ExecutionSide, quantity: int, price: float, fees: float}
     */
    private function sell(int $quantity, float $price, float $fees = 0): array
    {
        return ['side' => ExecutionSide::SELL, 'quantity' => $quantity, 'price' => $price, 'fees' => $fees];
    }
}
