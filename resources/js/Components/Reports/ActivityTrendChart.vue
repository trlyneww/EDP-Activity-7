<script setup>
import { computed, ref, watch } from 'vue';

const props = defineProps({
    data: { type: Array, required: true },
    primaryLabel: { type: String, default: 'Primary' },
    secondaryLabel: { type: String, default: 'Secondary' },
    primaryFormat: { type: String, default: 'currency' },
    secondaryFormat: { type: String, default: 'number' },
    periodLabel: { type: String, default: 'Day' },
    emptyText: { type: String, default: 'No dated records match the selected filter.' },
});

const showPrimary = ref(true);
const showSecondary = ref(true);
const hoveredIdx = ref(null);

watch(
    () => props.data,
    () => {
        hoveredIdx.value = null;
    },
);

const sameScale = computed(() => props.primaryFormat === props.secondaryFormat);

const svgW = 860;
const svgH = 260;
const padL = 66;
const padR = computed(() => (sameScale.value ? 24 : 56));
const padT = 20;
const padB = 38;
const plotW = computed(() => svgW - padL - padR.value);
const plotH = svgH - padT - padB;

const primaryBounds = computed(() => {
    const vals = [];
    for (const d of props.data) {
        if (showPrimary.value) vals.push(Number(d.primaryValue || 0));
        if (sameScale.value && showSecondary.value) vals.push(Number(d.secondaryValue || 0));
    }
    if (vals.length === 0) {
        return { min: 0, max: props.primaryFormat === 'currency' ? 1000 : 10 };
    }
    const min = Math.min(0, ...vals);
    const floor = props.primaryFormat === 'currency' ? 500 : 5;
    const max = Math.max(floor, ...vals);
    return { min, max: max === min ? min + floor : max };
});

const secondaryBounds = computed(() => {
    if (sameScale.value) return primaryBounds.value;
    const vals = props.data.map((d) => Number(d.secondaryValue || 0));
    if (vals.length === 0) {
        return { min: 0, max: 10 };
    }
    const floor = props.secondaryFormat === 'currency' ? 500 : 5;
    const max = Math.max(floor, ...vals);
    return { min: 0, max };
});

const xForIndex = (idx) => {
    const n = props.data.length;
    if (n <= 1) return padL + plotW.value / 2;
    return padL + (idx / (n - 1)) * plotW.value;
};

const yForPrimary = (val) => {
    const { min, max } = primaryBounds.value;
    const ratio = (Number(val || 0) - min) / (max - min);
    return padT + (1 - ratio) * plotH;
};

const yForSecondary = (val) => {
    const { min, max } = secondaryBounds.value;
    const ratio = (Number(val || 0) - min) / (max - min);
    return padT + (1 - ratio) * plotH;
};

const points = computed(() =>
    props.data.map((d, idx) => ({
        ...d,
        x: xForIndex(idx),
        y1: yForPrimary(d.primaryValue),
        y2: yForSecondary(d.secondaryValue),
    })),
);

const primaryLinePath = computed(() => {
    if (points.value.length === 0) return '';
    return points.value.map((p, i) => `${i === 0 ? 'M' : 'L'} ${p.x.toFixed(1)} ${p.y1.toFixed(1)}`).join(' ');
});

const primaryAreaPath = computed(() => {
    if (points.value.length < 2) return '';
    const baseY = yForPrimary(0).toFixed(1);
    const firstX = points.value[0].x.toFixed(1);
    const lastX = points.value[points.value.length - 1].x.toFixed(1);
    return `${primaryLinePath.value} L ${lastX} ${baseY} L ${firstX} ${baseY} Z`;
});

const secondaryLinePath = computed(() => {
    if (points.value.length === 0) return '';
    return points.value.map((p, i) => `${i === 0 ? 'M' : 'L'} ${p.x.toFixed(1)} ${p.y2.toFixed(1)}`).join(' ');
});

const yTicksPrimary = computed(() => {
    const { min, max } = primaryBounds.value;
    const steps = 4;
    return Array.from({ length: steps + 1 }, (_, i) => {
        const value = min + ((max - min) * i) / steps;
        return { value, y: yForPrimary(value) };
    });
});

const yTicksSecondary = computed(() => {
    if (sameScale.value) return [];
    const { min, max } = secondaryBounds.value;
    const steps = 4;
    return Array.from({ length: steps + 1 }, (_, i) => {
        const value = min + ((max - min) * i) / steps;
        return { value, y: yForSecondary(value) };
    });
});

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

