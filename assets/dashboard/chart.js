import { CandlestickSeries, createChart, CrosshairMode, HistogramSeries, LineSeries, LineStyle } from 'lightweight-charts';
import { drawingColor, drawingWidth, resolveAnchorTime } from './drawings.js';
import { formatCompactNumber } from './format.js';
import { isConverted } from './currency.js';
import { ASSETS_CONFIG, state } from './state.js';
import { TrendLinesPrimitive } from './trend_line.js';

// Nombre de bougies affichées par défaut : l'historique complet serait illisible
const VISIBLE_CANDLES = 180;

// Références instances TradingView Lightweight Charts
let chart = null;
let resizeObserver = null;
let candleSeries = null;
let volumeSeries = null;
let rsiSeries = null;
let macdSeries = null;
let macdSignalSeries = null;
let macdHistogramSeries = null;
// Panneaux du bas actuellement construits (ex. « macd+rsi »), pour ne les reconstruire que s'ils changent
let lowerPanesKey = null;
let sma20Series = null;
let sma50Series = null;
let bbUpperSeries = null;
let bbLowerSeries = null;

// Niveaux de la stratégie tracés sur l'actif affiché
let strategyLines = [];
let strategyPrices = [];

// Supports et résistances tracés par l'utilisateur sur l'actif affiché
let userLines = [];
// Lignes de tendance de l'utilisateur et aperçu de celle en cours de tracé, dessinées sur la série des bougies
let trendLines = null;

// Supports et résistances de l'utilisateur : trait plein dans leur couleur et leur épaisseur (gris clair, 1 px par
// défaut). Ils n'étendent pas l'échelle des prix : une ligne lointaine écraserait les bougies.
const USER_LINE_STYLE = { lineStyle: LineStyle.Solid };
// Ligne sélectionnée : même couleur et même épaisseur, en tirets (une ligne de prix ne peut pas porter de poignées)
const SELECTED_LINE_STYLE = { lineStyle: LineStyle.Dashed };

// Indice du panneau des prix (les panneaux du bas suivent)
const PRICE_PANE_INDEX = 0;

// Gris pointillé : point de départ ; bleu tirets : niveau déclencheur ; ambre : PRU fiscal
const LEVEL_STYLES = {
    reference: { color: '#787B86', lineStyle: LineStyle.Dotted },
    trigger: { color: '#2962FF', lineStyle: LineStyle.Dashed },
    // Texte noir sur l'ambre (badge et prix sur l'échelle) : le blanc choisi par la bibliothèque y est peu lisible
    pru: { color: '#F59E0B', lineStyle: LineStyle.Solid, axisLabelTextColor: '#000000' },
};

// Couleurs des indicateurs d'oscillation (panneaux sous le graphique des prix)
const RSI_COLOR = '#7E57C2';
// Seuils du RSI : 70 en rouge (suracheté, risque de baisse), 30 en vert (survendu), traits pleins de 1 px
const RSI_LEVELS = [
    { price: 70, color: '#F23645' },
    { price: 30, color: '#089981' },
];
const RSI_LEVEL_WIDTH = 1;
const MACD_COLOR = '#2962FF';
const MACD_SIGNAL_COLOR = '#FF9800';
const HISTOGRAM_UP_COLOR = '#089981';
const HISTOGRAM_DOWN_COLOR = '#F23645';

// Poids du panneau des prix par rapport aux autres panneaux (poids 1)
const PRICE_PANE_STRETCH = 4;

// Options communes des séries des panneaux du bas : ni étiquette ni ligne de dernière valeur
// (elles s'affichaient sur l'échelle, « 0 » sans volume)
const OSCILLATOR_OPTIONS = {
    lastValueVisible: false,
    priceLineVisible: false,
    crosshairMarkerVisible: false,
};
// Le MACD du LVC (cours d'une vingtaine d'euros) est de l'ordre du centime
// Le MACD est exprimé dans l'unité du cours : la précision de son échelle dépend de l'actif.
// La légende garde quatre décimales pour lire les petites valeurs.
const MACD_DECIMALS = 4;

function macdFormat(symbol) {
    return scaleFormat(ASSETS_CONFIG[symbol].macdScaleDecimals);
}

