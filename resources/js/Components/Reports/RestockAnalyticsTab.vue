<script setup>
import { computed, ref } from 'vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import SortableHeader from '@/Components/ui/SortableHeader.vue';
import ActivityTrendChart from '@/Components/Reports/ActivityTrendChart.vue';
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
</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-xs font-semibold uppercase tracking-wider text-base-content/70">Restock Records:</span>
                <div class="join">
                    <button
                        type="button"
                        :class="['btn btn-xs join-item', restockMode === 'all' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                        @click="emit('change-mode', 'all')"
                    >
                        All Restocks
                    </button>
                    <button
                        type="button"
                        :class="['btn btn-xs join-item', restockMode === 'stock_applied' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                        @click="emit('change-mode', 'stock_applied')"
                    >
                        Stock Added Only
                    </button>
                    <button
                        type="button"
                        :class="['btn btn-xs join-item', restockMode === 'history_only' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                        @click="emit('change-mode', 'history_only')"
                    >
                        History Only (Past)
                    </button>
                </div>
            </div>

            <Button
                size="sm"
                variant="outline"
                :disabled="generatingType === 'Restock Report'"
                @click="emit('export-restocks')"
            >
                <FileSpreadsheet class="w-4 h-4" />
                {{ generatingType === 'Restock Report' ? 'Generating...' : 'Export Restock Report' }}
            </Button>
        </div>

        <div class="stats stats-vertical md:stats-horizontal shadow-sm border border-primary/20 bg-base-100 w-full">
            <div class="stat">
                <div class="stat-figure text-primary">
                    <Wallet class="w-6 h-6" />
                </div>
                <div class="stat-title text-base-content/70">Restock Spend</div>
                <div class="stat-value text-2xl text-primary">{{ formatCurrency(summary.total_restock_spend) }}</div>
                <div class="stat-desc text-base-content/65">Avg {{ formatCurrency(summary.avg_batch_cost) }} / batch</div>
            </div>

            <div class="stat">
                <div class="stat-figure text-secondary">
                    <PackagePlus class="w-6 h-6" />
                </div>
                <div class="stat-title text-base-content/70">Units Restocked</div>
                <div class="stat-value text-2xl">{{ summary.total_units ?? 0 }}</div>
                <div class="stat-desc text-base-content/65">{{ summary.batch_count ?? 0 }} batch(es)</div>
            </div>

            <div class="stat">
                <div class="stat-figure text-accent">
                    <Layers class="w-6 h-6" />
                </div>
                <div class="stat-title text-base-content/70">Batch Breakdown</div>
                <div class="stat-value text-2xl">{{ summary.stock_applied_batches ?? 0 }}</div>
                <div class="stat-desc text-base-content/65">
                    Stock Added · {{ summary.history_only_batches ?? 0 }} History Only
                </div>
            </div>

            <div class="stat">
                <div class="stat-figure text-warning">
                    <Store class="w-6 h-6" />
                </div>
                <div class="stat-title text-base-content/70">Combined Supplier Spend</div>
                <div class="stat-value text-2xl">{{ formatCurrency(summary.combined_supplier_spend) }}</div>
                <div class="stat-desc text-base-content/65">
                    Includes {{ formatCurrency(summary.delivery_sourcing_spend) }} trip sourcing
                </div>
            </div>
        </div>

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
