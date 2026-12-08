<?php

declare(strict_types=1);

namespace App\Strategy;

use App\Enum\ExecutionSide;

/**
 * Calcule le PRU et les plus-values réalisées en rejouant les achats et les ventes d'un véhicule.
 *
 * Un achat fait varier le PRU, une vente le laisse inchangé. Exemple : 10 parts à 20 €, puis 10 à 30 €, donnent un PRU
 * de 25 € ; en vendre 5 à 35 € rapporte 50 € et le PRU reste à 25 €.
 */
final class HoldingCalculator
{
    /**
     * @param iterable<array{side: ExecutionSide, quantity: int, price: float, fees: float}> $trades Par ordre chronologique
     *
     * @throws \DomainException si une vente dépasse le nombre de parts détenues
     */
    public function calculate(iterable $trades): Holding
    {
        $quantity = 0;
        $pru = 0.0;
        $realizedPnl = 0.0;

        foreach ($trades as $trade) {
            if (ExecutionSide::BUY === $trade['side']) {
                $cost = $quantity * $pru + $trade['quantity'] * $trade['price'] + $trade['fees'];
                $quantity += $trade['quantity'];
                $pru = $cost / $quantity;

                continue;
            }

            if ($trade['quantity'] > $quantity) {
                throw new \DomainException(sprintf('Vente de %d parts alors que %d sont détenues.', $trade['quantity'], $quantity));
            }

            $quantity -= $trade['quantity'];
            $realizedPnl += $trade['quantity'] * ($trade['price'] - $pru) - $trade['fees'];
        }

        return new Holding($quantity, $quantity > 0 ? $pru : null, $realizedPnl);
    }
}
