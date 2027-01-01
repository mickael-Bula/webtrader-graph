<?php

declare(strict_types=1);

namespace App\Simulation;

use App\Broker\BrokerageFeeCalculator;
use App\Enum\CycleStatus;
use App\Enum\LineStatus;
use App\Enum\PositionSizing;
use App\MarketData\MarketDay;
use App\Strategy\GridCalculator;
use App\Strategy\HoldingCalculator;
use App\Strategy\PhaseResolver;
use App\Strategy\QuantityCalculator;
use App\Strategy\Sale\SaleContext;
use App\Strategy\Sale\SalesStrategySelector;
use App\Strategy\SellTargetCalculator;
use App\Strategy\ThresholdTooFarException;
use App\Strategy\VehicleLimitCalculator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Applique la stratégie à des séances passées, en mémoire, sans rien écrire en base.
 *
 * Chaque séance suit l'ordre de DailyStrategyEngine, et chaque étape les règles de la classe du moteur qu'elle cite.
 * Les calculs purs sont ceux du moteur ; seuls les accès à la base sont remplacés par SimulationState. Ne sont pas repris :
 * le journal, la validité des ordres chez le courtier (OrderExpiryWatcher n'écrit qu'au journal) et l'ouverture d'un cycle
 * manquant (la configuration ouvre le premier cycle, chaque premier achat ouvre le suivant).
 */
