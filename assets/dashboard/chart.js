import { CandlestickSeries, createChart, CrosshairMode, HistogramSeries, LineSeries, LineStyle } from 'lightweight-charts';
import { formatCompactNumber } from './format.js';
import { ASSETS_CONFIG, state } from './state.js';

// Nombre de bougies affichées par défaut : l'historique complet serait illisible
const VISIBLE_CANDLES = 180;

// Références instances TradingView Lightweight Charts
let chart = null;
let resizeObserver = null;
let candleSeries = null;
let volumeSeries = null;
let sma20Series = null;
let sma50Series = null;
let bbUpperSeries = null;
let bbLowerSeries = null;

// Niveaux de la stratégie tracés sur l'actif affiché
let strategyLines = [];
let strategyPrices = [];

// Gris pointillé : point de départ ; bleu tirets : niveau déclencheur ; ambre : PRU fiscal
const LEVEL_STYLES = {
    reference: { color: '#787B86', lineStyle: LineStyle.Dotted },
    trigger: { color: '#2962FF', lineStyle: LineStyle.Dashed },
    pru: { color: '#F59E0B', lineStyle: LineStyle.Solid },
};

/**
 * Initialisation du graphique TradingView Lightweight Charts
 */
export function initChart() {
    const container = document.getElementById('tv-chart-container');

    chart = createChart(container, {
        layout: {
            background: { type: 'solid', color: '#0B0E14' },
            textColor: '#787B86',
            fontFamily: "'Inter', sans-serif",
            fontSize: 11,
        },
        grid: {
            vertLines: { color: 'rgba(42, 46, 57, 0.45)' },
            horzLines: { color: 'rgba(42, 46, 57, 0.45)' },
        },
        crosshair: {
            mode: CrosshairMode.Normal,
            vertLine: {
                color: '#787B86',
                width: 1,
                style: LineStyle.Dashed,
                labelBackgroundColor: '#2A2E39',
            },
            horzLine: {
                color: '#787B86',
                width: 1,
                style: LineStyle.Dashed,
                labelBackgroundColor: '#2A2E39',
            },
        },
        rightPriceScale: {
            borderColor: '#2A2E39',
            scaleMargins: {
                top: 0.14,    // Espace en haut pour la légende flottante
                bottom: 0.22, // Espace en bas pour l'histogramme des volumes
            },
        },
        timeScale: {
            borderColor: '#2A2E39',
            timeVisible: false,
            rightOffset: 6,
        },
        handleScroll: {
            mouseWheel: true,
            pressedMouseMove: true,
        },
        handleScale: {
            axisPressedMouseMove: true,
            mouseWheel: true,
            pinch: true,
        },
    });

    // 1. Série Chandeliers Japonais
    candleSeries = chart.addSeries(CandlestickSeries, {
        upColor: '#089981',
        downColor: '#F23645',
        borderVisible: false,
        wickUpColor: '#089981',
        wickDownColor: '#F23645',
        autoscaleInfoProvider: includeStrategyLevels,
    });

    // 2. Série Histogramme des Volumes (intégrée en bas)
    volumeSeries = chart.addSeries(HistogramSeries, {
        priceFormat: { type: 'volume' },
        priceScaleId: '', // Échelle séparée superposée
        // Ni étiquette ni ligne de dernière valeur : elles s'affichaient sur l'échelle des prix (« 0 » sans volume)
        lastValueVisible: false,
        priceLineVisible: false,
    });
    volumeSeries.priceScale().applyOptions({
        scaleMargins: {
            top: 0.82, // Occupe les 18% inférieurs du graphique
            bottom: 0,
        },
    });

    // 3. Courbe SMA 20
    sma20Series = chart.addSeries(LineSeries, {
        color: '#00BCD4',
        lineWidth: 2,
        crosshairMarkerVisible: false,
        priceLineVisible: false,
        lastValueVisible: false,
    });

    // 4. Courbe SMA 50
    sma50Series = chart.addSeries(LineSeries, {
        color: '#EC407A',
        lineWidth: 2,
        crosshairMarkerVisible: false,
        priceLineVisible: false,
        lastValueVisible: false,
    });

    // 5. Bandes de Bollinger (Supérieure & Inférieure)
    bbUpperSeries = chart.addSeries(LineSeries, {
        color: 'rgba(156, 39, 176, 0.75)',
        lineWidth: 1,
        lineStyle: LineStyle.Dotted,
        crosshairMarkerVisible: false,
        priceLineVisible: false,
        lastValueVisible: false,
    });

    bbLowerSeries = chart.addSeries(LineSeries, {
        color: 'rgba(156, 39, 176, 0.75)',
        lineWidth: 1,
        lineStyle: LineStyle.Dotted,
        crosshairMarkerVisible: false,
        priceLineVisible: false,
        lastValueVisible: false,
    });

    // Gestion dynamique de la légende OHLCV au survol du réticule (Crosshair)
    chart.subscribeCrosshairMove(param => {
        const data = state.marketData[state.currentSymbol];
        if (!data) return;

        if (!param.time || !param.seriesData || !param.seriesData.get(candleSeries)) {
            // Si le curseur sort du graphique, afficher la dernière bougie
            const lastCandle = data.candles[data.candles.length - 1];
            updateOHLCLegend(lastCandle);
            return;
        }

        const candle = param.seriesData.get(candleSeries);
        const volData = param.seriesData.get(volumeSeries);
        const s20 = param.seriesData.get(sma20Series);
        const s50 = param.seriesData.get(sma50Series);
        const bbU = param.seriesData.get(bbUpperSeries);
        const bbL = param.seriesData.get(bbLowerSeries);

        updateOHLCLegend({
            ...candle,
            volume: volData ? volData.value : 0,
            sma20: s20 ? s20.value : null,
            sma50: s50 ? s50.value : null,
            bbUpper: bbU ? bbU.value : null,
            bbLower: bbL ? bbL.value : null
        });
    });

    // ResizeObserver pour un graphique 100% fluide et responsive
    resizeObserver = new ResizeObserver(entries => {
        if (entries.length === 0 || entries[0].target !== container) return;
        const { width, height } = entries[0].contentRect;
        if (width > 0 && height > 0) {
            chart.applyOptions({ width, height });
        }
    });
    resizeObserver.observe(container);
}

