// Tests de la conservation des tracés du graphique. Lancement : node --test tests/JavaScript/
import { describe, test } from 'node:test';
import assert from 'node:assert/strict';
import {
    DEFAULT_DRAWING_COLOR,
    DEFAULT_DRAWING_WIDTH,
    DRAWING_COLORS,
    DRAWING_WIDTHS,
    HIT_TOLERANCE_PX,
    archiveDrawings,
    archiveKey,
    createHorizontalLine,
    createTrendLine,
    distanceToSegment,
    dragDelta,
    drawingColor,
    drawingWidth,
    duplicateDrawing,
    extendSegment,
    findDrawingAt,
    isExtended,
    isValidDrawing,
    loadDrawings,
    moveDrawing,
    offsetAnchorTime,
    pickDrawingPart,
    removeDrawing,
    resolveAnchorTime,
    saveDrawings,
    setDrawingColor,
    setDrawingWidth,
    storageKey,
    toggleExtension,
} from '../../assets/dashboard/drawings.js';

/**
 * Faux stockage, même interface que localStorage (getItem renvoie null pour une clé absente)
 */
function fakeStorage(initial = {}) {
    const items = new Map(Object.entries(initial));

    return {
        items,
        getItem: (key) => (items.has(key) ? items.get(key) : null),
        setItem: (key, value) => items.set(key, String(value)),
        removeItem: (key) => items.delete(key),
    };
}

describe('createHorizontalLine', () => {
    test('crée une ligne horizontale valide au prix donné', () => {
        const line = createHorizontalLine(7512.5);

        assert.equal(line.type, 'horizontal');
        assert.equal(line.price, 7512.5);
        assert.ok(isValidDrawing(line));
    });

    test('donne un identifiant différent à chaque ligne', () => {
        assert.notEqual(createHorizontalLine(41).id, createHorizontalLine(41).id);
    });

    test('refuse un prix nul, négatif ou non numérique', () => {
        for (const price of [0, -1, NaN, Infinity, null, undefined, '41']) {
            assert.equal(createHorizontalLine(price), null, `prix ${String(price)}`);
        }
    });
});

describe('isValidDrawing', () => {
    test('écarte les tracés incomplets ou inconnus', () => {
        const invalid = [
            null,
            'texte',
            {},
            { id: '', type: 'horizontal', price: 41 },
            { id: 'a', type: 'cercle', price: 41 },
            { id: 'a', type: 'horizontal' },
            { id: 'a', type: 'horizontal', price: '41' },
            { id: 1, type: 'horizontal', price: 41 },
        ];
        for (const drawing of invalid) {
            assert.equal(isValidDrawing(drawing), false, JSON.stringify(drawing));
        }
    });

    test('accepte une ligne de tendance à deux points dans l’ordre chronologique', () => {
        const trend = { id: 't', type: 'trend', points: [{ time: '2026-11-03', price: 7420.5 }, { time: '2026-12-01', price: 7650 }] };

        assert.equal(isValidDrawing(trend), true);
    });

    test('écarte une ligne de tendance mal formée', () => {
        const a = { time: '2026-11-03', price: 7420 };
        const b = { time: '2026-12-01', price: 7650 };
        const invalid = [
            { id: 't', type: 'trend' },
            { id: 't', type: 'trend', points: [a] },
            { id: 't', type: 'trend', points: [a, b, b] },
            { id: 't', type: 'trend', points: [b, a] },
            { id: 't', type: 'trend', points: [a, a] },
            { id: 't', type: 'trend', points: [a, { time: '2026-12-01', price: 0 }] },
            { id: 't', type: 'trend', points: [a, { time: '2026-02-30', price: 7650 }] },
            { id: 't', type: 'trend', points: [a, { time: '01/12/2026', price: 7650 }] },
            { id: 't', type: 'trend', points: [a, null] },
        ];
        for (const drawing of invalid) {
            assert.equal(isValidDrawing(drawing), false, JSON.stringify(drawing));
        }
    });

    test('accepte le prolongement d’une ligne de tendance, enregistré ou non', () => {
        const trend = { id: 't', type: 'trend', points: [{ time: '2026-11-03', price: 7420 }, { time: '2026-12-01', price: 7650 }] };

        assert.equal(isValidDrawing({ ...trend, extendRight: true }), true);
        assert.equal(isValidDrawing({ ...trend, extendLeft: true, extendRight: false }), true);
    });

    test('écarte un prolongement qui n’est pas un booléen', () => {
        const trend = { id: 't', type: 'trend', points: [{ time: '2026-11-03', price: 7420 }, { time: '2026-12-01', price: 7650 }] };

        assert.equal(isValidDrawing({ ...trend, extendRight: 'oui' }), false);
        assert.equal(isValidDrawing({ ...trend, extendLeft: 1 }), false);
        assert.equal(isValidDrawing({ ...trend, extendLeft: null }), false);
    });
});

