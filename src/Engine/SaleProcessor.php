<?php

declare(strict_types=1);

namespace App\Engine;

use App\Entity\Execution;
use App\Entity\Line;
use App\Entity\TradingPlan;
use App\Enum\ExecutionSide;
use App\Enum\LineStatus;
use App\Enum\LogAction;
use App\Enum\LogContext;
use App\MarketData\MarketDay;
use App\Repository\LineRepository;
use App\Service\PlanValuation;
use App\Service\PlanValuator;
use App\Service\TradeLogger;
use App\Strategy\Sale\SaleContext;
use App\Strategy\Sale\SaleDecision;
use App\Strategy\Sale\SalesStrategySelector;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Vend les lignes de trading dont le véhicule a atteint la cible, selon la phase du plan au moment de la vente.
 *
 * La phase est réévaluée avant chaque vente : elle peut changer au cours d'une même séance.
 */
final readonly class SaleProcessor
{
    public function __construct(
        private LineRepository $lineRepository,
        private PlanValuator $planValuator,
        private SalesStrategySelector $salesStrategySelector,
        private PendingOrderRemover $pendingOrderRemover,
        private TradeLogger $tradeLogger,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Appeler dans une transaction : plusieurs flush() sont faits.
     *
     * @return list<Line> Lignes de trading vendues
     */
    public function process(TradingPlan $plan, MarketDay $marketDay): array
    {
        $soldLines = [];
        foreach ($this->lineRepository->findReachedTargets($plan, $marketDay) as $line) {
            // Si le cours ouvre au-dessus de la cible, l'ordre est exécuté à l'ouverture
            $price = max((float) $line->getVehicleSellTarget(), (float) $marketDay->vehicle->open);
            $valuation = $this->planValuator->valuate($plan, $price, $marketDay->date);
            $decision = $this->decide($line, $plan, $price, $valuation);
            if (!$decision->isSale()) {
                continue;
            }

            $this->sellLine($line, $plan, $decision, $price, $valuation, $marketDay);
            $this->sellCore($plan, $decision->soldCoreQuantity, $price, $valuation, $marketDay);
            $soldLines[] = $line;

            // La prochaine vente doit tenir compte de celle-ci
            $this->entityManager->flush();
        }

        return $soldLines;
    }

    private function decide(Line $line, TradingPlan $plan, float $price, PlanValuation $valuation): SaleDecision
    {
        $context = new SaleContext(
            phase: $valuation->phase,
            quantity: $line->getQuantity(),
            buyPrice: $this->buyPrice($line),
            sellPrice: $price,
            coreQuantity: $valuation->coreQuantity,
            exposureValue: $valuation->exposureValue,
            planBase: $valuation->base,
            exposureLimitPercent: $plan->getPhaseThresholds()[2],
        );

        return $this->salesStrategySelector->select($valuation->phase)->decide($context);
    }

    private function buyPrice(Line $line): float
    {
        foreach ($line->getExecutions() as $execution) {
            if (ExecutionSide::BUY === $execution->getSide()) {
                return (float) $execution->getPrice();
            }
        }

        throw new \LogicException(sprintf("L'achat de la ligne %d est introuvable.", $line->getId()));
    }

    private function sellLine(Line $line, TradingPlan $plan, SaleDecision $decision, float $price, PlanValuation $valuation, MarketDay $marketDay): void
    {
        $cycle = $line->getCycle() ?? throw new \LogicException('La ligne doit avoir un cycle.');

        $this->execute($line, $plan, $decision->soldQuantity, $price, $valuation, $marketDay);
        if ($decision->keptQuantity > 0) {
            $this->keepAsCore($line, $plan, $decision->keptQuantity, $marketDay);
        }

        // Les parts conservées sont portées par la nouvelle ligne CORE
        $line->setStatus(LineStatus::CLOSED)->setQuantity(0);

        $this->pendingOrderRemover->remove($cycle, $marketDay, 'cible de revente atteinte');
    }

    private function keepAsCore(Line $line, TradingPlan $plan, int $quantity, MarketDay $marketDay): void
    {
        $coreLine = (new Line())
            ->setParentLine($line)
            ->setIsCore(true)
            ->setStatus(LineStatus::RUNNING)
            ->setUnderlyingBuyLimit((string) $line->getUnderlyingBuyLimit())
            ->setVehicleBuyLimit($line->getVehicleBuyLimit())
            ->setInitialQuantity($quantity)
            ->setQuantity($quantity);
        $line->getCycle()?->addLine($coreLine);
        $this->entityManager->persist($coreLine);

        $message = sprintf('%d %s conservées dans le CORE', $quantity, $plan->getVehicle()?->getSymbol());
        $this->tradeLogger->log(LogAction::SELL, $message, $coreLine, LogContext::RUNNING, $marketDay->date, ['quantity' => $quantity]);
    }

    /**
     * Vend des parts CORE, en commençant par les lignes achetées le plus tôt.
     */
    private function sellCore(TradingPlan $plan, int $quantity, float $price, PlanValuation $valuation, MarketDay $marketDay): void
    {
        if (0 === $quantity) {
            return;
        }

        foreach ($this->lineRepository->findCoreOldestFirst($plan) as $line) {
            $soldQuantity = min($quantity, $line->getQuantity());
            $this->execute($line, $plan, $soldQuantity, $price, $valuation, $marketDay);
            $quantity -= $soldQuantity;

            $line->setQuantity($line->getQuantity() - $soldQuantity);
            if (0 === $line->getQuantity()) {
                $line->setStatus(LineStatus::CLOSED);
            }

            if (0 === $quantity) {
                return;
            }
        }

        throw new \LogicException(sprintf('Il manque %d parts CORE à vendre.', $quantity));
    }

    private function execute(Line $line, TradingPlan $plan, int $quantity, float $price, PlanValuation $valuation, MarketDay $marketDay): void
    {
        $pru = $valuation->pru ?? throw new \LogicException('Le plan ne détient aucune part.');
        $realizedPnl = $quantity * ($price - $pru);

        $execution = (new Execution())
            ->setSide(ExecutionSide::SELL)
            ->setTradeDate($marketDay->date)
            ->setQuantity($quantity)
            ->setPrice(number_format($price, 4, '.', ''))
            ->setPruBefore(number_format($pru, 4, '.', ''))
            ->setRealizedPnl(number_format($realizedPnl, 2, '.', ''))
            ->setPhase($valuation->phase)
            ->setExposureBefore(number_format(min($valuation->exposurePercent, 999.99), 2, '.', ''));
        $line->addExecution($execution);
        $line->setSoldQuantity($line->getSoldQuantity() + $quantity);

        $message = sprintf(
            'Vente de %d %s%s à %s € (phase %d)',
            $quantity,
            $plan->getVehicle()?->getSymbol(),
            $line->isCore() ? ' du CORE' : '',
            number_format($price, 2, ',', ' '),
            $valuation->phase->value,
        );
        $this->tradeLogger->log(LogAction::SELL, $message, $line, LogContext::CLOSED, $marketDay->date, [
            'rank' => $line->getRank(),
            'quantity' => $quantity,
            'price' => $execution->getPrice(),
            'pru' => $execution->getPruBefore(),
            'realizedPnl' => $execution->getRealizedPnl(),
            'phase' => $valuation->phase->value,
            'exposure' => $execution->getExposureBefore(),
            'isCore' => $line->isCore(),
        ]);
    }
}
