const MONTH_NAMES = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

export const TREND_PERIOD_OPTIONS = [
    { key: 'daily', label: 'Daily', singular: 'Day', subtitle: 'Day-by-day realized sales & margin trajectory' },
    { key: 'weekly', label: 'Weekly', singular: 'Week', subtitle: 'ISO Monday–Sunday weekly sales rollup' },
    { key: 'monthly', label: 'Monthly', singular: 'Month', subtitle: 'Month-by-month sales & margin trajectory' },
    { key: 'yearly', label: 'Yearly', singular: 'Year', subtitle: 'Year-over-year nursery sales comparison' },
];

export function formatShortDay(isoDate) {
    if (!isoDate) return '';
    const [y, m, d] = String(isoDate).split('-').map(Number);
    if (!y || !m || !d) return String(isoDate);
    return `${MONTH_NAMES[m - 1] ?? m} ${d}`;
}

export function formatMonthLabel(ym) {
    if (!ym) return '';
    const [y, m] = String(ym).split('-').map(Number);
    if (!y || !m) return String(ym);
    return `${MONTH_NAMES[m - 1] ?? m} ${y}`;
}

export function normalizeTrendSeries(period, { daily = [], weekly = [], monthly = [], yearly = [] }) {
    if (period === 'weekly') {
        return weekly.map((w) => ({
            key: w.week_start ?? w.week,
            label: `${w.week} (${w.label})`,
            shortLabel: w.short_label,
            order_count: Number(w.order_count || 0),
            units_sold: Number(w.units_sold || 0),
            revenue: Number(w.revenue || 0),
            expenses: Number(w.expenses || 0),
            profit: Number(w.profit || 0),
            margin_pct: Number(w.margin_pct || 0),
        }));
    }

    if (period === 'monthly') {
        return monthly.map((m) => {
            const rev = Number(m.revenue || 0);
            const exp = Number(m.expenses || 0);
            const prof = Number(m.profit || 0);
            return {
                key: m.month,
                label: formatMonthLabel(m.month),
                shortLabel: formatMonthLabel(m.month),
                order_count: Number(m.order_count || 0),
                units_sold: Number(m.units_sold || 0),
                revenue: rev,
                expenses: exp,
                profit: prof,
                margin_pct: m.margin_pct ?? (rev > 0 ? Number(((prof / rev) * 100).toFixed(1)) : 0),
            };
        });
    }

    if (period === 'yearly') {
        return yearly.map((y) => ({
            key: y.year,
            label: y.year,
            shortLabel: y.year,
            order_count: Number(y.order_count || 0),
            units_sold: Number(y.units_sold || 0),
            revenue: Number(y.revenue || 0),
            expenses: Number(y.expenses || 0),
            profit: Number(y.profit || 0),
            margin_pct: Number(y.margin_pct || 0),
        }));
    }

    return daily.map((d) => {
        const rev = Number(d.revenue || 0);
        const exp = Number(d.expenses || 0);
        const prof = Number(d.profit || 0);
        return {
            key: d.date,
            label: d.date,
            shortLabel: formatShortDay(d.date),
            order_count: Number(d.order_count || 0),
            units_sold: Number(d.units_sold || 0),
            revenue: rev,
            expenses: exp,
            profit: prof,
            margin_pct: d.margin_pct ?? (rev > 0 ? Number(((prof / rev) * 100).toFixed(1)) : 0),
        };
    });
}
