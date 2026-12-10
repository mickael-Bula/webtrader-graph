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
            ->orderBy('line.underlyingBuyLimit', 'DESC')
            ->addOrderBy('line.id', 'ASC')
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
            ->orderBy('line.underlyingBuyLimit', 'DESC')
            ->addOrderBy('line.id', 'ASC')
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
            ->orderBy('line.vehicleSellTarget', 'ASC')
            ->addOrderBy('line.id', 'DESC')
            ->getQuery()
            ->getResult());
    }

    /**
     * Retourne les lignes CORE détenues par un plan, de la plus récente à la plus ancienne.
     *
     * @return list<Line>
     */
    public function findCoreLifo(TradingPlan $plan): array
    {
        return array_values($this->createQueryBuilder('line')
            ->join('line.cycle', 'cycle')
            ->where('cycle.tradingPlan = :plan')
            ->andWhere('line.status = :running')
            ->andWhere('line.isCore = true')
            ->setParameter('plan', $plan)
            ->setParameter('running', LineStatus::RUNNING)
            ->orderBy('line.id', 'DESC')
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
            ->orderBy('cycle.id', 'DESC')
            ->addOrderBy('line.id', 'DESC')
            ->getQuery()
            ->getResult());
    }
}