/**
 * Supprime le graphique et libère ses ressources
 */
export function destroyChart() {
    resizeObserver.disconnect();
    chart.remove();
    chart = null;
    strategyLines = [];
    strategyPrices = [];
}

/**
 * Dessine le graphique de l'actif et de l'unité de temps sélectionnés
 */
export function drawChart(fitContent = true) {
    const symbol = state.currentSymbol;
    const data = state.marketData[symbol];
    if (!data) return;

    // Injection des bougies
    candleSeries.setData(data.candles);

    // Injection des volumes colorés selon le sens de la bougie
    const volumes = data.candles.map(toVolumeBar);
    volumeSeries.setData(volumes);

    // Injection conditionnelle des indicateurs techniques
    sma20Series.setData(state.indicators.sma20 ? data.indicators.sma20 : []);
    sma50Series.setData(state.indicators.sma50 ? data.indicators.sma50 : []);
    bbUpperSeries.setData(state.indicators.bb ? data.indicators.bbUpper : []);
    bbLowerSeries.setData(state.indicators.bb ? data.indicators.bbLower : []);

    drawStrategyLevels(symbol);

    // Visibilité des légendes indicateurs
    document.getElementById('legend-sma20-wrap').classList.toggle('hidden', !state.indicators.sma20);
    document.getElementById('legend-sma50-wrap').classList.toggle('hidden', !state.indicators.sma50);
    document.getElementById('legend-bb-wrap').classList.toggle('hidden', !state.indicators.bb);

    if (fitContent) {
        fitChart();
    }

    // Mise à jour de la légende sur la dernière bougie
    const lastCandle = data.candles[data.candles.length - 1];
    updateOHLCLegend(lastCandle);
}

/**
 * Étend l'échelle aux niveaux de la stratégie, pour qu'aucun ne sorte du graphique
 */
function includeStrategyLevels(original) {
    const info = original();
    if (!info || strategyPrices.length === 0) return info;

    return {
        ...info,
        priceRange: {
            minValue: Math.min(info.priceRange.minValue, ...strategyPrices),
            maxValue: Math.max(info.priceRange.maxValue, ...strategyPrices),
        },
    };
}

/**
 * Trace les niveaux de la stratégie du mode choisi, pour l'actif affiché
 */
