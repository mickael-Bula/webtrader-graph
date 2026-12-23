// Tracés de l'utilisateur sur le graphique (supports et résistances, puis lignes de tendance),
// conservés dans le navigateur, une liste par actif. Aucun accès à la page ni au graphique :
// le stockage est passé en paramètre (localStorage dans le navigateur, un faux dans les tests).

// Préfixe des clés de stockage, suivi du symbole de l'actif
const STORAGE_PREFIX = 'webtrader.drawings.';

// Préfixe des copies gardées dans le navigateur une fois les tracés repris en base
const ARCHIVE_PREFIX = 'webtrader.imported-drawings.';

// Version du format enregistré, pour pouvoir le faire évoluer (ou le reprendre en base) sans perdre les tracés
const FORMAT_VERSION = 1;

// Distance maximale, en pixels, entre un clic et la ligne qu'il désigne
export const HIT_TOLERANCE_PX = 6;

// Date d'une séance, au format des bougies
const DATE_PATTERN = /^\d{4}-\d{2}-\d{2}$/;

// Option enregistrée sur une ligne de tendance prolongée, pour chaque côté (absente : pas de prolongement)
const EXTENSION_KEYS = { left: 'extendLeft', right: 'extendRight' };

// Couleur d'un tracé qui n'en a pas choisi : gris clair, celle des premiers tracés
export const DEFAULT_DRAWING_COLOR = '#B2B5BE';

// Couleurs proposées. Elles évitent celles qui ont déjà un sens sur le graphique : bleu des niveaux de la stratégie,
// ambre du PRU, cyan et rose des SMA, violets des bandes de Bollinger et du RSI, vert et rouge des bougies.
export const DRAWING_COLORS = [
    { value: DEFAULT_DRAWING_COLOR, name: 'Gris clair' },
    { value: '#FFFFFF', name: 'Blanc' },
    { value: '#FF5252', name: 'Rouge' },
    { value: '#FF6E40', name: 'Orange' },
    { value: '#FFEB3B', name: 'Jaune' },
    { value: '#69F0AE', name: 'Vert' },
    { value: '#E040FB', name: 'Violet' },
    { value: '#FF80AB', name: 'Rose' },
];

// Épaisseurs proposées, en pixels : la plage des lignes de prix de lightweight-charts. Au-delà, une ligne masquerait
// les bougies. Une ligne qui n'en a pas choisi fait 1 px, comme les premiers tracés.
export const DRAWING_WIDTHS = [1, 2, 3, 4];
export const DEFAULT_DRAWING_WIDTH = 1;

// Couleur enregistrée : code hexadécimal à six chiffres. Le format seul est contrôlé, pas l'appartenance à la
// palette : la changer plus tard ne fait perdre aucune couleur.
const COLOR_PATTERN = /^#[0-9A-F]{6}$/i;

/**
 * Clé de stockage des tracés d'un actif
 */
export function storageKey(symbol) {
    return STORAGE_PREFIX + symbol;
}

/**
 * Clé de la copie des tracés d'un actif, une fois repris en base
 */
export function archiveKey(symbol) {
    return ARCHIVE_PREFIX + symbol;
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
    const index = anchorIndex(candles, date);

    return index === -1 ? null : candles[index].time;
}

/**
 * Date de la bougie située bars bougies après la bougie qui contient date (avant si bars est négatif),
 * ou null hors de l'historique. Sans décalage, la date d'origine est gardée telle quelle : un point tracé en 1J
 * et déplacé seulement en prix en 1S ne perd pas son jour.
 */
export function offsetAnchorTime(candles, date, bars) {
    if (bars === 0) return date;

    const index = anchorIndex(candles, date);
    const target = index + bars;

    return index === -1 || target < 0 || target >= candles.length ? null : candles[target].time;
}

/**
 * Indice de la dernière bougie datée de ce jour ou avant, -1 avant la première bougie
 */
function anchorIndex(candles, date) {
    let low = 0;
    let high = candles.length - 1;
    let found = -1;

    // Recherche dichotomique : l'historique compte plusieurs milliers de séances
    while (low <= high) {
        const middle = (low + high) >> 1;
        if (candles[middle].time <= date) {
            found = middle;
            low = middle + 1;
        } else {
            high = middle - 1;
        }
    }

    return found;
}

/**
 * Partie d'un tracé saisie à la souris : 'start' ou 'end' sur une poignée de ligne de tendance (la plus proche,
 * à moins de tolerance pixels), sinon 'line' (toute la ligne). pointToScreen comme pour findDrawingAt.
 */
