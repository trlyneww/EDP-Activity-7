<script setup>
import { computed } from 'vue';
import { cn } from '@/lib/utils';

const props = defineProps({
    variant: {
        type: String,
        default: 'default',
    },
    class: {
        type: String,
        default: '',
    },
});

const variantClass = computed(() => ({
    default: 'bg-slate-500/20 text-slate-800 border-slate-600/40 dark:bg-slate-400/20 dark:text-slate-200 dark:border-slate-400/40',
    primary: 'bg-primary/15 text-primary border-primary/40',
    success: 'bg-emerald-500/20 text-emerald-900 border-emerald-600/45 dark:bg-emerald-400/20 dark:text-emerald-200 dark:border-emerald-400/45',
    warning: 'bg-amber-500/20 text-amber-950 border-amber-600/45 dark:bg-amber-400/20 dark:text-amber-200 dark:border-amber-400/45',
    info: 'bg-sky-500/20 text-sky-900 border-sky-600/45 dark:bg-sky-400/20 dark:text-sky-200 dark:border-sky-400/45',
    purple: 'bg-violet-500/20 text-violet-900 border-violet-600/45 dark:bg-violet-400/20 dark:text-violet-200 dark:border-violet-400/45',
    destructive: 'bg-rose-500/20 text-rose-900 border-rose-600/45 dark:bg-rose-400/20 dark:text-rose-200 dark:border-rose-400/45',
    outline: 'bg-base-100/60 text-primary border-primary/40',
}[props.variant] ?? 'bg-slate-500/20 text-slate-800 border-slate-600/40 dark:bg-slate-400/20 dark:text-slate-200 dark:border-slate-400/40'));
</script>

<template>
    <span :class="cn('badge h-auto min-h-6 rounded-full px-3 py-0.5 text-xs font-semibold border shadow-2xs', variantClass, props.class)">
        <slot />
    </span>
</template>
