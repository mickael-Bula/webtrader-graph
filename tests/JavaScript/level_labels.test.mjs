// Tests des badges des niveaux de la stratégie, sans graphique ni navigateur. Lancement : node --test tests/JavaScript/
import { describe, test } from 'node:test';
import assert from 'node:assert/strict';
import { layoutLabels, LevelLabelsPrimitive } from '../../assets/dashboard/level_labels.js';

const PANE = { width: 600, height: 400 };
const label = (title, y, width = 50) => ({ title, y, width });
const positions = (labels) => Object.fromEntries(labels.map(({ title, x, y }) => [title, [x, y]]));

describe('Placement des badges', () => {
    test('des niveaux éloignés sont alignés à gauche, chacun à sa hauteur', () => {
        const labels = layoutLabels([label('Achat R1', 100), label('Achat R2', 200)], PANE);

        assert.deepEqual(positions(labels), { 'Achat R1': [4, 100], 'Achat R2': [4, 200] });
    });

    test('des niveaux proches sont côte à côte, sans changer de hauteur', () => {
        const labels = layoutLabels([label('PRU', 110, 30), label('Achat R1', 100), label('Cible R1', 105)], PANE);

        assert.deepEqual(positions(labels), { 'Achat R1': [4, 100], 'Cible R1': [58, 105], PRU: [112, 110] });
    });

    test('deux niveaux au même prix restent lisibles tous les deux', () => {
        const labels = layoutLabels([label('Achat R1', 100), label('PRU', 100, 30)], PANE);

        assert.deepEqual(positions(labels), { 'Achat R1': [4, 100], PRU: [58, 100] });
    });

    test('un badge reprend la place libre à gauche quand seul le voisin décalé le touche', () => {
        const labels = layoutLabels([label('A', 100), label('B', 110), label('C', 120)], PANE);

        assert.deepEqual(positions(labels), { A: [4, 100], B: [58, 110], C: [4, 120] });
    });

    test('des niveaux distants de la hauteur d\'un badge ne se gênent pas', () => {
        const labels = layoutLabels([label('A', 100), label('B', 117)], PANE);

        assert.deepEqual(positions(labels), { A: [4, 100], B: [4, 117] });
    });

    test('un badge à la hauteur de la légende passe à sa droite', () => {
        const legend = { right: 300, bottom: 60 };
        const labels = layoutLabels([label('Plus haut', 40), label('Limite', 65), label('Achat R1', 100)], PANE, legend);

        assert.deepEqual(positions(labels), { 'Plus haut': [304, 40], Limite: [304, 65], 'Achat R1': [4, 100] });
    });

    test('un niveau hors du panneau ou sans position n\'a pas de badge', () => {
        const labels = layoutLabels([label('Au-dessus', -1), label('Au-dessous', 401), label('Inconnu', null)], PANE);

        assert.deepEqual(labels, []);
    });

    test('sur un panneau étroit, un badge ne sort pas du bord droit', () => {
        const labels = layoutLabels([label('Plus haut', 40)], { width: 320, height: 400 }, { right: 310, bottom: 60 });

        assert.deepEqual(positions(labels), { 'Plus haut': [266, 40] });
    });
});

/**
 * Faux canevas : 6 pixels par caractère ; enregistre les fonds et les textes dessinés, avec leur couleur
 */
function fakeTarget() {
    const calls = { boxes: [], texts: [] };
    let box = null;
    const context = {
        fillStyle: null,
        save() {},
        restore() {},
        beginPath() { box = null; },
        measureText: (text) => ({ width: 6 * text.length }),
        roundRect(x, y, width, height) { box = [x, y, width, height]; },
        fill() { calls.boxes.push({ box, color: this.fillStyle }); },
        fillText(text, x, y) { calls.texts.push({ text, x, y, color: this.fillStyle }); },
    };

    return { calls, useMediaCoordinateSpace: (callback) => callback({ context, mediaSize: PANE }) };
}

function drawnBy(primitive) {
    const target = fakeTarget();
    primitive.updateAllViews();
    primitive.paneViews()[0].renderer().draw(target);

    return target.calls;
}

describe('Dessin des badges', () => {
    // Position fictive : 1 pixel par point de prix sous 8000
    const toY = (price) => 8000 - price;

    test('un badge a la couleur de son niveau et un texte blanc', () => {
        const primitive = new LevelLabelsPrimitive(toY);
        primitive.setLevels([{ price: 7900, title: 'PRU', color: '#F59E0B' }]);

        assert.deepEqual(drawnBy(primitive), {
            boxes: [{ box: [4, 91.5, 28, 17], color: '#F59E0B' }],
            texts: [{ text: 'PRU', x: 9, y: 100, color: '#FFFFFF' }],
        });
    });

    test('la place de la légende est relue à chaque mise à jour', () => {
        let legend = null;
        const primitive = new LevelLabelsPrimitive(toY, () => legend);
        primitive.setLevels([{ price: 7980, title: 'Plus haut', color: '#787B86' }]);
        assert.equal(drawnBy(primitive).texts[0].x, 9);

        legend = { right: 200, bottom: 50 };
        assert.equal(drawnBy(primitive).texts[0].x, 209);
    });

    test('de nouveaux niveaux remplacent les anciens et demandent un nouveau dessin', () => {
        const primitive = new LevelLabelsPrimitive(toY);
        let updates = 0;
        primitive.attached({ requestUpdate: () => updates++ });
        primitive.setLevels([{ price: 7900, title: 'Achat R1', color: '#2962FF' }]);
        primitive.setLevels([]);

        assert.equal(updates, 2);
        assert.deepEqual(drawnBy(primitive), { boxes: [], texts: [] });
    });

    test('les badges passent au-dessus des bougies', () => {
        assert.equal(new LevelLabelsPrimitive(toY).paneViews()[0].zOrder(), 'top');
    });
});
