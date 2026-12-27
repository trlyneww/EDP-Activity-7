export const PLANT_SIZES = ['Small', 'Medium', 'Large', 'XL'];

export function plantSizeBadgeClass(size) {
    switch (size) {
        case 'Small':
            return 'badge badge-xs bg-sky-500/15 text-sky-900 dark:text-sky-200 border border-sky-500/30 font-semibold';
        case 'Medium':
            return 'badge badge-xs bg-base-200 text-base-content/75 border border-base-300 font-semibold';
        case 'Large':
            return 'badge badge-xs bg-violet-500/15 text-violet-900 dark:text-violet-200 border border-violet-500/30 font-semibold';
        case 'XL':
            return 'badge badge-xs bg-amber-500/20 text-amber-950 dark:text-amber-200 border border-amber-500/40 font-semibold';
        default:
            return 'badge badge-xs bg-base-200 text-base-content/65 border border-base-300 font-semibold';
    }
}

export function normalizePlantSize(raw) {
    const clean = String(raw ?? '').trim().toLowerCase();
    if (clean === 'small' || clean === 's') return 'Small';
    if (clean === 'medium' || clean === 'med' || clean === 'm') return 'Medium';
    if (clean === 'large' || clean === 'l') return 'Large';
    if (clean === 'xl') return 'XL';
    return '';
}

export function formatInvoicePlantLabel(name, size) {
    const cleanName = String(name ?? '').trim();
    const cleanSize = String(size ?? '').trim();
    if (!cleanSize) return cleanName;

    const escaped = cleanSize.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    if (new RegExp(`\\b${escaped}\\b`, 'i').test(cleanName)) {
        return cleanName;
    }

    if (cleanSize === 'Small' && /\bS\b/.test(cleanName)) {
        return cleanName;
    }
    if (cleanSize === 'Medium' && /\b(M|Med)\b/i.test(cleanName)) {
        return cleanName;
    }
    if (cleanSize === 'Large' && /\bL\b/.test(cleanName)) {
        return cleanName;
    }

    return `${cleanName} (${cleanSize})`;
}
