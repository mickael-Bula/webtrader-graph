import { Controller } from '@hotwired/stimulus';
import { addAlert, renderAlertsList } from '../dashboard/alerts.js';
import { destroyChart, drawChart, fitChart, initChart, updateLastCandle } from '../dashboard/chart.js';
import { initAllMarketData } from '../dashboard/market_data.js';
import { renderPositionsTable, renderWatchlist, updateHeaderUI, updateTechnicalPanel } from '../dashboard/panels.js';
import { calculateRiskReward, initPositionSimulator } from '../dashboard/simulator.js';
import { ASSETS_CONFIG, resetState, state } from '../dashboard/state.js';

/**
 * Affiche l'actif et l'unité de temps sélectionnés dans le graphique et les panneaux
 */
function renderActiveChart(fitContent = true) {
    const candles = state.marketData[state.currentSymbol]?.candles;
    if (!candles) return;

    drawChart(fitContent);
    updateHeaderUI();
    updateTechnicalPanel();
    initPositionSimulator(candles[candles.length - 1].close, ASSETS_CONFIG[state.currentSymbol].decimals);
}

/**
 * Change l'actif affiché
 */
function selectAsset(symbol) {
    state.currentSymbol = symbol;
    renderWatchlist(selectAsset);
    renderActiveChart(true);
}

/**
 * Simulation fluide des ticks en temps réel (toutes les 1.8 secondes)
 */
function startRealtimeSimulation() {
    return setInterval(() => {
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
            if (symbol === state.currentSymbol) {
                updateLastCandle(lastCandle);
                updateHeaderUI();
            }
        });

        renderWatchlist(selectAsset);
        renderPositionsTable(selectAsset);
    }, 1800);
}

/**
 * Initialisation des écouteurs d'événements UI
 */
function bindUIEvents(signal) {
    // 1. Sélecteur d'actif dans l'en-tête
    document.getElementById('asset-selector').addEventListener('change', (e) => {
        selectAsset(e.target.value);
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
    }, { signal });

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
        fitChart();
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

        addAlert(symbol, condition, target);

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

/* stimulusFetch: 'lazy' */
/**
 * Démarre le dashboard à l'affichage de la page et le nettoie quand Turbo la quitte
 */
export default class extends Controller {
    connect() {
        this.abortController = new AbortController();

        resetState();
        initAllMarketData();
        initChart();
        renderWatchlist(selectAsset);
        renderActiveChart(true);
        renderPositionsTable(selectAsset);
        renderAlertsList();
        bindUIEvents(this.abortController.signal);
        this.simulation = startRealtimeSimulation();
    }

    disconnect() {
        clearInterval(this.simulation);
        this.abortController.abort();
        destroyChart();
    }
}
