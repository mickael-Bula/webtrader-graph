// Tests de la watchlist et du sélecteur d'actifs. Lancement : node --test tests/JavaScript/
import { test, describe, beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { renderWatchlist } from '../../assets/dashboard/panels.js';
import { ASSETS_CONFIG, resetState, state } from '../../assets/dashboard/state.js';

const SYMBOLS = ['^FCHI', 'LVC.PA', '^GDAXI', 'GC=F', 'BZ=F', 'EURUSD=X'];

test("le sélecteur de l'en-tête propose les actifs du dashboard, dans le même ordre", () => {
    const header = readFileSync(new URL('../../templates/home/_header.html.twig', import.meta.url), 'utf8');
    const options = [...header.matchAll(/<option value="([^"]+)">([^<]+)</g)].map(([, value, label]) => ({ value, label }));

    assert.deepEqual(Object.keys(ASSETS_CONFIG), SYMBOLS);
    assert.deepEqual(options, Object.values(ASSETS_CONFIG).map(({ symbol, name }) => ({ value: symbol, label: `${symbol} — ${name}` })));
});

describe('renderWatchlist', () => {
    const originalDocument = globalThis.document;
    let elements;

    /** Élément minimal, qui garde son contenu, ses enfants et son action au clic */
    function fakeElement() {
        return {
            children: [],
            appendChild(child) { this.children.push(child); },
            addEventListener(type, listener) { this[`on${type}`] = listener; },
        };
    }

    beforeEach(() => {
        elements = { 'watchlist-container': fakeElement(), 'watchlist-count': fakeElement() };
        globalThis.document = { getElementById: (id) => elements[id], createElement: fakeElement };
        resetState();
        for (const symbol of SYMBOLS) state.latestQuotes[symbol] = { price: 100, changePct: 1 };
    });

    afterEach(() => {
        globalThis.document = originalDocument;
    });

    test('affiche une ligne par actif et leur nombre', () => {
        renderWatchlist(() => {});

        const rows = elements['watchlist-container'].children;
        assert.equal(rows.length, 6);
        assert.match(rows[2].innerHTML, />DAX</);
        assert.equal(elements['watchlist-count'].textContent, '6 actifs');
    });

    test('affiche le nom des actifs, sans leur symbole', () => {
        renderWatchlist(() => {});

        elements['watchlist-container'].children.forEach((row, i) => {
            const { symbol, name } = ASSETS_CONFIG[SYMBOLS[i]];
            assert.ok(row.innerHTML.includes(`>${name}<`), name);
            assert.ok(!row.innerHTML.includes(symbol), symbol);
        });
    });

    test("affiche l'or en dollars et l'EUR/USD avec quatre décimales", () => {
        state.latestQuotes['GC=F'] = { price: 3596.7, changePct: 1.79 };
        state.latestQuotes['EURUSD=X'] = { price: 1.05973, changePct: -0.3 };

        renderWatchlist(() => {});

        const rows = elements['watchlist-container'].children;
        assert.match(rows[3].innerHTML, /3596\.70 <span[^>]*>\$</);
        assert.match(rows[5].innerHTML, /1\.0597 <span[^>]*>\$</);
    });

    test("affiche l'or et le Brent en euros si cette devise est choisie, mais pas l'EUR/USD", () => {
        state.displayCurrency = 'EUR';

        renderWatchlist(() => {});

        const rows = elements['watchlist-container'].children;
        assert.match(rows[3].innerHTML, /100\.00 <span[^>]*>€</);
        assert.match(rows[4].innerHTML, /100\.00 <span[^>]*>€</);
        assert.match(rows[5].innerHTML, /100\.0000 <span[^>]*>\$</);
    });

    test("un clic choisit l'actif, sauf s'il est déjà affiché", () => {
        const selected = [];
        renderWatchlist((symbol) => selected.push(symbol));

        elements['watchlist-container'].children.forEach((row) => row.onclick());

        assert.deepEqual(selected, SYMBOLS.slice(1));
    });
});
