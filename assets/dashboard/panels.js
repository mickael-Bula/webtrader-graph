import { displayedCurrency } from './currency.js';
import { ASSETS_CONFIG, state } from './state.js';

/**
 * Met à jour les informations de prix en grand dans la barre supérieure
 */
export function updateHeaderUI() {
    const symbol = state.currentSymbol;
    const config = ASSETS_CONFIG[symbol];
    const quote = state.latestQuotes[symbol];
    if (!quote) return;

    document.getElementById('asset-selector').value = symbol;
    document.getElementById('header-price').textContent = quote.price.toFixed(config.decimals);
    // Le choix $ / € remplace la devise des actifs convertibles
    const isConvertible = Boolean(config.isConvertible);
    document.getElementById('header-currency').textContent = config.currency;
    document.getElementById('header-currency').classList.toggle('hidden', isConvertible);
    document.getElementById('currency-switch').classList.toggle('hidden', !isConvertible);
    document.getElementById('header-date').textContent = quote.date.split('-').reverse().join('/');

    const isPos = quote.change >= 0;
    const badge = document.getElementById('header-change-badge');
    badge.className = `flex items-center gap-1 px-2 py-0.5 rounded-md text-xs font-semibold tabular-nums transition-colors ${
        isPos ? 'bg-tv-green/15 text-tv-green' : 'bg-tv-red/15 text-tv-red'
    }`;

    document.getElementById('header-change-val').textContent = `${isPos ? '+' : ''}${quote.change.toFixed(config.decimals)}`;
    document.getElementById('header-change-pct').textContent = `(${isPos ? '+' : ''}${quote.changePct.toFixed(2)}%)`;
}

/**
 * Génère et met à jour la Watchlist dans le panneau latéral droit. Les symboles ne sont affichés que dans le sélecteur.
 */
export function renderWatchlist(onSelect) {
    const container = document.getElementById('watchlist-container');
    container.innerHTML = '';

    const symbols = Object.keys(ASSETS_CONFIG);
    document.getElementById('watchlist-count').textContent = `${symbols.length} actifs`;

    symbols.forEach(symbol => {
        const config = ASSETS_CONFIG[symbol];
        const quote = state.latestQuotes[symbol];
        const isSelected = symbol === state.currentSymbol;
        const isPos = quote.changePct >= 0;

        const row = document.createElement('button');
        row.type = 'button';
        row.className = `w-full grid grid-cols-12 items-center px-4 py-2.5 text-left transition-colors cursor-pointer ${
            isSelected ? 'bg-tv-blue/10 border-l-2 border-tv-blue' : 'hover:bg-tv-hover border-l-2 border-transparent'
        }`;

        row.innerHTML = `
            <div class="col-span-5 pr-1 font-bold text-xs text-white truncate" title="${config.name}">${config.name}</div>
            <div class="col-span-4 text-right font-mono text-xs font-semibold text-white tabular-nums">
                ${quote.price.toFixed(config.decimals)} <span class="text-[10px] text-tv-muted font-sans">${displayedCurrency(symbol).currencySymbol}</span>
            </div>
            <div class="col-span-3 flex justify-end">
                <span class="px-1.5 py-0.5 rounded text-[11px] font-semibold font-mono tabular-nums ${
                    isPos ? 'bg-tv-green/15 text-tv-green' : 'bg-tv-red/15 text-tv-red'
                }">
                    ${isPos ? '+' : ''}${quote.changePct.toFixed(2)}%
                </span>
            </div>
        `;

        row.addEventListener('click', () => {
            if (state.currentSymbol !== symbol) onSelect(symbol);
        });

        container.appendChild(row);
    });
}
