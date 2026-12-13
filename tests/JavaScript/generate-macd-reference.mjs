// Génère tests/JavaScript/fixtures/macd-reference.json.
// Le calcul est volontairement écrit autrement que dans assets/dashboard/indicators.js
// (tableaux complets et récurrence explicite) pour servir de référence indépendante.
// Usage : node tests/JavaScript/generate-macd-reference.mjs
import { writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const COUNT = 60;

// Clôtures synthétiques déterministes (deux décimales)
const closes = Array.from({ length: COUNT }, (_, i) =>
    Math.round((20 + 3 * Math.sin(i / 4) + 0.08 * i + 0.7 * Math.cos(i * 1.7)) * 100) / 100,
);

const times = Array.from({ length: COUNT }, (_, i) => {
    const date = new Date(Date.UTC(2024, 0, 1 + i));
    return date.toISOString().slice(0, 10);
});

/** EMA classique : alpha = 2 / (n + 1), graine = moyenne des n premières valeurs. */
function exponentialAverage(values, n) {
    const alpha = 2 / (n + 1);
    const out = [];
    for (let i = 0; i < values.length; i++) {
        if (i < n - 1) {
            out.push(undefined);
        } else if (i === n - 1) {
            out.push(values.slice(0, n).reduce((a, b) => a + b, 0) / n);
        } else {
            out.push(alpha * values[i] + (1 - alpha) * out[i - 1]);
        }
    }
    return out;
}

const fast = exponentialAverage(closes, 12);
const slow = exponentialAverage(closes, 26);
const macdFull = closes.map((_, i) => (slow[i] === undefined ? undefined : fast[i] - slow[i]));
const macdDefined = macdFull.filter((v) => v !== undefined);
const signalDefined = exponentialAverage(macdDefined, 9);

const offset = 25; // indice de la première valeur du MACD
const round6 = (v) => Math.round(v * 1e6) / 1e6;
const macd = [];
const signal = [];
const histogram = [];
macdDefined.forEach((value, k) => {
    const time = times[offset + k];
    macd.push({ time, value: round6(value) });
    if (signalDefined[k] !== undefined) {
        signal.push({ time, value: round6(signalDefined[k]) });
        histogram.push({ time, value: round6(value - signalDefined[k]) });
    }
});

const candles = closes.map((close, i) => ({ time: times[i], close }));
const target = join(dirname(fileURLToPath(import.meta.url)), 'fixtures', 'macd-reference.json');
writeFileSync(target, JSON.stringify({ candles, macd, signal, histogram }, null, 2) + '\n');
console.log(`Fixture écrite : ${target} (${macd.length} MACD, ${signal.length} signal)`);
