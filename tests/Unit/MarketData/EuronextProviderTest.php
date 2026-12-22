<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketData;

use App\Entity\Instrument;
use App\MarketData\EuronextProvider;
use App\MarketData\MarketDataException;
use App\MarketData\QuoteHistory;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Les réponses d'exemple sont celles d'Euronext pour le LVC et le CAC, du 15 au 22 décembre 2026.
 */
final class EuronextProviderTest extends TestCase
{
    private const LVC = 'FR0010592014-XPAR';
    private const AFTER_CLOSE = '2026-12-22 19:00';

    private const LVC_CSV = "\u{FEFF}\"Historical Data\"\n"
        ."\"From 2026-12-15 to 2026-12-22\"\n"
        ."FR0010592014\n"
        ."Date;Open;High;Low;Last;Close;\"Number of Shares\";\"Number of Trades\";Turnover\n"
        ."22/12/2026;45.14;45.32;44.685;44.755;44.755;136941;387;6168602;45.0457\n"
        ."21/12/2026;43.94;44.38;43.75;44.285;44.285;108367;381;4783575;44.141186\n"
        ."18/12/2026;42.715;43.72;42.56;43.575;43.575;97247;318;4211571;43.304209\n"
        ."17/12/2026;42.43;42.825;42.25;42.795;42.795;87321;229;3714348;42.537208\n"
        ."16/12/2026;42.50;42.80;42.02;42.13;42.13;273072;619;11598616;42.474085\n"
        ."15/12/2026;44.17;44.21;43.10;43.31;43.31;106220;274;4638168;43.665671\n";

    private const CAC_CSV = "\u{FEFF}\"Historical Data\"\n"
        ."\"From 2026-12-15 to 2026-12-22\"\n"
        ."FR0003500008\n"
        ."Date;Open;High;Low;Last;Close;\"Number of Shares\";\"Number of Trades\";Turnover\n"
        ."22/12/2026;8283.54;8315.80;8257.83;8267.09;8267.09;0;0;0;\n"
        ."18/12/2026;8072.31;8168.90;8057.04;8154.31;8154.31;0;0;8630048434;\n";

    public function testRetourneLesSeancesDeLaPlusAncienneALaPlusRecente(): void
    {
        $history = $this->fetch(self::LVC_CSV);

        self::assertSame(['2026-12-15', '2026-12-16', '2026-12-17', '2026-12-18', '2026-12-21', '2026-12-22'], $this->dates($history));

        $quote = $history->quotes[3];
        self::assertSame('42.7150', $quote->open);
        self::assertSame('43.7200', $quote->high);
        self::assertSame('42.5600', $quote->low);
        // Clôture officielle du 18/12/2026, absente chez Yahoo
        self::assertSame('43.5750', $quote->close);
        self::assertNull($quote->adjClose);
        self::assertSame(97247, $quote->volume);
    }

    public function testEnvoieLaRequeteAttendueParEuronext(): void
    {
        $response = new MockResponse(self::LVC_CSV);

        $this->fetch($response, '2026-12-15', '2026-12-22');

        $url = $response->getRequestUrl();
        self::assertStringStartsWith('https://live.euronext.com/en/ajax/AwlHistoricalPrice/getFullDownloadAjax/FR0010592014-XPAR?', $url);
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        self::assertSame('csv', $query['format']);
        self::assertSame('.', $query['decimal_separator']);
        self::assertSame('2026-12-15', $query['startdate']);
        self::assertSame('2026-12-22', $query['enddate']);

        $headers = implode("\n", $response->getRequestOptions()['headers']);
        self::assertStringContainsString('User-Agent: Mozilla/5.0', $headers);
    }

    public function testNeGardeQueLesSeancesDeLaPeriode(): void
    {
        $history = $this->fetch(self::LVC_CSV, '2026-12-16', '2026-12-18');

        self::assertSame(['2026-12-16', '2026-12-17', '2026-12-18'], $this->dates($history));
    }

