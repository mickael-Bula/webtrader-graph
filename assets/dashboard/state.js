/**
 * Configuration des actifs affichés dans le dashboard
 */
export const ASSETS_CONFIG = {
    '^FCHI': {
        symbol: '^FCHI',
        name: 'CAC 40',
        currency: 'PTS',
        currencySymbol: '',
        decimals: 2
    },
    'LVC.PA': {
        symbol: 'LVC.PA',
        name: 'Amundi CAC 40 x2',
        currency: 'EUR',
        currencySymbol: '€',
        decimals: 2
    }
};

/**
 * Lignes du portefeuille : vide en attendant le moteur de la stratégie
 */
export const PORTFOLIO_POSITIONS = [];

// État global de l'application
export const state = {};

/**
 * Remet l'application dans son état initial
 */
export function resetState() {
    Object.assign(state, {
        currentSymbol: '^FCHI',
        timeframe: '1D', // '1D', '1W', '1M'
        indicators: {
            sma20: true,
            sma50: true,
            bb: false
        },
        dailyCandles: {}, // Historique quotidien de chaque actif
        marketData: {}, // Bougies et indicateurs de chaque actif, dans l'unité de temps sélectionnée
        latestQuotes: {} // Dernier cours et variation de chaque actif
    });
}
