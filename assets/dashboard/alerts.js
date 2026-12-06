import { ASSETS_CONFIG } from './state.js';

/**
 * Alertes de prix actives initiales
 */
let PRICE_ALERTS = [
    { id: 1, symbol: 'LQQ.PA', condition: 'above', target: 11.00, active: true },
    { id: 2, symbol: 'PUST.PA', condition: 'below', target: 85.00, active: true }
];

/**
 * Ajoute une alerte en tête de liste
 */
export function addAlert(symbol, condition, target) {
    PRICE_ALERTS.unshift({
        id: Date.now(),
        symbol,
        condition,
        target,
        active: true
    });
}

/**
 * Affiche la liste des alertes de prix actives
 */
export function renderAlertsList() {
    const container = document.getElementById('alerts-list');
    container.innerHTML = '';
    document.getElementById('alerts-count-badge').textContent = PRICE_ALERTS.length;

    if (PRICE_ALERTS.length === 0) {
        container.innerHTML = `<div class="col-span-2 text-center py-4 text-xs text-tv-muted">Aucune alerte active. Créez une alerte ci-dessus.</div>`;
        return;
    }

    PRICE_ALERTS.forEach(alert => {
        const config = ASSETS_CONFIG[alert.symbol];
        const condLabel = alert.condition === 'above' ? 'Franchit ≥' : 'Casse ≤';
        const card = document.createElement('div');
        card.className = 'flex items-center justify-between bg-tv-bg border border-tv-border rounded-lg px-3 py-2 text-xs';
        card.innerHTML = `
            <div class="flex items-center gap-2.5">
                <span class="w-2 h-2 rounded-full bg-tv-amber"></span>
                <div>
                    <span class="font-bold text-white">${alert.symbol}</span>
                    <span class="text-tv-muted mx-1.5">${condLabel}</span>
                    <span class="font-mono font-semibold text-white tabular-nums">${alert.target.toFixed(config.decimals)} ${config.currencySymbol}</span>
                </div>
            </div>
            <button data-id="${alert.id}" class="delete-alert-btn text-tv-muted hover:text-tv-red p-1 transition-colors" title="Supprimer l'alerte">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        `;
        container.appendChild(card);
    });

    document.querySelectorAll('.delete-alert-btn').forEach(btn => {
        btn.addEventListener('click', (e) => {
            const id = Number(e.currentTarget.getAttribute('data-id'));
            PRICE_ALERTS = PRICE_ALERTS.filter(a => a.id !== id);
            renderAlertsList();
        });
    });
}
