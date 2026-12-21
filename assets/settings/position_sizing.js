/**
 * Taille d'une ligne sur la page Configuration : part du portefeuille qu'elle représente et avertissement au-delà du seuil
 * conseillé. Sans accès au document, pour être testé avec node --test.
 */

/** Part du portefeuille (%) au-delà de laquelle une ligne est déconseillée, sans être refusée */
export const DISCOURAGED_LINE_SHARE = 10;

/**
 * Part du portefeuille (%) que représente une ligne ; null si la saisie ne permet pas de la calculer.
 *
 * @param {{ sizing: string|null, capital: number|null, positionSize: number|null, percent: number|null }} input
 *        sizing vaut 'fixed' (montant en euros) ou 'percent'
 */
export function lineShare({ sizing, capital, positionSize, percent }) {
    if (sizing === 'percent') {
        return isPositive(percent) ? percent : null;
    }
    if (sizing === 'fixed') {
        return isPositive(positionSize) && isPositive(capital) ? (positionSize / capital) * 100 : null;
    }

    return null;
}

/**
 * Avertissement à afficher pour une ligne de cette part du portefeuille ; null si elle reste dans le seuil conseillé.
 */
export function sizingWarning(share) {
    if (share === null || share <= DISCOURAGED_LINE_SHARE) {
        return null;
    }

    return `Une ligne de ${formatPercent(share)} du portefeuille est déconseillée : au-delà de ${DISCOURAGED_LINE_SHARE} %, quelques achats suffisent à épuiser la trésorerie lors d'un krach.`;
}

/**
 * Nombre saisi dans un champ ; null s'il est vide ou invalide. Accepte la virgule décimale.
 */
export function parseNumber(text) {
    const normalized = String(text ?? '').replace(/\s/g, '').replace(',', '.');

    return /^\d+(\.\d*)?$|^\.\d+$/.test(normalized) ? Number(normalized) : null;
}

function isPositive(value) {
    return typeof value === 'number' && Number.isFinite(value) && value > 0;
}

/** « 12,5 % » : une décimale au plus */
function formatPercent(value) {
    return `${value.toLocaleString('fr-FR', { maximumFractionDigits: 1 })} %`;
}
