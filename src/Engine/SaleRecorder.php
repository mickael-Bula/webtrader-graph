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
use App\Enum\LogOrigin;
use App\Repository\LineRepository;
use App\Service\FeeSplitter;
use App\Service\PlanValuation;
use App\Service\TradeLogger;

/**
 * Enregistre une vente, décidée par le moteur ou hors stratégie par l'utilisateur : exécution au PRU global du plan,
 * plus-value réalisée, phase et exposition au moment de la vente, entrée au journal.
 */
final readonly class SaleRecorder
{
    public function __construct(
        private LineRepository $lineRepository,
        private TradeLogger $tradeLogger,
        private FeeSplitter $feeSplitter,
    ) {
    }

    /**
     * Enregistre la vente de parts d'une ligne. La quantité détenue et le statut de la ligne restent à mettre à jour.
     *
     * @param PlanValuation $valuation Valorisation du plan avant la vente, au prix de vente
     * @param float         $fees      Frais de courtage de la vente (€), déduits de la plus-value
     */
    public function record(
        Line $line,
        TradingPlan $plan,
        int $quantity,
        float $price,
        PlanValuation $valuation,
        \DateTimeImmutable $date,
        LogOrigin $origin = LogOrigin::WORKFLOW,
        ?float $underlyingPrice = null,
        float $fees = 0.0,
    ): Execution {
        $pru = $valuation->pru ?? throw new \LogicException('Le plan ne détient aucune part.');
        $realizedPnl = $quantity * ($price - $pru) - $fees;

        $execution = (new Execution())
            ->setSide(ExecutionSide::SELL)
            ->setOrigin($origin)
            ->setTradeDate($date)
            ->setQuantity($quantity)
            ->setPrice(number_format($price, 4, '.', ''))
            ->setFees(number_format($fees, 2, '.', ''))
            ->setUnderlyingPrice(null === $underlyingPrice ? null : number_format($underlyingPrice, 4, '.', ''))
            ->setPruBefore(number_format($pru, 4, '.', ''))
            ->setRealizedPnl(number_format($realizedPnl, 2, '.', ''))
            ->setPhase($valuation->phase)
            ->setExposureBefore(number_format(min($valuation->exposurePercent, 999.99), 2, '.', ''));
        $line->addExecution($execution);
        $line->setSoldQuantity($line->getSoldQuantity() + $quantity);

        $message = sprintf(
            '%s de %d %s%s à %s € (phase %d)%s',
            LogOrigin::USER === $origin ? 'Vente hors stratégie' : 'Vente',
            $quantity,
            $plan->getVehicle()?->getSymbol(),
            $line->isCore() ? ' du CORE' : '',
            number_format($price, 2, ',', ' '),
            $valuation->phase->value,
            $fees > 0 ? sprintf(', frais %s €', number_format($fees, 2, ',', ' ')) : '',
        );
        $this->tradeLogger->log(LogAction::SELL, $message, $line, LogContext::CLOSED, $date, [
            'rank' => $line->getRank(),
            'quantity' => $quantity,
            'price' => $execution->getPrice(),
            'fees' => $execution->getFees(),
            'pru' => $execution->getPruBefore(),
            'realizedPnl' => $execution->getRealizedPnl(),
            'phase' => $valuation->phase->value,
            'exposure' => $execution->getExposureBefore(),
            'isCore' => $line->isCore(),
        ], $origin);

        return $execution;
    }

    /**
     * Vend des parts CORE, en commençant par les lignes achetées le plus tôt.
     *
     * C'est un seul ordre chez le courtier : ses frais sont répartis entre les lignes, selon les parts vendues.
     *
     * @param PlanValuation $valuation Valorisation du plan avant la vente, au prix de vente
     * @param float         $fees      Frais de courtage de l'ordre entier (€)
     *
     * @return list<Execution> Ventes enregistrées, dans l'ordre : une par ligne vendue
     */
    public function recordCore(
        TradingPlan $plan,
        int $quantity,
        float $price,
        PlanValuation $valuation,
        \DateTimeImmutable $date,
        LogOrigin $origin = LogOrigin::WORKFLOW,
        ?float $underlyingPrice = null,
        float $fees = 0.0,
    ): array {
        if (0 === $quantity) {
            return [];
        }

        // Les lignes vendues sont connues avant tout enregistrement : un manque de parts ne laisse aucune vente à moitié écrite
        $sold = [];
        $remaining = $quantity;
        foreach ($this->lineRepository->findCoreOldestFirst($plan) as $line) {
            $soldQuantity = min($remaining, $line->getQuantity());
            if ($soldQuantity <= 0) {
                continue;
            }
            $sold[] = [$line, $soldQuantity];
            $remaining -= $soldQuantity;
            if (0 === $remaining) {
                break;
            }
        }
        if ($remaining > 0) {
            throw new \LogicException(sprintf('Il manque %d parts CORE à vendre.', $remaining));
        }

        $lineFees = $this->feeSplitter->split($fees, array_map(static fn (array $item): int => $item[1], $sold));
        $executions = [];
        foreach ($sold as $index => [$line, $soldQuantity]) {
            $executions[] = $this->record($line, $plan, $soldQuantity, $price, $valuation, $date, $origin, $underlyingPrice, $lineFees[$index]);

            $line->setQuantity($line->getQuantity() - $soldQuantity);
            if (0 === $line->getQuantity()) {
                $line->setStatus(LineStatus::CLOSED);
            }
        }

        return $executions;
    }
}
