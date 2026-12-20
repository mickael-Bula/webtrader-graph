// Tracés de l'utilisateur sur le graphique (supports et résistances, puis lignes de tendance),
// conservés dans le navigateur, une liste par actif. Aucun accès à la page ni au graphique :
// le stockage est passé en paramètre (localStorage dans le navigateur, un faux dans les tests).

// Préfixe des clés de stockage, suivi du symbole de l'actif
const STORAGE_PREFIX = 'webtrader.drawings.';

// Version du format enregistré, pour pouvoir le faire évoluer (ou le reprendre en base) sans perdre les tracés
const FORMAT_VERSION = 1;

/**
 * Clé de stockage des tracés d'un actif
 */
export function storageKey(symbol) {
    return STORAGE_PREFIX + symbol;
}

/**
 * Crée une ligne horizontale (support ou résistance) au prix donné, ou null si le prix n'a pas de sens
 */
export function createHorizontalLine(price) {
    if (!isPositiveNumber(price)) return null;

    return { id: generateId(), type: 'horizontal', price };
}

/**
 * Vérifie qu'un tracé lu dans le stockage est exploitable
 */
export function isValidDrawing(drawing) {
    return drawing !== null
        && typeof drawing === 'object'
        && typeof drawing.id === 'string'
        && drawing.id !== ''
        && drawing.type === 'horizontal'
        && isPositiveNumber(drawing.price);
}

/**
 * Lit les tracés d'un actif. Un stockage vide, illisible ou d'un autre format donne une liste vide ;
 * les tracés invalides sont écartés sans bloquer les autres.
 */
export function loadDrawings(storage, symbol) {
    let content;
    try {
        content = JSON.parse(storage.getItem(storageKey(symbol)));
    } catch {
        return [];
    }

    if (content?.version !== FORMAT_VERSION || !Array.isArray(content.drawings)) return [];

    return content.drawings.filter(isValidDrawing);
}

/**
 * Enregistre les tracés d'un actif. Renvoie false si le navigateur refuse l'écriture
 * (stockage plein ou désactivé) : les tracés restent alors affichés jusqu'au rechargement.
 */
export function saveDrawings(storage, symbol, drawings) {
    try {
        storage.setItem(storageKey(symbol), JSON.stringify({ version: FORMAT_VERSION, drawings }));
    } catch {
        return false;
    }

    return true;
}

function isPositiveNumber(value) {
    return typeof value === 'number' && Number.isFinite(value) && value > 0;
}

/**
 * Identifiant unique d'un tracé. crypto.randomUUID n'existe que sur une page sécurisée (https ou localhost) :
 * le repli suffit à distinguer les tracés d'un même actif.
 */
function generateId() {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID();
    }

    return `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`;
}
