<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketData;

use App\MarketData\IntradayCandle;
use App\MarketData\MarketDataException;
use App\MarketData\YahooFinanceProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * La réponse d'exemple contient six bougies du CAC : 17 h et 17 h 15 le 30 décembre 2026, puis 13 h 45, 14 h, 14 h 15 et
 * 17 h 30 le 31, jour de clôture anticipée. Les deux dernières répètent le cours de clôture.
 */
final class YahooIntradayCandlesTest extends TestCase
{
    public function testRetourneLesBougiesALHeureDeLaPlace(): void
    {
        $candles = $this->fetch($this->yahooResponse());

        self::assertSame('2026-12-30T17:00:00+01:00', $candles[0]->startsAt->format(\DATE_ATOM));
        self::assertSame(8404.8096, $candles[0]->open);
        self::assertSame(8405.2002, $candles[0]->high);
        self::assertSame(8401.8604, $candles[0]->low);
        self::assertSame(8401.8604, $candles[0]->close);
        self::assertSame(0, $candles[0]->volume);
    }

    public function testDemandeLHistoriqueDe60SeancesEn15Minutes(): void
    {
        $response = new MockResponse($this->encode($this->yahooResponse()));

        $this->fetch($response);

        $url = $response->getRequestUrl();
        self::assertStringStartsWith('https://query1.finance.yahoo.com/v8/finance/chart/%5EFCHI?', $url);
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        self::assertSame(['interval' => '15m', 'range' => '60d'], $query);
    }

    public function testEcarteLeCoursRepeteApresUneClotureAnticipee(): void
    {
        self::assertSame(
            ['30/12 17:00', '30/12 17:15', '31/12 13:45', '31/12 14:00'],
            $this->times($this->fetch($this->yahooResponse())),
        );
    }

    public function testGardeUneBougiePlateAvecDesEchanges(): void
    {
        $data = $this->yahooResponse();
        $data['chart']['result'][0]['indicators']['quote'][0]['volume'][4] = 44;

        self::assertContains('31/12 14:15', $this->times($this->fetch($data)));
    }

    public function testIgnoreUneBougieSansCours(): void
    {
        $data = $this->yahooResponse();
        $data['chart']['result'][0]['indicators']['quote'][0]['close'][1] = null;

        self::assertNotContains('30/12 17:15', $this->times($this->fetch($data)));
    }

    public function testRattacheLeDernierCoursALaBougieEnCours(): void
    {
        $data = $this->yahooResponse();
        $result = &$data['chart']['result'][0];
        // Point isolé à 14 h 05 min 12 s, à un cours au-dessus de la bougie de 14 h
        $result['timestamp'][4] = $result['timestamp'][3] + 312;
        foreach (['open', 'high', 'low', 'close'] as $price) {
            $result['indicators']['quote'][0][$price][4] = 8380.0;
        }

        $candles = $this->fetch($data);

        self::assertSame(['30/12 17:00', '30/12 17:15', '31/12 13:45', '31/12 14:00'], $this->times($candles));
        self::assertSame(8363.8896, $candles[3]->open);
        self::assertSame(8380.0, $candles[3]->high);
        self::assertSame(8363.8896, $candles[3]->low);
        self::assertSame(8380.0, $candles[3]->close);
    }

    public function testUneReponseSansBougieNEstPasUneErreur(): void
    {
        $data = $this->yahooResponse();
        unset($data['chart']['result'][0]['timestamp']);
        $data['chart']['result'][0]['indicators'] = ['quote' => [[]]];

        self::assertSame([], $this->fetch($data));
    }

    #[TestWith(['{"chart":{"result":null,"error":{"code":"Unprocessable Entity","description":"15m data not available"}}}', 422, '15m data not available (code HTTP 422)'], 'période refusée')]
    #[TestWith(['Too Many Requests', 429, 'erreur 429'], 'trop de requêtes')]
    #[TestWith(['{"chart":{"result":[{"meta":{}}]}}', 200, 'fuseau horaire absent'], 'réponse incomplète')]
    public function testSignaleUneErreurDeYahoo(string $body, int $statusCode, string $message): void
    {
        $this->expectException(MarketDataException::class);
        $this->expectExceptionMessage($message);

        $this->fetch(new MockResponse($body, ['http_code' => $statusCode]));
    }

    /**
     * @param MockResponse|array<string, mixed> $response
     *
     * @return list<IntradayCandle>
     */
    private function fetch(MockResponse|array $response): array
    {
        if (\is_array($response)) {
            $response = new MockResponse($this->encode($response));
        }

        return (new YahooFinanceProvider(new MockHttpClient($response), new MockClock()))->fetchIntradayCandles('^FCHI');
    }

    /**
     * @return array<string, mixed>
     */
    private function yahooResponse(): array
    {
        $json = (string) file_get_contents(__DIR__.'/../../Fixtures/yahoo/fchi-15m.json');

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
     * @param list<IntradayCandle> $candles
     *
     * @return list<string>
     */
    private function times(array $candles): array
    {
        return array_map(static fn (IntradayCandle $candle): string => $candle->startsAt->format('d/m H:i'), $candles);
    }
}
