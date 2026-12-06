<script setup>
import { computed, onMounted, ref } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import ConfirmModal from '@/Components/ui/ConfirmModal.vue';
import { useConfirm } from '@/composables/useConfirm';
import {
    LayoutDashboard,
    ShoppingBag,
    Sprout,
    Users,
    UserCheck,
    BarChart3,
    DatabaseBackup,
    UserCircle2,
    LogOut,
    CheckCircle2,
    AlertCircle,
    Menu,
    Sun,
    Moon,
} from 'lucide-vue-next';

const page = usePage();
const user = computed(() => page.props.auth?.user || null);
const flash = computed(() => page.props.flash || {});
const currentUrl = computed(() => page.url);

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

const navItems = [
    { label: 'Dashboard', href: '/', match: (url) => url === '/' || url.startsWith('/?'), icon: LayoutDashboard },
    { label: 'Orders', href: '/orders', match: (url) => url.startsWith('/orders'), icon: ShoppingBag },
    { label: 'Inventory', href: '/inventory', match: (url) => url.startsWith('/inventory'), icon: Sprout },
    { label: 'Customers', href: '/customers', match: (url) => url.startsWith('/customers'), icon: Users },
    { label: 'Personnel', href: '/personnel', match: (url) => url.startsWith('/personnel'), icon: UserCheck },
    { label: 'Reports', href: '/reports', match: (url) => url.startsWith('/reports'), icon: BarChart3 },
    { label: 'Backups', href: '/backups', match: (url) => url.startsWith('/backups'), icon: DatabaseBackup },
    { label: 'Profile', href: '/profile', match: (url) => url.startsWith('/profile'), icon: UserCircle2 },
];

const { confirmAction } = useConfirm();

const logout = async () => {
    const ok = await confirmAction({
        title: 'Sign Out?',
        message: 'Are you sure you want to sign out of RootStock?',
        confirmText: 'Proceed',
        cancelText: 'No',
        variant: 'warning',
    });
    if (ok) {
        router.post('/logout');
    }
};
</script>

<template>
    <div class="drawer lg:drawer-open min-h-screen bg-base-200 text-base-content">
        <input id="rootstock-drawer" type="checkbox" class="drawer-toggle" />

        <div class="drawer-content flex flex-col min-w-0">
            <header class="navbar bg-base-100 border-b border-primary/15 px-4 lg:px-8 min-h-18 sticky top-0 z-30 gap-3 print:hidden">
                <div class="flex-none lg:hidden">
                    <label for="rootstock-drawer" aria-label="open sidebar" class="btn btn-ghost btn-square drawer-button">
                        <Menu class="w-5 h-5" />
                    </label>
                </div>

                <div class="flex-1 min-w-0">
                    <slot name="header">
                        <h1 class="font-display text-lg uppercase text-primary">RootStock</h1>
                    </slot>
                </div>

                <div class="flex-none flex items-center gap-2 ml-2">
                    <label
                        class="swap swap-rotate btn btn-ghost btn-circle btn-sm"
                        :title="isDark ? 'Switch to RootStock Cream' : 'Switch to RootStock Dark'"
                    >
                        <input
                            type="checkbox"
                            class="theme-controller"
                            value="rootstock-dark"
                            :checked="isDark"
                            @change="toggleTheme"
                        />
                        <Sun class="swap-off w-4 h-4 text-primary" />
                        <Moon class="swap-on w-4 h-4 text-primary" />
                    </label>
                </div>
            </header>

            <main class="p-4 lg:p-8 space-y-6 flex-1">
                <div v-if="flash.success" role="alert" class="alert alert-success shadow-sm">
                    <CheckCircle2 class="w-4 h-4 shrink-0" />
                    <span class="text-sm font-medium">{{ flash.success }}</span>
                </div>

                <div v-if="flash.error" role="alert" class="alert alert-error shadow-sm">
                    <AlertCircle class="w-4 h-4 shrink-0" />
                    <span class="text-sm font-medium">{{ flash.error }}</span>
                </div>

                <slot />
            </main>
        </div>

        <div class="drawer-side z-40 print:hidden">
            <label for="rootstock-drawer" aria-label="close sidebar" class="drawer-overlay"></label>

            <aside class="w-68 min-h-full bg-primary text-primary-content flex flex-col shadow-xl">
                <div class="px-5 py-5 border-b border-primary-content/15 flex items-center gap-3">
                    <img
                        src="/images/logo.png"
                        alt="RootStock"
                        class="h-11 w-11 rounded-xl object-cover bg-primary-content/10 border border-primary-content/25 p-0.5"
                    />
                    <div class="min-w-0">
                        <div class="font-display text-base tracking-wide text-primary-content leading-tight">
                            Leni's Nursery
                        </div>
                        <div class="text-[11px] font-medium text-primary-content/75">
                            Plant Nursery · v2
                        </div>
                    </div>
                </div>

                <ul class="menu w-full flex-1 px-3 py-4 gap-1">
                    <li v-for="item in navItems" :key="item.label">
                        <Link
                            :href="item.href"
                            :class="[
                                'flex items-center gap-3 px-3.5 py-2.5 rounded-lg text-sm transition-colors',
                                item.match && item.match(currentUrl)
                                    ? 'bg-primary-content text-primary font-semibold shadow-xs'
                                    : 'text-primary-content/90 hover:bg-primary-content/15 hover:text-primary-content',
                            ]"
                        >
                            <component :is="item.icon" class="w-4 h-4 shrink-0" />
                            <span>{{ item.label }}</span>
                        </Link>
                    </li>
                </ul>

                <div class="p-4 border-t border-primary-content/15 space-y-2.5">
                    <div v-if="user" class="px-3 py-2 rounded-lg bg-primary-content/10 border border-primary-content/15">
                        <div class="text-xs font-semibold text-primary-content truncate">{{ user.name }}</div>
                        <div class="text-[11px] text-primary-content/75 truncate">{{ user.email }}</div>
                    </div>
                    <button
                        v-if="user"
                        type="button"
                        class="btn btn-sm btn-ghost w-full justify-start gap-2.5 text-primary-content hover:bg-primary-content/15"
                        @click="logout"
                    >
                        <LogOut class="w-4 h-4" />
                        <span>Sign out</span>
                    </button>
                </div>
            </aside>
        </div>

        <ConfirmModal />
    </div>
</template>
