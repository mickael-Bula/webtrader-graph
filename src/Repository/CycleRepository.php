<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Cycle;
use App\Entity\Line;
use App\Entity\TradingPlan;
use App\Enum\CycleOrigin;
use App\Enum\CycleStatus;
use App\Enum\LineStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Cycle>
 */
class CycleRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Cycle::class);
    }

    /**
     * Retourne le cycle de la stratégie qui attend son premier achat. La base garantit qu'il n'y en a qu'un par plan.
     */
    public function findWaiting(TradingPlan $plan): ?Cycle
    {
        return $this->findOneBy(['tradingPlan' => $plan, 'status' => CycleStatus::WAITING, 'origin' => CycleOrigin::WORKFLOW]);
    }

    /**
     * Indique si la première ligne d'un cycle de la stratégie a été achetée à cette date.
     */
    public function wasTriggeredOn(TradingPlan $plan, \DateTimeImmutable $date): bool
    {
        return $this->count(['tradingPlan' => $plan, 'triggeredOn' => $date, 'origin' => CycleOrigin::WORKFLOW]) > 0;
    }

    /**
     * Retourne les cycles manuels en cours du plan, du plus ancien au plus récent : ceux qu'une position peut rejoindre.
     *
     * @return list<Cycle>
     */
    public function findRunningManual(TradingPlan $plan): array
    {
        return $this->findBy(
            ['tradingPlan' => $plan, 'status' => CycleStatus::RUNNING, 'origin' => CycleOrigin::MANUAL],
            ['triggeredOn' => 'ASC', 'id' => 'ASC'],
        );
    }

    /**
     * Retourne les cycles en cours qui n'ont plus d'ordre en attente, même destiné au CORE, ni de ligne de trading en cours.
     *
     * @return list<Cycle>
     */
    public function findCompleted(TradingPlan $plan): array
    {
        return array_values($this->createQueryBuilder('cycle')
            ->where('cycle.tradingPlan = :plan')
            ->andWhere('cycle.status = :cycleRunning')
            ->andWhere('NOT EXISTS (SELECT line.id FROM '.Line::class.' line WHERE line.cycle = cycle AND (line.status = :waiting OR (line.status = :running AND line.isCore = false)))')
            ->setParameter('plan', $plan)
            ->setParameter('cycleRunning', CycleStatus::RUNNING)
            ->setParameter('waiting', LineStatus::WAITING)
            ->setParameter('running', LineStatus::RUNNING)
            ->orderBy('cycle.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult());
    }
}
