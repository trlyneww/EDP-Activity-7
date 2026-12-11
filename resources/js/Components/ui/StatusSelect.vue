<script setup>
import { computed, nextTick, onBeforeUnmount, ref } from 'vue';
import { Check, ChevronDown } from 'lucide-vue-next';

const props = defineProps({
    modelValue: { type: String, required: true },
    options: { type: Object, required: true },
    bubbleClasses: { type: Object, required: true },
    dotClasses: { type: Object, default: () => ({}) },
    disabledKeys: { type: Array, default: () => [] },
    variant: { type: String, default: 'pill' }, // 'pill' | 'field'
    size: { type: String, default: 'xs' }, // 'xs' | 'sm' | 'md'
    minWidthClass: { type: String, default: '' },
    ariaLabel: { type: String, default: 'Change status' },
});

const emit = defineEmits(['update:modelValue', 'select']);

const isOpen = ref(false);
const triggerRef = ref(null);
const menuRef = ref(null);
const menuStyle = ref({ top: '0px', left: '0px', minWidth: '176px' });

const fallbackBubble = 'bg-slate-500/20 text-slate-900 border-slate-500/45 dark:bg-slate-400/20 dark:text-slate-200 dark:border-slate-400/45';

const currentLabel = computed(() => props.options[props.modelValue] ?? props.modelValue);
const currentBubbleClass = computed(() => props.bubbleClasses[props.modelValue] ?? fallbackBubble);
const currentDotClass = computed(() => props.dotClasses[props.modelValue] ?? '');

const fieldHeightClass = computed(() => {
    if (props.variant === 'pill') {
        return props.size === 'sm' ? 'h-8 min-h-8 px-3' : 'h-7 min-h-7 px-2.5';
    }
    if (props.size === 'xs') return 'h-7 min-h-7 px-2.5';
    if (props.size === 'md') return 'h-10 min-h-10 px-3 text-sm';
    return 'h-8 min-h-8 px-3';
});

const isDisabled = (key) => props.disabledKeys.includes(key) && key !== props.modelValue;

const updatePosition = () => {
    if (!triggerRef.value || typeof window === 'undefined') return;
    const rect = triggerRef.value.getBoundingClientRect();
    const minMenuWidth = Math.max(rect.width, 180);
    const estimatedHeight = Math.min(Object.keys(props.options).length * 36 + 16, 280);
    const spaceBelow = window.innerHeight - rect.bottom;
    const openUpward = spaceBelow < estimatedHeight + 12 && rect.top > estimatedHeight + 12;

    const top = openUpward
        ? Math.max(8, rect.top - estimatedHeight - 4)
        : Math.min(window.innerHeight - estimatedHeight - 8, rect.bottom + 4);
    const left = Math.max(8, Math.min(rect.left, window.innerWidth - minMenuWidth - 8));

    menuStyle.value = {
        top: `${top}px`,
        left: `${left}px`,
        minWidth: `${minMenuWidth}px`,
    };
};

const handleOutsidePointer = (event) => {
    const target = event.target;
    if (triggerRef.value?.contains(target) || menuRef.value?.contains(target)) {
        return;
    }
    closeMenu();
};

const handleKeyDown = (event) => {
    if (event.key === 'Escape') {
        closeMenu();
        triggerRef.value?.focus();
    }
};

const handleScroll = (event) => {
    if (menuRef.value && event?.target && menuRef.value.contains(event.target)) {
        return;
    }
    closeMenu();
};

const addListeners = () => {
    if (typeof window === 'undefined') return;
    document.addEventListener('mousedown', handleOutsidePointer, true);
    document.addEventListener('touchstart', handleOutsidePointer, true);
    document.addEventListener('keydown', handleKeyDown, true);
    window.addEventListener('resize', closeMenu);
    window.addEventListener('scroll', handleScroll, true);
};

const removeListeners = () => {
    if (typeof window === 'undefined') return;
    document.removeEventListener('mousedown', handleOutsidePointer, true);
    document.removeEventListener('touchstart', handleOutsidePointer, true);
    document.removeEventListener('keydown', handleKeyDown, true);
    window.removeEventListener('resize', closeMenu);
    window.removeEventListener('scroll', handleScroll, true);
};

