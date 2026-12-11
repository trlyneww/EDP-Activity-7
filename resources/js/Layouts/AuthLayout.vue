<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import MobileKeyboardDismiss from '@/Components/ui/MobileKeyboardDismiss.vue';
import { Sun, Moon, X } from 'lucide-vue-next';

const page = usePage();
const isDark = ref(false);
const visibleSuccess = ref('');
const visibleError = ref('');
let successTimer = null;

const clearSuccessTimer = () => {
    if (successTimer !== null) {
        clearTimeout(successTimer);
        successTimer = null;
    }
};

const dismissSuccess = () => {
    clearSuccessTimer();
    visibleSuccess.value = '';
};

const dismissError = () => {
    visibleError.value = '';
};

watch(
    () => page.props.flash,
    (nextFlash) => {
        const nextSuccess = nextFlash?.success || '';
        const nextError = nextFlash?.error || '';
        clearSuccessTimer();
        visibleSuccess.value = nextSuccess;
        visibleError.value = nextError;
        if (nextSuccess) {
            successTimer = setTimeout(() => {
                visibleSuccess.value = '';
                successTimer = null;
            }, 3000);
        }
    },
    { immediate: true },
);

onBeforeUnmount(() => {
    clearSuccessTimer();
});

onMounted(() => {
    try {
        const saved = localStorage.getItem('rootstock-theme');
        isDark.value = saved === 'rootstock-dark';
        if (saved === 'rootstock' || saved === 'rootstock-dark') {
            document.documentElement.setAttribute('data-theme', saved);
        }
    } catch {
        isDark.value = false;
    }
});

const toggleTheme = () => {
    isDark.value = !isDark.value;
    const nextTheme = isDark.value ? 'rootstock-dark' : 'rootstock';
    document.documentElement.setAttribute('data-theme', nextTheme);
    try {
        localStorage.setItem('rootstock-theme', nextTheme);
    } catch {
        // Ignore storage errors
    }
};
</script>

<template>
    <div class="min-h-dvh flex flex-col lg:grid lg:grid-cols-12 bg-base-200 text-base-content relative">
        <div class="absolute top-3 right-3 sm:top-4 sm:right-4 z-20">
            <label class="swap swap-rotate btn btn-ghost btn-circle btn-sm text-primary-content dark:text-neutral-content lg:text-base-content lg:dark:text-base-content">
                <input
                    type="checkbox"
                    class="theme-controller"
                    value="rootstock-dark"
                    :checked="isDark"
                    @change="toggleTheme"
                />
                <Sun class="swap-off w-4 h-4" />
                <Moon class="swap-on w-4 h-4" />
            </label>
        </div>

        <section class="lg:col-span-6 flex flex-col items-center justify-center px-4 py-4 sm:px-6 sm:py-6 lg:px-8 lg:py-12 text-center bg-primary text-primary-content dark:bg-neutral dark:text-neutral-content dark:border-b lg:dark:border-b-0 lg:dark:border-r dark:border-primary/20 shrink-0">
            <img
                src="/images/logo.png"
                alt="Leni's Nursery logo"
                class="w-16 h-16 sm:w-20 sm:h-20 lg:w-64 lg:h-64 object-contain drop-shadow-md"
            />
            <h1 class="mt-2 lg:mt-6 font-display text-lg sm:text-2xl lg:text-5xl tracking-wide text-primary-content dark:text-neutral-content leading-tight">
                LENI'S NURSERY
            </h1>
            <p class="mt-0.5 lg:mt-3 text-xs sm:text-sm lg:text-xl font-bold text-primary-content/90 dark:text-neutral-content/85">
                Plant Inventory Management System
            </p>
        </section>

        <section class="lg:col-span-6 flex-1 flex items-start sm:items-center justify-center px-4 py-4 sm:px-6 sm:py-8 lg:py-10 bg-base-200 text-base-content">
            <div class="w-full max-w-md space-y-4">
                <div v-if="visibleSuccess" role="alert" class="alert alert-success text-xs flex items-center justify-between gap-2">
                    <span>{{ visibleSuccess }}</span>
                    <button
                        type="button"
                        aria-label="Close notification"
                        class="btn btn-ghost btn-xs btn-square shrink-0"
                        @click="dismissSuccess"
                    >
                        <X class="w-3.5 h-3.5" />
                    </button>
                </div>
                <div v-if="visibleError" role="alert" class="alert alert-error text-xs flex items-center justify-between gap-2">
                    <span>{{ visibleError }}</span>
                    <button
                        type="button"
                        aria-label="Close notification"
                        class="btn btn-ghost btn-xs btn-square shrink-0"
                        @click="dismissError"
                    >
                        <X class="w-3.5 h-3.5" />
                    </button>
                </div>

                <div class="card card-border bg-base-100 border-primary/25 shadow-lg">
                    <div class="card-body p-5 sm:p-7 lg:p-8">
                        <slot />
                    </div>
                </div>
            </div>
        </section>
        <MobileKeyboardDismiss />
    </div>
</template>
