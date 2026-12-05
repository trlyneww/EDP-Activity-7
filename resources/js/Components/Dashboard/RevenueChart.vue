<script setup>
import { computed, ref } from 'vue';

const props = defineProps({
    data: {
        type: Array,
        required: true,
    },
    undatedCount: {
        type: Number,
        default: 0,
    },
});

const hoveredIndex = ref(null);

const maxVal = computed(() => {
    const vals = props.data.flatMap((d) => [d.revenue, Math.max(0, d.profit)]);
    return Math.max(1000, ...vals);
});

const formatCurrency = (value) =>
    new Intl.NumberFormat('en-PH', {
        style: 'currency',
        currency: 'PHP',
        maximumFractionDigits: 0,
    }).format(Number(value || 0));

const barHeight = (value) => {
    const ratio = Math.max(0, Number(value || 0)) / maxVal.value;
    return Math.max(4, Math.round(ratio * 140));
};
</script>

<template>
    <div>
        <div v-if="data.length === 0" class="py-10 text-center text-sm text-base-content/60">
            No dated orders match the selected filter.
        </div>

        <div v-else class="space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-base-content/70">
                <div class="flex items-center gap-4">
                    <span class="inline-flex items-center gap-1.5">
                        <span class="w-2.5 h-2.5 rounded-xs bg-primary inline-block" />
                        Net Revenue
                    </span>
                    <span class="inline-flex items-center gap-1.5">
                        <span class="w-2.5 h-2.5 rounded-xs bg-accent inline-block" />
                        Net Profit
                    </span>
                </div>
                <span v-if="undatedCount > 0">
                    +{{ undatedCount }} undated legacy order(s) excluded from timeline
                </span>
            </div>

            <div class="grid gap-4 pt-2" :style="{ gridTemplateColumns: `repeat(${data.length}, minmax(0, 1fr))` }">
                <div
                    v-for="(point, idx) in data"
                    :key="point.month"
                    class="flex flex-col items-center group relative"
                    @mouseenter="hoveredIndex = idx"
                    @mouseleave="hoveredIndex = null"
                >
                    <div
                        v-if="hoveredIndex === idx"
                        class="absolute -top-14 z-10 whitespace-nowrap rounded-box bg-neutral text-neutral-content px-3 py-1.5 text-[11px] shadow-md pointer-events-none"
                    >
                        <div class="font-semibold">{{ point.month }} · {{ point.order_count }} orders</div>
                        <div>Rev: {{ formatCurrency(point.revenue) }}</div>
                        <div>Profit: {{ formatCurrency(point.profit) }}</div>
                    </div>

                    <div class="h-40 w-full flex items-end justify-center gap-1.5 px-2 border-b border-primary/20">
                        <div
                            class="w-6 rounded-t-md bg-primary group-hover:bg-primary/80 transition-all"
                            :style="{ height: `${barHeight(point.revenue)}px` }"
                        />
                        <div
                            class="w-6 rounded-t-md bg-accent group-hover:bg-accent/80 transition-all"
                            :style="{ height: `${barHeight(point.profit)}px` }"
                        />
                    </div>

                    <div class="mt-2 text-xs font-semibold text-base-content">{{ point.month }}</div>
                    <div class="text-[11px] text-base-content/65">{{ point.order_count }} orders</div>
                </div>
            </div>
        </div>
    </div>
</template>