describe('createTrendLine', () => {
    const early = { time: '2026-11-03', price: 7420.5 };
    const late = { time: '2026-12-01', price: 7650 };

    test('crée une ligne de tendance valide, points rangés dans l’ordre chronologique', () => {
        const forward = createTrendLine(early, late);
        const backward = createTrendLine(late, early);

        assert.equal(forward.type, 'trend');
        assert.deepEqual(forward.points, [early, late]);
        assert.deepEqual(backward.points, [early, late]);
        assert.ok(isValidDrawing(forward));
    });

    test('ne garde que la date et le prix des points', () => {
        const line = createTrendLine({ ...early, x: 12 }, late);

        assert.deepEqual(line.points[0], early);
    });

    test('refuse deux points le même jour ou un point invalide', () => {
        assert.equal(createTrendLine(early, { time: early.time, price: 7600 }), null);
        assert.equal(createTrendLine(early, { time: '2026-12-01', price: -1 }), null);
        assert.equal(createTrendLine(early, { time: null, price: 7600 }), null);
        assert.equal(createTrendLine(early, null), null);
    });

    test('se relit après enregistrement', () => {
        const storage = fakeStorage();
        const drawings = [createHorizontalLine(7500), createTrendLine(early, late)];
        saveDrawings(storage, '^FCHI', drawings);

        assert.deepEqual(loadDrawings(storage, '^FCHI'), drawings);
    });
});

describe('resolveAnchorTime', () => {
    // Bougies hebdomadaires de novembre 2026, datées de leur première séance (le lundi)
    const weekly = [{ time: '2026-11-02' }, { time: '2026-11-09' }, { time: '2026-11-16' }];

    test('place une date sur la bougie qui la contient', () => {
        assert.equal(resolveAnchorTime(weekly, '2026-11-05'), '2026-11-02');
        assert.equal(resolveAnchorTime(weekly, '2026-11-13'), '2026-11-09');
        assert.equal(resolveAnchorTime(weekly, '2026-11-20'), '2026-11-16');
    });

    test('garde la date d’une bougie existante', () => {
        for (const { time } of weekly) {
            assert.equal(resolveAnchorTime(weekly, time), time);
        }
    });

    test('place un jour sans séance (dimanche 08/11) sur la bougie précédente', () => {
        assert.equal(resolveAnchorTime(weekly, '2026-11-08'), '2026-11-02');
    });

    test('renvoie null avant la première bougie ou sans bougie', () => {
        assert.equal(resolveAnchorTime(weekly, '2026-11-01'), null);
        assert.equal(resolveAnchorTime([], '2026-11-05'), null);
    });

    test('place un point tracé en 1J sur son mois en 1M', () => {
        const monthly = [{ time: '2026-10-01' }, { time: '2026-11-02' }, { time: '2026-12-01' }];

        assert.equal(resolveAnchorTime(monthly, '2026-11-27'), '2026-11-02');
    });

    test('trouve la bonne bougie dans un long historique', () => {
        const daily = Array.from({ length: 1000 }, (_, i) => ({
            time: new Date(Date.UTC(2020, 0, 1 + 2 * i)).toISOString().slice(0, 10),
        }));

        assert.equal(resolveAnchorTime(daily, daily[637].time), daily[637].time);
        // Le lendemain d'une bougie (un jour sur deux) revient sur elle
        const nextDay = new Date(Date.UTC(2020, 0, 2 + 2 * 637)).toISOString().slice(0, 10);
        assert.equal(resolveAnchorTime(daily, nextDay), daily[637].time);
    });
});

describe('distanceToSegment', () => {
    const a = { x: 0, y: 0 };
    const b = { x: 10, y: 0 };

    test('mesure la distance perpendiculaire au milieu du segment', () => {
        assert.equal(distanceToSegment({ x: 5, y: 3 }, a, b), 3);
    });

    test('mesure la distance à l’extrémité la plus proche au-delà du segment', () => {
        assert.equal(distanceToSegment({ x: 13, y: 4 }, a, b), 5);
        assert.equal(distanceToSegment({ x: -3, y: -4 }, a, b), 5);
    });

    test('vaut la distance au point quand le segment est réduit à un point', () => {
        assert.equal(distanceToSegment({ x: 3, y: 4 }, a, a), 5);
    });

    test('mesure la distance à la droite au-delà d’une extrémité prolongée', () => {
        assert.equal(distanceToSegment({ x: 13, y: 4 }, a, b, { extendEnd: true }), 4);
        assert.equal(distanceToSegment({ x: -3, y: -4 }, a, b, { extendStart: true }), 4);
    });

    test('garde la distance à l’extrémité du côté qui n’est pas prolongé', () => {
        assert.equal(distanceToSegment({ x: -3, y: -4 }, a, b, { extendEnd: true }), 5);
        assert.equal(distanceToSegment({ x: 13, y: 4 }, a, b, { extendStart: true }), 5);
    });

    test('mesure la distance à la droite entière quand les deux côtés sont prolongés', () => {
        const both = { extendStart: true, extendEnd: true };

        assert.equal(distanceToSegment({ x: -300, y: 2 }, a, b, both), 2);
        assert.equal(distanceToSegment({ x: 300, y: -2 }, a, b, both), 2);
    });
});

