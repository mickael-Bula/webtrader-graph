import { Controller } from '@hotwired/stimulus';
import {
    destroyChart,
    drawChart,
    fitChart,
    initChart,
    pixelsToPriceOffset,
    pointerToChart,
    pointToCoordinates,
    priceToCoordinate,
    refreshUserDrawings,
    setChartScroll,
    setDrawingCursorResolver,
    setTrendLinePreview,
    showChartMessage,
    subscribePriceClick,
    subscribePriceHover,
} from '../dashboard/chart.js';
import { selectStrategyView, syncActiveStrategy } from '../dashboard/active_strategy.js';
import { buildColorMenu, isColorMenuOpen, isInsideColorMenu, setColorMenuOpen, syncColorMenu } from '../dashboard/color_menu.js';
import { confirmWithDialog } from '../confirm_dialog.js';
import {
    archiveDrawings,
    createHorizontalLine,
    createTrendLine,
    dragDelta,
    drawingColor,
    drawingWidth,
    duplicateDrawing,
    findDrawingAt,
    isExtended,
    loadDrawings,
    moveDrawing,
    pickDrawingPart,
    removeDrawing,
    setDrawingColor,
    setDrawingWidth,
    toggleExtension,
} from '../dashboard/drawings.js';
import { isConverted } from '../dashboard/currency.js';
import { createDrawingsStore } from '../dashboard/drawings_store.js';
import { applyTimeframe, loadMarketData, refreshMarketData } from '../dashboard/market_data.js';
import { renderWatchlist, updateHeaderUI } from '../dashboard/panels.js';
import { ASSETS_CONFIG, countActiveIndicators, resetState, state } from '../dashboard/state.js';

// Classes du bouton d'un outil de tracé, selon qu'il est actif ou non
const TOOL_ACTIVE_CLASSES = ['bg-tv-blue', 'border-tv-blue', 'text-white'];
const TOOL_IDLE_CLASSES = ['bg-tv-panel/90', 'border-tv-border', 'text-tv-muted'];

// Décalage, en pixels vers le bas, d'une copie de tracé par rapport à l'original : visible et facile à attraper
const DUPLICATE_OFFSET_PX = 20;

// Curseur au survol d'un tracé, sans outil actif, selon la partie survolée (voir pickDrawingPart)
const DRAWING_CURSORS = {
    horizontal: 'ns-resize', // un support ou une résistance ne se déplace qu'en prix
    line: 'move', // toute la ligne de tendance
    start: 'pointer', // une poignée
    end: 'pointer',
};

/**
 * Affiche l'actif et l'unité de temps sélectionnés dans le graphique et les panneaux
 */
function renderActiveChart(fitContent = true) {
    const candles = state.marketData[state.currentSymbol]?.candles;
    if (!candles) return;

    drawChart(fitContent);
    updateHeaderUI();
}

/**
 * Aligne les cases et le badge du menu Indicateurs sur l'état (source de vérité : DEFAULT_INDICATORS)
 */
function syncIndicatorMenu() {
    for (const [name, active] of Object.entries(state.indicators)) {
        document.getElementById(`chk-${name}`).checked = active;
    }
    document.getElementById('active-ind-count').textContent = countActiveIndicators(state.indicators);
}

/**
 * Le lien vers la page Horizons ouvre l'actif affiché ; la page choisit le CAC s'il n'y est pas proposé
 */
function syncHorizonsLink() {
    const link = document.getElementById('horizons-link');
    if (link) link.search = new URLSearchParams({ symbol: state.currentSymbol }).toString();
}

/**
 * Change l'actif affiché
 */
function selectAsset(symbol) {
    state.currentSymbol = symbol;
    // La sélection d'un tracé ne vaut que pour l'actif où il a été tracé
    state.selectedDrawingId = null;
    syncHorizonsLink();
    syncDrawingButtons();
    renderWatchlist(selectAsset);
    renderActiveChart(true);
}

/**
 * Stockage du navigateur, où étaient conservés les tracés avant leur enregistrement en base, ou null s'il est
 * désactivé (son accès lève alors une exception) : il n'y a alors rien à reprendre
 */
