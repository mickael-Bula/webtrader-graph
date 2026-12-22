<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\TradingPlan;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TradingPlan>
 */
class TradingPlanRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TradingPlan::class);
    }

    /**
     * @return list<int>
     */
    public function findEnabledIds(): array
    {
        $rows = $this->createQueryBuilder('plan')
            ->select('plan.id')
            ->where('plan.isEnabled = true')
            ->orderBy('plan.id', \SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();

        return array_column($rows, 'id');
    }
}
