<script setup>
import { computed, ref, watch } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import Input from '@/Components/ui/Input.vue';
import SortableHeader from '@/Components/ui/SortableHeader.vue';
import CompactStatStrip from '@/Components/ui/CompactStatStrip.vue';
import { formatCompactCurrency } from '@/lib/formatters';
import { useConfirm } from '@/composables/useConfirm';
import RevenueChart from '@/Components/Dashboard/RevenueChart.vue';
import SalesTrendChart from '@/Components/Reports/SalesTrendChart.vue';
import RestockAnalyticsTab from '@/Components/Reports/RestockAnalyticsTab.vue';
import DeliveryAnalyticsTab from '@/Components/Reports/DeliveryAnalyticsTab.vue';
import PlantLossAnalyticsTab from '@/Components/Reports/PlantLossAnalyticsTab.vue';
import { PRICE_TYPE_LABELS } from '@/lib/statusStyles';
import { TREND_PERIOD_OPTIONS, normalizeTrendSeries } from '@/lib/trendSeries';
import {
    Download,
    FileSpreadsheet,
    TrendingUp,
    Award,
    ShoppingBag,
    Percent,
    Sprout,
    Users,
    ChevronDown,
} from 'lucide-vue-next';

const props = defineProps({
    summary: { type: Object, required: true },
    monthlyTrend: { type: Array, required: true },
    dailyTrend: { type: Array, required: true },
    weeklyTrend: { type: Array, default: () => [] },
    yearlyTrend: { type: Array, default: () => [] },
    undatedOrdersCount: { type: Number, default: 0 },
    byClassification: { type: Array, required: true },
    byPriceTier: { type: Array, required: true },
    topPlants: { type: Array, required: true },
    topCustomers: { type: Array, required: true },
    exportHistory: { type: Array, required: true },
    exportHistoryTotal: { type: Number, default: 0 },
    exportLimit: { type: Number, default: 5 },
    reportTypes: { type: Array, required: true },
    restockAnalytics: { type: Object, default: () => ({ summary: {}, trends: {}, bySupplier: [], topPlants: [] }) },
    deliveryAnalytics: { type: Object, default: () => ({ summary: {}, trends: {}, byArea: [], bySource: [], plantRevenueBySource: [], recentTrips: [] }) },
    plantLossAnalytics: { type: Object, default: () => ({ summary: {}, byLocation: [], topPlants: [], recentLosses: [] }) },
    activeTab: { type: String, default: 'sales' },
    filters: { type: Object, required: true },
});

const dateFrom = ref(props.filters.date_from ?? '');
const dateTo = ref(props.filters.date_to ?? '');
const status = ref(props.filters.status || 'delivered');
const restockMode = ref(props.filters.restock_mode || 'all');
const currentTab = ref(['sales', 'restocks', 'deliveries', 'losses'].includes(props.activeTab) ? props.activeTab : 'sales');
const generatingType = ref(null);
const showExportMenu = ref(false);

const runExportAndClose = (reportType) => {
    showExportMenu.value = false;
    generateReport(reportType);
};

watch(
    () => props.activeTab,
    (next) => {
        showExportMenu.value = false;
        if (['sales', 'restocks', 'deliveries', 'losses'].includes(next)) {
            currentTab.value = next;
        }
    },
);

watch(
    () => props.filters.restock_mode,
    (next) => {
        restockMode.value = next || 'all';
    },
);

const { confirmAction } = useConfirm();

const applyFilters = (nextExportLimit = props.exportLimit) => {
    router.get(
        '/reports',
        {
            tab: currentTab.value !== 'sales' ? currentTab.value : undefined,
            date_from: dateFrom.value || undefined,
            date_to: dateTo.value || undefined,
            status: status.value || undefined,
            restock_mode: restockMode.value !== 'all' ? restockMode.value : undefined,
            exports_limit: nextExportLimit !== 5 ? nextExportLimit : undefined,
        },
        { preserveState: true, replace: true },
    );
};

const changeRestockMode = (mode) => {
    restockMode.value = mode;
    currentTab.value = 'restocks';
    applyFilters();
};

const resetFilters = () => {
    dateFrom.value = '';
    dateTo.value = '';
    status.value = 'delivered';
    restockMode.value = 'all';
    router.get(
        '/reports',
        { tab: currentTab.value !== 'sales' ? currentTab.value : undefined },
        { preserveState: true, replace: true },
    );
};

const toggleExportLimit = () => {
    const next = props.exportLimit > 5 ? 5 : 20;
    applyFilters(next);
};

const generateReport = async (reportType, trendPeriod = null) => {
    const periodLabel = trendPeriod ? ` (${trendPeriod})` : '';
    const ok = await confirmAction({
        title: 'Generate Report Export?',
        message: `Generate '${reportType}${periodLabel}' CSV and save it to Export History?`,
        confirmText: 'Proceed',
        cancelText: 'No',
    });
    if (!ok) return;

    generatingType.value = reportType === 'Sales Trend Report' ? `trend-${trendPeriod}` : reportType;
    router.post(
        '/reports/export',
        {
            report_type: reportType,
            trend_period: trendPeriod,
            restock_mode: restockMode.value,
            date_from: dateFrom.value || null,
            date_to: dateTo.value || null,
            status: status.value || null,
        },
        {
            preserveScroll: true,
            onFinish: () => {
                generatingType.value = null;
            },
        },
    );
};