function browserStorage() {
    try {
        return window.localStorage;
    } catch {
        return null;
    }
}

/**
 * Ligne sélectionnée de l'actif affiché, ou null
 */
function selectedDrawing() {
    return (state.drawings[state.currentSymbol] ?? []).find((drawing) => drawing.id === state.selectedDrawingId) ?? null;
}

/**
 * Boutons qui agissent sur la ligne sélectionnée : « Dupliquer » et « Couleur et épaisseur » sont actifs dès qu'une ligne est
 * sélectionnée (la palette se ferme sinon) ; les deux boutons de prolongement, seulement pour une ligne de tendance,
 * en bleu quand elle est prolongée de ce côté. Les outils de tracé sont désactivés quand l'actif est converti en
 * euros : les tracés sont enregistrés en dollars.
 */
function syncDrawingButtons() {
    document.querySelectorAll('[data-drawing-tool]').forEach((button) => {
        button.disabled = isConverted(state.currentSymbol);
    });

    const drawing = selectedDrawing();
    const duplicateButton = document.getElementById('duplicate-drawing-btn');
    if (duplicateButton) duplicateButton.disabled = drawing === null;
    syncColorMenu(drawing === null ? null : { color: drawingColor(drawing), width: drawingWidth(drawing) });

    document.querySelectorAll('[data-drawing-extension]').forEach((button) => {
        const isTrend = drawing?.type === 'trend';
        const isActive = isTrend && isExtended(drawing, button.dataset.drawingExtension);
        button.disabled = !isTrend;
        button.setAttribute('aria-pressed', String(isActive));
        TOOL_ACTIVE_CLASSES.forEach((name) => button.classList.toggle(name, isActive));
        TOOL_IDLE_CLASSES.forEach((name) => button.classList.toggle(name, !isActive));
    });
}

/**
 * La touche vise un champ de saisie ou une modale ouverte : elle ne s'adresse pas au graphique
 */
function isTypingOrInDialog(event) {
    const target = event.target;
    const isEditable = target instanceof HTMLElement
        && (target.isContentEditable || target.closest('input, textarea, select') !== null);

    return isEditable || document.querySelector('dialog[open]') !== null;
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
        state.indicators.rsi = document.getElementById('chk-rsi').checked;
        state.indicators.macd = document.getElementById('chk-macd').checked;

        syncIndicatorMenu();
        renderActiveChart(false);
    };

    document.getElementById('chk-sma20').addEventListener('change', updateIndicatorState);
    document.getElementById('chk-sma50').addEventListener('change', updateIndicatorState);
    document.getElementById('chk-bb').addEventListener('change', updateIndicatorState);
    document.getElementById('chk-rsi').addEventListener('change', updateIndicatorState);
    document.getElementById('chk-macd').addEventListener('change', updateIndicatorState);

    // Niveaux de la stratégie : masqués, ordres en attente ou positions en cours
    document.querySelectorAll('input[name="strategy-levels"]').forEach((radio) => {
        radio.addEventListener('change', () => {
            state.strategyLevels = radio.value;
            syncActiveStrategy(state.strategyLevels);
            renderActiveChart(false);
        });
    });

    // Switch de la card « Stratégie active » : positions en cours ou ordres en attente, graphique compris
    document.querySelectorAll('input[name="active-strategy-view"]').forEach((toggle) => {
        toggle.addEventListener('change', () => selectStrategyView(toggle.value));
    });

    // 4. Bouton Reset Zoom
    document.getElementById('reset-chart-btn').addEventListener('click', () => {
        fitChart();
    });
}

/* stimulusFetch: 'lazy' */
/**
 * Démarre le dashboard à l'affichage de la page et le nettoie quand Turbo la quitte
 */
export default class extends Controller {
    static values = { quotesUrl: String, drawingsUrl: String, drawingsToken: String };
    static targets = ['levels', 'tool', 'currency', 'drawingsError', 'drawingsErrorText'];

