/**
 * Initialise et calcule le Simulateur de Position (Ratio Risque / Récompense)
 */
export function initPositionSimulator(currentPrice, decimals) {
    const entryInput = document.getElementById('sim-entry');
    const slInput = document.getElementById('sim-sl');
    const tpInput = document.getElementById('sim-tp');

    // Pré-remplissage intelligent (-3% SL, +7.5% TP)
    entryInput.value = currentPrice.toFixed(decimals);
    slInput.value = (currentPrice * 0.97).toFixed(decimals);
    tpInput.value = (currentPrice * 1.075).toFixed(decimals);

    calculateRiskReward();
}

export function calculateRiskReward() {
    const entry = parseFloat(document.getElementById('sim-entry').value) || 0;
    const sl = parseFloat(document.getElementById('sim-sl').value) || 0;
    const tp = parseFloat(document.getElementById('sim-tp').value) || 0;

    if (entry <= 0 || sl <= 0 || tp <= 0 || entry === sl) return;

    const risk = Math.abs(entry - sl);
    const reward = Math.abs(tp - entry);
    const rr = reward / risk;

    const riskPct = ((sl - entry) / entry) * 100;
    const rewardPct = ((tp - entry) / entry) * 100;

    document.getElementById('sim-rr-badge').textContent = `1 : ${rr.toFixed(2)}`;
    document.getElementById('sim-risk-pct').textContent = `${riskPct.toFixed(2)}%`;
    document.getElementById('sim-reward-pct').textContent = `${rewardPct >= 0 ? '+' : ''}${rewardPct.toFixed(2)}%`;

    const totalSpan = risk + reward;
    const riskWidth = Math.min(85, Math.max(15, (risk / totalSpan) * 100));
    document.getElementById('sim-risk-bar').style.width = `${riskWidth}%`;
    document.getElementById('sim-reward-bar').style.width = `${100 - riskWidth}%`;
}
