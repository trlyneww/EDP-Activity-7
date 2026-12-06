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

const showRevenue = ref(true);
const showProfit = ref(true);
const hoveredIdx = ref(null);

const svgW = 860;
const svgH = 260;
const padL = 64;
const padR = 24;
const padT = 20;
const padB = 38;
const plotW = svgW - padL - padR;
const plotH = svgH - padT - padB;

const yBounds = computed(() => {
    const vals = [];
    for (const d of props.data) {
        if (showRevenue.value) vals.push(Number(d.revenue || 0));
        if (showProfit.value) vals.push(Number(d.profit || 0));
    }
    if (vals.length === 0) {
        return { min: 0, max: 1000 };
    }
    const min = Math.min(0, ...vals);
    const max = Math.max(1000, ...vals);
    return { min, max: max === min ? min + 1000 : max };
});

const xForIndex = (idx) => {
    const n = props.data.length;
    if (n <= 1) return padL + plotW / 2;
    return padL + (idx / (n - 1)) * plotW;
};

const yForValue = (val) => {
    const { min, max } = yBounds.value;
    const ratio = (Number(val || 0) - min) / (max - min);
    return padT + (1 - ratio) * plotH;
};

const points = computed(() =>
    props.data.map((d, idx) => ({
        ...d,
        x: xForIndex(idx),
        yRev: yForValue(d.revenue),
        yProf: yForValue(d.profit),
    })),
);

const revenueLinePath = computed(() => {
    if (points.value.length === 0) return '';
    return points.value.map((p, i) => `${i === 0 ? 'M' : 'L'} ${p.x.toFixed(1)} ${p.yRev.toFixed(1)}`).join(' ');
});

const revenueAreaPath = computed(() => {
    if (points.value.length < 2) return '';
    const baseY = yForValue(0).toFixed(1);
    const firstX = points.value[0].x.toFixed(1);
    const lastX = points.value[points.value.length - 1].x.toFixed(1);
    return `${revenueLinePath.value} L ${lastX} ${baseY} L ${firstX} ${baseY} Z`;
});

const profitLinePath = computed(() => {
    if (points.value.length === 0) return '';
    return points.value.map((p, i) => `${i === 0 ? 'M' : 'L'} ${p.x.toFixed(1)} ${p.yProf.toFixed(1)}`).join(' ');
});

const yTicks = computed(() => {
    const { min, max } = yBounds.value;
    const steps = 4;
    return Array.from({ length: steps + 1 }, (_, i) => {
        const value = min + ((max - min) * i) / steps;
        return {
            value,
            y: yForValue(value),
        };
    });
});

const formatShortDate = (isoDate) => {
    if (!isoDate) return '';
    const [y, m, d] = isoDate.split('-').map(Number);
    if (!y || !m || !d) return isoDate;
    const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    return `${months[m - 1] ?? m} ${d}`;
};

const xTickIndices = computed(() => {
    const n = props.data.length;
    if (n === 0) return [];
    if (n <= 8) return props.data.map((_, i) => i);
    const step = Math.ceil((n - 1) / 7);
    const indices = [];
    for (let i = 0; i < n; i += step) {
        indices.push(i);
    }
    if (indices[indices.length - 1] !== n - 1) {
        indices.push(n - 1);
    }
    return indices;
});

const formatCurrency = (value) =>
    new Intl.NumberFormat('en-PH', {
        style: 'currency',
        currency: 'PHP',
        maximumFractionDigits: 0,
    }).format(Number(value || 0));

const hoveredPoint = computed(() => (hoveredIdx.value !== null ? points.value[hoveredIdx.value] ?? null : null));

const bandWidth = computed(() => {
    const n = points.value.length;
    if (n <= 1) return plotW;
    return plotW / (n - 1);
});
</script>