describe('loadDrawings et saveDrawings', () => {
    test('relit les tracés enregistrés pour le même actif', () => {
        const storage = fakeStorage();
        const drawings = [createHorizontalLine(7500), createHorizontalLine(7900)];

        assert.equal(saveDrawings(storage, '^FCHI', drawings), true);
        assert.deepEqual(loadDrawings(storage, '^FCHI'), drawings);
    });

    test('garde une liste distincte par actif', () => {
        const storage = fakeStorage();
        saveDrawings(storage, '^FCHI', [createHorizontalLine(7500)]);

        assert.deepEqual(loadDrawings(storage, 'LVC.PA'), []);
        assert.equal(storage.items.has(storageKey('^FCHI')), true);
        assert.equal(storage.items.has(storageKey('LVC.PA')), false);
    });

    test('renvoie une liste vide sans tracé enregistré', () => {
        assert.deepEqual(loadDrawings(fakeStorage(), '^FCHI'), []);
    });

    test('renvoie une liste vide pour un contenu illisible ou d’un autre format', () => {
        const key = storageKey('^FCHI');
        const contents = [
            '{pas du json',
            '"texte"',
            '[]',
            JSON.stringify({ drawings: [] }),
            JSON.stringify({ version: 2, drawings: [{ id: 'a', type: 'horizontal', price: 41 }] }),
            JSON.stringify({ version: 1, drawings: 'non' }),
        ];
        for (const content of contents) {
            assert.deepEqual(loadDrawings(fakeStorage({ [key]: content }), '^FCHI'), [], content);
        }
    });

    test('écarte les tracés invalides et garde les autres', () => {
        const valid = { id: 'a', type: 'horizontal', price: 41 };
        const content = JSON.stringify({ version: 1, drawings: [valid, { id: 'b', type: 'horizontal', price: -3 }] });

        assert.deepEqual(loadDrawings(fakeStorage({ [storageKey('LVC.PA')]: content }), 'LVC.PA'), [valid]);
    });

    test('renvoie une liste vide quand la lecture est refusée', () => {
        const storage = { getItem: () => { throw new Error('SecurityError'); } };

        assert.deepEqual(loadDrawings(storage, '^FCHI'), []);
    });

    test('renvoie false quand l’écriture est refusée', () => {
        const storage = { setItem: () => { throw new Error('QuotaExceededError'); } };

        assert.equal(saveDrawings(storage, '^FCHI', [createHorizontalLine(41)]), false);
    });
});

describe('removeDrawing', () => {
    test('retire le tracé désigné sans modifier la liste d’origine', () => {
        const drawings = [createHorizontalLine(7500), createHorizontalLine(7900)];
        const remaining = removeDrawing(drawings, drawings[0].id);

        assert.deepEqual(remaining, [drawings[1]]);
        assert.equal(drawings.length, 2);
    });

    test('rend la liste inchangée pour un identifiant inconnu', () => {
        const drawings = [createHorizontalLine(7500)];

        assert.deepEqual(removeDrawing(drawings, 'inconnu'), drawings);
    });
});

describe('findDrawingAt', () => {
    // Échelle fictive : 1 point de prix = 1 pixel, le prix 8000 en haut (y = 0)
    const priceToY = (price) => 8000 - price;
    // Abscisse fictive : 10 pixels par jour depuis le 01/11/2026
    const pointToScreen = ({ time, price }) => ({ x: 10 * (Number(time.slice(8, 10)) - 1), y: priceToY(price) });
    const toScreen = { priceToY, pointToScreen };
    const at = (y) => ({ x: 0, y });
    const support = { id: 's', type: 'horizontal', price: 7500 }; // y = 500
    const resistance = { id: 'r', type: 'horizontal', price: 7510 }; // y = 490
    // Du (0, 500) au (100, 400)
    const trend = { id: 't', type: 'trend', points: [{ time: '2026-11-01', price: 7500 }, { time: '2026-11-11', price: 7600 }] };

    test('trouve la ligne horizontale cliquée à la tolérance près', () => {
        assert.equal(findDrawingAt([support], at(500), toScreen), support);
        assert.equal(findDrawingAt([support], at(500 + HIT_TOLERANCE_PX), toScreen), support);
        assert.equal(findDrawingAt([support], at(500 - HIT_TOLERANCE_PX), toScreen), support);
    });

    test('ne trouve rien au-delà de la tolérance ou sans ligne', () => {
        assert.equal(findDrawingAt([support], at(500 + HIT_TOLERANCE_PX + 1), toScreen), null);
        assert.equal(findDrawingAt([], at(500), toScreen), null);
    });

    test('choisit la ligne la plus proche quand deux lignes sont à portée', () => {
        assert.equal(findDrawingAt([support, resistance], at(493), toScreen), resistance);
        assert.equal(findDrawingAt([resistance, support], at(497), toScreen), support);
    });

    test('ignore une ligne dont l’ordonnée ne peut pas être calculée', () => {
        assert.equal(findDrawingAt([support], at(500), { priceToY: () => null, pointToScreen }), null);
    });

    test('accepte une autre tolérance', () => {
        assert.equal(findDrawingAt([support], at(510), toScreen, 10), support);
        assert.equal(findDrawingAt([support], at(502), toScreen, 1), null);
    });

    test('trouve une ligne de tendance par la distance au segment', () => {
        // Milieu du segment : (50, 450)
        assert.equal(findDrawingAt([trend], { x: 50, y: 452 }, toScreen), trend);
        assert.equal(findDrawingAt([trend], { x: 50, y: 470 }, toScreen), null);
        // Au-delà de l'extrémité droite, même sur le prolongement de la droite
        assert.equal(findDrawingAt([trend], { x: 120, y: 380 }, toScreen), null);
    });

    test('départage une ligne horizontale et une ligne de tendance à portée', () => {
        // Au point (5, 497) : 3 px du support, environ 1,4 px de la tendance
        assert.equal(findDrawingAt([support, trend], { x: 5, y: 497 }, toScreen), trend);
    });

    test('ignore une ligne de tendance dont un point ne peut pas être placé', () => {
        const partial = { priceToY, pointToScreen: (point) => (point.time === '2026-11-01' ? null : pointToScreen(point)) };

        assert.equal(findDrawingAt([trend], { x: 100, y: 400 }, partial), null);
    });

    test('trouve une ligne de tendance sur son prolongement, du seul côté prolongé', () => {
        // Le point (120, 380) est sur la droite, à droite du segment ; (-20, 520) l'est à gauche
        const right = { ...trend, extendRight: true };
        const left = { ...trend, extendLeft: true };

        assert.equal(findDrawingAt([right], { x: 120, y: 380 }, toScreen), right);
        assert.equal(findDrawingAt([right], { x: -20, y: 520 }, toScreen), null);
        assert.equal(findDrawingAt([left], { x: -20, y: 520 }, toScreen), left);
        assert.equal(findDrawingAt([left], { x: 120, y: 380 }, toScreen), null);
    });

    test('ignore le prolongement d’une ligne verticale (deux points sur la même bougie)', () => {
        // Les deux points tombent sur la même bougie : segment vertical de (0, 500) à (0, 400)
        const sameCandle = { priceToY, pointToScreen: ({ price }) => ({ x: 0, y: priceToY(price) }) };
        const extended = { ...trend, extendLeft: true, extendRight: true };

        assert.equal(findDrawingAt([extended], { x: 0, y: 450 }, sameCandle), extended);
        assert.equal(findDrawingAt([extended], { x: 0, y: 300 }, sameCandle), null);
        assert.equal(findDrawingAt([extended], { x: 0, y: 600 }, sameCandle), null);
    });
});

