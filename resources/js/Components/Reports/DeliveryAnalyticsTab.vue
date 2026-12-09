<script setup>
import { computed, ref } from 'vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import SortableHeader from '@/Components/ui/SortableHeader.vue';
import ActivityTrendChart from '@/Components/Reports/ActivityTrendChart.vue';
import { formatMonthLabel, formatShortDay } from '@/lib/trendSeries';
import {
    CheckCircle2,
    ChevronDown,
    FileSpreadsheet,
    MapPin,
    Package,
    Store,
    Truck,
    TrendingUp,
} from 'lucide-vue-next';

const props = defineProps({
    analytics: { type: Object, required: true },
    generatingType: { type: String, default: null },
});

const emit = defineEmits(['export-deliveries', 'export-revenue-sheet']);

const periodOptions = [
    { key: 'daily', label: 'Daily', singular: 'Day', subtitle: 'Day-by-day delivery trip revenue & profit' },
    { key: 'weekly', label: 'Weekly', singular: 'Week', subtitle: 'ISO Monday–Sunday weekly delivery rollup' },
    { key: 'monthly', label: 'Monthly', singular: 'Month', subtitle: 'Month-by-month delivery volume & profit' },
    { key: 'yearly', label: 'Yearly', singular: 'Year', subtitle: 'Year-over-year delivery comparison' },
];

const activePeriod = ref('daily');
const currentMeta = computed(() => periodOptions.find((o) => o.key === activePeriod.value) ?? periodOptions[0]);

const normalizedTrend = computed(() => {
    const trends = props.analytics?.trends ?? {};
    const list = trends[activePeriod.value] ?? [];

    return list.map((row) => {
        if (activePeriod.value === 'weekly') {
            return {
                key: row.week_start ?? row.week,
                label: `${row.week} (${row.label})`,
                shortLabel: row.short_label,
                subtitle: `${row.trip_count} trip(s) · ${row.order_count} order(s)`,
                ...row,
                primaryValue: Number(row.revenue || 0),
                secondaryValue: Number(row.profit || 0),
            };
        }
        if (activePeriod.value === 'monthly') {
            return {
                key: row.month,
                label: formatMonthLabel(row.month),
                shortLabel: formatMonthLabel(row.month),
                subtitle: `${row.trip_count} trip(s) · ${row.order_count} order(s)`,
                ...row,
                primaryValue: Number(row.revenue || 0),
                secondaryValue: Number(row.profit || 0),
            };
        }
        if (activePeriod.value === 'yearly') {
            return {
                key: row.year,
                label: row.year,
                shortLabel: row.year,
                subtitle: `${row.trip_count} trip(s) · ${row.order_count} order(s)`,
                ...row,
                primaryValue: Number(row.revenue || 0),
                secondaryValue: Number(row.profit || 0),
            };
        }
        return {
            key: row.date,
            label: row.date,
            shortLabel: formatShortDay(row.date),
            subtitle: `${row.trip_count} trip(s) · ${row.order_count} order(s)`,
            ...row,
            primaryValue: Number(row.revenue || 0),
            secondaryValue: Number(row.profit || 0),
        };
    });
});

const PREVIEW_LIMIT = 3;
const expanded = ref({
    trend: false,
    areas: false,
    trips: false,
    sources: false,
    plantSheet: false,
});

const trendSort = ref({ col: 'key', dir: 'desc' });
const toggleTrendSort = (col) => {
    if (trendSort.value.col === col) {
        trendSort.value.dir = trendSort.value.dir === 'asc' ? 'desc' : 'asc';
    } else {
        trendSort.value = { col, dir: 'desc' };
    }
};

const sortedTrend = computed(() => {
    const col = trendSort.value.col;
    const mult = trendSort.value.dir === 'asc' ? 1 : -1;
    return [...normalizedTrend.value].sort((a, b) => {
        if (typeof a[col] === 'number' && typeof b[col] === 'number') {
            return (a[col] - b[col]) * mult;
        }
        return String(a[col] ?? '').localeCompare(String(b[col] ?? ''), undefined, { numeric: true }) * mult;
    });
});

const visibleTrend = computed(() => (expanded.value.trend ? sortedTrend.value : sortedTrend.value.slice(0, PREVIEW_LIMIT)));

const areas = computed(() => props.analytics?.byArea ?? []);
const visibleAreas = computed(() => (expanded.value.areas ? areas.value : areas.value.slice(0, PREVIEW_LIMIT)));

