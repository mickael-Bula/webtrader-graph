/**
 * Calcul des indicateurs techniques : SMA 20, SMA 50, Bandes de Bollinger et RSI(14)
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

    // Calcul du RSI (14) sur les dernières clôtures
    let gains = 0, losses = 0;
    const period = 14;
    const startIdx = Math.max(1, candles.length - period);
    for (let i = startIdx; i < candles.length; i++) {
        const diff = candles[i].close - candles[i - 1].close;
        if (diff >= 0) gains += diff;
        else losses -= diff;
    }
    const avgGain = gains / period;
    const avgLoss = losses / period;
    const rs = avgLoss === 0 ? 100 : avgGain / avgLoss;
    const rsi = 100 - (100 / (1 + rs));

    return { sma20, sma50, bbUpper, bbLower, rsi: Number(rsi.toFixed(1)) };
}
