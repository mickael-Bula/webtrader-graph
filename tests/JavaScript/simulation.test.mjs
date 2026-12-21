// Tests de la mise en forme des simulations sur la page Performance. Lancement : node --test tests/JavaScript/
import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import {
    SERIES,
    changeFromStart,
    defaultYear,
    describeParameters,
    formatEuros,
    formatPercent,
    formatPoints,
    legendAt,
    summaryRows,
    timeKey,
    toSeries,
} from '../../assets/performance/simulation.js';

// Espace fine insécable : séparateur des milliers en français
const NNBSP = '\u202f';

const summary = (totalReturnPercent, maxDrawdownPercent = -5) => ({
    finalValue: 10_000 * (1 + totalReturnPercent / 100),
    totalReturnPercent,
    annualizedReturnPercent: null,
    maxDrawdownPercent,
});

const simulation = {
    year: 2026,
    setupDate: '2025-12-31',
    error: null,
    dates: ['2025-12-31', '2026-01-02', '2026-01-05'],
    series: {
        strategy: [10_000, 10_050, 9900],
        cac: [10_000, 10_100, 9800],
        lvc: [10_000, 10_200, 9600],
    },
    summary: { strategy: summary(-1), cac: summary(-2), lvc: summary(-4) },
    activity: { buyCount: 2, saleCount: 1, fees: 5.7, refusedDayCount: 0 },
};

const failed = {
    ...simulation,
    year: 2025,
    error: 'Le seuil est trop éloigné.',
    series: { ...simulation.series, strategy: [] },
    summary: { ...simulation.summary, strategy: null },
};

describe('courbes du graphique', () => {
    test('associe chaque valeur à sa date', () => {
        assert.deepEqual(toSeries(simulation.dates, simulation.series.cac), [
            { time: '2025-12-31', value: 10_000 },
            { time: '2026-01-02', value: 10_100 },
            { time: '2026-01-05', value: 9800 },
        ]);
    });

    test("une simulation échouée n'a pas de courbe", () => {
        assert.deepEqual(toSeries(failed.dates, failed.series.strategy), []);
    });

    test('refuse une courbe qui ne suit pas les dates', () => {
        assert.throws(() => toSeries(simulation.dates, [10_000, 10_100]), /2 valeurs pour 3 dates/);
    });

    test('la stratégie ne se masque pas, le CAC et le LVC si', () => {
        assert.deepEqual(SERIES.map((series) => [series.key, series.toggleable]), [['strategy', false], ['cac', true], ['lvc', true]]);
    });
});

describe('date survolée', () => {
    test('accepte le texte, le jour et l\'horodatage', () => {
        assert.equal(timeKey('2026-01-02'), '2026-01-02');
        assert.equal(timeKey({ year: 2026, month: 1, day: 2 }), '2026-01-02');
        assert.equal(timeKey(Date.UTC(2026, 0, 2) / 1000), '2026-01-02');
    });

    test('sans date, rien', () => {
        assert.equal(timeKey(undefined), null);
        assert.equal(timeKey(null), null);
    });
});

describe('légende', () => {
    test('donne la valeur et la variation de chaque courbe à la date survolée', () => {
        const legend = legendAt(simulation, { year: 2026, month: 1, day: 2 });

        assert.deepEqual(legend.map(({ key, value }) => [key, value]), [['strategy', 10_050], ['cac', 10_100], ['lvc', 10_200]]);
        assert.ok(Math.abs(legend[0].change - 0.5) < 1e-9);
        assert.ok(Math.abs(legend[2].change - 2) < 1e-9);
    });

    test('hors du graphique, donne la dernière séance', () => {
        assert.deepEqual(legendAt(simulation, undefined).map(({ value }) => value), [9900, 9800, 9600]);
        assert.deepEqual(legendAt(simulation, '2030-01-01').map(({ value }) => value), [9900, 9800, 9600]);
    });

    test("sans courbe de stratégie, la légende n'a pas de valeur pour elle", () => {
        const [strategy, cac] = legendAt(failed, '2026-01-02');

        assert.equal(strategy.value, null);
        assert.equal(strategy.change, null);
        assert.equal(cac.value, 10_100);
    });

    test('la variation se mesure depuis la valeur de départ', () => {
        assert.ok(Math.abs(changeFromStart(12_150, 10_000) - 21.5) < 1e-9);
    });
});

describe('tableau de synthèse', () => {
    test("calcule l'écart avec le CAC en points", () => {
        const [row] = summaryRows([simulation]);

        assert.equal(row.year, 2026);
        assert.ok(Math.abs(row.gapPoints - 1) < 1e-9);
        assert.equal(row.activity.buyCount, 2);
    });

    test("une simulation échouée garde son motif et n'a pas d'écart", () => {
        const [row] = summaryRows([failed]);

        assert.equal(row.error, 'Le seuil est trop éloigné.');
        assert.equal(row.strategy, null);
        assert.equal(row.gapPoints, null);
        assert.equal(row.cac.totalReturnPercent, -2);
    });

    test('ouvre sur le départ le plus ancien', () => {
        assert.equal(defaultYear([failed, simulation]), 2025);
        assert.equal(defaultYear([]), null);
    });
});

describe('formats', () => {
    test('montants en euros', () => {
        assert.equal(formatEuros(12_345.6), `12${NNBSP}346 €`);
        assert.equal(formatEuros(374.81, 2), '374,81 €');
    });

    test('pourcentages et points signés, à une décimale', () => {
        assert.equal(formatPercent(121.54), '+121,5 %');
        assert.equal(formatPercent(-36.3), '-36,3 %');
        assert.equal(formatPercent(0), '0,0 %');
        assert.equal(formatPercent(-0.01), '0,0 %');
        assert.equal(formatPercent(1234.5), `+1${NNBSP}234,5 %`);
        assert.equal(formatPoints(12.34), '+12,3 pts');
    });

    test('une valeur manquante devient un tiret', () => {
        assert.equal(formatPercent(null), '—');
        assert.equal(formatPoints(null), '—');
    });

    test('décrit les réglages en une phrase', () => {
        assert.equal(
            describeParameters({
                initialCapital: 10_000,
                leverage: 2,
                spread: 2,
                linesPerCycle: 3,
                sellTargetPercent: 10,
                coreTargetPercent: 25,
                phaseThresholds: [25, 50, 75],
                positionSizePercent: 5,
            }),
            `10${NNBSP}000 € au départ, LVC (levier x2), lignes de 5 % du portefeuille, palier 2 %, 3 lignes par cycle, cible +10 %, CORE 25 %, frais du courtier compris`,
        );
    });
});