const recentTrips = computed(() => props.analytics?.recentTrips ?? []);
const visibleTrips = computed(() => (expanded.value.trips ? recentTrips.value : recentTrips.value.slice(0, PREVIEW_LIMIT)));

const bySource = computed(() => props.analytics?.bySource ?? []);
const visibleSources = computed(() => (expanded.value.sources ? bySource.value : bySource.value.slice(0, PREVIEW_LIMIT)));

const selectedSourceFilter = ref('all');
const plantRevenueBySource = computed(() => props.analytics?.plantRevenueBySource ?? []);
const filteredPlantSourceRows = computed(() => {
    if (selectedSourceFilter.value === 'all') {
        return plantRevenueBySource.value;
    }
    return plantRevenueBySource.value.filter((row) => row.source_key === selectedSourceFilter.value);
});
const PLANT_SHEET_PREVIEW = 10;
const visiblePlantSourceRows = computed(() =>
    expanded.value.plantSheet ? filteredPlantSourceRows.value : filteredPlantSourceRows.value.slice(0, PLANT_SHEET_PREVIEW),
);
const filteredPlantSheetTotals = computed(() => {
    const rows = filteredPlantSourceRows.value;
    const qty = rows.reduce((acc, r) => acc + Number(r.qty || 0), 0);
    const revenue = rows.reduce((acc, r) => acc + Number(r.revenue || 0), 0);
    const total_cost = rows.reduce((acc, r) => acc + Number(r.total_cost || 0), 0);
    const sub_profit = revenue - total_cost;
    return {
        qty,
        revenue,
        total_cost,
        sub_profit,
        margin_pct: revenue > 0 ? Number(((sub_profit / revenue) * 100).toFixed(1)) : 0,
    };
});

const summary = computed(() => props.analytics?.summary ?? {});

const formatCurrency = (val) =>
    new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(val || 0));