function drawStrategyLevels(symbol) {
    strategyLines.forEach((line) => candleSeries.removePriceLine(line));

    const levels = state.strategyLevels === 'hidden' ? [] : (state.levels[state.strategyLevels]?.[symbol] ?? []);
    strategyPrices = levels.map((level) => level.price);
    strategyLines = levels.map((level) => candleSeries.createPriceLine({
        price: level.price,
        title: level.title,
        lineWidth: 1,
        axisLabelVisible: true,
        ...LEVEL_STYLES[level.style],
    }));

    // Réappliquer l'option force le recalcul de l'échelle, qui ignore sinon le changement de niveaux
    candleSeries.applyOptions({ autoscaleInfoProvider: includeStrategyLevels });
}

/**
 * Convertit une bougie en barre de volume, colorée selon le sens de la bougie
 */
function toVolumeBar(candle) {
    return {
        time: candle.time,
        value: candle.volume,
        color: candle.close >= candle.open ? 'rgba(8, 153, 129, 0.35)' : 'rgba(242, 54, 69, 0.35)'
    };
}

/**
 * Cadre le graphique sur les dernières bougies
 */
export function fitChart() {
    const count = state.marketData[state.currentSymbol]?.candles.length;
    if (!chart || !count) return;

    if (count <= VISIBLE_CANDLES) {
        chart.timeScale().fitContent();
    } else {
        chart.timeScale().setVisibleLogicalRange({ from: count - VISIBLE_CANDLES, to: count + 5 });
    }
}

/**
 * Affiche un message à la place du graphique, ou le retire si aucun n'est donné
 */
export function showChartMessage(message) {
    const element = document.getElementById('chart-message');
    element.textContent = message ?? '';
    element.classList.toggle('hidden', message === null);
}

/**
 * Met à jour la légende OHLCV en haut à gauche du graphique
 */
export function updateOHLCLegend(bar) {
    if (!bar) return;
    const config = ASSETS_CONFIG[state.currentSymbol];
    const data = state.marketData[state.currentSymbol];
    const dec = config.decimals;

    document.getElementById('legend-symbol').textContent = config.symbol;
    const tfLabels = { '1D': '1J', '1W': '1S', '1M': '1M' };
    document.getElementById('legend-tf').textContent = tfLabels[state.timeframe];

    document.getElementById('legend-o').textContent = bar.open.toFixed(dec);
    document.getElementById('legend-h').textContent = bar.high.toFixed(dec);
    document.getElementById('legend-l').textContent = bar.low.toFixed(dec);
    document.getElementById('legend-c').textContent = bar.close.toFixed(dec);

    const varPct = ((bar.close - bar.open) / bar.open) * 100;
    const varEl = document.getElementById('legend-var');
    const isPos = varPct >= 0;
    varEl.textContent = `${isPos ? '+' : ''}${varPct.toFixed(2)}%`;
    varEl.className = `font-mono tabular-nums font-semibold ${isPos ? 'text-tv-green' : 'text-tv-red'}`;

    // Formatage compact du volume
    const vol = bar.volume || 0;
    document.getElementById('legend-vol').textContent = formatCompactNumber(vol);

    // Valeurs des indicateurs
    const lastS20 = bar.sma20 ?? (data.indicators.sma20.length ? data.indicators.sma20[data.indicators.sma20.length - 1].value : null);
    const lastS50 = bar.sma50 ?? (data.indicators.sma50.length ? data.indicators.sma50[data.indicators.sma50.length - 1].value : null);
    const lastBbU = bar.bbUpper ?? (data.indicators.bbUpper.length ? data.indicators.bbUpper[data.indicators.bbUpper.length - 1].value : null);
    const lastBbL = bar.bbLower ?? (data.indicators.bbLower.length ? data.indicators.bbLower[data.indicators.bbLower.length - 1].value : null);

    document.getElementById('legend-sma20').textContent = lastS20 ? lastS20.toFixed(dec) : '--';
    document.getElementById('legend-sma50').textContent = lastS50 ? lastS50.toFixed(dec) : '--';
    if (lastBbU && lastBbL) {
        document.getElementById('legend-bb').textContent = `${lastBbU.toFixed(dec)} / ${lastBbL.toFixed(dec)}`;
    }
}
