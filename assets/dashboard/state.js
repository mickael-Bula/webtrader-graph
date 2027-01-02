/**
 * Configuration des actifs affichés dans le dashboard, dans l'ordre de la watchlist.
 * Le sélecteur de l'en-tête (templates/home/_header.html.twig) doit proposer les mêmes actifs.
 */
export const ASSETS_CONFIG = {
    '^FCHI': {
        symbol: '^FCHI',
        name: 'CAC 40',
        currency: 'PTS',
        currencySymbol: '',
        decimals: 2,
        macdScaleDecimals: 1 // Le MACD du CAC est de l'ordre de la centaine
    },
    'LVC.PA': {
        symbol: 'LVC.PA',
        name: 'Amundi CAC 40 x2',
        currency: 'EUR',
        currencySymbol: '€',
        decimals: 2,
        macdScaleDecimals: 2 // Le MACD du LVC est de l'ordre du dixième
    },
    '^GDAXI': {
        symbol: '^GDAXI',
        name: 'DAX',
        currency: 'PTS',
        currencySymbol: '',
        decimals: 2,
        macdScaleDecimals: 1 // Le MACD du DAX est de l'ordre de la centaine
    },
    'GC=F': {
        symbol: 'GC=F',
        name: 'Or',
        currency: 'USD',
        currencySymbol: '$',
        decimals: 2,
        isConvertible: true, // Peut être affiché en euros (voir currency.js)
        macdScaleDecimals: 1 // Le MACD de l'or est de l'ordre de la dizaine
    },
    'BZ=F': {
        symbol: 'BZ=F',
        name: 'Pétrole Brent',
        currency: 'USD',
        currencySymbol: '$',
        decimals: 2,
        isConvertible: true, // Peut être affiché en euros (voir currency.js)
        macdScaleDecimals: 2 // Le MACD du Brent est de l'ordre de l'unité
    },
    'EURUSD=X': {
        symbol: 'EURUSD=X',
        name: 'EUR/USD',
        currency: 'USD',
        currencySymbol: '$',
        decimals: 4,
        macdScaleDecimals: 4 // Le MACD de l'EUR/USD est de l'ordre du millième
    }
};

/**
 * Indicateurs actifs au chargement : seule source de vérité.
 * Le menu Indicateurs (cases et compteur) est synchronisé sur ces valeurs au démarrage du dashboard.
 */
export const DEFAULT_INDICATORS = Object.freeze({
    sma20: true,
    sma50: true,
    bb: false,
    rsi: true,
    macd: false
});

/**
 * Nombre d'indicateurs actifs, affiché dans le badge du menu Indicateurs
 */
export function countActiveIndicators(indicators) {
    return Object.values(indicators).filter(Boolean).length;
}

// Nombre de bougies affichées par défaut, soit 15 ans en vue mensuelle : l'historique complet serait illisible
const VISIBLE_CANDLES = 180;

// Espace vide à droite, en nombre de bougies : sépare les derniers cours des étiquettes des niveaux
const RIGHT_MARGIN = 5;

/**
 * Plage affichée par défaut : les dernières bougies, ou toutes s'il y en a moins, suivies d'un espace vide
 *
 * @param {number} count Nombre de bougies de l'actif
 */
export function visibleRange(count) {
    return { from: Math.max(0, count - VISIBLE_CANDLES), to: count + RIGHT_MARGIN };
}

// État global de l'application
export const state = {};

/**
 * Remet l'application dans son état initial
 */
export function resetState() {
    Object.assign(state, {
        currentSymbol: '^FCHI',
        timeframe: '1D', // '1D', '1W', '1M'
        displayCurrency: 'USD', // Devise des actifs convertibles : 'USD' ou 'EUR'
        indicators: { ...DEFAULT_INDICATORS },
        strategyLevels: 'pending', // 'hidden', 'pending' (ordres en attente), 'held' (positions en cours)
        levels: {}, // Niveaux de la stratégie, par mode puis par symbole
        drawings: {}, // Tracés de l'utilisateur (supports et résistances, lignes de tendance), par symbole
        selectedDrawingId: null, // Tracé sélectionné sur l'actif affiché, ou null
        dailyCandles: {}, // Historique quotidien de chaque actif
        marketData: {}, // Bougies et indicateurs de chaque actif, dans l'unité de temps sélectionnée
        latestQuotes: {} // Dernier cours et variation de chaque actif
    });
}
