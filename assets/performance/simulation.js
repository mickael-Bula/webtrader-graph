/**
 * Simulations de la stratégie sur la page Performance : mise en forme des données reçues de /performance/simulation pour
 * le graphique, la légende et le tableau. Sans accès au document ni à la bibliothèque du graphique, pour être testé avec
 * node --test.
 *
 * Une simulation contient ses dates une seule fois, puis les valeurs de chaque courbe dans le même ordre ; la courbe de
 * la stratégie est vide si sa simulation a échoué.
 */

/**
 * Courbes du graphique, dans l'ordre de la légende. Couleurs validées ensemble sur le fond des panneaux (#131722) :
 * contraste, séparation pour les daltonismes, toutes paires comprises.
 */
export const SERIES = [
    { key: 'strategy', label: 'Stratégie', color: '#2962FF', toggleable: false },
    { key: 'cac', label: 'CAC 40', color: '#E76624', toggleable: true },
    { key: 'lvc', label: 'LVC conservé', color: '#AB47BC', toggleable: true },
];

/**
 * Points d'une courbe pour le graphique ; vide si la courbe l'est.
 *
 * @param {string[]} dates  Dates AAAA-MM-JJ
 * @param {number[]} values Valeurs, dans l'ordre des dates
 * @returns {{ time: string, value: number }[]}
 */
export function toSeries(dates, values) {
    if (values.length === 0) {
        return [];
    }
    if (values.length !== dates.length) {
        throw new Error(`La courbe a ${values.length} valeurs pour ${dates.length} dates.`);
    }

    return dates.map((time, index) => ({ time, value: values[index] }));
}

/**
 * Date AAAA-MM-JJ d'un temps du graphique : la bibliothèque peut le rendre sous forme de texte, de jour ({ year, month,
 * day }) ou d'horodatage en secondes.
 *
 * @returns {string|null}
 */
export function timeKey(time) {
    if (typeof time === 'string') {
        return time;
    }
    if (typeof time === 'number') {
        return new Date(time * 1000).toISOString().slice(0, 10);
    }
    if (time && typeof time === 'object' && 'year' in time) {
        return `${time.year}-${String(time.month).padStart(2, '0')}-${String(time.day).padStart(2, '0')}`;
    }

    return null;
}

/**
 * Lignes de la légende à une date : valeur de chaque courbe et variation depuis le départ. Sans date connue, la dernière.
 *
 * @returns {{ key: string, label: string, color: string, toggleable: boolean, value: number|null, change: number|null }[]}
 */
export function legendAt(simulation, time) {
    const { dates } = simulation;
    const found = dates.indexOf(timeKey(time));
    const index = found === -1 ? dates.length - 1 : found;

    return SERIES.map((series) => {
        const values = simulation.series[series.key];
        const value = values.length === 0 || index < 0 ? null : values[index];

        return { ...series, value, change: value === null ? null : changeFromStart(value, values[0]) };
    });
}

/**
 * Variation (%) d'une valeur depuis la valeur de départ.
 */
export function changeFromStart(value, initial) {
    return (value / initial - 1) * 100;
}

/**
 * Lignes du tableau de synthèse, une par départ. L'écart avec le CAC est en points de pourcentage.
 */
export function summaryRows(simulations) {
    return simulations.map((simulation) => {
        const { strategy, cac, lvc } = simulation.summary;

        return {
            year: simulation.year,
            error: simulation.error,
            strategy,
            cac,
            lvc,
            gapPoints: strategy === null ? null : strategy.totalReturnPercent - cac.totalReturnPercent,
            activity: simulation.activity,
        };
    });
}

/**
 * Départ affiché à l'ouverture : le plus ancien, la plus longue période.
 *
 * @returns {number|null}
 */
export function defaultYear(simulations) {
    return simulations.length === 0 ? null : simulations[0].year;
}

/**
 * Réglages de la simulation, en une phrase.
 */
export function describeParameters(parameters) {
    return [
        `${formatEuros(parameters.initialCapital)} au départ`,
        `LVC (levier x${formatNumber(parameters.leverage, 1)})`,
        `lignes de ${formatNumber(parameters.positionSizePercent, 1)} % du portefeuille`,
        `palier ${parameters.spread} %`,
        `${parameters.linesPerCycle} lignes par cycle`,
        `cible ${formatSigned(parameters.sellTargetPercent, ' %', 1)}`,
        `CORE ${formatNumber(parameters.coreTargetPercent, 1)} %`,
        'frais du courtier compris',
    ].join(', ');
}

/** « 12 345 € », ou avec des centimes : « 12,90 € » */
export function formatEuros(value, decimals = 0) {
    return `${value.toLocaleString('fr-FR', { minimumFractionDigits: decimals, maximumFractionDigits: decimals })} €`;
}

/** « +12,3 % », « -4,0 % » ; un tiret si la valeur manque */
export function formatPercent(value) {
    return value === null || value === undefined ? '—' : formatSigned(value, ' %', 1, 1);
}

/** « +12,3 pts » ; un tiret si la valeur manque */
export function formatPoints(value) {
    return value === null || value === undefined ? '—' : formatSigned(value, ' pts', 1, 1);
}

/**
 * Signe + devant une valeur positive ; zéro n'en a pas.
 */
function formatSigned(value, unit, maximumDecimals, minimumDecimals = 0) {
    // Un arrondi à zéro ne doit pas afficher « -0,0 »
    const rounded = Number(value.toFixed(maximumDecimals)) || 0;
    const sign = rounded > 0 ? '+' : '';

    return `${sign}${rounded.toLocaleString('fr-FR', { minimumFractionDigits: minimumDecimals, maximumFractionDigits: maximumDecimals })}${unit}`;
}

function formatNumber(value, maximumDecimals) {
    return value.toLocaleString('fr-FR', { maximumFractionDigits: maximumDecimals });
}
