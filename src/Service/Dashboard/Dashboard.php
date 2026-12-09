<?php

declare(strict_types=1);

namespace App\Service\Dashboard;

use App\Entity\Line;
use App\Entity\TradingPlan;
use App\MarketData\MarketDay;
use App\Service\PlanValuation;

/**
 * Situation d'un plan à la dernière séance, telle qu'affichée par le dashboard.
 */
final readonly class Dashboard
{
    /**
     * @param list<HeldLine> $tradingLines  Lignes de trading détenues, des plus récentes aux plus anciennes
     * @param list<Line>     $pendingOrders Ordres d'achat en attente, du seuil le plus haut au plus bas
     */
    public function __construct(
        public TradingPlan $plan,
        public MarketDay $marketDay,
        public PlanValuation $valuation,
        public CoreSummary $core,
        public array $tradingLines,
        public array $pendingOrders,
    ) {
    }

    public function heldLineCount(): int
    {
        return \count($this->core->lines) + \count($this->tradingLines);
    }

    /**
     * Plus-value latente rapportée au coût des parts détenues, au PRU du plan (%).
     */
    public function unrealizedPnlPercent(): ?float
    {
        $cost = $this->valuation->quantity * ($this->valuation->pru ?? 0.0);

        return $cost > 0 ? $this->valuation->unrealizedPnl / $cost * 100 : null;
    }
}
