<?php

declare(strict_types=1);

namespace App\Engine;

use App\Entity\TradingPlan;
use App\MarketData\MarketDay;
use App\Repository\CycleRepository;
use App\Repository\QuoteRepository;
use App\Service\SnapshotRecorder;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Applique la stratégie à un plan, séance par séance.
 */
final readonly class DailyStrategyEngine
{
    public function __construct(
        private QuoteRepository $quoteRepository,
        private CycleRepository $cycleRepository,
        private SaleProcessor $saleProcessor,
        private PurchaseProcessor $purchaseProcessor,
        private CycleCloser $cycleCloser,
        private CycleOpener $cycleOpener,
        private TrailingProcessor $trailingProcessor,
        private LimitRefresher $limitRefresher,
        private PendingCoreRefresher $pendingCoreRefresher,
        private OrderExpiryWatcher $orderExpiryWatcher,
        private SnapshotRecorder $snapshotRecorder,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Traite les séances qui ne l'ont pas encore été. Relancer le moteur sans nouvelle cotation ne change rien.
     *
     * @return int Nombre de séances traitées
     *
     * @throws \DomainException si le plan n'a pas de date de départ
     */
    public function run(TradingPlan $plan): int
    {
        $vehicle = $plan->getVehicle() ?? throw new \LogicException('Le plan doit avoir un véhicule.');
        $marketDays = $this->quoteRepository->findMarketDays($vehicle, $this->lastProcessedDate($plan)->modify('+1 day'));

        foreach ($marketDays as $marketDay) {
            $this->process($plan, $marketDay);
        }

        return \count($marketDays);
    }

    /**
     * Traite une séance, en une seule transaction : en cas d'erreur, rien n'est enregistré.
     *
     * @throws \DomainException si la séance a déjà été traitée, ou si le plan n'a pas de date de départ
     */
    public function process(TradingPlan $plan, MarketDay $marketDay): void
    {
        if ($marketDay->date <= $this->lastProcessedDate($plan)) {
            throw new \DomainException(sprintf('La séance du %s a déjà été traitée.', $marketDay->date->format('d/m/Y')));
        }

        $this->entityManager->wrapInTransaction(function () use ($plan, $marketDay): void {
            // Pendant la séance : exécution des ordres saisis chez le courtier
            $this->saleProcessor->process($plan, $marketDay);
            $this->purchaseProcessor->process($plan, $marketDay);

            // Après la clôture : mise à jour des cycles, puis des ordres pour la séance suivante
            $this->cycleCloser->close($plan, $marketDay);
            $this->entityManager->flush();

            $this->openMissingCycle($plan, $marketDay);
            $raisedCycle = $this->trailingProcessor->process($plan, $marketDay);
            $this->entityManager->flush();

            $this->limitRefresher->refresh($plan, $marketDay, $raisedCycle);
            $this->pendingCoreRefresher->refresh($plan, $marketDay);
            $this->orderExpiryWatcher->watch($plan, $marketDay, $this->lastProcessedDate($plan));
            $plan->setLastProcessedDate($marketDay->date);
            $this->entityManager->flush();

            $this->snapshotRecorder->record($plan, $marketDay);
        });
    }

    /**
     * Un plan a toujours un cycle en attente, sauf s'il a été créé avant que la configuration n'ouvre le premier.
     */
    private function openMissingCycle(TradingPlan $plan, MarketDay $marketDay): void
    {
        if (null !== $this->cycleRepository->findWaiting($plan)) {
            return;
        }

        $this->cycleOpener->open($plan, (float) ($plan->getUpperRange() ?? $marketDay->underlying->high), $marketDay);
        $this->entityManager->flush();
    }

    private function lastProcessedDate(TradingPlan $plan): \DateTimeImmutable
    {
        return $plan->getLastProcessedDate() ?? throw new \DomainException("Le plan n'a pas de date de départ.");
    }
}
