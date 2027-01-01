/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { createDrawingsStore } from '../dashboard/drawings_store.js';
import { createHorizonChart, RSI_COLOR, SMA20_COLOR, SMA50_COLOR } from '../horizons/horizon_chart.js';
import { legendAt, matchingTime, toHorizonData, toHourlyCandles, toLevels, withProvisionalDays } from '../horizons/series.js';

const PROVISIONAL_COLOR = '#F59E0B';

/**
 * Page Horizons : affiche l'actif choisi sur plusieurs horizons de temps.
 * Une seule requête fournit les bougies de 15 minutes, dont celles d'une heure et la séance du jour sont déduites.
 * Les supports et résistances du dashboard y sont affichés, sans pouvoir être modifiés.
 * Survoler un graphique place un repère au même prix et au même moment sur les autres.
 * Les cours d'un actif sont gardés tant que la page est ouverte : y revenir ne les télécharge pas de nouveau.
 */
export default class extends Controller {
    static targets = ['index', 'chart', 'legend', 'message', 'drawingsError'];
    static values = { quotesUrl: String, intradayUrl: String, drawingsUrl: String };

    connect() {
        this.abortController = new AbortController();
        // Graphique et données affichées de chaque horizon
        this.charts = new Map();
        this.horizonData = new Map();
        // Téléchargements, en cours ou terminés, par adresse
        this.requests = new Map();
        // Supports et résistances de l'actif affiché
        this.levels = [];
        // Lecture seule : sans jeton, rien ne peut être enregistré
        this.drawingsStore = createDrawingsStore({ urlTemplate: this.drawingsUrlValue, token: '', onError: () => {} });

        const selected = this.indexTargets.find((button) => button.getAttribute('aria-pressed') === 'true');
        if (selected) this.show(selected.dataset.horizonsSymbolParam);
    }

    disconnect() {
        this.abortController.abort();
        this.charts.forEach((chart) => chart.remove());
        this.charts.clear();
    }

    select({ params: { symbol } }) {
        if (symbol !== this.symbol) this.show(symbol);
    }

    show(symbol) {
        this.symbol = symbol;
        for (const button of this.indexTargets) {
            button.setAttribute('aria-pressed', String(button.dataset.horizonsSymbolParam === symbol));
        }

        const daily = this.loadCandles(this.quotesUrlValue, symbol);
        const quarters = this.loadCandles(this.intradayUrlValue, symbol);
        this.showDay(symbol, daily, quarters);
        this.showHorizon('hour', symbol, quarters.then(toHourlyCandles));
        this.showHorizon('quarter', symbol, quarters);
        this.showLevels(symbol);
    }

    /**
     * Affiche les supports et résistances de l'actif. Un échec est signalé sans bloquer les graphiques.
     */
    async showLevels(symbol) {
        // Ceux de l'actif précédent ne doivent pas rester en attendant la réponse
        this.applyLevels([]);
        this.showDrawingsError(null);
        try {
            const { drawings } = await this.drawingsStore.load(symbol, this.abortController.signal);
            if (!this.isStale(symbol)) this.applyLevels(toLevels(drawings));
        } catch (error) {
            if (this.isStale(symbol)) return;
            // fetch lève une TypeError si le serveur ne répond pas
            this.showDrawingsError(error instanceof TypeError ? 'le serveur est injoignable.' : error.message);
        }
    }

    applyLevels(levels) {
        this.levels = levels;
        this.charts.forEach((chart) => chart.setLevels(levels));
    }

    showDrawingsError(reason) {
        this.drawingsErrorTarget.textContent = reason === null ? '' : `Supports et résistances indisponibles : ${reason}`;
        this.drawingsErrorTarget.classList.toggle('hidden', reason === null);
    }

    /**
     * Affiche l'historique quotidien dès qu'il est là, puis le complète avec la séance du jour. Si le 15 minutes est
     * indisponible, l'historique reste affiché : les deux autres graphiques donnent le motif.
     */
    async showDay(symbol, daily, quarters) {
        if (!await this.showHorizon('day', symbol, daily)) return;

        let candles;
        try {
            candles = withProvisionalDays(await daily, await quarters);
        } catch {
            return;
        }
        if (this.isStale(symbol) || !candles.at(-1).isProvisional) return;

        this.draw('day', candles, false);
    }

    /**
     * Affiche un horizon une fois ses bougies téléchargées. Un échec ne concerne que cet horizon.
     *
     * @returns {Promise<boolean>} Vrai si le graphique est affiché
     */
    async showHorizon(horizon, symbol, request) {
        this.showMessage(horizon, 'Chargement des cours…');
        try {
            const candles = await request;
            if (this.isStale(symbol)) return false;
            if (candles.length === 0) {
                throw new Error(horizon === 'day' ? 'Aucun cours : lancez app:quotes:import.' : 'Aucun cours pour le moment.');
            }

            this.showMessage(horizon, null);
            this.draw(horizon, candles);

            return true;
        } catch (error) {
            if (this.isStale(symbol)) return false;
            // fetch lève une TypeError si le serveur ne répond pas
            this.showMessage(horizon, error instanceof TypeError ? 'Cours indisponibles : le serveur est injoignable.' : error.message);

            return false;
        }
    }

