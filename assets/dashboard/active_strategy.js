/**
 * Vue de la card « Stratégie active » : celle du sélecteur de niveaux du graphique ; quand les niveaux sont masqués,
 * la vue par défaut (positions en cours s'il y en a, sinon ordres en attente)
 */
export function activeStrategyView(strategyLevels, defaultView) {
    return strategyLevels === 'hidden' ? defaultView : strategyLevels;
}

/**
 * Affiche la vue de la card qui correspond au sélecteur et masque l'autre
 */
export function syncActiveStrategy(strategyLevels) {
    const card = document.getElementById('active-strategy');
    if (!card) return;

    const view = activeStrategyView(strategyLevels, card.dataset.defaultView);
    for (const name of ['held', 'pending']) {
        document.getElementById(`active-strategy-${name}`).hidden = name !== view;
    }
}