const activeTrendPeriod = ref('daily');
const trendOptions = TREND_PERIOD_OPTIONS;

const currentTrendMeta = computed(
    () => trendOptions.find((t) => t.key === activeTrendPeriod.value) ?? trendOptions[0],
);

const normalizedTrendData = computed(() =>
    normalizeTrendSeries(activeTrendPeriod.value, {
        daily: props.dailyTrend,
        weekly: props.weeklyTrend,
        monthly: props.monthlyTrend,
        yearly: props.yearlyTrend,
    }),
);

const barPeriod = ref('monthly');
const currentBarMeta = computed(
    () => trendOptions.find((t) => t.key === barPeriod.value) ?? trendOptions[2],
);
const activeBarTrend = computed(() =>
    normalizeTrendSeries(barPeriod.value, {
        daily: props.dailyTrend,
        weekly: props.weeklyTrend,
        monthly: props.monthlyTrend,
        yearly: props.yearlyTrend,
    }),
);

const trendSort = ref({ col: 'key', dir: 'desc' });
const toggleTrendSort = (col) => {
    if (trendSort.value.col === col) {
        trendSort.value.dir = trendSort.value.dir === 'asc' ? 'desc' : 'asc';
    } else {
        trendSort.value = { col, dir: 'desc' };
    }
};

const sortedTrendRows = computed(() => {
    const col = trendSort.value.col;
    const mult = trendSort.value.dir === 'asc' ? 1 : -1;
    return [...normalizedTrendData.value].sort((a, b) => {
        const va = a[col];
        const vb = b[col];
        if (typeof va === 'number' && typeof vb === 'number') {
            return (va - vb) * mult;
        }
        return String(va ?? '').localeCompare(String(vb ?? ''), undefined, { numeric: true, sensitivity: 'base' }) * mult;
    });
});

const trendTotals = computed(() => {
    const orders = normalizedTrendData.value.reduce((s, r) => s + r.order_count, 0);
    const units = normalizedTrendData.value.reduce((s, r) => s + r.units_sold, 0);
    const revenue = normalizedTrendData.value.reduce((s, r) => s + r.revenue, 0);
    const expenses = normalizedTrendData.value.reduce((s, r) => s + r.expenses, 0);
    const profit = normalizedTrendData.value.reduce((s, r) => s + r.profit, 0);
    const margin = revenue > 0 ? Number(((profit / revenue) * 100).toFixed(1)) : 0;
    return { orders, units, revenue, expenses, profit, margin };
});

const formatCurrency = (value) =>
    new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value || 0));

const salesReportStats = computed(() => [
    {
        label: 'Net Revenue',
        mobileLabel: 'Revenue',
        value: formatCurrency(props.summary.net_revenue),
        mobileValue: formatCompactCurrency(props.summary.net_revenue),
        desc: `Gross ${formatCurrency(props.summary.gross_revenue)} · Disc ${formatCurrency(props.summary.discounts)}${Number(props.summary.shipping_fees || 0) > 0 ? ` · Ship ${formatCurrency(props.summary.shipping_fees)}` : ''}`,
        icon: TrendingUp,
        iconClass: 'text-primary',
        title: formatCurrency(props.summary.net_revenue),
    },
    {
        label: 'Net Profit',
        mobileLabel: 'Profit',
        value: formatCurrency(props.summary.net_profit),
        mobileValue: formatCompactCurrency(props.summary.net_profit),
        valueClass: 'text-primary',
        desc: [
            `Cost ${formatCurrency(props.summary.cost)}`,
            `Comm ${formatCurrency(props.summary.commissions)}`,
            Number(props.summary.delivery_costs || 0) > 0 ? `Deliv ${formatCurrency(props.summary.delivery_costs)}` : null,
            Number(props.summary.general_expenses || 0) > 0 ? `Gen. Exp ${formatCurrency(props.summary.general_expenses)}` : null,
            Number(props.summary.delivery_plant_losses || 0) > 0 ? `Deliv Loss ${formatCurrency(props.summary.delivery_plant_losses)}` : null,
        ].filter(Boolean).join(' · '),
        icon: Award,
        iconClass: 'text-accent',
        title: formatCurrency(props.summary.net_profit),
    },
    {
        label: 'Orders & AOV',
        mobileLabel: 'Orders',
        value: props.summary.order_count,
        desc: `${props.summary.units_sold} plants · Avg ${formatCurrency(props.summary.avg_order_value)}/order`,
        icon: ShoppingBag,
        iconClass: 'text-secondary',
    },
    {
        label: 'Net Margin',
        mobileLabel: 'Margin',
        value: `${props.summary.profit_margin_pct}%`,
        valueClass: 'text-primary',
        desc: 'After plant cost & commissions',
        icon: Percent,
        iconClass: 'text-primary',
    },
]);

const formatBytes = (bytes) => {
    if (!bytes) return '—';
    const kb = bytes / 1024;
    return kb < 1024 ? `${kb.toFixed(1)} KB` : `${(kb / 1024).toFixed(2)} MB`;
};

const compareValues = (a, b, dir) => {
    const mult = dir === 'asc' ? 1 : -1;
    if (typeof a === 'number' && typeof b === 'number') {
        return (a - b) * mult;
    }
    return String(a ?? '').localeCompare(String(b ?? ''), undefined, { numeric: true, sensitivity: 'base' }) * mult;
};

