<?php

declare(strict_types=1);

namespace App\Service\Dashboard;

use App\Entity\Cycle;
use App\Enum\CycleStatus;

/**
 * Stratégie active, telle qu'affichée par la card du dashboard, dans ses deux vues : positions en cours et ordres en attente.
 *
 * Les écarts se calculent sur le véhicule, qui déclenche les achats et les ventes (décision D3), en % de son dernier cours.
 * Les lignes CORE sont exclues, comme sur le graphique.
 */
final readonly class ActiveStrategy
{
    public const HELD = 'held';
    public const PENDING = 'pending';

    public function __construct(
        private Dashboard $dashboard,
    ) {
    }

    /**
     * Vue affichée par défaut : les positions en cours s'il y en a, sinon les ordres en attente.
     */
    public function defaultView(): string
    {
        return [] === $this->dashboard->tradingLines ? self::PENDING : self::HELD;
    }

    /**
     * Cible de revente de chaque ligne de trading détenue.
     *
     * @return list<StrategyRow>
     */
    public function heldRows(): array
    {
        $rows = [];
        foreach ($this->dashboard->tradingLines as $held) {
            $target = $this->toFloat($held->line->getVehicleSellTarget());
            $rows[] = new StrategyRow(
                $this->label('Cible', $held->line->getRank()),
                $target,
                null === $target ? null : $this->gapPercent($target - $this->vehicleClose()),
                $this->toFloat($held->line->getUnderlyingSellTarget()),
                $held->buyPrice,
                $held->buyDate,
                $held->expectedSale,
            );
        }

        return $rows;
    }

    /**
     * Limite d'achat de chaque ordre en attente.
     *
     * @return list<StrategyRow>
     */
    public function pendingRows(): array
    {
        $rows = [];
        foreach ($this->dashboard->pendingOrders as $order) {
            $limit = $this->toFloat($order->getVehicleBuyLimit());
            $rows[] = new StrategyRow(
                $this->label('Achat', $order->getRank()),
                $limit,
                null === $limit ? null : $this->gapPercent($this->vehicleClose() - $limit),
                $this->toFloat($order->getUnderlyingBuyLimit()),
            );
        }

        return $rows;
    }

    /**
     * Plus haut de référence du prochain cycle, sur le sous-jacent (points).
     */
    public function lastHigh(): ?float
    {
        return $this->toFloat($this->nextCycle()?->getReferenceHigh());
    }

    /**
     * Plus haut de référence du prochain cycle, sur le véhicule (€), s'il est connu.
     */
    public function lastHighVehicle(): ?float
    {
        return $this->toFloat($this->nextCycle()?->getReferenceHighVehicle());
    }

    /**
     * Niveau d'entrée de la stratégie en cours : prix du sous-jacent du rang 1 de son cycle (points).
     */
    public function entryLevel(): ?float
    {
        return $this->toFloat($this->currentCycle()?->getEntrypoint());
    }

    /**
     * Date d'entrée de la stratégie en cours : séance du plus ancien achat de son cycle.
     */
    public function entryDate(): ?\DateTimeImmutable
    {
        $cycle = $this->currentCycle();
        $date = null;
        foreach ($this->dashboard->tradingLines as $held) {
            if ($held->line->getCycle() === $cycle && (null === $date || $held->buyDate < $date)) {
                $date = $held->buyDate;
            }
        }

        return $date;
    }

    /**
     * Cycle de la ligne de trading détenue la plus récente.
     */
    private function currentCycle(): ?Cycle
    {
        return ($this->dashboard->tradingLines[0] ?? null)?->line->getCycle();
    }

    private function nextCycle(): ?Cycle
    {
        foreach ($this->dashboard->plan->getCycles() as $cycle) {
            if (CycleStatus::WAITING === $cycle->getStatus()) {
                return $cycle;
            }
        }

        return null;
    }

    private function vehicleClose(): float
    {
        return (float) $this->dashboard->marketDay->vehicle->close;
    }

    /**
     * @param float $distance Écart en € avec le dernier cours, positif tant que le niveau n'est pas atteint
     */
    private function gapPercent(float $distance): float
    {
        return $distance / $this->vehicleClose() * 100;
    }

    private function label(string $prefix, ?int $rank): string
    {
        return null === $rank ? $prefix : sprintf('%s R%d', $prefix, $rank);
    }

    private function toFloat(?string $value): ?float
    {
        return null === $value ? null : (float) $value;
    }
}