    connect() {
        this.abortController = new AbortController();
        this.chartReady = false;
        this.activeTool = null;
        // Premier point de la ligne de tendance en cours de tracé : { symbol, point }, ou null
        this.trendStart = null;
        // Tracé en cours de déplacement à la souris (voir startDrag), ou null
        this.drag = null;
        this.storage = browserStorage();
        this.drawingsStore = createDrawingsStore({
            urlTemplate: this.drawingsUrlValue,
            token: this.drawingsTokenValue,
            onError: (message, symbol) => this.showDrawingsError(message, symbol),
        });
        // Actifs dont les tracés affichés viennent du navigateur et ne sont pas encore en base
        this.symbolsToImport = new Set();
        // Actif concerné par le message d'erreur affiché, ou null
        this.drawingsErrorSymbol = null;

        resetState();
        state.levels = this.hasLevelsTarget ? JSON.parse(this.levelsTarget.dataset.levels) : {};
        for (const symbol of Object.keys(ASSETS_CONFIG)) {
            state.drawings[symbol] = [];
        }
        syncHorizonsLink();
        syncIndicatorMenu();
        this.syncStrategyLevels();
        initChart();
        subscribePriceClick((click) => this.handleChartClick(click));
        subscribePriceHover((point) => this.previewTrendLine(point));
        setDrawingCursorResolver((position) => this.drawingCursorAt(position));
        this.trackPanelSubmissions(this.abortController.signal);
        this.trackKeyboard(this.abortController.signal);
        this.trackDrawingDrag(this.abortController.signal);
        this.trackColorMenu(this.abortController.signal);
        this.start(this.abortController.signal);
    }

    /**
     * Active ou désactive un outil de tracé (horizontal : support ou résistance ; trend : ligne de tendance ;
     * eraser : gomme). Un seul outil est actif à la fois.
     */
    toggleTool({ params: { tool } }) {
        this.setActiveTool(this.activeTool === tool ? null : tool);
    }

    /**
     * Affiche l'or et le Brent en dollars (USD) ou en euros (EUR)
     */
    selectCurrency({ params: { currency } }) {
        if (!this.chartReady || state.displayCurrency === currency) return;

        this.setActiveTool(null);
        this.selectDrawing(null);
        state.displayCurrency = currency;
        for (const button of this.currencyTargets) {
            button.setAttribute('aria-pressed', String(button.dataset.dashboardCurrencyParam === currency));
        }
        syncDrawingButtons();
        refreshMarketData();
        renderWatchlist(selectAsset);
        // Le zoom est gardé : seule l'échelle des prix change
        renderActiveChart(false);
    }

    /**
     * Change l'outil de tracé actif (null : aucun) et l'état des boutons
     */
    setActiveTool(tool) {
        this.activeTool = tool;
        // Changer d'outil abandonne la ligne de tendance commencée ; prendre un outil retire la sélection
        this.trendStart = null;
        setTrendLinePreview(null);
        if (tool !== null) this.selectDrawing(null);

        for (const button of this.toolTargets) {
            const isActive = button.dataset.dashboardToolParam === tool;
            button.setAttribute('aria-pressed', String(isActive));
            TOOL_ACTIVE_CLASSES.forEach((name) => button.classList.toggle(name, isActive));
            TOOL_IDLE_CLASSES.forEach((name) => button.classList.toggle(name, !isActive));
        }
    }

    /**
     * Clic dans le panneau des prix : action de l'outil actif ; sans outil, sélection de la ligne cliquée
     */
    handleChartClick({ price, time, x, y }) {
        if (!this.chartReady || isConverted(state.currentSymbol)) return;

        if (this.activeTool === null) this.selectDrawingAt({ x, y });
        if (this.activeTool === 'horizontal') this.placeLine(price);
        if (this.activeTool === 'trend') this.placeTrendPoint(time, price);
        if (this.activeTool === 'eraser') this.eraseLineAt({ x, y });
    }

