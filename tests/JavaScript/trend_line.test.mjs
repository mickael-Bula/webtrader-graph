// Tests du dessin des lignes de tendance, sans graphique ni navigateur. Lancement : node --test tests/JavaScript/
import { describe, test } from 'node:test';
import assert from 'node:assert/strict';
import { TrendLinesPrimitive } from '../../assets/dashboard/trend_line.js';

// Position fictive : 10 pixels par jour de novembre, 1 pixel par point de prix sous 8000
const toScreen = ({ time, price }) => ({ x: 10 * Number(time.slice(8, 10)), y: 8000 - price });
// Largeur fictive du panneau des prix, en pixels CSS
const PANE_WIDTH = 300;
const line = (start, end) => ({ id: start, type: 'trend', points: [{ time: start, price: 7500 }, { time: end, price: 7600 }] });

/**
 * Faux canevas : enregistre, en pixels physiques, les segments tracés (avec leur style), les cercles pleins
 * (point de départ de l'aperçu) et les cercles creux (poignées d'une ligne sélectionnée)
 */
function fakeTarget(pixelRatio = 1, width = PANE_WIDTH) {
    const calls = { segments: [], dashed: [], colors: [], widths: [], markers: [], handles: [] };
    let path = [];
    let circle = null;
    let dash = [];
    const context = {
        strokeStyle: null,
        fillStyle: null,
        lineWidth: null,
        save() {},
        restore() {},
        beginPath() { path = []; circle = null; },
        moveTo(x, y) { path.push([x, y]); },
        lineTo(x, y) { path.push([x, y]); },
        arc(x, y, radius) { circle = { center: [x, y], radius, fill: null }; },
        fill() {
            circle.fill = this.fillStyle;
            // Un cercle plein et non cerclé est un point de départ ; s'il est cerclé ensuite, c'est une poignée
            calls.markers.push(circle.center);
        },
        stroke() {
            if (circle !== null) {
                calls.markers.pop();
                calls.handles.push({ center: circle.center, radius: circle.radius, fill: circle.fill, color: this.strokeStyle });
                return;
            }
            calls.segments.push(path);
            calls.dashed.push(dash.length > 0);
            calls.colors.push(this.strokeStyle);
            calls.widths.push(this.lineWidth);
        },
        setLineDash(segments) { dash = segments; },
    };
    const target = {
        useBitmapCoordinateSpace: (draw) => draw({
            context,
            mediaSize: { width, height: 600 },
            horizontalPixelRatio: pixelRatio,
            verticalPixelRatio: pixelRatio,
        }),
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

    test('prolonge une ligne de tendance jusqu’au bord du panneau, du côté demandé', () => {
        // Du (20, 500) au (90, 400) : pente de -10/7 pixel par pixel
        const base = line('2026-11-02', '2026-11-09');
        const primitive = new TrendLinesPrimitive(toScreen);

        primitive.setLines([{ ...base, extendRight: true }]);
        assert.deepEqual(render(primitive).segments, [[[20, 500], [300, 100]]]);

        primitive.setLines([{ ...base, extendLeft: true }]);
        const [[[x, y], end]] = render(primitive).segments;
        assert.deepEqual([x, end], [0, [90, 400]]);
        assert.ok(Math.abs(y - (500 + 200 / 7)) < 1e-9);
    });

    test('prolonge en pixels physiques jusqu’au bord sur un écran haute densité', () => {
        const primitive = new TrendLinesPrimitive(toScreen);
        primitive.setLines([{ ...line('2026-11-02', '2026-11-09'), extendRight: true }]);

        assert.deepEqual(render(primitive, 2).segments, [[[40, 1000], [600, 200]]]);
    });

    test('garde les poignées d’une ligne prolongée sur ses deux points', () => {
        const primitive = new TrendLinesPrimitive(toScreen);
        const extended = { ...line('2026-11-02', '2026-11-09'), extendLeft: true, extendRight: true };
        primitive.setLines([extended], extended.id);

        assert.deepEqual(render(primitive).handles.map(({ center }) => center), [[20, 500], [90, 400]]);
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

    test('trace les lignes non sélectionnées en gris, 1 px, sans poignée', () => {
        const primitive = new TrendLinesPrimitive(toScreen);
        primitive.setLines([line('2026-11-02', '2026-11-09')]);

        const calls = render(primitive);

        assert.deepEqual(calls.colors, ['#B2B5BE']);
        assert.deepEqual(calls.widths, [1]);
        assert.deepEqual(calls.handles, []);
    });

    test('trace chaque ligne dans sa couleur', () => {
        const primitive = new TrendLinesPrimitive(toScreen);
        primitive.setLines([{ ...line('2026-11-02', '2026-11-09'), color: '#FF5252' }, line('2026-11-10', '2026-11-20')]);

        assert.deepEqual(render(primitive).colors, ['#FF5252', '#B2B5BE']);
    });

    test('trace chaque ligne dans son épaisseur', () => {
        const primitive = new TrendLinesPrimitive(toScreen);
        primitive.setLines([{ ...line('2026-11-02', '2026-11-09'), width: 3 }, line('2026-11-10', '2026-11-20')]);

        assert.deepEqual(render(primitive).widths, [3, 1]);
    });

    test('met en évidence la ligne sélectionnée par une poignée creuse à chaque point, sans changer sa couleur ni son épaisseur', () => {
        const primitive = new TrendLinesPrimitive(toScreen);
        primitive.setLines([line('2026-11-02', '2026-11-09'), { ...line('2026-11-10', '2026-11-20'), color: '#69F0AE', width: 4 }], '2026-11-10');

        const calls = render(primitive);

        assert.deepEqual(calls.colors, ['#B2B5BE', '#69F0AE']);
        assert.deepEqual(calls.widths, [1, 4]);
        assert.deepEqual(calls.handles, [
            { center: [100, 500], radius: 4, fill: '#0B0E14', color: '#69F0AE' },
            { center: [200, 400], radius: 4, fill: '#0B0E14', color: '#69F0AE' },
        ]);
        assert.deepEqual(calls.markers, []);
    });

    test('agrandit l’épaisseur et les poignées sur un écran haute densité', () => {
        const primitive = new TrendLinesPrimitive(toScreen);
        primitive.setLines([{ ...line('2026-11-02', '2026-11-09'), width: 2 }], '2026-11-02');

        const calls = render(primitive, 2);

        assert.deepEqual(calls.widths, [4]);
        assert.deepEqual(calls.handles.map(({ center, radius }) => ({ center, radius })), [
            { center: [40, 1000], radius: 8 },
            { center: [180, 800], radius: 8 },
        ]);
    });

    test('trace l’aperçu en gris, 1 px, après une ligne sélectionnée d’une autre couleur et d’une autre épaisseur', () => {
        const primitive = new TrendLinesPrimitive(toScreen);
        primitive.setLines([{ ...line('2026-11-10', '2026-11-20'), color: '#FFFFFF', width: 3 }], '2026-11-10');
        primitive.setPreview({ start: { time: '2026-11-02', price: 7500 }, end: { time: '2026-11-05', price: 7550 } });

        const calls = render(primitive);

        assert.deepEqual(calls.colors, ['#FFFFFF', '#B2B5BE']);
        assert.deepEqual(calls.widths, [3, 1]);
        assert.deepEqual(calls.markers, [[20, 500]]);
    });

    test('indique au graphique le curseur choisi au survol d’un tracé', () => {
        const primitive = new TrendLinesPrimitive(toScreen);
        const positions = [];
        primitive.setCursorResolver((position) => {
            positions.push(position);

            return position.x === 20 ? 'move' : null;
        });

        assert.deepEqual(primitive.hitTest(20, 500), { cursorStyle: 'move', externalId: 'user-drawing', zOrder: 'top' });
        assert.equal(primitive.hitTest(300, 500), null);
        assert.deepEqual(positions, [{ x: 20, y: 500 }, { x: 300, y: 500 }]);
    });

    test('laisse le curseur du graphique tant qu’aucune règle de curseur n’est donnée', () => {
        assert.equal(new TrendLinesPrimitive(toScreen).hitTest(20, 500), null);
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
