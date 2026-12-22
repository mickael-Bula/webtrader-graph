<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Instrument;
use App\Entity\Quote;
use App\Enum\QuoteSource;
use App\MarketData\MarketDay;
use App\MarketData\QuoteData;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Quote>
 */
class QuoteRepository extends ServiceEntityRepository
{
    private const UPSERT_BATCH_SIZE = 500;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Quote::class);
    }

    public function findLastTradingDate(Instrument $instrument): ?\DateTimeImmutable
    {
        // Seule la date est lue : charger l'entité la laisserait en mémoire, périmée après un upsert
        $date = $this->createQueryBuilder('quote')
            ->select('MAX(quote.tradingDate)')
            ->where('quote.instrument = :instrument')
            ->setParameter('instrument', $instrument)
            ->getQuery()
            ->getSingleScalarResult();

        return \is_string($date) ? new \DateTimeImmutable($date) : null;
    }

    /**
     * Retourne les séances cotées à la fois pour le véhicule et son sous-jacent, de la plus ancienne à la plus récente.
     * Assoie, jour par jour, les cours du LVC et du CAC :
     * 1. Seules les séances cotées pour les deux sont retournées
     * 2. On peut partir d'une date, pour que le moteur ne traite que les nouvelles séances
     * 3. Le résultat ne dépend pas de la base.
     *
     * @param \DateTimeImmutable|null $from Première séance, incluse ; par défaut, depuis le début de l'historique
     *
     * @return list<MarketDay>
     */
    public function findMarketDays(Instrument $vehicle, ?\DateTimeImmutable $from = null): array
    {
        $underlying = $vehicle->getUnderlying();
        if (null === $underlying) {
            throw new \LogicException(sprintf("L'instrument %s n'a pas de sous-jacent.", $vehicle->getSymbol()));
        }

        // Seuls les cours sont lus, sans charger les entités, qui seraient périmées après un upsert
        $queryBuilder = $this->createQueryBuilder('v')
            ->select('v.tradingDate AS date')
            ->addSelect('u.open AS underlyingOpen, u.high AS underlyingHigh, u.low AS underlyingLow, u.close AS underlyingClose')
            ->addSelect('v.open AS vehicleOpen, v.high AS vehicleHigh, v.low AS vehicleLow, v.close AS vehicleClose')
            ->join(Quote::class, 'u', Join::ON, 'u.tradingDate = v.tradingDate')
            ->where('v.instrument = :vehicle')
            ->andWhere('u.instrument = :underlying')
            ->setParameter('vehicle', $vehicle)
            ->setParameter('underlying', $underlying)
            ->orderBy('v.tradingDate', \SortDirection::Ascending);

        if (null !== $from) {
            $queryBuilder
                ->andWhere('v.tradingDate >= :from')
                ->setParameter('from', $from, Types::DATE_IMMUTABLE);
        }

        $days = [];
        foreach ($queryBuilder->getQuery()->getArrayResult() as $row) {
            $days[] = new MarketDay(
                $row['date'],
                new QuoteData(
                    $row['date'],
                    (float) $row['underlyingOpen'],
                    (float) $row['underlyingHigh'],
                    (float) $row['underlyingLow'],
                    (float) $row['underlyingClose'],
                ),
                new QuoteData(
                    $row['date'],
                    (float) $row['vehicleOpen'],
                    (float) $row['vehicleHigh'],
                    (float) $row['vehicleLow'],
                    (float) $row['vehicleClose'],
                ),
            );
        }

        return $days;
    }

    /**
     * Retourne la dernière séance cotée à la fois pour le véhicule et son sous-jacent.
     * Elle est cherchée dans le mois qui précède la dernière cotation du véhicule.
     */
    public function findLastMarketDay(Instrument $vehicle): ?MarketDay
    {
        $lastDate = $this->findLastTradingDate($vehicle);
        if (null === $lastDate) {
            return null;
        }

        $days = $this->findMarketDays($vehicle, $lastDate->modify('-1 month'));

        return [] === $days ? null : $days[array_key_last($days)];
    }

    /**
     * Retourne une empreinte des cours des instruments, qui change dès qu'un cours est ajouté, modifié ou supprimé :
     * l'upsert ne réécrit une cotation, et sa date d'import, que si ses cours changent. Un cours corrigé à la main en
     * SQL ne la change que si sa date d'import est aussi mise à jour.
     *
     * @param list<Instrument> $instruments
     *
     * @return string|null Null s'il n'y a aucune cotation
     */
    public function findFingerprint(array $instruments): ?string
    {
        $ids = array_map(
            static fn (Instrument $instrument): int => $instrument->getId() ?? throw new \LogicException("L'instrument doit être enregistré."),
            $instruments,
        );

        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT COUNT(*) AS quote_count, MAX(imported_at) AS last_import FROM quote WHERE instrument_id IN (?)',
            [$ids],
            [ArrayParameterType::INTEGER],
        );

        // Le nombre de cotations change avec une suppression, qui ne change pas la date du dernier import
        return false === $row || 0 === (int) $row['quote_count'] ? null : sprintf('%d|%s', $row['quote_count'], $row['last_import']);
    }

    /**
     * Retourne la dernière clôture connue à une date, incluse.
     */
    public function findLastClose(Instrument $instrument, \DateTimeImmutable $date): ?float
    {
        $rows = $this->createQueryBuilder('quote')
            ->select('quote.close')
            ->where('quote.instrument = :instrument')
            ->andWhere('quote.tradingDate <= :date')
            ->setParameter('instrument', $instrument)
            ->setParameter('date', $date, Types::DATE_IMMUTABLE)
            ->orderBy('quote.tradingDate', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult();

        return [] === $rows ? null : (float) $rows[0]['close'];
    }

    /**
     * Retourne tout l'historique d'un instrument, au format attendu par le graphique, du plus ancien au plus récent.
     *
     * @return list<array{time: string, open: float, high: float, low: float, close: float, volume: int}>
     */
    public function findCandles(Instrument $instrument): array
    {
        $rows = $this->createQueryBuilder('quote')
            ->select('quote.tradingDate, quote.open, quote.high, quote.low, quote.close, quote.volume')
            ->where('quote.instrument = :instrument')
            ->setParameter('instrument', $instrument)
            ->orderBy('quote.tradingDate', \SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();

        $candles = [];
        foreach ($rows as $row) {
            $candles[] = [
                'time' => $row['tradingDate']->format('Y-m-d'),
                'open' => (float) $row['open'],
                'high' => (float) $row['high'],
                'low' => (float) $row['low'],
                'close' => (float) $row['close'],
                'volume' => (int) $row['volume'],
            ];
        }

        return $candles;
    }

    /**
     * Ajoute les cotations absentes et met à jour celles qui ont changé, en une seule transaction.
     * Écrit directement en base : les entités Quote déjà chargées ne sont pas rafraîchies.
     *
     * Une cotation dont les cours n'ont pas changé garde sa provenance.
     *
     * @param list<QuoteData> $quotes Une seule cotation par date
     *
     * @return int Nombre de cotations ajoutées ou modifiées
     *
     * @throws \Throwable
     */
    public function upsert(Instrument $instrument, array $quotes, QuoteSource $source = QuoteSource::YAHOO): int
    {
        $instrumentId = $instrument->getId();
        if (null === $instrumentId) {
            throw new \LogicException("L'instrument doit être enregistré avant ses cotations.");
        }

        return $this->getEntityManager()->getConnection()->transactional(
            function (Connection $connection) use ($instrumentId, $quotes, $source): int {
                $count = 0;
                foreach (array_chunk($quotes, self::UPSERT_BATCH_SIZE) as $batch) {
                    $count += $this->upsertBatch($connection, $instrumentId, $batch, $source);
                }

                return $count;
            }
        );
    }

    /**
     * @param non-empty-list<QuoteData> $quotes
     *
     * @throws Exception
     */
    private function upsertBatch(Connection $connection, int $instrumentId, array $quotes, QuoteSource $source): int
    {
        $params = [];
        $types = [];
        foreach ($quotes as $quote) {
            array_push(
                $params,
                $instrumentId,
                $quote->tradingDate->format('Y-m-d'),
                $quote->open,
                $quote->high,
                $quote->low,
                $quote->close,
                $quote->adjClose,
                $quote->volume,
                $source->value,
            );
            array_push(
                $types,
                ParameterType::INTEGER,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::INTEGER,
                ParameterType::STRING,
            );
        }

        $rows = implode(
            ', ',
            array_fill(0, \count($quotes), '(?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)')
        );

        // La clause WHERE évite de réécrire les cotations inchangées : elles gardent aussi leur provenance
        return (int) $connection->executeStatement(
            <<<SQL
                INSERT INTO quote (instrument_id, trading_date, open, high, low, close, adj_close, volume, source, imported_at)
                VALUES $rows
                ON CONFLICT (instrument_id, trading_date) DO UPDATE SET
                    open = EXCLUDED.open,
                    high = EXCLUDED.high,
                    low = EXCLUDED.low,
                    close = EXCLUDED.close,
                    adj_close = EXCLUDED.adj_close,
                    volume = EXCLUDED.volume,
                    source = EXCLUDED.source,
                    imported_at = EXCLUDED.imported_at
                WHERE (quote.open, quote.high, quote.low, quote.close, quote.adj_close, quote.volume)
                    IS DISTINCT FROM
                    (EXCLUDED.open, EXCLUDED.high, EXCLUDED.low, EXCLUDED.close, EXCLUDED.adj_close, EXCLUDED.volume)
                SQL,
            $params,
            $types,
        );
    }
}
