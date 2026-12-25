<script setup>
import { computed, ref, watch } from 'vue';
import { formatMonthLabel, formatShortDay } from '@/lib/trendSeries';

const props = defineProps({
    trends: {
        type: Object,
        required: true,
    },
    defaultPeriod: {
        type: String,
        default: 'monthly',
    },
});

const PERIOD_OPTIONS = [
    { key: 'daily', label: 'Daily', singular: 'Day' },
    { key: 'weekly', label: 'Weekly', singular: 'Week' },
    { key: 'monthly', label: 'Monthly', singular: 'Month' },
    { key: 'yearly', label: 'Yearly', singular: 'Year' },
];

const period = ref(PERIOD_OPTIONS.some((o) => o.key === props.defaultPeriod) ? props.defaultPeriod : 'monthly');
const hoveredIndex = ref(null);

const currentMeta = computed(() => PERIOD_OPTIONS.find((o) => o.key === period.value) ?? PERIOD_OPTIONS[2]);

const normalized = computed(() => {
    const raw = props.trends?.[period.value] ?? [];
    return raw.map((row, idx) => {
        if (period.value === 'weekly') {
            return {
                key: row.week_start ?? row.week ?? String(idx),
                label: `${row.week} (${row.label})`,
                shortLabel: row.short_label ?? row.week,
                orders_count: Number(row.orders_count || 0),
                trips_count: Number(row.trips_count || 0),
                primary_commission: Number(row.primary_commission || 0),
                secondary_commission: Number(row.secondary_commission || 0),
                driver_fee: Number(row.driver_fee || 0),
                total_earnings: Number(row.total_earnings || 0),
            };
        }
        if (period.value === 'monthly') {
            return {
                key: row.month ?? String(idx),
                label: formatMonthLabel(row.month),
                shortLabel: formatMonthLabel(row.month),
                orders_count: Number(row.orders_count || 0),
                trips_count: Number(row.trips_count || 0),
                primary_commission: Number(row.primary_commission || 0),
                secondary_commission: Number(row.secondary_commission || 0),
                driver_fee: Number(row.driver_fee || 0),
                total_earnings: Number(row.total_earnings || 0),
            };
        }
        if (period.value === 'yearly') {
            return {
                key: row.year ?? String(idx),
                label: String(row.year ?? ''),
                shortLabel: String(row.year ?? ''),
                orders_count: Number(row.orders_count || 0),
                trips_count: Number(row.trips_count || 0),
                primary_commission: Number(row.primary_commission || 0),
                secondary_commission: Number(row.secondary_commission || 0),
                driver_fee: Number(row.driver_fee || 0),
                total_earnings: Number(row.total_earnings || 0),
            };
        }
        return {
            key: row.date ?? String(idx),
            label: String(row.date ?? ''),
            shortLabel: formatShortDay(row.date),
            orders_count: Number(row.orders_count || 0),
            trips_count: Number(row.trips_count || 0),
            primary_commission: Number(row.primary_commission || 0),
            secondary_commission: Number(row.secondary_commission || 0),
            driver_fee: Number(row.driver_fee || 0),
            total_earnings: Number(row.total_earnings || 0),
        };
    });
});

watch(
    () => [period.value, props.trends],
    () => {
        hoveredIndex.value = null;
    },
);

const maxVal = computed(() => {
    const vals = normalized.value.flatMap((d) => [d.primary_commission, d.secondary_commission, d.driver_fee]);
    return Math.max(100, ...vals);
});

const barHeight = (value) => {
    const numeric = Number(value || 0);
    if (numeric <= 0) return 0;
    return Math.max(4, Math.round((numeric / maxVal.value) * 140));
};

const formatCurrency = (value) =>
    new Intl.NumberFormat('en-PH', {
        style: 'currency',
        currency: 'PHP',
        maximumFractionDigits: 2,
    }).format(Number(value || 0));