    /**
     * Ligne de tendance : le premier clic fixe le départ, le second l'arrivée, puis l'outil se désactive.
     * Un clic hors des bougies, ou le même jour que le départ, est ignoré.
     */
    placeTrendPoint(time, price) {
        if (time === null) return;

        const symbol = state.currentSymbol;
        const point = { time, price: this.roundPrice(symbol, price) };

        // Départ, ou nouveau départ si l'actif a changé depuis le premier clic
        if (this.trendStart === null || this.trendStart.symbol !== symbol) {
            this.trendStart = { symbol, point };
            setTrendLinePreview({ start: point, end: null });
            return;
        }

        const line = createTrendLine(this.trendStart.point, point);
        if (!line) return;

        this.setActiveTool(null);
        this.saveSymbolDrawings(symbol, [...state.drawings[symbol], line]);
    }

    /**
     * Aperçu de la ligne de tendance commencée : du départ jusqu'au point survolé
     */
    previewTrendLine(point) {
        if (this.trendStart === null || this.trendStart.symbol !== state.currentSymbol) return;

        setTrendLinePreview({ start: this.trendStart.point, end: point });
    }

    /**
     * Prix arrondi à la précision de l'actif : le prix cliqué vient d'une position à l'écran
     */
    roundPrice(symbol, price) {
        return Number(price.toFixed(ASSETS_CONFIG[symbol].decimals));
    }

    /**
     * Place un support ou une résistance au prix cliqué, l'enregistre, puis rend la main au curseur
     */
    placeLine(price) {
        const symbol = state.currentSymbol;
        const line = createHorizontalLine(this.roundPrice(symbol, price));
        this.setActiveTool(null);
        if (!line) return;

        this.saveSymbolDrawings(symbol, [...state.drawings[symbol], line]);
    }

    /**
     * Supprime la ligne cliquée, puis rend la main au curseur. Un clic à côté laisse la gomme active.
     */
    eraseLineAt(click) {
        const symbol = state.currentSymbol;
        const line = this.findDrawingAt(click);
        if (!line) return;

        this.setActiveTool(null);
        this.saveSymbolDrawings(symbol, removeDrawing(state.drawings[symbol], line.id));
    }

    /**
     * Tracé de l'actif affiché le plus proche d'un clic { x, y }, ou null. Les tracés d'un actif converti sont masqués.
     */
    findDrawingAt(click) {
        if (isConverted(state.currentSymbol)) return null;

        return findDrawingAt(state.drawings[state.currentSymbol], click, {
            priceToY: priceToCoordinate,
            pointToScreen: pointToCoordinates,
        });
    }

    /**
     * Sélectionne la ligne cliquée ; un clic à côté retire la sélection
     */
    selectDrawingAt(click) {
        this.selectDrawing(this.findDrawingAt(click)?.id ?? null);
    }

    /**
     * Change la ligne sélectionnée (null : aucune) et la met en évidence, sans redessiner les bougies
     */
    selectDrawing(id) {
        if (state.selectedDrawingId === id) return;

        state.selectedDrawingId = id;
        syncDrawingButtons();
        if (this.chartReady) refreshUserDrawings();
    }

    /**
     * Bouton « Dupliquer » : copie de la ligne sélectionnée
     */
    duplicateDrawing() {
        this.duplicateSelectedDrawing();
    }

    /**
     * Copie la ligne sélectionnée un peu plus bas (au-dessus si un prix deviendrait négatif), l'enregistre
     * et la sélectionne, prête à être déplacée. Renvoie false s'il n'y a rien à dupliquer.
     */
    duplicateSelectedDrawing() {
        const symbol = state.currentSymbol;
        const original = state.drawings[symbol].find((drawing) => drawing.id === state.selectedDrawingId);
        if (!this.chartReady || !original) return false;

        const referencePrice = original.type === 'horizontal' ? original.price : original.points[0].price;
        const offset = pixelsToPriceOffset(referencePrice, DUPLICATE_OFFSET_PX);
        if (offset === null) return false;

        const decimals = ASSETS_CONFIG[symbol].decimals;
        const copy = duplicateDrawing(original, offset, decimals) ?? duplicateDrawing(original, -offset, decimals);
        if (!copy) return false;

        state.selectedDrawingId = copy.id;
        syncDrawingButtons();
        this.saveSymbolDrawings(symbol, [...state.drawings[symbol], copy]);

        return true;
    }

