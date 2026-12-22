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
            ->orderBy('movement.valueDate', \SortDirection::Descending)
            ->addOrderBy('movement.id', \SortDirection::Descending)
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

    /**
     * Retourne les apports (positifs) et les retraits (négatifs) d'une période, du plus ancien au plus récent.
     *
     * @param \DateTimeImmutable $after Date exclue : un mouvement de ce jour est déjà dans la valeur de départ
     * @param \DateTimeImmutable $until Date incluse
     *
     * @return list<array{date: \DateTimeImmutable, amount: float}>
     */
    public function findFlowsBetween(Portfolio $portfolio, \DateTimeImmutable $after, \DateTimeImmutable $until): array
    {
        $rows = $this->createQueryBuilder('movement')
            ->select('movement.valueDate AS date, movement.type, movement.amount')
            ->where('movement.portfolio = :portfolio')
            ->andWhere('movement.valueDate > :after')
            ->andWhere('movement.valueDate <= :until')
            ->setParameter('portfolio', $portfolio)
            ->setParameter('after', $after, Types::DATE_IMMUTABLE)
            ->setParameter('until', $until, Types::DATE_IMMUTABLE)
            ->orderBy('movement.valueDate', \SortDirection::Ascending)
            ->addOrderBy('movement.id', \SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();

        $flows = [];
        foreach ($rows as $row) {
            $amount = (float) $row['amount'];
            $flows[] = ['date' => $row['date'], 'amount' => CashMovementType::DEPOSIT === $row['type'] ? $amount : -$amount];
        }

        return $flows;
    }

    /**
     * Retourne la date du premier apport ou retrait d'un portefeuille, ou null s'il n'y en a aucun.
     */
    public function findFirstValueDate(Portfolio $portfolio): ?\DateTimeImmutable
    {
        $date = $this->createQueryBuilder('movement')
            ->select('MIN(movement.valueDate)')
            ->where('movement.portfolio = :portfolio')
            ->setParameter('portfolio', $portfolio)
            ->getQuery()
            ->getSingleScalarResult();

        return \is_string($date) ? new \DateTimeImmutable($date) : null;
    }
}