const closeMenu = () => {
    if (!isOpen.value) return;
    isOpen.value = false;
    removeListeners();
};

const openMenu = async () => {
    isOpen.value = true;
    await nextTick();
    updatePosition();
    if (menuRef.value) {
        const rect = triggerRef.value?.getBoundingClientRect();
        const actualHeight = menuRef.value.offsetHeight || 200;
        const actualWidth = Math.max(rect?.width ?? 180, menuRef.value.offsetWidth || 180);
        if (rect && typeof window !== 'undefined') {
            const spaceBelow = window.innerHeight - rect.bottom;
            const openUpward = spaceBelow < actualHeight + 12 && rect.top > actualHeight + 12;
            const top = openUpward
                ? Math.max(8, rect.top - actualHeight - 4)
                : Math.min(window.innerHeight - actualHeight - 8, rect.bottom + 4);
            const left = Math.max(8, Math.min(rect.left, window.innerWidth - actualWidth - 8));
            menuStyle.value = {
                top: `${top}px`,
                left: `${left}px`,
                minWidth: `${Math.max(rect.width, 180)}px`,
            };
        }
    }
    addListeners();
};

const toggleMenu = () => {
    if (isOpen.value) {
        closeMenu();
    } else {
        openMenu();
    }
};

const selectOption = (key) => {
    if (isDisabled(key)) return;
    closeMenu();
    if (key !== props.modelValue) {
        emit('update:modelValue', key);
        emit('select', key);
    }
};

onBeforeUnmount(() => {
    removeListeners();
});
</script>

<template>
    <button
        ref="triggerRef"
        type="button"
        :aria-label="ariaLabel"
        :aria-expanded="isOpen"
        aria-haspopup="listbox"
        :class="[
            'inline-flex items-center justify-between gap-2 border font-semibold text-xs shadow-2xs transition cursor-pointer select-none whitespace-nowrap hover:brightness-95 dark:hover:brightness-110 focus:outline-none focus:ring-2 focus:ring-primary/40',
            variant === 'pill' ? 'rounded-full w-auto' : 'rounded-field w-full',
            fieldHeightClass,
            minWidthClass,
            currentBubbleClass,
        ]"
        @click="toggleMenu"
    >
        <span class="inline-flex items-center gap-1.5 min-w-0 truncate">
            <span v-if="currentDotClass" :class="['w-2 h-2 rounded-full shrink-0', currentDotClass]" />
            <span class="truncate">{{ currentLabel }}</span>
        </span>
        <ChevronDown
            :class="[
                'w-3.5 h-3.5 shrink-0 opacity-80 transition-transform duration-150',
                isOpen ? 'rotate-180' : '',
            ]"
        />
    </button>

    <Teleport to="body">
        <div
            v-if="isOpen"
            ref="menuRef"
            role="listbox"
            :style="menuStyle"
            class="fixed z-[1100] rounded-box bg-base-100 border border-primary/25 shadow-xl p-1.5 space-y-1 max-h-72 overflow-y-auto"
        >
            <button
                v-for="(label, key) in options"
                :key="key"
                type="button"
                role="option"
                :aria-selected="key === modelValue"
                :disabled="isDisabled(key)"
                :class="[
                    'w-full flex items-center justify-between gap-2 rounded-lg border px-2.5 py-1.5 text-xs font-semibold text-left transition',
                    bubbleClasses[key] ?? fallbackBubble,
                    isDisabled(key)
                        ? 'opacity-40 cursor-not-allowed pointer-events-none'
                        : 'cursor-pointer hover:brightness-95 dark:hover:brightness-110',
                    key === modelValue ? 'ring-1 ring-current/40' : '',
                ]"
                @click="selectOption(key)"
            >
                <span class="inline-flex items-center gap-2 min-w-0 truncate">
                    <span v-if="dotClasses[key]" :class="['w-2 h-2 rounded-full shrink-0', dotClasses[key]]" />
                    <span class="truncate">{{ label }}</span>
                </span>
                <Check v-if="key === modelValue" class="w-3.5 h-3.5 shrink-0" />
            </button>
        </div>
    </Teleport>
</template>