export function pickDrawingPart(drawing, click, pointToScreen, tolerance = HIT_TOLERANCE_PX) {
    if (drawing.type !== 'trend') return 'line';

    let part = 'line';
    let closestDistance = tolerance;
    drawing.points.forEach((point, index) => {
        const position = pointToScreen(point);
        if (position === null) return;

        const distance = Math.hypot(position.x - click.x, position.y - click.y);
        if (distance <= closestDistance) {
            part = index === 0 ? 'start' : 'end';
            closestDistance = distance;
        }
    });

    return part;
}

/**
 * Déplacement de la souris depuis l'appui, en nombre de bougies et en écart de prix, pour moveDrawing.
 * start et pointer : { logical, price } (logical : indice de bougie, fractionnaire). Avec verticalOnly
 * (Maj enfoncée), le tracé ne bouge qu'en prix et garde ses dates : un canal reste exactement parallèle en 1S et 1M.
 */
export function dragDelta(start, pointer, verticalOnly) {
    return {
        bars: verticalOnly ? 0 : Math.round(pointer.logical - start.logical),
        price: pointer.price - start.price,
    };
}

/**
 * Tracé déplacé de bars bougies et d'un écart de prix (price) depuis sa position d'origine, ou null si le
 * déplacement est impossible (point hors de l'historique, prix nul ou négatif, deux points le même jour).
 * part : 'line' déplace tout le tracé, 'start' ou 'end' un seul point d'une ligne de tendance.
 * Les prix sont arrondis à decimals ; les points restent dans l'ordre chronologique.
 */
export function moveDrawing(drawing, part, { bars, price }, candles, decimals) {
    const round = (value) => Number(value.toFixed(decimals));

    if (drawing.type === 'horizontal') {
        const moved = { ...drawing, price: round(drawing.price + price) };

        return isValidDrawing(moved) ? moved : null;
    }

    const movedIndexes = { line: [0, 1], start: [0], end: [1] }[part];
    const points = drawing.points.map((point, index) => {
        if (!movedIndexes.includes(index)) return point;

        const time = offsetAnchorTime(candles, point.time, bars);

        return time === null ? null : { time, price: round(point.price + price) };
    });
    if (points.includes(null)) return null;

    const moved = { ...drawing, points: points[0].time <= points[1].time ? points : [points[1], points[0]] };

    return isValidDrawing(moved) ? moved : null;
}

/**
 * Distance, en pixels, d'un point { x, y } au segment [a, b]. Avec extendStart (ou extendEnd), le segment est
 * prolongé sans fin au-delà de a (ou de b) : on mesure alors la distance à une demi-droite, ou à la droite entière.
 */
export function distanceToSegment(point, a, b, { extendStart = false, extendEnd = false } = {}) {
    const dx = b.x - a.x;
    const dy = b.y - a.y;
    const lengthSquared = dx * dx + dy * dy;
    // Projection du point sur la droite (a en 0, b en 1), bornée aux extrémités qui ne sont pas prolongées
    const projection = lengthSquared === 0 ? 0 : ((point.x - a.x) * dx + (point.y - a.y) * dy) / lengthSquared;
    const t = Math.min(extendEnd ? Infinity : 1, Math.max(extendStart ? -Infinity : 0, projection));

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

    if (start === null || end === null) return null;

    // Les points sont dans l'ordre chronologique : le premier est à gauche. Une ligne verticale (deux points sur la
    // même bougie en 1S ou 1M) n'est pas prolongée à l'écran : le clic l'ignore aussi.
    const extensible = start.x !== end.x;

    return distanceToSegment(click, start, end, {
        extendStart: extensible && isExtended(drawing, 'left'),
        extendEnd: extensible && isExtended(drawing, 'right'),
    });
}

/**
 * Extrémités à l'écran d'un segment [start, end] (start à gauche) prolongé jusqu'au bord du panneau, à gauche
 * (x = 0) et/ou à droite (x = width), en suivant sa pente. Une extrémité déjà hors du panneau de ce côté est gardée
 * (la prolonger jusqu'au bord raccourcirait la ligne). Une ligne verticale n'a pas de prolongement : elle est
 * renvoyée telle quelle.
 */
export function extendSegment(start, end, { left = false, right = false }, width) {
    if (start.x === end.x) return [start, end];

    const slope = (end.y - start.y) / (end.x - start.x);
    const atX = (x) => ({ x, y: start.y + (x - start.x) * slope });

    return [
        left && start.x > 0 ? atX(0) : start,
        right && end.x < width ? atX(width) : end,
    ];
}

