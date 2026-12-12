<?php

declare(strict_types=1);

namespace App\Engine;

use App\Broker\BrokerageFeeCalculator;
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
        private SaleRecorder $saleRecorder,
        private TradeLogger $tradeLogger,
        private EntityManagerInterface $entityManager,
        private BrokerageFeeCalculator $feeCalculator,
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
            $this->saleRecorder->recordCore($plan, $decision->soldCoreQuantity, $price, $valuation, $marketDay->date, fees: $this->fees($decision->soldCoreQuantity, $price));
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

    /**
     * La ligne de trading et le CORE sont vendus par deux ordres distincts : chacun a ses frais.
     */
    private function fees(int $quantity, float $price): float
    {
        return 0 === $quantity ? 0.0 : $this->feeCalculator->calculate($quantity * $price);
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

        $this->saleRecorder->record($line, $plan, $decision->soldQuantity, $price, $valuation, $marketDay->date, fees: $this->fees($decision->soldQuantity, $price));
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
}
