// Tests de la conservation des tracés du graphique. Lancement : node --test tests/JavaScript/
import { describe, test } from 'node:test';
import assert from 'node:assert/strict';
import {
    HIT_TOLERANCE_PX,
    createHorizontalLine,
    findHorizontalLineAt,
    isValidDrawing,
    loadDrawings,
    removeDrawing,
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

describe('removeDrawing', () => {
    test('retire le tracé désigné sans modifier la liste d’origine', () => {
        const drawings = [createHorizontalLine(7500), createHorizontalLine(7900)];
        const remaining = removeDrawing(drawings, drawings[0].id);

        assert.deepEqual(remaining, [drawings[1]]);
        assert.equal(drawings.length, 2);
    });

    test('rend la liste inchangée pour un identifiant inconnu', () => {
        const drawings = [createHorizontalLine(7500)];

        assert.deepEqual(removeDrawing(drawings, 'inconnu'), drawings);
    });
});

describe('findHorizontalLineAt', () => {
    // Échelle fictive : 1 point de prix = 1 pixel, le prix 8000 en haut (y = 0)
    const priceToY = (price) => 8000 - price;
    const support = { id: 's', type: 'horizontal', price: 7500 }; // y = 500
    const resistance = { id: 'r', type: 'horizontal', price: 7510 }; // y = 490

    test('trouve la ligne cliquée à la tolérance près', () => {
        assert.equal(findHorizontalLineAt([support], 500, priceToY), support);
        assert.equal(findHorizontalLineAt([support], 500 + HIT_TOLERANCE_PX, priceToY), support);
        assert.equal(findHorizontalLineAt([support], 500 - HIT_TOLERANCE_PX, priceToY), support);
    });

    test('ne trouve rien au-delà de la tolérance ou sans ligne', () => {
        assert.equal(findHorizontalLineAt([support], 500 + HIT_TOLERANCE_PX + 1, priceToY), null);
        assert.equal(findHorizontalLineAt([], 500, priceToY), null);
    });

    test('choisit la ligne la plus proche quand deux lignes sont à portée', () => {
        assert.equal(findHorizontalLineAt([support, resistance], 493, priceToY), resistance);
        assert.equal(findHorizontalLineAt([resistance, support], 497, priceToY), support);
    });

    test('ignore une ligne dont l’ordonnée ne peut pas être calculée', () => {
        assert.equal(findHorizontalLineAt([support], 500, () => null), null);
    });

    test('accepte une autre tolérance', () => {
        assert.equal(findHorizontalLineAt([support], 510, priceToY, 10), support);
        assert.equal(findHorizontalLineAt([support], 502, priceToY, 1), null);
    });
});
