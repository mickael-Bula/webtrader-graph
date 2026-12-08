<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Line;
use App\Entity\TradingPlan;
use App\Enum\LineStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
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
}
