export const ORDER_STATUS_LABELS = {
    delivered: 'Delivered',
    waiting_delivery: 'Waiting Delivery',
    will_order: 'Will Order',
    will_pickup: 'Will Pickup',
};

export const ORDER_STATUS_BADGE_VARIANT = {
    delivered: 'success',
    waiting_delivery: 'warning',
    will_order: 'info',
    will_pickup: 'purple',
};

export const ORDER_STATUS_BUBBLE_CLASS = {
    delivered: 'bg-emerald-500/20 text-emerald-900 border-emerald-600/45 dark:bg-emerald-400/20 dark:text-emerald-200 dark:border-emerald-400/45',
    waiting_delivery: 'bg-amber-500/20 text-amber-950 border-amber-600/45 dark:bg-amber-400/20 dark:text-amber-200 dark:border-amber-400/45',
    will_order: 'bg-sky-500/20 text-sky-900 border-sky-600/45 dark:bg-sky-400/20 dark:text-sky-200 dark:border-sky-400/45',
    will_pickup: 'bg-violet-500/20 text-violet-900 border-violet-600/45 dark:bg-violet-400/20 dark:text-violet-200 dark:border-violet-400/45',
};

export const ORDER_STATUS_DOT_CLASS = {
    delivered: 'bg-emerald-500',
    waiting_delivery: 'bg-amber-400',
    will_order: 'bg-sky-500',
    will_pickup: 'bg-violet-500',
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
