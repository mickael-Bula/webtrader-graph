<?php

declare(strict_types=1);

namespace App\Service\Dashboard;

use App\Entity\Line;
use App\Entity\Portfolio;
use App\Entity\TradingPlan;
use App\Entity\User;
use App\Enum\ExecutionSide;
use App\Repository\LineRepository;
use App\Repository\LogEntryRepository;
use App\Repository\QuoteRepository;
use App\Service\PlanValuator;

/**
 * Rassemble les données du dashboard d'un utilisateur.
 */
final readonly class DashboardData
{
    public function __construct(
        private QuoteRepository $quoteRepository,
        private LineRepository $lineRepository,
        private PlanValuator $planValuator,
        private LogEntryRepository $logEntryRepository,
    ) {
    }

    /**
     * @return Dashboard|null null si l'utilisateur n'a pas encore configuré son portefeuille, ou si son véhicule n'est pas coté
     */
    public function build(User $user): ?Dashboard
    {
        $plan = $this->findPlan($user);
        $vehicle = $plan?->getVehicle();
        $marketDay = null === $vehicle ? null : $this->quoteRepository->findLastMarketDay($vehicle);
        if (null === $plan || null === $marketDay) {
            return null;
        }

        $close = (float) $marketDay->vehicle->close;
        $coreLines = [];
        $tradingLines = [];
        foreach ($this->lineRepository->findHeld($plan) as $line) {
            $heldLine = $this->heldLine($line, $close);
            if ($line->isCore()) {
                $coreLines[] = $heldLine;
            } else {
                $tradingLines[] = $heldLine;
            }
        }

        return new Dashboard(
            $plan,
            $marketDay,
            $this->planValuator->valuate($plan, $close, $marketDay->date),
            new CoreSummary($coreLines),
            $tradingLines,
            $this->lineRepository->findPendingOrders($plan),
            $this->logEntryRepository->findRecentSessions($plan),
        );
    }

    private function findPlan(User $user): ?TradingPlan
    {
        $portfolio = $user->getPortfolios()->first();
        $plan = $portfolio instanceof Portfolio ? $portfolio->getTradingPlans()->first() : null;

        return $plan instanceof TradingPlan ? $plan : null;
    }

    private function heldLine(Line $line, float $close): HeldLine
    {
        // Un reliquat CORE n'a pas d'achat : il a été acheté avec sa ligne d'origine
        $boughtLine = $line->getParentLine() ?? $line;
        foreach ($boughtLine->getExecutions() as $execution) {
            if (ExecutionSide::BUY === $execution->getSide() && null !== $execution->getTradeDate()) {
                return new HeldLine($line, $execution->getTradeDate(), (float) $execution->getPrice(), $close);
            }
        }

        throw new \LogicException(sprintf("L'achat de la ligne %d est introuvable.", $line->getId()));
    }
}
