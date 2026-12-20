// Tests de la conservation des tracés du graphique. Lancement : node --test tests/JavaScript/
import { describe, test } from 'node:test';
import assert from 'node:assert/strict';
import {
    createHorizontalLine,
    isValidDrawing,
    loadDrawings,
    saveDrawings,
    storageKey,
} from '../../assets/dashboard/drawings.js';

/**
 * Faux stockage, même interface que localStorage (getItem renvoie null pour une clé absente)
 */
function fakeStorage(initial = {}) {
    const items = new Map(Object.entries(initial));

    return {
        items,
        getItem: (key) => (items.has(key) ? items.get(key) : null),
        setItem: (key, value) => items.set(key, String(value)),
    };
}

describe('createHorizontalLine', () => {
    test('crée une ligne horizontale valide au prix donné', () => {
        const line = createHorizontalLine(7512.5);

        assert.equal(line.type, 'horizontal');
        assert.equal(line.price, 7512.5);
        assert.ok(isValidDrawing(line));
    });

    test('donne un identifiant différent à chaque ligne', () => {
        assert.notEqual(createHorizontalLine(41).id, createHorizontalLine(41).id);
    });

    test('refuse un prix nul, négatif ou non numérique', () => {
        for (const price of [0, -1, NaN, Infinity, null, undefined, '41']) {
            assert.equal(createHorizontalLine(price), null, `prix ${String(price)}`);
        }
    });
});

describe('isValidDrawing', () => {
    test('écarte les tracés incomplets ou inconnus', () => {
        const invalid = [
            null,
            'texte',
            {},
            { id: '', type: 'horizontal', price: 41 },
            { id: 'a', type: 'cercle', price: 41 },
            { id: 'a', type: 'horizontal' },
            { id: 'a', type: 'horizontal', price: '41' },
            { id: 1, type: 'horizontal', price: 41 },
        ];
        for (const drawing of invalid) {
            assert.equal(isValidDrawing(drawing), false, JSON.stringify(drawing));
        }
    });
});

describe('loadDrawings et saveDrawings', () => {
    test('relit les tracés enregistrés pour le même actif', () => {
        const storage = fakeStorage();
        const drawings = [createHorizontalLine(7500), createHorizontalLine(7900)];

        assert.equal(saveDrawings(storage, '^FCHI', drawings), true);
        assert.deepEqual(loadDrawings(storage, '^FCHI'), drawings);
    });

    test('garde une liste distincte par actif', () => {
        const storage = fakeStorage();
        saveDrawings(storage, '^FCHI', [createHorizontalLine(7500)]);

        assert.deepEqual(loadDrawings(storage, 'LVC.PA'), []);
        assert.equal(storage.items.has(storageKey('^FCHI')), true);
        assert.equal(storage.items.has(storageKey('LVC.PA')), false);
    });

    test('renvoie une liste vide sans tracé enregistré', () => {
        assert.deepEqual(loadDrawings(fakeStorage(), '^FCHI'), []);
    });

    test('renvoie une liste vide pour un contenu illisible ou d’un autre format', () => {
        const key = storageKey('^FCHI');
        const contents = [
            '{pas du json',
            '"texte"',
            '[]',
            JSON.stringify({ drawings: [] }),
            JSON.stringify({ version: 2, drawings: [{ id: 'a', type: 'horizontal', price: 41 }] }),
            JSON.stringify({ version: 1, drawings: 'non' }),
        ];
        for (const content of contents) {
            assert.deepEqual(loadDrawings(fakeStorage({ [key]: content }), '^FCHI'), [], content);
        }
    });

    test('écarte les tracés invalides et garde les autres', () => {
        const valid = { id: 'a', type: 'horizontal', price: 41 };
        const content = JSON.stringify({ version: 1, drawings: [valid, { id: 'b', type: 'horizontal', price: -3 }] });

        assert.deepEqual(loadDrawings(fakeStorage({ [storageKey('LVC.PA')]: content }), 'LVC.PA'), [valid]);
    });

    test('renvoie une liste vide quand la lecture est refusée', () => {
        const storage = { getItem: () => { throw new Error('SecurityError'); } };

        assert.deepEqual(loadDrawings(storage, '^FCHI'), []);
    });

    test('renvoie false quand l’écriture est refusée', () => {
        const storage = { setItem: () => { throw new Error('QuotaExceededError'); } };

        assert.equal(saveDrawings(storage, '^FCHI', [createHorizontalLine(41)]), false);
    });
});
