import { ASSETS_CONFIG, state } from './state.js';

/** Actif dont le cours est le nombre de dollars pour un euro */
export const RATE_SYMBOL = 'EURUSD=X';

/**
 * L'actif est affiché en euros alors qu'il cote en dollars
 */
export function isConverted(symbol) {
    return state.displayCurrency === 'EUR' && Boolean(ASSETS_CONFIG[symbol].isConvertible);
}

/**
 * Devise affichée d'un actif : son code et son symbole
 */
export function displayedCurrency(symbol) {
    if (isConverted(symbol)) return { currency: 'EUR', currencySymbol: '€' };

    const { currency, currencySymbol } = ASSETS_CONFIG[symbol];

    return { currency, currencySymbol };
}

/**
 * Convertit en euros des bougies quotidiennes en dollars, au taux de clôture de la séance ou, s'il manque, au dernier
 * connu. Le plus haut et le plus bas sont donc approchés : le taux a varié pendant la séance.
 * Les bougies antérieures au premier taux sont retirées, faute de pouvoir les convertir.
 *
 * @param {object[]} candles Bougies, de la plus ancienne à la plus récente
 * @param {object[]} rates   Cours de l'EUR/USD, de la même façon
 */
export function toEuros(candles, rates) {
    const converted = [];
    let next = 0;
    for (const candle of candles) {
        while (next < rates.length && rates[next].time <= candle.time) next++;
        if (next === 0) continue;

        const rate = rates[next - 1].close;
        converted.push({
            ...candle,
            open: candle.open / rate,
            high: candle.high / rate,
            low: candle.low / rate,
            close: candle.close / rate,
        });
    }

    return converted;
}
