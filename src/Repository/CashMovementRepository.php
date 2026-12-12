<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\CashMovement;
use App\Entity\Portfolio;
use App\Enum\CashMovementType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CashMovement>
 */
class CashMovementRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CashMovement::class);
    }

    /**
     * Retourne les mouvements d'un portefeuille, du plus récent au plus ancien.
     *
     * @return list<CashMovement>
     */
    public function findByPortfolio(Portfolio $portfolio): array
    {
        return array_values($this->createQueryBuilder('movement')
            ->where('movement.portfolio = :portfolio')
            ->setParameter('portfolio', $portfolio)
            ->orderBy('movement.valueDate', 'DESC')
            ->addOrderBy('movement.id', 'DESC')
            ->getQuery()
            ->getResult());
    }

    /**
     * Retourne le total des apports moins celui des retraits, jusqu'à une date incluse (€).
     */
    public function sumUntil(Portfolio $portfolio, \DateTimeImmutable $date): float
    {
        return (float) $this->createQueryBuilder('movement')
            ->select('SUM(CASE WHEN movement.type = :deposit THEN movement.amount ELSE -movement.amount END)')
            ->where('movement.portfolio = :portfolio')
            ->andWhere('movement.valueDate <= :date')
            ->setParameter('portfolio', $portfolio)
            ->setParameter('deposit', CashMovementType::DEPOSIT)
            ->setParameter('date', $date, Types::DATE_IMMUTABLE)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
