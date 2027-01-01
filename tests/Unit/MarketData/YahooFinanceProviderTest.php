<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketData;

use App\MarketData\MarketDataException;
use App\MarketData\QuoteData;
use App\MarketData\QuoteHistory;
use App\MarketData\YahooFinanceProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * La réponse d'exemple contient les séances du CAC des 3, 4 et 7 décembre 2026.
 */
final class YahooFinanceProviderTest extends TestCase
{
    private const AFTER_CLOSE = '2026-12-07 19:00';

    public function testRetourneLesCoursDeLaSeance(): void
    {
        $history = $this->fetch($this->yahooResponse());

        self::assertSame(['2026-12-03', '2026-12-04', '2026-12-07'], $this->dates($history));
        self::assertSame([], $history->splitDates);

        $quote = $history->quotes[1];
        self::assertSame('8376.5195', $quote->open);
        self::assertSame('8402.9404', $quote->high);
        self::assertSame('8344.6104', $quote->low);
        self::assertSame('8347.4004', $quote->close);
        self::assertSame('8347.4004', $quote->adjClose);
        self::assertSame(55866900, $quote->volume);
    }

    public function testEnvoieLaRequeteAttendueParYahoo(): void
    {
        $response = new MockResponse($this->encode($this->yahooResponse()));

        $this->fetch($response);

        $url = $response->getRequestUrl();
        self::assertStringStartsWith('https://query1.finance.yahoo.com/v8/finance/chart/%5EFCHI?', $url);
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        self::assertSame('1d', $query['interval']);
        self::assertSame('split', $query['events']);
        self::assertSame((string) strtotime('2026-11-30 UTC'), $query['period1']);
        self::assertSame((string) strtotime('2026-12-09 UTC'), $query['period2']);

        $headers = implode("\n", $response->getRequestOptions()['headers']);
        self::assertStringContainsString('User-Agent: Mozilla/5.0', $headers);
    }

    #[TestWith(['2026-12-07 08:00', false], 'avant l\'ouverture')]
    #[TestWith(['2026-12-07 14:00', false], 'en séance')]
    #[TestWith(['2026-12-07 18:29', false], 'cours pas encore définitifs')]
    #[TestWith(['2026-12-07 18:30', true], 'cours définitifs')]
    #[TestWith(['2026-12-08 08:00', true], 'le lendemain')]
    public function testIgnoreLaSeanceEnCours(string $now, bool $isIncluded): void
    {
        $history = $this->fetch($this->yahooResponse(), now: $now);

        self::assertSame($isIncluded, \in_array('2026-12-07', $this->dates($history), true));
        self::assertContains('2026-12-04', $this->dates($history));
    }

    /**
     * L'or et le pétrole cotent jusque dans la nuit : Yahoo annonce la fin de leur séance à 23 h 59, heure de New York.
     */
    #[TestWith(['2026-12-31 18:40', false], 'import du soir')]
    #[TestWith(['2027-01-01 06:58', false], 'cours pas encore définitifs')]
    #[TestWith(['2027-01-01 07:15', true], 'import du matin')]
    public function testUneMatierePremiereEstDefinitiveLeLendemainMatin(string $now, bool $isIncluded): void
    {
        $timestamps = [strtotime('2026-12-30 00:00 America/New_York'), strtotime('2026-12-31 00:00 America/New_York')];
        $response = ['chart' => ['result' => [[
            'meta' => [
                'exchangeTimezoneName' => 'America/New_York',
                'currentTradingPeriod' => ['regular' => [
                    'start' => $timestamps[1],
                    'end' => strtotime('2026-12-31 23:59 America/New_York'),
                ]],
            ],
            'timestamp' => $timestamps,
            'indicators' => ['quote' => [[
                'open' => [3558.7, 3537.4],
                'high' => [3583.0, 3606.0],
                'low' => [3524.7, 3519.4],
                'close' => [3533.6, 3596.7],
                'volume' => [105471, 105471],
            ]]],
        ]]]];

        $history = $this->fetch($response, from: '2026-12-30', to: '2026-12-31', now: $now);

        self::assertSame($isIncluded ? ['2026-12-30', '2026-12-31'] : ['2026-12-30'], $this->dates($history));
    }