    /**
     * Boutons « Prolonger vers la gauche / la droite » : active ou retire le prolongement de ce côté sur la ligne
     * de tendance sélectionnée, qui reste sélectionnée
     */
    toggleLineExtension({ params: { side } }) {
        const symbol = state.currentSymbol;
        const original = selectedDrawing();
        const extended = original === null ? null : toggleExtension(original, side);
        if (!this.chartReady || extended === null) return;

        this.saveSymbolDrawings(symbol, state.drawings[symbol].map((drawing) => (drawing.id === extended.id ? extended : drawing)));
    }

    /**
     * Bouton « Couleur et épaisseur » : ouvre ou ferme la palette de la ligne sélectionnée
     */
    toggleColorMenu() {
        if (selectedDrawing() === null) return;

        setColorMenuOpen(!isColorMenuOpen());
    }

    /**
     * Pastille de la palette : la ligne sélectionnée prend cette couleur, enregistrée aussitôt. La palette reste
     * ouverte pour essayer d'autres couleurs ; elle se ferme par son bouton, un clic ailleurs ou Échap.
     */
    chooseDrawingColor(color) {
        this.restyleSelectedDrawing((drawing) => setDrawingColor(drawing, color));
    }

    /**
     * Épaisseur de la palette : la ligne sélectionnée la prend, enregistrée aussitôt ; la palette reste ouverte
     */
    chooseDrawingWidth(width) {
        this.restyleSelectedDrawing((drawing) => setDrawingWidth(drawing, width));
    }

    /**
     * Remplace la ligne sélectionnée par restyle(ligne), l'enregistre et la redessine ; rien si restyle renvoie null
     */
    restyleSelectedDrawing(restyle) {
        const symbol = state.currentSymbol;
        const original = selectedDrawing();
        const restyled = original === null ? null : restyle(original);
        if (!this.chartReady || restyled === null) return;

        this.saveSymbolDrawings(symbol, state.drawings[symbol].map((drawing) => (drawing.id === restyled.id ? restyled : drawing)));
    }

    /**
     * Construit la palette et la ferme au clic en dehors d'elle et de son bouton. Le clic garde son effet habituel :
     * sur le graphique, il sélectionne une autre ligne ou retire la sélection. Écouté en phase de capture, avant
     * que le graphique ou un autre élément ne le reçoive.
     */
    trackColorMenu(signal) {
        buildColorMenu({
            onChooseColor: (color) => this.chooseDrawingColor(color),
            onChooseWidth: (width) => this.chooseDrawingWidth(width),
        }, signal);
        document.addEventListener('pointerdown', (event) => {
            if (isColorMenuOpen() && !isInsideColorMenu(event.target)) setColorMenuOpen(false);
        }, { capture: true, signal });
    }

    /**
     * Supprime la ligne sélectionnée de l'actif affiché. Renvoie false s'il n'y en a pas.
     */
    deleteSelectedDrawing() {
        const symbol = state.currentSymbol;
        const id = state.selectedDrawingId;
        if (id === null || !state.drawings[symbol].some((drawing) => drawing.id === id)) return false;

        this.saveSymbolDrawings(symbol, removeDrawing(state.drawings[symbol], id));

        return true;
    }

    /**
     * Efface, après confirmation, toutes les lignes de l'actif affiché. Sans ligne, rien ne se passe.
     */
    async clearDrawings({ currentTarget }) {
        this.setActiveTool(null);

        const symbol = state.currentSymbol;
        const count = state.drawings[symbol].length;
        if (count === 0 || !this.chartReady) return;

        const lines = count === 1 ? 'la ligne tracée' : `les ${count} lignes tracées`;
        const confirmed = await confirmWithDialog(`Effacer ${lines} sur ${ASSETS_CONFIG[symbol].name} ?`, currentTarget);
        // La page a pu être quittée pendant la confirmation
        if (!confirmed || this.abortController.signal.aborted) return;

        this.saveSymbolDrawings(symbol, []);
    }

