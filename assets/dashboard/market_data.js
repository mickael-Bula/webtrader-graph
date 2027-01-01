import { isConverted, RATE_SYMBOL, toEuros } from './currency.js';
import { ASSETS_CONFIG, state } from './state.js';
import { calculateIndicators } from './indicators.js';

/**
 * Télécharge l'historique quotidien de tous les actifs
 *
 * @param {string} urlTemplate Adresse des cotations, où SYMBOL est à remplacer par le symbole de l'actif
 * @param {AbortSignal} signal Interrompt le téléchargement quand on quitte la page
 */
export async function loadMarketData(urlTemplate, signal) {
    await Promise.all(Object.keys(ASSETS_CONFIG).map(async symbol => {
        const response = await fetch(urlTemplate.replace('SYMBOL', encodeURIComponent(symbol)), { signal });

        // Session expirée : le serveur redirige vers la page de connexion
        if (response.redirected) {
            window.location.reload();
            throw new Error('Votre session a expiré.');
        }
        if (response.status === 404) {
            throw new Error(`${symbol} n'existe pas encore : lancez app:instruments:init, puis app:quotes:import.`);
        }
        if (!response.ok) {
            throw new Error(`Les cours de ${symbol} sont indisponibles (erreur ${response.status}).`);
        }

        const { candles } = await response.json();
        if (candles.length < 2) {
            throw new Error(`Aucun cours de ${symbol} : lancez app:quotes:import.`);
        }
        state.dailyCandles[symbol] = candles;
    }));

    refreshMarketData();
}

/**
 * Prépare les derniers cours, les bougies et les indicateurs de tous les actifs, dans la devise affichée
 */
export function refreshMarketData() {
    Object.keys(ASSETS_CONFIG).forEach(symbol => {
        state.latestQuotes[symbol] = createLatestQuote(displayedCandles(symbol));
    });
    applyTimeframe();
}

/**
 * Historique quotidien d'un actif dans la devise affichée. La conversion précède le regroupement par semaine ou par
 * mois : chaque séance est convertie à son propre taux.
 */
function displayedCandles(symbol) {
    const candles = state.dailyCandles[symbol];

    return isConverted(symbol) ? toEuros(candles, state.dailyCandles[RATE_SYMBOL]) : candles;
}

/**
 * Prépare les bougies et les indicateurs de tous les actifs pour l'unité de temps sélectionnée
 */
export function applyTimeframe() {
    Object.keys(ASSETS_CONFIG).forEach(symbol => {
        const candles = groupCandles(displayedCandles(symbol), state.timeframe);
        state.marketData[symbol] = { candles, indicators: calculateIndicators(candles) };
    });
}

/**
 * Dernier cours d'un actif et variation depuis la séance précédente, quelle que soit l'unité de temps
 */
function createLatestQuote(candles) {
    const last = candles[candles.length - 1];
    const prev = candles[candles.length - 2];
    const change = last.close - prev.close;

    return {
        date: last.time,
        price: last.close,
        prevClose: prev.close,
        change,
        changePct: (change / prev.close) * 100,
        high: last.high,
        low: last.low,
        volume: last.volume
    };
}

/**
 * Regroupe les bougies quotidiennes par semaine (1W) ou par mois (1M). Chacune est datée de sa première séance.
 */
function groupCandles(candles, timeframe) {
    if (timeframe === '1D') return candles;

    const groups = new Map();
    candles.forEach(candle => {
        const key = timeframe === '1W' ? mondayOf(candle.time) : candle.time.slice(0, 7);
        const group = groups.get(key);
        if (!group) {
            groups.set(key, { ...candle });
            return;
        }
        group.high = Math.max(group.high, candle.high);
        group.low = Math.min(group.low, candle.low);
        group.close = candle.close;
        group.volume += candle.volume;
    });

    return [...groups.values()];
}

/**
 * Date du lundi de la semaine
 */
function mondayOf(time) {
    const date = new Date(`${time}T00:00:00Z`);
    date.setUTCDate(date.getUTCDate() - (date.getUTCDay() + 6) % 7);

    return date.toISOString().slice(0, 10);
}
