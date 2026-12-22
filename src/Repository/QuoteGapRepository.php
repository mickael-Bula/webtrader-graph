<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Instrument;
use App\Entity\QuoteGap;
use App\Enum\GapStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Les écritures se font directement en base : les entités QuoteGap déjà chargées ne sont pas rafraîchies.
 *
 * @extends ServiceEntityRepository<QuoteGap>
 */
class QuoteGapRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, QuoteGap::class);
    }

    /**
     * Enregistre comme séances manquantes les jours ouvrés de la période, bornes incluses, qui ne sont ni fériés sur la
     * place ni cotés pour l'instrument. Une séance déjà enregistrée garde son état : une séance écartée le reste.
     * Les fériés de chaque année de la période doivent être enregistrés, sans quoi ils seraient pris pour des séances manquantes.
     *
     * @return int Nombre de séances manquantes ajoutées
     */
    public function insertMissing(Instrument $instrument, string $exchange, \DateTimeImmutable $from, \DateTimeImmutable $to, \DateTimeImmutable $now): int
    {
        // Syntaxe propre à PostgreSQL : generate_series produit les jours de la période, ISODOW 6 et 7 sont le samedi et le dimanche
        $sql = <<<'SQL'
            INSERT INTO quote_gap (instrument_id, trading_date, status, detected_at)
            SELECT :instrument, day::date, :status, :now
            FROM generate_series(CAST(:from AS date), CAST(:to AS date), interval '1 day') AS day
            WHERE EXTRACT(ISODOW FROM day) < 6
              AND NOT EXISTS (SELECT 1 FROM market_holiday holiday WHERE holiday.exchange = :exchange AND holiday.date = day::date)
              AND NOT EXISTS (SELECT 1 FROM quote WHERE quote.instrument_id = :instrument AND quote.trading_date = day::date)
            ON CONFLICT (instrument_id, trading_date) DO NOTHING
            SQL;

        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            $sql,
            [
                'instrument' => $this->instrumentId($instrument),
                'status' => GapStatus::OPEN->value,
                'now' => $now,
                'from' => $from->format('Y-m-d'),
                'to' => $to->format('Y-m-d'),
                'exchange' => $exchange,
            ],
            ['now' => Types::DATETIMETZ_IMMUTABLE],
        );
    }

    /**
     * Marque comme comblées les séances manquantes dont le cours est désormais enregistré.
     *
     * @return int Nombre de séances comblées
     */
    public function markFilled(Instrument $instrument, \DateTimeImmutable $now): int
    {
        $sql = <<<'SQL'
            UPDATE quote_gap SET status = :filled, resolved_at = :now
            WHERE instrument_id = :instrument
              AND status = :open
              AND EXISTS (SELECT 1 FROM quote WHERE quote.instrument_id = quote_gap.instrument_id AND quote.trading_date = quote_gap.trading_date)
            SQL;

        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            $sql,
            [
                'filled' => GapStatus::FILLED->value,
                'now' => $now,
                'instrument' => $this->instrumentId($instrument),
                'open' => GapStatus::OPEN->value,
            ],
            ['now' => Types::DATETIMETZ_IMMUTABLE],
        );
    }

    /**
     * Retourne les séances encore manquantes d'un instrument sur une période, bornes incluses, de la première à la dernière.
     *
     * @return list<\DateTimeImmutable>
     */
    public function findOpenDates(Instrument $instrument, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $rows = $this->createQueryBuilder('gap')
            ->select('gap.tradingDate')
            ->where('gap.instrument = :instrument')
            ->andWhere('gap.status = :open')
            ->andWhere('gap.tradingDate BETWEEN :from AND :to')
            ->setParameter('instrument', $instrument)
            ->setParameter('open', GapStatus::OPEN)
            ->setParameter('from', $from, Types::DATE_IMMUTABLE)
            ->setParameter('to', $to, Types::DATE_IMMUTABLE)
            ->orderBy('gap.tradingDate', \SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();

        return array_column($rows, 'tradingDate');
    }

    /**
     * Retourne la plus ancienne séance encore manquante d'un instrument, d'où l'import doit reprendre.
     */
    public function findOldestOpenDate(Instrument $instrument): ?\DateTimeImmutable
    {
        $date = $this->createQueryBuilder('gap')
            ->select('MIN(gap.tradingDate)')
            ->where('gap.instrument = :instrument')
            ->andWhere('gap.status = :open')
            ->setParameter('instrument', $instrument)
            ->setParameter('open', GapStatus::OPEN)
            ->getQuery()
            ->getSingleScalarResult();

        return \is_string($date) ? new \DateTimeImmutable($date) : null;
    }

    /**
     * Retourne la plus ancienne séance encore manquante pour l'un des instruments, postérieure à une date.
     * Une séance écartée n'est pas retournée.
     *
     * @param list<Instrument> $instruments
     */
    public function findFirstOpenAfter(array $instruments, \DateTimeImmutable $after): ?QuoteGap
    {
        return $this->createQueryBuilder('gap')
            ->addSelect('instrument')
            ->join('gap.instrument', 'instrument')
            ->where('gap.instrument IN (:instruments)')
            ->andWhere('gap.status = :open')
            ->andWhere('gap.tradingDate > :after')
            ->setParameter('instruments', $instruments)
            ->setParameter('open', GapStatus::OPEN)
            ->setParameter('after', $after, Types::DATE_IMMUTABLE)
            ->orderBy('gap.tradingDate', \SortDirection::Ascending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Retourne les séances encore manquantes, de la plus ancienne à la plus récente, puis par instrument.
     * La plus ancienne vient en tête : c'est d'elle que l'import reprend.
     *
     * @param Instrument|null $instrument Par défaut, celles de tous les instruments
     *
     * @return list<QuoteGap>
     */
    public function findOpen(?Instrument $instrument = null): array
    {
        $queryBuilder = $this->createQueryBuilder('gap')
            ->addSelect('instrument')
            ->join('gap.instrument', 'instrument')
            ->where('gap.status = :open')
            ->setParameter('open', GapStatus::OPEN)
            ->orderBy('gap.tradingDate', \SortDirection::Ascending)
            ->addOrderBy('instrument.symbol', \SortDirection::Ascending);

        if (null !== $instrument) {
            $queryBuilder
                ->andWhere('gap.instrument = :instrument')
                ->setParameter('instrument', $instrument);
        }

        return $queryBuilder->getQuery()->getResult();
    }

    private function instrumentId(Instrument $instrument): int
    {
        return $instrument->getId() ?? throw new \LogicException("L'instrument doit être enregistré avant ses séances manquantes.");
    }
}
