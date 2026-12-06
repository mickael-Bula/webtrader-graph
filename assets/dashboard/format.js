/**
 * Utilitaire de formatage compact des volumes (ex: 1.45M, 240K)
 */
export function formatCompactNumber(num) {
    if (num >= 1_000_000) return (num / 1_000_000).toFixed(2) + 'M';
    if (num >= 1_000) return (num / 1_000).toFixed(1) + 'K';
    return num.toString();
}
