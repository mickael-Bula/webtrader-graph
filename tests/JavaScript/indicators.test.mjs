// Tests du calcul des indicateurs. Lancement : node --test tests/JavaScript/
import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import {
    calculateIndicators,
    calculateMacd,
    calculateRsi,
    MACD_FAST,
    MACD_SIGNAL,
    MACD_SLOW,
    RSI_PERIOD,
} from '../../assets/dashboard/indicators.js';

const here = dirname(fileURLToPath(import.meta.url));
const loadFixture = (name) => JSON.parse(readFileSync(join(here, 'fixtures', name), 'utf8'));

/** Construit des bougies datées à partir d'une liste de clôtures. */
function candlesFrom(closes) {
    return closes.map((close, i) => ({
        time: new Date(Date.UTC(2024, 0, 1 + i)).toISOString().slice(0, 10),
        close,
    }));
}

const assertClose = (actual, expected, message) =>
    assert.ok(Math.abs(actual - expected) <= 1e-6, `${message} : ${actual} attendu ${expected}`);

describe('calculateRsi', () => {
    const fixture = loadFixture('rsi-reference.json');
    const candles = fixture.candles;

    test('retrouve la référence indépendante (RSI de Wilder)', () => {
        const series = calculateRsi(candles);
        assert.equal(series.length, fixture.rsi.length);
        fixture.rsi.forEach((expected, i) => {
            assert.equal(series[i].time, expected.time, `date de rsi[${i}]`);
            assertClose(series[i].value, expected.value, `rsi[${i}]`);
        });
    });

    test('la première valeur est datée de la bougie d\'indice 14', () => {
        assert.equal(calculateRsi(candles)[0].time, candles[RSI_PERIOD].time);
    });

    test('la série compte n - 14 points', () => {
        assert.equal(calculateRsi(candles).length, candles.length - RSI_PERIOD);
    });

    test('vaut 100 quand il n\'y a que des hausses', () => {
        const rising = candlesFrom(Array.from({ length: 30 }, (_, i) => 10 + i));
        assert.ok(calculateRsi(rising).every((point) => point.value === 100));
    });

    test('vaut 0 quand il n\'y a que des baisses', () => {
        const falling = candlesFrom(Array.from({ length: 30 }, (_, i) => 50 - i));
        assert.ok(calculateRsi(falling).every((point) => point.value === 0));
    });

    test('vaut 50 pour une série constante (convention)', () => {
        const flat = candlesFrom(new Array(30).fill(12.5));
        const series = calculateRsi(flat);
        assert.equal(series.length, 30 - RSI_PERIOD);
        assert.ok(series.every((point) => point.value === 50));
    });

    test('est vide avec 14 bougies ou moins, et contient une valeur avec 15', () => {
        assert.deepEqual(calculateRsi(candlesFrom([])), []);
        assert.deepEqual(calculateRsi(candles.slice(0, 14)), []);
        assert.equal(calculateRsi(candles.slice(0, 15)).length, 1);
    });

    test('reste entre 0 et 100', () => {
        const series = calculateRsi(candles);
        assert.ok(series.every((point) => point.value >= 0 && point.value <= 100));
    });

    test('accepte une période personnalisée', () => {
        const series = calculateRsi(candles, 5);
        assert.equal(series[0].time, candles[5].time);
        assert.equal(series.length, candles.length - 5);
    });
});

