<?php

declare(strict_types=1);

namespace App\Engine;

use App\Broker\BrokerageFeeCalculator;
use App\Entity\Cycle;
use App\Entity\Execution;
use App\Entity\Line;
use App\Entity\TradingPlan;
use App\Enum\CycleStatus;
use App\Enum\ExecutionSide;
use App\Enum\LineStatus;
use App\Enum\LogAction;
use App\Enum\LogContext;
use App\MarketData\MarketDay;
use App\Repository\LineRepository;
use App\Service\PlanValuation;
use App\Service\PlanValuator;
use App\Service\TradeLogger;
use App\Strategy\SellTargetCalculator;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Achète les lignes en attente dont le véhicule a atteint la limite, fixée à la clôture précédente.
 *
 * Le premier achat d'un cycle supprime les ordres encore en attente des cycles précédents, puis ouvre le cycle suivant, dont
 * les lignes ne seront achetables qu'à la séance suivante, le temps de saisir les ordres.
 */
final readonly class PurchaseProcessor
{
    public function __construct(
        private LineRepository $lineRepository,
        private PlanValuator $planValuator,
        private SellTargetCalculator $sellTargetCalculator,
        private CycleOpener $cycleOpener,
        private PendingOrderRemover $pendingOrderRemover,
        private TradeLogger $tradeLogger,
        private EntityManagerInterface $entityManager,
        private BrokerageFeeCalculator $feeCalculator,
    ) {
    }

    /**
     * Appeler flush() avant, pour tenir compte des ventes de la séance, et dans une transaction : plusieurs flush() sont faits.
     *
     * @return list<Line> Lignes achetées
     */
    public function process(TradingPlan $plan, MarketDay $marketDay): array
    {
        $boughtLines = [];
        $triggeredCycle = null;

        // La liste est établie avant les achats : les lignes du cycle ouvert aujourd'hui n'en font pas partie
        foreach ($this->lineRepository->findPendingOrders($plan) as $line) {
            $limit = $line->getVehicleBuyLimit();
            if (null === $limit || (float) $marketDay->vehicle->low > (float) $limit) {
                continue;
            }

            // Si le cours ouvre sous la limite, l'ordre est exécuté à l'ouverture
            $price = min((float) $limit, (float) $marketDay->vehicle->open);
            $valuation = $this->planValuator->valuate($plan, $price, $marketDay->date);
            $amount = $line->getInitialQuantity() * $price;
            $fees = $this->feeCalculator->calculate($amount);
            if ($valuation->cash < $amount + $fees) {
                $this->logRefusal($line, $plan, $price, $fees, $valuation, $marketDay);

                // Acheter une ligne plus basse désorganiserait le cycle
                break;
            }

            $this->buy($line, $plan, $price, $fees, $valuation, $marketDay);
            $boughtLines[] = $line;

            $cycle = $line->getCycle();
            if (CycleStatus::WAITING === $cycle?->getStatus()) {
                $cycle->setStatus(CycleStatus::RUNNING)->setIsActive(false)->setTriggeredOn($marketDay->date);
                $triggeredCycle = $cycle;
            }

            // Le prochain achat doit tenir compte de celui-ci
            $this->entityManager->flush();
        }

        if (null !== $triggeredCycle) {
            $this->removeFormerOrders($triggeredCycle, $plan, $marketDay);
            $this->openNextCycle($triggeredCycle, $plan, $marketDay);
        }

        return $boughtLines;
    }

    private function buy(Line $line, TradingPlan $plan, float $price, float $fees, PlanValuation $valuation, MarketDay $marketDay): void
    {
        $quantity = $line->getInitialQuantity();

        // La part CORE est revérifiée : d'autres lignes ont pu être achetées depuis l'ouverture du cycle
        $isCore = $line->isCore() && $valuation->isCoreBelow((float) $plan->getCoreTargetPercent());

        $line
            ->setStatus(LineStatus::RUNNING)
            ->setQuantity($quantity)
            ->setIsCore($isCore)
            ->setVehicleSellTarget($isCore ? null : $this->sellTarget($plan, $price));

        $execution = (new Execution())
            ->setSide(ExecutionSide::BUY)
            ->setTradeDate($marketDay->date)
            ->setQuantity($quantity)
            ->setPrice($this->decimal($price))
            ->setFees(number_format($fees, 2, '.', ''))
            ->setExposureBefore(number_format(min($valuation->exposurePercent, 999.99), 2, '.', ''));
        $line->addExecution($execution);

        $message = sprintf('Achat de %d %s à %s €, frais %s €', $quantity, $plan->getVehicle()?->getSymbol(), $this->format($price), $this->format($fees));
        $this->tradeLogger->log(LogAction::BUY, $message, $line, LogContext::RUNNING, $marketDay->date, [
            'rank' => $line->getRank(),
            'quantity' => $quantity,
            'price' => $execution->getPrice(),
            'fees' => $execution->getFees(),
            'vehicleBuyLimit' => $line->getVehicleBuyLimit(),
            'vehicleSellTarget' => $line->getVehicleSellTarget(),
            'isCore' => $line->isCore(),
        ]);
    }

    private function sellTarget(TradingPlan $plan, float $price): string
    {
        $vehicle = $plan->getVehicle() ?? throw new \LogicException('Le plan doit avoir un véhicule.');

        return $this->decimal($this->sellTargetCalculator->calculate($price, (float) $plan->getSellTargetPercent(), (float) $vehicle->getLeverage()));
    }

    /**
     * Le cycle en attente suit les hausses : ses niveaux peuvent rejoindre ceux des ordres restants d'un cycle précédent.
     * Ces ordres sont supprimés après les achats de la séance, car ils étaient encore chez le courtier ce jour-là.
     */
    private function removeFormerOrders(Cycle $triggeredCycle, TradingPlan $plan, MarketDay $marketDay): void
    {
        foreach ($this->lineRepository->findPendingOrders($plan) as $line) {
            $cycle = $line->getCycle();
            if (null !== $cycle && $cycle !== $triggeredCycle) {
                $this->pendingOrderRemover->remove($cycle, $marketDay, 'nouveau cycle acheté');
            }
        }
        $this->entityManager->flush();
    }

    /**
     * Le seuil de la première ligne achetée devient le plus haut du cycle suivant.
     */
    private function openNextCycle(Cycle $triggeredCycle, TradingPlan $plan, MarketDay $marketDay): void
    {
        $this->cycleOpener->open($plan, (float) $triggeredCycle->getEntrypoint(), $marketDay);
        $this->entityManager->flush();
    }

    private function logRefusal(Line $line, TradingPlan $plan, float $price, float $fees, PlanValuation $valuation, MarketDay $marketDay): void
    {
        $message = sprintf(
            'Achat impossible de %d %s à %s €, frais %s € : il ne reste que %s € de trésorerie',
            $line->getInitialQuantity(),
            $plan->getVehicle()?->getSymbol(),
            $this->format($price),
            $this->format($fees),
            $this->format($valuation->cash),
        );
        $this->tradeLogger->log(LogAction::BUY, $message, $line, LogContext::WAITING, $marketDay->date, [
            'rank' => $line->getRank(),
            'quantity' => $line->getInitialQuantity(),
            'price' => $this->decimal($price),
            'fees' => number_format($fees, 2, '.', ''),
            'cash' => round($valuation->cash, 2),
        ]);
        $this->entityManager->flush();
    }

    private function decimal(float $value): string
    {
        return number_format($value, 4, '.', '');
    }

    private function format(float $value): string
    {
        return number_format($value, 2, ',', ' ');
    }
}
