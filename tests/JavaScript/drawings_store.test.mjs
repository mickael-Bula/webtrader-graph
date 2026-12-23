// Tests de l'enregistrement des tracés en base. Lancement : node --test tests/JavaScript/
import { describe, test } from 'node:test';
import assert from 'node:assert/strict';
import { createDrawingsStore } from '../../assets/dashboard/drawings_store.js';

const CAC = '^FCHI';
const line = (id, price = 7500) => ({ id, type: 'horizontal', price });

const json = (content, status = 200) => ({ ok: status < 400, status, redirected: false, json: async () => content });
const loginPage = () => ({ ok: true, status: 200, redirected: true, json: async () => JSON.parse('<html>') });
const errorPage = (status) => ({ ok: false, status, redirected: false, json: async () => JSON.parse('<html>') });

/**
 * Store relié à un faux serveur : chaque requête prend la réponse suivante de la liste (une erreur est levée,
 * une promesse est attendue)
 */
function createStore(...responses) {
    const requests = [];
    const errors = [];
    const store = createDrawingsStore({
        urlTemplate: '/api/drawings/SYMBOL',
        token: 'jeton',
        onError: (message, symbol) => errors.push({ message, symbol }),
        fetch: async (url, options = {}) => {
            requests.push({ url, ...options, body: options.body ? JSON.parse(options.body) : undefined });
            assert.ok(responses.length > 0, `requête inattendue : ${options.method ?? 'GET'} ${url}`);
            const response = await responses.shift();
            if (response instanceof Error) throw response;

            return response;
        },
    });

    return { store, requests, errors };
}

/**
 * Réponse que le test donne au moment voulu
 */
function deferred() {
    let resolve;
    const promise = new Promise((done) => {
        resolve = done;
    });

    return { promise, resolve };
}

describe('lecture', () => {
    test('rend les tracés de l\'actif, à l\'adresse de son symbole', async () => {
        const { store, requests } = createStore(json({ revision: 3, drawings: [line('a')] }));

        assert.deepEqual(await store.load(CAC), { drawings: [line('a')], isSaved: true });
        assert.equal(requests[0].url, '/api/drawings/%5EFCHI');
    });

    test('distingue une liste vidée d\'une absence d\'enregistrement', async () => {
        const { store } = createStore(json({ revision: 0, drawings: [] }), json({ revision: 2, drawings: [] }));

        assert.deepEqual(await store.load(CAC), { drawings: [], isSaved: false });
        assert.deepEqual(await store.load('LVC.PA'), { drawings: [], isSaved: true });
    });

    test('écarte un tracé invalide sans perdre les autres', async () => {
        const { store } = createStore(json({ revision: 1, drawings: [line('a', -1), line('b')] }));

        assert.deepEqual((await store.load(CAC)).drawings, [line('b')]);
    });

    test('signale une session expirée, une erreur du serveur ou une réponse illisible', async () => {
        const { store } = createStore(loginPage(), json({ error: 'Actif inconnu.' }, 404), errorPage(500), json({}));

        await assert.rejects(store.load(CAC), /session a expiré/);
        await assert.rejects(store.load(CAC), /Actif inconnu\./);
        await assert.rejects(store.load(CAC), /erreur 500/);
        await assert.rejects(store.load(CAC), /illisible/);
    });
});

