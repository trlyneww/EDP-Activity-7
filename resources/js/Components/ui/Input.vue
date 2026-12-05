<script setup>
import { cn } from '@/lib/utils';

defineProps({
    modelValue: {
        type: [String, Number],
        default: '',
    },
    type: {
        type: String,
        default: 'text',
    },
    placeholder: {
        type: String,
        default: '',
    },
    required: {
        type: Boolean,
        default: false,
    },
    disabled: {
        type: Boolean,
        default: false,
    },
    autocomplete: {
        type: String,
        default: undefined,
    },
    id: {
        type: String,
        default: undefined,
    },
    class: {
        type: String,
        default: '',
    },
});

defineEmits(['update:modelValue']);
</script>

<template>
    <input
        :id="id"
        :type="type"
        :value="modelValue"
        :placeholder="placeholder"
        :required="required"
        :disabled="disabled"
        :autocomplete="autocomplete"
        :class="cn('input w-full bg-base-100 border-primary/30 focus:border-primary focus:outline-none', $props.class)"
        @input="$emit('update:modelValue', $event.target.value)"
    />
</template>