final readonly class StrategySimulator
{
    /**
     * @param float $tolerancePercent Écart à partir duquel la limite d'un ordre est recalculée (%), comme LimitRefresher
     */
    public function __construct(
        private GridCalculator $gridCalculator,
        private VehicleLimitCalculator $vehicleLimitCalculator,
        private QuantityCalculator $quantityCalculator,
        private SellTargetCalculator $sellTargetCalculator,
        private SalesStrategySelector $salesStrategySelector,
        private BrokerageFeeCalculator $feeCalculator,
        private HoldingCalculator $holdingCalculator,
        private PhaseResolver $phaseResolver,
        #[Autowire(param: 'app.order_tolerance_percent')]
        private float $tolerancePercent,
    ) {
    }

    /**
     * @param MarketDay           $setupDay   Séance de la configuration, comme PortfolioSetup : son plus haut fixe le premier
     *                                        cycle, ses clôtures les limites des ordres
     * @param iterable<MarketDay> $marketDays Séances suivantes, par ordre chronologique
     *
     * @throws \DomainException si les séances ne se suivent pas, ou si le moteur échouerait (limite impossible à calculer,
     *                          montant fixe trop petit pour acheter une part)
     */
    public function simulate(SimulationParameters $parameters, MarketDay $setupDay, iterable $marketDays): SimulationResult
    {
        $state = new SimulationState($parameters->initialCapital, $parameters->allocationPercent, $parameters->phaseThresholds, $this->holdingCalculator, $this->phaseResolver);
        $this->openCycle($state, $parameters, (float) $setupDay->underlying->high, $setupDay);

        $points = [];
        $refusedDayCount = 0;
        $lastDate = $setupDay->date;
        foreach ($marketDays as $marketDay) {
            if ($marketDay->date <= $lastDate) {
                throw new \DomainException(sprintf('La séance du %s ne suit pas celle du %s.', $marketDay->date->format('d/m/Y'), $lastDate->format('d/m/Y')));
            }

            // Pendant la séance : exécution des ordres
            $this->sell($state, $parameters, $marketDay);
            if ($this->buy($state, $parameters, $marketDay)) {
                ++$refusedDayCount;
            }

            // Après la clôture : mise à jour des cycles, puis des ordres pour la séance suivante
            $this->closeCompletedCycles($state);
            $raisedCycle = $this->trail($state, $parameters, $marketDay);
            $this->refreshLimits($state, $parameters, $marketDay, $raisedCycle);
            $this->refreshPendingCore($state, $parameters, $marketDay);

            $valuation = $state->valuate((float) $marketDay->vehicle->close);
            $points[] = new SimulationPoint($marketDay->date, $valuation->equity, $valuation->cash, $valuation->exposurePercent);
            $lastDate = $marketDay->date;
        }

        return new SimulationResult($points, $state->trades(), $refusedDayCount);
    }

    /**
     * Comme SaleProcessor : la phase est réévaluée avant chaque vente.
     */
    private function sell(SimulationState $state, SimulationParameters $parameters, MarketDay $marketDay): void
    {
        foreach ($state->reachedTargets((float) $marketDay->vehicle->high, $marketDay->date) as $line) {
            // Si le cours ouvre au-dessus de la cible, l'ordre est exécuté à l'ouverture
            $price = max((float) $line->vehicleSellTarget, (float) $marketDay->vehicle->open);
            $valuation = $state->valuate($price);
            $context = new SaleContext(
                phase: $valuation->phase,
                quantity: $line->quantity,
                buyPrice: (float) $line->buyPrice,
                sellPrice: $price,
                coreQuantity: $valuation->coreQuantity,
                exposureValue: $valuation->exposureValue,
                planBase: $valuation->base,
                exposureLimitPercent: $parameters->phaseThresholds[2],
            );
            $decision = $this->salesStrategySelector->select($valuation->phase)->decide($context);
            if (!$decision->isSale()) {
                continue;
            }

            $state->sellLine($line, $decision->soldQuantity, $decision->keptQuantity, $price, $this->fees($decision->soldQuantity, $price), $marketDay->date);
            $this->removePendingOrders($state, $line->cycle);
            $state->sellCore($decision->soldCoreQuantity, $price, $this->fees($decision->soldCoreQuantity, $price), $marketDay->date);
        }
    }

    /**
     * Comme PurchaseProcessor : le premier achat d'un cycle supprime les ordres restants des cycles précédents, puis ouvre
     * le cycle suivant, dont les ordres ne sont achetables qu'à la séance suivante.
     *
     * @return bool Vrai si un achat a été refusé faute de trésorerie
     */
    private function buy(SimulationState $state, SimulationParameters $parameters, MarketDay $marketDay): bool
    {
        $triggeredCycle = null;
        $isRefused = false;

        // La liste est établie avant les achats : les lignes du cycle ouvert aujourd'hui n'en font pas partie
        foreach ($state->pendingOrders() as $line) {
            $limit = $line->vehicleBuyLimit;
            if ((float) $marketDay->vehicle->low > $limit) {
                continue;
            }

            // Si le cours ouvre sous la limite, l'ordre est exécuté à l'ouverture
            $price = min($limit, (float) $marketDay->vehicle->open);
            $valuation = $state->valuate($price);
            $amount = $line->initialQuantity * $price;
            $fees = $this->feeCalculator->calculate($amount);
            if ($valuation->cash < $amount + $fees) {
                // Acheter une ligne plus basse désorganiserait le cycle
                $isRefused = true;
                break;
            }

            // La part CORE est revérifiée : d'autres lignes ont pu être achetées depuis l'ouverture du cycle
            $isCore = $line->isCore && $valuation->isCoreBelow($parameters->coreTargetPercent);
            $state->buy($line, $price, $fees, $marketDay->date);
            $line->isCore = $isCore;
            $line->vehicleSellTarget = $isCore ? null : round($this->sellTargetCalculator->calculate($price, $parameters->sellTargetPercent, $parameters->leverage), 4);

            if (CycleStatus::WAITING === $line->cycle->status) {
                $line->cycle->status = CycleStatus::RUNNING;
                $line->cycle->triggeredOn = $marketDay->date;
                $triggeredCycle = $line->cycle;
            }
        }

        if (null !== $triggeredCycle) {
            foreach ($state->pendingOrders() as $line) {
                if ($line->cycle !== $triggeredCycle) {
                    $this->removePendingOrders($state, $line->cycle);
                }
            }

            // Le seuil de la première ligne achetée devient le plus haut du cycle suivant
            $this->openCycle($state, $parameters, $triggeredCycle->entrypoint, $marketDay);
        }

        return $isRefused;
    }

    /**
     * Comme CycleCloser.
     */
    private function closeCompletedCycles(SimulationState $state): void
    {
        foreach ($state->completedCycles() as $cycle) {
            $cycle->status = CycleStatus::CLOSED;
        }
    }

    /**
     * Comme TrailingProcessor : remonte les seuils du cycle en attente sur un nouveau plus haut du sous-jacent.
     *
     * @return SimulatedCycle|null Cycle dont les seuils ont été remontés
     */
    private function trail(SimulationState $state, SimulationParameters $parameters, MarketDay $marketDay): ?SimulatedCycle
    {
        $cycle = $state->waitingCycle();
        $high = (float) $marketDay->underlying->high;
        if (null === $cycle || $high <= $cycle->referenceHigh) {
            return null;
        }

        // Le plus haut d'une séance d'achat précède la baisse : il dépasse forcément celui du cycle qui vient de s'ouvrir
        if ($state->wasTriggeredOn($marketDay->date)) {
            return null;
        }

        $thresholds = $this->gridCalculator->calculate($high, $parameters->spread, $parameters->linesPerCycle);
        foreach ($cycle->lines() as $line) {
            $line->underlyingBuyLimit = round($thresholds[$line->rank] ?? throw new \LogicException('Chaque ligne du cycle doit avoir un seuil.'), 4);
        }
        $cycle->referenceHigh = round($high, 4);
        $cycle->entrypoint = round($thresholds[1], 4);

        return $cycle;
    }

    /**
     * Comme LimitRefresher::refresh() : un ordre n'est recalculé que si ses seuils viennent de remonter, ou si sa limite
     * a trop dérivé. Un vieil ordre dont le seuil est trop lointain pour être converti en limite reste tel quel.
     */
    private function refreshLimits(SimulationState $state, SimulationParameters $parameters, MarketDay $marketDay, ?SimulatedCycle $raisedCycle): void
    {
        $amount = null;
        foreach ($state->pendingOrders() as $line) {
            $amount ??= $this->amount($state, $parameters, $marketDay);
            $isRaised = null !== $raisedCycle && $line->cycle === $raisedCycle;
            try {
                $limit = $this->limit($line->underlyingBuyLimit, $parameters, $marketDay);
            } catch (ThresholdTooFarException $e) {
                if ($isRaised) {
                    throw $e;
                }

                continue;
            }

            $quantity = $this->quantity($parameters, $amount, $limit);
            if (round($limit, 4) === round($line->vehicleBuyLimit, 4) || (!$isRaised && !$this->hasDrifted($line->vehicleBuyLimit, $limit))) {
                continue;
            }

            $line->vehicleBuyLimit = round($limit, 4);
            $line->initialQuantity = $quantity;
        }
    }

    /**
     * Comme PendingCoreRefresher : les ordres en attente ne sont plus CORE quand le CORE a atteint sa part du plan.
     */
    private function refreshPendingCore(SimulationState $state, SimulationParameters $parameters, MarketDay $marketDay): void
    {
        $coreLines = array_filter($state->pendingOrders(), static fn (SimulatedLine $line): bool => $line->isCore);
        if ([] === $coreLines || $state->valuate((float) $marketDay->vehicle->close)->isCoreBelow($parameters->coreTargetPercent)) {
            return;
        }

        foreach ($coreLines as $line) {
            $line->isCore = false;
        }
    }

    /**
     * Comme CycleOpener : les lignes sont CORE tant que le CORE n'a pas atteint sa part du plan.
     */
    private function openCycle(SimulationState $state, SimulationParameters $parameters, float $referenceHigh, MarketDay $marketDay): void
    {
        $thresholds = $this->gridCalculator->calculate($referenceHigh, $parameters->spread, $parameters->linesPerCycle);
        $isCore = $state->valuate((float) $marketDay->vehicle->close)->isCoreBelow($parameters->coreTargetPercent);
        $amount = $this->amount($state, $parameters, $marketDay);

        $cycle = $state->openCycle($referenceHigh, $thresholds[1]);
        foreach ($thresholds as $rank => $threshold) {
            $limit = $this->limit($threshold, $parameters, $marketDay);
            $state->addLine($cycle, $rank, $threshold, $limit, $this->quantity($parameters, $amount, $limit), $isCore);
        }
    }

    /**
     * Retire les ordres en attente d'un cycle, comme PendingOrderRemover::remove().
     */
    private function removePendingOrders(SimulationState $state, SimulatedCycle $cycle): void
    {
        foreach ($cycle->lines() as $line) {
            if (LineStatus::WAITING === $line->status) {
                $state->removePendingOrder($line);
            }
        }
    }

    /**
     * Montant d'une ligne, comme PositionSizer::amount() : en mode pourcentage, part du plan valorisée à la clôture.
     */
    private function amount(SimulationState $state, SimulationParameters $parameters, MarketDay $marketDay): float
    {
        if (PositionSizing::FIXED === $parameters->positionSizing) {
            return $parameters->positionSize;
        }

        return round($state->valuate((float) $marketDay->vehicle->close)->base * $parameters->positionSize / 100, 2);
    }

    /**
     * Limite sur le véhicule, comme PurchaseOrderCalculator::calculate().
     */
    private function limit(float $threshold, SimulationParameters $parameters, MarketDay $marketDay): float
    {
        return $this->vehicleLimitCalculator->calculate($threshold, (float) $marketDay->underlying->close, (float) $marketDay->vehicle->close, $parameters->leverage);
    }

    /**
     * Quantité d'un ordre, comme PurchaseOrderCalculator::quantity() : une part au moins en mode pourcentage.
     *
     * @throws \DomainException si un montant fixe ne permet pas d'acheter une part
     */
    private function quantity(SimulationParameters $parameters, float $amount, float $limit): int
    {
        $quantity = $this->quantityCalculator->calculate($amount, $limit);
        if (0 !== $quantity) {
            return $quantity;
        }

        if (PositionSizing::FIXED === $parameters->positionSizing) {
            throw new \DomainException(sprintf("Une ligne de %.2f € ne permet pas d'acheter une part à %.2f €.", $amount, $limit));
        }

        return 1;
    }

    /**
     * Comme LimitRefresher::hasDrifted().
     */
    private function hasDrifted(float $currentLimit, float $limit): bool
    {
        if ($currentLimit <= 0) {
            return true;
        }

        // L'arrondi évite qu'une imprécision de calcul fasse manquer un écart exactement égal à la tolérance
        return round(abs($limit / $currentLimit - 1) * 100, 6) >= $this->tolerancePercent;
    }

    /**
     * Comme SaleProcessor::fees() : la ligne et le CORE sont vendus par deux ordres distincts.
     */
    private function fees(int $quantity, float $price): float
    {
        return 0 === $quantity ? 0.0 : $this->feeCalculator->calculate($quantity * $price);
    }
}