    /**
     * Remplace les tracés d'un actif, les enregistre et redessine le graphique
     */
    saveSymbolDrawings(symbol, drawings) {
        state.drawings[symbol] = drawings;
        // Une ligne effacée (Suppr, gomme, « Tout effacer ») n'est plus sélectionnée
        if (!drawings.some((drawing) => drawing.id === state.selectedDrawingId)) state.selectedDrawingId = null;
        syncDrawingButtons();
        this.storeDrawings(symbol, drawings);
        renderActiveChart(false);
    }

    /**
     * Enregistre en base les tracés d'un actif, sans attendre : un échec est affiché par le store. Une fois repris en
     * base, les tracés du navigateur sont mis de côté.
     */
    async storeDrawings(symbol, drawings) {
        if (!await this.drawingsStore.save(symbol, drawings)) return;

        if (this.drawingsErrorSymbol === symbol) this.hideDrawingsError();
        if (this.symbolsToImport.delete(symbol)) archiveDrawings(this.storage, symbol);
    }

    /**
     * Lit les tracés de tous les actifs. Un échec est affiché sans bloquer le graphique.
     */
    async loadAllDrawings(signal) {
        await Promise.all(Object.keys(ASSETS_CONFIG).map(async (symbol) => {
            try {
                const { drawings, isSaved } = await this.drawingsStore.load(symbol, signal);
                state.drawings[symbol] = isSaved ? drawings : this.drawingsToImport(symbol);
            } catch (error) {
                if (signal.aborted) return;
                // fetch lève une TypeError si le serveur ne répond pas
                const reason = error instanceof TypeError ? 'le serveur est injoignable.' : error.message;
                this.showDrawingsError(`Tracés indisponibles : ${reason}`, symbol);
            }
        }));
    }

    /**
     * Tracés d'un actif conservés par le navigateur, à reprendre en base car elle n'a encore rien pour cet actif
     */
    drawingsToImport(symbol) {
        const drawings = loadDrawings(this.storage, symbol);
        if (drawings.length > 0) this.symbolsToImport.add(symbol);

        return drawings;
    }

    /**
     * Affiche un échec de lecture ou d'enregistrement des tracés au-dessus du graphique
     */
    showDrawingsError(message, symbol) {
        this.drawingsErrorSymbol = symbol;
        this.drawingsErrorTextTarget.textContent = `${message} (${ASSETS_CONFIG[symbol].name})`;
        this.drawingsErrorTarget.classList.remove('hidden');
    }

    hideDrawingsError() {
        this.drawingsErrorSymbol = null;
        this.drawingsErrorTarget.classList.add('hidden');
    }

    /**
     * Déplacement d'un tracé à la souris, sans outil actif : l'appui sur une ligne la sélectionne et suspend
     * le défilement du graphique ; elle suit la souris, puis est enregistrée au relâchement.
     * Maj enfoncée : déplacement vertical seulement (prix), les dates restent celles d'origine.
     * L'appui est écouté en phase de capture, avant que le graphique ne le reçoive.
     */
    trackDrawingDrag(signal) {
        const container = document.getElementById('tv-chart-container');
        container.addEventListener('pointerdown', (event) => this.startDrag(event), { signal, capture: true });
        document.addEventListener('pointermove', (event) => this.continueDrag(event), { signal });
        document.addEventListener('pointerup', () => this.endDrag(), { signal });
        document.addEventListener('pointercancel', () => this.cancelDrag(), { signal });
    }

    startDrag(event) {
        // Souris seulement : au doigt, glisser fait défiler le graphique
        if (!this.chartReady || this.activeTool !== null || event.button !== 0 || event.pointerType !== 'mouse') return;

        const pointer = pointerToChart(event.clientX, event.clientY);
        const drawing = pointer === null ? null : this.findDrawingAt(pointer);
        if (!drawing) return;

        this.drag = {
            symbol: state.currentSymbol,
            origin: drawing,
            part: pickDrawingPart(drawing, pointer, pointToCoordinates),
            start: pointer,
            changed: false,
        };
        setChartScroll(false);
        this.selectDrawing(drawing.id);
    }