    #[TestWith(['2026-12-22 18:29', '2026-12-21'], 'cours pas encore définitifs')]
    #[TestWith(['2026-12-22 18:30', '2026-12-22'], 'cours définitifs')]
    public function testExclutLaSeanceDuJourAvant18h30(string $now, string $lastDate): void
    {
        $dates = $this->dates($this->fetch(self::LVC_CSV, now: $now));

        self::assertSame($lastDate, end($dates));
    }

    public function testLitLesCoursDuCacMalgreSonVolumeNul(): void
    {
        $history = $this->fetch(self::CAC_CSV);

        self::assertSame(['2026-12-18', '2026-12-22'], $this->dates($history));
        self::assertSame('8154.3100', $history->quotes[0]->close);
        self::assertSame(0, $history->quotes[0]->volume);
        self::assertTrue($history->quotes[0]->isTraded());
    }

    public function testIgnoreUneSeanceSansCours(): void
    {
        $csv = str_replace('17/12/2026;42.43;42.825;42.25;42.795;42.795', '17/12/2026;-;-;-;-;-', self::LVC_CSV);

        self::assertNotContains('2026-12-17', $this->dates($this->fetch($csv)));
    }

    public function testRetourneUnHistoriqueVideSansSeance(): void
    {
        $csv = substr(self::LVC_CSV, 0, (int) strpos(self::LVC_CSV, '22/12/2026'));

        self::assertSame([], $this->fetch($csv)->quotes);
    }

    #[TestWith(['<html><body>Maintenance</body></html>', 'en-tête des cours absent'], 'page HTML')]
    #[TestWith(["Date;Open;High;Low;Last\n22/12/2026;1;1;1;1\n", 'colonne « Close » absente'], 'colonne manquante')]
    #[TestWith(["Date;Open;High;Low;Close;\"Number of Shares\"\n2026-12-22;1;1;1;1;1\n", 'date « 2026-12-22 »'], 'date mal écrite')]
    public function testSignaleUneReponseInattendue(string $csv, string $message): void
    {
        $this->expectException(MarketDataException::class);
        $this->expectExceptionMessage($message);

        $this->fetch($csv);
    }

    public function testSignaleUneErreurHttp(): void
    {
        $this->expectException(MarketDataException::class);
        $this->expectExceptionMessage('code HTTP 503');

        $this->fetch(new MockResponse('', ['http_code' => 503]));
    }

    public function testSignaleUneErreurDeConnexion(): void
    {
        $this->expectException(MarketDataException::class);
        $this->expectExceptionMessage('non téléchargés depuis Euronext');

        $this->fetch(new MockResponse('', ['error' => 'Délai dépassé']));
    }

    #[TestWith(['FR0010592014', 'PAR', 'FR0010592014-XPAR'], 'Euronext Paris')]
    #[TestWith([null, 'PAR', null], 'sans ISIN')]
    #[TestWith(['FR0010592014', null, null], 'sans place')]
    #[TestWith(['US0378331005', 'NASDAQ', null], 'autre place')]
    public function testDonneLeCodeDeLInstrumentChezEuronext(?string $isin, ?string $exchange, ?string $expected): void
    {
        $instrument = (new Instrument())->setIsin($isin)->setExchange($exchange);

        self::assertSame($expected, EuronextProvider::codeFor($instrument));
    }

    private function fetch(MockResponse|string $response, string $from = '2026-12-01', string $to = '2026-12-31', string $now = self::AFTER_CLOSE): QuoteHistory
    {
        $response = \is_string($response) ? new MockResponse($response) : $response;
        $provider = new EuronextProvider(new MockHttpClient($response), new MockClock($now, 'Europe/Paris'));

        return $provider->fetchDailyQuotes(self::LVC, new \DateTimeImmutable($from), new \DateTimeImmutable($to));
    }

    /**
     * @return list<string>
     */
    private function dates(QuoteHistory $history): array
    {
        return array_map(static fn ($quote): string => $quote->tradingDate->format('Y-m-d'), $history->quotes);
    }
}
