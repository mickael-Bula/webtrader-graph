<?php

declare(strict_types=1);

namespace App\MarketData;

use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Cotations de Yahoo Finance, source principale. L'API n'est pas officielle : voir docs/COTATIONS.md.
 */
#[AsAlias(MarketDataProviderInterface::class)]
#[AsAlias(IntradayDataProviderInterface::class)]
final readonly class YahooFinanceProvider implements MarketDataProviderInterface, IntradayDataProviderInterface
{
    private const URL = 'https://query1.finance.yahoo.com/v8/finance/chart/';

    /** Yahoo refuse les requêtes qui ne viennent pas d'un navigateur */
    private const USER_AGENT = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36';

    /** Délai après la clôture, en secondes, pour que Yahoo publie les cours définitifs */
    private const PUBLICATION_DELAY = 3600;

    /** Historique maximal accepté par Yahoo pour des bougies de 15 minutes : au-delà, erreur 422 */
    private const INTRADAY_RANGE = '60d';

    public function __construct(
        private HttpClientInterface $httpClient,
        private ClockInterface $clock,
    ) {
    }

    public function fetchDailyQuotes(string $symbol, \DateTimeImmutable $from, \DateTimeImmutable $to): QuoteHistory
    {
        // Un jour de marge de chaque côté, car le fuseau de la place n'est connu qu'à la réponse
        $start = new \DateTimeImmutable($from->format('Y-m-d').' -1 day', new \DateTimeZone('UTC'));
        $end = new \DateTimeImmutable($to->format('Y-m-d').' +2 days', new \DateTimeZone('UTC'));

        $result = $this->request($symbol, [
            'interval' => '1d',
            'period1' => $start->getTimestamp(),
            'period2' => $end->getTimestamp(),
            'events' => 'split',
        ]);

        $meta = $result['meta'] ?? [];
        $session = $meta['currentTradingPeriod']['regular'] ?? [];
        if (!isset($meta['exchangeTimezoneName'], $session['start'], $session['end'])) {
            throw new MarketDataException(sprintf('Réponse de Yahoo incomplète pour %s : séance ou fuseau horaire absent.', $symbol));
        }

        $timezone = new \DateTimeZone($meta['exchangeTimezoneName']);
        $firstDate = $from->format('Y-m-d');
        $lastDate = $to->format('Y-m-d');

        $sessionDate = $this->toDate($session['start'], $timezone);
        $sessionIsOver = $this->clock->now()->getTimestamp() >= $session['end'] + self::PUBLICATION_DELAY;

        $quotes = [];
        foreach ($result['timestamp'] ?? [] as $i => $timestamp) {
            $date = $this->toDate($timestamp, $timezone);
            $isPending = $date >= $sessionDate && !$sessionIsOver;

            if ($date < $firstDate || $date > $lastDate || $isPending) {
                continue;
            }

            $quote = $this->createQuote($date, $result['indicators'] ?? [], $i);
            if (null !== $quote) {
                // L'indexation par date écarte les doublons
                $quotes[$date] = $quote;
            }
        }
        ksort($quotes);

        $splitDates = [];
        foreach ($result['events']['splits'] ?? [] as $split) {
            $date = $this->toDate($split['date'], $timezone);
            if ($date >= $firstDate && $date <= $lastDate) {
                $splitDates[] = new \DateTimeImmutable($date);
            }
        }

        return new QuoteHistory(array_values($quotes), $splitDates);
    }

    public function fetchIntradayCandles(string $symbol): array
    {
        $result = $this->request($symbol, ['interval' => '15m', 'range' => self::INTRADAY_RANGE]);

        if (!isset($result['meta']['exchangeTimezoneName'])) {
            throw new MarketDataException(sprintf('Réponse de Yahoo incomplète pour %s : fuseau horaire absent.', $symbol));
        }
        $timezone = new \DateTimeZone($result['meta']['exchangeTimezoneName']);

        $candles = [];
        foreach ($result['timestamp'] ?? [] as $i => $timestamp) {
            // Le dernier cours connu peut être un point isolé, daté à la seconde : il rejoint la bougie de sa période
            $start = $timestamp - $timestamp % IntradayCandle::DURATION;

            $candle = $this->createIntradayCandle($start, $timezone, $result['indicators'] ?? [], $i);
            if (null === $candle) {
                continue;
            }

            if (isset($candles[$start])) {
                $candles[$start] = $candles[$start]->mergedWith($candle);
            } elseif ($candle->isTraded()) {
                $candles[$start] = $candle;
            }
        }
        ksort($candles);

        return array_values($candles);
    }

    /**
     * @param array<string, int|string> $query
     *
     * @return array<string, mixed>
     */
    private function request(string $symbol, array $query): array
    {
        try {
            $response = $this->httpClient->request('GET', self::URL.rawurlencode($symbol), [
                'headers' => ['User-Agent' => self::USER_AGENT],
                'query' => $query,
                'timeout' => 20,
            ]);

            $statusCode = $response->getStatusCode();
            if (429 === $statusCode) {
                throw new MarketDataException(sprintf('Yahoo limite les requêtes (erreur 429) : cours de %s non téléchargés.', $symbol));
            }

            $chart = $response->toArray(false)['chart'] ?? [];
        } catch (ExceptionInterface $e) {
            throw new MarketDataException(sprintf('Cours de %s non téléchargés : %s', $symbol, $e->getMessage()), previous: $e);
        }

        if (200 !== $statusCode || !isset($chart['result'][0])) {
            $reason = $chart['error']['description'] ?? 'réponse inattendue';

            throw new MarketDataException(sprintf('Cours de %s non téléchargés : %s (code HTTP %d).', $symbol, $reason, $statusCode));
        }

        return $chart['result'][0];
    }

    /**
     * Retourne null si l'un des cours de la séance est absent.
     *
     * @param array<string, mixed> $indicators
     */
    private function createQuote(string $date, array $indicators, int $i): ?QuoteData
    {
        $prices = $indicators['quote'][0] ?? [];

        if (!isset($prices['open'][$i], $prices['high'][$i], $prices['low'][$i], $prices['close'][$i])) {
            return null;
        }

        return new QuoteData(
            new \DateTimeImmutable($date),
            $prices['open'][$i],
            $prices['high'][$i],
            $prices['low'][$i],
            $prices['close'][$i],
            $indicators['adjclose'][0]['adjclose'][$i] ?? null,
            $prices['volume'][$i] ?? null,
        );
    }

    /**
     * Retourne null si l'un des cours de la bougie est absent.
     *
     * @param array<string, mixed> $indicators
     */
    private function createIntradayCandle(int $start, \DateTimeZone $timezone, array $indicators, int $i): ?IntradayCandle
    {
        $prices = $indicators['quote'][0] ?? [];

        if (!isset($prices['open'][$i], $prices['high'][$i], $prices['low'][$i], $prices['close'][$i])) {
            return null;
        }

        return new IntradayCandle(
            (new \DateTimeImmutable('@'.$start))->setTimezone($timezone),
            round($prices['open'][$i], 4),
            round($prices['high'][$i], 4),
            round($prices['low'][$i], 4),
            round($prices['close'][$i], 4),
            $prices['volume'][$i] ?? null,
        );
    }

    private function toDate(int $timestamp, \DateTimeZone $timezone): string
    {
        return (new \DateTimeImmutable('@'.$timestamp))->setTimezone($timezone)->format('Y-m-d');
    }
}
