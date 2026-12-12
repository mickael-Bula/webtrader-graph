<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Execution;
use App\Entity\TradingPlan;
use App\Enum\ExecutionSide;
use App\Repository\ExecutionRepository;
use App\Strategy\HoldingCalculator;

/**
 * Met à jour le PRU et la plus-value enregistrés avec les ventes, après la correction ou la suppression d'un achat.
 */
final readonly class SaleRecalculator
{
    public function __construct(
        private ExecutionRepository $executionRepository,
        private HoldingCalculator $holdingCalculator,
    ) {
    }

    /**
     * Recalcule les ventes qui suivent une opération ajoutée ou corrigée, achat ou vente ; les précédentes n'en dépendent
     * pas. La phase et les quantités vendues ne changent pas : ce sont des décisions déjà exécutées. L'opération doit être
     * en base, et le flush() revient à l'appelant.
     *
     * @return int Nombre de ventes recalculées
     */
    public function recalculateAfter(TradingPlan $plan, Execution $anchor): int
    {
        return $this->recalculate($plan, $anchor, true);
    }

    /**
     * Recalcule les mêmes ventes comme si l'achat n'avait jamais eu lieu. Appeler avant de le supprimer.
     *
     * @return int Nombre de ventes recalculées
     */
    public function recalculateWithout(TradingPlan $plan, Execution $purchase): int
    {
        return $this->recalculate($plan, $purchase, false);
    }

    private function recalculate(TradingPlan $plan, Execution $anchor, bool $isAnchorKept): int
    {
        $trades = [];
        $isAfterAnchor = false;
        $count = 0;
        foreach ($this->executionRepository->findChronological($plan) as $execution) {
            $side = $execution->getSide() ?? throw new \LogicException("Le sens de l'opération est obligatoire.");
            $quantity = (int) $execution->getQuantity();
            $price = (float) $execution->getPrice();
            $fees = (float) $execution->getFees();

            if ($isAfterAnchor && ExecutionSide::SELL === $side) {
                $pru = $this->holdingCalculator->calculate($trades)->pru ?? throw new \DomainException('Une vente est enregistrée alors que le plan ne détient aucune part.');
                $execution
                    ->setPruBefore(number_format($pru, 4, '.', ''))
                    ->setRealizedPnl(number_format($quantity * ($price - $pru) - $fees, 2, '.', ''));
                ++$count;
            }

            if ($execution === $anchor) {
                $isAfterAnchor = true;
                if (!$isAnchorKept) {
                    continue;
                }
            }
            $trades[] = ['side' => $side, 'quantity' => $quantity, 'price' => $price, 'fees' => $fees];
        }

        return $count;
    }
}
