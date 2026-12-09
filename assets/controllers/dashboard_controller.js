import { Controller } from '@hotwired/stimulus';
import { addAlert, renderAlertsList } from '../dashboard/alerts.js';
import { destroyChart, drawChart, fitChart, initChart, showChartMessage } from '../dashboard/chart.js';
import { applyTimeframe, loadMarketData } from '../dashboard/market_data.js';
import { renderWatchlist, updateHeaderUI, updateTechnicalPanel } from '../dashboard/panels.js';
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

            applyTimeframe();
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

    // Niveaux de la stratégie : masqués, ordres en attente ou positions en cours
    document.querySelectorAll('input[name="strategy-levels"]').forEach((radio) => {
        radio.addEventListener('change', () => {
            state.strategyLevels = radio.value;
            renderActiveChart(false);
        });
    });

    // 4. Bouton Reset Zoom
    document.getElementById('reset-chart-btn').addEventListener('click', () => {
        fitChart();
    });

    // 5. Onglets du panneau inférieur (Positions / Ordres / Journal / Alertes)
    document.querySelectorAll('.bottom-tab-btn').forEach(btn => {
        btn.addEventListener('click', (e) => {
            const targetTab = e.currentTarget.getAttribute('data-tab');

            // Seules les classes d'état changent : les autres (dont whitespace-nowrap) restent celles du template
            document.querySelectorAll('.bottom-tab-btn').forEach(b => {
                const isActive = b === e.currentTarget;
                b.classList.toggle('text-white', isActive);
                b.classList.toggle('border-tv-blue', isActive);
                b.classList.toggle('text-tv-muted', !isActive);
                b.classList.toggle('hover:text-white', !isActive);
                b.classList.toggle('border-transparent', !isActive);
            });

            document.querySelectorAll('.bottom-tab-content').forEach(c => c.classList.add('hidden'));
            document.getElementById(`tab-${targetTab}`).classList.remove('hidden');
        });
    });

    // 6. Détail des lignes CORE, replié par défaut
    const coreToggle = document.getElementById('core-toggle');
    coreToggle?.addEventListener('click', () => {
        const isExpanded = coreToggle.getAttribute('aria-expanded') === 'true';
        coreToggle.setAttribute('aria-expanded', String(!isExpanded));
        coreToggle.querySelector('.core-toggle-icon').classList.toggle('rotate-90', !isExpanded);
        document.getElementById('core-details').classList.toggle('hidden', isExpanded);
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
    static values = { quotesUrl: String, levels: Object };

    connect() {
        this.abortController = new AbortController();

        resetState();
        state.levels = this.levelsValue;
        initChart();
        this.start(this.abortController.signal);
    }

    /**
     * Affiche le dashboard une fois les cours téléchargés
     */
    async start(signal) {
        showChartMessage('Chargement des cours…');
        try {
            await loadMarketData(this.quotesUrlValue, signal);
        } catch (error) {
            if (!signal.aborted) showChartMessage(error.message);
            return;
        }
        // La page a été quittée pendant le téléchargement
        if (signal.aborted) return;

        showChartMessage(null);
        renderWatchlist(selectAsset);
        renderActiveChart(true);
        renderAlertsList();
        bindUIEvents(signal);
    }

    disconnect() {
        this.abortController.abort();
        destroyChart();
    }
}