describe('offsetAnchorTime', () => {
    const weekly = [{ time: '2026-11-02' }, { time: '2026-11-09' }, { time: '2026-11-16' }, { time: '2026-11-23' }];

    test('décale une date du nombre de bougies demandé, vers l’avant ou l’arrière', () => {
        assert.equal(offsetAnchorTime(weekly, '2026-11-09', 2), '2026-11-23');
        assert.equal(offsetAnchorTime(weekly, '2026-11-16', -2), '2026-11-02');
    });

    test('part de la bougie qui contient la date', () => {
        assert.equal(offsetAnchorTime(weekly, '2026-11-12', 1), '2026-11-16');
    });

    test('garde la date d’origine sans décalage, même hors d’une date de bougie', () => {
        assert.equal(offsetAnchorTime(weekly, '2026-11-12', 0), '2026-11-12');
    });

    test('renvoie null hors de l’historique', () => {
        assert.equal(offsetAnchorTime(weekly, '2026-11-16', 2), null);
        assert.equal(offsetAnchorTime(weekly, '2026-11-09', -2), null);
        assert.equal(offsetAnchorTime(weekly, '2026-11-01', 1), null);
    });
});

describe('pickDrawingPart', () => {
    // Abscisse fictive : 10 pixels par jour de novembre ; ordonnée : 1 pixel par point sous 8000
    const pointToScreen = ({ time, price }) => ({ x: 10 * Number(time.slice(8, 10)), y: 8000 - price });
    // Du (20, 500) au (90, 400)
    const trend = { id: 't', type: 'trend', points: [{ time: '2026-11-02', price: 7500 }, { time: '2026-11-09', price: 7600 }] };

    test('désigne la poignée la plus proche, à la tolérance près', () => {
        assert.equal(pickDrawingPart(trend, { x: 20, y: 500 }, pointToScreen), 'start');
        assert.equal(pickDrawingPart(trend, { x: 90 + HIT_TOLERANCE_PX, y: 400 }, pointToScreen), 'end');
    });

    test('désigne toute la ligne loin des poignées', () => {
        assert.equal(pickDrawingPart(trend, { x: 55, y: 450 }, pointToScreen), 'line');
        assert.equal(pickDrawingPart(trend, { x: 20 + HIT_TOLERANCE_PX + 1, y: 500 }, pointToScreen), 'line');
    });

    test('désigne toujours toute la ligne pour une ligne horizontale', () => {
        assert.equal(pickDrawingPart({ id: 's', type: 'horizontal', price: 7500 }, { x: 20, y: 500 }, pointToScreen), 'line');
    });

    test('ignore une poignée qui ne peut pas être placée', () => {
        assert.equal(pickDrawingPart(trend, { x: 20, y: 500 }, () => null), 'line');
    });
});

