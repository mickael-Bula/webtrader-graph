import { ASSETS_CONFIG, PORTFOLIO_POSITIONS, state } from './state.js';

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
    document.getElementById('header-currency').textContent = config.currency;
    document.getElementById('header-date').textContent = `Clôture du ${quote.date.split('-').reverse().join('/')}`;

    const isPos = quote.change >= 0;
    const badge = document.getElementById('header-change-badge');
    badge.className = `flex items-center gap-1 px-2 py-0.5 rounded-md text-xs font-semibold tabular-nums transition-colors ${
        isPos ? 'bg-tv-green/15 text-tv-green' : 'bg-tv-red/15 text-tv-red'
    }`;

    document.getElementById('header-change-val').textContent = `${isPos ? '+' : ''}${quote.change.toFixed(config.decimals)}`;
    document.getElementById('header-change-pct').textContent = `(${isPos ? '+' : ''}${quote.changePct.toFixed(2)}%)`;
}

/**
 * Génère et met à jour la Watchlist dans le panneau latéral droit
 */
export function renderWatchlist(onSelect) {
    const container = document.getElementById('watchlist-container');
    container.innerHTML = '';

    Object.keys(ASSETS_CONFIG).forEach(symbol => {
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
            <div class="col-span-5 pr-1">
                <div class="font-bold text-xs text-white flex items-center gap-1.5">
                    <span>${config.symbol}</span>
                </div>
                <div class="text-[10px] text-tv-muted truncate">${config.name}</div>
            </div>
            <div class="col-span-4 text-right font-mono text-xs font-semibold text-white tabular-nums">
                ${quote.price.toFixed(config.decimals)} <span class="text-[10px] text-tv-muted font-sans">${config.currencySymbol}</span>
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

/**
 * Met à jour le panneau "Niveaux & Analyse Technique" (RSI, Supports, Résistances)
 */
export function updateTechnicalPanel() {
    const symbol = state.currentSymbol;
    const config = ASSETS_CONFIG[symbol];
    const data = state.marketData[symbol];
    const quote = state.latestQuotes[symbol];
    const rsi = data.indicators.rsi;

    // RSI Visuel
    document.getElementById('rsi-value').textContent = rsi.toFixed(1);
    const rsiBar = document.getElementById('rsi-bar-fill');
    const rsiStatus = document.getElementById('rsi-status-text');
    rsiBar.style.width = `${Math.min(100, Math.max(0, rsi))}%`;

    if (rsi >= 70) {
        rsiBar.className = 'h-full bg-tv-red rounded-full transition-all duration-300';
        rsiStatus.textContent = 'Surachat';
        rsiStatus.className = 'text-[11px] font-semibold text-tv-red';
    } else if (rsi <= 30) {
        rsiBar.className = 'h-full bg-tv-green rounded-full transition-all duration-300';
        rsiStatus.textContent = 'Survente';
        rsiStatus.className = 'text-[11px] font-semibold text-tv-green';
    } else {
        rsiBar.className = 'h-full bg-tv-blue rounded-full transition-all duration-300';
        rsiStatus.textContent = 'Neutre';
        rsiStatus.className = 'text-[11px] font-medium text-tv-text';
    }

    // Calcul des plus hauts/bas récents (20 dernières bougies) pour Support / Résistance
    const recent = data.candles.slice(-20);
    const resistance = Math.max(...recent.map(c => c.high));
    const support = Math.min(...recent.map(c => c.low));

    document.getElementById('tech-resistance').textContent = `${resistance.toFixed(config.decimals)} ${config.currencySymbol}`;
    document.getElementById('tech-support').textContent = `${support.toFixed(config.decimals)} ${config.currencySymbol}`;
    document.getElementById('tech-volatility').textContent = `${quote.volatility.toFixed(1)} %`;
    document.getElementById('tech-range').textContent = `${quote.low.toFixed(config.decimals)} - ${quote.high.toFixed(config.decimals)}`;

    // Signal global basé sur SMA 20 et RSI
    const lastSma20 = data.indicators.sma20[data.indicators.sma20.length - 1]?.value || quote.price;
    const badge = document.getElementById('tech-badge-signal');
    if (quote.price > lastSma20 && rsi < 70) {
        badge.textContent = 'Achat';
        badge.className = 'px-2 py-0.5 rounded text-[10px] font-bold uppercase bg-tv-green/15 text-tv-green';
    } else if (quote.price < lastSma20 && rsi > 30) {
        badge.textContent = 'Vente';
        badge.className = 'px-2 py-0.5 rounded text-[10px] font-bold uppercase bg-tv-red/15 text-tv-red';
    } else {
        badge.textContent = 'Neutre';
        badge.className = 'px-2 py-0.5 rounded text-[10px] font-bold uppercase bg-tv-hover text-tv-muted';
    }
}

/**
 * Met à jour le tableau des "Positions en cours" (Panneau inférieur)
 */
export function renderPositionsTable(onSelect) {
    const tbody = document.getElementById('positions-tbody');
    tbody.innerHTML = '';

    if (PORTFOLIO_POSITIONS.length === 0) {
        tbody.innerHTML = '<tr><td colspan="6" class="py-6 px-4 text-center text-tv-muted">Aucune position en cours</td></tr>';
        return;
    }

    let totalVal = 0;
    let totalCost = 0;

    PORTFOLIO_POSITIONS.forEach(pos => {
        const quote = state.latestQuotes[pos.symbol];
        const config = ASSETS_CONFIG[pos.symbol];
        const currentPrice = quote.price;
        const val = pos.qty * currentPrice;
        const cost = pos.qty * pos.pru;
        const pnl = val - cost;
        const pnlPct = (pnl / cost) * 100;
        const isPos = pnl >= 0;

        totalVal += val;
        totalCost += cost;

        const tr = document.createElement('tr');
        tr.className = 'hover:bg-tv-hover/60 transition-colors cursor-pointer';
        tr.innerHTML = `
            <td class="py-2.5 px-4">
                <div class="font-bold text-white">${pos.symbol}</div>
                <div class="text-[10px] text-tv-muted font-sans">${pos.name}</div>
            </td>
            <td class="py-2.5 px-3 text-right text-tv-text">${pos.qty}</td>
            <td class="py-2.5 px-3 text-right text-tv-muted">${pos.pru.toFixed(config.decimals)} €</td>
            <td class="py-2.5 px-3 text-right font-semibold text-white">${currentPrice.toFixed(config.decimals)} €</td>
            <td class="py-2.5 px-3 text-right font-semibold text-white">${val.toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} €</td>
            <td class="py-2.5 px-4 text-right font-semibold ${isPos ? 'text-tv-green' : 'text-tv-red'}">
                ${isPos ? '+' : ''}${pnl.toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} €
                <span class="text-[10px] ml-1">(${isPos ? '+' : ''}${pnlPct.toFixed(2)}%)</span>
            </td>
        `;

        tr.addEventListener('click', () => onSelect(pos.symbol));

        tbody.appendChild(tr);
    });

    // Résumé global dans la barre d'onglets
    const totalPnl = totalVal - totalCost;
    const totalPnlPct = (totalPnl / totalCost) * 100;
    const isTotalPos = totalPnl >= 0;

    document.getElementById('portfolio-total-val').textContent = `${totalVal.toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} €`;
    const pnlEl = document.getElementById('portfolio-total-pnl');
    pnlEl.textContent = `${isTotalPos ? '+' : ''}${totalPnl.toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} € (${isTotalPos ? '+' : ''}${totalPnlPct.toFixed(2)}%)`;
    pnlEl.className = `tabular-nums ${isTotalPos ? 'text-tv-green' : 'text-tv-red'}`;
}
