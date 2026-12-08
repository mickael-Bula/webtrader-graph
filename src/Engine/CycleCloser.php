<?php

declare(strict_types=1);

namespace App\Engine;

use App\Entity\Cycle;
use App\Entity\TradingPlan;
use App\Enum\CycleStatus;
use App\Enum\LogAction;
use App\Enum\LogContext;
use App\MarketData\MarketDay;
use App\Repository\CycleRepository;
use App\Service\TradeLogger;

/**
 * Clôture les cycles qui n'ont plus rien à acheter ni à vendre. Un cycle clôturé peut garder des lignes CORE.
 */
final readonly class CycleCloser
{
    public function __construct(
        private CycleRepository $cycleRepository,
        private TradeLogger $tradeLogger,
    ) {
    }

    /**
     * Appeler flush() avant, pour tenir compte des achats et des ventes de la séance, et après, pour enregistrer les clôtures.
     *
     * @return list<Cycle> Cycles clôturés
     */
    public function close(TradingPlan $plan, MarketDay $marketDay): array
    {
        $cycles = $this->cycleRepository->findCompleted($plan);
        foreach ($cycles as $cycle) {
            $cycle
                ->setStatus(CycleStatus::CLOSED)
                ->setIsActive(false)
                ->setClosedOn($marketDay->date);

            $message = sprintf('Cycle clôturé (plus haut de %s)', number_format((float) $cycle->getReferenceHigh(), 2, ',', ' '));
            $this->tradeLogger->log(LogAction::POSITION_CLEANUP, $message, $cycle, LogContext::CLOSED, $marketDay->date);
        }

        return $cycles;
    }
}
