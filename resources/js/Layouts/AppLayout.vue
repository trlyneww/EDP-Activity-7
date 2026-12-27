<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import ConfirmModal from '@/Components/ui/ConfirmModal.vue';
import MobileKeyboardDismiss from '@/Components/ui/MobileKeyboardDismiss.vue';
import { useConfirm } from '@/composables/useConfirm';
import {
    LayoutDashboard,
    ShoppingBag,
    Sprout,
    Store,
    Users,
    UserCheck,
    Wallet,
    BarChart3,
    DatabaseBackup,
    UserCircle2,
    LogOut,
    CheckCircle2,
    AlertCircle,
    Menu,
    Sun,
    Moon,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    Truck,
    Package,
    PackagePlus,
    TrendingUp,
    TrendingDown,
    Zap,
    Send,
    X,
} from 'lucide-vue-next';

const page = usePage();
const user = computed(() => page.props.auth?.user || null);
const currentUrl = computed(() => page.url);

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

const isDark = ref(false);
const isMobileDrawerOpen = ref(false);
const isDesktopSidebarOpen = ref(true);

onMounted(() => {
    try {
        const saved = localStorage.getItem('rootstock-theme');
        isDark.value = saved === 'rootstock-dark';
        if (saved === 'rootstock' || saved === 'rootstock-dark') {
            document.documentElement.setAttribute('data-theme', saved);
        }
        const savedSidebar = localStorage.getItem('lenis-sidebar-open');
        if (savedSidebar === 'false') {
            isDesktopSidebarOpen.value = false;
        }
    } catch {
        isDark.value = false;
    }
});

const openSidebar = () => {
    if (typeof window !== 'undefined' && window.innerWidth >= 1024) {
        isDesktopSidebarOpen.value = true;
        try {
            localStorage.setItem('lenis-sidebar-open', 'true');
        } catch {
            // Ignore storage errors
        }
        return;
    }
    isMobileDrawerOpen.value = true;
};

const closeSidebar = () => {
    if (typeof window !== 'undefined' && window.innerWidth >= 1024) {
        isDesktopSidebarOpen.value = false;
        try {
            localStorage.setItem('lenis-sidebar-open', 'false');
        } catch {
            // Ignore storage errors
        }
    }
    isMobileDrawerOpen.value = false;
};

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

const parsePathAndTab = (url) => {
    try {
        const u = new URL(url || '/', 'http://localhost');
        return { pathname: u.pathname, tab: u.searchParams.get('tab') || '' };
    } catch {
        return { pathname: '/', tab: '' };
    }
};

