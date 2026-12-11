<script setup>
import { computed, ref } from 'vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import SortableHeader from '@/Components/ui/SortableHeader.vue';
import CompactStatStrip from '@/Components/ui/CompactStatStrip.vue';
import ActivityTrendChart from '@/Components/Reports/ActivityTrendChart.vue';
import { formatCompactCurrency } from '@/lib/formatters';
import { formatMonthLabel, formatShortDay } from '@/lib/trendSeries';
import {
    ChevronDown,
    FileSpreadsheet,
    Layers,
    PackagePlus,
    Sprout,
    Store,
    Wallet,
} from 'lucide-vue-next';

const props = defineProps({
    analytics: { type: Object, required: true },
    restockMode: { type: String, default: 'all' },
    generatingType: { type: String, default: null },
});

const emit = defineEmits(['change-mode', 'export-restocks']);

const periodOptions = [
    { key: 'daily', label: 'Daily', singular: 'Day', subtitle: 'Day-by-day nursery restock spending & quantities' },
    { key: 'weekly', label: 'Weekly', singular: 'Week', subtitle: 'ISO Monday–Sunday weekly restock summary' },
    { key: 'monthly', label: 'Monthly', singular: 'Month', subtitle: 'Month-by-month restock spending & quantities' },
    { key: 'yearly', label: 'Yearly', singular: 'Year', subtitle: 'Year-over-year restock comparison' },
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
                subtitle: `${row.batch_count} batch(es)`,
                batch_count: Number(row.batch_count || 0),
                units: Number(row.units || 0),
                spend: Number(row.spend || 0),
                primaryValue: Number(row.spend || 0),
                secondaryValue: Number(row.units || 0),
            };
        }
        if (activePeriod.value === 'monthly') {
            return {
                key: row.month,
                label: formatMonthLabel(row.month),
                shortLabel: formatMonthLabel(row.month),
                subtitle: `${row.batch_count} batch(es)`,
                batch_count: Number(row.batch_count || 0),
                units: Number(row.units || 0),
                spend: Number(row.spend || 0),
                primaryValue: Number(row.spend || 0),
                secondaryValue: Number(row.units || 0),
            };
        }
        if (activePeriod.value === 'yearly') {
            return {
                key: row.year,
                label: row.year,
                shortLabel: row.year,
                subtitle: `${row.batch_count} batch(es)`,
                batch_count: Number(row.batch_count || 0),
                units: Number(row.units || 0),
                spend: Number(row.spend || 0),
                primaryValue: Number(row.spend || 0),
                secondaryValue: Number(row.units || 0),
            };
        }
        return {
            key: row.date,
            label: row.date,
            shortLabel: formatShortDay(row.date),
            subtitle: `${row.batch_count} batch(es)`,
            batch_count: Number(row.batch_count || 0),
            units: Number(row.units || 0),
            spend: Number(row.spend || 0),
            primaryValue: Number(row.spend || 0),
            secondaryValue: Number(row.units || 0),
        };
    });
});

