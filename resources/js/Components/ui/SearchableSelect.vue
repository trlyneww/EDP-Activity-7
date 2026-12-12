<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { Check, ChevronDown, Search, X } from 'lucide-vue-next';
import { normalizeGeoText } from '@/lib/bicolLocations';

const props = defineProps({
    modelValue: { type: String, default: '' },
    options: { type: Array, default: () => [] },
    placeholder: { type: String, default: 'Select...' },
    searchPlaceholder: { type: String, default: 'Type to search...' },
    disabled: { type: Boolean, default: false },
    size: { type: String, default: 'sm' }, // 'sm' | 'md'
    clearable: { type: Boolean, default: true },
    ariaLabel: { type: String, default: 'Select option' },
});

const emit = defineEmits(['update:modelValue']);

const isOpen = ref(false);
const searchQuery = ref('');
const highlightedIdx = ref(0);
const triggerRef = ref(null);
const searchInputRef = ref(null);
const menuRef = ref(null);
const listRef = ref(null);
const menuStyle = ref({ top: '0px', left: '0px', width: '240px' });

const triggerHeightClass = computed(() =>
    props.size === 'md' ? 'h-10 min-h-10 px-3 text-sm' : 'h-8 min-h-8 px-2.5 text-xs',
);

const filteredOptions = computed(() => {
    const q = normalizeGeoText(searchQuery.value);
    if (!q) return props.options;
    return props.options.filter((opt) => normalizeGeoText(opt).includes(q));
});

watch(filteredOptions, () => {
    highlightedIdx.value = 0;
});

watch(
    () => props.disabled,
    (isDisabled) => {
        if (isDisabled) closeMenu();
    },
);

const computePosition = (estimatedHeight = 260) => {
    if (!triggerRef.value || typeof window === 'undefined') return;
    const rect = triggerRef.value.getBoundingClientRect();
    const menuWidth = Math.max(rect.width, 220);
    const spaceBelow = window.innerHeight - rect.bottom;
    const openUpward = spaceBelow < estimatedHeight + 12 && rect.top > estimatedHeight + 12;

    const top = openUpward
        ? Math.max(8, rect.top - estimatedHeight - 4)
        : Math.min(window.innerHeight - estimatedHeight - 8, rect.bottom + 4);
    const left = Math.max(8, Math.min(rect.left, window.innerWidth - menuWidth - 8));

    menuStyle.value = {
        top: `${top}px`,
        left: `${left}px`,
        width: `${menuWidth}px`,
    };
};

const handleOutsidePointer = (event) => {
    const target = event.target;
    if (triggerRef.value?.contains(target) || menuRef.value?.contains(target)) {
        return;
    }
    closeMenu();
};

const handleGlobalScroll = (event) => {
    if (menuRef.value && event?.target && menuRef.value.contains(event.target)) {
        return;
    }
    closeMenu();
};

const handleGlobalKey = (event) => {
    if (event.key === 'Escape') {
        closeMenu();
        triggerRef.value?.focus();
    }
};

const handleResize = () => {
    computePosition(menuRef.value?.offsetHeight || 260);
};

const addListeners = () => {
    if (typeof window === 'undefined') return;
    document.addEventListener('mousedown', handleOutsidePointer, true);
    document.addEventListener('touchstart', handleOutsidePointer, true);
    document.addEventListener('keydown', handleGlobalKey, true);
    window.addEventListener('resize', handleResize);
    window.addEventListener('scroll', handleGlobalScroll, true);
};

const removeListeners = () => {
    if (typeof window === 'undefined') return;
    document.removeEventListener('mousedown', handleOutsidePointer, true);
    document.removeEventListener('touchstart', handleOutsidePointer, true);
    document.removeEventListener('keydown', handleGlobalKey, true);
    window.removeEventListener('resize', handleResize);
    window.removeEventListener('scroll', handleGlobalScroll, true);
};

const closeMenu = () => {
    if (!isOpen.value) return;
    isOpen.value = false;
    searchQuery.value = '';
    removeListeners();
};

const openMenu = async () => {
    if (props.disabled) return;
    isOpen.value = true;
    searchQuery.value = '';
    const activeIdx = props.options.findIndex((o) => o === props.modelValue);
    highlightedIdx.value = activeIdx >= 0 ? activeIdx : 0;

    await nextTick();
    computePosition(menuRef.value?.offsetHeight || 260);
    await nextTick();
    computePosition(menuRef.value?.offsetHeight || 260);

    addListeners();
    searchInputRef.value?.focus();
};

const toggleMenu = () => {
    if (isOpen.value) {
        closeMenu();
    } else {
        openMenu();
    }
};

