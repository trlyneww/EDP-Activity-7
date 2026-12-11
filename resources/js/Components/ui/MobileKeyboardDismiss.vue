<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { ChevronDown } from 'lucide-vue-next';

const isVisible = ref(false);
const bubbleBottom = ref(12);

let hideTimer = null;
let maxViewportHeight = 0;
let keyboardConfirmedOpen = false;

const NON_TYPING_INPUT_TYPES = new Set([
    'checkbox',
    'radio',
    'range',
    'color',
    'file',
    'submit',
    'button',
    'reset',
    'hidden',
    'date',
    'time',
    'month',
    'week',
]);

const isTouchMobile = () => {
    if (typeof window === 'undefined') return false;
    if (window.innerWidth >= 1024) return false;
    return (
        'ontouchstart' in window ||
        (navigator.maxTouchPoints ?? 0) > 0 ||
        Boolean(window.matchMedia?.('(pointer: coarse)').matches)
    );
};

const isTypingElement = (el) => {
    if (!el || !(el instanceof HTMLElement)) return false;
    if (el.hasAttribute('disabled') || el.hasAttribute('readonly')) return false;

    const tag = el.tagName;
    if (tag === 'TEXTAREA') return true;
    if (el.isContentEditable) return true;
    if (tag === 'INPUT') {
        const type = (el.getAttribute('type') || 'text').toLowerCase();
        return !NON_TYPING_INPUT_TYPES.has(type);
    }

    return false;
};

const clearHideTimer = () => {
    if (hideTimer !== null) {
        clearTimeout(hideTimer);
        hideTimer = null;
    }
};

const syncPosition = () => {
    if (typeof window === 'undefined') return;

    const vv = window.visualViewport;
    if (!vv) {
        bubbleBottom.value = 12;
        return;
    }

    maxViewportHeight = Math.max(maxViewportHeight, window.innerHeight, vv.height);
    const bottomOffset = Math.max(0, window.innerHeight - (vv.offsetTop + vv.height));
    bubbleBottom.value = Math.round(bottomOffset + 12);

    const delta = maxViewportHeight - vv.height;
    if (delta > 120) {
        keyboardConfirmedOpen = true;
    } else if (keyboardConfirmedOpen && delta < 80) {
        keyboardConfirmedOpen = false;
        isVisible.value = false;
    }
};

const handleFocusIn = (event) => {
    clearHideTimer();
    if (!isTouchMobile() || !isTypingElement(event.target)) {
        isVisible.value = false;
        return;
    }

    if (typeof window !== 'undefined') {
        const vvHeight = window.visualViewport?.height || 0;
        maxViewportHeight = Math.max(maxViewportHeight, window.innerHeight, vvHeight);
    }
    keyboardConfirmedOpen = false;
    isVisible.value = true;
    syncPosition();
};

const handleFocusOut = () => {
    clearHideTimer();
    hideTimer = setTimeout(() => {
        const active = document.activeElement;
        if (!isTouchMobile() || !isTypingElement(active)) {
            keyboardConfirmedOpen = false;
            isVisible.value = false;
        }
        hideTimer = null;
    }, 80);
};

const dismissKeyboard = () => {
    clearHideTimer();
    const active = document.activeElement;
    if (active instanceof HTMLElement) {
        active.blur();
    }
    keyboardConfirmedOpen = false;
    isVisible.value = false;
};

onMounted(() => {
    if (typeof window === 'undefined') return;
    maxViewportHeight = Math.max(window.innerHeight, window.visualViewport?.height || 0);
    document.addEventListener('focusin', handleFocusIn, true);
    document.addEventListener('focusout', handleFocusOut, true);
    window.visualViewport?.addEventListener('resize', syncPosition);
    window.visualViewport?.addEventListener('scroll', syncPosition);
    window.addEventListener('resize', syncPosition);
});

onBeforeUnmount(() => {
    clearHideTimer();
    if (typeof window === 'undefined') return;
    document.removeEventListener('focusin', handleFocusIn, true);
    document.removeEventListener('focusout', handleFocusOut, true);
    window.visualViewport?.removeEventListener('resize', syncPosition);
    window.visualViewport?.removeEventListener('scroll', syncPosition);
    window.removeEventListener('resize', syncPosition);
});
</script>

<template>
    <Teleport to="body">
        <Transition
            enter-active-class="transition ease-out duration-150"
            enter-from-class="opacity-0 scale-90 translate-y-2"
            enter-to-class="opacity-100 scale-100 translate-y-0"
            leave-active-class="transition ease-in duration-100"
            leave-from-class="opacity-100 scale-100 translate-y-0"
            leave-to-class="opacity-0 scale-90 translate-y-2"
        >
            <button
                v-if="isVisible"
                type="button"
                aria-label="Close keyboard"
                title="Close keyboard"
                :style="{ bottom: `${bubbleBottom}px` }"
                class="lg:hidden print:hidden fixed left-1/2 -translate-x-1/2 z-[1200] w-11 h-11 rounded-full flex items-center justify-center bg-primary/95 text-primary-content dark:bg-primary dark:text-primary-content border-2 border-base-100/80 shadow-lg backdrop-blur-sm active:scale-90 transition-transform cursor-pointer"
                @pointerdown.prevent="dismissKeyboard"
                @mousedown.prevent="dismissKeyboard"
            >
                <ChevronDown class="w-5 h-5 stroke-[2.5]" />
            </button>
        </Transition>
    </Teleport>
</template>
