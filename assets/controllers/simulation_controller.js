/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { createChart, CrosshairMode, LineSeries, LineStyle } from 'lightweight-charts';
import {
    SERIES,
    defaultYear,
    describeParameters,
    formatEuros,
    formatPercent,
    formatPoints,
    legendAt,
    summaryRows,
    toSeries,
} from '../performance/simulation.js';

const BORDER_COLOR = '#2A2E39';
const MUTED_COLOR = '#787B86';

/**
 * Simulation de la stratégie sur la page Performance : charge les simulations après l'affichage de la page (leur premier
 * calcul peut prendre quelques secondes), puis trace le départ choisi face au CAC et au LVC conservés. Le tableau sert
 * aussi de sélecteur. Sans JavaScript, le bloc l'indique.
 */
export default class extends Controller {
    static targets = ['parameters', 'status', 'content', 'years', 'legend', 'yearError', 'chart', 'rows'];
    static values = { url: String };

    connect() {
        this.abortController = new AbortController();
        // Courbes masquées depuis la légende, gardées d'un départ à l'autre
        this.hiddenKeys = new Set();
        this.load();
    }

    disconnect() {
        this.abortController.abort();
        this.chart?.remove();
        this.chart = null;
        this.series = null;
    }

    async load() {
        let data;
        try {
            const response = await fetch(this.urlValue, { signal: this.abortController.signal, headers: { Accept: 'application/json' } });

            // Session expirée : le serveur redirige vers la page de connexion
            if (response.redirected) {
                window.location.reload();

                return;
            }
            data = await response.json();
            if (!response.ok) {
                throw new Error(data.error ?? `erreur ${response.status}`);
            }
        } catch (error) {
            if (error.name !== 'AbortError') {
                this.showStatus(`Simulation indisponible : ${error.message}`);
            }

            return;
        }

        if (data.simulations.length === 0) {
            this.showStatus('Aucune cotation à simuler pour le moment.');

            return;
        }

        this.simulations = data.simulations;
        this.parametersTarget.textContent = `${describeParameters(data.parameters)}.`;
        this.statusTarget.hidden = true;
        // Le graphique est créé une fois son conteneur visible, pour prendre sa taille
        this.contentTarget.hidden = false;
        this.createChart();
        this.renderYears();
        this.renderRows();
        this.show(defaultYear(this.simulations));
    }

    /**
     * Bouton d'année ou ligne du tableau.
     */
    choose({ params: { year } }) {
        this.show(year);
    }

    /**
     * Masque ou réaffiche une courbe de comparaison.
     */
    toggle({ params: { key } }) {
        if (this.hiddenKeys.has(key)) {
            this.hiddenKeys.delete(key);
        } else {
            this.hiddenKeys.add(key);
        }
        this.series.get(key).applyOptions({ visible: !this.hiddenKeys.has(key) });
        this.renderLegend();
    }

    show(year) {
        this.current = this.simulations.find((simulation) => simulation.year === year) ?? this.simulations[0];
        for (const { key } of SERIES) {
            this.series.get(key).setData(toSeries(this.current.dates, this.current.series[key]));
        }
        this.chart.timeScale().fitContent();

        const { error } = this.current;
        this.yearErrorTarget.textContent = error === null ? '' : `Simulation impossible depuis ${this.current.year} : ${error}`;
        this.yearErrorTarget.hidden = error === null;

        for (const element of this.element.querySelectorAll('[data-simulation-year-param]')) {
            const isCurrent = Number(element.dataset.simulationYearParam) === this.current.year;
            if (element.tagName === 'TR') {
                element.classList.toggle('bg-tv-hover', isCurrent);
                element.setAttribute('aria-selected', String(isCurrent));
            } else {
                element.setAttribute('aria-pressed', String(isCurrent));
                element.classList.toggle('bg-tv-blue', isCurrent);
                element.classList.toggle('text-white', isCurrent);
                element.classList.toggle('border-tv-blue', isCurrent);
            }
        }
        this.renderLegend();
    }

    createChart() {
        this.chart = createChart(this.chartTarget, {
            autoSize: true,
            layout: {
                background: { type: 'solid', color: 'transparent' },
                textColor: MUTED_COLOR,
                fontFamily: "'Inter', sans-serif",
                fontSize: 11,
            },
            localization: {
                locale: 'fr-FR',
                dateFormat: 'dd/MM/yyyy',
                priceFormatter: (value) => formatEuros(value),
            },
            grid: {
                vertLines: { color: 'rgba(42, 46, 57, 0.45)' },
                horzLines: { color: 'rgba(42, 46, 57, 0.45)' },
            },
            crosshair: {
                mode: CrosshairMode.Magnet,
                vertLine: { color: MUTED_COLOR, width: 1, style: LineStyle.Dashed, labelBackgroundColor: BORDER_COLOR },
                horzLine: { color: MUTED_COLOR, width: 1, style: LineStyle.Dashed, labelBackgroundColor: BORDER_COLOR },
            },
            rightPriceScale: { borderColor: BORDER_COLOR },
            timeScale: { borderColor: BORDER_COLOR },
            // La page défile : la molette et le glisser ne déplacent pas le graphique
            handleScroll: false,
            handleScale: false,
        });

        this.series = new Map(SERIES.map(({ key, color }) => [key, this.chart.addSeries(LineSeries, {
            color,
            lineWidth: 2,
            priceLineVisible: false,
            lastValueVisible: true,
            crosshairMarkerRadius: 4,
            visible: !this.hiddenKeys.has(key),
        })]));

        this.chart.subscribeCrosshairMove((param) => this.renderLegend(param.time));
    }

