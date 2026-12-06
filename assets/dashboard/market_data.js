import { ASSETS_CONFIG, state } from './state.js';
import { calculateIndicators } from './indicators.js';

/**
 * Générateur pseudo-aléatoire déterministe (Mulberry32)
 * Garantit des graphiques réalistes et cohérents à chaque rechargement
 */
function createPRNG(seed) {
    return function() {
        let t = seed += 0x6D2B79F5;
        t = Math.imul(t ^ t >>> 15, t | 1);
        t ^= t + Math.imul(t ^ t >>> 7, t | 61);
        return ((t ^ t >>> 14) >>> 0) / 4294967296;
    };
}

/**
 * Génère une distribution normale standard (Box-Muller) pour le mouvement brownien
 */
function randomNormal(rng) {
    let u = 0, v = 0;
    while (u === 0) u = rng();
    while (v === 0) v = rng();
    return Math.sqrt(-2.0 * Math.log(u)) * Math.cos(2.0 * Math.PI * v);
}

/**
 * Génère des bougies OHLCV réalistes via un Mouvement Brownien Géométrique
 * Calibré pour atterrir exactement autour du prix actuel de référence
 */
function generateHistoricalCandles(assetKey, timeframe = '1D') {
    const config = ASSETS_CONFIG[assetKey];
    const tfMultiplier = timeframe === '1D' ? 1 : (timeframe === '1W' ? 5 : 21);
    const numCandles = 180;
    const rng = createPRNG(config.seed + tfMultiplier * 17);

    const dt = tfMultiplier / 252;
    const sigma = config.volatilityAnnual;
    const drift = 0.12; // Tendance haussière annuelle modérée

    // On génère d'abord la marche aléatoire brute
    let rawPrices = [100];
    for (let i = 1; i <= numCandles; i++) {
        const shock = randomNormal(rng);
        const ret = (drift - 0.5 * sigma * sigma) * dt + sigma * Math.sqrt(dt) * shock;
        rawPrices.push(rawPrices[i - 1] * Math.exp(ret));
    }

    // Facteur d'échelle pour que la dernière bougie corresponde au basePrice actuel
    const scaleFactor = config.basePrice / rawPrices[rawPrices.length - 1];
    const scaledCloses = rawPrices.map(p => p * scaleFactor);

    const candles = [];
    // Date de départ remontant dans le passé jusqu'au 4 décembre 2026 (vendredi précédant le dimanche 6 déc 2026)
    let currentDate = new Date('2026-12-04T00:00:00Z');

    // On recule du nombre de périodes nécessaires
    const dates = [];
    let d = new Date(currentDate);
    while (dates.length < numCandles) {
        const day = d.getUTCDay();
        if (day !== 0 && day !== 6) { // Uniquement jours ouvrés
            dates.unshift(d.toISOString().split('T')[0]);
        }
        d.setUTCDate(d.getUTCDate() - (timeframe === '1D' ? 1 : (timeframe === '1W' ? 7 : 30)));
    }

    for (let i = 0; i < numCandles; i++) {
        const open = scaledCloses[i];
        const close = scaledCloses[i + 1];
        const bodyMax = Math.max(open, close);
        const bodyMin = Math.min(open, close);

        // Mèches haute et basse proportionnelles à la volatilité
        const wickScale = sigma * Math.sqrt(dt) * close * 0.65;
        const high = bodyMax + Math.abs(randomNormal(rng)) * wickScale;
        const low = Math.max(0.01, bodyMin - Math.abs(randomNormal(rng)) * wickScale);

        // Volume corrélé à l'amplitude de la bougie
        const moveIntensity = Math.abs(close - open) / open;
        const volume = Math.round(config.baseVolume * tfMultiplier * (0.6 + rng() * 0.8 + moveIntensity * 18));

        candles.push({
            time: dates[i],
            open: Number(open.toFixed(config.decimals)),
            high: Number(high.toFixed(config.decimals)),
            low: Number(low.toFixed(config.decimals)),
            close: Number(close.toFixed(config.decimals)),
            volume: volume
        });
    }

    return candles;
}

/**
 * Initialisation des données de marché pour tous les actifs
 */
export function initAllMarketData() {
    Object.keys(ASSETS_CONFIG).forEach(symbol => {
        const candles = generateHistoricalCandles(symbol, state.timeframe);
        const indicators = calculateIndicators(candles);
        const last = candles[candles.length - 1];
        const prev = candles[candles.length - 2];
        const change = last.close - prev.close;
        const changePct = (change / prev.close) * 100;

        state.marketData[symbol] = { candles, indicators };
        state.latestQuotes[symbol] = {
            price: last.close,
            prevClose: prev.close,
            change: change,
            changePct: changePct,
            high: last.high,
            low: last.low,
            volume: last.volume
        };
    });
}
