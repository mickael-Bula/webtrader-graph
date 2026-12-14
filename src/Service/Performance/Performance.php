<?php

declare(strict_types=1);

namespace App\Service\Performance;

use App\Service\PlanValuation;

/**
 * Performance d'un plan, telle qu'affichée par la page Performance.
 */
final readonly class Performance
{
    /**
     * @param list<HeldLot>          $heldLots          Des achats les plus récents aux plus anciens
     * @param PlanValuation          $valuation         Plus-values du plan au PRU, pour comparaison
     * @param \DateTimeImmutable     $quoteDate         Séance du dernier cours
     * @param PeriodPerformance|null $periodPerformance Portefeuille face à l'indice ; null si l'historique ne permet pas la comparaison
     */
    public function __construct(
        public SaleReport $report,
        public array $heldLots,
        public PlanValuation $valuation,
        public \DateTimeImmutable $quoteDate,
        public ?PeriodPerformance $periodPerformance = null,
    ) {
    }

    public function heldQuantity(): int
    {
        return array_sum(array_map(static fn (HeldLot $lot): int => $lot->quantity(), $this->heldLots));
    }

    public function heldValue(): float
    {
        return array_sum(array_map(static fn (HeldLot $lot): float => $lot->value(), $this->heldLots));
    }

    /**
     * Gain latent des parts détenues (€). Ajouté au gain des ventes, il donne le même total que les plus-values au PRU.
     */
    public function unrealizedGain(): float
    {
        return array_sum(array_map(static fn (HeldLot $lot): float => $lot->unrealizedGain(), $this->heldLots));
    }
}
