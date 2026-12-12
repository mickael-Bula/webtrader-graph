<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Cycle;
use App\Entity\Execution;
use App\Entity\Line;
use App\Entity\LogEntry;
use App\Enum\CycleOrigin;
use App\Enum\ExecutionSide;
use App\Enum\LineStatus;
use App\Enum\LogAction;
use App\Enum\LogContext;
use App\Enum\LogOrigin;
use App\Repository\LogEntryRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Supprime une position saisie à la main par erreur, comme si elle n'avait jamais été achetée.
 */
final readonly class PositionRemover
{
    public function __construct(
        private SaleRecalculator $saleRecalculator,
        private LogEntryRepository $logEntryRepository,
        private TradeLogger $tradeLogger,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Les achats du moteur font partie de la stratégie, et une position vendue, même en partie, a déjà eu des effets.
     */
    public function canRemove(Line $line): bool
    {
        return $this->isManual($line) && LineStatus::RUNNING === $line->getStatus() && null !== $this->onlyPurchase($line);
    }

    /**
     * Une ligne d'un cycle manuel a toujours été saisie par l'utilisateur.
     */
    public function isManual(Line $line): bool
    {
        return CycleOrigin::MANUAL === $line->getCycle()?->getOrigin();
    }

    /**
     * Supprime la ligne et son achat, ainsi que son cycle s'il ne contient rien d'autre. Les ventes d'autres lignes, faites
     * après cet achat, gardent leur phase et leurs quantités ; leur PRU et leur plus-value sont recalculés.
     *
     * @throws \DomainException si la position vient du moteur, ou si elle a été vendue, même en partie
     */
    public function remove(Line $line): void
    {
        if (!$this->isManual($line)) {
            throw new \DomainException('Seule une position saisie à la main peut être supprimée.');
        }
        $purchase = $this->onlyPurchase($line);
        if (null === $purchase || LineStatus::RUNNING !== $line->getStatus()) {
            throw new \DomainException('Cette position a déjà été vendue, au moins en partie : elle ne peut plus être supprimée.');
        }
        $cycle = $line->getCycle() ?? throw new \LogicException('La ligne doit avoir un cycle.');
        $plan = $cycle->getTradingPlan() ?? throw new \LogicException('La ligne doit appartenir à un plan.');

        $recalculatedSales = $this->saleRecalculator->recalculateWithout($plan, $purchase);

        $this->unlinkLogEntries(['line' => $line], static fn (LogEntry $entry): LogEntry => $entry->setLine(null));
        $cycle->removeLine($line);
        $this->entityManager->remove($purchase);
        $this->entityManager->remove($line);

        $isCycleEmpty = $cycle->getLines()->isEmpty();
        if ($isCycleEmpty) {
            $this->unlinkLogEntries(['cycle' => $cycle], static fn (LogEntry $entry): LogEntry => $entry->setCycle(null));
            $this->entityManager->remove($cycle);
        } else {
            $this->updateStart($cycle);
        }

        $message = sprintf(
            'Position supprimée : %d %s achetées à %s € le %s%s',
            $purchase->getQuantity(),
            $plan->getVehicle()?->getSymbol(),
            number_format((float) $purchase->getPrice(), 2, ',', ' '),
            $purchase->getTradeDate()?->format('d/m/Y'),
            $line->isCore() ? ', en CORE' : '',
        );
        $this->tradeLogger->log(LogAction::POSITION_CLEANUP, $message, $isCycleEmpty ? $plan : $cycle, LogContext::RUNNING, $this->clock->now()->setTime(0, 0), [
            'rank' => $line->getRank(),
            'isCore' => $line->isCore(),
            'quantity' => $purchase->getQuantity(),
            'price' => $purchase->getPrice(),
            'fees' => $purchase->getFees(),
            'recalculatedSales' => $recalculatedSales,
        ], LogOrigin::USER);

        $this->entityManager->flush();
    }

    /**
     * Achat d'une ligne qui n'a connu aucune autre opération ; null sinon.
     */
    private function onlyPurchase(Line $line): ?Execution
    {
        $execution = 1 === $line->getExecutions()->count() ? $line->getExecutions()->first() : false;

        return false !== $execution && ExecutionSide::BUY === $execution->getSide() ? $execution : null;
    }

    /**
     * Le cycle commence au plus ancien achat de ses lignes restantes.
     */
    private function updateStart(Cycle $cycle): void
    {
        $dates = [];
        foreach ($cycle->getLines() as $line) {
            foreach ($line->getExecutions() as $execution) {
                if (ExecutionSide::BUY === $execution->getSide() && null !== $execution->getTradeDate()) {
                    $dates[] = $execution->getTradeDate();
                }
            }
        }
        if ([] !== $dates) {
            $cycle->setTriggeredOn(min($dates));
        }
    }

    /**
     * La base délierait ces entrées elle-même, mais Doctrine échoue si elles sont chargées et pointent vers un objet disparu.
     *
     * @param array<string, Line|Cycle> $criteria
     * @param \Closure(LogEntry): mixed $unlink
     */
    private function unlinkLogEntries(array $criteria, \Closure $unlink): void
    {
        foreach ($this->logEntryRepository->findBy($criteria) as $entry) {
            $unlink($entry);
        }
    }
}
