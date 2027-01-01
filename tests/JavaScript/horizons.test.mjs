// Tests des données de la page Horizons. Lancement : node --test tests/JavaScript/
import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { legendAt, matchingTime, toHorizonData, toHourlyCandles, toLevels, visibleRange, withProvisionalDays } from '../../assets/horizons/series.js';

/** Bougies dont la clôture augmente de 1 par séance, à partir de 101 */
function risingCandles(count) {
    return Array.from({ length: count }, (_, index) => ({ time: index + 1, open: 100 + index, high: 102 + index, low: 99 + index, close: 101 + index }));
}

/** Bougie de 15 minutes ; l'heure de la place est donnée comme si elle était UTC, comme dans la réponse du serveur */
function quarter(time, open, high, low, close, session = time.slice(0, 10)) {
    return { time: Date.parse(`${time}:00Z`) / 1000, session, open, high, low, close };
}

const QUARTERS = [
    quarter('2026-12-30T17:00', 50, 52, 49, 51),
    quarter('2026-12-30T17:15', 51, 53, 50, 52),
    quarter('2026-12-31T09:00', 60, 61, 58, 59),
    quarter('2026-12-31T09:45', 59, 65, 57, 64),
    quarter('2026-12-31T10:00', 64, 66, 63, 65),
];

describe('toHourlyCandles', () => {
    test('regroupe les bougies de la même heure, sans mélanger les séances', () => {
        assert.deepEqual(toHourlyCandles(QUARTERS), [
            { time: Date.parse('2026-12-30T17:00Z') / 1000, session: '2026-12-30', open: 50, high: 53, low: 49, close: 52 },
            { time: Date.parse('2026-12-31T09:00Z') / 1000, session: '2026-12-31', open: 60, high: 65, low: 57, close: 64 },
            { time: Date.parse('2026-12-31T10:00Z') / 1000, session: '2026-12-31', open: 64, high: 66, low: 63, close: 65 },
        ]);
    });
});

describe('withProvisionalDays', () => {
    const daily = [{ time: '2026-12-29', open: 1, high: 1, low: 1, close: 1 }, { time: '2026-12-30', open: 2, high: 2, low: 2, close: 2 }];
    const today = { time: '2026-12-31', session: '2026-12-31', open: 60, high: 66, low: 57, close: 65, isProvisional: true };

    test('ajoute la séance du jour sans toucher à celles enregistrées', () => {
        assert.deepEqual(withProvisionalDays(daily, QUARTERS), [...daily, today]);
        assert.equal(daily.length, 2);
    });

    test("n'ajoute rien si la séance est déjà enregistrée", () => {
        const complete = [...daily, { time: '2026-12-31', open: 3, high: 3, low: 3, close: 3 }];
        assert.deepEqual(withProvisionalDays(complete, QUARTERS), complete);
    });

    test('la légende signale une séance provisoire', () => {
        const data = toHorizonData(withProvisionalDays(daily, QUARTERS));
        assert.equal(legendAt(data).isProvisional, true);
        assert.equal(legendAt(data, '2026-12-30').isProvisional, false);
    });
});

describe('legendAt', () => {
    test('donne la dernière bougie sans survol', () => {
        const legend = legendAt(toHorizonData(risingCandles(60)));

        assert.equal(legend.open, 159);
        assert.equal(legend.close, 160);
        assert.equal(legend.sma20, 150.5); // moyenne de 141 à 160
        assert.equal(legend.sma50, 135.5); // moyenne de 111 à 160
        assert.equal(legend.rsi, 100); // aucune baisse
        assert.equal(legend.changePct.toFixed(4), ((1 / 159) * 100).toFixed(4));
    });

    test('donne la bougie survolée, et null pour un indicateur pas encore calculable', () => {
        const legend = legendAt(toHorizonData(risingCandles(60)), 20);

        assert.equal(legend.close, 120);
        assert.equal(legend.sma20, 110.5);
        assert.equal(legend.sma50, null);
    });

    test('revient à la dernière bougie pour une date inconnue', () => {
        assert.equal(legendAt(toHorizonData(risingCandles(3)), 99).close, 103);
    });

    test('ne donne rien sans bougie', () => {
        assert.equal(legendAt(toHorizonData([])), null);
    });
});

