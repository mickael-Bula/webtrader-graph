// Tests de la taille d'une ligne sur la page Configuration. Lancement : node --test tests/JavaScript/
import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { DISCOURAGED_LINE_SHARE, lineShare, parseNumber, sizingWarning } from '../../assets/settings/position_sizing.js';

describe('part du portefeuille', () => {
    test('en pourcentage, la part est celle saisie', () => {
        assert.equal(lineShare({ sizing: 'percent', capital: 7500, positionSize: 750, percent: 5 }), 5);
    });

    test('en montant fixe, la part est rapportée au capital', () => {
        assert.equal(lineShare({ sizing: 'fixed', capital: 7500, positionSize: 750, percent: 5 }), 10);
        assert.equal(lineShare({ sizing: 'fixed', capital: 10000, positionSize: 1250, percent: null }), 12.5);
    });

    test("ignore le champ de l'autre mode", () => {
        assert.equal(lineShare({ sizing: 'percent', capital: 7500, positionSize: 5000, percent: 4 }), 4);
        assert.equal(lineShare({ sizing: 'fixed', capital: 7500, positionSize: 375, percent: 50 }), 5);
    });

    test('ne se calcule pas sur une saisie incomplète', () => {
        assert.equal(lineShare({ sizing: 'percent', capital: 7500, positionSize: 750, percent: null }), null);
        assert.equal(lineShare({ sizing: 'percent', capital: 7500, positionSize: 750, percent: 0 }), null);
        assert.equal(lineShare({ sizing: 'fixed', capital: null, positionSize: 750, percent: 5 }), null);
        assert.equal(lineShare({ sizing: 'fixed', capital: 0, positionSize: 750, percent: 5 }), null);
        assert.equal(lineShare({ sizing: 'fixed', capital: 7500, positionSize: null, percent: 5 }), null);
        assert.equal(lineShare({ sizing: null, capital: 7500, positionSize: 750, percent: 5 }), null);
    });
});

describe('avertissement', () => {
    test('rien dans le seuil conseillé, seuil compris', () => {
        assert.equal(DISCOURAGED_LINE_SHARE, 10);
        assert.equal(sizingWarning(5), null);
        assert.equal(sizingWarning(10), null);
        assert.equal(sizingWarning(null), null);
    });

    test('au-delà, donne la part de la ligne', () => {
        const warning = sizingWarning(12.5);

        assert.ok(warning.startsWith('Une ligne de 12,5 % du portefeuille est déconseillée'), warning);
        assert.ok(warning.includes('au-delà de 10 %'), warning);
    });

    test('arrondit la part à une décimale', () => {
        assert.ok(sizingWarning(10.04).startsWith('Une ligne de 10 % du portefeuille'));
        assert.ok(sizingWarning(100 / 7).startsWith('Une ligne de 14,3 % du portefeuille'));
    });
});

describe('lecture des champs', () => {
    test('lit un nombre avec un point ou une virgule', () => {
        assert.equal(parseNumber('750'), 750);
        assert.equal(parseNumber('750.50'), 750.5);
        assert.equal(parseNumber('5,5'), 5.5);
        assert.equal(parseNumber(' 7 500 '), 7500);
    });

    test('rend null pour un champ vide ou invalide', () => {
        assert.equal(parseNumber(''), null);
        assert.equal(parseNumber(null), null);
        assert.equal(parseNumber('abc'), null);
        assert.equal(parseNumber('-5'), null);
    });
});