describe('enregistrement', () => {
    test('envoie la liste, le jeton et la révision, qui suit celle du serveur', async () => {
        const { store, requests, errors } = createStore(json({ revision: 0, drawings: [] }), json({ revision: 1 }), json({ revision: 2 }));
        await store.load(CAC);

        assert.equal(await store.save(CAC, [line('a')]), true);
        assert.equal(await store.save(CAC, []), true);

        assert.equal(requests[1].method, 'PUT');
        assert.equal(requests[1].url, '/api/drawings/%5EFCHI');
        assert.equal(requests[1].headers['X-CSRF-Token'], 'jeton');
        assert.deepEqual(requests[1].body, { revision: 0, drawings: [line('a')] });
        assert.deepEqual(requests[2].body, { revision: 1, drawings: [] });
        assert.deepEqual(errors, []);
    });

    test('pendant un envoi, ne garde que la dernière liste pour le suivant', async () => {
        const first = deferred();
        const { store, requests } = createStore(json({ revision: 4, drawings: [] }), first.promise, json({ revision: 6 }));
        await store.load(CAC);

        const saves = [store.save(CAC, [line('a')]), store.save(CAC, [line('b')]), store.save(CAC, [line('c')])];
        assert.equal(requests.length, 2);
        first.resolve(json({ revision: 5 }));

        assert.deepEqual(await Promise.all(saves), [true, true, true]);
        assert.deepEqual(requests.slice(1).map(({ body }) => body), [
            { revision: 4, drawings: [line('a')] },
            { revision: 5, drawings: [line('c')] },
        ]);
    });

    test('chaque actif a sa révision et ses envois', async () => {
        const slow = deferred();
        const { store, requests } = createStore(
            json({ revision: 1, drawings: [] }), json({ revision: 8, drawings: [] }), slow.promise, json({ revision: 9 }),
        );
        await store.load(CAC);
        await store.load('LVC.PA');

        const cac = store.save(CAC, [line('a')]);
        assert.equal(await store.save('LVC.PA', [line('b')]), true);
        slow.resolve(json({ revision: 2 }));

        assert.equal(await cac, true);
        assert.deepEqual(requests.slice(2).map(({ body }) => body.revision), [1, 8]);
    });
});

describe('échecs d\'enregistrement', () => {
    test('serveur injoignable : signalé, puis nouvel essai à la modification suivante', async () => {
        const { store, requests, errors } = createStore(json({ revision: 1, drawings: [] }), new TypeError('réseau'), json({ revision: 2 }));
        await store.load(CAC);

        assert.equal(await store.save(CAC, [line('a')]), false);
        assert.equal(errors.length, 1);
        assert.match(errors[0].message, /injoignable/);
        assert.equal(errors[0].symbol, CAC);

        assert.equal(await store.save(CAC, [line('a'), line('b')]), true);
        assert.deepEqual(requests[2].body, { revision: 1, drawings: [line('a'), line('b')] });
        assert.equal(errors.length, 1);
    });

    test('un échec suivi d\'une liste plus récente n\'est pas signalé si elle passe', async () => {
        const first = deferred();
        const { store, errors } = createStore(json({ revision: 1, drawings: [] }), first.promise, json({ revision: 2 }));
        await store.load(CAC);

        const saves = [store.save(CAC, [line('a')]), store.save(CAC, [line('b')])];
        first.resolve(errorPage(500));

        assert.deepEqual(await Promise.all(saves), [true, true]);
        assert.deepEqual(errors, []);
    });

    test('conflit : signalé, et plus aucun envoi pour cet actif', async () => {
        const first = deferred();
        const { store, requests, errors } = createStore(json({ revision: 1, drawings: [] }), first.promise);
        await store.load(CAC);

        // La seconde liste attend pendant l'envoi : elle ne doit pas partir après le refus
        const saves = [store.save(CAC, [line('a')]), store.save(CAC, [line('b')])];
        first.resolve(json({ error: 'Modifiés ailleurs.' }, 409));
        assert.deepEqual(await Promise.all(saves), [false, false]);

        assert.equal(await store.save(CAC, [line('c')]), false);
        assert.equal(requests.length, 2);
        assert.deepEqual(errors.map(({ message }) => message), ['Modifiés ailleurs.', 'Modifiés ailleurs.']);
    });

    test('session expirée ou tracé refusé : le motif est donné', async () => {
        const { store, errors } = createStore(json({ revision: 1, drawings: [] }), loginPage(), json({ error: 'Le tracé n° 1 est invalide.' }, 422));
        await store.load(CAC);

        assert.equal(await store.save(CAC, [line('a')]), false);
        assert.equal(await store.save(CAC, [line('a')]), false);
        assert.match(errors[0].message, /session a expiré/);
        assert.equal(errors[1].message, 'Tracés non enregistrés : Le tracé n° 1 est invalide.');
    });

    test('sans lecture réussie, rien n\'est envoyé : les tracés du serveur seraient écrasés', async () => {
        const { store, requests, errors } = createStore(new TypeError('réseau'));
        await assert.rejects(store.load(CAC));

        assert.equal(await store.save(CAC, [line('a')]), false);
        assert.equal(requests.length, 1);
        assert.match(errors[0].message, /Rechargez la page/);
    });
});
