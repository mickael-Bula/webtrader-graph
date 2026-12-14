<?php

declare(strict_types=1);

namespace App\Service\Performance;

use App\Entity\Execution;
use App\Entity\Instrument;
use App\Entity\Line;
use App\Entity\Portfolio;
use App\Entity\TradingPlan;
use App\Enum\ExecutionSide;
use App\Enum\SaleCategory;
use App\MarketData\MarketDay;
use App\Repository\CashMovementRepository;
use App\Repository\ExecutionRepository;
use App\Repository\LineRepository;
use App\Repository\QuoteRepository;
use App\Service\PlanValuation;
use App\Service\PlanValuator;
use Psr\Clock\ClockInterface;

/**
 * Rassemble les données de la page Performance : ventes, statistiques et lots détenus.
 */
final readonly class PerformanceData
{
    public function __construct(
        private SalePerformanceCalculator $saleCalculator,
        private LineRepository $lineRepository,
        private QuoteRepository $quoteRepository,
        private PlanValuator $planValuator,
        private PeriodPerformanceCalculator $periodCalculator,
        private ExecutionRepository $executionRepository,
        private CashMovementRepository $cashMovementRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return Performance|null null si le véhicule n'est pas encore coté
     */
    public function build(TradingPlan $plan): ?Performance
    {
        $vehicle = $plan->getVehicle();
        $marketDay = null === $vehicle ? null : $this->quoteRepository->findLastMarketDay($vehicle);
        if (null === $marketDay) {
            return null;
        }

        $today = $this->clock->now()->setTime(0, 0);
        $close = (float) $marketDay->vehicle->close;
        $heldLots = array_map(fn (Line $line): HeldLot => $this->heldLot($line, $close, $today), $this->lineRepository->findHeld($plan));
        usort($heldLots, static fn (HeldLot $first, HeldLot $second): int => [$second->buyDate, $second->line->getId()] <=> [$first->buyDate, $first->line->getId()]);

        $valuationDate = max($today, $marketDay->date);
        $valuation = $this->planValuator->valuate($plan, $close, $valuationDate);

        return new Performance(
            new SaleReport($this->saleCalculator->calculate($plan)),
            $heldLots,
            $valuation,
            $marketDay->date,
            $this->periodPerformance($plan, $vehicle, $marketDay, $valuation, $valuationDate),
        );
    }

    /**
     * Compare le portefeuille à l'indice du plan, du début de la période à la dernière séance cotée.
     *
     * @return PeriodPerformance|null null si l'historique ne permet pas la comparaison : pas de cours de l'indice au départ,
     *                                parts détenues sans cotation au départ, ou période sans jour
     */
    private function periodPerformance(TradingPlan $plan, Instrument $vehicle, MarketDay $marketDay, PlanValuation $valuation, \DateTimeImmutable $valuationDate): ?PeriodPerformance
    {
        $portfolio = $plan->getPortfolio() ?? throw new \LogicException('Le plan doit avoir un portefeuille.');
        $startDate = $this->startDate($portfolio, $marketDay->date);
        $startIndex = $this->quoteRepository->findLastClose($vehicle->getUnderlying() ?? $vehicle, $startDate);
        if (null === $startIndex) {
            return null;
        }

        // La valeur de fin compte les mouvements jusqu'à aujourd'hui : un mouvement postérieur à la dernière séance pèse nul
        $flows = array_map(
            static fn (array $flow): array => ['date' => min($flow['date'], $marketDay->date), 'amount' => $flow['amount']],
            $this->cashMovementRepository->findFlowsBetween($portfolio, $startDate, $valuationDate),
        );

        try {
            return $this->periodCalculator->calculate(
                $startDate,
                $this->planValuator->equityAt($portfolio, $startDate),
                $startIndex,
                $marketDay->date,
                $valuation->equity,
                (float) $marketDay->underlying->close,
                $flows,
            );
        } catch (\DomainException) {
            return null;
        }
    }

    /**
     * Clôture de départ de la comparaison : le 31/12 précédent, ou la veille du premier événement du portefeuille
     * (création, premier achat ou vente, premier apport ou retrait) s'il est plus récent.
     */
    private function startDate(Portfolio $portfolio, \DateTimeImmutable $endDate): \DateTimeImmutable
    {
        $events = array_map(
            static fn (\DateTimeImmutable $date): \DateTimeImmutable => new \DateTimeImmutable($date->format('Y-m-d')),
            array_values(array_filter([
                $portfolio->getCreatedAt(),
                $this->executionRepository->findFirstTradeDate($portfolio),
                $this->cashMovementRepository->findFirstValueDate($portfolio),
            ])),
        );

        return max(new \DateTimeImmutable(sprintf('%d-12-31', (int) $endDate->format('Y') - 1)), min($events)->modify('-1 day'));
    }

    private function heldLot(Line $line, float $close, \DateTimeImmutable $today): HeldLot
    {
        $isRemainder = null !== $line->getParentLine();
        $purchase = $this->purchase($line->getParentLine() ?? $line);
        $buyDate = $purchase->getTradeDate() ?? throw new \LogicException("La date d'achat est obligatoire.");

        return new HeldLot(
            $line,
            match (true) {
                $isRemainder => SaleCategory::REMAINDER,
                $line->isCore() => SaleCategory::CORE,
                default => SaleCategory::TRADING,
            },
            $buyDate,
            (float) $purchase->getPrice(),
            $close,
            // Les frais des parts gratuites sont déjà comptés dans la vente de phase 2
            $isRemainder ? 0.0 : (float) $purchase->getFees() * $line->getQuantity() / (int) $purchase->getQuantity(),
            (int) $buyDate->diff($today)->format('%r%a'),
        );
    }

    private function purchase(Line $line): Execution
    {
        foreach ($line->getExecutions() as $execution) {
            if (ExecutionSide::BUY === $execution->getSide()) {
                return $execution;
            }
        }

        throw new \LogicException(sprintf("L'achat de la ligne %d est introuvable.", $line->getId()));
    }
}
