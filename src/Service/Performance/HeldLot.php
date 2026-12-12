<?php

declare(strict_types=1);

namespace App\Service\Performance;

use App\Entity\Line;
use App\Enum\SaleCategory;

/**
 * Parts encore détenues d'une ligne, avec le gain qu'elles donneraient au dernier cours, avant frais de vente.
 *
 * Le coût suit les règles des ventes : des parts gratuites n'en ont pas. Le gain d'un reliquat diffère donc de celui de
 * l'onglet des positions, calculé depuis le prix d'achat d'origine.
 */
final readonly class HeldLot
{
    /**
     * @param \DateTimeImmutable $buyDate      Date de l'achat ; pour des parts gratuites, celle de leur ligne d'origine
     * @param float              $buyPrice     Prix d'achat d'une part (€) ; pour des parts gratuites, celui de leur ligne d'origine
     * @param float              $close        Dernier cours d'une part (€)
     * @param float              $purchaseFees Part des frais d'achat qui revient aux parts détenues (€)
     * @param int                $holdingDays  Jours de calendrier depuis l'achat
     */
    public function __construct(
        public Line $line,
        public SaleCategory $category,
        public \DateTimeImmutable $buyDate,
        public float $buyPrice,
        public float $close,
        public float $purchaseFees,
        public int $holdingDays,
    ) {
    }

    public function quantity(): int
    {
        return $this->line->getQuantity();
    }

    public function value(): float
    {
        return $this->quantity() * $this->close;
    }

    /**
     * Valeur au dernier cours, moins le coût et les frais d'achat (€).
     */
    public function unrealizedGain(): float
    {
        $cost = SaleCategory::REMAINDER === $this->category ? 0.0 : $this->quantity() * $this->buyPrice;

        return $this->value() - $cost - $this->purchaseFees;
    }

    /**
     * Hausse du prix d'une part depuis l'achat, hors frais (%).
     */
    public function pricePerformance(): float
    {
        return ($this->close / $this->buyPrice - 1) * 100;
    }
}
