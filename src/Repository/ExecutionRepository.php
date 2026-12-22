<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Execution;
use App\Entity\Portfolio;
use App\Entity\TradingPlan;
use App\Enum\ExecutionSide;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Execution>
 */
class ExecutionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Execution::class);
    }

    /**
     * Retourne les achats et les ventes d'un plan, par ordre chronologique.
     *
     * @param \DateTimeImmutable|null $until Date incluse jusqu'à laquelle on retient les opérations ; toutes, si absente
     *
     * @return list<array{side: ExecutionSide, quantity: int, price: float, fees: float}>
     */
    public function findTrades(TradingPlan $plan, ?\DateTimeImmutable $until = null): array
    {
        $builder = $this->createQueryBuilder('execution')
            ->select('execution.side, execution.quantity, execution.price, execution.fees')
            ->join('execution.line', 'line')
            ->join('line.cycle', 'cycle')
            ->where('cycle.tradingPlan = :plan')
            ->setParameter('plan', $plan)
            ->orderBy('execution.tradeDate', \SortDirection::Ascending)
            ->addOrderBy('execution.id', \SortDirection::Ascending);
        if (null !== $until) {
            $builder->andWhere('execution.tradeDate <= :until')->setParameter('until', $until, Types::DATE_IMMUTABLE);
        }
        $rows = $builder->getQuery()->getArrayResult();

        $trades = [];
        foreach ($rows as $row) {
            $trades[] = [
                'side' => $row['side'],
                'quantity' => $row['quantity'],
                'price' => (float) $row['price'],
                'fees' => (float) $row['fees'],
            ];
        }

        return $trades;
    }

    /**
     * Retourne les opérations d'un plan dans le même ordre que findTrades(), pour les modifier.
     *
     * @return list<Execution>
     */
    public function findChronological(TradingPlan $plan): array
    {
        return array_values($this->createQueryBuilder('execution')
            ->join('execution.line', 'line')
            ->join('line.cycle', 'cycle')
            ->where('cycle.tradingPlan = :plan')
            ->setParameter('plan', $plan)
            ->orderBy('execution.tradeDate', \SortDirection::Ascending)
            ->addOrderBy('execution.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult());
    }

    /**
     * Retourne les ventes d'un plan, avec les opérations de leur ligne et de sa ligne d'origine, des plus récentes aux plus
     * anciennes.
     *
     * @return list<Execution>
     */
    public function findSales(TradingPlan $plan): array
    {
        return array_values($this->createQueryBuilder('execution')
            ->addSelect('line', 'lineExecution', 'parent', 'parentExecution')
            ->join('execution.line', 'line')
            ->join('line.cycle', 'cycle')
            ->leftJoin('line.executions', 'lineExecution')
            ->leftJoin('line.parentLine', 'parent')
            ->leftJoin('parent.executions', 'parentExecution')
            ->where('cycle.tradingPlan = :plan')
            ->andWhere('execution.side = :sell')
            ->setParameter('plan', $plan)
            ->setParameter('sell', ExecutionSide::SELL)
            ->orderBy('execution.tradeDate', \SortDirection::Descending)
            ->addOrderBy('execution.id', \SortDirection::Descending)
            ->getQuery()
            ->getResult());
    }

    /**
     * Retourne les ventes passées par le même ordre que celle-ci, dans l'ordre d'enregistrement.
     *
     * Une ligne de trading a son propre ordre. Un ordre de CORE peut vendre plusieurs lignes : elles ont alors la même date,
     * la même origine, le même prix et la même exposition avant la vente, qui change dès l'ordre suivant.
     *
     * @return list<Execution>
     */
    public function findSameOrder(Execution $sale): array
    {
        $line = $sale->getLine() ?? throw new \LogicException('La vente doit appartenir à une ligne.');
        if (!$line->isCore()) {
            return [$sale];
        }

        return array_values($this->createQueryBuilder('execution')
            ->join('execution.line', 'line')
            ->join('line.cycle', 'cycle')
            ->where('cycle.tradingPlan = :plan')
            ->andWhere('line.isCore = true')
            ->andWhere('execution.side = :sell')
            ->andWhere('execution.tradeDate = :date')
            ->andWhere('execution.origin = :origin')
            ->andWhere('execution.price = :price')
            ->andWhere('execution.exposureBefore = :exposure')
            ->setParameter('plan', $line->getCycle()?->getTradingPlan())
            ->setParameter('sell', ExecutionSide::SELL)
            ->setParameter('date', $sale->getTradeDate(), Types::DATE_IMMUTABLE)
            ->setParameter('origin', $sale->getOrigin())
            ->setParameter('price', $sale->getPrice())
            ->setParameter('exposure', $sale->getExposureBefore())
            ->orderBy('execution.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult());
    }

    /**
     * Retourne l'effet des achats et des ventes sur la trésorerie : ventes − achats − frais (€).
     *
     * @param \DateTimeImmutable|null $until Date incluse jusqu'à laquelle on retient les opérations ; toutes, si absente
     */
    public function sumCashFlows(Portfolio $portfolio, ?\DateTimeImmutable $until = null): float
    {
        $builder = $this->createQueryBuilder('execution')
            ->select('SUM(CASE WHEN execution.side = :buy THEN -execution.quantity * execution.price ELSE execution.quantity * execution.price END - execution.fees)')
            ->join('execution.line', 'line')
            ->join('line.cycle', 'cycle')
            ->join('cycle.tradingPlan', 'plan')
            ->where('plan.portfolio = :portfolio')
            ->setParameter('portfolio', $portfolio)
            ->setParameter('buy', ExecutionSide::BUY);
        if (null !== $until) {
            $builder->andWhere('execution.tradeDate <= :until')->setParameter('until', $until, Types::DATE_IMMUTABLE);
        }

        return (float) $builder->getQuery()->getSingleScalarResult();
    }

    /**
     * Retourne la date du premier achat ou de la première vente d'un portefeuille, ou null s'il n'y en a aucun.
     */
    public function findFirstTradeDate(Portfolio $portfolio): ?\DateTimeImmutable
    {
        $date = $this->createQueryBuilder('execution')
            ->select('MIN(execution.tradeDate)')
            ->join('execution.line', 'line')
            ->join('line.cycle', 'cycle')
            ->join('cycle.tradingPlan', 'plan')
            ->where('plan.portfolio = :portfolio')
            ->setParameter('portfolio', $portfolio)
            ->getQuery()
            ->getSingleScalarResult();

        return \is_string($date) ? new \DateTimeImmutable($date) : null;
    }
}