    /**
     * Un autre actif a été choisi, ou la page quittée, pendant un téléchargement : sa réponse est à ignorer
     */
    isStale(symbol) {
        return this.abortController.signal.aborted || this.symbol !== symbol;
    }

    draw(horizon, candles, isFitted = true) {
        const data = toHorizonData(candles);
        this.horizonData.set(horizon, data);
        this.chartOf(horizon).setData(data, isFitted);
        this.renderLegend(horizon);
    }

    loadCandles(urlTemplate, symbol) {
        const url = urlTemplate.replace('SYMBOL', encodeURIComponent(symbol));
        if (!this.requests.has(url)) {
            const request = this.fetchCandles(url);
            this.requests.set(url, request);
            // Un échec n'est pas gardé : choisir de nouveau l'actif réessaie
            request.catch(() => this.requests.delete(url));
        }

        return this.requests.get(url);
    }

    async fetchCandles(url) {
        const response = await fetch(url, {
            signal: this.abortController.signal,
            headers: { Accept: 'application/json' },
        });
        // Session expirée : le serveur redirige vers la page de connexion
        if (response.redirected) {
            window.location.reload();
            throw new Error('Votre session a expiré.');
        }
        if (!response.ok) {
            // La route du 15 minutes donne le motif de l'échec, sauf en cas d'erreur imprévue
            const { error } = await response.json().catch(() => ({}));
            throw new Error(typeof error === 'string' ? error : `Cours indisponibles (erreur ${response.status}).`);
        }

        return (await response.json()).candles;
    }

    /**
     * Graphique d'un horizon, créé à son premier affichage
     */
    chartOf(horizon) {
        if (!this.charts.has(horizon)) {
            const container = this.targetOf(this.chartTargets, horizon);
            const chart = createHorizonChart(container, (position) => this.syncCrosshair(horizon, position), horizon !== 'day');
            // Les tracés ont pu arriver avant les cours
            chart.setLevels(this.levels);
            this.charts.set(horizon, chart);
        }

        return this.charts.get(horizon);
    }

    /**
     * Reporte le survol d'un graphique sur les autres, valeurs affichées comprises (null : fin du survol)
     */
    syncCrosshair(source, position) {
        const hovered = this.horizonData.get(source)?.candles.find(({ time }) => time === position?.time);
        for (const [horizon, chart] of this.charts) {
            const data = this.horizonData.get(horizon);
            // Graphique masqué par un message : ses cours sont en attente ou indisponibles
            if (!data) continue;

            if (horizon === source) {
                this.renderLegend(horizon, position?.time);
                continue;
            }
            if (position === null) {
                chart.clearCrosshair();
                this.renderLegend(horizon);
                continue;
            }

            const time = hovered ? matchingTime(source, hovered, horizon, data.candles) : null;
            this.renderLegend(horizon, chart.showCrosshair({ ...position, time }) ? time : null);
        }
    }

    renderLegend(horizon, time = null) {
        const values = legendAt(this.horizonData.get(horizon), time);
        const isUp = values.changePct >= 0;
        const format = (value, decimals) => (value === null ? '--' : value.toFixed(decimals));

        this.targetOf(this.legendTargets, horizon).replaceChildren(
            this.legendItem('O', format(values.open, 2)),
            this.legendItem('H', format(values.high, 2)),
            this.legendItem('B', format(values.low, 2)),
            this.legendItem('C', format(values.close, 2)),
            this.legendItem('', `${isUp ? '+' : ''}${values.changePct.toFixed(2)}%`, isUp ? '#089981' : '#F23645'),
            this.legendItem('SMA20', format(values.sma20, 2), SMA20_COLOR),
            this.legendItem('SMA50', format(values.sma50, 2), SMA50_COLOR),
            this.legendItem('RSI(14)', format(values.rsi, 1), RSI_COLOR),
            ...(values.isProvisional ? [this.legendItem('', 'Séance provisoire', PROVISIONAL_COLOR)] : []),
        );
    }

    /**
     * Libellé et valeur, dans la couleur de la courbe ou en blanc
     */
    legendItem(label, text, color = null) {
        const value = document.createElement('span');
        value.className = color ? 'font-mono tabular-nums' : 'font-mono tabular-nums text-white';
        value.textContent = text;

        const item = document.createElement('span');
        if (color) item.style.color = color;
        item.append(label ? `${label} ` : '', value);

        return item;
    }

    /**
     * Affiche un message à la place du graphique d'un horizon, ou le retire (null)
     */
    showMessage(horizon, message) {
        const element = this.targetOf(this.messageTargets, horizon);
        element.textContent = message ?? '';
        element.classList.toggle('hidden', message === null);
        if (message === null) return;

        // Les cours masqués peuvent être ceux de l'actif précédent : ils ne doivent plus suivre le survol
        this.horizonData.delete(horizon);
        this.charts.get(horizon)?.clearCrosshair();
        this.targetOf(this.legendTargets, horizon).replaceChildren();
    }

    targetOf(targets, horizon) {
        return targets.find((element) => element.dataset.horizon === horizon);
    }
}
