<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\MarketHoliday;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MarketHoliday>
 */
class MarketHolidayRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MarketHoliday::class);
    }

    /**
     * Ajoute les jours fermés absents, sans modifier ceux qui existent déjà (une ligne corrigée à la main est conservée).
     * Écrit directement en base : les entités déjà chargées ne sont pas rafraîchies.
     *
     * @param array<string, string> $holidays Libellé de chaque jour, indexé par date (AAAA-MM-JJ)
     *
     * @return int Nombre de jours ajoutés
     */
    public function insertMissing(string $exchange, array $holidays): int
    {
        if ([] === $holidays) {
            return 0;
        }

        $values = [];
        $parameters = [];
        foreach ($holidays as $date => $label) {
            $values[] = '(?, ?, ?)';
            array_push($parameters, $exchange, $date, $label);
        }

        // Syntaxe propre à PostgreSQL, comme l'upsert des cotations
        $sql = sprintf(
            'INSERT INTO market_holiday (exchange, date, label) VALUES %s ON CONFLICT (exchange, date) DO NOTHING',
            implode(', ', $values),
        );

        return (int) $this->getEntityManager()->getConnection()->executeStatement($sql, $parameters);
    }

    /**
     * Retourne les années de la période, bornes incluses, sans aucun jour fermé enregistré pour la place :
     * leurs fériés seraient pris pour des séances manquantes.
     *
     * @return list<int>
     */
    public function findYearsWithoutHolidays(string $exchange, int $fromYear, int $toYear): array
    {
        $years = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT CAST(EXTRACT(YEAR FROM date) AS INT) FROM market_holiday WHERE exchange = ? AND date BETWEEN ? AND ?',
            [$exchange, sprintf('%d-01-01', $fromYear), sprintf('%d-12-31', $toYear)],
        );

        return array_values(array_diff(range($fromYear, $toYear), array_map('intval', $years)));
    }

    /**
     * Retourne les jours fermés d'une place sur une période, bornes incluses, du premier au dernier.
     *
     * @return list<\DateTimeImmutable>
     */
    public function findDatesBetween(string $exchange, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $rows = $this->createQueryBuilder('holiday')
            ->select('holiday.date')
            ->where('holiday.exchange = :exchange')
            ->andWhere('holiday.date BETWEEN :from AND :to')
            ->setParameter('exchange', $exchange)
            ->setParameter('from', $from, Types::DATE_IMMUTABLE)
            ->setParameter('to', $to, Types::DATE_IMMUTABLE)
            ->orderBy('holiday.date', \SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();

        return array_column($rows, 'date');
    }
}