    /**
     * Place le tracé selon le déplacement depuis l'appui : nombre de bougies et écart de prix.
     * Hors du panneau des prix, ou si la position est impossible, le tracé reste à sa dernière position.
     */
    continueDrag(event) {
        if (this.drag === null) return;

        const pointer = pointerToChart(event.clientX, event.clientY);
        if (pointer === null) return;

        const { symbol, origin, part, start } = this.drag;
        const moved = moveDrawing(
            origin,
            part,
            dragDelta(start, pointer, event.shiftKey),
            state.marketData[symbol].candles,
            ASSETS_CONFIG[symbol].decimals,
        );
        if (!moved) return;

        this.replaceDrawing(symbol, moved);
        this.drag.changed = true;
    }

    endDrag() {
        if (this.drag === null) return;

        const { symbol, changed } = this.drag;
        this.drag = null;
        setChartScroll(true);
        if (changed) this.saveSymbolDrawings(symbol, state.drawings[symbol]);
    }

    /**
     * Échap pendant le déplacement : le tracé revient à sa position d'origine, rien n'est enregistré
     */
    cancelDrag() {
        if (this.drag === null) return;

        const { symbol, origin } = this.drag;
        this.drag = null;
        setChartScroll(true);
        this.replaceDrawing(symbol, origin);
    }

    /**
     * Curseur au survol d'une position { x, y } : il montre qu'une ligne peut être déplacée (sans outil)
     * ou effacée (gomme). Null pour garder celui du graphique.
     */
    drawingCursorAt(position) {
        if (!this.chartReady) return null;
        if (this.drag !== null) return 'grabbing';
        if (this.activeTool !== null && this.activeTool !== 'eraser') return null;

        const drawing = this.findDrawingAt(position);
        if (!drawing) return null;
        if (this.activeTool === 'eraser') return 'pointer';

        return drawing.type === 'horizontal'
            ? DRAWING_CURSORS.horizontal
            : DRAWING_CURSORS[pickDrawingPart(drawing, position, pointToCoordinates)];
    }

    /**
     * Remplace un tracé (même identifiant) à l'affichage, sans l'enregistrer
     */
    replaceDrawing(symbol, drawing) {
        state.drawings[symbol] = state.drawings[symbol].map((item) => (item.id === drawing.id ? drawing : item));
        refreshUserDrawings();
    }

    /**
     * Clavier : Échap ferme la palette de couleur et d'épaisseur (la ligne reste sélectionnée), sinon annule le déplacement en
     * cours, sinon abandonne le tracé en cours, sinon retire la sélection ;
     * Suppr ou Retour arrière efface la ligne sélectionnée ; Ctrl+D (Cmd+D sur Mac) la duplique. Sans ligne
     * sélectionnée, Ctrl+D garde son effet habituel dans le navigateur (favori). Ignoré pendant une saisie ou dans une modale (la modale gère elle-même Échap).
     */
    trackKeyboard(signal) {
        document.addEventListener('keydown', (event) => {
            if (isTypingOrInDialog(event)) return;

            if (event.key === 'Escape') {
                if (isColorMenuOpen()) {
                    setColorMenuOpen(false);
                    // Le focus quitte une pastille, désormais masquée, pour revenir au bouton
                    document.getElementById('drawing-color-btn')?.focus();
                } else if (this.drag !== null) this.cancelDrag();
                else if (this.activeTool !== null) this.setActiveTool(null);
                else this.selectDrawing(null);
            }
            if ((event.key === 'Delete' || event.key === 'Backspace') && this.deleteSelectedDrawing()) {
                event.preventDefault();
            }
            const isDuplicateShortcut = (event.ctrlKey || event.metaKey) && !event.shiftKey && !event.altKey
                && event.key.toLowerCase() === 'd';
            if (isDuplicateShortcut && this.duplicateSelectedDrawing()) {
                event.preventDefault();
            }
        }, { signal });
    }

