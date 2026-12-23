// Tracés de l'utilisateur conservés en base : lecture et enregistrement par /api/drawings/{symbole}.
// Aucun accès à la page ni au graphique : l'envoi (fetch) et l'affichage des erreurs sont passés en paramètre.
//
// Chaque actif a une révision, donnée par le serveur et renvoyée avec chaque enregistrement. Si les tracés ont changé
// ailleurs (autre poste, autre onglet), le serveur refuse l'envoi (409) au lieu de les écraser.
import { isValidDrawing } from './drawings.js';

const SESSION_EXPIRED = 'Votre session a expiré : rechargez la page pour vous reconnecter.';
const UNREACHABLE = 'le serveur est injoignable. Nouvel essai à la prochaine modification.';

/**
 * @param {object} options
 * @param {string} options.urlTemplate Adresse des tracés, où SYMBOL est à remplacer par le symbole de l'actif
 * @param {string} options.token Jeton CSRF
 * @param {(message: string, symbol: string) => void} options.onError Affiche un échec d'enregistrement
 * @param {typeof fetch} [options.fetch]
 */
export function createDrawingsStore({ urlTemplate, token, onError, fetch = (...args) => globalThis.fetch(...args) }) {
    // Par actif : révision connue (null tant que la lecture n'a pas réussi), dernière liste à envoyer, envoi en cours,
    // et conflit rencontré (plus aucun envoi jusqu'au rechargement de la page)
    const assets = new Map();

    const assetOf = (symbol) => {
        if (!assets.has(symbol)) assets.set(symbol, { revision: null, pending: null, sending: null, conflict: null });

        return assets.get(symbol);
    };
    const urlOf = (symbol) => urlTemplate.replace('SYMBOL', () => encodeURIComponent(symbol));

    /**
     * Lit les tracés d'un actif ; les tracés invalides sont écartés sans bloquer les autres.
     * isSaved est faux si rien n'a jamais été enregistré, à distinguer d'une liste vidée par l'utilisateur.
     *
     * @returns {Promise<{ drawings: object[], isSaved: boolean }>}
     * @throws {Error} si la lecture échoue : les enregistrements de l'actif sont alors refusés, car ils
     *                 remplaceraient des tracés que l'utilisateur ne voit pas
     */
    async function load(symbol, signal) {
        const response = await fetch(urlOf(symbol), { signal, headers: { Accept: 'application/json' } });
        if (response.redirected) throw new Error(SESSION_EXPIRED);
        if (!response.ok) throw new Error(await errorOf(response));

        const { revision, drawings } = await response.json();
        if (!Number.isInteger(revision) || !Array.isArray(drawings)) throw new Error('la réponse du serveur est illisible.');
        assetOf(symbol).revision = revision;

        return { drawings: drawings.filter(isValidDrawing), isSaved: revision > 0 };
    }

    /**
     * Enregistre la liste complète des tracés d'un actif. Les envois se suivent, pour garder la bonne révision : pendant
     * un envoi, seule la dernière liste est retenue pour le suivant.
     *
     * @returns {Promise<boolean>} Vrai si la dernière liste demandée est enregistrée
     */
    function save(symbol, drawings) {
        const asset = assetOf(symbol);
        if (asset.revision === null) {
            onError('Tracés non enregistrés : ceux du serveur n\'ont pas pu être lus. Rechargez la page.', symbol);

            return Promise.resolve(false);
        }
        if (asset.conflict !== null) {
            onError(asset.conflict, symbol);

            return Promise.resolve(false);
        }

        asset.pending = drawings;
        asset.sending ??= sendPending(symbol, asset).finally(() => {
            asset.sending = null;
        });

        return asset.sending;
    }

    /**
     * Envoie la dernière liste demandée, puis recommence si une autre est arrivée entre-temps
     */
    async function sendPending(symbol, asset) {
        let isSaved = false;
        while (asset.pending !== null) {
            const drawings = asset.pending;
            asset.pending = null;

            const error = await send(symbol, asset, drawings);
            isSaved = error === null;
            // Une liste plus récente attend : son envoi remplace celui-ci, inutile de signaler l'échec
            if (error !== null && (asset.pending === null || asset.conflict !== null)) {
                asset.pending = null;
                onError(error, symbol);
            }
        }

        return isSaved;
    }

    /**
     * @returns {Promise<string|null>} Message d'erreur, ou null si la liste est enregistrée
     */
    async function send(symbol, asset, drawings) {
        let response;
        try {
            response = await fetch(urlOf(symbol), {
                method: 'PUT',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': token },
                body: JSON.stringify({ revision: asset.revision, drawings }),
            });
            // Le serveur a redirigé vers la page de connexion
            if (response.redirected) return SESSION_EXPIRED;
            if (response.ok) {
                asset.revision = (await response.json()).revision;

                return null;
            }
        } catch {
            return `Tracés non enregistrés : ${UNREACHABLE}`;
        }

        const message = await errorOf(response);
        if (response.status === 409) {
            asset.conflict = message;

            return message;
        }

        return `Tracés non enregistrés : ${message}`;
    }

    return { load, save };
}

/**
 * Message d'erreur du serveur, ou son code si la réponse n'est pas celle attendue (page d'erreur)
 */
async function errorOf(response) {
    try {
        const { error } = await response.json();
        if (typeof error === 'string' && error !== '') return error;
    } catch {
        // Réponse sans JSON : le code suffit
    }

    return `erreur ${response.status}.`;
}