const plantSort = ref({ col: 'revenue', dir: 'desc' });
const togglePlantSort = (col) => {
    if (plantSort.value.col === col) {
        plantSort.value.dir = plantSort.value.dir === 'asc' ? 'desc' : 'asc';
    } else {
        plantSort.value = { col, dir: col === 'name' ? 'asc' : 'desc' };
    }
};
const sortedTopPlants = computed(() =>
    [...props.topPlants].sort((a, b) => compareValues(a[plantSort.value.col], b[plantSort.value.col], plantSort.value.dir)),
);

const customerSort = ref({ col: 'total_spent', dir: 'desc' });
const toggleCustomerSort = (col) => {
    if (customerSort.value.col === col) {
        customerSort.value.dir = customerSort.value.dir === 'asc' ? 'desc' : 'asc';
    } else {
        customerSort.value = { col, dir: col === 'full_name' ? 'asc' : 'desc' };
    }
};
const sortedTopCustomers = computed(() =>
    [...props.topCustomers].sort((a, b) =>
        compareValues(a[customerSort.value.col], b[customerSort.value.col], customerSort.value.dir),
    ),
);

const exportSort = ref({ col: 'exported_at', dir: 'desc' });
const toggleExportSort = (col) => {
    if (exportSort.value.col === col) {
        exportSort.value.dir = exportSort.value.dir === 'asc' ? 'desc' : 'asc';
    } else {
        exportSort.value = { col, dir: col === 'exported_at' || col === 'file_bytes' ? 'desc' : 'asc' };
    }
};
const sortedExportHistory = computed(() =>
    [...props.exportHistory].sort((a, b) =>
        compareValues(a[exportSort.value.col], b[exportSort.value.col], exportSort.value.dir),
    ),
);

const PREVIEW_LIMIT = 3;

const expanded = ref({
    trendTable: false,
    classification: false,
    priceTier: false,
    topPlants: false,
    topCustomers: false,
    exports: false,
});

const toggleSection = (key) => {
    expanded.value[key] = !expanded.value[key];
};

const visibleTrendRows = computed(() =>
    expanded.value.trendTable ? sortedTrendRows.value : sortedTrendRows.value.slice(0, PREVIEW_LIMIT),
);
const visibleClassifications = computed(() =>
    expanded.value.classification ? props.byClassification : props.byClassification.slice(0, PREVIEW_LIMIT),
);
const visiblePriceTiers = computed(() =>
    expanded.value.priceTier ? props.byPriceTier : props.byPriceTier.slice(0, PREVIEW_LIMIT),
);
const visibleTopPlants = computed(() =>
    expanded.value.topPlants ? sortedTopPlants.value : sortedTopPlants.value.slice(0, PREVIEW_LIMIT),
);
const visibleTopCustomers = computed(() =>
    expanded.value.topCustomers ? sortedTopCustomers.value : sortedTopCustomers.value.slice(0, PREVIEW_LIMIT),
);
const visibleExports = computed(() =>
    expanded.value.exports ? sortedExportHistory.value : sortedExportHistory.value.slice(0, PREVIEW_LIMIT),
);
</script>

