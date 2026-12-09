<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import ConfirmModal from '@/Components/ui/ConfirmModal.vue';
import { useConfirm } from '@/composables/useConfirm';
import {
    LayoutDashboard,
    ShoppingBag,
    Sprout,
    Store,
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
    ChevronDown,
    Truck,
    Package,
    PackagePlus,
    TrendingUp,
    Zap,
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
                label: 'All Orders',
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
                    return pathname.startsWith('/inventory') && tab !== 'restocks';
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
                    return pathname.startsWith('/reports') && tab !== 'restocks' && tab !== 'deliveries';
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
        ],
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

const openMobileDrawer = () => {
    const el = document.getElementById('rootstock-drawer');
    if (el && 'checked' in el) {
        el.checked = true;
    }
};

const closeMobileDrawer = () => {
    const el = document.getElementById('rootstock-drawer');
    if (el && 'checked' in el) {
        el.checked = false;
    }
};

const activeDockKey = computed(() => {
    const { pathname, tab } = parsePathAndTab(currentUrl.value);
    if (pathname === '/') return 'dashboard';
    if (pathname === '/orders/quick-entry') return 'quick_entry';
    if (pathname === '/orders' && tab === 'deliveries') return 'deliveries';
    if (pathname.startsWith('/orders')) return 'orders';
    return 'menu';
});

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
            <header class="navbar bg-base-100 border-b border-primary/15 px-3 sm:px-4 lg:px-8 py-2 min-h-14 lg:min-h-18 sticky top-0 z-30 gap-2 sm:gap-3 print:hidden">
                <div class="flex-none lg:hidden">
                    <label for="rootstock-drawer" aria-label="open sidebar" class="btn btn-ghost btn-square btn-sm sm:btn-md drawer-button">
                        <Menu class="w-5 h-5" />
                    </label>
                </div>

                <div class="flex-1 min-w-0">
                    <slot name="header">
                        <h1 class="font-display text-lg uppercase text-primary">RootStock</h1>
                    </slot>
                </div>

                <div class="flex-none flex items-center gap-2 ml-1 sm:ml-2">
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

            <main class="p-3 sm:p-4 lg:p-8 pb-24 lg:pb-8 space-y-5 lg:space-y-6 flex-1 min-w-0">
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

            <div class="dock dock-sm lg:hidden bg-base-100 border-t border-primary/15 text-base-content/75 z-30 shadow-lg print:hidden">
                <Link href="/" :class="activeDockKey === 'dashboard' ? 'dock-active text-primary' : ''">
                    <LayoutDashboard class="w-5 h-5" />
                    <span class="dock-label text-[10px]">Dashboard</span>
                </Link>
                <Link href="/orders/quick-entry" :class="activeDockKey === 'quick_entry' ? 'dock-active text-primary' : ''">
                    <Zap class="w-5 h-5" />
                    <span class="dock-label text-[10px]">Quick</span>
                </Link>
                <Link href="/orders" :class="activeDockKey === 'orders' ? 'dock-active text-primary' : ''">
                    <ShoppingBag class="w-5 h-5" />
                    <span class="dock-label text-[10px]">Orders</span>
                </Link>
                <Link href="/orders?tab=deliveries" :class="activeDockKey === 'deliveries' ? 'dock-active text-primary' : ''">
                    <Truck class="w-5 h-5" />
                    <span class="dock-label text-[10px]">Deliveries</span>
                </Link>
                <button type="button" :class="activeDockKey === 'menu' ? 'dock-active text-primary' : ''" @click="openMobileDrawer">
                    <Menu class="w-5 h-5" />
                    <span class="dock-label text-[10px]">Menu</span>
                </button>
            </div>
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
                        <template v-if="item.children">
                            <button
                                type="button"
                                :class="[
                                    'flex items-center justify-between gap-2 px-3.5 py-2.5 rounded-lg text-sm transition-colors w-full',
                                    item.match(currentUrl)
                                        ? 'bg-primary-content/15 text-primary-content font-semibold'
                                        : 'text-primary-content/90 hover:bg-primary-content/15 hover:text-primary-content',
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

                            <ul v-show="openMenus[item.key]" class="mt-1 ml-3 pl-2.5 border-l border-primary-content/20 space-y-1">
                                <li v-for="child in item.children" :key="child.label">
                                    <Link
                                        :href="child.href"
                                        :class="[
                                            'flex items-center gap-2.5 px-3 py-2 rounded-lg text-xs transition-colors',
                                            child.match(currentUrl)
                                                ? 'bg-primary-content text-primary font-semibold shadow-xs'
                                                : 'text-primary-content/85 hover:bg-primary-content/15 hover:text-primary-content',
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
                                'flex items-center gap-3 px-3.5 py-2.5 rounded-lg text-sm transition-colors',
                                item.match && item.match(currentUrl)
                                    ? 'bg-primary-content text-primary font-semibold shadow-xs'
                                    : 'text-primary-content/90 hover:bg-primary-content/15 hover:text-primary-content',
                            ]"
                            @click="closeMobileDrawer"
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