describe('matchingTime', () => {
    const at = (time) => Date.parse(`${time}:00Z`) / 1000;
    const hours = toHourlyCandles(QUARTERS);
    const days = withProvisionalDays([{ time: '2026-06-01', open: 1, high: 1, low: 1, close: 1 }], QUARTERS);

    test('depuis le 15 min : la bougie 1 h et la séance qui le contiennent', () => {
        assert.equal(matchingTime('quarter', QUARTERS.find(({ time }) => time === at('2026-12-31T09:45')), 'hour', hours), at('2026-12-31T09:00'));
        assert.equal(matchingTime('quarter', QUARTERS.find(({ time }) => time === at('2026-12-31T09:45')), 'day', days), '2026-12-31');
    });

    test('depuis le 1 h : la dernière bougie 15 min de cette heure, et la séance', () => {
        assert.equal(matchingTime('hour', hours.find(({ time }) => time === at('2026-12-31T09:00')), 'quarter', QUARTERS), at('2026-12-31T09:45'));
        assert.equal(matchingTime('hour', hours.find(({ time }) => time === at('2026-12-30T17:00')), 'day', days), '2026-12-30');
    });

    test('depuis le jour : la dernière bougie de la séance', () => {
        assert.equal(matchingTime('day', days.find(({ time }) => time === '2026-12-30'), 'quarter', QUARTERS), at('2026-12-30T17:15'));
        assert.equal(matchingTime('day', days.find(({ time }) => time === '2026-12-31'), 'hour', hours), at('2026-12-31T10:00'));
    });

    test("rien si l'autre horizon n'a pas de cours à ce moment", () => {
        assert.equal(matchingTime('day', days.find(({ time }) => time === '2026-06-01'), 'quarter', QUARTERS), null);
    });
});

describe("séance de l'or, commencée la veille au soir", () => {
    // Mi-mars, New York est déjà à l'heure d'été : la séance du lundi 16 commence le dimanche à 23 h, heure de Paris
    const gold = [
        quarter('2026-03-13T21:45', 10, 12, 9, 11),
        quarter('2026-03-15T23:00', 20, 22, 19, 21, '2026-03-16'),
        quarter('2026-03-16T00:00', 21, 25, 20, 24),
    ];
    const daily = [{ time: '2026-03-13', open: 10, high: 12, low: 9, close: 11 }];
    const days = withProvisionalDays(daily, gold);

    test('ne crée pas de séance le dimanche', () => {
        assert.deepEqual(days.map(({ time, open, close }) => ({ time, open, close })), [
            { time: '2026-03-13', open: 10, close: 11 },
            { time: '2026-03-16', open: 20, close: 24 },
        ]);
    });

    test('le repère relie le dimanche soir à la séance du lundi', () => {
        const hours = toHourlyCandles(gold);
        assert.equal(matchingTime('quarter', gold[1], 'day', days), '2026-03-16');
        assert.equal(matchingTime('hour', hours[1], 'day', days), '2026-03-16');
        assert.equal(matchingTime('day', days[1], 'quarter', gold), gold[2].time);
    });
});

describe('toLevels', () => {
    test('garde les supports et résistances, avec leur couleur et leur épaisseur', () => {
        const drawings = [
            { id: 'a', type: 'horizontal', price: 8000 },
            { id: 'b', type: 'trend', points: [{ time: '2026-12-01', price: 1 }, { time: '2026-12-02', price: 2 }] },
            { id: 'c', type: 'horizontal', price: 8400.5, color: '#F23645', width: 3 },
        ];

        assert.deepEqual(toLevels(drawings), [
            { price: 8000, color: '#B2B5BE', width: 1 },
            { price: 8400.5, color: '#F23645', width: 3 },
        ]);
    });
});

describe('visibleRange', () => {
    test('montre les 100 dernières bougies', () => {
        assert.deepEqual(visibleRange(3044), { from: 2944, to: 3046 });
    });

    test('montre tout un historique court', () => {
        assert.deepEqual(visibleRange(30), { from: 0, to: 32 });
    });
});
