// Tests de la vue de la card « Stratégie active ». Lancement : node --test tests/JavaScript/
import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { activeStrategyView, selectStrategyView } from '../../assets/dashboard/active_strategy.js';

describe('vue de la stratégie active', () => {
    test('suit le sélecteur de niveaux du graphique', () => {
        assert.equal(activeStrategyView('held', 'pending'), 'held');
        assert.equal(activeStrategyView('pending', 'held'), 'pending');
    });

    test('revient à la vue par défaut quand les niveaux sont masqués', () => {
        assert.equal(activeStrategyView('hidden', 'held'), 'held');
        assert.equal(activeStrategyView('hidden', 'pending'), 'pending');
    });
});

describe('switch de la stratégie active', () => {
    const originalDocument = globalThis.document;

    /** Faux document : un seul bouton radio de niveaux, dont on enregistre les événements */
    function stubRadio(checked) {
        const radio = { checked, events: [], dispatchEvent(event) { this.events.push(event.type); } };
        globalThis.document = { querySelector: (selector) => (selector.includes('value="pending"') ? radio : null) };

        return radio;
    }

    test('coche le radio du graphique et déclenche son changement', () => {
        const radio = stubRadio(false);
        selectStrategyView('pending');
        assert.equal(radio.checked, true);
        assert.deepEqual(radio.events, ['change']);
        globalThis.document = originalDocument;
    });

    test('ne fait rien si la vue est déjà celle du graphique', () => {
        const radio = stubRadio(true);
        selectStrategyView('pending');
        assert.deepEqual(radio.events, []);
        globalThis.document = originalDocument;
    });

    test('ignore une vue sans radio', () => {
        stubRadio(false);
        assert.doesNotThrow(() => selectStrategyView('held'));
        globalThis.document = originalDocument;
    });
});