    /**
     * Valeur de chaque courbe à la date survolée, ou à la dernière séance.
     */
    renderLegend(time) {
        this.legendTarget.replaceChildren(...legendAt(this.current, time).map((item) => {
            const isHidden = this.hiddenKeys.has(item.key);
            const element = document.createElement(item.toggleable ? 'button' : 'span');
            element.className = 'inline-flex items-center gap-1.5 rounded px-1 py-0.5 text-tv-text';
            if (item.toggleable) {
                element.type = 'button';
                element.dataset.action = 'simulation#toggle';
                element.dataset.simulationKeyParam = item.key;
                element.setAttribute('aria-pressed', String(!isHidden));
                element.title = isHidden ? `Afficher ${item.label}` : `Masquer ${item.label}`;
                element.classList.add('hover:bg-tv-hover');
                element.classList.toggle('opacity-50', isHidden);
            }

            const swatch = document.createElement('span');
            swatch.className = 'inline-block h-0.5 w-3 rounded-full';
            swatch.style.backgroundColor = item.color;
            swatch.setAttribute('aria-hidden', 'true');

            const label = document.createElement('span');
            label.textContent = item.label;
            label.classList.toggle('line-through', isHidden);

            const value = document.createElement('span');
            value.className = 'font-semibold text-white';
            value.textContent = item.value === null ? '—' : formatEuros(item.value);

            const change = document.createElement('span');
            change.className = 'text-tv-muted';
            change.textContent = item.change === null ? '' : `(${formatPercent(item.change)})`;

            element.append(swatch, label, value, change);

            return element;
        }));
    }

    renderYears() {
        this.yearsTarget.replaceChildren(...this.simulations.map(({ year, error }) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'simulation-year rounded border border-tv-border px-2 py-1 text-xs text-tv-text hover:bg-tv-hover';
            button.textContent = String(year);
            button.title = error === null ? `Depuis le 1er janvier ${year}` : `Depuis le 1er janvier ${year} : simulation impossible`;
            button.dataset.action = 'simulation#choose';
            button.dataset.simulationYearParam = String(year);

            return button;
        }));
    }

    renderRows() {
        this.rowsTarget.replaceChildren(...summaryRows(this.simulations).map((row) => {
            const tr = document.createElement('tr');
            tr.className = 'simulation-row cursor-pointer hover:bg-tv-hover/60 transition-colors';
            tr.dataset.action = 'click->simulation#choose';
            tr.dataset.simulationYearParam = String(row.year);

            // Le bouton rend la ligne accessible au clavier ; son clic remonte jusqu'à la ligne
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'font-semibold text-white hover:underline';
            button.textContent = String(row.year);
            button.title = `Afficher la simulation depuis le 1er janvier ${row.year}`;

            const failed = row.strategy === null;
            tr.append(
                this.cell(button, 'pr-2'),
                failed ? this.cell('Échec', 'text-tv-red', row.error) : this.cell(formatPercent(row.strategy.totalReturnPercent), `font-semibold ${trend(row.strategy.totalReturnPercent)}`),
                this.cell(formatPercent(row.strategy?.annualizedReturnPercent), 'text-tv-text'),
                this.cell(formatPercent(row.cac.totalReturnPercent), trend(row.cac.totalReturnPercent)),
                this.cell(formatPercent(row.lvc.totalReturnPercent), trend(row.lvc.totalReturnPercent)),
                this.cell(formatPoints(row.gapPoints), row.gapPoints === null ? 'text-tv-muted' : `font-semibold ${trend(row.gapPoints)}`),
                this.cell(formatPercent(row.strategy?.maxDrawdownPercent), 'text-tv-text'),
                this.cell(formatPercent(row.cac.maxDrawdownPercent), 'text-tv-muted'),
                this.cell(failed ? '—' : `${row.activity.buyCount} / ${row.activity.saleCount}`, 'text-tv-text'),
                this.cell(failed ? '—' : formatEuros(row.activity.fees, 2), 'text-tv-muted'),
                this.cell(failed ? '—' : String(row.activity.refusedDayCount), 'text-tv-text', null, 'pl-2'),
            );

            return tr;
        }));
    }

    cell(content, classes, title = null, padding = 'px-2') {
        const td = document.createElement('td');
        td.className = `py-2 ${padding} ${classes} ${padding === 'pr-2' ? '' : 'text-right'}`;
        td.append(content);
        if (title) {
            td.title = title;
            td.classList.add('cursor-help');
        }

        return td;
    }

    showStatus(message) {
        this.statusTarget.textContent = message;
        this.statusTarget.hidden = false;
        this.contentTarget.hidden = true;
    }
}

function trend(value) {
    return value >= 0 ? 'text-tv-green' : 'text-tv-red';
}
