<script setup>
import { cn } from '@/lib/utils';

defineProps({
    class: {
        type: String,
        default: '',
    },
});
</script>

<template>
    <div :class="cn('card card-border bg-base-100 border-primary/20 shadow-sm', $props.class)">
        <div v-if="$slots.header" class="px-5 py-4 border-b border-primary/15">
            <slot name="header" />
        </div>
        <div class="card-body p-5">
            <slot />
        </div>
        <div v-if="$slots.footer" class="px-5 py-3 border-t border-primary/15 bg-base-200/70 rounded-b-box">
            <slot name="footer" />
        </div>
    </div>
</template>
