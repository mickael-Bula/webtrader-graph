// Génère tests/JavaScript/fixtures/rsi-reference.json.
// Le calcul est volontairement écrit autrement que dans assets/dashboard/indicators.js :
// variations, gains et pertes dans des tableaux, puis lissage de Wilder par la forme
// « moyenne mobile avec alpha = 1/14 », RSI = 100 * gain / (gain + perte).
// Usage : node tests/JavaScript/generate-rsi-reference.mjs
import { writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const PERIOD = 14;
const COUNT = 60;

// Clôtures synthétiques déterministes (deux décimales), avec hausses et baisses
const closes = Array.from({ length: COUNT }, (_, i) =>
    Math.round((30 + 4 * Math.sin(i / 3) + 0.05 * i + 1.1 * Math.cos(i * 2.3)) * 100) / 100,
);
const times = Array.from({ length: COUNT }, (_, i) =>
    new Date(Date.UTC(2024, 0, 1 + i)).toISOString().slice(0, 10),
);

const changes = closes.slice(1).map((close, i) => close - closes[i]);
const gains = changes.map((change) => (change > 0 ? change : 0));
const losses = changes.map((change) => (change < 0 ? -change : 0));

const alpha = 1 / PERIOD;
let smoothGain = gains.slice(0, PERIOD).reduce((a, b) => a + b, 0) / PERIOD;
let smoothLoss = losses.slice(0, PERIOD).reduce((a, b) => a + b, 0) / PERIOD;

const rsiAt = () => (smoothGain + smoothLoss === 0 ? 50 : (100 * smoothGain) / (smoothGain + smoothLoss));
const rsi = [{ time: times[PERIOD], value: Math.round(rsiAt() * 100) / 100 }];
for (let k = PERIOD; k < changes.length; k++) {
    smoothGain = alpha * gains[k] + (1 - alpha) * smoothGain;
    smoothLoss = alpha * losses[k] + (1 - alpha) * smoothLoss;
    rsi.push({ time: times[k + 1], value: Math.round(rsiAt() * 100) / 100 });
}

const candles = closes.map((close, i) => ({ time: times[i], close }));
const target = join(dirname(fileURLToPath(import.meta.url)), 'fixtures', 'rsi-reference.json');
writeFileSync(target, JSON.stringify({ candles, rsi }, null, 2) + '\n');
console.log(`Fixture écrite : ${target} (${rsi.length} valeurs de RSI)`);
