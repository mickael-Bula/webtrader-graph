// Tests des données de la page Horizons. Lancement : node --test tests/JavaScript/
import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { legendAt, toHorizonData, visibleRange } from '../../assets/horizons/series.js';

/** Bougies dont la clôture augmente de 1 par séance, à partir de 101 */
function risingCandles(count) {
    return Array.from({ length: count }, (_, index) => ({ time: index + 1, open: 100 + index, high: 102 + index, low: 99 + index, close: 101 + index }));
}

describe('legendAt', () => {
    test('donne la dernière bougie sans survol', () => {
        const legend = legendAt(toHorizonData(risingCandles(60)));

        assert.equal(legend.open, 159);
        assert.equal(legend.close, 160);
        assert.equal(legend.sma20, 150.5); // moyenne de 141 à 160
        assert.equal(legend.sma50, 135.5); // moyenne de 111 à 160
        assert.equal(legend.rsi, 100); // aucune baisse
        assert.equal(legend.changePct.toFixed(4), ((1 / 159) * 100).toFixed(4));
    });

    test('donne la bougie survolée, et null pour un indicateur pas encore calculable', () => {
        const legend = legendAt(toHorizonData(risingCandles(60)), 20);

        assert.equal(legend.close, 120);
        assert.equal(legend.sma20, 110.5);
        assert.equal(legend.sma50, null);
    });

    test('revient à la dernière bougie pour une date inconnue', () => {
        assert.equal(legendAt(toHorizonData(risingCandles(3)), 99).close, 103);
    });

    test('ne donne rien sans bougie', () => {
        assert.equal(legendAt(toHorizonData([])), null);
    });
});

describe('visibleRange', () => {
    test('montre les 100 dernières bougies', () => {
        assert.deepEqual(visibleRange(3044), { from: 2944, to: 3046 });
    });

    test('montre tout un historique court', () => {
        assert.deepEqual(visibleRange(30), { from: 0, to: 32 });
    });
});
