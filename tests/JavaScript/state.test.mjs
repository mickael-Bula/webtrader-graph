// Tests de l'état initial du dashboard. Lancement : node --test tests/JavaScript/
import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { DEFAULT_INDICATORS, countActiveIndicators, resetState, state } from '../../assets/dashboard/state.js';

describe('indicateurs par défaut', () => {
    test('SMA 20, SMA 50 et RSI actifs ; Bollinger et MACD inactifs', () => {
        assert.deepEqual({ ...DEFAULT_INDICATORS }, { sma20: true, sma50: true, bb: false, rsi: true, macd: false });
    });

    test('le badge compte les indicateurs actifs', () => {
        assert.equal(countActiveIndicators(DEFAULT_INDICATORS), 3);
        assert.equal(countActiveIndicators({ sma20: false, rsi: false }), 0);
    });

    test("resetState copie les valeurs par défaut sans altérer la constante", () => {
        resetState();
        assert.deepEqual(state.indicators, DEFAULT_INDICATORS);
        state.indicators.macd = true;
        assert.equal(DEFAULT_INDICATORS.macd, false);
        resetState();
        assert.equal(state.indicators.macd, false);
    });
});
