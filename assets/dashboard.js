/**
 * Configuration des actifs disponibles dans le terminal
 * Prix cohérents avec le contexte de marché (fin 2026, incluant le split par 200 du LQQ)
 */
const ASSETS_CONFIG = {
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
const PORTFOLIO_POSITIONS = [
    { symbol: 'LQQ.PA', name: 'Amundi Nasdaq-100 2x', qty: 450, pru: 8.65 },
    { symbol: 'PUST.PA', name: 'Amundi PEA Nasdaq-100', qty: 85, pru: 74.20 }
];

/**
 * Alertes de prix actives initiales
 */
let PRICE_ALERTS = [
    { id: 1, symbol: 'LQQ.PA', condition: 'above', target: 11.00, active: true },
    { id: 2, symbol: 'PUST.PA', condition: 'below', target: 85.00, active: true }
];

// État global de l'application
let state = {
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
};

// Références instances TradingView Lightweight Charts
let chart = null;
let candleSeries = null;
let volumeSeries = null;
let sma20Series = null;
let sma50Series = null;
let bbUpperSeries = null;
let bbLowerSeries = null;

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
 * Calcul des indicateurs techniques : SMA 20, SMA 50, Bandes de Bollinger et RSI(14)
 */
function calculateIndicators(candles) {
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

/**
 * Initialisation des données de marché pour tous les actifs
 */
function initAllMarketData() {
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

/**
 * Initialisation du graphique TradingView Lightweight Charts
 */
function initChart() {
    const container = document.getElementById('tv-chart-container');

    chart = LightweightCharts.createChart(container, {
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
            mode: LightweightCharts.CrosshairMode.Normal,
            vertLine: {
                color: '#787B86',
                width: 1,
                style: LightweightCharts.LineStyle.Dashed,
                labelBackgroundColor: '#2A2E39',
            },
            horzLine: {
                color: '#787B86',
                width: 1,
                style: LightweightCharts.LineStyle.Dashed,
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
            timeVisible: true,
            secondsVisible: false,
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
    candleSeries = chart.addCandlestickSeries({
        upColor: '#089981',
        downColor: '#F23645',
        borderVisible: false,
        wickUpColor: '#089981',
        wickDownColor: '#F23645',
    });

    // 2. Série Histogramme des Volumes (intégrée en bas)
    volumeSeries = chart.addHistogramSeries({
        priceFormat: { type: 'volume' },
        priceScaleId: '', // Échelle séparée superposée
    });
    volumeSeries.priceScale().applyOptions({
        scaleMargins: {
            top: 0.82, // Occupe les 18% inférieurs du graphique
            bottom: 0,
        },
    });

    // 3. Courbe SMA 20
    sma20Series = chart.addLineSeries({
        color: '#2962FF',
        lineWidth: 2,
        crosshairMarkerVisible: false,
        priceLineVisible: false,
        lastValueVisible: false,
    });

    // 4. Courbe SMA 50
    sma50Series = chart.addLineSeries({
        color: '#F59E0B',
        lineWidth: 2,
        crosshairMarkerVisible: false,
        priceLineVisible: false,
        lastValueVisible: false,
    });

    // 5. Bandes de Bollinger (Supérieure & Inférieure)
    bbUpperSeries = chart.addLineSeries({
        color: 'rgba(156, 39, 176, 0.75)',
        lineWidth: 1,
        lineStyle: LightweightCharts.LineStyle.Dotted,
        crosshairMarkerVisible: false,
        priceLineVisible: false,
        lastValueVisible: false,
    });

    bbLowerSeries = chart.addLineSeries({
        color: 'rgba(156, 39, 176, 0.75)',
        lineWidth: 1,
        lineStyle: LightweightCharts.LineStyle.Dotted,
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
    const resizeObserver = new ResizeObserver(entries => {
        if (entries.length === 0 || entries[0].target !== container) return;
        const { width, height } = entries[0].contentRect;
        if (width > 0 && height > 0) {
            chart.applyOptions({ width, height });
        }
    });
    resizeObserver.observe(container);
}

/**
 * Met à jour le contenu du graphique avec l'actif et l'unité de temps sélectionnés
 */
function renderActiveChart(fitContent = true) {
    const symbol = state.currentSymbol;
    const data = state.marketData[symbol];
    const config = ASSETS_CONFIG[symbol];
    if (!data) return;

    // Injection des bougies
    candleSeries.setData(data.candles);

    // Injection des volumes colorés selon le sens de la bougie
    const volumes = data.candles.map(c => ({
        time: c.time,
        value: c.volume,
        color: c.close >= c.open ? 'rgba(8, 153, 129, 0.35)' : 'rgba(242, 54, 69, 0.35)'
    }));
    volumeSeries.setData(volumes);

    // Injection conditionnelle des indicateurs techniques
    sma20Series.setData(state.indicators.sma20 ? data.indicators.sma20 : []);
    sma50Series.setData(state.indicators.sma50 ? data.indicators.sma50 : []);
    bbUpperSeries.setData(state.indicators.bb ? data.indicators.bbUpper : []);
    bbLowerSeries.setData(state.indicators.bb ? data.indicators.bbLower : []);

    // Visibilité des légendes indicateurs
    document.getElementById('legend-sma20-wrap').classList.toggle('hidden', !state.indicators.sma20);
    document.getElementById('legend-sma50-wrap').classList.toggle('hidden', !state.indicators.sma50);
    document.getElementById('legend-bb-wrap').classList.toggle('hidden', !state.indicators.bb);

    if (fitContent) {
        chart.timeScale().fitContent();
    }

    // Mise à jour de la légende sur la dernière bougie
    const lastCandle = data.candles[data.candles.length - 1];
    updateOHLCLegend(lastCandle);

    // Mise à jour de l'en-tête, de l'analyse technique et du simulateur
    updateHeaderUI();
    updateTechnicalPanel();
    initPositionSimulator(lastCandle.close, config.decimals);
}

/**
 * Met à jour la légende OHLCV en haut à gauche du graphique
 */
function updateOHLCLegend(bar) {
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

/**
 * Met à jour les informations de prix en grand dans la barre supérieure
 */
function updateHeaderUI() {
    const symbol = state.currentSymbol;
    const config = ASSETS_CONFIG[symbol];
    const quote = state.latestQuotes[symbol];
    if (!quote) return;

    document.getElementById('asset-selector').value = symbol;
    document.getElementById('header-price').textContent = quote.price.toFixed(config.decimals);
    document.getElementById('header-currency').textContent = config.currency;

    const isPos = quote.change >= 0;
    const badge = document.getElementById('header-change-badge');
    badge.className = `flex items-center gap-1 px-2 py-0.5 rounded-md text-xs font-semibold tabular-nums transition-colors ${
        isPos ? 'bg-tv-green/15 text-tv-green' : 'bg-tv-red/15 text-tv-red'
    }`;

    document.getElementById('header-change-val').textContent = `${isPos ? '+' : ''}${quote.change.toFixed(config.decimals)}`;
    document.getElementById('header-change-pct').textContent = `(${isPos ? '+' : ''}${quote.changePct.toFixed(2)}%)`;
}

/**
 * Génère et met à jour la Watchlist dans le panneau latéral droit
 */
function renderWatchlist() {
    const container = document.getElementById('watchlist-container');
    container.innerHTML = '';

    Object.keys(ASSETS_CONFIG).forEach(symbol => {
        const config = ASSETS_CONFIG[symbol];
        const quote = state.latestQuotes[symbol];
        const isSelected = symbol === state.currentSymbol;
        const isPos = quote.changePct >= 0;

        const row = document.createElement('button');
        row.type = 'button';
        row.className = `w-full grid grid-cols-12 items-center px-4 py-2.5 text-left transition-colors cursor-pointer ${
            isSelected ? 'bg-tv-blue/10 border-l-2 border-tv-blue' : 'hover:bg-tv-hover border-l-2 border-transparent'
        }`;

        row.innerHTML = `
            <div class="col-span-5 pr-1">
                <div class="font-bold text-xs text-white flex items-center gap-1.5">
                    <span>${config.symbol}</span>
                </div>
                <div class="text-[10px] text-tv-muted truncate">${config.name}</div>
            </div>
            <div class="col-span-4 text-right font-mono text-xs font-semibold text-white tabular-nums">
                ${quote.price.toFixed(config.decimals)} <span class="text-[10px] text-tv-muted font-sans">${config.currencySymbol}</span>
            </div>
            <div class="col-span-3 flex justify-end">
                <span class="px-1.5 py-0.5 rounded text-[11px] font-semibold font-mono tabular-nums ${
                    isPos ? 'bg-tv-green/15 text-tv-green' : 'bg-tv-red/15 text-tv-red'
                }">
                    ${isPos ? '+' : ''}${quote.changePct.toFixed(2)}%
                </span>
            </div>
        `;

        row.addEventListener('click', () => {
            if (state.currentSymbol !== symbol) {
                state.currentSymbol = symbol;
                renderWatchlist();
                renderActiveChart(true);
            }
        });

        container.appendChild(row);
    });
}

/**
 * Met à jour le panneau "Niveaux & Analyse Technique" (RSI, Supports, Résistances)
 */
function updateTechnicalPanel() {
    const symbol = state.currentSymbol;
    const config = ASSETS_CONFIG[symbol];
    const data = state.marketData[symbol];
    const quote = state.latestQuotes[symbol];
    const rsi = data.indicators.rsi;

    // RSI Visuel
    document.getElementById('rsi-value').textContent = rsi.toFixed(1);
    const rsiBar = document.getElementById('rsi-bar-fill');
    const rsiStatus = document.getElementById('rsi-status-text');
    rsiBar.style.width = `${Math.min(100, Math.max(0, rsi))}%`;

    if (rsi >= 70) {
        rsiBar.className = 'h-full bg-tv-red rounded-full transition-all duration-300';
        rsiStatus.textContent = 'Surachat';
        rsiStatus.className = 'text-[11px] font-semibold text-tv-red';
    } else if (rsi <= 30) {
        rsiBar.className = 'h-full bg-tv-green rounded-full transition-all duration-300';
        rsiStatus.textContent = 'Survente';
        rsiStatus.className = 'text-[11px] font-semibold text-tv-green';
    } else {
        rsiBar.className = 'h-full bg-tv-blue rounded-full transition-all duration-300';
        rsiStatus.textContent = 'Neutre';
        rsiStatus.className = 'text-[11px] font-medium text-tv-text';
    }

    // Calcul des plus hauts/bas récents (20 dernières bougies) pour Support / Résistance
    const recent = data.candles.slice(-20);
    const resistance = Math.max(...recent.map(c => c.high));
    const support = Math.min(...recent.map(c => c.low));

    document.getElementById('tech-resistance').textContent = `${resistance.toFixed(config.decimals)} ${config.currencySymbol}`;
    document.getElementById('tech-support').textContent = `${support.toFixed(config.decimals)} ${config.currencySymbol}`;
    document.getElementById('tech-volatility').textContent = `${(config.volatilityAnnual * 100).toFixed(1)} %`;
    document.getElementById('tech-range').textContent = `${quote.low.toFixed(config.decimals)} - ${quote.high.toFixed(config.decimals)}`;

    // Signal global basé sur SMA 20 et RSI
    const lastSma20 = data.indicators.sma20[data.indicators.sma20.length - 1]?.value || quote.price;
    const badge = document.getElementById('tech-badge-signal');
    if (quote.price > lastSma20 && rsi < 70) {
        badge.textContent = 'Achat';
        badge.className = 'px-2 py-0.5 rounded text-[10px] font-bold uppercase bg-tv-green/15 text-tv-green';
    } else if (quote.price < lastSma20 && rsi > 30) {
        badge.textContent = 'Vente';
        badge.className = 'px-2 py-0.5 rounded text-[10px] font-bold uppercase bg-tv-red/15 text-tv-red';
    } else {
        badge.textContent = 'Neutre';
        badge.className = 'px-2 py-0.5 rounded text-[10px] font-bold uppercase bg-tv-hover text-tv-muted';
    }
}

/**
 * Initialise et calcule le Simulateur de Position (Ratio Risque / Récompense)
 */
function initPositionSimulator(currentPrice, decimals) {
    const entryInput = document.getElementById('sim-entry');
    const slInput = document.getElementById('sim-sl');
    const tpInput = document.getElementById('sim-tp');

    // Pré-remplissage intelligent (-3% SL, +7.5% TP)
    entryInput.value = currentPrice.toFixed(decimals);
    slInput.value = (currentPrice * 0.97).toFixed(decimals);
    tpInput.value = (currentPrice * 1.075).toFixed(decimals);

    calculateRiskReward();
}

function calculateRiskReward() {
    const entry = parseFloat(document.getElementById('sim-entry').value) || 0;
    const sl = parseFloat(document.getElementById('sim-sl').value) || 0;
    const tp = parseFloat(document.getElementById('sim-tp').value) || 0;

    if (entry <= 0 || sl <= 0 || tp <= 0 || entry === sl) return;

    const risk = Math.abs(entry - sl);
    const reward = Math.abs(tp - entry);
    const rr = reward / risk;

    const riskPct = ((sl - entry) / entry) * 100;
    const rewardPct = ((tp - entry) / entry) * 100;

    document.getElementById('sim-rr-badge').textContent = `1 : ${rr.toFixed(2)}`;
    document.getElementById('sim-risk-pct').textContent = `${riskPct.toFixed(2)}%`;
    document.getElementById('sim-reward-pct').textContent = `${rewardPct >= 0 ? '+' : ''}${rewardPct.toFixed(2)}%`;

    const totalSpan = risk + reward;
    const riskWidth = Math.min(85, Math.max(15, (risk / totalSpan) * 100));
    document.getElementById('sim-risk-bar').style.width = `${riskWidth}%`;
    document.getElementById('sim-reward-bar').style.width = `${100 - riskWidth}%`;
}

/**
 * Met à jour le tableau des "Positions en cours" (Panneau inférieur)
 */
function renderPositionsTable() {
    const tbody = document.getElementById('positions-tbody');
    tbody.innerHTML = '';

    let totalVal = 0;
    let totalCost = 0;

    PORTFOLIO_POSITIONS.forEach(pos => {
        const quote = state.latestQuotes[pos.symbol];
        const config = ASSETS_CONFIG[pos.symbol];
        const currentPrice = quote.price;
        const val = pos.qty * currentPrice;
        const cost = pos.qty * pos.pru;
        const pnl = val - cost;
        const pnlPct = (pnl / cost) * 100;
        const isPos = pnl >= 0;

        totalVal += val;
        totalCost += cost;

        const tr = document.createElement('tr');
        tr.className = 'hover:bg-tv-hover/60 transition-colors cursor-pointer';
        tr.innerHTML = `
            <td class="py-2.5 px-4">
                <div class="font-bold text-white">${pos.symbol}</div>
                <div class="text-[10px] text-tv-muted font-sans">${pos.name}</div>
            </td>
            <td class="py-2.5 px-3 text-right text-tv-text">${pos.qty}</td>
            <td class="py-2.5 px-3 text-right text-tv-muted">${pos.pru.toFixed(config.decimals)} €</td>
            <td class="py-2.5 px-3 text-right font-semibold text-white">${currentPrice.toFixed(config.decimals)} €</td>
            <td class="py-2.5 px-3 text-right font-semibold text-white">${val.toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} €</td>
            <td class="py-2.5 px-4 text-right font-semibold ${isPos ? 'text-tv-green' : 'text-tv-red'}">
                ${isPos ? '+' : ''}${pnl.toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} €
                <span class="text-[10px] ml-1">(${isPos ? '+' : ''}${pnlPct.toFixed(2)}%)</span>
            </td>
        `;

        tr.addEventListener('click', () => {
            state.currentSymbol = pos.symbol;
            renderWatchlist();
            renderActiveChart(true);
        });

        tbody.appendChild(tr);
    });

    // Résumé global dans la barre d'onglets
    const totalPnl = totalVal - totalCost;
    const totalPnlPct = (totalPnl / totalCost) * 100;
    const isTotalPos = totalPnl >= 0;

    document.getElementById('portfolio-total-val').textContent = `${totalVal.toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} €`;
    const pnlEl = document.getElementById('portfolio-total-pnl');
    pnlEl.textContent = `${isTotalPos ? '+' : ''}${totalPnl.toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} € (${isTotalPos ? '+' : ''}${totalPnlPct.toFixed(2)}%)`;
    pnlEl.className = `tabular-nums ${isTotalPos ? 'text-tv-green' : 'text-tv-red'}`;
}

/**
 * Affiche la liste des alertes de prix actives
 */
function renderAlertsList() {
    const container = document.getElementById('alerts-list');
    container.innerHTML = '';
    document.getElementById('alerts-count-badge').textContent = PRICE_ALERTS.length;

    if (PRICE_ALERTS.length === 0) {
        container.innerHTML = `<div class="col-span-2 text-center py-4 text-xs text-tv-muted">Aucune alerte active. Créez une alerte ci-dessus.</div>`;
        return;
    }

    PRICE_ALERTS.forEach(alert => {
        const config = ASSETS_CONFIG[alert.symbol];
        const condLabel = alert.condition === 'above' ? 'Franchit ≥' : 'Casse ≤';
        const card = document.createElement('div');
        card.className = 'flex items-center justify-between bg-tv-bg border border-tv-border rounded-lg px-3 py-2 text-xs';
        card.innerHTML = `
            <div class="flex items-center gap-2.5">
                <span class="w-2 h-2 rounded-full bg-tv-amber"></span>
                <div>
                    <span class="font-bold text-white">${alert.symbol}</span>
                    <span class="text-tv-muted mx-1.5">${condLabel}</span>
                    <span class="font-mono font-semibold text-white tabular-nums">${alert.target.toFixed(config.decimals)} ${config.currencySymbol}</span>
                </div>
            </div>
            <button data-id="${alert.id}" class="delete-alert-btn text-tv-muted hover:text-tv-red p-1 transition-colors" title="Supprimer l'alerte">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        `;
        container.appendChild(card);
    });

    document.querySelectorAll('.delete-alert-btn').forEach(btn => {
        btn.addEventListener('click', (e) => {
            const id = Number(e.currentTarget.getAttribute('data-id'));
            PRICE_ALERTS = PRICE_ALERTS.filter(a => a.id !== id);
            renderAlertsList();
        });
    });
}

/**
 * Simulation fluide des ticks en temps réel (toutes les 1.8 secondes)
 */
function startRealtimeSimulation() {
    setInterval(() => {
        if (!state.isLive) return;

        Object.keys(ASSETS_CONFIG).forEach(symbol => {
            const config = ASSETS_CONFIG[symbol];
            const data = state.marketData[symbol];
            const lastCandle = data.candles[data.candles.length - 1];

            // Micro-variation réaliste proportionnelle à la volatilité
            const stepVol = (config.volatilityAnnual / 252) * 0.08;
            const deltaPct = (Math.random() - 0.495) * stepVol;
            const newClose = Number((lastCandle.close * (1 + deltaPct)).toFixed(config.decimals));

            lastCandle.close = newClose;
            if (newClose > lastCandle.high) lastCandle.high = newClose;
            if (newClose < lastCandle.low) lastCandle.low = newClose;
            lastCandle.volume += Math.round(Math.random() * (config.baseVolume * 0.004));

            // Mise à jour du quote
            const prevClose = state.latestQuotes[symbol].prevClose;
            state.latestQuotes[symbol] = {
                price: newClose,
                prevClose: prevClose,
                change: newClose - prevClose,
                changePct: ((newClose - prevClose) / prevClose) * 100,
                high: lastCandle.high,
                low: lastCandle.low,
                volume: lastCandle.volume
            };

            // Si c'est l'actif actuellement affiché sur le graphique, mise à jour live de la bougie
            if (symbol === state.currentSymbol && candleSeries && volumeSeries) {
                candleSeries.update(lastCandle);
                volumeSeries.update({
                    time: lastCandle.time,
                    value: lastCandle.volume,
                    color: lastCandle.close >= lastCandle.open ? 'rgba(8, 153, 129, 0.35)' : 'rgba(242, 54, 69, 0.35)'
                });
                updateHeaderUI();
                updateOHLCLegend(lastCandle);
            }
        });

        renderWatchlist();
        renderPositionsTable();
    }, 1800);
}

/**
 * Utilitaire de formatage compact des volumes (ex: 1.45M, 240K)
 */
function formatCompactNumber(num) {
    if (num >= 1_000_000) return (num / 1_000_000).toFixed(2) + 'M';
    if (num >= 1_000) return (num / 1_000).toFixed(1) + 'K';
    return num.toString();
}

/**
 * Initialisation des écouteurs d'événements UI
 */
function bindUIEvents() {
    // 1. Sélecteur d'actif dans l'en-tête
    document.getElementById('asset-selector').addEventListener('change', (e) => {
        state.currentSymbol = e.target.value;
        renderWatchlist();
        renderActiveChart(true);
    });

    // 2. Sélecteur d'unité de temps (1J, 1S, 1M)
    document.querySelectorAll('.tf-btn').forEach(btn => {
        btn.addEventListener('click', (e) => {
            const newTf = e.currentTarget.getAttribute('data-tf');
            if (state.timeframe === newTf) return;

            state.timeframe = newTf;
            document.querySelectorAll('.tf-btn').forEach(b => {
                b.className = 'tf-btn px-2.5 py-1 text-xs font-semibold rounded-md text-tv-muted hover:text-white transition-all';
            });
            e.currentTarget.className = 'tf-btn px-2.5 py-1 text-xs font-semibold rounded-md bg-tv-blue text-white transition-all';

            // Regénération des données sur la nouvelle unité de temps
            initAllMarketData();
            renderActiveChart(true);
        });
    });

    // 3. Menu déroulant des indicateurs techniques
    const indBtn = document.getElementById('toggle-indicators-btn');
    const indMenu = document.getElementById('indicators-menu');
    indBtn.addEventListener('click', (e) => {
        e.stopPropagation();
        indMenu.classList.toggle('hidden');
    });

    document.addEventListener('click', (e) => {
        if (!document.getElementById('indicators-dropdown-container').contains(e.target)) {
            indMenu.classList.add('hidden');
        }
    });

    const updateIndicatorState = () => {
        state.indicators.sma20 = document.getElementById('chk-sma20').checked;
        state.indicators.sma50 = document.getElementById('chk-sma50').checked;
        state.indicators.bb = document.getElementById('chk-bb').checked;

        const count = [state.indicators.sma20, state.indicators.sma50, state.indicators.bb].filter(Boolean).length;
        document.getElementById('active-ind-count').textContent = count;

        renderActiveChart(false);
    };

    document.getElementById('chk-sma20').addEventListener('change', updateIndicatorState);
    document.getElementById('chk-sma50').addEventListener('change', updateIndicatorState);
    document.getElementById('chk-bb').addEventListener('change', updateIndicatorState);

    // 4. Bouton Reset Zoom
    document.getElementById('reset-chart-btn').addEventListener('click', () => {
        if (chart) chart.timeScale().fitContent();
    });

    // 5. Bouton Flux Temps Réel (Pause/Play)
    document.getElementById('toggle-live-btn').addEventListener('click', () => {
        state.isLive = !state.isLive;
        const btn = document.getElementById('toggle-live-btn');
        const dot = document.getElementById('live-indicator-dot');
        if (state.isLive) {
            btn.className = 'flex items-center gap-1.5 bg-tv-green/10 border border-tv-green/30 text-tv-green px-2.5 py-1.5 rounded-lg text-xs font-medium hover:bg-tv-green/20 transition-colors';
            dot.className = 'w-2 h-2 rounded-full bg-tv-green live-dot';
            btn.querySelector('span:last-child').textContent = 'Marché Ouvert';
        } else {
            btn.className = 'flex items-center gap-1.5 bg-tv-hover border border-tv-border text-tv-muted px-2.5 py-1.5 rounded-lg text-xs font-medium hover:text-white transition-colors';
            dot.className = 'w-2 h-2 rounded-full bg-tv-muted';
            btn.querySelector('span:last-child').textContent = 'Flux en Pause';
        }
    });

    // 6. Onglets du panneau inférieur (Positions / Alertes)
    document.querySelectorAll('.bottom-tab-btn').forEach(btn => {
        btn.addEventListener('click', (e) => {
            const targetTab = e.currentTarget.getAttribute('data-tab');

            document.querySelectorAll('.bottom-tab-btn').forEach(b => {
                b.className = 'bottom-tab-btn px-3 py-2.5 text-xs font-semibold text-tv-muted hover:text-white border-b-2 border-transparent transition-colors flex items-center gap-2';
            });
            e.currentTarget.className = 'bottom-tab-btn px-3 py-2.5 text-xs font-semibold text-white border-b-2 border-tv-blue transition-colors flex items-center gap-2';

            document.querySelectorAll('.bottom-tab-content').forEach(c => c.classList.add('hidden'));
            document.getElementById(`tab-${targetTab}`).classList.remove('hidden');
        });
    });

    // 7. Formulaire d'ajout d'alerte
    document.getElementById('add-alert-form').addEventListener('submit', (e) => {
        e.preventDefault();
        const symbol = document.getElementById('alert-symbol').value;
        const condition = document.getElementById('alert-condition').value;
        const target = parseFloat(document.getElementById('alert-price').value);

        if (!target || target <= 0) return;

        PRICE_ALERTS.unshift({
            id: Date.now(),
            symbol,
            condition,
            target,
            active: true
        });

        document.getElementById('alert-price').value = '';
        renderAlertsList();

        const feedback = document.getElementById('alert-feedback');
        feedback.classList.remove('hidden');
        setTimeout(() => feedback.classList.add('hidden'), 2200);
    });

    // 8. Écouteurs du simulateur de position (Entrée, SL, TP)
    ['sim-entry', 'sim-sl', 'sim-tp'].forEach(id => {
        document.getElementById(id).addEventListener('input', calculateRiskReward);
    });
}

// ==================== DÉMARRAGE DE L'APPLICATION ====================
window.addEventListener('DOMContentLoaded', () => {
    initAllMarketData();
    initChart();
    renderWatchlist();
    renderActiveChart(true);
    renderPositionsTable();
    renderAlertsList();
    bindUIEvents();
    startRealtimeSimulation();
});
