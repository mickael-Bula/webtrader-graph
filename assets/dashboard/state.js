/**
 * Configuration des actifs affichés dans le dashboard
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
    }
};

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
            bb: false,
            rsi: false,
            macd: false
        },
        strategyLevels: 'pending', // 'hidden', 'pending' (ordres en attente), 'held' (positions en cours)
        levels: {}, // Niveaux de la stratégie, par mode puis par symbole
        dailyCandles: {}, // Historique quotidien de chaque actif
        marketData: {}, // Bougies et indicateurs de chaque actif, dans l'unité de temps sélectionnée
        latestQuotes: {} // Dernier cours et variation de chaque actif
    });
}
