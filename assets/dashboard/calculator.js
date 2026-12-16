// Calculs de la calculatrice d'écarts, sans accès à la page.
// Chaque fonction renvoie null quand une valeur manque ou n'a pas de sens ; rien n'est arrondi.

/**
 * Lit un nombre saisi à la main : virgule ou point, espaces de milliers, signe moins typographique
 */
export function parseNumber(text) {
    const normalized = String(text).replace(/\s/g, '').replace(',', '.').replace('−', '-');

    return /^[+-]?(\d+(\.\d*)?|\.\d+)$/.test(normalized) ? Number(normalized) : null;
}

/**
 * Écart en pourcentage de l'entrée à la sortie, rapporté à l'entrée
 */
export function gapPercent(entry, exit) {
    if (!isPositive(entry) || !isPositive(exit)) return null;

    return ((exit - entry) / entry) * 100;
}

/**
 * Sens inverse : niveau atteint depuis l'entrée après un écart en pourcentage
 */
export function targetLevel(entry, percent) {
    if (!isPositive(entry) || percent === null) return null;

    const level = entry * (1 + percent / 100);

    return isPositive(level) ? level : null;
}

/**
 * Écart du véhicule à levier. Approximation : le levier réel s'applique jour par jour
 */
export function leveragedPercent(percent, leverage) {
    if (percent === null || !isPositive(leverage)) return null;

    return percent * leverage;
}

/**
 * Cours visé sur le véhicule à levier pour un écart du sous-jacent
 */
export function leveragedPrice(price, percent, leverage) {
    return targetLevel(price, leveragedPercent(percent, leverage));
}

function isPositive(value) {
    return value !== null && value > 0;
}
