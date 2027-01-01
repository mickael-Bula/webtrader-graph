<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketData;

use App\MarketData\CachedIntradayCandles;
use App\MarketData\IntradayCandle;
use App\MarketData\IntradayDataProviderInterface;
use App\MarketData\MarketDataException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

final class CachedIntradayCandlesTest extends TestCase
{
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-07 14:00 Europe/Paris');
    }

    public function testNInterrogeLeFournisseurQuUneFoisParPeriode(): void
    {
        $provider = $this->createMock(IntradayDataProviderInterface::class);
        $provider->expects(self::exactly(2))->method('fetchIntradayCandles')->with('^FCHI')
            ->willReturnOnConsecutiveCalls([$this->candle(8300)], [$this->candle(8400)]);
        $candles = $this->cached($provider);

        self::assertSame(8300.0, $candles->get('^FCHI')[0]->close);
        $this->clock->sleep(CachedIntradayCandles::LIFETIME - 1);
        self::assertSame(8300.0, $candles->get('^FCHI')[0]->close);
        $this->clock->sleep(2);
        self::assertSame(8400.0, $candles->get('^FCHI')[0]->close);
    }

    public function testSepareLesActifs(): void
    {
        $provider = self::createStub(IntradayDataProviderInterface::class);
        $provider->method('fetchIntradayCandles')->willReturnMap([
            ['^FCHI', [$this->candle(8300)]],
            ['^GDAXI', [$this->candle(26000)]],
        ]);
        $candles = $this->cached($provider);

        self::assertSame(8300.0, $candles->get('^FCHI')[0]->close);
        self::assertSame(26000.0, $candles->get('^GDAXI')[0]->close);
    }

    public function testReessaieApresUnEchec(): void
    {
        $provider = $this->createMock(IntradayDataProviderInterface::class);
        $provider->expects(self::exactly(2))->method('fetchIntradayCandles')
            ->willReturnOnConsecutiveCalls(self::throwException(new MarketDataException('Yahoo ne répond pas.')), [$this->candle(8300)]);
        $candles = $this->cached($provider);

        try {
            $candles->get('^FCHI');
            self::fail("L'échec n'est pas signalé.");
        } catch (MarketDataException) {
        }

        self::assertCount(1, $candles->get('^FCHI'));
    }

    private function cached(IntradayDataProviderInterface $provider): CachedIntradayCandles
    {
        return new CachedIntradayCandles($provider, new ArrayAdapter(clock: $this->clock));
    }

    private function candle(float $price): IntradayCandle
    {
        return new IntradayCandle(new \DateTimeImmutable('2026-12-07 13:45 Europe/Paris'), $price, $price, $price, $price, 10);
    }
}
