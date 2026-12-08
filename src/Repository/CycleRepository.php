<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Cycle;
use App\Entity\TradingPlan;
use App\Enum\CycleOrigin;
use App\Enum\CycleStatus;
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
}
