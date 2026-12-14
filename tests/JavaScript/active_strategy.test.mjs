// Tests de la vue de la card « Stratégie active ». Lancement : node --test tests/JavaScript/
import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { activeStrategyView } from '../../assets/dashboard/active_strategy.js';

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
