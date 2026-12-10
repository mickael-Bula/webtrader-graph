<?php

declare(strict_types=1);

namespace App\Engine;

use App\Broker\BrokerOrderStateResolver;
use App\Entity\Line;
use App\Entity\TradingPlan;
use App\Enum\LineStatus;
use App\Enum\LogAction;
use App\Enum\LogContext;
use App\MarketData\MarketDay;
use App\Repository\LineRepository;
use App\Service\TradeLogger;

/**
 * Signale dans le journal les ordres saisis chez le courtier dont la validité approche de son terme ou vient d'expirer.
 *
 * Chaque événement est journalisé une seule fois, à la première séance traitée qui le suit.
 */
final readonly class OrderExpiryWatcher
{
    public function __construct(
        private LineRepository $lineRepository,
        private BrokerOrderStateResolver $stateResolver,
        private TradeLogger $tradeLogger,
    ) {
    }

    /**
     * @param \DateTimeImmutable $previousDate Dernière séance traitée avant celle-ci
     */
    public function watch(TradingPlan $plan, MarketDay $marketDay, \DateTimeImmutable $previousDate): void
    {
        foreach ($this->lineRepository->findPlacedOrders($plan) as $line) {
            $expiresAt = $line->getExpiresAt();
            if (null === $expiresAt) {
                continue;
            }

            if ($expiresAt >= $previousDate && $expiresAt < $marketDay->date) {
                $this->logExpiry($line, $plan, $marketDay, $expiresAt);
                continue;
            }

            $renewalDate = $this->stateResolver->renewalDate($expiresAt);
            if (LineStatus::WAITING === $line->getStatus() && $renewalDate > $previousDate && $renewalDate <= $marketDay->date) {
                $this->log($line, $plan, $marketDay, "Ordre d'achat à renouveler avant le %s : %d %s à %s €", $expiresAt);
            }
        }
    }

    private function logExpiry(Line $line, TradingPlan $plan, MarketDay $marketDay, \DateTimeImmutable $expiresAt): void
    {
        $this->log($line, $plan, $marketDay, LineStatus::CANCELLED === $line->getStatus()
            ? "Ordre d'achat expiré chez le courtier le %s, plus rien à annuler : %d %s à %s €"
            : "Ordre d'achat expiré chez le courtier le %s, à saisir de nouveau : %d %s à %s €", $expiresAt);
    }

    private function log(Line $line, TradingPlan $plan, MarketDay $marketDay, string $format, \DateTimeImmutable $expiresAt): void
    {
        $message = sprintf(
            $format,
            $expiresAt->format('d/m/Y'),
            $line->getPlacedQuantity(),
            $plan->getVehicle()?->getSymbol(),
            number_format((float) $line->getPlacedVehicleLimit(), 2, ',', ' '),
        );
        $this->tradeLogger->log(LogAction::TRAILING_ADJUSTMENT, $message, $line, LogContext::WAITING, $marketDay->date, [
            'rank' => $line->getRank(),
            'expiresAt' => $expiresAt->format('Y-m-d'),
        ]);
    }
}
