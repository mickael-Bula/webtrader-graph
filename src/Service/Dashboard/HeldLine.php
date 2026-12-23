<?php

declare(strict_types=1);

namespace App\Service\Dashboard;

use App\Entity\Line;

/**
 * Ligne détenue, valorisée à la dernière clôture du véhicule.
 */
final readonly class HeldLine
{
    /**
     * @param \DateTimeImmutable $buyDate      Séance de l'achat ; pour un reliquat CORE, celle de sa ligne d'origine
     * @param float              $buyPrice     Prix d'achat d'une part ; pour un reliquat CORE, celui de sa ligne d'origine
     * @param ExpectedSale|null  $expectedSale Parts à revendre à la cible ; null pour une ligne sans cible
     */
    public function __construct(
        public Line $line,
        public \DateTimeImmutable $buyDate,
        public float $buyPrice,
        public float $close,
        public ?ExpectedSale $expectedSale = null,
    ) {
    }

    public function quantity(): int
    {
        return $this->line->getQuantity();
    }

    public function cost(): float
    {
        return $this->quantity() * $this->buyPrice;
    }

    public function value(): float
    {
        return $this->quantity() * $this->close;
    }

    public function unrealizedPnl(): float
    {
        return $this->value() - $this->cost();
    }

    public function unrealizedPnlPercent(): float
    {
        return ($this->close / $this->buyPrice - 1) * 100;
    }
}