const selectOption = (value) => {
    emit('update:modelValue', value);
    closeMenu();
    triggerRef.value?.focus();
};

const clearSelection = () => {
    if (props.disabled) return;
    emit('update:modelValue', '');
};

const onSearchKeydown = (event) => {
    const list = filteredOptions.value;
    if (event.key === 'ArrowDown') {
        event.preventDefault();
        if (list.length > 0) {
            highlightedIdx.value = (highlightedIdx.value + 1) % list.length;
        }
    } else if (event.key === 'ArrowUp') {
        event.preventDefault();
        if (list.length > 0) {
            highlightedIdx.value = (highlightedIdx.value - 1 + list.length) % list.length;
        }
    } else if (event.key === 'Enter') {
        event.preventDefault();
        if (list[highlightedIdx.value]) {
            selectOption(list[highlightedIdx.value]);
        }
    } else if (event.key === 'Escape') {
        event.preventDefault();
        closeMenu();
        triggerRef.value?.focus();
    }
};

onBeforeUnmount(() => {
    removeListeners();
});
</script>

<template>
    <div class="relative w-full">
        <div
            ref="triggerRef"
            role="combobox"
            tabindex="0"
            :aria-label="ariaLabel"
            :aria-expanded="isOpen"
            :aria-disabled="disabled"
            aria-haspopup="listbox"
            :class="[
                'w-full flex items-center justify-between gap-1.5 rounded-field border bg-base-100 border-primary/30 transition select-none focus:outline-none focus:border-primary',
                triggerHeightClass,
                disabled ? 'opacity-55 cursor-not-allowed bg-base-200/60' : 'cursor-pointer hover:border-primary/50',
            ]"
            @click="toggleMenu"
            @keydown.enter.prevent="toggleMenu"
            @keydown.space.prevent="toggleMenu"
        >
            <span :class="['truncate font-medium', modelValue ? 'text-base-content' : 'text-base-content/50']">
                {{ modelValue || placeholder }}
            </span>
            <span class="flex items-center gap-1 shrink-0">
                <button
                    v-if="clearable && modelValue && !disabled"
                    type="button"
                    aria-label="Clear selection"
                    class="p-0.5 rounded hover:bg-base-200 text-base-content/55 hover:text-base-content cursor-pointer"
                    @click.stop="clearSelection"
                >
                    <X class="w-3.5 h-3.5" />
                </button>
                <ChevronDown
                    :class="[
                        'w-3.5 h-3.5 text-base-content/60 transition-transform duration-150',
                        isOpen ? 'rotate-180' : '',
                    ]"
                />
            </span>
        </div>

        <Teleport to="body">
            <div
                v-if="isOpen"
                ref="menuRef"
                :style="menuStyle"
                class="fixed z-[1100] rounded-box bg-base-100 border border-primary/30 shadow-xl overflow-hidden flex flex-col"
            >
                <div class="p-2 border-b border-base-300 bg-base-200/40">
                    <label class="input input-xs bg-base-100 border-primary/30 flex items-center gap-1.5 w-full">
                        <Search class="w-3.5 h-3.5 text-base-content/50 shrink-0" />
                        <input
                            ref="searchInputRef"
                            v-model="searchQuery"
                            type="search"
                            :placeholder="searchPlaceholder"
                            class="grow min-w-0 text-xs"
                            @keydown="onSearchKeydown"
                        />
                    </label>
                </div>

                <div ref="listRef" role="listbox" class="max-h-56 overflow-y-auto p-1 space-y-0.5">
                    <div v-if="filteredOptions.length === 0" class="px-3 py-4 text-center text-xs text-base-content/60">
                        No matches found
                    </div>
                    <button
                        v-for="(option, idx) in filteredOptions"
                        :key="option"
                        type="button"
                        role="option"
                        :aria-selected="option === modelValue"
                        :class="[
                            'w-full flex items-center justify-between gap-2 rounded-lg px-2.5 py-1.5 text-xs text-left transition cursor-pointer',
                            option === modelValue
                                ? 'bg-primary text-primary-content font-semibold'
                                : idx === highlightedIdx
                                  ? 'bg-primary/12 text-base-content font-medium'
                                  : 'text-base-content hover:bg-base-200',
                        ]"
                        @mouseenter="highlightedIdx = idx"
                        @click="selectOption(option)"
                    >
                        <span class="truncate">{{ option }}</span>
                        <Check v-if="option === modelValue" class="w-3.5 h-3.5 shrink-0" />
                    </button>
                </div>
            </div>
        </Teleport>
    </div>
</template>
