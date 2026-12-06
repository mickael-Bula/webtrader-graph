/**
 * Configuration des actifs disponibles dans le terminal
 * Prix cohérents avec le contexte de marché (fin 2026, incluant le split par 200 du LQQ)
 */
export const ASSETS_CONFIG = {
    'LQQ.PA': {
        symbol: 'LQQ.PA',
        name: 'Amundi Nasdaq-100 2x Lev',
        exchange: 'Euronext Paris • PEA',
        currency: 'EUR',
        currencySymbol: '€',
        basePrice: 10.42,
        volatilityAnnual: 0.465, // 46.5% volatilité annuelle typique levier x2
        baseVolume: 185000,
        decimals: 2,
        seed: 101
    },
    'PUST.PA': {
        symbol: 'PUST.PA',
        name: 'Amundi PEA Nasdaq-100',
        exchange: 'Euronext Paris • PEA',
        currency: 'EUR',
        currencySymbol: '€',
        basePrice: 88.65,
        volatilityAnnual: 0.228, // 22.8% volatilité annuelle sans levier
        baseVolume: 64000,
        decimals: 2,
        seed: 202
    },
    '^FCHI': {
        symbol: '^FCHI',
        name: 'CAC 40 Index',
        exchange: 'Euronext • Indice',
        currency: 'PTS',
        currencySymbol: '',
        basePrice: 7642.50,
        volatilityAnnual: 0.165,
        baseVolume: 82500000,
        decimals: 2,
        seed: 303
    },
    'NVDA': {
        symbol: 'NVDA',
        name: 'NVIDIA Corporation',
        exchange: 'NASDAQ • Tech',
        currency: 'USD',
        currencySymbol: '$',
        basePrice: 148.90,
        volatilityAnnual: 0.420,
        baseVolume: 215000000,
        decimals: 2,
        seed: 404
    }
};

/**
 * Positions simulées en portefeuille (PEA)
 */
export const PORTFOLIO_POSITIONS = [
    { symbol: 'LQQ.PA', name: 'Amundi Nasdaq-100 2x', qty: 450, pru: 8.65 },
    { symbol: 'PUST.PA', name: 'Amundi PEA Nasdaq-100', qty: 85, pru: 74.20 }
];

// État global de l'application
export const state = {};

/**
 * Remet l'application dans son état initial
 */
export function resetState() {
    Object.assign(state, {
        currentSymbol: 'LQQ.PA',
        timeframe: '1D', // '1D', '1W', '1M'
        indicators: {
            sma20: true,
            sma50: true,
            bb: false
        },
        isLive: true,
        marketData: {}, // Stockera les séries historiques générées par actif
        latestQuotes: {} // Stockera le dernier cours et variation de chaque actif
    });
}