const navItems = [
    {
        label: 'Dashboard',
        href: '/',
        match: (url) => parsePathAndTab(url).pathname === '/',
        icon: LayoutDashboard,
    },
    {
        key: 'orders',
        label: 'Orders',
        href: '/orders',
        match: (url) => parsePathAndTab(url).pathname.startsWith('/orders'),
        icon: ShoppingBag,
        children: [
            {
                label: 'Orders List',
                href: '/orders',
                match: (url) => {
                    const { pathname, tab } = parsePathAndTab(url);
                    return pathname === '/orders' && tab !== 'deliveries';
                },
                icon: ShoppingBag,
            },
            {
                label: 'Quick Entry',
                href: '/orders/quick-entry',
                match: (url) => parsePathAndTab(url).pathname === '/orders/quick-entry',
                icon: Zap,
            },
            {
                label: 'Delivery Schedules',
                href: '/orders?tab=deliveries',
                match: (url) => {
                    const { pathname, tab } = parsePathAndTab(url);
                    return pathname === '/orders' && tab === 'deliveries';
                },
                icon: Truck,
            },
        ],
    },
    {
        key: 'inventory',
        label: 'Inventory',
        href: '/inventory',
        match: (url) => parsePathAndTab(url).pathname.startsWith('/inventory'),
        icon: Sprout,
        children: [
            {
                label: 'Plant Catalog',
                href: '/inventory',
                match: (url) => {
                    const { pathname, tab } = parsePathAndTab(url);
                    return pathname.startsWith('/inventory') && tab !== 'restocks' && tab !== 'losses';
                },
                icon: Package,
            },
            {
                label: 'Bulk Restock',
                href: '/inventory?tab=restocks',
                match: (url) => {
                    const { pathname, tab } = parsePathAndTab(url);
                    return pathname.startsWith('/inventory') && tab === 'restocks';
                },
                icon: PackagePlus,
            },
            {
                label: 'Plant Losses',
                href: '/inventory?tab=losses',
                match: (url) => {
                    const { pathname, tab } = parsePathAndTab(url);
                    return pathname.startsWith('/inventory') && tab === 'losses';
                },
                icon: TrendingDown,
            },
        ],
    },
    {
        label: 'Suppliers',
        href: '/suppliers',
        match: (url) => parsePathAndTab(url).pathname.startsWith('/suppliers'),
        icon: Store,
    },
    {
        label: 'Customers',
        href: '/customers',
        match: (url) => parsePathAndTab(url).pathname.startsWith('/customers'),
        icon: Users,
    },
    {
        label: 'Personnel',
        href: '/personnel',
        match: (url) => parsePathAndTab(url).pathname.startsWith('/personnel'),
        icon: UserCheck,
    },
    {
        label: 'Expenses',
        href: '/expenses',
        match: (url) => parsePathAndTab(url).pathname.startsWith('/expenses'),
        icon: Wallet,
    },
    {
        key: 'reports',
        label: 'Reports',
        href: '/reports',
        match: (url) => parsePathAndTab(url).pathname.startsWith('/reports'),
        icon: BarChart3,
        children: [
            {
                label: 'Sales & Profit',
                href: '/reports',
                match: (url) => {
                    const { pathname, tab } = parsePathAndTab(url);
                    return pathname.startsWith('/reports') && !['restocks', 'deliveries', 'losses'].includes(tab);
                },
                icon: TrendingUp,
            },
            {
                label: 'Restocks & Suppliers',
                href: '/reports?tab=restocks',
                match: (url) => {
                    const { pathname, tab } = parsePathAndTab(url);
                    return pathname.startsWith('/reports') && tab === 'restocks';
                },
                icon: PackagePlus,
            },
            {
                label: 'Delivery Trips',
                href: '/reports?tab=deliveries',
                match: (url) => {
                    const { pathname, tab } = parsePathAndTab(url);
                    return pathname.startsWith('/reports') && tab === 'deliveries';
                },
                icon: Truck,
            },
            {
                label: 'Plant Losses',
                href: '/reports?tab=losses',
                match: (url) => {
                    const { pathname, tab } = parsePathAndTab(url);
                    return pathname.startsWith('/reports') && tab === 'losses';
                },
                icon: TrendingDown,
            },
        ],
    },
    {
        label: 'Telegram',
        href: '/telegram',
        match: (url) => parsePathAndTab(url).pathname.startsWith('/telegram'),
        icon: Send,
    },
    {
        label: 'Backups',
        href: '/backups',
        match: (url) => parsePathAndTab(url).pathname.startsWith('/backups'),
        icon: DatabaseBackup,
    },
    {
        label: 'Profile',
        href: '/profile',
        match: (url) => parsePathAndTab(url).pathname.startsWith('/profile'),
        icon: UserCircle2,
    },
];

const openMenus = ref({
    orders: parsePathAndTab(currentUrl.value).pathname.startsWith('/orders'),
    inventory: parsePathAndTab(currentUrl.value).pathname.startsWith('/inventory'),
    reports: parsePathAndTab(currentUrl.value).pathname.startsWith('/reports'),
});

watch(currentUrl, (next) => {
    const p = parsePathAndTab(next).pathname;
    if (p.startsWith('/orders')) openMenus.value.orders = true;
    if (p.startsWith('/inventory')) openMenus.value.inventory = true;
    if (p.startsWith('/reports')) openMenus.value.reports = true;
});

const toggleMenu = (key) => {
    openMenus.value[key] = !openMenus.value[key];
};

const closeMobileDrawer = () => {
    isMobileDrawerOpen.value = false;
};

const { confirmAction } = useConfirm();

