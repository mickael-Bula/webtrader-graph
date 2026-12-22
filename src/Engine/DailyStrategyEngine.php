<?php

declare(strict_types=1);

namespace App\Engine;

use App\Entity\QuoteGap;
use App\Entity\TradingPlan;
use App\MarketData\MarketDay;
use App\Repository\CycleRepository;
use App\Repository\QuoteGapRepository;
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
        private QuoteGapRepository $quoteGapRepository,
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
     * S'arrête avant une séance manquante du véhicule ou de son sous-jacent : le moteur ne revenant jamais sur une
     * séance passée, la traiter plus tard serait impossible. Les séances suivantes attendent qu'elle soit comblée ou écartée.
     *
     * @return int Nombre de séances traitées
     *
     * @throws \DomainException si le plan n'a pas de date de départ
     */
    public function run(TradingPlan $plan): int
    {
        $vehicle = $plan->getVehicle() ?? throw new \LogicException('Le plan doit avoir un véhicule.');
        $marketDays = $this->quoteRepository->findMarketDays($vehicle, $this->lastProcessedDate($plan)->modify('+1 day'));
        $blockingDate = $this->findBlockingGap($plan)?->getTradingDate();

        $count = 0;
        foreach ($marketDays as $marketDay) {
            if (null !== $blockingDate && $marketDay->date > $blockingDate) {
                break;
            }
            $this->process($plan, $marketDay);
            ++$count;
        }

        return $count;
    }

    /**
     * Retourne la plus ancienne séance manquante, pour le véhicule ou son sous-jacent, qui empêche de traiter les suivantes.
     *
     * @throws \DomainException si le plan n'a pas de date de départ
     */
    public function findBlockingGap(TradingPlan $plan): ?QuoteGap
    {
        $vehicle = $plan->getVehicle() ?? throw new \LogicException('Le plan doit avoir un véhicule.');
        $instruments = array_filter([$vehicle, $vehicle->getUnderlying()]);

        return $this->quoteGapRepository->findFirstOpenAfter($instruments, $this->lastProcessedDate($plan));
    }

    /**
     * Traite une séance, en une seule transaction : en cas d'erreur, rien n'est enregistré.
     *
     * @throws \DomainException si la séance a déjà été traitée, si une séance antérieure manque encore, ou si le plan
     *                          n'a pas de date de départ
     */
    public function process(TradingPlan $plan, MarketDay $marketDay): void
    {
        if ($marketDay->date <= $this->lastProcessedDate($plan)) {
            throw new \DomainException(sprintf('La séance du %s a déjà été traitée.', $marketDay->date->format('d/m/Y')));
        }

        $gap = $this->findBlockingGap($plan);
        if (null !== $gap && $marketDay->date > $gap->getTradingDate()) {
            $message = 'La séance du %s ne peut pas être traitée : celle du %s manque encore pour %s.';

            throw new \DomainException(sprintf($message, $marketDay->date->format('d/m/Y'), $gap->getTradingDate()?->format('d/m/Y'), $gap->getInstrument()?->getSymbol()));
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