describe('moveDrawing', () => {
    const daily = ['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06'].map((time) => ({ time }));
    const support = { id: 's', type: 'horizontal', price: 7500 };
    const trend = { id: 't', type: 'trend', points: [{ time: '2026-11-03', price: 7500 }, { time: '2026-11-05', price: 7600 }] };

    test('déplace une ligne horizontale en prix, arrondi à la précision de l’actif, sans tenir compte des bougies', () => {
        assert.deepEqual(moveDrawing(support, 'line', { bars: 3, price: 12.3456 }, daily, 2), { ...support, price: 7512.35 });
    });

    test('refuse un prix nul ou négatif', () => {
        assert.equal(moveDrawing(support, 'line', { bars: 0, price: -7500 }, daily, 2), null);
    });

    test('déplace toute une ligne de tendance en temps et en prix', () => {
        assert.deepEqual(moveDrawing(trend, 'line', { bars: 1, price: -10 }, daily, 2), {
            ...trend,
            points: [{ time: '2026-11-04', price: 7490 }, { time: '2026-11-06', price: 7590 }],
        });
    });

    test('déplace un seul point d’une ligne de tendance', () => {
        assert.deepEqual(moveDrawing(trend, 'start', { bars: -1, price: 5 }, daily, 2).points, [
            { time: '2026-11-02', price: 7505 },
            { time: '2026-11-05', price: 7600 },
        ]);
        assert.deepEqual(moveDrawing(trend, 'end', { bars: 1, price: 0 }, daily, 2).points, [
            { time: '2026-11-03', price: 7500 },
            { time: '2026-11-06', price: 7600 },
        ]);
    });

    test('remet les points dans l’ordre quand un point passe de l’autre côté', () => {
        assert.deepEqual(moveDrawing(trend, 'start', { bars: 3, price: 0 }, daily, 2).points, [
            { time: '2026-11-05', price: 7600 },
            { time: '2026-11-06', price: 7500 },
        ]);
    });

    test('refuse deux points le même jour, un point hors de l’historique ou un prix négatif', () => {
        assert.equal(moveDrawing(trend, 'start', { bars: 2, price: 0 }, daily, 2), null);
        assert.equal(moveDrawing(trend, 'line', { bars: 2, price: 0 }, daily, 2), null);
        assert.equal(moveDrawing(trend, 'line', { bars: 0, price: -7550 }, daily, 2), null);
    });

    test('garde le prolongement d’une ligne de tendance déplacée', () => {
        const extended = { ...trend, extendLeft: true, extendRight: true };

        assert.equal(isExtended(moveDrawing(extended, 'line', { bars: 1, price: 5 }, daily, 2), 'left'), true);
        assert.equal(isExtended(moveDrawing(extended, 'end', { bars: -1, price: 0 }, daily, 2), 'right'), true);
    });

    test('garde l’identifiant et ne modifie pas le tracé d’origine', () => {
        const moved = moveDrawing(trend, 'line', { bars: 1, price: 0 }, daily, 2);

        assert.equal(moved.id, 't');
        assert.equal(trend.points[0].time, '2026-11-03');
    });
});

describe('duplicateDrawing', () => {
    const support = { id: 's', type: 'horizontal', price: 7500 };
    const trend = { id: 't', type: 'trend', points: [{ time: '2026-11-03', price: 7500 }, { time: '2026-11-05', price: 7600 }] };

    test('copie une ligne horizontale décalée en prix, arrondie, avec un nouvel identifiant', () => {
        const copy = duplicateDrawing(support, -12.3456, 2);

        assert.equal(copy.type, 'horizontal');
        assert.equal(copy.price, 7487.65);
        assert.notEqual(copy.id, support.id);
        assert.ok(isValidDrawing(copy));
    });

    test('copie une ligne de tendance parallèle : mêmes dates, prix décalés du même écart', () => {
        const copy = duplicateDrawing(trend, -50, 2);

        assert.deepEqual(copy.points, [{ time: '2026-11-03', price: 7450 }, { time: '2026-11-05', price: 7550 }]);
        assert.notEqual(copy.id, trend.id);
    });

    test('garde les dates d’origine même hors d’une date de bougie (point tracé en 1J, vu en 1S)', () => {
        const daily = { ...trend, points: [{ time: '2026-11-04', price: 7500 }, { time: '2026-11-12', price: 7600 }] };

        assert.deepEqual(duplicateDrawing(daily, 10, 2).points.map(({ time }) => time), ['2026-11-04', '2026-11-12']);
    });

    test('garde le prolongement de l’original sur la copie', () => {
        const copy = duplicateDrawing({ ...trend, extendRight: true }, -50, 2);

        assert.equal(isExtended(copy, 'right'), true);
        assert.equal(isExtended(copy, 'left'), false);
    });

    test('garde la couleur de l’original sur la copie', () => {
        assert.equal(duplicateDrawing({ ...support, color: '#FF5252' }, -10, 2).color, '#FF5252');
        assert.equal(duplicateDrawing({ ...trend, color: '#69F0AE' }, -10, 2).color, '#69F0AE');
    });

    test('donne un identifiant différent à chaque copie', () => {
        assert.notEqual(duplicateDrawing(support, -10, 2).id, duplicateDrawing(support, -10, 2).id);
    });

    test('refuse une copie dont un prix deviendrait nul ou négatif', () => {
        assert.equal(duplicateDrawing({ ...support, price: 5 }, -5, 2), null);
        assert.equal(duplicateDrawing(trend, -7500, 2), null);
    });

    test('ne modifie pas le tracé d’origine', () => {
        duplicateDrawing(trend, -50, 2);

        assert.equal(trend.points[0].price, 7500);
        assert.equal(trend.id, 't');
    });
});