/**
 * Indique si une ligne de tendance est prolongée du côté donné ('left' ou 'right') jusqu'au bord du graphique
 */
export function isExtended(drawing, side) {
    return drawing.type === 'trend' && drawing[EXTENSION_KEYS[side]] === true;
}

/**
 * Ligne de tendance dont le prolongement du côté donné ('left' ou 'right') est activé ou retiré, ou null pour un
 * autre tracé (un support ou une résistance traverse déjà tout le graphique). Une ligne non prolongée n'enregistre
 * pas l'option : les tracés d'avant le prolongement gardent le même format.
 */
export function toggleExtension(drawing, side) {
    const key = EXTENSION_KEYS[side];
    if (drawing.type !== 'trend' || key === undefined) return null;

    const { [key]: current, ...rest } = drawing;

    return current === true ? rest : { ...rest, [key]: true };
}

/**
 * Couleur d'un tracé : celle qui a été choisie, sinon le gris clair d'origine
 */
export function drawingColor(drawing) {
    return drawing.color ?? DEFAULT_DRAWING_COLOR;
}

/**
 * Tracé dans la couleur donnée (#RRGGBB, enregistrée en majuscules), ou null si le code n'est pas une couleur.
 * La couleur par défaut n'est pas enregistrée : les tracés d'avant le choix de la couleur gardent le même format.
 */
export function setDrawingColor(drawing, color) {
    if (typeof color !== 'string' || !COLOR_PATTERN.test(color)) return null;

    const rest = { ...drawing };
    delete rest.color;
    const normalized = color.toUpperCase();

    return normalized === DEFAULT_DRAWING_COLOR ? rest : { ...rest, color: normalized };
}

/**
 * Épaisseur d'un tracé, en pixels : celle qui a été choisie, sinon 1 px
 */
export function drawingWidth(drawing) {
    return drawing.width ?? DEFAULT_DRAWING_WIDTH;
}

/**
 * Tracé dans l'épaisseur donnée (une de DRAWING_WIDTHS), ou null pour une autre valeur.
 * L'épaisseur par défaut n'est pas enregistrée : les tracés d'avant ce choix gardent le même format.
 */
export function setDrawingWidth(drawing, width) {
    if (!DRAWING_WIDTHS.includes(width)) return null;

    const rest = { ...drawing };
    delete rest.width;

    return width === DEFAULT_DRAWING_WIDTH ? rest : { ...rest, width };
}

/**
 * Copie d'un tracé décalée en prix (priceOffset, négatif vers le bas), avec un nouvel identifiant, ou null si un prix
 * devient nul ou négatif. Une ligne de tendance garde ses dates : la copie lui est parallèle (canal).
 */
export function duplicateDrawing(drawing, priceOffset, decimals) {
    // Sans décalage dans le temps, les bougies ne servent pas : la liste peut être vide
    const moved = moveDrawing(drawing, 'line', { bars: 0, price: priceOffset }, [], decimals);

    return moved === null ? null : { ...moved, id: generateId() };
}

/**
 * Vérifie qu'un tracé lu dans le stockage est exploitable
 */
export function isValidDrawing(drawing) {
    if (drawing === null || typeof drawing !== 'object' || typeof drawing.id !== 'string' || drawing.id === '') {
        return false;
    }

    if (drawing.color !== undefined && (typeof drawing.color !== 'string' || !COLOR_PATTERN.test(drawing.color))) {
        return false;
    }
    if (drawing.width !== undefined && !DRAWING_WIDTHS.includes(drawing.width)) return false;

    if (drawing.type === 'horizontal') return isPositiveNumber(drawing.price);

    return drawing.type === 'trend'
        && Array.isArray(drawing.points)
        && drawing.points.length === 2
        && drawing.points.every(isValidPoint)
        && drawing.points[0].time < drawing.points[1].time
        && Object.values(EXTENSION_KEYS).every((key) => drawing[key] === undefined || typeof drawing[key] === 'boolean');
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

/**
 * Met de côté les tracés d'un actif une fois repris en base : leur clé est renommée, pour qu'ils ne soient plus lus
 * (loadDrawings) sans être perdus. Le contenu est gardé tel quel, tracés invalides compris.
 * Renvoie false s'il n'y a rien à mettre de côté, ou si le navigateur refuse l'écriture : l'original reste alors en place.
 */
export function archiveDrawings(storage, symbol) {
    try {
        const content = storage.getItem(storageKey(symbol));
        if (content === null) return false;

        // La copie d'abord : si elle échoue, l'original n'est pas retiré
        storage.setItem(archiveKey(symbol), content);
        storage.removeItem(storageKey(symbol));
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
