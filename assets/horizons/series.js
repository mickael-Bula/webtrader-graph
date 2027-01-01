import { drawingColor, drawingWidth } from '../dashboard/drawings.js';
import { calculateIndicators } from '../dashboard/indicators.js';

/** Nombre de bougies visibles à l'ouverture : au-delà, elles sont illisibles sur un tiers d'écran */
export const VISIBLE_CANDLES = 100;

const HOUR = 3600;

/**
 * Regroupe des bougies, de la plus ancienne à la plus récente, selon la clé donnée par keyOf, qui devient leur date
 */
function groupCandles(candles, keyOf) {
    const groups = new Map();
    for (const candle of candles) {
        const time = keyOf(candle);
        const group = groups.get(time);
        if (!group) {
            groups.set(time, { time, open: candle.open, high: candle.high, low: candle.low, close: candle.close });
            continue;
        }
        group.high = Math.max(group.high, candle.high);
        group.low = Math.min(group.low, candle.low);
        group.close = candle.close;
    }

    return [...groups.values()];
}

/** Séance d'un horodatage, déjà à l'heure de la place : sa date UTC est donc celle de la séance */
const dateOf = (time) => new Date(time * 1000).toISOString().slice(0, 10);

const hourOf = (time) => time - (time % HOUR);

// Du plus court au plus long, avec la période à laquelle appartient une bougie de cet horizon ou d'un plus court
const HORIZONS = ['quarter', 'hour', 'day'];
const PERIOD_OF = {
    quarter: (time) => time,
    hour: hourOf,
    day: (time) => (typeof time === 'string' ? time : dateOf(time)),
};

/**
 * Date de la bougie d'un horizon qui correspond à celle d'un autre : la bougie qui la contient, ou la dernière de
 * celles qu'elle contient. Null si cet horizon n'a pas de cours à ce moment.
 */
export function matchingTime(from, time, to, candles) {
    const periodOf = PERIOD_OF[HORIZONS[Math.max(HORIZONS.indexOf(from), HORIZONS.indexOf(to))]];
    const period = periodOf(time);

    return candles.findLast((candle) => periodOf(candle.time) === period)?.time ?? null;
}

/**
 * Bougies d'une heure, à partir de celles de 15 minutes. La dernière de la séance, à 17 h, ne dure qu'une demi-heure.
 */
export function toHourlyCandles(quarterCandles) {
    return groupCandles(quarterCandles, ({ time }) => hourOf(time));
}

/**
 * Ajoute à l'historique quotidien les séances qui n'y sont pas encore, calculées depuis le 15 minutes : celle du jour,
 * jusqu'à son import le soir. Ces bougies sont provisoires : ni enregistrées, ni lues par la stratégie.
 */
export function withProvisionalDays(dailyCandles, quarterCandles) {
    const lastDate = dailyCandles.at(-1)?.time ?? '';
    const days = groupCandles(quarterCandles, ({ time }) => dateOf(time));

    return [
        ...dailyCandles,
        ...days.filter(({ time }) => time > lastDate).map((day) => ({ ...day, isProvisional: true })),
    ];
}

/**
 * Données d'un graphique : bougies, moyennes mobiles et RSI, avec le même calcul que le dashboard
 */
export function toHorizonData(candles) {
    const { sma20, sma50, rsiSeries } = calculateIndicators(candles);

    return { candles, sma20, sma50, rsi: rsiSeries };
}

/**
 * Valeurs de la légende à la bougie survolée, ou à la dernière si aucune ne l'est. Un indicateur vaut null tant que
 * l'historique est trop court. Null s'il n'y a aucune bougie.
 */
export function legendAt(data, time = null) {
    const candle = data.candles.find((item) => item.time === time) ?? data.candles.at(-1);
    if (!candle) return null;

    const valueOf = (series) => series.find((point) => point.time === candle.time)?.value ?? null;

    return {
        open: candle.open,
        high: candle.high,
        low: candle.low,
        close: candle.close,
        changePct: ((candle.close - candle.open) / candle.open) * 100,
        sma20: valueOf(data.sma20),
        sma50: valueOf(data.sma50),
        rsi: valueOf(data.rsi),
        isProvisional: candle.isProvisional ?? false,
    };
}

/**
 * Supports et résistances à afficher, parmi les tracés du dashboard. Les lignes de tendance, ancrées à des séances,
 * n'ont pas de position précise sur les horizons plus courts : elles ne sont pas reprises.
 */
export function toLevels(drawings) {
    return drawings
        .filter((drawing) => drawing.type === 'horizontal')
        .map((drawing) => ({ price: drawing.price, color: drawingColor(drawing), width: drawingWidth(drawing) }));
}

/**
 * Bougies à afficher à l'ouverture, en indices : les dernières, avec un peu d'espace à droite
 */
export function visibleRange(count) {
    return { from: Math.max(0, count - VISIBLE_CANDLES), to: count + 2 };
}