const PREVIEW_LIMIT = 3;
const expanded = ref({
    trend: false,
    suppliers: false,
    plants: false,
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

const plantSort = ref({ col: 'total_units', dir: 'desc' });
const togglePlantSort = (col) => {
    if (plantSort.value.col === col) {
        plantSort.value.dir = plantSort.value.dir === 'asc' ? 'desc' : 'asc';
    } else {
        plantSort.value = { col, dir: col === 'name' ? 'asc' : 'desc' };
    }
};

const sortedPlants = computed(() => {
    const list = props.analytics?.topPlants ?? [];
    const col = plantSort.value.col;
    const mult = plantSort.value.dir === 'asc' ? 1 : -1;
    return [...list].sort((a, b) => {
        if (typeof a[col] === 'number' && typeof b[col] === 'number') {
            return (a[col] - b[col]) * mult;
        }
        return String(a[col] ?? '').localeCompare(String(b[col] ?? ''), undefined, { numeric: true }) * mult;
    });
});

const visiblePlants = computed(() => (expanded.value.plants ? sortedPlants.value : sortedPlants.value.slice(0, PREVIEW_LIMIT)));

const suppliers = computed(() => props.analytics?.bySupplier ?? []);
const visibleSuppliers = computed(() =>
    expanded.value.suppliers ? suppliers.value : suppliers.value.slice(0, PREVIEW_LIMIT),
);

const summary = computed(() => props.analytics?.summary ?? {});

const formatCurrency = (val) =>
    new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(val || 0));

const restockStats = computed(() => [
    {
        label: 'Restock Spend',
        mobileLabel: 'Spend',
        value: formatCurrency(summary.value.total_restock_spend),
        mobileValue: formatCompactCurrency(summary.value.total_restock_spend),
        valueClass: 'text-primary',
        desc: `Avg ${formatCurrency(summary.value.avg_batch_cost)} / batch`,
        icon: Wallet,
        iconClass: 'text-primary',
        title: formatCurrency(summary.value.total_restock_spend),
    },
    {
        label: 'Units Restocked',
        mobileLabel: 'Units',
        value: summary.value.total_units ?? 0,
        desc: `${summary.value.batch_count ?? 0} batch(es)`,
        icon: PackagePlus,
        iconClass: 'text-secondary',
    },
    {
        label: 'Batch Breakdown',
        mobileLabel: 'Batches',
        value: summary.value.stock_applied_batches ?? 0,
        desc: `Stock Added · ${summary.value.history_only_batches ?? 0} History Only`,
        icon: Layers,
        iconClass: 'text-accent',
    },
    {
        label: 'Combined Supplier Spend',
        mobileLabel: 'Suppliers',
        value: formatCurrency(summary.value.combined_supplier_spend),
        mobileValue: formatCompactCurrency(summary.value.combined_supplier_spend),
        desc: `Includes ${formatCurrency(summary.value.delivery_sourcing_spend)} trip sourcing`,
        icon: Store,
        iconClass: 'text-warning',
        title: formatCurrency(summary.value.combined_supplier_spend),
    },
]);
</script>

<template>
    <div class="space-y-4 lg:space-y-6">
        <div class="flex flex-wrap items-center justify-between gap-2 rounded-box border border-primary/20 bg-base-100 p-1.5 shadow-2xs">
            <span class="hidden sm:inline text-xs font-semibold uppercase tracking-wider text-base-content/70 pl-1.5">
                Restock Records
            </span>
            <div class="join grid grid-cols-3 w-full sm:w-auto">
                <button
                    type="button"
                    :class="['btn btn-xs sm:btn-sm join-item', restockMode === 'all' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                    @click="emit('change-mode', 'all')"
                >
                    <span class="sm:hidden">All</span>
                    <span class="hidden sm:inline">All Restocks</span>
                </button>
                <button
                    type="button"
                    :class="['btn btn-xs sm:btn-sm join-item', restockMode === 'stock_applied' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                    @click="emit('change-mode', 'stock_applied')"
                >
                    <span class="sm:hidden">Stock Added</span>
                    <span class="hidden sm:inline">Stock Added Only</span>
                </button>
                <button
                    type="button"
                    :class="['btn btn-xs sm:btn-sm join-item', restockMode === 'history_only' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                    @click="emit('change-mode', 'history_only')"
                >
                    <span class="sm:hidden">History</span>
                    <span class="hidden sm:inline">History Only (Past)</span>
                </button>
            </div>
        </div>

        <CompactStatStrip :items="restockStats" />

        <Card>
            <template #header>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 class="text-sm font-semibold text-base-content">{{ currentMeta.label }} Restock Spend &amp; Units</h2>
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
                    primary-label="Spend"
                    secondary-label="Units"
                    primary-format="currency"
                    secondary-format="number"
                    :period-label="currentMeta.singular"
                    empty-text="No restock records match the selected date or mode filter."
                />

                <div v-if="sortedTrend.length > 0" class="overflow-x-auto border-t border-primary/15 pt-4">
                    <table class="table table-zebra table-xs">
                        <thead>
                            <tr class="text-[11px] uppercase tracking-wider text-base-content/70">
                                <SortableHeader :label="currentMeta.singular" column="key" :active-sort="trendSort.col" :direction="trendSort.dir" @sort="toggleTrendSort" />
                                <SortableHeader label="Batches" column="batch_count" align="right" :active-sort="trendSort.col" :direction="trendSort.dir" @sort="toggleTrendSort" />
                                <SortableHeader label="Units Restocked" column="units" align="right" :active-sort="trendSort.col" :direction="trendSort.dir" @sort="toggleTrendSort" />
                                <SortableHeader label="Restock Spend" column="spend" align="right" :active-sort="trendSort.col" :direction="trendSort.dir" @sort="toggleTrendSort" />
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in visibleTrend" :key="row.key">
                                <td class="font-semibold text-base-content">{{ row.label }}</td>
                                <td class="text-right">{{ row.batch_count }}</td>
                                <td class="text-right font-medium">{{ row.units }}</td>
                                <td class="text-right font-semibold text-primary">{{ formatCurrency(row.spend) }}</td>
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
                        @click="expanded.suppliers = !expanded.suppliers"
                    >
                        <span class="inline-flex items-center gap-2 text-sm font-semibold text-base-content">
                            <Store class="w-4 h-4 text-primary shrink-0" />
                            Supplier Spend Comparison
                        </span>
                        <span class="inline-flex items-center gap-2">
                            <Badge variant="outline">{{ visibleSuppliers.length }} / {{ suppliers.length }}</Badge>
                            <ChevronDown
                                v-if="suppliers.length > PREVIEW_LIMIT"
                                :class="['w-4 h-4 text-base-content/60 transition-transform duration-200', expanded.suppliers ? 'rotate-180 text-primary' : '']"
                            />
                        </span>
                    </button>
                </template>

                <div v-if="suppliers.length === 0" class="py-6 text-center text-xs text-base-content/60">
                    No supplier restock or delivery sourcing spending recorded in this period.
                </div>
                <div v-else class="space-y-3 text-xs">
                    <div
                        v-for="s in visibleSuppliers"
                        :key="s.supplier_name + (s.supplier_id ?? '')"
                        class="rounded-box border border-base-300 bg-base-200/70 p-3 space-y-2"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <div>
                                <div class="font-semibold text-sm text-base-content">{{ s.supplier_name }}</div>
                                <div class="text-[11px] text-base-content/70">
                                    Restock {{ formatCurrency(s.restock_spend) }} ({{ s.restock_units }} units) ·
                                    Trip Sourcing {{ formatCurrency(s.sourcing_spend) }} ({{ s.sourcing_units }} units)
                                </div>
                            </div>
                            <div class="text-right whitespace-nowrap">
                                <div class="font-bold text-primary text-sm">{{ formatCurrency(s.total_spend) }}</div>
                                <div class="text-[11px] text-base-content/65">{{ s.spend_share_pct }}% share</div>
                            </div>
                        </div>
                        <progress class="progress progress-primary h-1.5 w-full" :value="s.spend_share_pct" max="100" />
                    </div>

                    <div v-if="suppliers.length > PREVIEW_LIMIT" class="flex justify-center pt-1">
                        <button type="button" class="btn btn-xs btn-ghost text-primary" @click="expanded.suppliers = !expanded.suppliers">
                            {{ expanded.suppliers ? 'Show top 3' : `Show all ${suppliers.length} suppliers` }}
                        </button>
                    </div>
                </div>
            </Card>

            <Card>
                <template #header>
                    <button
                        type="button"
                        class="w-full flex items-center justify-between gap-2 text-left cursor-pointer"
                        @click="expanded.plants = !expanded.plants"
                    >
                        <span class="inline-flex items-center gap-2 text-sm font-semibold text-base-content">
                            <Sprout class="w-4 h-4 text-primary shrink-0" />
                            Top Restocked Plants
                        </span>
                        <span class="inline-flex items-center gap-2">
                            <Badge variant="outline">{{ visiblePlants.length }} / {{ sortedPlants.length }}</Badge>
                            <ChevronDown
                                v-if="sortedPlants.length > PREVIEW_LIMIT"
                                :class="['w-4 h-4 text-base-content/60 transition-transform duration-200', expanded.plants ? 'rotate-180 text-primary' : '']"
                            />
                        </span>
                    </button>
                </template>

                <div class="overflow-x-auto">
                    <table class="table table-zebra table-xs">
                        <thead>
                            <tr class="text-[11px] uppercase text-base-content/70">
                                <SortableHeader label="Plant" column="name" :active-sort="plantSort.col" :direction="plantSort.dir" @sort="togglePlantSort" />
                                <SortableHeader label="Units" column="total_units" align="right" :active-sort="plantSort.col" :direction="plantSort.dir" @sort="togglePlantSort" />
                                <SortableHeader label="Avg Cost" column="avg_unit_cost" align="right" :active-sort="plantSort.col" :direction="plantSort.dir" @sort="togglePlantSort" />
                                <SortableHeader label="Total Spend" column="total_spend" align="right" :active-sort="plantSort.col" :direction="plantSort.dir" @sort="togglePlantSort" />
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="visiblePlants.length === 0">
                                <td colspan="4" class="py-6 text-center text-xs text-base-content/60">No plant restocks match this filter.</td>
                            </tr>
                            <tr v-for="p in visiblePlants" :key="p.plant_id">
                                <td>
                                    <div class="font-semibold text-base-content">{{ p.name }}</div>
                                    <div class="text-[11px] text-base-content/60">{{ p.classification }} · {{ p.batch_count }} batch(es)</div>
                                </td>
                                <td class="text-right font-semibold">{{ p.total_units }}</td>
                                <td class="text-right text-xs text-base-content/75">{{ formatCurrency(p.avg_unit_cost) }}</td>
                                <td class="text-right font-semibold text-primary">{{ formatCurrency(p.total_spend) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div v-if="sortedPlants.length > PREVIEW_LIMIT" class="mt-2 flex justify-center">
                    <button type="button" class="btn btn-xs btn-ghost text-primary" @click="expanded.plants = !expanded.plants">
                        {{ expanded.plants ? 'Show top 3' : `Show all ${sortedPlants.length} plants` }}
                    </button>
                </div>
            </Card>
        </div>
    </div>
</template>
