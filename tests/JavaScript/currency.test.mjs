// Tests de l'affichage en euros. Lancement : node --test tests/JavaScript/
import { test, describe, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { displayedCurrency, isConverted, toEuros } from '../../assets/dashboard/currency.js';
import { refreshMarketData } from '../../assets/dashboard/market_data.js';
import { ASSETS_CONFIG, resetState, state } from '../../assets/dashboard/state.js';

const candle = (time, close) => ({ time, open: close, high: close, low: close, close, volume: 10 });

describe('toEuros', () => {
    test('divise les quatre cours par le taux de la séance, sans toucher au volume', () => {
        const gold = [{ time: '2026-12-31', open: 3000, high: 3600, low: 2400, close: 3300, volume: 7 }];

        assert.deepEqual(toEuros(gold, [candle('2026-12-31', 1.2)]), [
            { time: '2026-12-31', open: 2500, high: 3000, low: 2000, close: 2750, volume: 7 },
        ]);
        assert.equal(gold[0].close, 3300);
    });

    test('reprend le dernier taux connu quand celui de la séance manque', () => {
        const rates = [candle('2026-12-28', 1.25), candle('2026-12-31', 2)];
        const gold = ['2026-12-28', '2026-12-29', '2026-12-30', '2026-12-31'].map((time) => candle(time, 100));

        assert.deepEqual(toEuros(gold, rates).map(({ close }) => close), [80, 80, 80, 50]);
    });

    test('retire les séances antérieures au premier taux, sans prendre un taux futur', () => {
        const gold = [candle('2026-12-28', 100), candle('2026-12-29', 100)];

        assert.deepEqual(toEuros(gold, [candle('2026-12-29', 1.25)]).map(({ time }) => time), ['2026-12-29']);
        assert.deepEqual(toEuros(gold, []), []);
    });
});

describe('affichage en euros', () => {
    beforeEach(() => {
        resetState();
        for (const symbol of Object.keys(ASSETS_CONFIG)) {
            state.dailyCandles[symbol] = [candle('2026-12-30', 110), candle('2026-12-31', 120)];
        }
        state.dailyCandles['EURUSD=X'] = [candle('2026-12-30', 1.1), candle('2026-12-31', 1.25)];
    });

    test("ne concerne que l'or et le Brent", () => {
        assert.deepEqual(Object.keys(ASSETS_CONFIG).filter(isConverted), []);

        state.displayCurrency = 'EUR';

        assert.deepEqual(Object.keys(ASSETS_CONFIG).filter(isConverted), ['GC=F', 'BZ=F']);
        assert.deepEqual(displayedCurrency('GC=F'), { currency: 'EUR', currencySymbol: '€' });
        assert.deepEqual(displayedCurrency('EURUSD=X'), { currency: 'USD', currencySymbol: '$' });
        assert.deepEqual(displayedCurrency('^FCHI'), { currency: 'PTS', currencySymbol: '' });
    });

    test('convertit le dernier cours, sa variation et les bougies, puis revient aux dollars', () => {
        state.displayCurrency = 'EUR';
        refreshMarketData();

        // En dollars l'or monte de 110 à 120 ; en euros il baisse de 100 à 96
        assert.equal(state.latestQuotes['GC=F'].price, 96);
        assert.equal(state.latestQuotes['GC=F'].changePct.toFixed(2), '-4.00');
        assert.equal(state.marketData['GC=F'].candles.at(-1).close, 96);
        assert.equal(state.latestQuotes['^GDAXI'].price, 120);
        assert.equal(state.latestQuotes['EURUSD=X'].price, 1.25);

        state.displayCurrency = 'USD';
        refreshMarketData();

        assert.equal(state.latestQuotes['GC=F'].price, 120);
        assert.equal(state.marketData['GC=F'].candles.at(-1).close, 120);
    });
});
