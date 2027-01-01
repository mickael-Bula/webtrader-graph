import { CandlestickSeries, createChart, CrosshairMode, LineSeries, LineStyle } from 'lightweight-charts';
import { visibleRange } from './series.js';

const BORDER_COLOR = '#2A2E39';
const MUTED_COLOR = '#787B86';
const GRID_COLOR = 'rgba(42, 46, 57, 0.45)';
const UP_COLOR = '#089981';
const DOWN_COLOR = '#F23645';

// Mêmes couleurs que sur le dashboard (assets/dashboard/chart.js)
export const SMA20_COLOR = '#00BCD4';
export const SMA50_COLOR = '#EC407A';
export const RSI_COLOR = '#7E57C2';
const RSI_LEVELS = [
    { price: 70, color: DOWN_COLOR },
    { price: 30, color: UP_COLOR },
];

// Poids du panneau des prix par rapport à celui du RSI (poids 1)
const PRICE_PANE_STRETCH = 3;

const LINE_OPTIONS = { crosshairMarkerVisible: false, priceLineVisible: false, lastValueVisible: false };

/**
 * Crée un graphique de bougies avec ses moyennes mobiles et son RSI. Contrairement au graphique du dashboard, il ne
 * dépend d'aucun état global : la page peut en afficher plusieurs.
 *
 * @param {HTMLElement} container Élément qui donne sa taille au graphique
 * @param {function({time: string|number, price: number|null, pane: number}|null): void} onHover Reçoit la date de la
 *        bougie survolée, la valeur sous le pointeur et son panneau (0 : prix, 1 : RSI), ou null
 * @param {boolean} isIntraday Affiche aussi les heures sur l'échelle de temps
 */
export function createHorizonChart(container, onHover, isIntraday) {
    const chart = createChart(container, {
        autoSize: true,
        layout: {
            background: { type: 'solid', color: '#0B0E14' },
            textColor: MUTED_COLOR,
            fontFamily: "'Inter', sans-serif",
            fontSize: 11,
            panes: { separatorColor: BORDER_COLOR },
        },
        localization: { locale: 'fr-FR', dateFormat: 'dd/MM/yyyy' },
        grid: { vertLines: { color: GRID_COLOR }, horzLines: { color: GRID_COLOR } },
        crosshair: {
            mode: CrosshairMode.Normal,
            vertLine: { color: MUTED_COLOR, width: 1, style: LineStyle.Dashed, labelBackgroundColor: BORDER_COLOR },
            horzLine: { color: MUTED_COLOR, width: 1, style: LineStyle.Dashed, labelBackgroundColor: BORDER_COLOR },
        },
        rightPriceScale: { borderColor: BORDER_COLOR, scaleMargins: { top: 0.08, bottom: 0.08 } },
        timeScale: { borderColor: BORDER_COLOR, timeVisible: isIntraday, secondsVisible: false },
    });

    const candleSeries = chart.addSeries(CandlestickSeries, {
        upColor: UP_COLOR,
        downColor: DOWN_COLOR,
        borderVisible: false,
        wickUpColor: UP_COLOR,
        wickDownColor: DOWN_COLOR,
    });
    const sma20Series = chart.addSeries(LineSeries, { ...LINE_OPTIONS, color: SMA20_COLOR, lineWidth: 1 });
    const sma50Series = chart.addSeries(LineSeries, { ...LINE_OPTIONS, color: SMA50_COLOR, lineWidth: 1 });

    // Le RSI a son propre panneau, à l'échelle fixe de 0 à 100
    const rsiSeries = chart.addSeries(LineSeries, {
        ...LINE_OPTIONS,
        color: RSI_COLOR,
        lineWidth: 1,
        priceFormat: { type: 'price', precision: 1, minMove: 0.1 },
        autoscaleInfoProvider: () => ({ priceRange: { minValue: 0, maxValue: 100 } }),
    }, 1);
    for (const { price, color } of RSI_LEVELS) {
        rsiSeries.createPriceLine({ price, color, lineWidth: 1, lineStyle: LineStyle.Solid, axisLabelVisible: false, title: '' });
    }
    chart.panes().forEach((pane, index) => pane.setStretchFactor(index === 0 ? PRICE_PANE_STRETCH : 1));

    let levelLines = [];
    const seriesOf = (pane) => (pane === 0 ? candleSeries : rsiSeries);

    chart.subscribeCrosshairMove(({ time, point, paneIndex: pane = 0, sourceEvent }) => {
        // Position inchangée, signalée de nouveau après une mise à jour des données : ce n'est pas un survol
        if (point && !sourceEvent) return;

        onHover(time === undefined || !point ? null : { time, price: seriesOf(pane).coordinateToPrice(point.y), pane });
    });

    return {
        /** Remplace les données et, sauf si isFitted vaut faux, cadre le graphique sur les dernières bougies */
        setData({ candles, sma20, sma50, rsi }, isFitted = true) {
            candleSeries.setData(candles);
            sma20Series.setData(sma20);
            sma50Series.setData(sma50);
            rsiSeries.setData(rsi);
            if (isFitted) chart.timeScale().setVisibleLogicalRange(visibleRange(candles.length));
        },

        /**
         * Remplace les supports et résistances. Ils n'étendent pas l'échelle : une ligne lointaine reste hors de
         * l'écran au lieu d'écraser les bougies.
         */
        setLevels(levels) {
            levelLines.forEach((line) => candleSeries.removePriceLine(line));
            levelLines = levels.map(({ price, color, width }) => candleSeries.createPriceLine({
                price,
                color,
                lineWidth: width,
                lineStyle: LineStyle.Solid,
                axisLabelVisible: true,
                title: '',
            }));
        },

        /**
         * Place le réticule sur une bougie, à la valeur donnée, sans déclencher onHover. Hors de l'écran, il est retiré :
         * le graphique ne défile pas.
         *
         * @returns {boolean} Vrai si le réticule est affiché
         */
        showCrosshair({ time, price, pane }) {
            const x = time === null ? null : chart.timeScale().timeToCoordinate(time);
            if (x === null || price === null || x < 0 || x > chart.timeScale().width()) {
                chart.clearCrosshairPosition();

                return false;
            }
            chart.setCrosshairPosition(price, time, seriesOf(pane));

            return true;
        },

        clearCrosshair() {
            chart.clearCrosshairPosition();
        },

        remove() {
            chart.remove();
        },
    };
}
