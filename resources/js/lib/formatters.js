export const formatCurrency = (value) =>
    value === null || value === undefined
        ? '—'
        : new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value));

export const formatCompactCurrency = (value) => {
    const n = Number(value || 0);
    if (Math.abs(n) >= 1_000_000) {
        return `₱${(n / 1_000_000).toFixed(1).replace(/\.0$/, '')}M`;
    }
    if (Math.abs(n) >= 10_000) {
        return `₱${(n / 1_000).toFixed(1).replace(/\.0$/, '')}k`;
    }
    return new Intl.NumberFormat('en-PH', {
        style: 'currency',
        currency: 'PHP',
        maximumFractionDigits: 0,
    }).format(n);
};
