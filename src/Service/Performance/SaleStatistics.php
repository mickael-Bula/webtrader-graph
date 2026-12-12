<?php

declare(strict_types=1);

namespace App\Service\Performance;

/**
 * Totaux et moyennes d'un ensemble de ventes.
 *
 * La performance et la durée sont des moyennes par part vendue : une petite vente, par exemple la fin d'une ligne CORE,
 * n'y pèse pas autant qu'une ligne entière. Le gain moyen et le taux de réussite se comptent par vente.
 */
final readonly class SaleStatistics
{
    /**
     * @param list<SalePerformance> $sales
     */
    public function __construct(
        private array $sales,
    ) {
    }

    public function count(): int
    {
        return \count($this->sales);
    }

    public function winningCount(): int
    {
        return \count(array_filter($this->sales, static fn (SalePerformance $sale): bool => $sale->isWinning()));
    }

    /**
     * Part des ventes gagnantes (%) ; null sans vente.
     */
    public function winningPercent(): ?float
    {
        return [] === $this->sales ? null : $this->winningCount() / $this->count() * 100;
    }

    /**
     * Nombre de parts vendues.
     */
    public function quantity(): int
    {
        return array_sum(array_map(static fn (SalePerformance $sale): int => $sale->quantity, $this->sales));
    }

    /**
     * Somme des gains, frais compris (€).
     */
    public function totalGain(): float
    {
        return $this->sum(static fn (SalePerformance $sale): float => $sale->gain());
    }

    /**
     * Indique si le total est négatif alors que toutes les ventes sont gagnantes : ce n'est que l'écart d'arrondi des ventes
     * de phase 2, et non une perte.
     */
    public function isRoundingGap(): bool
    {
        return $this->totalGain() < 0 && $this->winningCount() === $this->count();
    }

    /**
     * Frais d'achat et de vente déjà déduits des gains (€).
     */
    public function totalFees(): float
    {
        return $this->sum(static fn (SalePerformance $sale): float => $sale->purchaseFees + $sale->saleFees);
    }

    /**
     * Parts gratuites laissées par les ventes de phase 2, qu'elles aient été vendues depuis ou non.
     */
    public function freeShares(): int
    {
        return array_sum(array_map(static fn (SalePerformance $sale): int => $sale->freeShares, $this->sales));
    }

    /**
     * Gain moyen d'une vente (€) ; null sans vente. Il n'a de sens qu'au sein d'une catégorie : une vente de phase 2 ne
     * vise qu'à récupérer le capital.
     */
    public function averageGain(): ?float
    {
        return [] === $this->sales ? null : $this->totalGain() / $this->count();
    }

    /**
     * Hausse moyenne d'une part vendue, hors frais (%) ; null sans vente.
     */
    public function averagePricePerformance(): ?float
    {
        return $this->averagePerShare(static fn (SalePerformance $sale): float => $sale->pricePerformance());
    }

    /**
     * Durée moyenne de détention d'une part vendue (jours) ; null sans vente.
     */
    public function averageHoldingDays(): ?float
    {
        return $this->averagePerShare(static fn (SalePerformance $sale): float => $sale->holdingDays());
    }

    /**
     * @param \Closure(SalePerformance): float $value
     */
    private function averagePerShare(\Closure $value): ?float
    {
        $quantity = $this->quantity();

        return 0 === $quantity ? null : $this->sum(static fn (SalePerformance $sale): float => $sale->quantity * $value($sale)) / $quantity;
    }

    /**
     * @param \Closure(SalePerformance): float $value
     */
    private function sum(\Closure $value): float
    {
        return (float) array_sum(array_map($value, $this->sales));
    }
}
