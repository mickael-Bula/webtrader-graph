<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\LogEntry;
use App\Entity\TradingPlan;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<LogEntry>
 */
class LogEntryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LogEntry::class);
    }

    /**
     * Retourne les entrées d'un plan pour les séances qui suivent une date, par ordre chronologique.
     *
     * @return list<LogEntry>
     */
    public function findAfterDate(TradingPlan $plan, \DateTimeImmutable $date): array
    {
        return array_values($this->createQueryBuilder('entry')
            ->where('entry.tradingPlan = :plan')
            ->andWhere('entry.marketDate > :date')
            ->setParameter('plan', $plan)
            ->setParameter('date', $date, Types::DATE_IMMUTABLE)
            ->orderBy('entry.marketDate', 'ASC')
            ->addOrderBy('entry.id', 'ASC')
            ->getQuery()
            ->getResult());
    }
}
