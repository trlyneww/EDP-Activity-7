<script setup>
import { computed } from 'vue';

const props = defineProps({
    items: {
        type: Array,
        required: true,
    },
});

const mobileGridClass = computed(() => {
    const count = props.items.length;
    if (count <= 1) return 'grid-cols-1';
    if (count === 2) return 'grid-cols-2';
    if (count === 3) return 'grid-cols-3';
    return 'grid-cols-4';
});
</script>

<template>
    <div>
        <!-- Mobile Single-Row Compact Strip -->
        <div
            :class="[
                'md:hidden rounded-box border border-primary/20 bg-base-100 shadow-2xs grid divide-x divide-primary/15 overflow-hidden',
                mobileGridClass,
            ]"
        >
            <div
                v-for="item in items"
                :key="item.label"
                class="px-1.5 py-2 text-center min-w-0"
            >
                <div class="text-[10px] font-medium text-base-content/70 truncate">
                    {{ item.mobileLabel || item.label }}
                </div>
                <div
                    :class="['text-sm font-bold tabular-nums truncate leading-tight mt-0.5', item.valueClass || 'text-base-content']"
                    :title="item.title || String(item.value)"
                >
                    {{ item.mobileValue ?? item.value }}
                </div>
            </div>
        </div>

        <!-- Desktop Horizontal Stats Strip -->
        <div class="hidden md:stats md:stats-horizontal shadow-sm border border-primary/20 bg-base-100 w-full">
            <div v-for="item in items" :key="item.label" class="stat">
                <div v-if="item.icon" :class="['stat-figure', item.iconClass || 'text-primary']">
                    <component :is="item.icon" class="w-6 h-6" />
                </div>
                <div class="stat-title text-base-content/70">{{ item.label }}</div>
                <div :class="['stat-value text-2xl', item.valueClass || '']">{{ item.value }}</div>
                <div v-if="item.desc" class="stat-desc text-base-content/65">{{ item.desc }}</div>
            </div>
        </div>
    </div>
</template>
