import { describe, test } from 'node:test';
import assert from 'node:assert/strict';
import {
    gapPercent,
    leveragedPercent,
    leveragedPrice,
    parseNumber,
    targetLevel,
} from '../../assets/dashboard/calculator.js';

const assertClose = (actual, expected) => assert.ok(Math.abs(actual - expected) < 0.005, `${actual} attendu ${expected}`);

describe('parseNumber', () => {
    test('accepte la virgule, le point, les espaces et le signe moins typographique', () => {
        assert.equal(parseNumber('41,5'), 41.5);
        assert.equal(parseNumber('41.5'), 41.5);
        assert.equal(parseNumber(' 7 900 '), 7900);
        assert.equal(parseNumber('7 900,00'), 7900);
        assert.equal(parseNumber('-5,06'), -5.06);
        assert.equal(parseNumber('−5,06'), -5.06);
        assert.equal(parseNumber('+10'), 10);
    });

    test('renvoie null pour une saisie vide, incomplète ou invalide', () => {
        for (const text of ['', ' ', '-', ',', 'abc', '12a', '1,2,3', '1e3', 'Infinity']) {
            assert.equal(parseNumber(text), null, `« ${text} »`);
        }
    });
});

describe('gapPercent', () => {
    test('rapporte l\'écart à l\'entrée, avec son signe', () => {
        assertClose(gapPercent(7900, 7500), -5.06);
        assertClose(gapPercent(7500, 7900), 5.33);
        assert.equal(gapPercent(7500, 7500), 0);
    });

    test('renvoie null sans deux niveaux strictement positifs', () => {
        assert.equal(gapPercent(null, 7500), null);
        assert.equal(gapPercent(7900, null), null);
        assert.equal(gapPercent(0, 7500), null);
        assert.equal(gapPercent(7900, -1), null);
    });
});

describe('targetLevel', () => {
    test('retrouve la sortie à partir de l\'écart non arrondi', () => {
        assertClose(targetLevel(7900, gapPercent(7900, 7500)), 7500);
        assertClose(targetLevel(100, 10), 110);
        assertClose(targetLevel(100, -10), 90);
    });

    test('renvoie null sans entrée positive, sans écart ou si le niveau tombe à zéro', () => {
        assert.equal(targetLevel(null, 5), null);
        assert.equal(targetLevel(0, 5), null);
        assert.equal(targetLevel(100, null), null);
        assert.equal(targetLevel(100, -100), null);
    });
});

describe('véhicule à levier', () => {
    test('applique le levier à l\'écart et au cours', () => {
        const percent = gapPercent(7900, 7500);

        assertClose(leveragedPercent(percent, 2), -10.13);
        assertClose(leveragedPrice(41, percent, 2), 36.85);
        assertClose(leveragedPrice(41, percent, 1), 38.92);
    });

    test('renvoie null sans levier positif, sans cours ou sans écart', () => {
        assert.equal(leveragedPercent(-5, null), null);
        assert.equal(leveragedPercent(-5, 0), null);
        assert.equal(leveragedPercent(null, 2), null);
        assert.equal(leveragedPrice(null, -5, 2), null);
        assert.equal(leveragedPrice(41, -50, 2), null);
    });
});