</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="text-xs text-base-content/75">
                Bulk delivery scheduling performance, regional Bicol coverage, and supplier sourcing share
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    :disabled="generatingType === 'Delivery Revenue Sheet'"
                    @click="emit('export-revenue-sheet')"
                >
                    <FileSpreadsheet class="w-4 h-4" />
                    {{ generatingType === 'Delivery Revenue Sheet' ? 'Generating...' : 'Export Revenue Sheet' }}
                </Button>
                <Button
                    size="sm"
                    variant="outline"
                    :disabled="generatingType === 'Delivery Trips Report'"
                    @click="emit('export-deliveries')"
                >
                    <FileSpreadsheet class="w-4 h-4" />
                    {{ generatingType === 'Delivery Trips Report' ? 'Generating...' : 'Export Delivery Trips' }}
                </Button>
            </div>
        </div>

        <div class="stats stats-vertical md:stats-horizontal shadow-sm border border-primary/20 bg-base-100 w-full">
            <div class="stat">
                <div class="stat-figure text-primary">
                    <Truck class="w-6 h-6" />
                </div>
                <div class="stat-title text-base-content/70">Delivery Trips</div>
                <div class="stat-value text-2xl">{{ summary.total_trips ?? 0 }}</div>
                <div class="stat-desc text-base-content/65">
                    {{ summary.completed_trips ?? 0 }} Completed · {{ summary.scheduled_trips ?? 0 }} Scheduled
                </div>
            </div>

            <div class="stat">
                <div class="stat-figure text-secondary">
                    <CheckCircle2 class="w-6 h-6" />
                </div>
                <div class="stat-title text-base-content/70">Avg Orders / Trip</div>
                <div class="stat-value text-2xl">{{ summary.avg_orders_per_trip ?? 0 }}</div>
                <div class="stat-desc text-base-content/65">
                    {{ summary.total_orders ?? 0 }} orders · {{ summary.avg_plants_per_trip ?? 0 }} plants/trip
                </div>
            </div>

            <div class="stat">
                <div class="stat-figure text-primary">
                    <TrendingUp class="w-6 h-6" />
                </div>
                <div class="stat-title text-base-content/70">Delivery Revenue</div>
                <div class="stat-value text-2xl text-primary">{{ formatCurrency(summary.total_revenue) }}</div>
                <div class="stat-desc text-base-content/65">
                    Net Profit {{ formatCurrency(summary.total_profit) }}
                    <template v-if="summary.total_delivery_costs > 0">
                        · Driver/Exp -{{ formatCurrency(summary.total_delivery_costs) }}
                    </template>
                </div>
            </div>

            <div class="stat">
                <div class="stat-figure text-warning">
                    <Store class="w-6 h-6" />
                </div>
                <div class="stat-title text-base-content/70">Supplier Sourcing Split</div>
                <div class="stat-value text-2xl">{{ summary.sourced_pct ?? 0 }}%</div>
                <div class="stat-desc text-base-content/65">
                    {{ summary.own_stock_plants ?? 0 }} Own · {{ summary.sourced_plants ?? 0 }} Supplier ({{ formatCurrency(summary.total_sourcing_spend) }})
                </div>
            </div>
        </div>

        <Card>
            <template #header>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 class="text-sm font-semibold text-base-content">{{ currentMeta.label }} Delivery Revenue &amp; Profit</h2>
                        <p class="text-xs text-base-content/65">{{ currentMeta.subtitle }}</p>
                    </div>

                    <div class="join">
                        <button
                            v-for="opt in periodOptions"
                            :key="opt.key"
                            type="button"
                            :class="['btn btn-xs join-item', activePeriod === opt.key ? 'btn-primary' : 'btn-ghost bg-base-200']"
                            @click="activePeriod = opt.key"
                        >
                            {{ opt.label }}
                        </button>
                    </div>
                </div>
            </template>

            <div class="space-y-4">
                <ActivityTrendChart
                    :data="normalizedTrend"
                    primary-label="Revenue"
                    secondary-label="Net Profit"
                    primary-format="currency"
                    secondary-format="currency"
                    :period-label="currentMeta.singular"
                    empty-text="No delivery trips match the selected date filter."
                />

                <div v-if="sortedTrend.length > 0" class="overflow-x-auto border-t border-primary/15 pt-4">
                    <table class="table table-zebra table-xs">
                        <thead>
                            <tr class="text-[11px] uppercase tracking-wider text-base-content/70">
                                <SortableHeader :label="currentMeta.singular" column="key" :active-sort="trendSort.col" :direction="trendSort.dir" @sort="toggleTrendSort" />
                                <SortableHeader label="Trips" column="trip_count" align="right" :active-sort="trendSort.col" :direction="trendSort.dir" @sort="toggleTrendSort" />
                                <SortableHeader label="Orders" column="order_count" align="right" :active-sort="trendSort.col" :direction="trendSort.dir" @sort="toggleTrendSort" />
                                <SortableHeader label="Plants" column="plants_count" align="right" :active-sort="trendSort.col" :direction="trendSort.dir" @sort="toggleTrendSort" />
                                <SortableHeader label="Revenue" column="revenue" align="right" :active-sort="trendSort.col" :direction="trendSort.dir" @sort="toggleTrendSort" />
                                <SortableHeader label="Profit" column="profit" align="right" :active-sort="trendSort.col" :direction="trendSort.dir" @sort="toggleTrendSort" />
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in visibleTrend" :key="row.key">
                                <td class="font-semibold text-base-content">{{ row.label }}</td>
                                <td class="text-right">{{ row.trip_count }}</td>
                                <td class="text-right">{{ row.order_count }}</td>
                                <td class="text-right">{{ row.plants_count }}</td>
                                <td class="text-right font-medium">{{ formatCurrency(row.revenue) }}</td>
                                <td class="text-right font-semibold text-primary">{{ formatCurrency(row.profit) }}</td>
                            </tr>
                        </tbody>
                    </table>

                    <div v-if="sortedTrend.length > PREVIEW_LIMIT" class="flex justify-center pt-2">
                        <button type="button" class="btn btn-xs btn-ghost text-primary" @click="expanded.trend = !expanded.trend">
                            {{ expanded.trend ? 'Show top 3' : `Show all ${sortedTrend.length} rows` }}
                        </button>
                    </div>
                </div>
            </div>
        </Card>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 items-start">
            <Card>
                <template #header>
                    <button
                        type="button"
                        class="w-full flex items-center justify-between gap-2 text-left cursor-pointer"
                        @click="expanded.areas = !expanded.areas"
                    >
                        <span class="inline-flex items-center gap-2 text-sm font-semibold text-base-content">
                            <MapPin class="w-4 h-4 text-primary shrink-0" />
                            Bicol Area Performance
                        </span>
                        <span class="inline-flex items-center gap-2">
                            <Badge variant="outline">{{ visibleAreas.length }} / {{ areas.length }}</Badge>
                            <ChevronDown
                                v-if="areas.length > PREVIEW_LIMIT"
                                :class="['w-4 h-4 text-base-content/60 transition-transform duration-200', expanded.areas ? 'rotate-180 text-primary' : '']"
                            />
                        </span>
                    </button>
                </template>

                <div v-if="areas.length === 0" class="py-6 text-center text-xs text-base-content/60">
                    No delivery trips recorded for any Bicol area in this period.
                </div>
                <div v-else class="space-y-3 text-xs">
                    <div
                        v-for="row in visibleAreas"
                        :key="row.area"
                        class="rounded-box border border-base-300 bg-base-200/70 p-3 space-y-2"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <div>
                                <div class="font-semibold text-sm text-base-content">{{ row.area }}</div>
                                <div class="text-[11px] text-base-content/70">
                                    {{ row.trip_count }} trip(s) ({{ row.completed_trips }} done) · {{ row.order_count }} order(s) · {{ row.plants_count }} plants
                                </div>
                            </div>
                            <div class="text-right whitespace-nowrap">
                                <div class="font-bold text-base-content">{{ formatCurrency(row.revenue) }}</div>
                                <div class="text-[11px] font-semibold text-primary">Profit {{ formatCurrency(row.profit) }} ({{ row.revenue_share_pct }}%)</div>
                            </div>
                        </div>
                        <progress class="progress progress-primary h-1.5 w-full" :value="row.revenue_share_pct" max="100" />
                    </div>

                    <div v-if="areas.length > PREVIEW_LIMIT" class="flex justify-center pt-1">
                        <button type="button" class="btn btn-xs btn-ghost text-primary" @click="expanded.areas = !expanded.areas">
                            {{ expanded.areas ? 'Show top 3' : `Show all ${areas.length} areas` }}
                        </button>
                    </div>
                </div>
            </Card>

            <Card>
                <template #header>
                    <button
                        type="button"
                        class="w-full flex items-center justify-between gap-2 text-left cursor-pointer"
                        @click="expanded.trips = !expanded.trips"
                    >
                        <span class="inline-flex items-center gap-2 text-sm font-semibold text-base-content">
                            <Package class="w-4 h-4 text-primary shrink-0" />
                            Own Stock vs. Supplier Sourcing
                        </span>
                        <span class="inline-flex items-center gap-2">
                            <Badge variant="outline">{{ visibleTrips.length }} / {{ recentTrips.length }}</Badge>
                            <ChevronDown
                                v-if="recentTrips.length > PREVIEW_LIMIT"
                                :class="['w-4 h-4 text-base-content/60 transition-transform duration-200', expanded.trips ? 'rotate-180 text-primary' : '']"
                            />
                        </span>
                    </button>
                </template>

                <div class="space-y-4">
                    <div class="rounded-box border border-base-300 bg-base-200 p-3 space-y-2 text-xs">
                        <div class="flex items-center justify-between font-semibold">
                            <span>Own Nursery Stock ({{ summary.own_stock_plants ?? 0 }} plants · {{ summary.own_stock_pct ?? 0 }}%)</span>
                            <span class="text-warning">Supplier Sourced ({{ summary.sourced_plants ?? 0 }} plants · {{ summary.sourced_pct ?? 0 }}%)</span>
                        </div>
                        <div class="w-full h-3 rounded-full overflow-hidden bg-base-300 flex">
                            <div
                                class="bg-primary h-full transition-all"
                                :style="{ width: `${summary.own_stock_pct ?? 0}%` }"
                            />
                            <div
                                class="bg-warning h-full transition-all"
                                :style="{ width: `${summary.sourced_pct ?? 0}%` }"
                            />
                        </div>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="table table-zebra table-xs">
                            <thead>
                                <tr class="text-[11px] uppercase text-base-content/70">
                                    <th>Trip &amp; Area</th>
                                    <th>Status</th>
                                    <th class="text-right">Own / Supplier</th>
                                    <th class="text-right">Revenue / Profit</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-if="visibleTrips.length === 0">
                                    <td colspan="4" class="py-6 text-center text-xs text-base-content/60">No delivery trips match this filter.</td>
                                </tr>
                                <tr v-for="t in visibleTrips" :key="t.id">
                                    <td>
                                        <div class="font-semibold text-base-content">#{{ t.id }} · {{ t.area }}</div>
                                        <div class="text-[11px] text-base-content/65">
                                            {{ t.delivery_date }} · {{ t.orders_count }} order(s)
                                            <template v-if="t.driver_fee > 0"> · Driver {{ formatCurrency(t.driver_fee) }}</template>
                                            <template v-if="t.other_expenses > 0"> + Exp {{ formatCurrency(t.other_expenses) }}</template>
                                        </div>
                                    </td>
                                    <td>
                                        <Badge :variant="t.status === 'completed' ? 'success' : 'warning'">
                                            {{ t.status }}
                                        </Badge>
                                    </td>
                                    <td class="text-right text-xs">
                                        <span class="font-medium">{{ t.own_plants }} own</span>
                                        <span v-if="t.sourced_plants > 0" class="block text-warning font-semibold">+{{ t.sourced_plants }} ext</span>
                                    </td>
                                    <td class="text-right">
                                        <div class="font-semibold">{{ formatCurrency(t.revenue) }}</div>
                                        <div class="text-[11px] text-primary font-medium">{{ formatCurrency(t.profit) }}</div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div v-if="recentTrips.length > PREVIEW_LIMIT" class="flex justify-center">
                        <button type="button" class="btn btn-xs btn-ghost text-primary" @click="expanded.trips = !expanded.trips">
                            {{ expanded.trips ? 'Show top 3' : `Show all ${recentTrips.length} trips` }}
                        </button>
                    </div>
                </div>
            </Card>
        </div>

        <!-- Revenue & Sub-Profit by Source (Own Nursery vs. Suppliers) -->
        <Card>
            <template #header>
                <button
                    type="button"
                    class="w-full flex items-center justify-between gap-2 text-left cursor-pointer"
                    @click="expanded.sources = !expanded.sources"
                >
                    <span class="inline-flex items-center gap-2 text-sm font-semibold text-base-content">
                        <Store class="w-4 h-4 text-primary shrink-0" />
                        Revenue &amp; Sub-Profit by Source (Own vs. Suppliers)
                    </span>
                    <span class="inline-flex items-center gap-2">
                        <Badge variant="outline">{{ visibleSources.length }} / {{ bySource.length }}</Badge>
                        <ChevronDown
                            v-if="bySource.length > PREVIEW_LIMIT"
                            :class="['w-4 h-4 text-base-content/60 transition-transform duration-200', expanded.sources ? 'rotate-180 text-primary' : '']"
                        />
                    </span>
                </button>
            </template>

            <div v-if="bySource.length === 0" class="py-6 text-center text-xs text-base-content/60">
                No plant deliveries recorded in this period to break down by source.
            </div>

            <div v-else class="space-y-3 text-xs">
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
                    <div
                        v-for="src in visibleSources"
                        :key="src.source_key"
                        class="rounded-box border border-base-300 bg-base-200/70 p-3 space-y-2"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <span
                                :class="[
                                    'badge badge-sm font-bold',
                                    src.is_own ? 'badge-success badge-soft' : 'badge-warning badge-soft',
                                ]"
                            >
                                {{ src.source_name }}
                            </span>
                            <span class="text-[11px] font-semibold text-base-content/70">
                                {{ src.revenue_share_pct }}% share · {{ src.margin_pct }}% margin
                            </span>
                        </div>

                        <div class="flex items-baseline justify-between gap-2">
                            <div>
                                <div class="text-base font-bold text-base-content">{{ formatCurrency(src.revenue) }}</div>
                                <div class="text-[11px] text-base-content/70">
                                    {{ src.plants_count }} plants · {{ src.trip_count }} trip(s)
                                </div>
                            </div>
                            <div class="text-right">
                                <div class="font-bold text-primary">+{{ formatCurrency(src.sub_profit) }}</div>
                                <div class="text-[11px] text-base-content/65">Cost {{ formatCurrency(src.cost) }}</div>
                            </div>
                        </div>

                        <progress
                            :class="['progress h-1.5 w-full', src.is_own ? 'progress-success' : 'progress-warning']"
                            :value="src.revenue_share_pct"
                            max="100"
                        />
                    </div>
                </div>

                <div v-if="bySource.length > PREVIEW_LIMIT" class="flex justify-center pt-1">
                    <button type="button" class="btn btn-xs btn-ghost text-primary" @click="expanded.sources = !expanded.sources">
                        {{ expanded.sources ? 'Show top 3' : `Show all ${bySource.length} sources` }}
                    </button>
                </div>
            </div>
        </Card>

        <!-- Digital Revenue Sheet: Plant Revenue & Sub-Profit by Source -->
        <Card>
            <template #header>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 class="text-sm font-semibold text-base-content">Plant Revenue Sheet (By Source)</h2>
                        <p class="text-xs text-base-content/65">
                            Plant-by-plant revenue, cost, and sub-profit split between Own Nursery and individual Suppliers
                        </p>
                    </div>

                    <div class="flex items-center gap-2">
                        <label class="text-xs font-medium text-base-content/75">Source:</label>
                        <select v-model="selectedSourceFilter" class="select select-xs bg-base-100 border-primary/30 min-w-40">
                            <option value="all">All Sources ({{ bySource.length }})</option>
                            <option v-for="src in bySource" :key="src.source_key" :value="src.source_key">
                                {{ src.source_name }} ({{ formatCurrency(src.revenue) }})
                            </option>
                        </select>
                    </div>
                </div>
            </template>

            <div v-if="filteredPlantSourceRows.length === 0" class="py-8 text-center text-xs text-base-content/60">
                No plant revenue rows match the selected period and source filter.
            </div>

            <div v-else class="space-y-3">
                <div class="overflow-x-auto">
                    <table class="table table-zebra table-xs w-full">
                        <thead>
                            <tr class="text-[11px] uppercase tracking-wider text-base-content/70">
                                <th>Plant</th>
                                <th>Source</th>
                                <th class="text-right">Trips</th>
                                <th class="text-right">Qty</th>
                                <th class="text-right">Avg Sell ₱</th>
                                <th class="text-right">Revenue</th>
                                <th class="text-right">Total Cost</th>
                                <th class="text-right">Sub-Profit</th>
                                <th class="text-right">Margin</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(r, idx) in visiblePlantSourceRows" :key="`${r.plant_id}-${r.source_key}-${idx}`">
                                <td class="font-semibold text-base-content">{{ r.plant_name }}</td>
                                <td>
                                    <span
                                        :class="[
                                            'badge badge-xs font-semibold',
                                            r.is_own ? 'badge-success badge-soft' : 'badge-warning badge-soft',
                                        ]"
                                    >
                                        {{ r.source_name }}
                                    </span>
                                </td>
                                <td class="text-right">{{ r.trip_count }}</td>
                                <td class="text-right font-medium">{{ r.qty }}</td>
                                <td class="text-right text-base-content/80">{{ formatCurrency(r.avg_unit_price) }}</td>
                                <td class="text-right font-semibold">{{ formatCurrency(r.revenue) }}</td>
                                <td class="text-right">{{ formatCurrency(r.total_cost) }}</td>
                                <td class="text-right font-bold text-primary">{{ formatCurrency(r.sub_profit) }}</td>
                                <td class="text-right text-base-content/75">{{ r.margin_pct }}%</td>
                            </tr>
                        </tbody>
                        <tfoot>
                            <tr class="bg-base-200 font-bold text-xs text-base-content">
                                <td colspan="3">Total ({{ filteredPlantSourceRows.length }} rows)</td>
                                <td class="text-right">{{ filteredPlantSheetTotals.qty }}</td>
                                <td class="text-right">—</td>
                                <td class="text-right">{{ formatCurrency(filteredPlantSheetTotals.revenue) }}</td>
                                <td class="text-right">{{ formatCurrency(filteredPlantSheetTotals.total_cost) }}</td>
                                <td class="text-right text-primary">{{ formatCurrency(filteredPlantSheetTotals.sub_profit) }}</td>
                                <td class="text-right">{{ filteredPlantSheetTotals.margin_pct }}%</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <div v-if="filteredPlantSourceRows.length > PLANT_SHEET_PREVIEW" class="flex justify-center pt-1">
                    <button type="button" class="btn btn-xs btn-ghost text-primary" @click="expanded.plantSheet = !expanded.plantSheet">
                        {{ expanded.plantSheet ? `Show top ${PLANT_SHEET_PREVIEW}` : `Show all ${filteredPlantSourceRows.length} rows` }}
                    </button>
                </div>
            </div>
        </Card>
    </div>
</template>