const periodActivityLabel = (point) => {
    const parts = [];
    if (point.orders_count > 0) parts.push(`${point.orders_count} order(s)`);
    if (point.trips_count > 0) parts.push(`${point.trips_count} trip(s)`);
    return parts.length > 0 ? parts.join(' · ') : '0 items';
};
</script>

<template>
    <div class="space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-x-4 gap-y-1.5 text-xs text-base-content/75">
                <span class="inline-flex items-center gap-1.5">
                    <span class="w-2.5 h-2.5 rounded-xs bg-primary inline-block" />
                    Primary Sales Comm.
                </span>
                <span class="inline-flex items-center gap-1.5">
                    <span class="w-2.5 h-2.5 rounded-xs bg-info inline-block" />
                    Pick-up Assists
                </span>
                <span class="inline-flex items-center gap-1.5">
                    <span class="w-2.5 h-2.5 rounded-xs bg-accent inline-block" />
                    Driver Trip Fees
                </span>
            </div>

            <div class="join">
                <button
                    v-for="opt in PERIOD_OPTIONS"
                    :key="opt.key"
                    type="button"
                    :class="[
                        'btn btn-xs join-item',
                        period === opt.key ? 'btn-primary' : 'btn-ghost bg-base-200',
                    ]"
                    @click="period = opt.key"
                >
                    {{ opt.label }}
                </button>
            </div>
        </div>

        <div v-if="normalized.length === 0" class="py-10 text-center text-sm text-base-content/60">
            No completed commissions or driver fees match this filter yet.
        </div>

        <div v-else class="overflow-x-auto pb-1">
            <div class="flex items-end gap-3 min-w-full">
                <div
                    v-for="(point, idx) in normalized"
                    :key="point.key"
                    class="flex-1 min-w-22 flex flex-col items-center group relative pt-24"
                    @mouseenter="hoveredIndex = idx"
                    @mouseleave="hoveredIndex = null"
                    @click="hoveredIndex = hoveredIndex === idx ? null : idx"
                >
                    <div
                        v-if="hoveredIndex === idx"
                        :class="[
                            'absolute top-0 z-20 whitespace-nowrap rounded-box bg-neutral text-neutral-content border border-primary/25 px-3 py-1.5 text-[11px] shadow-md pointer-events-none',
                            normalized.length > 1 && idx === 0
                                ? 'left-0'
                                : normalized.length > 1 && idx === normalized.length - 1
                                  ? 'right-0'
                                  : 'left-1/2 -translate-x-1/2',
                        ]"
                    >
                        <div class="font-semibold">{{ point.label }} · {{ periodActivityLabel(point) }}</div>
                        <div>Primary Comm: {{ formatCurrency(point.primary_commission) }}</div>
                        <div>Pick-up Assists: {{ formatCurrency(point.secondary_commission) }}</div>
                        <div>Driver Fees: {{ formatCurrency(point.driver_fee) }}</div>
                        <div class="border-t border-neutral-content/20 mt-0.5 pt-0.5 font-semibold">
                            Total: {{ formatCurrency(point.total_earnings) }}
                        </div>
                    </div>

                    <div class="h-40 w-full flex items-end justify-center gap-1 px-1.5 border-b border-primary/20">
                        <div
                            class="w-3.5 sm:w-4 rounded-t-md bg-primary group-hover:bg-primary/80 transition-all"
                            :style="{ height: `${barHeight(point.primary_commission)}px` }"
                        />
                        <div
                            class="w-3.5 sm:w-4 rounded-t-md bg-info group-hover:bg-info/80 transition-all"
                            :style="{ height: `${barHeight(point.secondary_commission)}px` }"
                        />
                        <div
                            class="w-3.5 sm:w-4 rounded-t-md bg-accent group-hover:bg-accent/80 transition-all"
                            :style="{ height: `${barHeight(point.driver_fee)}px` }"
                        />
                    </div>

                    <div class="mt-2 text-xs font-semibold text-base-content whitespace-nowrap">
                        {{ point.shortLabel }}
                    </div>
                    <div class="text-[11px] text-base-content/65 whitespace-nowrap">
                        {{ periodActivityLabel(point) }}
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