describe('calculateMacd', () => {
    const fixture = loadFixture('macd-reference.json');

    test('retrouve la référence indépendante (MACD, signal, histogramme)', () => {
        const result = calculateMacd(fixture.candles);
        for (const [actualKey, expectedKey] of [['macd', 'macd'], ['macdSignal', 'signal'], ['macdHistogram', 'histogram']]) {
            assert.equal(result[actualKey].length, fixture[expectedKey].length, `longueur de ${actualKey}`);
            fixture[expectedKey].forEach((expected, i) => {
                assert.equal(result[actualKey][i].time, expected.time, `date de ${actualKey}[${i}]`);
                assertClose(result[actualKey][i].value, expected.value, `${actualKey}[${i}]`);
            });
        }
    });

    test('le MACD commence à l\'indice 25 et le signal à l\'indice 33', () => {
        const { candles } = fixture;
        const result = calculateMacd(candles);
        assert.equal(result.macd[0].time, candles[MACD_SLOW - 1].time);
        assert.equal(result.macd.length, candles.length - (MACD_SLOW - 1));
        assert.equal(result.macdSignal[0].time, candles[MACD_SLOW + MACD_SIGNAL - 2].time);
        assert.equal(result.macdSignal.length, candles.length - (MACD_SLOW + MACD_SIGNAL - 2));
        assert.equal(result.macdHistogram.length, result.macdSignal.length);
    });

    test('histogramme = MACD - signal à chaque date', () => {
        const result = calculateMacd(fixture.candles);
        const macdByTime = new Map(result.macd.map((point) => [point.time, point.value]));
        result.macdSignal.forEach((point, i) => {
            const histogram = result.macdHistogram[i];
            assert.equal(histogram.time, point.time);
            // Les trois séries sont arrondies à 6 décimales : l'écart cumulé peut atteindre 1,5e-6
            const expected = macdByTime.get(point.time) - point.value;
            assert.ok(Math.abs(histogram.value - expected) <= 2e-6, `histogramme ${point.time} : ${histogram.value} attendu ${expected}`);
        });
    });

    test('est vide avec moins de 26 bougies', () => {
        const result = calculateMacd(fixture.candles.slice(0, MACD_SLOW - 1));
        assert.deepEqual(result, { macd: [], macdSignal: [], macdHistogram: [] });
    });

    test('a un MACD mais pas de signal entre 26 et 33 bougies', () => {
        const result = calculateMacd(fixture.candles.slice(0, MACD_SLOW + MACD_SIGNAL - 2));
        assert.equal(result.macd.length, MACD_SIGNAL - 1);
        assert.deepEqual(result.macdSignal, []);
        assert.deepEqual(result.macdHistogram, []);
    });

    test('vaut 0 partout pour une série constante', () => {
        const result = calculateMacd(candlesFrom(new Array(50).fill(20)));
        for (const key of ['macd', 'macdSignal', 'macdHistogram']) {
            assert.ok(result[key].length > 0);
            assert.ok(result[key].every((point) => point.value === 0), key);
        }
    });

    test('accepte des paramètres personnalisés (3, 6, 2)', () => {
        const { candles } = fixture;
        const result = calculateMacd(candles, 3, 6, 2);
        assert.equal(result.macd[0].time, candles[5].time);
        assert.equal(result.macdSignal[0].time, candles[6].time);
        assert.equal(result.macd.length, candles.length - 5);
        assert.equal(result.macdSignal.length, candles.length - 6);
    });

    test('expose les paramètres par défaut attendus', () => {
        assert.deepEqual([RSI_PERIOD, MACD_FAST, MACD_SLOW, MACD_SIGNAL], [14, 12, 26, 9]);
    });
});

describe('calculateIndicators', () => {
    test('renvoie la dernière valeur du RSI arrondie à une décimale', () => {
        const candles = loadFixture('rsi-reference.json').candles;
        const result = calculateIndicators(candles);
        const last = result.rsiSeries[result.rsiSeries.length - 1].value;
        assert.equal(result.rsi, Number(last.toFixed(1)));
    });

    test('renvoie un RSI null et des séries vides s\'il y a trop peu de bougies', () => {
        const result = calculateIndicators(candlesFrom([10, 11, 12]));
        assert.equal(result.rsi, null);
        assert.deepEqual(result.rsiSeries, []);
        assert.deepEqual(result.macd, []);
    });

    test('expose les séries du MACD', () => {
        const result = calculateIndicators(loadFixture('macd-reference.json').candles);
        for (const key of ['macd', 'macdSignal', 'macdHistogram', 'sma20', 'sma50', 'bbUpper', 'bbLower']) {
            assert.ok(Array.isArray(result[key]), key);
        }
    });
});