describe('dragDelta', () => {
    const start = { logical: 10.4, price: 7500 };

    test('compte les bougies parcourues, arrondies, et l’écart de prix', () => {
        assert.deepEqual(dragDelta(start, { logical: 13.2, price: 7525.5 }, false), { bars: 3, price: 25.5 });
        assert.deepEqual(dragDelta(start, { logical: 8.1, price: 7480 }, false), { bars: -2, price: -20 });
    });

    test('ne compte aucune bougie pour un déplacement de moins d’une demi-bougie', () => {
        assert.equal(dragDelta(start, { logical: 10.8, price: 7500 }, false).bars, 0);
    });

    test('garde seulement l’écart de prix en déplacement vertical (Maj)', () => {
        assert.deepEqual(dragDelta(start, { logical: 13.2, price: 7525.5 }, true), { bars: 0, price: 25.5 });
    });

    test('garde les dates d’une ligne de tendance déplacée verticalement en 1S', () => {
        const weekly = [{ time: '2026-11-02' }, { time: '2026-11-09' }, { time: '2026-11-16' }];
        // Points tracés en 1J, en milieu de semaine
        const trend = { id: 't', type: 'trend', points: [{ time: '2026-11-04', price: 7500 }, { time: '2026-11-11', price: 7600 }] };
        const moved = moveDrawing(trend, 'line', dragDelta(start, { logical: 11.6, price: 7520 }, true), weekly, 2);

        assert.deepEqual(moved.points, [{ time: '2026-11-04', price: 7520 }, { time: '2026-11-11', price: 7620 }]);
    });
});

describe('toggleExtension et isExtended', () => {
    const trend = { id: 't', type: 'trend', points: [{ time: '2026-11-03', price: 7500 }, { time: '2026-11-05', price: 7600 }] };
    const support = { id: 's', type: 'horizontal', price: 7500 };

    test('une nouvelle ligne de tendance n’est prolongée d’aucun côté', () => {
        const created = createTrendLine({ time: '2026-11-03', price: 7500 }, { time: '2026-11-05', price: 7600 });

        assert.equal(isExtended(created, 'left'), false);
        assert.equal(isExtended(created, 'right'), false);
    });

    test('prolonge un seul côté à la fois, sans toucher au reste du tracé', () => {
        const right = toggleExtension(trend, 'right');

        assert.deepEqual(right, { ...trend, extendRight: true });
        assert.equal(isExtended(right, 'right'), true);
        assert.equal(isExtended(right, 'left'), false);
        assert.deepEqual(toggleExtension(right, 'left'), { ...trend, extendLeft: true, extendRight: true });
    });

    test('retire le prolongement au second appel, sans laisser l’option enregistrée', () => {
        assert.deepEqual(toggleExtension(toggleExtension(trend, 'left'), 'left'), trend);
        assert.equal('extendLeft' in toggleExtension(toggleExtension(trend, 'left'), 'left'), false);
    });

    test('ne modifie pas le tracé d’origine', () => {
        toggleExtension(trend, 'right');

        assert.equal('extendRight' in trend, false);
    });

    test('le tracé prolongé reste valide et se relit tel quel', () => {
        const storage = fakeStorage();
        const both = toggleExtension(toggleExtension(trend, 'left'), 'right');
        saveDrawings(storage, 'LVC.PA', [both]);

        assert.ok(isValidDrawing(both));
        assert.deepEqual(loadDrawings(storage, 'LVC.PA'), [both]);
    });

    test('ne prolonge ni un support ou une résistance, ni un côté inconnu', () => {
        assert.equal(toggleExtension(support, 'right'), null);
        assert.equal(toggleExtension(trend, 'haut'), null);
        assert.equal(isExtended({ ...support, extendRight: true }, 'right'), false);
    });
});

describe('extendSegment', () => {
    // Pente de -1 : de (20, 500) à (90, 430)
    const start = { x: 20, y: 500 };
    const end = { x: 90, y: 430 };
    const width = 300;

    test('rend le segment tel quel sans prolongement', () => {
        assert.deepEqual(extendSegment(start, end, {}, width), [start, end]);
    });

    test('prolonge jusqu’au bord gauche, au bord droit, ou des deux côtés en suivant la pente', () => {
        assert.deepEqual(extendSegment(start, end, { left: true }, width), [{ x: 0, y: 520 }, end]);
        assert.deepEqual(extendSegment(start, end, { right: true }, width), [start, { x: 300, y: 220 }]);
        assert.deepEqual(extendSegment(start, end, { left: true, right: true }, width), [{ x: 0, y: 520 }, { x: 300, y: 220 }]);
    });

    test('garde une extrémité déjà hors du panneau de son côté', () => {
        const offLeft = { x: -50, y: 570 };
        const offRight = { x: 350, y: 170 };

        assert.deepEqual(extendSegment(offLeft, end, { left: true }, width), [offLeft, end]);
        assert.deepEqual(extendSegment(start, offRight, { right: true }, width), [start, offRight]);
    });

    test('prolonge un segment entièrement hors du panneau jusqu’au bord, du côté demandé', () => {
        // Segment à gauche du panneau, prolongé vers la droite : il traverse le panneau
        assert.deepEqual(extendSegment({ x: -100, y: 620 }, { x: -50, y: 570 }, { right: true }, width)[1], { x: 300, y: 220 });
    });

    test('ne prolonge pas une ligne verticale', () => {
        const top = { x: 20, y: 400 };

        assert.deepEqual(extendSegment(start, top, { left: true, right: true }, width), [start, top]);
    });
});

