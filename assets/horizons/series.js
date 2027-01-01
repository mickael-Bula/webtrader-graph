import { calculateIndicators } from '../dashboard/indicators.js';

/** Nombre de bougies visibles à l'ouverture : au-delà, elles sont illisibles sur un tiers d'écran */
export const VISIBLE_CANDLES = 100;

/**
 * Données d'un graphique : bougies, moyennes mobiles et RSI, avec le même calcul que le dashboard
 */
export function toHorizonData(candles) {
    const { sma20, sma50, rsiSeries } = calculateIndicators(candles);

    return { candles, sma20, sma50, rsi: rsiSeries };
}

/**
 * Valeurs de la légende à la bougie survolée, ou à la dernière si aucune ne l'est. Un indicateur vaut null tant que
 * l'historique est trop court. Null s'il n'y a aucune bougie.
 */
export function legendAt(data, time = null) {
    const candle = data.candles.find((item) => item.time === time) ?? data.candles.at(-1);
    if (!candle) return null;

    const valueOf = (series) => series.find((point) => point.time === candle.time)?.value ?? null;

    return {
        open: candle.open,
        high: candle.high,
        low: candle.low,
        close: candle.close,
        changePct: ((candle.close - candle.open) / candle.open) * 100,
        sma20: valueOf(data.sma20),
        sma50: valueOf(data.sma50),
        rsi: valueOf(data.rsi),
    };
}

/**
 * Bougies à afficher à l'ouverture, en indices : les dernières, avec un peu d'espace à droite
 */
export function visibleRange(count) {
    return { from: Math.max(0, count - VISIBLE_CANDLES), to: count + 2 };
}
