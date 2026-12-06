<script setup>
import { computed } from 'vue';
import { ArrowDown, ArrowUp, ArrowUpDown } from 'lucide-vue-next';

const props = defineProps({
    label: { type: String, required: true },
    column: { type: String, required: true },
    activeSort: { type: String, default: '' },
    direction: { type: String, default: 'asc' },
    align: { type: String, default: 'left' },
});

const emit = defineEmits(['sort']);

const isActive = computed(() => props.activeSort === props.column);

const thAlignClass = computed(() => {
    if (props.align === 'right') return 'text-right';
    if (props.align === 'center') return 'text-center';
    return '';
});

const buttonAlignClass = computed(() => {
    if (props.align === 'right') return 'ml-auto';
    if (props.align === 'center') return 'mx-auto';
    return '';
});
</script>

<template>
    <th :class="thAlignClass">
        <button
            type="button"
            :class="[
                'inline-flex items-center gap-1 uppercase tracking-wider cursor-pointer select-none hover:text-primary transition-colors',
                buttonAlignClass,
                isActive ? 'text-primary font-bold' : '',
            ]"
            @click="emit('sort', column)"
        >
            <span>{{ label }}</span>
            <ArrowUp v-if="isActive && direction === 'asc'" class="w-3.5 h-3.5 shrink-0" />
            <ArrowDown v-else-if="isActive" class="w-3.5 h-3.5 shrink-0" />
            <ArrowUpDown v-else class="w-3 h-3 opacity-40 shrink-0" />
        </button>
    </th>
</template>
