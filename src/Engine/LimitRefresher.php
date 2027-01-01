<?php

declare(strict_types=1);

namespace App\Engine;

use App\Entity\Cycle;
use App\Entity\Line;
use App\Entity\TradingPlan;
use App\Enum\LogAction;
use App\Enum\LogContext;
use App\MarketData\MarketDay;
use App\Repository\LineRepository;
use App\Service\TradeLogger;
use App\Strategy\ThresholdTooFarException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Recalcule après la clôture les ordres d'achat en attente, à modifier chez le courtier pour la séance suivante.
 *
 * Un ordre n'est modifié que si ses seuils viennent de remonter, ou si sa limite a trop dérivé à cause du levier quotidien.
 * Sa quantité n'est recalculée qu'à cette occasion : en mode pourcentage, une variation du portefeuille seule ne change
 * pas un ordre, pour ne pas le faire modifier chez le courtier à chaque séance.
 *
 * Un vieil ordre dont le seuil est devenu trop lointain pour être converti en limite reste tel quel : sa dernière limite est
 * déjà loin sous le cours. Il est de nouveau recalculé si le sous-jacent redescend.
 */
final readonly class LimitRefresher
{
    /**
     * @param float $tolerancePercent Écart à partir duquel un ordre est modifié (%)
     */
    public function __construct(
        private LineRepository $lineRepository,
        private PurchaseOrderCalculator $purchaseOrderCalculator,
        private PositionSizer $positionSizer,
        private TradeLogger $tradeLogger,
        #[Autowire(param: 'app.order_tolerance_percent')]
        private float $tolerancePercent,
    ) {
    }

    /**
     * Appeler flush() avant, pour tenir compte des achats et des ventes de la séance, et après, pour enregistrer les ordres.
     *
     * @param Cycle|null $raisedCycle Cycle dont les seuils viennent de remonter
     *
     * @return list<Line> Lignes dont l'ordre est à modifier
     *
     * @throws ThresholdTooFarException si un seuil qui vient de remonter ne peut pas être converti en limite
     * @throws \DomainException         si un montant fixe ne permet pas d'acheter une part
     */
    public function refresh(TradingPlan $plan, MarketDay $marketDay, ?Cycle $raisedCycle = null): array
    {
        $changedLines = [];
        $amount = null;
        foreach ($this->lineRepository->findPendingOrders($plan) as $line) {
            // Calculé une fois, et seulement s'il reste un ordre : en mode pourcentage, il faut valoriser le portefeuille
            $amount ??= $this->positionSizer->amount($plan, $marketDay);
            $isRaised = null !== $raisedCycle && $line->getCycle() === $raisedCycle;
            try {
                $order = $this->purchaseOrderCalculator->calculate($plan, (float) $line->getUnderlyingBuyLimit(), $marketDay, $amount);
            } catch (ThresholdTooFarException $e) {
                if ($isRaised) {
                    throw $e;
                }

                continue;
            }

            if ($order->limit === $line->getVehicleBuyLimit() || (!$isRaised && !$this->hasDrifted($line, $order))) {
                continue;
            }

            $this->change($line, $order, $plan, $marketDay);
            $changedLines[] = $line;
        }

        return $changedLines;
    }

    /**
     * Recalcule la quantité des ordres en attente après un changement de taille des lignes. Les limites ne changent pas :
     * seule la quantité est à modifier chez le courtier. Appeler flush() avant et après, comme pour refresh().
     *
     * @param MarketDay $marketDay Dernière séance : le portefeuille est valorisé à sa clôture
     *
     * @return list<Line> Lignes dont l'ordre est à modifier
     *
     * @throws \DomainException si un montant fixe ne permet pas d'acheter une part
     */
    public function requantify(TradingPlan $plan, MarketDay $marketDay): array
    {
        $changedLines = [];
        $amount = null;
        foreach ($this->lineRepository->findPendingOrders($plan) as $line) {
            $limit = $line->getVehicleBuyLimit() ?? throw new \LogicException('Un ordre en attente doit avoir une limite.');
            $amount ??= $this->positionSizer->amount($plan, $marketDay);
            $quantity = $this->purchaseOrderCalculator->quantity($plan, $amount, (float) $limit);
            if ($quantity === $line->getInitialQuantity()) {
                continue;
            }

            $this->change($line, new PurchaseOrder($limit, $quantity), $plan, $marketDay);
            $changedLines[] = $line;
        }

        return $changedLines;
    }

    private function hasDrifted(Line $line, PurchaseOrder $order): bool
    {
        $currentLimit = (float) $line->getVehicleBuyLimit();
        if ($currentLimit <= 0) {
            return true;
        }

        // L'arrondi évite qu'une imprécision de calcul fasse manquer un écart exactement égal à la tolérance
        return round(abs((float) $order->limit / $currentLimit - 1) * 100, 6) >= $this->tolerancePercent;
    }

    private function change(Line $line, PurchaseOrder $order, TradingPlan $plan, MarketDay $marketDay): void
    {
        $formerLimit = $line->getVehicleBuyLimit();
        $formerQuantity = $line->getInitialQuantity();
        $line
            ->setVehicleBuyLimit($order->limit)
            ->setInitialQuantity($order->quantity);

        $symbol = $plan->getVehicle()?->getSymbol();
        $isPlaced = $line->isPlacedOn($marketDay->date);
        if (!$isPlaced) {
            $message = sprintf(
                "Ordre d'achat recalculé, à saisir : %d %s à %s € (au lieu de %d à %s €)",
                $order->quantity,
                $symbol,
                $this->format($order->limit),
                $formerQuantity,
                $this->format($formerLimit),
            );
        } elseif ($line->differsFromPlacement()) {
            $message = sprintf(
                "Ordre d'achat à modifier chez le courtier : %d %s à %s € (saisi : %d à %s €)",
                $order->quantity,
                $symbol,
                $this->format($order->limit),
                $line->getPlacedQuantity(),
                $this->format($line->getPlacedVehicleLimit()),
            );
        } else {
            $message = sprintf(
                "Ordre d'achat revenu à l'ordre saisi : %d %s à %s €, rien à modifier chez le courtier",
                $order->quantity,
                $symbol,
                $this->format($order->limit),
            );
        }
        $this->tradeLogger->log(LogAction::TRAILING_ADJUSTMENT, $message, $line, LogContext::WAITING, $marketDay->date, [
            'rank' => $line->getRank(),
            'underlyingBuyLimit' => $line->getUnderlyingBuyLimit(),
            'formerVehicleBuyLimit' => $formerLimit,
            'vehicleBuyLimit' => $order->limit,
            'formerQuantity' => $formerQuantity,
            'quantity' => $order->quantity,
            'placed' => $isPlaced,
        ]);
    }

    private function format(?string $value): string
    {
        return number_format((float) $value, 2, ',', ' ');
    }
}
