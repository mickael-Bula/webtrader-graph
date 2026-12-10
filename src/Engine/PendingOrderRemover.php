<?php

declare(strict_types=1);

namespace App\Engine;

use App\Entity\Cycle;
use App\Enum\LineStatus;
use App\Enum\LogAction;
use App\Enum\LogContext;
use App\MarketData\MarketDay;
use App\Repository\LogEntryRepository;
use App\Service\TradeLogger;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Retire les ordres d'achat en attente d'un cycle. Les lignes achetées sont conservées.
 *
 * Un ordre jamais saisi chez le courtier est supprimé. Un ordre saisi passe au statut annulé : il reste affiché, à
 * annuler chez le courtier, jusqu'à ce que l'utilisateur le confirme ou que sa validité expire.
 */
final readonly class PendingOrderRemover
{
    public function __construct(
        private LogEntryRepository $logEntryRepository,
        private TradeLogger $tradeLogger,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Appeler flush() avant, pour tenir compte des dernières entrées du journal, et après, pour enregistrer les suppressions.
     *
     * @param string $reason Motif de la suppression, affiché dans le journal
     *
     * @return int Nombre d'ordres retirés, supprimés ou annulés
     */
    public function remove(Cycle $cycle, MarketDay $marketDay, string $reason): int
    {
        $count = 0;
        foreach ($cycle->getLines()->toArray() as $line) {
            if (LineStatus::WAITING !== $line->getStatus()) {
                continue;
            }

            // Un ordre saisi chez le courtier est conservé, annulé, jusqu'à ce que son annulation y soit confirmée
            $isPlaced = $line->isPlacedOn($marketDay->date);
            $message = sprintf(
                $isPlaced ? "Ordre d'achat à annuler chez le courtier : %d %s à %s € (%s)" : "Ordre d'achat supprimé : %d %s à %s € (%s)",
                $line->getInitialQuantity(),
                $cycle->getTradingPlan()?->getVehicle()?->getSymbol(),
                number_format((float) $line->getVehicleBuyLimit(), 2, ',', ' '),
                $reason,
            );
            $this->tradeLogger->log(LogAction::POSITION_CLEANUP, $message, $cycle, LogContext::WAITING, $marketDay->date, [
                'rank' => $line->getRank(),
                'quantity' => $line->getInitialQuantity(),
                'underlyingBuyLimit' => $line->getUnderlyingBuyLimit(),
                'vehicleBuyLimit' => $line->getVehicleBuyLimit(),
                'placed' => $isPlaced,
            ]);
            ++$count;

            if ($isPlaced) {
                $line->setStatus(LineStatus::CANCELLED);
                continue;
            }

            // La base délierait ces entrées elle-même, mais Doctrine échoue si elles sont chargées et pointent vers une ligne disparue
            foreach ($this->logEntryRepository->findBy(['line' => $line]) as $entry) {
                $entry->setLine(null);
            }

            $cycle->removeLine($line);
            $this->entityManager->remove($line);
        }

        return $count;
    }
}
