<script setup>
import { computed, ref, watch } from 'vue';

const props = defineProps({
    data: {
        type: Array,
        required: true,
    },
    periodLabel: {
        type: String,
        default: 'Month',
    },
    undatedCount: {
        type: Number,
        default: 0,
    },
});

const hoveredIndex = ref(null);

watch(
    () => props.data,
    () => {
        hoveredIndex.value = null;
    },
);

const normalized = computed(() =>
    props.data.map((d, idx) => {
        const fallbackKey = d.key ?? d.month ?? d.date ?? d.week ?? d.year ?? String(idx);
        return {
            key: fallbackKey,
            label: d.label ?? fallbackKey,
            shortLabel: d.shortLabel ?? d.short_label ?? fallbackKey,
            order_count: Number(d.order_count || 0),
            revenue: Number(d.revenue || 0),
            expenses: Number(d.expenses || 0),
            profit: Number(d.profit || 0),
        };
    }),
);

const maxVal = computed(() => {
    const vals = normalized.value.flatMap((d) => [d.revenue, d.expenses, Math.max(0, d.profit)]);
    return Math.max(1000, ...vals);
});

const hoveredPoint = computed(() =>
    hoveredIndex.value !== null ? normalized.value[hoveredIndex.value] ?? null : null,
);

const formatCurrency = (value) =>
    new Intl.NumberFormat('en-PH', {
        style: 'currency',
        currency: 'PHP',
        maximumFractionDigits: 0,
    }).format(Number(value || 0));

const barHeight = (value) => {
    const numeric = Number(value || 0);
    if (numeric <= 0) {
        return 0;
    }
    const ratio = numeric / maxVal.value;
    return Math.max(4, Math.round(ratio * 140));
};
</script>

<template>
    <div>
        <div v-if="normalized.length === 0" class="py-10 text-center text-sm text-base-content/60">
            No dated orders or expenses match the selected filter.
        </div>

        <div v-else class="space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-base-content/70">
                <div class="flex flex-wrap items-center gap-4">
                    <span class="inline-flex items-center gap-1.5">
                        <span class="w-2.5 h-2.5 rounded-xs bg-primary inline-block" />
                        Net Revenue
                    </span>
                    <span class="inline-flex items-center gap-1.5">
                        <span class="w-2.5 h-2.5 rounded-xs bg-error inline-block" />
                        Expenses
                    </span>
                    <span class="inline-flex items-center gap-1.5">
                        <span class="w-2.5 h-2.5 rounded-xs bg-accent inline-block" />
                        Net Profit
                    </span>
                </div>
                <span>
                    {{ normalized.length }} {{ periodLabel.toLowerCase() }}(s)
                    <template v-if="undatedCount > 0">
                        · +{{ undatedCount }} undated legacy order(s) excluded
                    </template>
                </span>
            </div>

            <div class="overflow-x-auto pb-1">
                <div class="flex items-end gap-3 min-w-full">
                    <div
                        v-for="(point, idx) in normalized"
                        :key="point.key"
                        class="flex-1 min-w-20 flex flex-col items-center group relative pt-20"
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
                            <div class="font-semibold">{{ point.label }} · {{ point.order_count }} order(s)</div>
                            <div>Rev: {{ formatCurrency(point.revenue) }}</div>
                            <div>Exp: {{ formatCurrency(point.expenses) }}</div>
                            <div>Profit: {{ formatCurrency(point.profit) }}</div>
                        </div>

                        <div class="h-40 w-full flex items-end justify-center gap-1 px-1.5 border-b border-primary/20">
                            <div
                                class="w-3.5 sm:w-4 rounded-t-md bg-primary group-hover:bg-primary/80 transition-all"
                                :style="{ height: `${barHeight(point.revenue)}px` }"
                            />
                            <div
                                class="w-3.5 sm:w-4 rounded-t-md bg-error group-hover:bg-error/80 transition-all"
                                :style="{ height: `${barHeight(point.expenses)}px` }"
                            />
                            <div
                                class="w-3.5 sm:w-4 rounded-t-md bg-accent group-hover:bg-accent/80 transition-all"
                                :style="{ height: `${barHeight(point.profit)}px` }"
                            />
                        </div>

                        <div class="mt-2 text-xs font-semibold text-base-content whitespace-nowrap">
                            {{ point.shortLabel }}
                        </div>
                        <div class="text-[11px] text-base-content/65 whitespace-nowrap">
                            {{ point.order_count }} order(s)
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
