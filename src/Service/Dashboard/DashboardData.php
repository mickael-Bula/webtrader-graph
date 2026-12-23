<?php

declare(strict_types=1);

namespace App\Service\Dashboard;

use App\Broker\BrokerageFeeCalculator;
use App\Broker\BrokerOrderStateResolver;
use App\Broker\OrderPlacement;
use App\Entity\Line;
use App\Entity\Portfolio;
use App\Entity\TradingPlan;
use App\Entity\User;
use App\Enum\BrokerOrderState;
use App\Enum\ExecutionSide;
use App\Enum\LineStatus;
use App\Enum\Phase;
use App\Repository\LineRepository;
use App\Repository\LogEntryRepository;
use App\Repository\QuoteRepository;
use App\Service\ManualTrade;
use App\Service\Performance\PeriodPerformanceBuilder;
use App\Service\PlanValuator;
use Psr\Clock\ClockInterface;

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
        private BrokerOrderStateResolver $brokerOrderStateResolver,
        private OrderPlacement $orderPlacement,
        private ClockInterface $clock,
        private ManualTrade $manualTrade,
        private BrokerageFeeCalculator $feeCalculator,
        private PeriodPerformanceBuilder $periodPerformanceBuilder,
        private SaleForecaster $saleForecaster,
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
        // Valorisé à la dernière clôture, mais avec les apports et retraits jusqu'à aujourd'hui : un mouvement saisi après
        // la dernière séance cotée compte tout de suite, comme dans la page Espèces et la limite de retrait
        $valuationDate = max($this->clock->now()->setTime(0, 0), $marketDay->date);
        $valuation = $this->planValuator->valuate($plan, $close, $valuationDate);

        $coreLines = [];
        $tradingLines = [];
        foreach ($this->lineRepository->findHeld($plan) as $line) {
            $heldLine = $this->heldLine($plan, $line, $close, $valuation->phase, $valuationDate);
            if ($line->isCore()) {
                $coreLines[] = $heldLine;
            } else {
                $tradingLines[] = $heldLine;
            }
        }

        $pendingOrders = $this->lineRepository->findPendingOrders($plan);
        $brokerOrders = $this->brokerOrders($plan, $pendingOrders);
        $ordersToCancel = array_map(
            static fn (BrokerOrder $order): Line => $order->line,
            array_filter($brokerOrders, static fn (BrokerOrder $order): bool => BrokerOrderState::TO_CANCEL === $order->state),
        );

        return new Dashboard(
            $plan,
            $marketDay,
            $valuation,
            new CoreSummary($coreLines),
            $tradingLines,
            $pendingOrders,
            $this->logEntryRepository->findRecentSessions($plan),
            $brokerOrders,
            $this->orderPlacement->defaultExpiry(),
            $this->feeCalculator->estimate($pendingOrders, $ordersToCancel),
            $this->periodPerformanceBuilder->build($plan, $marketDay, $valuation, $valuationDate),
        );
    }

    /**
     * Ordres à annuler chez le courtier, puis ordres en attente, avec leur état au jour d'aujourd'hui.
     *
     * @param list<Line> $pendingOrders
     *
     * @return list<BrokerOrder>
     */
    private function brokerOrders(TradingPlan $plan, array $pendingOrders): array
    {
        $today = $this->clock->now()->setTime(0, 0);
        $orders = [];
        foreach ($this->lineRepository->findPlacedOrders($plan) as $line) {
            if (LineStatus::CANCELLED === $line->getStatus() && BrokerOrderState::TO_CANCEL === $this->brokerOrderStateResolver->resolve($line, $today)) {
                $orders[] = new BrokerOrder($line, BrokerOrderState::TO_CANCEL);
            }
        }
        foreach ($pendingOrders as $line) {
            $state = $this->brokerOrderStateResolver->resolve($line, $today);
            if (null !== $state) {
                $orders[] = new BrokerOrder($line, $state, $this->manualTrade->canWithdraw($line));
            }
        }

        return $orders;
    }

    /**
     * Plan de l'utilisateur : le premier de son premier portefeuille.
     */
    public function findPlan(User $user): ?TradingPlan
    {
        $portfolio = $user->getPortfolios()->first();
        $plan = $portfolio instanceof Portfolio ? $portfolio->getTradingPlans()->first() : null;

        return $plan instanceof TradingPlan ? $plan : null;
    }

    private function heldLine(TradingPlan $plan, Line $line, float $close, Phase $phase, \DateTimeImmutable $valuationDate): HeldLine
    {
        // Un reliquat CORE n'a pas d'achat : il a été acheté avec sa ligne d'origine
        $boughtLine = $line->getParentLine() ?? $line;
        foreach ($boughtLine->getExecutions() as $execution) {
            if (ExecutionSide::BUY === $execution->getSide() && null !== $execution->getTradeDate()) {
                $buyPrice = (float) $execution->getPrice();

                return new HeldLine(
                    $line,
                    $execution->getTradeDate(),
                    $buyPrice,
                    $close,
                    $this->saleForecaster->forecast($plan, $line, $buyPrice, $close, $phase, $valuationDate),
                );
            }
        }

        throw new \LogicException(sprintf("L'achat de la ligne %d est introuvable.", $line->getId()));
    }
}