const formatVal = (value, fmt) => {
    if (fmt === 'currency') {
        return new Intl.NumberFormat('en-PH', {
            style: 'currency',
            currency: 'PHP',
            maximumFractionDigits: 0,
        }).format(Number(value || 0));
    }
    return new Intl.NumberFormat('en-US', { maximumFractionDigits: 0 }).format(Math.round(Number(value || 0)));
};

const hoveredPoint = computed(() => (hoveredIdx.value !== null ? points.value[hoveredIdx.value] ?? null : null));

const bandWidth = computed(() => {
    const n = points.value.length;
    if (n <= 1) return plotW.value;
    return plotW.value / (n - 1);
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
                        showPrimary ? 'btn-primary' : 'btn-ghost bg-base-200 opacity-60',
                    ]"
                    @click="showPrimary = !showPrimary"
                >
                    <span class="w-2.5 h-2.5 rounded-full bg-primary-content border border-primary inline-block" />
                    {{ periodLabel }} {{ primaryLabel }}
                </button>
                <button
                    type="button"
                    :class="[
                        'btn btn-xs gap-1.5',
                        showSecondary ? 'bg-accent text-accent-content border-accent' : 'btn-ghost bg-base-200 opacity-60',
                    ]"
                    @click="showSecondary = !showSecondary"
                >
                    <span class="w-2.5 h-2.5 rounded-full bg-accent-content border border-accent inline-block" />
                    {{ periodLabel }} {{ secondaryLabel }}
                </button>
            </div>

            <div class="text-base-content/65">
                {{ data.length }} active {{ periodLabel.toLowerCase() }}(s)
            </div>
        </div>

        <div v-if="data.length === 0" class="py-12 text-center text-sm text-base-content/60">
            {{ emptyText }}
        </div>

        <div v-else class="relative w-full">
            <div
                v-if="hoveredPoint"
                class="absolute top-1 z-20 pointer-events-none whitespace-nowrap rounded-box bg-neutral text-neutral-content px-3 py-2 text-[11px] shadow-lg"
                :style="{
                    left: `${Math.min(82, Math.max(18, (hoveredPoint.x / svgW) * 100))}%`,
                    transform: 'translateX(-50%)',
                }"
            >
                <div class="font-semibold">
                    {{ hoveredPoint.label }}
                    <span v-if="hoveredPoint.subtitle" class="opacity-85"> · {{ hoveredPoint.subtitle }}</span>
                </div>
                <div class="flex items-center gap-3 mt-0.5">
                    <span v-if="showPrimary">{{ primaryLabel }}: {{ formatVal(hoveredPoint.primaryValue, primaryFormat) }}</span>
                    <span v-if="showSecondary">{{ secondaryLabel }}: {{ formatVal(hoveredPoint.secondaryValue, secondaryFormat) }}</span>
                </div>
            </div>

            <svg
                :viewBox="`0 0 ${svgW} ${svgH}`"
                class="w-full h-64 select-none overflow-visible"
                @mouseleave="hoveredIdx = null"
            >
                <g v-for="tick in yTicksPrimary" :key="`p-${tick.value}`">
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
                        {{ formatVal(tick.value, primaryFormat) }}
                    </text>
                </g>

                <g v-for="tick in yTicksSecondary" :key="`s-${tick.value}`">
                    <text
                        :x="svgW - padR + 8"
                        :y="tick.y + 4"
                        text-anchor="start"
                        class="fill-accent text-[10px] font-medium"
                    >
                        {{ formatVal(tick.value, secondaryFormat) }}
                    </text>
                </g>

                <path v-if="showPrimary && primaryAreaPath" :d="primaryAreaPath" class="fill-primary/12" />

                <path
                    v-if="showPrimary && primaryLinePath"
                    :d="primaryLinePath"
                    fill="none"
                    class="stroke-primary"
                    stroke-width="2.5"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                />

                <path
                    v-if="showSecondary && secondaryLinePath"
                    :d="secondaryLinePath"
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

                <g v-for="(p, idx) in points" :key="p.key">
                    <circle
                        v-if="showPrimary"
                        :cx="p.x"
                        :cy="p.y1"
                        :r="hoveredIdx === idx || points.length === 1 ? 5 : 3"
                        class="fill-primary stroke-base-100"
                        stroke-width="1.5"
                    />
                    <circle
                        v-if="showSecondary"
                        :cx="p.x"
                        :cy="p.y2"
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
                        {{ points[idx].shortLabel }}
                    </text>
                </g>

                <rect
                    v-for="(p, idx) in points"
                    :key="`hit-${p.key}`"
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
