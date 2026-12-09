<?php

declare(strict_types=1);

namespace App\Service\Dashboard;

/**
 * Synthèse des lignes CORE détenues par un plan.
 *
 * Le PRU est la moyenne des prix d'achat des parts encore détenues. Il diffère du PRU fiscal du plan, que les ventes ne
 * modifient pas.
 */
final readonly class CoreSummary
{
    /**
     * @param list<HeldLine> $lines
     */
    public function __construct(
        public array $lines,
    ) {
    }

    public function isEmpty(): bool
    {
        return [] === $this->lines;
    }

    public function quantity(): int
    {
        return array_sum(array_map(static fn (HeldLine $line): int => $line->quantity(), $this->lines));
    }

    public function pru(): ?float
    {
        $quantity = $this->quantity();

        return 0 === $quantity ? null : $this->cost() / $quantity;
    }

    public function value(): float
    {
        return array_sum(array_map(static fn (HeldLine $line): float => $line->value(), $this->lines));
    }

    public function unrealizedPnl(): float
    {
        return $this->value() - $this->cost();
    }

    public function unrealizedPnlPercent(): ?float
    {
        $cost = $this->cost();

        return 0.0 === $cost ? null : $this->unrealizedPnl() / $cost * 100;
    }

    private function cost(): float
    {
        return array_sum(array_map(static fn (HeldLine $line): float => $line->cost(), $this->lines));
    }
}
