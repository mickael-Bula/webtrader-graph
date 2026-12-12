<?php

declare(strict_types=1);

namespace App\Service\Performance;

use App\Enum\Phase;
use App\Enum\SaleCategory;

/**
 * Ventes d'un plan, avec leurs statistiques d'ensemble et par groupe. Un groupe sans vente n'apparaît pas.
 */
final readonly class SaleReport
{
    /**
     * @param list<SalePerformance> $sales
     */
    public function __construct(
        public array $sales,
    ) {
    }

    public function overall(): SaleStatistics
    {
        return new SaleStatistics($this->sales);
    }

    /**
     * @return list<SaleGroup> Dans l'ordre de SaleCategory
     */
    public function byCategory(): array
    {
        $groups = [];
        foreach (SaleCategory::cases() as $category) {
            $groups[$category->label()] = $this->filter(static fn (SalePerformance $sale): bool => $category === $sale->category);
        }

        return $this->groups($groups);
    }

    /**
     * @return list<SaleGroup> De la phase 1, possible pour une vente hors stratégie, à la phase 4
     */
    public function byPhase(): array
    {
        $groups = [];
        foreach (Phase::cases() as $phase) {
            $groups[sprintf('Phase %d', $phase->value)] = $this->filter(static fn (SalePerformance $sale): bool => $phase === $sale->sale->getPhase());
        }

        return $this->groups($groups);
    }

    /**
     * @return list<SaleGroup> Selon la date de vente, de l'année la plus récente à la plus ancienne
     */
    public function byYear(): array
    {
        return $this->byPeriod('Y', 'Y');
    }

    /**
     * @return list<SaleGroup> Selon la date de vente, du mois le plus récent au plus ancien
     */
    public function byMonth(): array
    {
        return $this->byPeriod('Y-m', 'm/Y');
    }

    /**
     * @param string $sortFormat  Format de date dont l'ordre alphabétique est l'ordre chronologique
     * @param string $labelFormat Format de date affiché
     *
     * @return list<SaleGroup>
     */
    private function byPeriod(string $sortFormat, string $labelFormat): array
    {
        $periods = [];
        foreach ($this->sales as $sale) {
            $periods[$sale->saleDate->format($sortFormat)][] = $sale;
        }
        krsort($periods);

        return array_map(
            static fn (array $sales): SaleGroup => new SaleGroup($sales[0]->saleDate->format($labelFormat), new SaleStatistics($sales)),
            array_values($periods),
        );
    }

    /**
     * @param \Closure(SalePerformance): bool $condition
     *
     * @return list<SalePerformance>
     */
    private function filter(\Closure $condition): array
    {
        return array_values(array_filter($this->sales, $condition));
    }

    /**
     * @param array<string, list<SalePerformance>> $groups Ventes indexées par le libellé de leur groupe
     *
     * @return list<SaleGroup>
     */
    private function groups(array $groups): array
    {
        $result = [];
        foreach ($groups as $label => $sales) {
            if ([] !== $sales) {
                $result[] = new SaleGroup($label, new SaleStatistics($sales));
            }
        }

        return $result;
    }
}