<template>
    <Head title="Reports &amp; Analytics" />

    <AppLayout>
        <template #header>
            <h1 class="font-display text-base sm:text-lg uppercase text-primary truncate">
                {{
                    currentTab === 'restocks'
                        ? 'Restocks & Suppliers Reports'
                        : currentTab === 'deliveries'
                          ? 'Delivery Trips Reports'
                          : currentTab === 'losses'
                            ? 'Plant Losses Reports'
                            : 'Sales & Profit Reports'
                }}
            </h1>
        </template>

        <template #actions>
            <div class="flex items-center justify-between gap-2 w-full">
                <div class="join">
                    <button
                        type="button"
                        :class="['btn btn-xs sm:btn-sm join-item', currentTab === 'sales' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                        @click="currentTab = 'sales'; applyFilters()"
                    >
                        Sales
                    </button>
                    <button
                        type="button"
                        :class="['btn btn-xs sm:btn-sm join-item', currentTab === 'restocks' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                        @click="currentTab = 'restocks'; applyFilters()"
                    >
                        Restocks
                    </button>
                    <button
                        type="button"
                        :class="['btn btn-xs sm:btn-sm join-item', currentTab === 'deliveries' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                        @click="currentTab = 'deliveries'; applyFilters()"
                    >
                        Deliveries
                    </button>
                    <button
                        type="button"
                        :class="['btn btn-xs sm:btn-sm join-item', currentTab === 'losses' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                        @click="currentTab = 'losses'; applyFilters()"
                    >
                        Losses
                    </button>
                </div>

                <div class="relative shrink-0">
                    <div
                        v-if="showExportMenu"
                        class="fixed inset-0 z-20"
                        @click="showExportMenu = false"
                    />

                    <Button
                        v-if="currentTab === 'restocks'"
                        size="sm"
                        variant="outline"
                        :disabled="generatingType === 'Restock Report'"
                        @click="generateReport('Restock Report')"
                    >
                        <FileSpreadsheet class="w-3.5 h-3.5" />
                        <span>{{ generatingType === 'Restock Report' ? 'Generating...' : 'Export CSV' }}</span>
                    </Button>

                    <Button
                        v-else-if="currentTab === 'losses'"
                        size="sm"
                        variant="outline"
                        :disabled="generatingType === 'Plant Losses Report'"
                        @click="generateReport('Plant Losses Report')"
                    >
                        <FileSpreadsheet class="w-3.5 h-3.5" />
                        <span>{{ generatingType === 'Plant Losses Report' ? 'Generating...' : 'Export CSV' }}</span>
                    </Button>

                    <template v-else>
                        <Button
                            size="sm"
                            variant="outline"
                            class="relative z-30"
                            @click="showExportMenu = !showExportMenu"
                        >
                            <FileSpreadsheet class="w-3.5 h-3.5" />
                            <span>Export CSV</span>
                            <ChevronDown :class="['w-3.5 h-3.5 transition-transform', showExportMenu ? 'rotate-180' : '']" />
                        </Button>

                        <div
                            v-if="showExportMenu"
                            class="absolute right-0 mt-1.5 w-56 rounded-box border border-primary/25 bg-base-100 shadow-xl p-1.5 z-30 space-y-1"
                        >
                            <template v-if="currentTab === 'sales'">
                                <button
                                    v-for="rt in reportTypes"
                                    :key="rt"
                                    type="button"
                                    :disabled="generatingType === rt"
                                    class="w-full flex items-center gap-2 px-3 py-2 rounded-lg text-left text-xs font-medium text-base-content hover:bg-primary/10 disabled:opacity-50 cursor-pointer"
                                    @click="runExportAndClose(rt)"
                                >
                                    <FileSpreadsheet class="w-3.5 h-3.5 text-primary shrink-0" />
                                    <span class="truncate">
                                        {{ generatingType === rt ? 'Generating...' : rt.replace(' Report', '') }}
                                    </span>
                                </button>
                            </template>

                            <template v-else>
                                <button
                                    type="button"
                                    :disabled="generatingType === 'Delivery Revenue Sheet'"
                                    class="w-full flex items-center gap-2 px-3 py-2 rounded-lg text-left text-xs font-medium text-base-content hover:bg-primary/10 disabled:opacity-50 cursor-pointer"
                                    @click="runExportAndClose('Delivery Revenue Sheet')"
                                >
                                    <FileSpreadsheet class="w-3.5 h-3.5 text-primary shrink-0" />
                                    <span class="truncate">
                                        {{ generatingType === 'Delivery Revenue Sheet' ? 'Generating...' : 'Delivery Revenue Sheet' }}
                                    </span>
                                </button>
                                <button
                                    type="button"
                                    :disabled="generatingType === 'Delivery Trips Report'"
                                    class="w-full flex items-center gap-2 px-3 py-2 rounded-lg text-left text-xs font-medium text-base-content hover:bg-primary/10 disabled:opacity-50 cursor-pointer"
                                    @click="runExportAndClose('Delivery Trips Report')"
                                >
                                    <FileSpreadsheet class="w-3.5 h-3.5 text-primary shrink-0" />
                                    <span class="truncate">
                                        {{ generatingType === 'Delivery Trips Report' ? 'Generating...' : 'Delivery Trips Report' }}
                                    </span>
                                </button>
                            </template>
                        </div>
                    </template>
                </div>
            </div>
        </template>

        <div class="rounded-box border border-primary/20 bg-base-100 p-2.5 sm:p-3.5 shadow-2xs">
            <form class="space-y-2 sm:space-y-0 sm:flex sm:flex-wrap sm:items-end gap-2" @submit.prevent="applyFilters()">
                <div class="grid grid-cols-2 gap-2 sm:flex sm:items-end sm:gap-2">
                    <label class="block min-w-0">
                        <span class="block text-[11px] font-semibold text-base-content/70 mb-0.5">From</span>
                        <Input v-model="dateFrom" type="date" class="input-sm w-full sm:w-36" />
                    </label>
                    <label class="block min-w-0">
                        <span class="block text-[11px] font-semibold text-base-content/70 mb-0.5">To</span>
                        <Input v-model="dateTo" type="date" class="input-sm w-full sm:w-36" />
                    </label>
                </div>

                <div class="flex items-end gap-2 sm:contents">
                    <label v-if="currentTab === 'sales'" class="block flex-1 min-w-0 sm:flex-none">
                        <span class="block text-[11px] font-semibold text-base-content/70 mb-0.5">Order Status</span>
                        <select v-model="status" class="select select-sm bg-base-100 border-primary/30 w-full sm:w-auto">
                            <option value="delivered">Delivered (Realized Sales)</option>
                            <option value="partially_delivered">Partially Delivered (Remaining)</option>
                            <option value="will_order">Will Order (Pipeline)</option>
                            <option value="waiting_delivery">Waiting Delivery (Pipeline)</option>
                            <option value="will_pickup">Will Pickup (Pipeline)</option>
                            <option value="cancelled">Cancelled</option>
                        </select>
                    </label>

                    <div class="flex items-center gap-1.5 shrink-0">
                        <Button type="submit" size="sm" variant="secondary">Apply</Button>
                        <Button
                            v-if="dateFrom || dateTo || status !== 'delivered' || restockMode !== 'all'"
                            type="button"
                            size="sm"
                            variant="ghost"
                            @click="resetFilters"
                        >
                            Reset
                        </Button>
                    </div>
                </div>
            </form>
        </div>

        <template v-if="currentTab === 'sales'">
        <CompactStatStrip :items="salesReportStats" />
        <div
            v-if="Number(summary.nursery_plant_losses || 0) > 0 || Number(summary.delivery_plant_losses || 0) > 0"
            class="rounded-box border border-base-300 bg-base-100 px-3.5 py-2 flex flex-wrap items-center justify-between gap-2 text-xs"
        >
            <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                <span v-if="Number(summary.delivery_plant_losses || 0) > 0" class="text-base-content/80">
                    Delivery Losses (deducted from profit): <strong class="text-warning">{{ formatCurrency(summary.delivery_plant_losses) }}</strong> ({{ summary.delivery_plant_loss_units }} unit(s))
                </span>
                <span v-if="Number(summary.nursery_plant_losses || 0) > 0" class="text-base-content/80">
                    Nursery Losses (tracked separately): <strong class="text-error">{{ formatCurrency(summary.nursery_plant_losses) }}</strong> ({{ summary.nursery_plant_loss_units }} unit(s))
                </span>
            </div>
            <button
                type="button"
                class="link link-primary font-semibold"
                @click="currentTab = 'losses'; applyFilters()"
            >
                View Plant Losses
            </button>
        </div>

        <Card>
            <template #header>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 class="text-sm font-semibold text-base-content">
                            {{ currentTrendMeta.label }} Sales Trend Report
                        </h2>
                        <p class="text-xs text-base-content/65">{{ currentTrendMeta.subtitle }}</p>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <div class="join">
                            <button
                                v-for="opt in trendOptions"
                                :key="opt.key"
                                type="button"
                                :class="[
                                    'btn btn-xs join-item',
                                    activeTrendPeriod === opt.key ? 'btn-primary' : 'btn-ghost bg-base-200',
                                ]"
                                @click="activeTrendPeriod = opt.key"
                            >
                                {{ opt.label }}
                            </button>
                        </div>

                        <Button
                            size="xs"
                            variant="outline"
                            :disabled="generatingType === `trend-${activeTrendPeriod}`"
                            @click="generateReport('Sales Trend Report', activeTrendPeriod)"
                        >
                            <FileSpreadsheet class="w-3.5 h-3.5" />
                            {{ generatingType === `trend-${activeTrendPeriod}` ? 'Exporting...' : `Export ${currentTrendMeta.label} CSV` }}
                        </Button>
                    </div>
                </div>
            </template>

            <SalesTrendChart
                :data="normalizedTrendData"
                :period-label="currentTrendMeta.singular"
                :undated-count="undatedOrdersCount"
            />

            <div v-if="sortedTrendRows.length > 0" class="mt-4 pt-3 border-t border-primary/15 space-y-2.5">
                <button
                    type="button"
                    class="w-full flex items-center justify-between gap-2 text-xs font-semibold text-base-content/80 hover:text-primary cursor-pointer py-1 transition-colors"
                    @click="toggleSection('trendTable')"
                >
                    <span>
                        Period Breakdown Table (showing {{ visibleTrendRows.length }} of {{ sortedTrendRows.length }})
                    </span>
                    <span class="inline-flex items-center gap-2 text-base-content/65">
                        <span>Total: <strong class="text-primary">{{ formatCurrency(trendTotals.revenue) }}</strong></span>
                        <ChevronDown
                            v-if="sortedTrendRows.length > PREVIEW_LIMIT"
                            :class="[
                                'w-4 h-4 transition-transform duration-200',
                                expanded.trendTable ? 'rotate-180 text-primary' : '',
                            ]"
                        />
                    </span>
                </button>

                <div class="overflow-x-auto">
                    <table class="table table-zebra table-xs">
                    <thead>
                        <tr class="text-[11px] uppercase text-base-content/70">
                            <SortableHeader
                                :label="currentTrendMeta.singular"
                                column="key"
                                :active-sort="trendSort.col"
                                :direction="trendSort.dir"
                                @sort="toggleTrendSort"
                            />
                            <SortableHeader
                                label="Orders"
                                column="order_count"
                                align="right"
                                :active-sort="trendSort.col"
                                :direction="trendSort.dir"
                                @sort="toggleTrendSort"
                            />
                            <SortableHeader
                                label="Units Sold"
                                column="units_sold"
                                align="right"
                                :active-sort="trendSort.col"
                                :direction="trendSort.dir"
                                @sort="toggleTrendSort"
                            />
                            <SortableHeader
                                label="Net Revenue"
                                column="revenue"
                                align="right"
                                :active-sort="trendSort.col"
                                :direction="trendSort.dir"
                                @sort="toggleTrendSort"
                            />
                            <SortableHeader
                                label="Expenses"
                                column="expenses"
                                align="right"
                                :active-sort="trendSort.col"
                                :direction="trendSort.dir"
                                @sort="toggleTrendSort"
                            />
                            <SortableHeader
                                label="Net Profit"
                                column="profit"
                                align="right"
                                :active-sort="trendSort.col"
                                :direction="trendSort.dir"
                                @sort="toggleTrendSort"
                            />
                            <SortableHeader
                                label="Margin"
                                column="margin_pct"
                                align="right"
                                :active-sort="trendSort.col"
                                :direction="trendSort.dir"
                                @sort="toggleTrendSort"
                            />
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in visibleTrendRows" :key="row.key">
                            <td class="font-semibold text-base-content">{{ row.label }}</td>
                            <td class="text-right">{{ row.order_count }}</td>
                            <td class="text-right">{{ row.units_sold }}</td>
                            <td class="text-right font-medium">{{ formatCurrency(row.revenue) }}</td>
                            <td
                                :class="[
                                    'text-right font-medium',
                                    row.expenses > 0 ? 'text-error' : 'text-base-content/50',
                                ]"
                            >
                                {{ formatCurrency(row.expenses) }}
                            </td>
                            <td
                                :class="[
                                    'text-right font-semibold',
                                    row.profit >= 0 ? 'text-primary' : 'text-error',
                                ]"
                            >
                                {{ formatCurrency(row.profit) }}
                            </td>
                            <td class="text-right text-base-content/75">{{ row.margin_pct }}%</td>
                        </tr>
                    </tbody>
                    <tfoot>
                        <tr class="font-bold border-t border-primary/20 text-base-content">
                            <td>Total ({{ sortedTrendRows.length }} {{ currentTrendMeta.singular.toLowerCase() }}(s))</td>
                            <td class="text-right">{{ trendTotals.orders }}</td>
                            <td class="text-right">{{ trendTotals.units }}</td>
                            <td class="text-right">{{ formatCurrency(trendTotals.revenue) }}</td>
                            <td class="text-right text-error">{{ formatCurrency(trendTotals.expenses) }}</td>
                            <td class="text-right text-primary">{{ formatCurrency(trendTotals.profit) }}</td>
                            <td class="text-right">{{ trendTotals.margin }}%</td>
                        </tr>
                    </tfoot>
                </table>
                </div>
                <div v-if="sortedTrendRows.length > PREVIEW_LIMIT" class="flex justify-center pt-1">
                    <button
                        type="button"
                        class="btn btn-xs btn-ghost text-primary"
                        @click="toggleSection('trendTable')"
                    >
                        {{ expanded.trendTable ? 'Show top 3' : `Show all ${sortedTrendRows.length} rows` }}
                    </button>
                </div>
            </div>
        </Card>

        <Card>
            <template #header>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-sm font-semibold text-base-content">
                        {{ currentBarMeta.label }} Revenue, Expenses &amp; Profit
                    </h2>
                    <div class="join">
                        <button
                            v-for="opt in trendOptions"
                            :key="opt.key"
                            type="button"
                            :class="[
                                'btn btn-xs join-item',
                                barPeriod === opt.key ? 'btn-primary' : 'btn-ghost bg-base-200',
                            ]"
                            @click="barPeriod = opt.key"
                        >
                            {{ opt.label }}
                        </button>
                    </div>
                </div>
            </template>
            <RevenueChart
                :data="activeBarTrend"
                :period-label="currentBarMeta.singular"
                :undated-count="undatedOrdersCount"
            />
        </Card>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 items-start">
            <Card>
                <template #header>
                    <button
                        type="button"
                        class="w-full flex items-center justify-between gap-2 text-left cursor-pointer"
                        @click="toggleSection('classification')"
                    >
                        <h2 class="text-sm font-semibold text-base-content">Revenue &amp; Margin by Classification</h2>
                        <span class="inline-flex items-center gap-2">
                            <Badge variant="outline">{{ visibleClassifications.length }} / {{ byClassification.length }}</Badge>
                            <ChevronDown
                                v-if="byClassification.length > PREVIEW_LIMIT"
                                :class="['w-4 h-4 text-base-content/60 transition-transform duration-200', expanded.classification ? 'rotate-180 text-primary' : '']"
                            />
                        </span>
                    </button>
                </template>
                <div v-if="byClassification.length === 0" class="text-sm text-base-content/65">
                    No classification sales match this filter.
                </div>
                <div v-else class="space-y-3 text-sm">
                    <div
                        v-for="row in visibleClassifications"
                        :key="row.classification"
                        class="space-y-1 border-b border-primary/10 pb-2.5 last:border-0 last:pb-0"
                    >
                        <div class="flex items-center justify-between">
                            <div>
                                <span class="font-semibold text-base-content">{{ row.classification }}</span>
                                <span class="ml-2 text-xs text-base-content/65">
                                    {{ row.units_sold }} units · {{ row.margin_pct }}% margin
                                </span>
                            </div>
                            <span class="font-semibold text-base-content">{{ formatCurrency(row.revenue) }}</span>
                        </div>
                        <div class="flex items-center gap-2">
                            <progress class="progress progress-primary h-1.5 flex-1" :value="row.revenue_share_pct" max="100" />
                            <span class="text-[11px] text-base-content/65 w-11 text-right">{{ row.revenue_share_pct }}%</span>
                        </div>
                    </div>
                    <div v-if="byClassification.length > PREVIEW_LIMIT" class="flex justify-center pt-1">
                        <button type="button" class="btn btn-xs btn-ghost text-primary" @click="toggleSection('classification')">
                            {{ expanded.classification ? 'Show top 3' : `Show all ${byClassification.length} categories` }}
                        </button>
                    </div>
                </div>
            </Card>

            <Card>
                <template #header>
                    <button
                        type="button"
                        class="w-full flex items-center justify-between gap-2 text-left cursor-pointer"
                        @click="toggleSection('priceTier')"
                    >
                        <h2 class="text-sm font-semibold text-base-content">Revenue by Price Tier</h2>
                        <span class="inline-flex items-center gap-2">
                            <Badge variant="outline">{{ visiblePriceTiers.length }} / {{ byPriceTier.length }}</Badge>
                            <ChevronDown
                                v-if="byPriceTier.length > PREVIEW_LIMIT"
                                :class="['w-4 h-4 text-base-content/60 transition-transform duration-200', expanded.priceTier ? 'rotate-180 text-primary' : '']"
                            />
                        </span>
                    </button>
                </template>
                <div class="space-y-3 text-sm">
                    <div
                        v-for="tier in visiblePriceTiers"
                        :key="tier.price_type"
                        class="rounded-box border border-primary/15 bg-base-200/70 px-3.5 py-2.5 space-y-1.5"
                    >
                        <div class="flex items-center justify-between">
                            <div class="flex items-center gap-2">
                                <Badge variant="outline">{{ PRICE_TYPE_LABELS[tier.price_type] ?? tier.price_type }}</Badge>
                                <span class="text-xs text-base-content/70">{{ tier.order_count }} orders</span>
                            </div>
                            <span class="font-semibold text-base-content">{{ formatCurrency(tier.revenue) }}</span>
                        </div>
                        <div class="flex items-center gap-2">
                            <progress class="progress progress-secondary h-1.5 flex-1" :value="tier.revenue_share_pct" max="100" />
                            <span class="text-[11px] text-base-content/65 w-11 text-right">{{ tier.revenue_share_pct }}%</span>
                        </div>
                    </div>
                    <div v-if="byPriceTier.length > PREVIEW_LIMIT" class="flex justify-center pt-1">
                        <button type="button" class="btn btn-xs btn-ghost text-primary" @click="toggleSection('priceTier')">
                            {{ expanded.priceTier ? 'Show top 3' : `Show all ${byPriceTier.length} tiers` }}
                        </button>
                    </div>
                </div>
            </Card>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 items-start">
            <Card>
                <template #header>
                    <button
                        type="button"
                        class="w-full flex items-center justify-between gap-2 text-left cursor-pointer"
                        @click="toggleSection('topPlants')"
                    >
                        <span class="inline-flex items-center gap-2 text-sm font-semibold text-base-content">
                            <Sprout class="w-4 h-4 text-primary shrink-0" />
                            Top 10 Plants by Revenue
                        </span>
                        <span class="inline-flex items-center gap-2">
                            <Badge variant="outline">{{ visibleTopPlants.length }} / {{ sortedTopPlants.length }}</Badge>
                            <ChevronDown
                                v-if="sortedTopPlants.length > PREVIEW_LIMIT"
                                :class="['w-4 h-4 text-base-content/60 transition-transform duration-200', expanded.topPlants ? 'rotate-180 text-primary' : '']"
                            />
                        </span>
                    </button>
                </template>
                <div class="overflow-x-auto">
                    <table class="table table-zebra table-xs">
                        <thead>
                            <tr class="text-[11px] uppercase text-base-content/70">
                                <SortableHeader label="Plant" column="name" :active-sort="plantSort.col" :direction="plantSort.dir" @sort="togglePlantSort" />
                                <SortableHeader label="Units" column="units_sold" align="right" :active-sort="plantSort.col" :direction="plantSort.dir" @sort="togglePlantSort" />
                                <SortableHeader label="Revenue" column="revenue" align="right" :active-sort="plantSort.col" :direction="plantSort.dir" @sort="togglePlantSort" />
                                <SortableHeader label="Profit / Margin" column="profit" align="right" :active-sort="plantSort.col" :direction="plantSort.dir" @sort="togglePlantSort" />
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="visibleTopPlants.length === 0">
                                <td colspan="4" class="py-4 text-center text-base-content/60">No plant sales match this filter.</td>
                            </tr>
                            <tr v-for="p in visibleTopPlants" :key="p.id">
                                <td>
                                    <div class="font-semibold text-base-content">{{ p.name }}</div>
                                    <div class="text-[11px] text-base-content/60">{{ p.classification }}</div>
                                </td>
                                <td class="text-right">{{ p.units_sold }}</td>
                                <td class="text-right font-medium">{{ formatCurrency(p.revenue) }}</td>
                                <td class="text-right">
                                    <span class="font-semibold text-primary">{{ formatCurrency(p.profit) }}</span>
                                    <span class="block text-[11px] text-base-content/60">{{ p.margin_pct }}%</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div v-if="sortedTopPlants.length > PREVIEW_LIMIT" class="mt-2 flex justify-center">
                    <button type="button" class="btn btn-xs btn-ghost text-primary" @click="toggleSection('topPlants')">
                        {{ expanded.topPlants ? 'Show top 3' : `Show all ${sortedTopPlants.length} plants` }}
                    </button>
                </div>
            </Card>

            <Card>
                <template #header>
                    <button
                        type="button"
                        class="w-full flex items-center justify-between gap-2 text-left cursor-pointer"
                        @click="toggleSection('topCustomers')"
                    >
                        <span class="inline-flex items-center gap-2 text-sm font-semibold text-base-content">
                            <Users class="w-4 h-4 text-primary shrink-0" />
                            Top 10 Customers
                        </span>
                        <span class="inline-flex items-center gap-2">
                            <Badge variant="outline">{{ visibleTopCustomers.length }} / {{ sortedTopCustomers.length }}</Badge>
                            <ChevronDown
                                v-if="sortedTopCustomers.length > PREVIEW_LIMIT"
                                :class="['w-4 h-4 text-base-content/60 transition-transform duration-200', expanded.topCustomers ? 'rotate-180 text-primary' : '']"
                            />
                        </span>
                    </button>
                </template>
                <div class="overflow-x-auto">
                    <table class="table table-zebra table-xs">
                        <thead>
                            <tr class="text-[11px] uppercase text-base-content/70">
                                <SortableHeader label="Customer" column="full_name" :active-sort="customerSort.col" :direction="customerSort.dir" @sort="toggleCustomerSort" />
                                <SortableHeader label="Orders" column="order_count" align="right" :active-sort="customerSort.col" :direction="customerSort.dir" @sort="toggleCustomerSort" />
                                <SortableHeader label="Total Spend" column="total_spent" align="right" :active-sort="customerSort.col" :direction="customerSort.dir" @sort="toggleCustomerSort" />
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="visibleTopCustomers.length === 0">
                                <td colspan="3" class="py-4 text-center text-base-content/60">No customer orders match this filter.</td>
                            </tr>
                            <tr v-for="c in visibleTopCustomers" :key="c.id">
                                <td>
                                    <div class="font-semibold text-base-content">{{ c.full_name }}</div>
                                    <div v-if="c.contact_no" class="text-[11px] text-base-content/60">{{ c.contact_no }}</div>
                                </td>
                                <td class="text-right">{{ c.order_count }}</td>
                                <td class="text-right font-semibold text-primary">{{ formatCurrency(c.total_spent) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div v-if="sortedTopCustomers.length > PREVIEW_LIMIT" class="mt-2 flex justify-center">
                    <button type="button" class="btn btn-xs btn-ghost text-primary" @click="toggleSection('topCustomers')">
                        {{ expanded.topCustomers ? 'Show top 3' : `Show all ${sortedTopCustomers.length} customers` }}
                    </button>
                </div>
            </Card>
        </div>
        </template>

        <RestockAnalyticsTab
            v-else-if="currentTab === 'restocks'"
            :analytics="restockAnalytics"
            :restock-mode="restockMode"
            :generating-type="generatingType"
            @change-mode="changeRestockMode"
            @export-restocks="generateReport('Restock Report')"
        />

        <DeliveryAnalyticsTab
            v-else-if="currentTab === 'deliveries'"
            :analytics="deliveryAnalytics"
            :generating-type="generatingType"
            @export-deliveries="generateReport('Delivery Trips Report')"
            @export-revenue-sheet="generateReport('Delivery Revenue Sheet')"
        />

        <PlantLossAnalyticsTab
            v-else
            :analytics="plantLossAnalytics"
        />

        <Card>
            <template #header>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <button
                        type="button"
                        class="flex-1 text-left flex items-center justify-between gap-2 cursor-pointer"
                        @click="toggleSection('exports')"
                    >
                        <div>
                            <h2 class="text-sm font-semibold text-base-content">Recent Export History</h2>
                            <p class="text-xs text-base-content/65">
                                Showing {{ visibleExports.length }} of {{ exportHistory.length }} loaded ({{ exportHistoryTotal }} total)
                            </p>
                        </div>
                        <ChevronDown
                            v-if="sortedExportHistory.length > PREVIEW_LIMIT"
                            :class="['w-4 h-4 text-base-content/60 transition-transform duration-200', expanded.exports ? 'rotate-180 text-primary' : '']"
                        />
                    </button>
                    <Button
                        v-if="exportHistoryTotal > 5"
                        size="xs"
                        variant="ghost"
                        @click.stop="toggleExportLimit"
                    >
                        {{ exportLimit > 5 ? 'Show Latest 5' : 'Show Latest 20' }}
                    </Button>
                </div>
            </template>
            <div class="overflow-x-auto">
                <table class="table table-zebra table-sm">
                    <thead>
                        <tr class="text-xs uppercase tracking-wider text-base-content/70">
                            <SortableHeader label="File Name" column="file_name" :active-sort="exportSort.col" :direction="exportSort.dir" @sort="toggleExportSort" />
                            <SortableHeader label="Report Type" column="report_type" :active-sort="exportSort.col" :direction="exportSort.dir" @sort="toggleExportSort" />
                            <SortableHeader label="Exported By" column="exported_by" :active-sort="exportSort.col" :direction="exportSort.dir" @sort="toggleExportSort" />
                            <SortableHeader label="Date" column="exported_at" :active-sort="exportSort.col" :direction="exportSort.dir" @sort="toggleExportSort" />
                            <SortableHeader label="Size" column="file_bytes" align="right" :active-sort="exportSort.col" :direction="exportSort.dir" @sort="toggleExportSort" />
                            <th class="text-right">Download</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="visibleExports.length === 0">
                            <td colspan="6" class="py-6 text-center text-xs text-base-content/60">No exports generated yet.</td>
                        </tr>
                        <tr v-for="exp in visibleExports" :key="exp.id">
                            <td class="font-semibold text-base-content">{{ exp.file_name }}</td>
                            <td>
                                <Badge variant="outline">{{ exp.report_type }}</Badge>
                            </td>
                            <td class="text-xs text-base-content/75">{{ exp.exported_by }}</td>
                            <td class="text-xs text-base-content/75 whitespace-nowrap">{{ exp.exported_at }}</td>
                            <td class="text-right text-xs text-base-content/75">{{ formatBytes(exp.file_bytes) }}</td>
                            <td class="text-right">
                                <a :href="`/reports/exports/${exp.id}/download`" class="btn btn-xs btn-outline btn-primary">
                                    <Download class="w-3.5 h-3.5" />
                                    Download
                                </a>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div v-if="sortedExportHistory.length > PREVIEW_LIMIT" class="mt-2 flex justify-center">
                <button type="button" class="btn btn-xs btn-ghost text-primary" @click="toggleSection('exports')">
                    {{ expanded.exports ? 'Show top 3' : `Show all ${sortedExportHistory.length} exports` }}
                </button>
            </div>
        </Card>
    </AppLayout>
</template>