    /**
     * Reprend le mode de niveaux choisi par le serveur (positions en cours s'il y en a, sinon ordres en attente)
     * et aligne la card « Stratégie active » dessus
     */
    syncStrategyLevels() {
        const checked = this.element.querySelector('input[name="strategy-levels"]:checked');
        if (checked) state.strategyLevels = checked.value;
        syncActiveStrategy(state.strategyLevels);
    }

    /**
     * Garde le panneau du bas estompé de l'envoi d'un de ses formulaires jusqu'à son remplacement.
     * Turbo retire aria-busy dès la réponse reçue, avant de remplacer le panneau : pendant cet intervalle,
     * l'ancien panneau serait de nouveau cliquable, avec son formulaire encore ouvert.
     */
    trackPanelSubmissions(signal) {
        const panel = this.element.querySelector('turbo-frame#bottom-panel');
        if (!panel) return;

        const release = () => panel.classList.remove('is-submitting');
        panel.addEventListener('turbo:submit-start', () => panel.classList.add('is-submitting'), { signal });
        panel.addEventListener('turbo:frame-render', release, { signal });
        // Sans remplacement du panneau (erreur réseau ou serveur, réponse sans le cadre), il ne doit pas rester bloqué
        panel.addEventListener('turbo:submit-end', (event) => { if (!event.detail.success) release(); }, { signal });
        // Réponse sans le panneau (page de connexion après une session expirée, page d'erreur) : l'afficher en entier
        // plutôt que le texte « Content missing » de Turbo à la place du panneau
        panel.addEventListener('turbo:frame-missing', (event) => {
            release();
            event.preventDefault();
            event.detail.visit(event.detail.response);
        }, { signal });
        panel.addEventListener('turbo:fetch-request-error', release, { signal });
    }

    /**
     * Le panneau du bas a été remplacé (Turbo Frame) : les niveaux de la stratégie ont pu changer
     */
    levelsTargetConnected(element) {
        state.levels = JSON.parse(element.dataset.levels);
        if (this.chartReady) renderActiveChart(false);
    }

    /**
     * Affiche un onglet du panneau du bas. Une action Stimulus reste active quand Turbo remplace le panneau.
     */
    showTab({ params: { tab }, currentTarget }) {
        // Seules les classes d'état changent : les autres (dont whitespace-nowrap) restent celles du template
        this.element.querySelectorAll('.bottom-tab-btn').forEach((button) => {
            const isActive = button === currentTarget;
            button.classList.toggle('text-white', isActive);
            button.classList.toggle('border-tv-blue', isActive);
            button.classList.toggle('text-tv-muted', !isActive);
            button.classList.toggle('hover:text-white', !isActive);
            button.classList.toggle('border-transparent', !isActive);
        });

        this.element.querySelectorAll('.bottom-tab-content').forEach((content) => {
            content.classList.toggle('hidden', content.id !== `tab-${tab}`);
        });
    }

    /**
     * Déplie ou replie le détail des lignes CORE
     */
    toggleCore({ currentTarget }) {
        const isExpanded = currentTarget.getAttribute('aria-expanded') === 'true';
        currentTarget.setAttribute('aria-expanded', String(!isExpanded));
        currentTarget.querySelector('.core-toggle-icon').classList.toggle('rotate-90', !isExpanded);
        this.element.querySelector('#core-details').classList.toggle('hidden', isExpanded);
    }

    /**
     * Affiche le dashboard une fois les cours téléchargés
     */
    async start(signal) {
        showChartMessage('Chargement des cours…');
        try {
            await Promise.all([loadMarketData(this.quotesUrlValue, signal), this.loadAllDrawings(signal)]);
        } catch (error) {
            if (!signal.aborted) showChartMessage(error.message);
            return;
        }
        // La page a été quittée pendant le téléchargement
        if (signal.aborted) return;

        showChartMessage(null);
        renderWatchlist(selectAsset);
        renderActiveChart(true);
        bindUIEvents(signal);
        this.chartReady = true;

        for (const symbol of this.symbolsToImport) this.storeDrawings(symbol, state.drawings[symbol]);
    }

    disconnect() {
        this.abortController.abort();
        destroyChart();
    }
}
