<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Execution;
use App\Entity\Line;
use App\Entity\TradingPlan;
use App\Enum\CycleOrigin;
use App\Enum\ExecutionSide;
use App\Enum\LineStatus;
use App\MarketData\MarketDay;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Line>
 */
class LineRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Line::class);
    }

    /**
     * Compte les parts détenues par un plan. Le statut des cycles n'intervient pas : un cycle clôturé peut garder du CORE.
     *
     * @return array{trading: int, core: int}
     */
    public function countHeldShares(TradingPlan $plan): array
    {
        $rows = $this->createQueryBuilder('line')
            ->select('line.isCore, SUM(line.quantity) AS quantity')
            ->join('line.cycle', 'cycle')
            ->where('cycle.tradingPlan = :plan')
            ->andWhere('line.status = :running')
            ->setParameter('plan', $plan)
            ->setParameter('running', LineStatus::RUNNING)
            ->groupBy('line.isCore')
            ->getQuery()
            ->getArrayResult();

        $held = ['trading' => 0, 'core' => 0];
        foreach ($rows as $row) {
            $held[$row['isCore'] ? 'core' : 'trading'] = (int) $row['quantity'];
        }

        return $held;
    }

    /**
     * Retourne les ordres d'achat en attente de la stratégie, du seuil le plus haut au plus bas. Les ordres saisis
     * manuellement n'en font pas partie.
     *
     * @return list<Line>
     */
    public function findPendingOrders(TradingPlan $plan): array
    {
        return array_values($this->createQueryBuilder('line')
            ->addSelect('cycle')
            ->join('line.cycle', 'cycle')
            ->where('cycle.tradingPlan = :plan')
            ->andWhere('cycle.origin = :workflow')
            ->andWhere('line.status = :waiting')
            ->setParameter('plan', $plan)
            ->setParameter('workflow', CycleOrigin::WORKFLOW)
            ->setParameter('waiting', LineStatus::WAITING)
            ->orderBy('line.underlyingBuyLimit', \SortDirection::Descending)
            ->addOrderBy('line.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult());
    }

    /**
     * Retourne les ordres d'un plan dont la saisie chez le courtier a été confirmée : en attente, ou annulés par la
     * stratégie mais pas encore chez le courtier.
     *
     * @return list<Line>
     */
    public function findPlacedOrders(TradingPlan $plan): array
    {
        return array_values($this->createQueryBuilder('line')
            ->join('line.cycle', 'cycle')
            ->where('cycle.tradingPlan = :plan')
            ->andWhere('line.status IN (:statuses)')
            ->andWhere('line.placedQuantity IS NOT NULL')
            ->setParameter('plan', $plan)
            ->setParameter('statuses', [LineStatus::WAITING, LineStatus::CANCELLED])
            ->orderBy('line.underlyingBuyLimit', \SortDirection::Descending)
            ->addOrderBy('line.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult());
    }

    /**
     * Retourne les lignes de trading dont la cible de revente a été atteinte pendant la séance, de la plus basse à la plus haute.
     *
     * Les lignes achetées le jour même sont exclues : on ignore si le plus haut de la séance a précédé l'achat.
     *
     * @return list<Line>
     */
    public function findReachedTargets(TradingPlan $plan, MarketDay $marketDay): array
    {
        return array_values($this->createQueryBuilder('line')
            ->join('line.cycle', 'cycle')
            ->where('cycle.tradingPlan = :plan')
            ->andWhere('line.status = :running')
            ->andWhere('line.isCore = false')
            ->andWhere('line.vehicleSellTarget <= :high')
            ->andWhere('NOT EXISTS (SELECT execution.id FROM '.Execution::class.' execution WHERE execution.line = line AND execution.side = :buy AND execution.tradeDate >= :date)')
            ->setParameter('plan', $plan)
            ->setParameter('running', LineStatus::RUNNING)
            ->setParameter('high', $marketDay->vehicle->high)
            ->setParameter('buy', ExecutionSide::BUY)
            ->setParameter('date', $marketDay->date, Types::DATE_IMMUTABLE)
            ->orderBy('line.vehicleSellTarget', \SortDirection::Ascending)
            ->addOrderBy('line.id', \SortDirection::Descending)
            ->getQuery()
            ->getResult());
    }

    /**
     * Retourne les lignes CORE détenues par un plan, de la plus ancienne à la plus récente selon leur date d'achat.
     *
     * Un reliquat de phase 2 n'a pas d'achat propre : il prend la date d'achat de sa ligne d'origine. La date de saisie
     * ne compte pas, une position ajoutée à la main pouvant être antérieure aux lignes déjà enregistrées.
     *
     * @return list<Line>
     */
    public function findCoreOldestFirst(TradingPlan $plan): array
    {
        return array_values($this->createQueryBuilder('line')
            ->addSelect('COALESCE(purchase.tradeDate, parentPurchase.tradeDate) AS HIDDEN purchaseDate')
            ->join('line.cycle', 'cycle')
            ->leftJoin('line.executions', 'purchase', 'WITH', 'purchase.side = :buy')
            ->leftJoin('line.parentLine', 'parent')
            ->leftJoin('parent.executions', 'parentPurchase', 'WITH', 'parentPurchase.side = :buy')
            ->where('cycle.tradingPlan = :plan')
            ->andWhere('line.status = :running')
            ->andWhere('line.isCore = true')
            ->setParameter('plan', $plan)
            ->setParameter('running', LineStatus::RUNNING)
            ->setParameter('buy', ExecutionSide::BUY)
            ->orderBy('purchaseDate', \SortDirection::Ascending)
            ->addOrderBy('line.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult());
    }

    /**
     * Compte les parts CORE qu'un plan détenait à une date incluse, d'après les opérations enregistrées.
     *
     * Les parts d'une ligne sont ses achats moins ses ventes jusqu'à la date. Un reliquat de phase 2 n'a pas d'achat propre :
     * il compte, avec ses parts de départ, si sa ligne d'origine était achetée à cette date.
     */
    public function countCoreSharesAt(TradingPlan $plan, \DateTimeImmutable $date): int
    {
        $coreLines = $this->createQueryBuilder('line')
            ->select('line.id AS id, IDENTITY(line.parentLine) AS parentId, line.initialQuantity AS initialQuantity')
            ->join('line.cycle', 'cycle')
            ->where('cycle.tradingPlan = :plan')
            ->andWhere('line.isCore = true')
            ->setParameter('plan', $plan)
            ->getQuery()
            ->getArrayResult();
        if ([] === $coreLines) {
            return 0;
        }

        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(execution.line) AS lineId, execution.side AS side, SUM(execution.quantity) AS quantity')
            ->from(Execution::class, 'execution')
            ->join('execution.line', 'line')
            ->join('line.cycle', 'cycle')
            ->where('cycle.tradingPlan = :plan')
            ->andWhere('execution.tradeDate <= :date')
            ->setParameter('plan', $plan)
            ->setParameter('date', $date, Types::DATE_IMMUTABLE)
            ->groupBy('execution.line')
            ->addGroupBy('execution.side')
            ->getQuery()
            ->getArrayResult();

        $bought = [];
        $sold = [];
        foreach ($rows as $row) {
            if (ExecutionSide::BUY === $row['side']) {
                $bought[(int) $row['lineId']] = (int) $row['quantity'];
            } else {
                $sold[(int) $row['lineId']] = (int) $row['quantity'];
            }
        }

        $held = 0;
        foreach ($coreLines as $line) {
            $start = $bought[(int) $line['id']] ?? 0;
            if (0 === $start && null !== $line['parentId'] && isset($bought[(int) $line['parentId']])) {
                $start = (int) $line['initialQuantity'];
            }
            $held += max(0, $start - ($sold[(int) $line['id']] ?? 0));
        }

        return $held;
    }

    /**
     * Retourne les reliquats d'un plan, détenus ou vendus : les parts gratuites laissées par les ventes de phase 2.
     *
     * @return list<Line>
     */
    public function findRemainders(TradingPlan $plan): array
    {
        return array_values($this->createQueryBuilder('line')
            ->join('line.cycle', 'cycle')
            ->where('cycle.tradingPlan = :plan')
            ->andWhere('line.parentLine IS NOT NULL')
            ->setParameter('plan', $plan)
            ->orderBy('line.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult());
    }

    /**
     * Retourne les lignes détenues par un plan, avec leur achat, des plus récentes aux plus anciennes.
     *
     * @return list<Line>
     */
    public function findHeld(TradingPlan $plan): array
    {
        return array_values($this->createQueryBuilder('line')
            ->addSelect('cycle', 'execution', 'parent', 'parentExecution')
            ->join('line.cycle', 'cycle')
            ->leftJoin('line.executions', 'execution')
            ->leftJoin('line.parentLine', 'parent')
            ->leftJoin('parent.executions', 'parentExecution')
            ->where('cycle.tradingPlan = :plan')
            ->andWhere('line.status = :running')
            ->setParameter('plan', $plan)
            ->setParameter('running', LineStatus::RUNNING)
            ->orderBy('cycle.id', \SortDirection::Descending)
            ->addOrderBy('line.id', \SortDirection::Descending)
            ->getQuery()
            ->getResult());
    }
}
