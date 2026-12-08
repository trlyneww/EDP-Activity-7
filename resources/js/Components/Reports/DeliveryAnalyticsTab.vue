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

const emit = defineEmits(['export-deliveries']);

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
                <div class="stat-desc text-base-content/65">Net Profit {{ formatCurrency(summary.total_profit) }}</div>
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
                                        <div class="text-[11px] text-base-content/65">{{ t.delivery_date }} · {{ t.orders_count }} order(s)</div>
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
    </div>
</template>
