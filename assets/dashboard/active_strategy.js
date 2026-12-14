/**
 * Vue de la card « Stratégie active » : celle du sélecteur de niveaux du graphique ; quand les niveaux sont masqués,
 * la vue par défaut (positions en cours s'il y en a, sinon ordres en attente)
 */
export function activeStrategyView(strategyLevels, defaultView) {
    return strategyLevels === 'hidden' ? defaultView : strategyLevels;
}

/**
 * Affiche la vue de la card qui correspond au sélecteur, masque l'autre et positionne le switch
 */
export function syncActiveStrategy(strategyLevels) {
    const card = document.getElementById('active-strategy');
    if (!card) return;

    const view = activeStrategyView(strategyLevels, card.dataset.defaultView);
    for (const name of ['held', 'pending']) {
        document.getElementById(`active-strategy-${name}`).hidden = name !== view;
    }
    const toggle = document.querySelector(`input[name="active-strategy-view"][value="${view}"]`);
    if (toggle) toggle.checked = true;
}

/**
 * Choisit la vue depuis le switch de la card : passe par le sélecteur de niveaux du graphique, qui reste la source de vérité
 * et redessine à la fois le graphique et la card
 */
export function selectStrategyView(view) {
    const radio = document.querySelector(`input[name="strategy-levels"][value="${view}"]`);
    if (!radio || radio.checked) return;

    radio.checked = true;
    radio.dispatchEvent(new Event('change', { bubbles: true }));
}
