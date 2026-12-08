<?php

declare(strict_types=1);

namespace App\Engine;

use App\Entity\TradingPlan;
use App\MarketData\MarketDay;
use App\Strategy\QuantityCalculator;
use App\Strategy\VehicleLimitCalculator;

/**
 * Calcule l'ordre d'achat d'une ligne à partir de son seuil sur le sous-jacent et des clôtures d'une séance.
 */
final readonly class PurchaseOrderCalculator
{
    public function __construct(
        private VehicleLimitCalculator $vehicleLimitCalculator,
        private QuantityCalculator $quantityCalculator,
    ) {
    }

    /**
     * @throws \DomainException si le montant d'une ligne ne permet pas d'acheter une part
     */
    public function calculate(TradingPlan $plan, float $threshold, MarketDay $marketDay): PurchaseOrder
    {
        $vehicle = $plan->getVehicle() ?? throw new \LogicException('Le plan doit avoir un véhicule.');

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

        return new PurchaseOrder(number_format($limit, 4, '.', ''), $quantity);
    }
}
