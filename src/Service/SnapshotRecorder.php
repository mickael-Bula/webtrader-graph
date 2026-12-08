<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Portfolio;
use App\Entity\PortfolioSnapshot;
use App\Entity\TradingPlan;
use App\Entity\TradingPlanSnapshot;
use App\MarketData\MarketDay;
use App\Repository\PortfolioSnapshotRepository;
use App\Repository\QuoteRepository;
use App\Repository\TradingPlanSnapshotRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Enregistre la valeur d'un plan et de son portefeuille à la clôture d'une séance.
 *
 * Une seule valorisation est conservée par séance : la dernière remplace les précédentes.
 */
final readonly class SnapshotRecorder
{
    /** Valeur maximale acceptée par la base */
    private const MAX_PERCENT = 999.99;

    public function __construct(
        private PlanValuator $planValuator,
        private QuoteRepository $quoteRepository,
        private TradingPlanSnapshotRepository $tradingPlanSnapshotRepository,
        private PortfolioSnapshotRepository $portfolioSnapshotRepository,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Appeler flush() avant, pour tenir compte des opérations de la séance, et après, pour enregistrer les valorisations.
     */
    public function record(TradingPlan $plan, MarketDay $marketDay): void
    {
        $portfolio = $plan->getPortfolio() ?? throw new \LogicException('Le plan doit avoir un portefeuille.');
        $valuation = $this->planValuator->valuate($plan, (float) $marketDay->vehicle->close, $marketDay->date);

        $this->recordPlan($plan, $valuation, $marketDay->date);
        $this->recordPortfolio($portfolio, [$valuation, ...$this->valuateOtherPlans($portfolio, $plan, $marketDay->date)], $marketDay->date);
    }

    /**
     * @return list<PlanValuation>
     */
    private function valuateOtherPlans(Portfolio $portfolio, TradingPlan $recordedPlan, \DateTimeImmutable $date): array
    {
        $valuations = [];
        foreach ($portfolio->getTradingPlans() as $plan) {
            $vehicle = $plan->getVehicle();
            $close = $plan === $recordedPlan || null === $vehicle ? null : $this->quoteRepository->findLastClose($vehicle, $date);

            // Un véhicule encore jamais coté ne peut pas avoir été acheté
            if (null !== $close) {
                $valuations[] = $this->planValuator->valuate($plan, $close, $date);
            }
        }

        return $valuations;
    }

    private function recordPlan(TradingPlan $plan, PlanValuation $valuation, \DateTimeImmutable $date): void
    {
        $snapshot = $this->tradingPlanSnapshotRepository->findOneBy(['tradingPlan' => $plan, 'snapshotDate' => $date])
            ?? (new TradingPlanSnapshot())->setTradingPlan($plan)->setSnapshotDate($date);

        $snapshot
            ->setAllocationPercent($plan->getAllocationPercent())
            ->setExposureValue($this->decimal($valuation->exposureValue))
            ->setExposurePercent($this->percent($valuation->exposurePercent))
            ->setUnrealizedPnl($this->decimal($valuation->unrealizedPnl))
            ->setRealizedPnlCumulative($this->decimal($valuation->realizedPnl))
            ->setCoreValue($this->decimal($valuation->coreValue))
            ->setPhase($valuation->phase);

        $this->entityManager->persist($snapshot);
    }

    /**
     * @param non-empty-list<PlanValuation> $valuations Valorisation de chaque plan du portefeuille
     */
    private function recordPortfolio(Portfolio $portfolio, array $valuations, \DateTimeImmutable $date): void
    {
        $exposureValue = $unrealizedPnl = $realizedPnl = $coreValue = 0.0;
        foreach ($valuations as $valuation) {
            $exposureValue += $valuation->exposureValue;
            $unrealizedPnl += $valuation->unrealizedPnl;
            $realizedPnl += $valuation->realizedPnl;
            $coreValue += $valuation->coreValue;
        }

        $snapshot = $this->portfolioSnapshotRepository->findOneBy(['portfolio' => $portfolio, 'snapshotDate' => $date])
            ?? (new PortfolioSnapshot())->setPortfolio($portfolio)->setSnapshotDate($date);

        // La trésorerie est commune à tous les plans
        $equity = $valuations[0]->cash + $exposureValue;
        $snapshot
            ->setTotalEquity($this->decimal($equity))
            ->setCashAmount($this->decimal($valuations[0]->cash))
            ->setExposureValue($this->decimal($exposureValue))
            ->setExposurePercent($this->percent($equity > 0 ? $exposureValue / $equity * 100 : 0))
            ->setUnrealizedPnl($this->decimal($unrealizedPnl))
            ->setRealizedPnlCumulative($this->decimal($realizedPnl))
            ->setCoreValue($this->decimal($coreValue));

        $this->entityManager->persist($snapshot);
    }

    private function percent(float $value): string
    {
        return $this->decimal(min($value, self::MAX_PERCENT));
    }

    private function decimal(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}