function scaleFormat(precision) {
    return { type: 'price', precision, minMove: 10 ** -precision };
}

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
            // Séparateurs de panneaux : gris discret, comme les bordures (le blanc par défaut tranche sur le fond sombre)
            panes: { separatorColor: '#2A2E39' },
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
            // Marges par défaut de tous les panneaux ; celles des prix sont réglées sur candleSeries
            scaleMargins: { top: 0.1, bottom: 0.1 },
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

    trendLines = new TrendLinesPrimitive(pointToCoordinates);
    candleSeries.attachPrimitive(trendLines);

    candleSeries.priceScale().applyOptions({
        scaleMargins: {
            top: 0.14,    // Espace en haut pour la légende flottante
            bottom: 0.05,
        },
    });

    // 2. Panneaux du bas : MACD et RSI selon les cases cochées, puis volumes (toujours en dernier)
    syncLowerPanes();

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
        const rsi = rsiSeries ? param.seriesData.get(rsiSeries) : null;
        const macd = macdSeries ? param.seriesData.get(macdSeries) : null;
        const macdSignal = macdSignalSeries ? param.seriesData.get(macdSignalSeries) : null;
        const macdHistogram = macdHistogramSeries ? param.seriesData.get(macdHistogramSeries) : null;

        updateOHLCLegend({
            ...candle,
            volume: volData ? volData.value : 0,
            sma20: s20 ? s20.value : null,
            sma50: s50 ? s50.value : null,
            bbUpper: bbU ? bbU.value : null,
            bbLower: bbL ? bbL.value : null,
            rsi: rsi ? rsi.value : null,
            macd: macd ? macd.value : null,
            macdSignal: macdSignal ? macdSignal.value : null,
            macdHistogram: macdHistogram ? macdHistogram.value : null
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
    volumeSeries = rsiSeries = macdSeries = macdSignalSeries = macdHistogramSeries = null;
    lowerPanesKey = null;
    strategyLines = [];
    strategyPrices = [];
    userLines = [];
    trendLines = null;
}

/**
 * Dessine le graphique de l'actif et de l'unité de temps sélectionnés
 */
export function drawChart(fitContent = true) {
    const symbol = state.currentSymbol;
    const data = state.marketData[symbol];
    if (!data) return;

    // L'échelle des prix suit la précision de l'actif : quatre décimales pour l'EUR/USD
    const priceFormat = scaleFormat(ASSETS_CONFIG[symbol].decimals);
    for (const series of [candleSeries, sma20Series, sma50Series, bbUpperSeries, bbLowerSeries]) {
        series.applyOptions({ priceFormat });
    }

    // Injection des bougies
    candleSeries.setData(data.candles);

    // Panneaux du bas : ajoutés ou retirés selon les cases cochées
    syncLowerPanes();

    // Injection des volumes colorés selon le sens de la bougie
    const volumes = data.candles.map(toVolumeBar);
    volumeSeries.setData(volumes);

    if (rsiSeries) {
        rsiSeries.setData(data.indicators.rsiSeries);
    }
    if (macdSeries) {
        // L'échelle du MACD suit l'actif affiché, sans reconstruire le panneau
        for (const series of [macdSeries, macdSignalSeries, macdHistogramSeries]) {
            series.applyOptions({ priceFormat: macdFormat(symbol) });
        }
        macdSeries.setData(data.indicators.macd);
        macdSignalSeries.setData(data.indicators.macdSignal);
        macdHistogramSeries.setData(data.indicators.macdHistogram.map(toHistogramBar));
    }

    // Injection conditionnelle des indicateurs techniques
    sma20Series.setData(state.indicators.sma20 ? data.indicators.sma20 : []);
    sma50Series.setData(state.indicators.sma50 ? data.indicators.sma50 : []);
    bbUpperSeries.setData(state.indicators.bb ? data.indicators.bbUpper : []);
    bbLowerSeries.setData(state.indicators.bb ? data.indicators.bbLower : []);

    drawStrategyLevels(symbol);
    refreshUserDrawings();

    document.getElementById('legend-converted').classList.toggle('hidden', !isConverted(symbol));

    // Visibilité des légendes indicateurs
    document.getElementById('legend-sma20-wrap').classList.toggle('hidden', !state.indicators.sma20);
    document.getElementById('legend-sma50-wrap').classList.toggle('hidden', !state.indicators.sma50);
    document.getElementById('legend-bb-wrap').classList.toggle('hidden', !state.indicators.bb);
    document.getElementById('legend-rsi-wrap').classList.toggle('hidden', !state.indicators.rsi);
    document.getElementById('legend-macd-wrap').classList.toggle('hidden', !state.indicators.macd);

    if (fitContent) {
        fitChart();
    }

    // Mise à jour de la légende sur la dernière bougie
    const lastCandle = data.candles[data.candles.length - 1];
    updateOHLCLegend(lastCandle);
}

/**
 * Construit les panneaux sous le graphique des prix, de haut en bas : MACD, RSI, volumes.
 * Un panneau décoché n'existe pas : ses séries sont retirées, sans bande vide.
 * Les panneaux ne sont reconstruits que si la combinaison de cases a changé.
 */
function syncLowerPanes() {
    const key = [state.indicators.macd ? 'macd' : '', state.indicators.rsi ? 'rsi' : '', 'volume'].filter(Boolean).join('+');
    if (!chart || key === lowerPanesKey) return;

    for (const series of [volumeSeries, rsiSeries, macdSeries, macdSignalSeries, macdHistogramSeries]) {
        if (series) chart.removeSeries(series);
    }
    volumeSeries = rsiSeries = macdSeries = macdSignalSeries = macdHistogramSeries = null;

    // Un panneau dont on a retiré toutes les séries est supprimé, sauf celui des prix (indice 0)
    const panes = chart.panes();
    for (let index = panes.length - 1; index > 0; index--) {
        if (panes[index].getSeries().length === 0) chart.removePane(index);
    }

    // Un indice égal au nombre de panneaux crée un nouveau panneau à la suite des autres
    if (state.indicators.macd) {
        const pane = chart.panes().length;
        macdHistogramSeries = chart.addSeries(HistogramSeries, { ...OSCILLATOR_OPTIONS, priceFormat: macdFormat(state.currentSymbol) }, pane);
        macdSeries = chart.addSeries(LineSeries, { ...OSCILLATOR_OPTIONS, priceFormat: macdFormat(state.currentSymbol), color: MACD_COLOR, lineWidth: 1 }, pane);
        macdSignalSeries = chart.addSeries(LineSeries, { ...OSCILLATOR_OPTIONS, priceFormat: macdFormat(state.currentSymbol), color: MACD_SIGNAL_COLOR, lineWidth: 1 }, pane);
    }

    if (state.indicators.rsi) {
        rsiSeries = chart.addSeries(LineSeries, {
            ...OSCILLATOR_OPTIONS,
            color: RSI_COLOR,
            lineWidth: 1,
            priceFormat: { type: 'price', precision: 1, minMove: 0.1 },
            // Échelle fixe de 0 à 100
            autoscaleInfoProvider: () => ({ priceRange: { minValue: 0, maxValue: 100 } }),
        }, chart.panes().length);
        for (const { price, color } of RSI_LEVELS) {
            rsiSeries.createPriceLine({
                price,
                color,
                lineWidth: RSI_LEVEL_WIDTH,
                lineStyle: LineStyle.Solid,
                axisLabelVisible: false,
                title: '',
            });
        }
    }

    volumeSeries = chart.addSeries(HistogramSeries, {
        ...OSCILLATOR_OPTIONS,
        priceFormat: { type: 'volume' },
    }, chart.panes().length);
    volumeSeries.priceScale().applyOptions({ scaleMargins: { top: 0.1, bottom: 0 } });

    chart.panes().forEach((pane, index) => pane.setStretchFactor(index === 0 ? PRICE_PANE_STRETCH : 1));
    lowerPanesKey = key;
}

/**
 * Convertit un point de l'histogramme du MACD en barre colorée selon son signe
 */
function toHistogramBar(point) {
    return { ...point, color: point.value >= 0 ? HISTOGRAM_UP_COLOR : HISTOGRAM_DOWN_COLOR };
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
 * Trace les supports, résistances et lignes de tendance de l'utilisateur pour l'actif affiché,
 * la ligne sélectionnée mise en évidence. Ils sont enregistrés dans la devise de cotation : aucun n'est affiché quand
 * l'actif est converti. Ne touche pas aux bougies : suffit après une sélection.
 */
export function refreshUserDrawings() {
    const drawings = isConverted(state.currentSymbol) ? [] : (state.drawings[state.currentSymbol] ?? []);
    const selectedId = state.selectedDrawingId;

    trendLines.setLines(drawings.filter((drawing) => drawing.type === 'trend'), selectedId);

    userLines.forEach((line) => candleSeries.removePriceLine(line));

    userLines = drawings
        .filter((drawing) => drawing.type === 'horizontal')
        .map((drawing) => candleSeries.createPriceLine({
            price: drawing.price,
            axisLabelVisible: true,
            ...(drawing.id === selectedId ? SELECTED_LINE_STYLE : USER_LINE_STYLE),
            // L'étiquette de l'échelle des prix prend la même couleur (comportement de la bibliothèque)
            color: drawingColor(drawing),
            lineWidth: drawingWidth(drawing),
        }));
}

/**
 * Appelle handler avec le prix et la position du clic dans le panneau des prix, ainsi que la date de la bougie
 * cliquée (time : null à droite de la dernière bougie). Les clics dans les panneaux du bas ou sur l'échelle sont
 * ignorés. Un glisser (déplacement du graphique) n'est pas un clic.
 */
export function subscribePriceClick(handler) {
    chart.subscribeClick((param) => {
        if (!param.point || param.paneIndex !== PRICE_PANE_INDEX) return;

        const price = candleSeries.coordinateToPrice(param.point.y);
        if (price !== null) handler({ price, time: param.time ?? null, x: param.point.x, y: param.point.y });
    });
}

/**
 * Appelle handler à chaque mouvement du curseur avec le point survolé { time, price } dans le panneau des prix,
 * ou null hors des bougies (à droite de la dernière, dans les panneaux du bas, hors du graphique)
 */
export function subscribePriceHover(handler) {
    chart.subscribeCrosshairMove((param) => {
        const price = param.point && param.time && param.paneIndex === PRICE_PANE_INDEX
            ? candleSeries.coordinateToPrice(param.point.y)
            : null;
        handler(price === null ? null : { time: param.time, price });
    });
}

/**
 * Position d'un pointeur (coordonnées de la fenêtre) dans le panneau des prix : { x, y, price, logical },
 * logical étant l'indice de bougie, fractionnaire. Null hors du panneau des prix (échelle, panneaux du bas).
 */
export function pointerToChart(clientX, clientY) {
    const rect = document.getElementById('tv-chart-container').getBoundingClientRect();
    const x = clientX - rect.left;
    const y = clientY - rect.top;
    if (x < 0 || x > chart.timeScale().width() || y < 0 || y > chart.panes()[PRICE_PANE_INDEX].getHeight()) {
        return null;
    }

    const price = candleSeries.coordinateToPrice(y);
    const logical = chart.timeScale().coordinateToLogical(x);

    return price === null || logical === null ? null : { x, y, price, logical };
}

/**
 * Écart de prix qui correspond à un décalage de pixels vers le bas de l'écran, au niveau d'un prix donné
 * (négatif : le prix baisse vers le bas). Null si le graphique ne peut pas le calculer.
 */
export function pixelsToPriceOffset(price, pixels) {
    const y = candleSeries.priceToCoordinate(price);
    const shifted = y === null ? null : candleSeries.coordinateToPrice(y + pixels);

    return shifted === null ? null : shifted - price;
}

/**
 * Active ou suspend le défilement du graphique au glisser de la souris (suspendu pendant le déplacement d'un tracé).
 * La bibliothèque lit cette option à chaque mouvement : la changer à l'appui du bouton suffit.
 */
export function setChartScroll(enabled) {
    chart.applyOptions({ handleScroll: { pressedMouseMove: enabled } });
}

/**
 * Curseur au survol des tracés : resolver({ x, y }) renvoie le curseur CSS à afficher, ou null pour celui du graphique
 */
export function setDrawingCursorResolver(resolver) {
    trendLines.setCursorResolver(resolver);
}

/**
 * Aperçu de la ligne de tendance en cours de tracé : null pour le retirer, sinon { start, end }
 * (end : point survolé, null quand le curseur n'est pas sur une bougie)
 */
export function setTrendLinePreview(preview) {
    trendLines?.setPreview(preview);
}

/**
 * Ordonnée à l'écran d'un prix dans le panneau des prix, ou null si le graphique ne peut pas la calculer
 */
export function priceToCoordinate(price) {
    return candleSeries.priceToCoordinate(price);
}

/**
 * Position à l'écran { x, y } d'un point de ligne de tendance { time, price }, placé sur la bougie affichée qui
 * contient sa date (voir resolveAnchorTime). Null si le point précède l'historique ou si le graphique ne peut pas
 * calculer la position.
 */
export function pointToCoordinates(point) {
    const time = resolveAnchorTime(state.marketData[state.currentSymbol]?.candles ?? [], point.time);
    if (time === null) return null;

    const x = chart.timeScale().timeToCoordinate(time);
    const y = candleSeries.priceToCoordinate(point.price);

    return x === null || y === null ? null : { x, y };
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

    document.getElementById('legend-name').textContent = config.name;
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

    // Oscillateurs : valeur survolée, sinon dernière valeur de la série, sinon « -- » (historique trop court).
    // Les comparaisons à null (et non à 0) gardent les valeurs nulles, fréquentes pour le MACD.
    const lastOf = (series) => (series.length ? series[series.length - 1].value : null);
    const show = (id, value, decimals) => {
        document.getElementById(id).textContent = value === null ? '--' : value.toFixed(decimals);
    };
    show('legend-rsi', bar.rsi ?? lastOf(data.indicators.rsiSeries), 1);
    show('legend-macd', bar.macd ?? lastOf(data.indicators.macd), MACD_DECIMALS);
    show('legend-macd-signal', bar.macdSignal ?? lastOf(data.indicators.macdSignal), MACD_DECIMALS);
    show('legend-macd-histogram', bar.macdHistogram ?? lastOf(data.indicators.macdHistogram), MACD_DECIMALS);
}
