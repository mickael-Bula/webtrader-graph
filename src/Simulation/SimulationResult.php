<?php

declare(strict_types=1);

namespace App\Simulation;

use App\Enum\ExecutionSide;

/**
 * Résultat d'une simulation : situation à chaque clôture, achats et ventes.
 */
final readonly class SimulationResult
{
    /**
     * $points : une situation par séance simulée. $trades : ordres exécutés ; la vente de parts CORE est un ordre à part.
     * Les deux par ordre chronologique. $refusedDayCount : séances où un achat a été refusé faute de trésorerie.
     *
     * @param list<SimulationPoint>                                                                                $points
     * @param list<array{side: ExecutionSide, quantity: int, price: float, fees: float, date: \DateTimeImmutable}> $trades
     */
    public function __construct(
        public array $points,
        public array $trades,
        public int $refusedDayCount,
    ) {
    }

    public function buyCount(): int
    {
        return \count(array_filter($this->trades, static fn (array $trade): bool => ExecutionSide::BUY === $trade['side']));
    }

    public function saleCount(): int
    {
        return \count($this->trades) - $this->buyCount();
    }

    /**
     * Frais de courtage payés (€).
     */
    public function fees(): float
    {
        return array_sum(array_column($this->trades, 'fees'));
    }
}
