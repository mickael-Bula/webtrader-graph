<?php

declare(strict_types=1);

namespace App\Engine;

use App\Entity\Line;
use App\Entity\TradingPlan;
use App\Enum\LogAction;
use App\Enum\LogContext;
use App\MarketData\MarketDay;
use App\Repository\LineRepository;
use App\Repository\QuoteRepository;
use App\Service\PlanValuator;
use App\Service\TradeLogger;

/**
 * Retire l'étiquette CORE des ordres d'achat en attente quand le CORE a atteint sa part du plan.
 *
 * Les lignes d'un cycle sont CORE dès son ouverture si le CORE est incomplet ; il peut l'être moins ensuite, par exemple
 * quand une position CORE est saisie à la main. L'étiquette n'était alors corrigée qu'à l'achat (PurchaseProcessor), et
 * l'ordre restait affiché CORE en attendant. Le sens inverse n'est pas géré, comme à l'achat : une ligne de trading ne
 * redevient pas CORE si le CORE repasse sous sa cible.
 */
final readonly class PendingCoreRefresher
{
    public function __construct(
        private LineRepository $lineRepository,
        private QuoteRepository $quoteRepository,
        private PlanValuator $planValuator,
        private TradeLogger $tradeLogger,
    ) {
    }

    /**
     * Appeler flush() avant, pour tenir compte des achats et des ventes déjà faits, et après, pour enregistrer les lignes.
     *
     * @return list<Line> Lignes qui ne sont plus CORE
     */
    public function refresh(TradingPlan $plan, MarketDay $marketDay): array
    {
        $coreLines = array_values(array_filter(
            $this->lineRepository->findPendingOrders($plan),
            static fn (Line $line): bool => $line->isCore(),
        ));
        if ([] === $coreLines) {
            return [];
        }

        $valuation = $this->planValuator->valuate($plan, (float) $marketDay->vehicle->close, $marketDay->date);
        $targetPercent = (float) $plan->getCoreTargetPercent();
        if ($valuation->isCoreBelow($targetPercent)) {
            return [];
        }

        foreach ($coreLines as $line) {
            $line->setIsCore(false);
            $this->tradeLogger->log(
                LogAction::TRAILING_ADJUSTMENT,
                sprintf('Ordre R%d destiné au trading : le CORE a atteint sa part du plan (cible %s %%)', $line->getRank(), number_format($targetPercent, 2, ',', ' ')),
                $line,
                LogContext::WAITING,
                $marketDay->date,
                ['rank' => $line->getRank(), 'isCore' => false],
            );
        }

        return $coreLines;
    }

    /**
     * Même recalcul à la dernière séance cotée, pour une saisie faite à la main entre deux séances traitées.
     *
     * @return list<Line> Lignes qui ne sont plus CORE
     */
    public function refreshAtLastClose(TradingPlan $plan): array
    {
        $vehicle = $plan->getVehicle();
        $marketDay = null === $vehicle ? null : $this->quoteRepository->findLastMarketDay($vehicle);

        return null === $marketDay ? [] : $this->refresh($plan, $marketDay);
    }
}
