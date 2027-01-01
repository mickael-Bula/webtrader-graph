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

// État global de l'application
export const state = {};

/**
 * Remet l'application dans son état initial
 */
export function resetState() {
    Object.assign(state, {
        currentSymbol: '^FCHI',
        timeframe: '1D', // '1D', '1W', '1M'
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
