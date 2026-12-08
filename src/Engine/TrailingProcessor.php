<?php

declare(strict_types=1);

namespace App\Engine;

use App\Entity\Cycle;
use App\Entity\TradingPlan;
use App\Enum\LogAction;
use App\Enum\LogContext;
use App\MarketData\MarketDay;
use App\Repository\CycleRepository;
use App\Service\TradeLogger;
use App\Strategy\GridCalculator;

/**
 * Remonte les seuils d'achat du cycle en attente quand le sous-jacent atteint un nouveau plus haut.
 *
 * Les limites sur le véhicule sont ensuite recalculées par LimitRefresher.
 */
final readonly class TrailingProcessor
{
    public function __construct(
        private CycleRepository $cycleRepository,
        private GridCalculator $gridCalculator,
        private TradeLogger $tradeLogger,
    ) {
    }

    /**
     * Appeler flush() avant, pour tenir compte des achats de la séance, et après, pour enregistrer les nouveaux seuils.
     *
     * @return Cycle|null Cycle dont les seuils ont été remontés
     */
    public function process(TradingPlan $plan, MarketDay $marketDay): ?Cycle
    {
        $cycle = $this->cycleRepository->findWaiting($plan);
        $high = (float) $marketDay->underlying->high;
        if (null === $cycle || $high <= (float) $cycle->getReferenceHigh()) {
            return null;
        }

        // Le plus haut d'une séance d'achat précède la baisse : il dépasse forcément celui du cycle qui vient de s'ouvrir
        if ($this->cycleRepository->wasTriggeredOn($plan, $marketDay->date)) {
            return null;
        }

        $formerHigh = $cycle->getReferenceHigh();
        $thresholds = $this->gridCalculator->calculate($high, $plan->getSpread(), $plan->getLinesPerCycle());
        foreach ($cycle->getLines() as $line) {
            $threshold = $thresholds[$line->getRank()] ?? throw new \LogicException('Chaque ligne du cycle doit avoir un seuil.');
            $line->setUnderlyingBuyLimit($this->decimal($threshold));
        }

        $cycle
            ->setReferenceHigh($this->decimal($high))
            ->setEntrypoint($this->decimal($thresholds[1]));
        $plan
            ->setUpperRange($cycle->getReferenceHigh())
            ->setBuyLimit($cycle->getEntrypoint());

        $message = sprintf('Nouveau plus haut : %s', number_format($high, 2, ',', ' '));
        $this->tradeLogger->log(LogAction::TRAILING_ADJUSTMENT, $message, $cycle, LogContext::ENTRYPOINT, $marketDay->date, [
            'formerReferenceHigh' => $formerHigh,
            'referenceHigh' => $cycle->getReferenceHigh(),
            'entrypoint' => $cycle->getEntrypoint(),
        ]);

        return $cycle;
    }

    private function decimal(float $value): string
    {
        return number_format($value, 4, '.', '');
    }
}
