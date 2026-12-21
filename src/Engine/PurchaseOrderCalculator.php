<?php

declare(strict_types=1);

namespace App\Engine;

use App\Entity\TradingPlan;
use App\Enum\PositionSizing;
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
     * En mode pourcentage, une ligne trop petite pour acheter une part en achète une quand même : la taille suit le
     * portefeuille, et un repli ne doit pas bloquer la séance. En mode fixe, le montant choisi doit suffire.
     *
     * @param float $amount Montant de la ligne (€), donné par PositionSizer
     *
     * @throws \DomainException si un montant fixe ne permet pas d'acheter une part
     */
    public function calculate(TradingPlan $plan, float $threshold, MarketDay $marketDay, float $amount): PurchaseOrder
    {
        $vehicle = $plan->getVehicle() ?? throw new \LogicException('Le plan doit avoir un véhicule.');

        $limit = $this->vehicleLimitCalculator->calculate(
            $threshold,
            (float) $marketDay->underlying->close,
            (float) $marketDay->vehicle->close,
            (float) $vehicle->getLeverage(),
        );

        return new PurchaseOrder(number_format($limit, 4, '.', ''), $this->quantity($plan, $amount, $limit));
    }

    /**
     * Quantité d'un ordre, à une part au moins en mode pourcentage (voir calculate()).
     *
     * @param float $amount Montant de la ligne (€)
     * @param float $limit  Limite sur le véhicule (€)
     *
     * @throws \DomainException si un montant fixe ne permet pas d'acheter une part
     */
    public function quantity(TradingPlan $plan, float $amount, float $limit): int
    {
        $quantity = $this->quantityCalculator->calculate($amount, $limit);
        if (0 !== $quantity) {
            return $quantity;
        }

        if (PositionSizing::FIXED === $plan->getPositionSizing()) {
            throw new \DomainException(sprintf("Une ligne de %.2f € ne permet pas d'acheter une part de %s à %.2f €.", $amount, $plan->getVehicle()?->getSymbol(), $limit));
        }

        return 1;
    }
}