describe('couleur des tracés', () => {
    const support = { id: 's', type: 'horizontal', price: 7500 };
    const trend = { id: 't', type: 'trend', points: [{ time: '2026-11-03', price: 7500 }, { time: '2026-11-05', price: 7600 }] };

    test('propose huit couleurs distinctes au format #RRGGBB, la couleur par défaut en premier', () => {
        const values = DRAWING_COLORS.map(({ value }) => value);

        assert.equal(values.length, 8);
        assert.equal(new Set(values).size, 8);
        assert.equal(values[0], DEFAULT_DRAWING_COLOR);
        assert.ok(values.every((value) => /^#[0-9A-F]{6}$/.test(value)), values.join(', '));
        assert.ok(DRAWING_COLORS.every(({ name }) => typeof name === 'string' && name !== ''));
    });

    test('évite les couleurs qui ont déjà un sens sur le graphique', () => {
        // Bleu des niveaux, ambre du PRU, cyan et rose des SMA, violets de Bollinger et du RSI, vert et rouge des bougies
        const reserved = ['#2962FF', '#F59E0B', '#00BCD4', '#EC407A', '#9C27B0', '#7E57C2', '#089981', '#F23645'];

        assert.deepEqual(DRAWING_COLORS.filter(({ value }) => reserved.includes(value)), []);
    });

    test('un tracé sans couleur choisie est gris clair, y compris un tracé neuf', () => {
        assert.equal(drawingColor(support), DEFAULT_DRAWING_COLOR);
        assert.equal(drawingColor(createHorizontalLine(7500)), DEFAULT_DRAWING_COLOR);
        assert.equal(drawingColor(createTrendLine({ time: '2026-11-03', price: 7500 }, { time: '2026-11-05', price: 7600 })), DEFAULT_DRAWING_COLOR);
    });

    test('change la couleur d’un support ou d’une ligne de tendance, sans toucher au reste', () => {
        assert.deepEqual(setDrawingColor(support, '#FF5252'), { ...support, color: '#FF5252' });
        assert.deepEqual(setDrawingColor({ ...trend, extendRight: true }, '#69F0AE'), { ...trend, extendRight: true, color: '#69F0AE' });
        assert.equal(drawingColor(setDrawingColor(trend, '#69F0AE')), '#69F0AE');
    });

    test('enregistre la couleur en majuscules', () => {
        assert.equal(setDrawingColor(support, '#ff5252').color, '#FF5252');
    });

    test('n’enregistre pas la couleur par défaut : le tracé revient au format d’origine', () => {
        const red = setDrawingColor(trend, '#FF5252');

        assert.deepEqual(setDrawingColor(red, DEFAULT_DRAWING_COLOR), trend);
        assert.equal('color' in setDrawingColor(red, DEFAULT_DRAWING_COLOR.toLowerCase()), false);
    });

    test('accepte une couleur hors de la palette', () => {
        assert.equal(setDrawingColor(support, '#123ABC').color, '#123ABC');
    });

    test('refuse un code qui n’est pas une couleur #RRGGBB', () => {
        for (const color of ['rouge', '#FFF', '#FF52520', 'FF5252', '#GG5252', '', null, undefined, 0xff5252]) {
            assert.equal(setDrawingColor(support, color), null, String(color));
        }
    });

    test('ne modifie pas le tracé d’origine', () => {
        setDrawingColor(support, '#FF5252');

        assert.equal('color' in support, false);
    });

    test('garde la couleur au déplacement', () => {
        const daily = ['2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06'].map((time) => ({ time }));

        assert.equal(moveDrawing({ ...support, color: '#FFEB3B' }, 'line', { bars: 0, price: 5 }, daily, 2).color, '#FFEB3B');
        assert.equal(moveDrawing({ ...trend, color: '#FFEB3B' }, 'line', { bars: 1, price: 5 }, daily, 2).color, '#FFEB3B');
    });

    test('accepte au chargement un tracé coloré ou sans couleur, écarte une couleur mal formée', () => {
        assert.equal(isValidDrawing({ ...support, color: '#FF5252' }), true);
        assert.equal(isValidDrawing({ ...trend, color: '#ff5252' }), true);
        for (const color of ['rouge', '#FFF', null, 42]) {
            assert.equal(isValidDrawing({ ...support, color }), false, String(color));
            assert.equal(isValidDrawing({ ...trend, color }), false, String(color));
        }
    });

    test('un tracé coloré se relit tel quel', () => {
        const storage = fakeStorage();
        const drawings = [setDrawingColor(support, '#FF5252'), setDrawingColor(trend, '#E040FB')];
        saveDrawings(storage, '^FCHI', drawings);

        assert.deepEqual(loadDrawings(storage, '^FCHI'), drawings);
    });
});

describe('épaisseur des tracés', () => {
    const support = { id: 's', type: 'horizontal', price: 7500 };
    const trend = { id: 't', type: 'trend', points: [{ time: '2026-11-03', price: 7500 }, { time: '2026-11-05', price: 7600 }] };

    test('propose 1 à 4 px, 1 px par défaut', () => {
        assert.deepEqual(DRAWING_WIDTHS, [1, 2, 3, 4]);
        assert.equal(DEFAULT_DRAWING_WIDTH, 1);
    });

    test('un tracé sans épaisseur choisie fait 1 px, y compris un tracé neuf', () => {
        assert.equal(drawingWidth(support), 1);
        assert.equal(drawingWidth(createHorizontalLine(7500)), 1);
        assert.equal(drawingWidth(createTrendLine({ time: '2026-11-03', price: 7500 }, { time: '2026-11-05', price: 7600 })), 1);
    });

    test('change l’épaisseur d’un support ou d’une ligne de tendance, sans toucher au reste', () => {
        assert.deepEqual(setDrawingWidth(support, 3), { ...support, width: 3 });
        assert.deepEqual(setDrawingWidth({ ...trend, color: '#FF5252', extendRight: true }, 4), { ...trend, color: '#FF5252', extendRight: true, width: 4 });
        assert.equal(drawingWidth(setDrawingWidth(trend, 2)), 2);
    });

    test('n’enregistre pas l’épaisseur par défaut : le tracé revient au format d’origine', () => {
        const thick = setDrawingWidth(trend, 4);

        assert.deepEqual(setDrawingWidth(thick, 1), trend);
        assert.equal('width' in setDrawingWidth(thick, 1), false);
    });

    test('refuse une épaisseur hors de la liste', () => {
        for (const width of [0, 5, 2.5, -1, '2', null, undefined, NaN]) {
            assert.equal(setDrawingWidth(support, width), null, String(width));
        }
    });

    test('ne modifie pas le tracé d’origine', () => {
        setDrawingWidth(support, 3);

        assert.equal('width' in support, false);
    });

    test('garde l’épaisseur au déplacement et sur la copie', () => {
        const daily = ['2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06'].map((time) => ({ time }));

        assert.equal(moveDrawing({ ...support, width: 3 }, 'line', { bars: 0, price: 5 }, daily, 2).width, 3);
        assert.equal(moveDrawing({ ...trend, width: 3 }, 'line', { bars: 1, price: 5 }, daily, 2).width, 3);
        assert.equal(duplicateDrawing({ ...support, width: 2 }, -10, 2).width, 2);
        assert.equal(duplicateDrawing({ ...trend, width: 4 }, -10, 2).width, 4);
    });

    test('accepte au chargement un tracé avec ou sans épaisseur, écarte une épaisseur hors de la liste', () => {
        assert.equal(isValidDrawing({ ...support, width: 4 }), true);
        assert.equal(isValidDrawing({ ...trend, width: 2 }), true);
        for (const width of [0, 5, 1.5, '2', null]) {
            assert.equal(isValidDrawing({ ...support, width }), false, String(width));
            assert.equal(isValidDrawing({ ...trend, width }), false, String(width));
        }
    });

    test('un tracé épaissi se relit tel quel', () => {
        const storage = fakeStorage();
        const drawings = [setDrawingWidth(support, 3), setDrawingWidth(setDrawingColor(trend, '#E040FB'), 2)];
        saveDrawings(storage, 'LVC.PA', drawings);

        assert.deepEqual(loadDrawings(storage, 'LVC.PA'), drawings);
    });
});

describe('archiveDrawings', () => {
    test('met les tracés de côté : ils ne sont plus lus, mais leur contenu est gardé tel quel', () => {
        const content = JSON.stringify({ version: 1, drawings: [{ id: 'a', type: 'horizontal', price: 7500 }, { id: 'invalide' }] });
        const storage = fakeStorage({ [storageKey('^FCHI')]: content });

        assert.equal(archiveDrawings(storage, '^FCHI'), true);

        assert.deepEqual(loadDrawings(storage, '^FCHI'), []);
        assert.deepEqual([...storage.items], [[archiveKey('^FCHI'), content]]);
    });

    test('ne touche pas aux tracés des autres actifs', () => {
        const storage = fakeStorage();
        const drawings = [createHorizontalLine(41)];
        saveDrawings(storage, '^FCHI', [createHorizontalLine(7500)]);
        saveDrawings(storage, 'LVC.PA', drawings);

        archiveDrawings(storage, '^FCHI');

        assert.deepEqual(loadDrawings(storage, 'LVC.PA'), drawings);
    });

    test('sans tracé enregistré, ne fait rien et garde la copie précédente', () => {
        const storage = fakeStorage({ [archiveKey('^FCHI')]: 'copie' });

        assert.equal(archiveDrawings(storage, '^FCHI'), false);
        assert.deepEqual([...storage.items], [[archiveKey('^FCHI'), 'copie']]);
    });

    test('garde l\'original si la copie est refusée', () => {
        const storage = fakeStorage();
        const drawings = [createHorizontalLine(7500)];
        saveDrawings(storage, '^FCHI', drawings);
        storage.setItem = () => {
            throw new Error('QuotaExceededError');
        };

        assert.equal(archiveDrawings(storage, '^FCHI'), false);
        assert.deepEqual(loadDrawings(storage, '^FCHI'), drawings);
    });

    test('ne fait rien si le stockage est désactivé', () => {
        assert.equal(archiveDrawings(null, '^FCHI'), false);
    });
});
