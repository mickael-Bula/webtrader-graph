// Tests du dessin des lignes de tendance, sans graphique ni navigateur. Lancement : node --test tests/JavaScript/
import { describe, test } from 'node:test';
import assert from 'node:assert/strict';
import { TrendLinesPrimitive } from '../../assets/dashboard/trend_line.js';

// Position fictive : 10 pixels par jour de novembre, 1 pixel par point de prix sous 8000
const toScreen = ({ time, price }) => ({ x: 10 * Number(time.slice(8, 10)), y: 8000 - price });
const line = (start, end) => ({ id: start, type: 'trend', points: [{ time: start, price: 7500 }, { time: end, price: 7600 }] });

/**
 * Faux canevas : enregistre les segments tracés (en pixels physiques) et les points pleins
 */
function fakeTarget(pixelRatio = 1) {
    const calls = { segments: [], markers: [], dashed: [] };
    let path = [];
    let dash = [];
    const context = {
        save() {},
        restore() {},
        beginPath() { path = []; },
        moveTo(x, y) { path.push([x, y]); },
        lineTo(x, y) { path.push([x, y]); },
        stroke() { calls.segments.push(path); calls.dashed.push(dash.length > 0); },
        arc(x, y) { path = [[x, y]]; },
        fill() { calls.markers.push(path[0]); },
        setLineDash(segments) { dash = segments; },
    };
    const target = {
        useBitmapCoordinateSpace: (draw) => draw({ context, horizontalPixelRatio: pixelRatio, verticalPixelRatio: pixelRatio }),
    };

    return { target, calls };
}

function render(primitive, pixelRatio) {
    primitive.updateAllViews();
    const { target, calls } = fakeTarget(pixelRatio);
    primitive.paneViews()[0].renderer().draw(target);

    return calls;
}

describe('TrendLinesPrimitive', () => {
    test('trace chaque ligne de tendance entre ses deux points', () => {
        const primitive = new TrendLinesPrimitive(toScreen);
        primitive.setLines([line('2026-11-02', '2026-11-09'), line('2026-11-10', '2026-11-20')]);

        const calls = render(primitive);

        assert.deepEqual(calls.segments, [[[20, 500], [90, 400]], [[100, 500], [200, 400]]]);
        assert.deepEqual(calls.markers, []);
    });

    test('convertit les positions en pixels physiques sur un écran haute densité', () => {
        const primitive = new TrendLinesPrimitive(toScreen);
        primitive.setLines([line('2026-11-02', '2026-11-09')]);

        assert.deepEqual(render(primitive, 2).segments, [[[40, 1000], [180, 800]]]);
    });

    test('ne trace pas une ligne dont un point ne peut pas être placé', () => {
        const partial = (point) => (point.time === '2026-11-02' ? null : toScreen(point));
        const primitive = new TrendLinesPrimitive(partial);
        primitive.setLines([line('2026-11-02', '2026-11-09'), line('2026-11-10', '2026-11-20')]);

        assert.deepEqual(render(primitive).segments, [[[100, 500], [200, 400]]]);
    });

    test('montre le départ seul tant que le curseur n’est pas sur une bougie', () => {
        const primitive = new TrendLinesPrimitive(toScreen);
        primitive.setPreview({ start: { time: '2026-11-02', price: 7500 }, end: null });

        const calls = render(primitive);

        assert.deepEqual(calls.markers, [[20, 500]]);
        assert.deepEqual(calls.segments, []);
    });

    test('trace l’aperçu en tirets du départ au point survolé', () => {
        const primitive = new TrendLinesPrimitive(toScreen);
        primitive.setLines([line('2026-11-10', '2026-11-20')]);
        primitive.setPreview({ start: { time: '2026-11-02', price: 7500 }, end: { time: '2026-11-05', price: 7550 } });

        const calls = render(primitive);

        assert.deepEqual(calls.segments, [[[100, 500], [200, 400]], [[20, 500], [50, 450]]]);
        assert.deepEqual(calls.dashed, [false, true]);
        assert.deepEqual(calls.markers, [[20, 500]]);
    });

    test('retire l’aperçu', () => {
        const primitive = new TrendLinesPrimitive(toScreen);
        primitive.setPreview({ start: { time: '2026-11-02', price: 7500 }, end: null });
        primitive.setPreview(null);

        const calls = render(primitive);

        assert.deepEqual(calls.markers, []);
        assert.deepEqual(calls.segments, []);
    });

    test('demande un nouveau rendu au graphique quand les lignes ou l’aperçu changent', () => {
        let updates = 0;
        const primitive = new TrendLinesPrimitive(toScreen);
        // Avant d'être attachée au graphique, la primitive ne demande rien
        primitive.setLines([]);
        primitive.attached({ requestUpdate: () => { updates += 1; } });

        primitive.setLines([line('2026-11-02', '2026-11-09')]);
        primitive.setPreview(null);
        primitive.detached();
        primitive.setLines([]);

        assert.equal(updates, 2);
    });
});
