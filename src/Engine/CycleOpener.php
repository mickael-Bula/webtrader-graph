<?php

declare(strict_types=1);

namespace App\Engine;

use App\Entity\Cycle;
use App\Entity\Instrument;
use App\Entity\Line;
use App\Entity\TradingPlan;
use App\Enum\LogAction;
use App\Enum\LogContext;
use App\MarketData\MarketDay;
use App\Service\PlanValuator;
use App\Service\TradeLogger;
use App\Strategy\GridCalculator;
use App\Strategy\QuantityCalculator;
use App\Strategy\VehicleLimitCalculator;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Ouvre un cycle d'achat : crée ses lignes en attente, qui sont les ordres à saisir chez le courtier pour la séance suivante.
 */
final readonly class CycleOpener
{
    public function __construct(
        private GridCalculator $gridCalculator,
        private VehicleLimitCalculator $vehicleLimitCalculator,
        private QuantityCalculator $quantityCalculator,
        private PlanValuator $planValuator,
        private TradeLogger $tradeLogger,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Appeler flush() avant, une fois le cycle précédent désactivé : un plan n'a qu'un cycle actif, et Doctrine
     * insérerait le nouveau avant de modifier l'ancien. Le nouveau cycle est enregistré par le flush() de l'appelant.
     *
     * @param float     $referenceHigh Plus haut du sous-jacent, à partir duquel les seuils sont calculés
     * @param MarketDay $marketDay     Séance dont les clôtures servent à calculer les limites
     *
     * @throws \DomainException si le montant d'une ligne ne permet pas d'acheter une part
     */
    public function open(TradingPlan $plan, float $referenceHigh, MarketDay $marketDay): Cycle
    {
        $vehicle = $plan->getVehicle() ?? throw new \LogicException('Le plan doit avoir un véhicule.');
        $thresholds = $this->gridCalculator->calculate($referenceHigh, $plan->getSpread(), $plan->getLinesPerCycle());
        $isCore = $this->isCoreIncomplete($plan, $marketDay);

        $cycle = (new Cycle())
            ->setReferenceHigh($this->decimal($referenceHigh))
            ->setEntrypoint($this->decimal($thresholds[1]));
        foreach ($thresholds as $rank => $threshold) {
            $cycle->addLine($this->createLine($plan, $vehicle, $marketDay, $rank, $threshold)->setIsCore($isCore));
        }

        $plan
            ->addCycle($cycle)
            ->setUpperRange($cycle->getReferenceHigh())
            ->setBuyLimit($cycle->getEntrypoint());
        $this->entityManager->persist($cycle);

        foreach ($cycle->getLines() as $line) {
            $this->logOrder($line, $vehicle, $marketDay);
        }

        return $cycle;
    }

    /**
     * Les lignes sont destinées au CORE tant que celui-ci n'a pas atteint sa part du plan.
     */
    private function isCoreIncomplete(TradingPlan $plan, MarketDay $marketDay): bool
    {
        $valuation = $this->planValuator->valuate($plan, (float) $marketDay->vehicle->close, $marketDay->date);

        return $valuation->coreValue < $valuation->base * (float) $plan->getCoreTargetPercent() / 100;
    }

    private function createLine(TradingPlan $plan, Instrument $vehicle, MarketDay $marketDay, int $rank, float $threshold): Line
    {
        $limit = $this->vehicleLimitCalculator->calculate(
            $threshold,
            (float) $marketDay->underlying->close,
            (float) $marketDay->vehicle->close,
            (float) $vehicle->getLeverage(),
        );
        $quantity = $this->quantityCalculator->calculate((float) $plan->getPositionSize(), $limit);
        if (0 === $quantity) {
            throw new \DomainException(sprintf("Une ligne de %s € ne permet pas d'acheter une part de %s à %.2f €.", $plan->getPositionSize(), $vehicle->getSymbol(), $limit));
        }

        // La quantité détenue reste à zéro jusqu'à l'achat
        return (new Line())
            ->setRank($rank)
            ->setUnderlyingBuyLimit($this->decimal($threshold))
            ->setVehicleBuyLimit($this->decimal($limit))
            ->setInitialQuantity($quantity);
    }

    private function logOrder(Line $line, Instrument $vehicle, MarketDay $marketDay): void
    {
        $message = sprintf(
            "Ordre d'achat à saisir : %d %s à %s €",
            $line->getInitialQuantity(),
            $vehicle->getSymbol(),
            number_format((float) $line->getVehicleBuyLimit(), 2, ',', ' '),
        );

        $this->tradeLogger->log(LogAction::PENDING_ORDER_CREATE, $message, $line, LogContext::WAITING, $marketDay->date, [
            'rank' => $line->getRank(),
            'quantity' => $line->getInitialQuantity(),
            'underlyingBuyLimit' => $line->getUnderlyingBuyLimit(),
            'vehicleBuyLimit' => $line->getVehicleBuyLimit(),
            'isCore' => $line->isCore(),
        ]);
    }

    private function decimal(float $value): string
    {
        return number_format($value, 4, '.', '');
    }
}
