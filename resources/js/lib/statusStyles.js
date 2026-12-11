export const ORDER_STATUS_LABELS = {
    delivered: 'Delivered',
    partially_delivered: 'Partially Delivered',
    waiting_delivery: 'Waiting Delivery',
    will_order: 'Will Order',
    will_pickup: 'Will Pickup',
    cancelled: 'Cancelled',
};

export const ORDER_STATUS_BADGE_VARIANT = {
    delivered: 'success',
    partially_delivered: 'warning',
    waiting_delivery: 'warning',
    will_order: 'info',
    will_pickup: 'purple',
    cancelled: 'destructive',
};

export const ORDER_STATUS_BUBBLE_CLASS = {
    delivered: 'bg-emerald-500/20 text-emerald-900 border-emerald-600/45 dark:bg-emerald-400/20 dark:text-emerald-200 dark:border-emerald-400/45',
    partially_delivered: 'bg-orange-500/20 text-orange-950 border-orange-600/45 dark:bg-orange-400/20 dark:text-orange-200 dark:border-orange-400/45',
    waiting_delivery: 'bg-amber-500/20 text-amber-950 border-amber-600/45 dark:bg-amber-400/20 dark:text-amber-200 dark:border-amber-400/45',
    will_order: 'bg-sky-500/20 text-sky-900 border-sky-600/45 dark:bg-sky-400/20 dark:text-sky-200 dark:border-sky-400/45',
    will_pickup: 'bg-violet-500/20 text-violet-900 border-violet-600/45 dark:bg-violet-400/20 dark:text-violet-200 dark:border-violet-400/45',
    cancelled: 'bg-rose-500/20 text-rose-900 border-rose-600/45 dark:bg-rose-400/20 dark:text-rose-200 dark:border-rose-400/45',
};

export const ORDER_STATUS_DOT_CLASS = {
    delivered: 'bg-emerald-500',
    partially_delivered: 'bg-orange-500',
    waiting_delivery: 'bg-amber-400',
    will_order: 'bg-sky-500',
    will_pickup: 'bg-violet-500',
    cancelled: 'bg-rose-500',
};

export const LEAD_STATUS_LABELS = {
    converted: 'Converted',
    no_reply: 'No Reply',
    new: 'New Lead',
};

export const LEAD_STATUS_BADGE_VARIANT = {
    converted: 'success',
    no_reply: 'warning',
    new: 'info',
};

export const LEAD_STATUS_BUBBLE_CLASS = {
    converted: 'bg-emerald-500/20 text-emerald-900 border-emerald-600/45 dark:bg-emerald-400/20 dark:text-emerald-200 dark:border-emerald-400/45',
    no_reply: 'bg-amber-500/20 text-amber-950 border-amber-600/45 dark:bg-amber-400/20 dark:text-amber-200 dark:border-amber-400/45',
    new: 'bg-sky-500/20 text-sky-900 border-sky-600/45 dark:bg-sky-400/20 dark:text-sky-200 dark:border-sky-400/45',
};

export const LEAD_STATUS_DOT_CLASS = {
    converted: 'bg-emerald-500',
    no_reply: 'bg-amber-400',
    new: 'bg-sky-500',
};

export const PERSONNEL_STATUS_LABELS = {
    active: 'Active',
    inactive: 'Inactive',
};

export const PERSONNEL_STATUS_BUBBLE_CLASS = {
    active: 'bg-emerald-500/20 text-emerald-900 border-emerald-600/45 dark:bg-emerald-400/20 dark:text-emerald-200 dark:border-emerald-400/45',
    inactive: 'bg-slate-500/20 text-slate-900 border-slate-500/45 dark:bg-slate-400/20 dark:text-slate-200 dark:border-slate-400/45',
};

export const PERSONNEL_STATUS_DOT_CLASS = {
    active: 'bg-emerald-500',
    inactive: 'bg-slate-400',
};

export const PERSONNEL_ROLE_LABELS = {
    sales_handler: 'Sales Handler',
    driver: 'Driver',
    family_helper: 'Family / Helper',
};

export const PERSONNEL_ROLE_BADGE_VARIANT = {
    sales_handler: 'info',
    driver: 'warning',
    family_helper: 'default',
};

export const PRICE_TYPE_LABELS = {
    retail: 'Retail',
    pickup: 'Pickup / Reseller',
    discounted: 'Discounted',
};
