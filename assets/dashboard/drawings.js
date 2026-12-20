// Tracés de l'utilisateur sur le graphique (supports et résistances, puis lignes de tendance),
// conservés dans le navigateur, une liste par actif. Aucun accès à la page ni au graphique :
// le stockage est passé en paramètre (localStorage dans le navigateur, un faux dans les tests).

// Préfixe des clés de stockage, suivi du symbole de l'actif
const STORAGE_PREFIX = 'webtrader.drawings.';

// Version du format enregistré, pour pouvoir le faire évoluer (ou le reprendre en base) sans perdre les tracés
const FORMAT_VERSION = 1;

// Distance maximale, en pixels, entre un clic et la ligne qu'il désigne
export const HIT_TOLERANCE_PX = 6;

// Date d'une séance, au format des bougies
const DATE_PATTERN = /^\d{4}-\d{2}-\d{2}$/;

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
 * Crée une ligne de tendance entre deux points { time, price } (time : date de la bougie, AAAA-MM-JJ),
 * rangés dans l'ordre chronologique. Renvoie null si un point est invalide ou si les deux tombent le même jour.
 */
export function createTrendLine(start, end) {
    if (!isValidPoint(start) || !isValidPoint(end) || start.time === end.time) return null;

    const points = start.time < end.time ? [start, end] : [end, start];

    return { id: generateId(), type: 'trend', points: points.map(({ time, price }) => ({ time, price })) };
}

/**
 * Date de la bougie affichée qui contient une date de séance : la dernière bougie datée de ce jour ou avant.
 * En 1S et 1M, chaque bougie porte la date de sa première séance : un point tracé en 1J tombe ainsi sur sa semaine
 * ou son mois. Renvoie null avant la première bougie. candles est trié par date croissante.
 */
export function resolveAnchorTime(candles, date) {
    let low = 0;
    let high = candles.length - 1;
    let found = null;

    // Recherche dichotomique : l'historique compte plusieurs milliers de séances
    while (low <= high) {
        const middle = (low + high) >> 1;
        if (candles[middle].time <= date) {
            found = candles[middle].time;
            low = middle + 1;
        } else {
            high = middle - 1;
        }
    }

    return found;
}

/**
 * Distance, en pixels, d'un point { x, y } au segment [a, b]
 */
export function distanceToSegment(point, a, b) {
    const dx = b.x - a.x;
    const dy = b.y - a.y;
    const lengthSquared = dx * dx + dy * dy;
    // Projection du point sur le segment, bornée à ses extrémités
    const t = lengthSquared === 0
        ? 0
        : Math.max(0, Math.min(1, ((point.x - a.x) * dx + (point.y - a.y) * dy) / lengthSquared));

    return Math.hypot(point.x - (a.x + t * dx), point.y - (a.y + t * dy));
}

/**
 * Liste des tracés sans celui dont l'identifiant est donné (la liste d'origine n'est pas modifiée)
 */
export function removeDrawing(drawings, id) {
    return drawings.filter((drawing) => drawing.id !== id);
}

/**
 * Tracé le plus proche d'un clic { x, y }, à moins de tolerance pixels, ou null. Les conversions vers l'écran
 * viennent du graphique et renvoient null quand elles sont impossibles :
 * - priceToY(price) : ordonnée d'un prix ;
 * - pointToScreen({ time, price }) : position { x, y } d'un point de ligne de tendance.
 */
export function findDrawingAt(drawings, click, { priceToY, pointToScreen }, tolerance = HIT_TOLERANCE_PX) {
    let closest = null;
    let closestDistance = tolerance;

    for (const drawing of drawings) {
        const distance = distanceToDrawing(drawing, click, priceToY, pointToScreen);
        if (distance !== null && distance <= closestDistance) {
            closest = drawing;
            closestDistance = distance;
        }
    }

    return closest;
}

function distanceToDrawing(drawing, click, priceToY, pointToScreen) {
    if (drawing.type === 'horizontal') {
        const lineY = priceToY(drawing.price);

        return lineY === null ? null : Math.abs(lineY - click.y);
    }

    const [start, end] = drawing.points.map(pointToScreen);

    return start === null || end === null ? null : distanceToSegment(click, start, end);
}

/**
 * Vérifie qu'un tracé lu dans le stockage est exploitable
 */
export function isValidDrawing(drawing) {
    if (drawing === null || typeof drawing !== 'object' || typeof drawing.id !== 'string' || drawing.id === '') {
        return false;
    }

    if (drawing.type === 'horizontal') return isPositiveNumber(drawing.price);

    return drawing.type === 'trend'
        && Array.isArray(drawing.points)
        && drawing.points.length === 2
        && drawing.points.every(isValidPoint)
        && drawing.points[0].time < drawing.points[1].time;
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

function isValidPoint(point) {
    return point !== null && typeof point === 'object' && isValidDate(point.time) && isPositiveNumber(point.price);
}

/**
 * Date AAAA-MM-JJ qui existe au calendrier (le 2026-02-30 est refusé)
 */
function isValidDate(value) {
    if (typeof value !== 'string' || !DATE_PATTERN.test(value)) return false;

    const date = new Date(`${value}T00:00:00Z`);

    return !Number.isNaN(date.getTime()) && date.toISOString().slice(0, 10) === value;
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
