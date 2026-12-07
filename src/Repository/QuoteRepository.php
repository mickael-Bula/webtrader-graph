<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Instrument;
use App\Entity\Quote;
use App\MarketData\QuoteData;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\ParameterType;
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
     * Ajoute les cotations absentes et met à jour celles qui ont changé, en une seule transaction.
     * Écrit directement en base : les entités Quote déjà chargées ne sont pas rafraîchies.
     *
     * @param list<QuoteData> $quotes Une seule cotation par date
     *
     * @return int Nombre de cotations ajoutées ou modifiées
     *
     * @throws \Throwable
     */
    public function upsert(Instrument $instrument, array $quotes): int
    {
        $instrumentId = $instrument->getId();
        if (null === $instrumentId) {
            throw new \LogicException("L'instrument doit être enregistré avant ses cotations.");
        }

        return $this->getEntityManager()->getConnection()->transactional(
            function (Connection $connection) use ($instrumentId, $quotes): int {
                $count = 0;
                foreach (array_chunk($quotes, self::UPSERT_BATCH_SIZE) as $batch) {
                    $count += $this->upsertBatch($connection, $instrumentId, $batch);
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
    private function upsertBatch(Connection $connection, int $instrumentId, array $quotes): int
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
            );
        }

        $rows = implode(
            ', ',
            array_fill(0, \count($quotes), '(?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)')
        );

        // La clause WHERE évite de réécrire les cotations inchangées
        return (int) $connection->executeStatement(
            <<<SQL
                INSERT INTO quote (instrument_id, trading_date, open, high, low, close, adj_close, volume, imported_at)
                VALUES $rows
                ON CONFLICT (instrument_id, trading_date) DO UPDATE SET
                    open = EXCLUDED.open,
                    high = EXCLUDED.high,
                    low = EXCLUDED.low,
                    close = EXCLUDED.close,
                    adj_close = EXCLUDED.adj_close,
                    volume = EXCLUDED.volume,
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