<template>
    <div class="space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
            <div class="flex flex-wrap items-center gap-2">
                <button
                    type="button"
                    :class="[
                        'btn btn-xs gap-1.5',
                        showRevenue ? 'btn-primary' : 'btn-ghost bg-base-200 opacity-60',
                    ]"
                    @click="showRevenue = !showRevenue"
                >
                    <span class="w-2.5 h-2.5 rounded-full bg-primary-content border border-primary inline-block" />
                    Daily Net Revenue
                </button>
                <button
                    type="button"
                    :class="[
                        'btn btn-xs gap-1.5',
                        showProfit ? 'bg-accent text-accent-content border-accent' : 'btn-ghost bg-base-200 opacity-60',
                    ]"
                    @click="showProfit = !showProfit"
                >
                    <span class="w-2.5 h-2.5 rounded-full bg-accent-content border border-accent inline-block" />
                    Daily Net Profit
                </button>
            </div>

            <div class="text-base-content/65">
                {{ data.length }} active day(s)
                <span v-if="undatedCount > 0">· +{{ undatedCount }} undated excluded</span>
            </div>
        </div>

        <div v-if="data.length === 0" class="py-12 text-center text-sm text-base-content/60">
            No dated orders match the selected filter.
        </div>

        <div v-else class="relative w-full">
            <div
                v-if="hoveredPoint"
                class="mb-2 flex flex-wrap items-center justify-between gap-3 rounded-box border border-primary/20 bg-base-200/80 px-3.5 py-2 text-xs"
            >
                <div class="font-semibold text-base-content">
                    {{ hoveredPoint.date }}
                    <span class="ml-2 font-normal text-base-content/70">
                        {{ hoveredPoint.order_count }} order(s) · {{ hoveredPoint.units_sold }} unit(s)
                    </span>
                </div>
                <div class="flex items-center gap-4">
                    <span v-if="showRevenue" class="font-semibold text-primary">
                        Revenue: {{ formatCurrency(hoveredPoint.revenue) }}
                    </span>
                    <span v-if="showProfit" class="font-semibold text-accent">
                        Profit: {{ formatCurrency(hoveredPoint.profit) }}
                    </span>
                </div>
            </div>

            <svg
                :viewBox="`0 0 ${svgW} ${svgH}`"
                class="w-full h-64 select-none overflow-visible"
                @mouseleave="hoveredIdx = null"
            >
                <g v-for="tick in yTicks" :key="tick.value">
                    <line
                        :x1="padL"
                        :x2="svgW - padR"
                        :y1="tick.y"
                        :y2="tick.y"
                        class="stroke-base-content/15"
                        stroke-dasharray="4 4"
                    />
                    <text
                        :x="padL - 8"
                        :y="tick.y + 4"
                        text-anchor="end"
                        class="fill-base-content/60 text-[10px]"
                    >
                        {{ formatCurrency(tick.value) }}
                    </text>
                </g>

                <path
                    v-if="showRevenue && revenueAreaPath"
                    :d="revenueAreaPath"
                    class="fill-primary/12"
                />

                <path
                    v-if="showRevenue && revenueLinePath"
                    :d="revenueLinePath"
                    fill="none"
                    class="stroke-primary"
                    stroke-width="2.5"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                />

                <path
                    v-if="showProfit && profitLinePath"
                    :d="profitLinePath"
                    fill="none"
                    class="stroke-accent"
                    stroke-width="2.5"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                />

                <line
                    v-if="hoveredPoint"
                    :x1="hoveredPoint.x"
                    :x2="hoveredPoint.x"
                    :y1="padT"
                    :y2="svgH - padB"
                    class="stroke-base-content/30"
                    stroke-dasharray="3 3"
                />

                <g v-for="(p, idx) in points" :key="p.date">
                    <circle
                        v-if="showRevenue"
                        :cx="p.x"
                        :cy="p.yRev"
                        :r="hoveredIdx === idx || points.length === 1 ? 5 : 3"
                        class="fill-primary stroke-base-100"
                        stroke-width="1.5"
                    />
                    <circle
                        v-if="showProfit"
                        :cx="p.x"
                        :cy="p.yProf"
                        :r="hoveredIdx === idx || points.length === 1 ? 5 : 3"
                        class="fill-accent stroke-base-100"
                        stroke-width="1.5"
                    />
                </g>

                <g v-for="idx in xTickIndices" :key="`x-${idx}`">
                    <text
                        :x="points[idx].x"
                        :y="svgH - 12"
                        text-anchor="middle"
                        class="fill-base-content/70 text-[10px] font-medium"
                    >
                        {{ formatShortDate(points[idx].date) }}
                    </text>
                </g>

                <rect
                    v-for="(p, idx) in points"
                    :key="`hit-${p.date}`"
                    :x="p.x - bandWidth / 2"
                    :y="padT"
                    :width="bandWidth"
                    :height="plotH"
                    fill="transparent"
                    class="cursor-crosshair"
                    @mouseenter="hoveredIdx = idx"
                />
            </svg>
        </div>
    </div>
</template>