const logout = async () => {
    const ok = await confirmAction({
        title: 'Sign Out?',
        message: "Are you sure you want to sign out of Leni's Nursery?",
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
    <div :class="['drawer min-h-screen bg-base-200 text-base-content', isDesktopSidebarOpen ? 'lg:drawer-open' : '']">
        <input id="rootstock-drawer" v-model="isMobileDrawerOpen" type="checkbox" class="drawer-toggle" />

        <div class="drawer-content flex flex-col min-w-0">
            <header class="navbar bg-base-100 border-b border-primary/15 px-3 sm:px-4 lg:px-8 py-0 h-14 min-h-0 lg:h-16 sticky top-0 z-30 gap-2 sm:gap-3 print:hidden">
                <div :class="['flex-none', isDesktopSidebarOpen ? 'lg:hidden' : '']">
                    <button
                        type="button"
                        aria-label="Open sidebar"
                        class="btn btn-ghost btn-square btn-sm sm:btn-md"
                        @click="openSidebar"
                    >
                        <Menu class="w-5 h-5" />
                    </button>
                </div>

                <div class="flex-1 min-w-0">
                    <slot name="header">
                        <h1 class="font-display text-base sm:text-lg uppercase text-primary truncate">Leni's Nursery</h1>
                    </slot>
                </div>

                <div class="flex-none flex items-center gap-2 ml-1 sm:ml-2">
                    <label
                        class="swap swap-rotate btn btn-ghost btn-circle btn-sm"
                        :title="isDark ? 'Switch to Light Mode' : 'Switch to Dark Mode'"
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

            <main class="p-3 sm:p-4 lg:p-8 pb-6 lg:pb-8 space-y-4 lg:space-y-6 flex-1 min-w-0">
                <Transition
                    enter-active-class="transition ease-out duration-200"
                    enter-from-class="opacity-0 -translate-y-1"
                    enter-to-class="opacity-100 translate-y-0"
                    leave-active-class="transition ease-in duration-150"
                    leave-from-class="opacity-100 translate-y-0"
                    leave-to-class="opacity-0 -translate-y-1"
                >
                    <div v-if="visibleSuccess" role="alert" class="alert alert-success shadow-sm flex items-center justify-between gap-2">
                        <div class="flex items-center gap-2 min-w-0">
                            <CheckCircle2 class="w-4 h-4 shrink-0" />
                            <span class="text-sm font-medium">{{ visibleSuccess }}</span>
                        </div>
                        <button
                            type="button"
                            aria-label="Close notification"
                            class="btn btn-ghost btn-xs btn-square shrink-0"
                            @click="dismissSuccess"
                        >
                            <X class="w-4 h-4" />
                        </button>
                    </div>
                </Transition>

                <div v-if="visibleError" role="alert" class="alert alert-error shadow-sm flex items-center justify-between gap-2">
                    <div class="flex items-center gap-2 min-w-0">
                        <AlertCircle class="w-4 h-4 shrink-0" />
                        <span class="text-sm font-medium">{{ visibleError }}</span>
                    </div>
                    <button
                        type="button"
                        aria-label="Close notification"
                        class="btn btn-ghost btn-xs btn-square shrink-0"
                        @click="dismissError"
                    >
                        <X class="w-4 h-4" />
                    </button>
                </div>

                <div v-if="$slots.actions" class="flex flex-wrap items-center justify-between gap-2 print:hidden">
                    <slot name="actions" />
                </div>

                <slot />
            </main>
        </div>

        <div class="drawer-side z-40 print:hidden no-scrollbar lg:!overflow-visible">
            <label for="rootstock-drawer" aria-label="close sidebar" class="drawer-overlay"></label>

            <div class="relative h-dvh w-68">
                <aside class="w-full h-full max-h-dvh overflow-hidden bg-primary text-primary-content dark:bg-neutral dark:text-neutral-content dark:border-r dark:border-primary/20 flex flex-col shadow-xl">
                <div class="shrink-0 px-5 py-4 border-b border-primary-content/15 dark:border-primary/20 flex items-center gap-3">
                    <img
                        src="/images/logo.png"
                        alt="Leni's Nursery"
                        class="h-11 w-11 rounded-full object-contain shrink-0"
                    />
                    <div class="min-w-0">
                        <div class="font-display text-base tracking-wide text-primary-content dark:text-neutral-content leading-tight">
                            Leni's Nursery
                        </div>
                        <div class="text-[11px] font-medium text-primary-content/75 dark:text-neutral-content/70">
                            Plant Nursery · v2
                        </div>
                    </div>
                </div>

                <nav class="flex-1 min-h-0 overflow-y-auto overscroll-contain no-scrollbar">
                    <ul class="menu w-full px-3 py-3 gap-0.5">
                        <li v-for="item in navItems" :key="item.label">
                            <template v-if="item.children">
                                <button
                                    type="button"
                                    :class="[
                                        'flex items-center justify-between gap-2 px-3.5 py-2 rounded-lg text-sm transition-colors w-full',
                                        item.match(currentUrl)
                                            ? 'bg-primary-content/15 text-primary-content dark:bg-primary/20 dark:text-neutral-content font-semibold'
                                            : 'text-primary-content/90 hover:bg-primary-content/15 hover:text-primary-content dark:text-neutral-content/85 dark:hover:bg-primary/15 dark:hover:text-neutral-content',
                                    ]"
                                    @click="toggleMenu(item.key)"
                                >
                                    <span class="flex items-center gap-3">
                                        <component :is="item.icon" class="w-4 h-4 shrink-0" />
                                        <span>{{ item.label }}</span>
                                    </span>
                                    <ChevronDown
                                        :class="[
                                            'w-4 h-4 shrink-0 transition-transform duration-200',
                                            openMenus[item.key] ? 'rotate-180' : '',
                                        ]"
                                    />
                                </button>

                                <ul v-show="openMenus[item.key]" class="mt-1 ml-3 pl-2.5 border-l border-primary-content/20 dark:border-primary/25 space-y-1">
                                    <li v-for="child in item.children" :key="child.label">
                                        <Link
                                            :href="child.href"
                                            :class="[
                                                'flex items-center gap-2.5 px-3 py-1.5 rounded-lg text-xs transition-colors',
                                                child.match(currentUrl)
                                                    ? 'bg-primary-content text-primary dark:bg-primary dark:text-primary-content font-semibold shadow-xs'
                                                    : 'text-primary-content/85 hover:bg-primary-content/15 hover:text-primary-content dark:text-neutral-content/80 dark:hover:bg-primary/15 dark:hover:text-neutral-content',
                                            ]"
                                            @click="closeMobileDrawer"
                                        >
                                            <component :is="child.icon" class="w-3.5 h-3.5 shrink-0" />
                                            <span>{{ child.label }}</span>
                                        </Link>
                                    </li>
                                </ul>
                            </template>

                            <Link
                                v-else
                                :href="item.href"
                                :class="[
                                    'flex items-center gap-3 px-3.5 py-2 rounded-lg text-sm transition-colors',
                                    item.match && item.match(currentUrl)
                                        ? 'bg-primary-content text-primary dark:bg-primary dark:text-primary-content font-semibold shadow-xs'
                                        : 'text-primary-content/90 hover:bg-primary-content/15 hover:text-primary-content dark:text-neutral-content/85 dark:hover:bg-primary/15 dark:hover:text-neutral-content',
                                ]"
                                @click="closeMobileDrawer"
                            >
                                <component :is="item.icon" class="w-4 h-4 shrink-0" />
                                <span>{{ item.label }}</span>
                            </Link>
                        </li>
                    </ul>
                </nav>

                <div class="shrink-0 p-3.5 border-t border-primary-content/15 dark:border-primary/20 space-y-2">
                    <div v-if="user" class="px-3 py-2 rounded-lg bg-primary-content/10 border border-primary-content/15 dark:bg-base-100/70 dark:border-primary/20">
                        <div class="text-xs font-semibold text-primary-content dark:text-neutral-content truncate">{{ user.name }}</div>
                        <div class="text-[11px] text-primary-content/75 dark:text-neutral-content/70 truncate">{{ user.email }}</div>
                    </div>
                    <button
                        v-if="user"
                        type="button"
                        class="btn btn-sm btn-ghost w-full justify-start gap-2.5 text-primary-content hover:bg-primary-content/15 dark:text-neutral-content dark:hover:bg-primary/15"
                        @click="logout"
                    >
                        <LogOut class="w-4 h-4" />
                        <span>Sign out</span>
                    </button>
                </div>
                </aside>

                <button
                    type="button"
                    aria-label="Close sidebar"
                    title="Close sidebar"
                    :class="[
                        'absolute right-0 top-1/2 translate-x-1/2 -translate-y-1/2 z-50 w-8 h-8 rounded-full items-center justify-center bg-base-100 text-primary hover:bg-primary hover:text-primary-content border border-primary/30 dark:border-primary/40 shadow-md transition-colors cursor-pointer',
                        isMobileDrawerOpen ? 'flex' : 'hidden lg:flex',
                    ]"
                    @click="closeSidebar"
                >
                    <ChevronLeft class="w-4 h-4" />
                </button>
            </div>
        </div>

        <button
            v-if="!isDesktopSidebarOpen"
            type="button"
            aria-label="Open sidebar"
            title="Open sidebar"
            class="hidden lg:flex fixed left-2 top-1/2 -translate-y-1/2 z-30 w-8 h-8 rounded-full items-center justify-center bg-base-100 text-primary hover:bg-primary hover:text-primary-content border border-primary/30 dark:border-primary/40 shadow-md transition-colors cursor-pointer print:hidden"
            @click="openSidebar"
        >
            <ChevronRight class="w-4 h-4" />
        </button>

        <ConfirmModal />
        <MobileKeyboardDismiss />
    </div>
</template>
