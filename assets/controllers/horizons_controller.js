/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { createHorizonChart, RSI_COLOR, SMA20_COLOR, SMA50_COLOR } from '../horizons/horizon_chart.js';
import { legendAt, toHorizonData } from '../horizons/series.js';

/**
 * Page Horizons : affiche l'indice choisi sur plusieurs horizons de temps.
 * Les cours d'un indice sont gardés tant que la page est ouverte : y revenir ne les télécharge pas de nouveau.
 */
export default class extends Controller {
    static targets = ['index', 'chart', 'legend', 'message'];
    static values = { quotesUrl: String };

    connect() {
        this.abortController = new AbortController();
        // Graphique et données affichées de chaque horizon
        this.charts = new Map();
        this.horizonData = new Map();
        // Cours quotidiens de chaque indice, ou leur téléchargement en cours
        this.dailyCandles = new Map();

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
        this.showHorizon('day', symbol, () => this.loadDailyCandles(symbol));
    }

    /**
     * Affiche un horizon une fois ses bougies téléchargées. Un échec ne concerne que cet horizon.
     */
    async showHorizon(horizon, symbol, load) {
        this.showMessage(horizon, 'Chargement des cours…');
        try {
            const candles = await load();
            // Un autre indice a été choisi, ou la page quittée, pendant le téléchargement
            if (this.abortController.signal.aborted || this.symbol !== symbol) return;
            if (candles.length === 0) throw new Error('Aucun cours : lancez app:quotes:import.');

            const data = toHorizonData(candles);
            this.horizonData.set(horizon, data);
            this.showMessage(horizon, null);
            this.chartOf(horizon).setData(data);
            this.renderLegend(horizon);
        } catch (error) {
            if (this.abortController.signal.aborted || this.symbol !== symbol) return;
            // fetch lève une TypeError si le serveur ne répond pas
            this.showMessage(horizon, error instanceof TypeError ? 'Cours indisponibles : le serveur est injoignable.' : error.message);
        }
    }

    loadDailyCandles(symbol) {
        if (!this.dailyCandles.has(symbol)) {
            const request = this.fetchCandles(this.quotesUrlValue, symbol);
            this.dailyCandles.set(symbol, request);
            // Un échec n'est pas gardé : choisir de nouveau l'indice réessaie
            request.catch(() => this.dailyCandles.delete(symbol));
        }

        return this.dailyCandles.get(symbol);
    }

    async fetchCandles(urlTemplate, symbol) {
        const response = await fetch(urlTemplate.replace('SYMBOL', encodeURIComponent(symbol)), {
            signal: this.abortController.signal,
            headers: { Accept: 'application/json' },
        });
        // Session expirée : le serveur redirige vers la page de connexion
        if (response.redirected) {
            window.location.reload();
            throw new Error('Votre session a expiré.');
        }
        if (!response.ok) {
            throw new Error(`Cours indisponibles (erreur ${response.status}).`);
        }

        return (await response.json()).candles;
    }

    /**
     * Graphique d'un horizon, créé à son premier affichage
     */
    chartOf(horizon) {
        if (!this.charts.has(horizon)) {
            const container = this.targetOf(this.chartTargets, horizon);
            this.charts.set(horizon, createHorizonChart(container, (time) => this.renderLegend(horizon, time)));
        }

        return this.charts.get(horizon);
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
        if (message !== null) this.targetOf(this.legendTargets, horizon).replaceChildren();
    }

    targetOf(targets, horizon) {
        return targets.find((element) => element.dataset.horizon === horizon);
    }
}
