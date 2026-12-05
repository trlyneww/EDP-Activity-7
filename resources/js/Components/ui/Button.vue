<script setup>
import { computed } from 'vue';
import { cn } from '@/lib/utils';

const props = defineProps({
    variant: {
        type: String,
        default: 'default',
    },
    size: {
        type: String,
        default: 'md',
    },
    type: {
        type: String,
        default: 'button',
    },
    disabled: {
        type: Boolean,
        default: false,
    },
    class: {
        type: String,
        default: '',
    },
});

const variantClass = computed(() => ({
    default: 'btn-primary',
    secondary: 'btn-secondary',
    outline: 'btn-outline btn-primary',
    ghost: 'btn-ghost',
    destructive: 'btn-error',
}[props.variant] ?? 'btn-primary'));

const sizeClass = computed(() => ({
    xs: 'btn-xs',
    sm: 'btn-sm',
    md: 'btn-md',
    lg: 'btn-lg',
}[props.size] ?? 'btn-md'));
</script>

<template>
    <button
        :type="type"
        :disabled="disabled"
        :class="cn('btn', variantClass, sizeClass, props.class)"
    >
        <slot />
    </button>
</template>
