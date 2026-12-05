<script setup>
import { computed, onMounted, ref } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { Sun, Moon } from 'lucide-vue-next';

const page = usePage();
const flash = computed(() => page.props.flash || {});
const isDark = ref(false);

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
    <div class="min-h-screen grid grid-cols-1 lg:grid-cols-12 bg-primary text-primary-content relative">
        <div class="absolute top-4 right-4 z-20">
            <label class="swap swap-rotate btn btn-ghost btn-circle btn-sm text-primary-content lg:text-base-content">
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

        <section class="lg:col-span-6 flex flex-col items-center justify-center px-8 py-12 text-center bg-primary text-primary-content">
            <img
                src="/images/logo.png"
                alt="RootStock logo"
                class="w-40 h-40 sm:w-56 sm:h-56 lg:w-72 lg:h-72 object-contain drop-shadow-md"
            />
            <h1 class="mt-6 font-display text-3xl sm:text-5xl tracking-wide text-primary-content">
                ROOTSTOCK
            </h1>
            <p class="mt-3 text-base sm:text-xl font-bold text-primary-content/90">
                Plant Inventory Management System
            </p>
            <p class="mt-2 text-xs uppercase tracking-widest text-primary-content/70">
                Nursery Sales, Orders &amp; Inventory · v2
            </p>
        </section>

        <section class="lg:col-span-6 flex items-center justify-center px-6 py-10 bg-base-200 text-base-content">
            <div class="w-full max-w-md space-y-4">
                <div v-if="flash.success" role="alert" class="alert alert-success text-xs">
                    <span>{{ flash.success }}</span>
                </div>
                <div v-if="flash.error" role="alert" class="alert alert-error text-xs">
                    <span>{{ flash.error }}</span>
                </div>

                <div class="card card-border bg-base-100 border-primary/25 shadow-lg">
                    <div class="card-body p-7 sm:p-8">
                        <slot />
                    </div>
                </div>
            </div>
        </section>
    </div>
</template>
