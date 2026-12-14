<?php

declare(strict_types=1);

namespace App\Service\Performance;

use App\Entity\Portfolio;
use App\Entity\TradingPlan;
use App\MarketData\MarketDay;
use App\Repository\CashMovementRepository;
use App\Repository\ExecutionRepository;
use App\Repository\QuoteRepository;
use App\Service\PlanValuation;
use App\Service\PlanValuator;

/**
 * Compare le portefeuille d'un plan à son indice, du début de la période à la dernière séance cotée.
 *
 * Partagé par la page Performance et le dashboard, qui disposent déjà de la dernière séance et de la valorisation.
 */
final readonly class PeriodPerformanceBuilder
{
    public function __construct(
        private PeriodPerformanceCalculator $calculator,
        private PlanValuator $planValuator,
        private QuoteRepository $quoteRepository,
        private ExecutionRepository $executionRepository,
        private CashMovementRepository $cashMovementRepository,
    ) {
    }

    /**
     * @param PlanValuation      $valuation     Valorisation du plan, dont la valeur sert de fin de période
     * @param \DateTimeImmutable $valuationDate Date jusqu'à laquelle la valorisation compte les apports et retraits
     *
     * @return PeriodPerformance|null null si l'historique ne permet pas la comparaison : pas de cours de l'indice au départ,
     *                                parts détenues sans cotation au départ, ou période sans jour
     */
    public function build(TradingPlan $plan, MarketDay $marketDay, PlanValuation $valuation, \DateTimeImmutable $valuationDate): ?PeriodPerformance
    {
        $portfolio = $plan->getPortfolio() ?? throw new \LogicException('Le plan doit avoir un portefeuille.');
        $vehicle = $plan->getVehicle() ?? throw new \LogicException('Le plan doit avoir un véhicule.');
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
            return $this->calculator->calculate(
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
}
