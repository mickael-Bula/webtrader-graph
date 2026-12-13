// Paramètres des indicateurs d'oscillation
export const RSI_PERIOD = 14;
export const MACD_FAST = 12;
export const MACD_SLOW = 26;
export const MACD_SIGNAL = 9;

/**
 * Calcul des indicateurs techniques : SMA 20, SMA 50, Bandes de Bollinger, RSI(14) et MACD(12, 26, 9)
 */
export function calculateIndicators(candles) {
    const sma20 = [];
    const sma50 = [];
    const bbUpper = [];
    const bbLower = [];

    for (let i = 0; i < candles.length; i++) {
        const time = candles[i].time;

        // SMA 20 & Bollinger Bands (20, 2)
        if (i >= 19) {
            let sum20 = 0;
            for (let j = 0; j < 20; j++) sum20 += candles[i - j].close;
            const mean20 = sum20 / 20;

            let sqDiffSum = 0;
            for (let j = 0; j < 20; j++) {
                const diff = candles[i - j].close - mean20;
                sqDiffSum += diff * diff;
            }
            const stdDev = Math.sqrt(sqDiffSum / 20);

            sma20.push({ time, value: Number(mean20.toFixed(2)) });
            bbUpper.push({ time, value: Number((mean20 + 2 * stdDev).toFixed(2)) });
            bbLower.push({ time, value: Number((mean20 - 2 * stdDev).toFixed(2)) });
        }

        // SMA 50
        if (i >= 49) {
            let sum50 = 0;
            for (let j = 0; j < 50; j++) sum50 += candles[i - j].close;
            sma50.push({ time, value: Number((sum50 / 50).toFixed(2)) });
        }
    }

    const rsiSeries = calculateRsi(candles);
    const rsi = rsiSeries.length ? rsiSeries[rsiSeries.length - 1].value : null;

    return {
        sma20, sma50, bbUpper, bbLower,
        // Dernière valeur du RSI, null s'il y a moins de RSI_PERIOD + 1 bougies
        rsi: rsi === null ? null : Number(rsi.toFixed(1)),
        rsiSeries,
        ...calculateMacd(candles),
    };
}

/**
 * RSI de Wilder : moyennes des gains et des pertes lissées sur toute la série.
 * La première valeur est datée de la bougie d'indice `period`. Sans mouvement (gains et pertes nuls), le RSI vaut 50.
 *
 * @returns {{time: string, value: number}[]}
 */
export function calculateRsi(candles, period = RSI_PERIOD) {
    if (candles.length <= period) return [];

    const toRsi = (avgGain, avgLoss) => {
        if (avgLoss === 0) return avgGain === 0 ? 50 : 100;
        return 100 - 100 / (1 + avgGain / avgLoss);
    };

    let avgGain = 0;
    let avgLoss = 0;
    for (let i = 1; i <= period; i++) {
        const diff = candles[i].close - candles[i - 1].close;
        if (diff >= 0) avgGain += diff;
        else avgLoss -= diff;
    }
    avgGain /= period;
    avgLoss /= period;

    const series = [{ time: candles[period].time, value: Number(toRsi(avgGain, avgLoss).toFixed(2)) }];
    for (let i = period + 1; i < candles.length; i++) {
        const diff = candles[i].close - candles[i - 1].close;
        avgGain = (avgGain * (period - 1) + Math.max(diff, 0)) / period;
        avgLoss = (avgLoss * (period - 1) + Math.max(-diff, 0)) / period;
        series.push({ time: candles[i].time, value: Number(toRsi(avgGain, avgLoss).toFixed(2)) });
    }

    return series;
}

/**
 * MACD : EMA rapide moins EMA lente, ligne de signal (EMA du MACD) et histogramme (MACD moins signal).
 * Le MACD commence à la bougie d'indice `slow - 1`, le signal et l'histogramme à `slow + signal - 2`.
 *
 * @returns {{macd: {time: string, value: number}[], macdSignal: {time: string, value: number}[], macdHistogram: {time: string, value: number}[]}}
 */
export function calculateMacd(candles, fast = MACD_FAST, slow = MACD_SLOW, signal = MACD_SIGNAL) {
    const closes = candles.map((candle) => candle.close);
    const emaFast = ema(closes, fast);
    const emaSlow = ema(closes, slow);

    // Le MACD n'existe qu'à partir de la première valeur de l'EMA lente (slow > fast)
    const macdValues = [];
    for (let i = slow - 1; i < closes.length; i++) {
        macdValues.push(emaFast[i] - emaSlow[i]);
    }
    const signalValues = ema(macdValues, signal);

    // Six décimales : le MACD du LVC (cours d'une vingtaine d'euros) est de l'ordre du centime
    const round = (value) => Number(value.toFixed(6));
    const macd = [];
    const macdSignal = [];
    const macdHistogram = [];
    macdValues.forEach((value, k) => {
        const time = candles[slow - 1 + k].time;
        macd.push({ time, value: round(value) });
        if (signalValues[k] !== null) {
            macdSignal.push({ time, value: round(signalValues[k]) });
            macdHistogram.push({ time, value: round(value - signalValues[k]) });
        }
    });

    return { macd, macdSignal, macdHistogram };
}

/**
 * Moyenne mobile exponentielle, initialisée par la moyenne simple des `period` premières valeurs.
 * Renvoie un tableau de même longueur, null avant la première valeur (indice `period - 1`).
 */
function ema(values, period) {
    const result = new Array(values.length).fill(null);
    if (values.length < period) return result;

    const k = 2 / (period + 1);
    let previous = values.slice(0, period).reduce((sum, value) => sum + value, 0) / period;
    result[period - 1] = previous;
    for (let i = period; i < values.length; i++) {
        previous = values[i] * k + previous * (1 - k);
        result[i] = previous;
    }

    return result;
}
