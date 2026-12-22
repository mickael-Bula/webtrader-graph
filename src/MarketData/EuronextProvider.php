<?php

declare(strict_types=1);

namespace App\MarketData;

use App\Entity\Instrument;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Cours officiels d'Euronext, sur environ deux ans : source de secours pour les séances que Yahoo ne fournit pas.
 * L'API n'est pas documentée : voir docs/COTATIONS.md.
 *
 * Les cours ne sont pas ajustés des splits, contrairement à ceux de Yahoo.
 */
final readonly class EuronextProvider implements MarketDataProviderInterface
{
    private const URL = 'https://live.euronext.com/en/ajax/AwlHistoricalPrice/getFullDownloadAjax/';

    private const USER_AGENT = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36';

    private const TIMEZONE = 'Europe/Paris';

    /** Heure à partir de laquelle les cours de la séance sont définitifs, comme pour Yahoo */
    private const PUBLICATION_TIME = '18:30';

    /** Code de marché (MIC) d'Euronext pour chaque place */
    private const MIC_BY_EXCHANGE = ['PAR' => 'XPAR'];

    /** Colonnes lues dans le CSV, par leur nom */
    private const DATE = 'Date';
    private const OPEN = 'Open';
    private const HIGH = 'High';
    private const LOW = 'Low';
    private const CLOSE = 'Close';
    private const VOLUME = 'Number of Shares';

    public function __construct(
        private HttpClientInterface $httpClient,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Retourne le code de l'instrument chez Euronext (ISIN-MIC, par exemple FR0010592014-XPAR),
     * ou null si son ISIN ou sa place ne permettent pas de l'interroger.
     */
    public static function codeFor(Instrument $instrument): ?string
    {
        $isin = $instrument->getIsin();
        $mic = self::MIC_BY_EXCHANGE[$instrument->getExchange() ?? ''] ?? null;

        return null === $isin || null === $mic ? null : sprintf('%s-%s', $isin, $mic);
    }

    /**
     * @param string $symbol Code de l'instrument chez Euronext (voir codeFor())
     */
    public function fetchDailyQuotes(string $symbol, \DateTimeImmutable $from, \DateTimeImmutable $to): QuoteHistory
    {
        $csv = $this->request($symbol, $from, $to);

        $firstDate = $from->format('Y-m-d');
        $lastDate = min($to->format('Y-m-d'), $this->lastFinishedSession());

        $quotes = [];
        foreach ($this->parse($csv, $symbol) as $row) {
            $date = $row['date']->format('Y-m-d');
            if ($date >= $firstDate && $date <= $lastDate) {
                $quotes[$date] = new QuoteData($row['date'], $row['open'], $row['high'], $row['low'], $row['close'], volume: $row['volume']);
            }
        }
        // Euronext donne les séances de la plus récente à la plus ancienne
        ksort($quotes);

        return new QuoteHistory(array_values($quotes));
    }

    private function request(string $symbol, \DateTimeImmutable $from, \DateTimeImmutable $to): string
    {
        try {
            $response = $this->httpClient->request('GET', self::URL.rawurlencode($symbol), [
                'headers' => ['User-Agent' => self::USER_AGENT],
                'query' => [
                    'format' => 'csv',
                    'decimal_separator' => '.',
                    'date_form' => 'd/m/Y',
                    'op' => '',
                    'adjusted' => '',
                    'base100' => '',
                    'startdate' => $from->format('Y-m-d'),
                    'enddate' => $to->format('Y-m-d'),
                ],
                'timeout' => 20,
            ]);

            $statusCode = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (ExceptionInterface $e) {
            throw new MarketDataException(sprintf('Cours de %s non téléchargés depuis Euronext : %s', $symbol, $e->getMessage()), previous: $e);
        }

        if (200 !== $statusCode) {
            throw new MarketDataException(sprintf('Cours de %s non téléchargés depuis Euronext (code HTTP %d).', $symbol, $statusCode));
        }

        return $content;
    }

    /**
     * Lit le CSV : trois lignes de présentation (titre, période, ISIN), l'en-tête, puis une ligne par séance.
     * Les lignes ont une colonne de plus que l'en-tête ; une séance sans cours est ignorée.
     *
     * @return list<array{date: \DateTimeImmutable, open: float, high: float, low: float, close: float, volume: int|null}>
     *
     * @throws MarketDataException si le format n'est pas celui attendu
     */
    private function parse(string $csv, string $symbol): array
    {
        // Le fichier commence par un BOM UTF-8
        $lines = preg_split('/\r\n|\r|\n/', preg_replace('/^\x{FEFF}/u', '', $csv) ?? $csv) ?: [];

        $columns = null;
        $rows = [];
        foreach ($lines as $line) {
            $cells = str_getcsv($line, ';', '"', '');

            if (null === $columns) {
                if (self::DATE === $cells[0]) {
                    $columns = $this->columns($cells, $symbol);
                }

                continue;
            }

            if ('' === trim($line)) {
                continue;
            }

            $date = \DateTimeImmutable::createFromFormat('!d/m/Y', (string) $cells[$columns[self::DATE]]);
            if (false === $date) {
                throw new MarketDataException(sprintf('Réponse d\'Euronext illisible pour %s : date « %s ».', $symbol, $cells[$columns[self::DATE]]));
            }

            $prices = [];
            foreach ([self::OPEN, self::HIGH, self::LOW, self::CLOSE] as $column) {
                $value = $cells[$columns[$column]] ?? '';
                if (!is_numeric($value)) {
                    continue 2;
                }
                $prices[$column] = (float) $value;
            }

            $volume = $cells[$columns[self::VOLUME]] ?? '';
            $rows[] = [
                'date' => $date,
                'open' => $prices[self::OPEN],
                'high' => $prices[self::HIGH],
                'low' => $prices[self::LOW],
                'close' => $prices[self::CLOSE],
                'volume' => is_numeric($volume) ? (int) $volume : null,
            ];
        }

        if (null === $columns) {
            throw new MarketDataException(sprintf("Réponse d'Euronext inattendue pour %s : en-tête des cours absent.", $symbol));
        }

        return $rows;
    }

    /**
     * @param list<string|null> $header
     *
     * @return array<string, int> Position de chaque colonne lue
     */
    private function columns(array $header, string $symbol): array
    {
        $positions = array_flip(array_map(static fn (?string $name): string => (string) $name, $header));

        $columns = [];
        foreach ([self::DATE, self::OPEN, self::HIGH, self::LOW, self::CLOSE, self::VOLUME] as $name) {
            $columns[$name] = $positions[$name]
                ?? throw new MarketDataException(sprintf("Réponse d'Euronext inattendue pour %s : colonne « %s » absente.", $symbol, $name));
        }

        return $columns;
    }

    /**
     * Date de la dernière séance aux cours définitifs : aujourd'hui après 18 h 30, sinon hier.
     */
    private function lastFinishedSession(): string
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone(self::TIMEZONE));

        return $now->format('H:i') >= self::PUBLICATION_TIME
            ? $now->format('Y-m-d')
            : $now->modify('-1 day')->format('Y-m-d');
    }
}
