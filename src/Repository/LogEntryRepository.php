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
     * Retourne les entrées des dernières séances journalisées d'un plan, des plus récentes aux plus anciennes.
     *
     * @param int $sessions Nombre de séances, parmi celles qui ont au moins une entrée
     *
     * @return list<LogEntry>
     */
    public function findRecentSessions(TradingPlan $plan, int $sessions = 15): array
    {
        // Le DQL n'accepte pas de LIMIT dans une sous-requête : la date de la plus ancienne séance est lue à part
        $dates = $this->createQueryBuilder('entry')
            ->select('DISTINCT entry.marketDate')
            ->where('entry.tradingPlan = :plan')
            ->andWhere('entry.marketDate IS NOT NULL')
            ->setParameter('plan', $plan)
            ->orderBy('entry.marketDate', \SortDirection::Descending)
            ->setMaxResults($sessions)
            ->getQuery()
            ->getSingleColumnResult();
        if ([] === $dates) {
            return [];
        }

        return array_values($this->createQueryBuilder('entry')
            ->where('entry.tradingPlan = :plan')
            ->andWhere('entry.marketDate >= :since')
            ->setParameter('plan', $plan)
            ->setParameter('since', new \DateTimeImmutable((string) end($dates)), Types::DATE_IMMUTABLE)
            ->orderBy('entry.marketDate', \SortDirection::Descending)
            ->addOrderBy('entry.id', \SortDirection::Descending)
            ->getQuery()
            ->getResult());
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
            ->orderBy('entry.marketDate', \SortDirection::Ascending)
            ->addOrderBy('entry.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult());
    }
}