    public function testSeLimiteALaPeriodeDemandee(): void
    {
        $history = $this->fetch($this->yahooResponse(), from: '2026-12-04', to: '2026-12-04');

        self::assertSame(['2026-12-04'], $this->dates($history));
    }

    public function testIgnoreUneSeanceSansCours(): void
    {
        $data = $this->yahooResponse();
        $data['chart']['result'][0]['indicators']['quote'][0]['close'][1] = null;

        self::assertSame(['2026-12-03', '2026-12-07'], $this->dates($this->fetch($data)));
    }

    public function testNeGardeQuUnCoursParSeance(): void
    {
        $data = $this->yahooResponse();
        $result = &$data['chart']['result'][0];
        $result['timestamp'][1] = $result['timestamp'][0] + 3600;

        self::assertSame(['2026-12-03', '2026-12-07'], $this->dates($this->fetch($data)));
    }

    public function testSignaleLesSplitsDeLaPeriode(): void
    {
        $data = $this->yahooResponse();
        $data['chart']['result'][0]['events']['splits'] = [
            ['date' => strtotime('2026-11-30 09:00 Europe/Paris'), 'numerator' => 2, 'denominator' => 1],
            ['date' => strtotime('2026-12-04 09:00 Europe/Paris'), 'numerator' => 200, 'denominator' => 1],
        ];

        $history = $this->fetch($data);

        self::assertCount(1, $history->splitDates);
        self::assertSame('2026-12-04', $history->splitDates[0]->format('Y-m-d'));
    }

    public function testUnePeriodeSansSeanceNEstPasUneErreur(): void
    {
        $data = $this->yahooResponse();
        unset($data['chart']['result'][0]['timestamp']);
        $data['chart']['result'][0]['indicators'] = ['quote' => [[]], 'adjclose' => [[]]];

        self::assertSame([], $this->fetch($data)->quotes);
    }

    #[TestWith(['{"chart":{"result":null,"error":{"code":"Not Found","description":"No data found, symbol may be delisted"}}}', 404, 'No data found, symbol may be delisted (code HTTP 404)'], 'symbole inconnu')]
    #[TestWith(['Too Many Requests', 429, 'erreur 429'], 'trop de requêtes')]
    #[TestWith(['<html>Panne</html>', 500, 'non téléchargés'], 'panne de Yahoo')]
    #[TestWith(['<html>Autre chose</html>', 200, 'non téléchargés'], 'réponse illisible')]
    #[TestWith(['{"autre":"format"}', 200, 'réponse inattendue'], 'format inconnu')]
    #[TestWith(['{"chart":{"result":[{"meta":{}}]}}', 200, 'incomplète'], 'réponse incomplète')]
    public function testSignaleUneErreurDeYahoo(string $body, int $statusCode, string $message): void
    {
        $this->expectException(MarketDataException::class);
        $this->expectExceptionMessage($message);

        $this->fetch(new MockResponse($body, ['http_code' => $statusCode]));
    }

    public function testSignaleUneCoupureReseau(): void
    {
        $this->expectException(MarketDataException::class);
        $this->expectExceptionMessage('Connexion impossible');

        $this->fetch(new MockResponse('', ['error' => 'Connexion impossible']));
    }

    /**
     * @param MockResponse|array<string, mixed> $response
     */
    private function fetch(MockResponse|array $response, string $from = '2026-12-01', string $to = '2026-12-07', string $now = self::AFTER_CLOSE): QuoteHistory
    {
        if (\is_array($response)) {
            $response = new MockResponse($this->encode($response));
        }

        $provider = new YahooFinanceProvider(new MockHttpClient($response), new MockClock($now, 'Europe/Paris'));

        return $provider->fetchDailyQuotes('^FCHI', new \DateTimeImmutable($from), new \DateTimeImmutable($to));
    }

    /**
     * @return array<string, mixed>
     */
    private function yahooResponse(): array
    {
        $json = (string) file_get_contents(__DIR__.'/../../Fixtures/yahoo/fchi.json');

        return json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function encode(array $data): string
    {
        return json_encode($data, \JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<string>
     */
    private function dates(QuoteHistory $history): array
    {
        return array_map(static fn (QuoteData $quote): string => $quote->tradingDate->format('Y-m-d'), $history->quotes);
    }
}
