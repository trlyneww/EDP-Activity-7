<script setup>
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import CompactStatStrip from '@/Components/ui/CompactStatStrip.vue';
import { formatCompactCurrency } from '@/lib/formatters';
import { plantSizeBadgeClass } from '@/lib/plantSize';
import { useConfirm } from '@/composables/useConfirm';
import {
    AlertTriangle,
    Calendar,
    ChevronDown,
    ChevronRight,
    ClipboardList,
    Search,
    Sprout,
    Trash2,
    TrendingDown,
    Truck,
    X,
} from 'lucide-vue-next';

const props = defineProps({
    plants: { type: Array, required: true },
    classifications: { type: Array, required: true },
    plantLosses: { type: Array, required: true },
    lossSummary: { type: Object, required: true },
    deliveryTripOptions: { type: Array, default: () => [] },
});

const { confirmAction } = useConfirm();

const getTodayLocal = () => {
    const now = new Date();
    const year = now.getFullYear();
    const month = String(now.getMonth() + 1).padStart(2, '0');
    const day = String(now.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
};

const todayDate = getTodayLocal();

const catalogSearch = ref('');
const classificationFilter = ref('');
const stockFilter = ref('in_stock');

const lostAt = ref(todayDate);
const location = ref('nursery');
const deliveryId = ref('');
const notes = ref('');
const stockApplied = ref(true);
const batchItems = ref([]);
const submitting = ref(false);
const batchError = ref('');

const historySearch = ref('');
const expandedLossId = ref(null);
const deletingId = ref(null);

const formatCurrency = (value) =>
    new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value || 0));

const summaryStats = computed(() => [
    {
        label: 'Total Units Lost',
        mobileLabel: 'Lost',
        value: props.lossSummary.total_units ?? 0,
        valueClass: 'text-error',
    },
    {
        label: 'Nursery Losses',
        mobileLabel: 'Nursery',
        value: formatCurrency(props.lossSummary.nursery_cost ?? 0),
        mobileValue: formatCompactCurrency(props.lossSummary.nursery_cost ?? 0),
        desc: `${props.lossSummary.nursery_units ?? 0} unit(s)`,
        title: formatCurrency(props.lossSummary.nursery_cost ?? 0),
    },
    {
        label: 'Delivery Losses',
        mobileLabel: 'Delivery',
        value: formatCurrency(props.lossSummary.delivery_cost ?? 0),
        mobileValue: formatCompactCurrency(props.lossSummary.delivery_cost ?? 0),
        valueClass: 'text-warning',
        desc: `${props.lossSummary.delivery_units ?? 0} unit(s)`,
        title: formatCurrency(props.lossSummary.delivery_cost ?? 0),
    },
    {
        label: 'Total Loss Value',
        mobileLabel: 'Total',
        value: formatCurrency(props.lossSummary.total_cost ?? 0),
        mobileValue: formatCompactCurrency(props.lossSummary.total_cost ?? 0),
        valueClass: 'text-error',
        title: formatCurrency(props.lossSummary.total_cost ?? 0),
    },
]);

const plantMap = computed(() => {
    const map = new Map();
    for (const p of props.plants) map.set(p.id, p);
    return map;
});

const batchQtyMap = computed(() => {
    const map = new Map();
    for (const item of batchItems.value) map.set(item.plant_id, item.quantity);
    return map;
});

const batchPlantIds = computed(() => new Set(batchItems.value.map((i) => i.plant_id)));

const filteredCatalog = computed(() => {
    const query = catalogSearch.value.trim().toLowerCase();
    const classId = classificationFilter.value ? Number(classificationFilter.value) : null;

    return props.plants.filter((plant) => {
        if (classId && Number(plant.classification_id) !== classId) return false;
        if (stockFilter.value === 'in_stock' && plant.stock_quantity <= 0) return false;
        if (query !== '') {
            const matchesName = plant.name.toLowerCase().includes(query);
            const matchesClass = (plant.classification_name ?? '').toLowerCase().includes(query);
            const matchesSize = (plant.size ?? '').toLowerCase().includes(query);
            if (!matchesName && !matchesClass && !matchesSize) return false;
        }
        return true;
    });
});

const getBatchQty = (plantId) => {
    const qty = batchQtyMap.value.get(plantId);
    return qty !== undefined && qty !== null && Number(qty) > 0 ? qty : '';
};

const removeFromBatch = (plantId) => {
    batchItems.value = batchItems.value.filter((i) => i.plant_id !== plantId);
};

const setBatchQty = (plant, rawValue) => {
    const trimmed = String(rawValue ?? '').trim();
    const parsed = trimmed === '' ? 0 : Number.parseInt(trimmed, 10);
    if (!Number.isFinite(parsed) || parsed <= 0) {
        removeFromBatch(plant.id);
        return;
    }

    const capped = stockApplied.value ? Math.min(parsed, Math.max(0, Number(plant.stock_quantity || 0))) : parsed;
    if (stockApplied.value && capped <= 0) {
        removeFromBatch(plant.id);
        return;
    }

    const existing = batchItems.value.find((i) => i.plant_id === plant.id);
    if (existing) {
        existing.quantity = capped;
        return;
    }

    batchItems.value.push({
        plant_id: plant.id,
        quantity: capped,
        stock_lot_id: '',
        unit_cost: plant.cost_price !== null && plant.cost_price !== undefined ? Number(plant.cost_price) : '',
    });
};

const clearBatch = () => {
    batchItems.value = [];
    batchError.value = '';
};

const estimateFifoCost = (plant, qty, preferredLotId) => {
    const lots = Array.isArray(plant?.stock_lots) ? [...plant.stock_lots] : [];
    if (lots.length === 0) {
        return qty * Number(plant?.cost_price ?? 0);
    }

    let ordered = lots;
    if (preferredLotId) {
        const pref = lots.find((l) => Number(l.id) === Number(preferredLotId));
        if (pref) {
            ordered = [pref, ...lots.filter((l) => Number(l.id) !== Number(preferredLotId))];
        }
    }

    let remaining = qty;
    let total = 0;
    for (const lot of ordered) {
        if (remaining <= 0) break;
        const take = Math.min(remaining, Number(lot.remaining_qty || 0));
        total += take * Number(lot.unit_cost || 0);
        remaining -= take;
    }
    if (remaining > 0) {
        total += remaining * Number(plant?.cost_price ?? 0);
    }
    return total;
};

const enrichedBatchItems = computed(() =>
    batchItems.value.map((entry) => {
        const plant = plantMap.value.get(entry.plant_id);
        const qty = Math.max(1, Number.parseInt(entry.quantity || 1, 10) || 1);
        const currentStock = Number(plant?.stock_quantity ?? 0);
        const lineTotal = stockApplied.value
            ? estimateFifoCost(plant, qty, entry.stock_lot_id || null)
            : qty * Math.max(0, Number(entry.unit_cost !== '' && entry.unit_cost !== null ? entry.unit_cost : (plant?.cost_price ?? 0)));
        const overStock = stockApplied.value && qty > currentStock;

        return {
            ...entry,
            plant,
            plantName: plant?.name ?? `Plant #${entry.plant_id}`,
            plantSize: plant?.size ?? null,
            classificationName: plant?.classification_name ?? 'Uncategorized',
            stockLots: plant?.stock_lots ?? [],
            currentStock,
            projectedStock: stockApplied.value ? Math.max(0, currentStock - qty) : currentStock,
            overStock,
            lineTotal,
        };
    }),
);

const hasOverStock = computed(() => enrichedBatchItems.value.some((i) => i.overStock));

const batchTotals = computed(() => ({
    varieties: enrichedBatchItems.value.length,
    units: enrichedBatchItems.value.reduce((s, i) => s + Math.max(1, Number.parseInt(i.quantity || 1, 10) || 1), 0),
    cost: enrichedBatchItems.value.reduce((s, i) => s + i.lineTotal, 0),
}));

const submitBatch = async () => {
    if (batchItems.value.length === 0 || !lostAt.value || hasOverStock.value) return;

    batchError.value = '';
    const locLabel = location.value === 'delivery' ? 'Delivery' : 'Nursery';
    const actionWord = stockApplied.value
        ? `subtract ${batchTotals.value.units} dead plant(s) from current stock`
        : `log ${batchTotals.value.units} past loss(es) without changing current stock`;

    const ok = await confirmAction({
        title: `Record ${locLabel} Plant Loss?`,
        message: `Save ${batchTotals.value.varieties} variety(ies) (${batchTotals.value.units} unit(s), est. ${formatCurrency(batchTotals.value.cost)}) on ${lostAt.value}?`,
        detail: `This will ${actionWord}.${location.value === 'delivery' ? ' Delivery losses are subtracted from Net Profit (without affecting staff commissions).' : ' Nursery losses are tracked separately and do not reduce Net Profit.'}`,
        confirmText: 'Record Loss',
        cancelText: 'Cancel',
        variant: 'warning',
    });
    if (!ok) return;

    submitting.value = true;
    router.post(
        '/inventory/losses/bulk',
        {
            lost_at: lostAt.value,
            location: location.value,
            delivery_id: location.value === 'delivery' && deliveryId.value ? Number(deliveryId.value) : null,
            notes: notes.value.trim() || null,
            stock_applied: stockApplied.value,
            items: batchItems.value.map((item) => ({
                plant_id: item.plant_id,
                quantity: Math.max(1, Number.parseInt(item.quantity || 1, 10) || 1),
                stock_lot_id: stockApplied.value && item.stock_lot_id ? Number(item.stock_lot_id) : null,
                unit_cost: !stockApplied.value && item.unit_cost !== '' && item.unit_cost !== null
                    ? Number(item.unit_cost)
                    : null,
            })),
        },
        {
            preserveScroll: true,
            onSuccess: () => {
                batchItems.value = [];
                deliveryId.value = '';
                notes.value = '';
                batchError.value = '';
            },
            onError: (errors) => {
                batchError.value =
                    Object.values(errors ?? {}).flat().find(Boolean) ||
                    'Could not save plant loss batch. Please check the quantities.';
            },
            onFinish: () => {
                submitting.value = false;
            },
        },
    );
};

const filteredHistory = computed(() => {
    const query = historySearch.value.trim().toLowerCase();
    if (query === '') return props.plantLosses;
    return props.plantLosses.filter((loss) => {
        if ((loss.lost_at ?? '').toLowerCase().includes(query)) return true;
        if ((loss.location ?? '').toLowerCase().includes(query)) return true;
        if ((loss.delivery_label ?? '').toLowerCase().includes(query)) return true;
        if ((loss.notes ?? '').toLowerCase().includes(query)) return true;
        return (loss.items ?? []).some((item) => (item.plant_name ?? '').toLowerCase().includes(query));
    });
});

const deleteLoss = async (loss) => {
    const ok = await confirmAction({
        title: `Delete Plant Loss #${loss.id}?`,
        message: `Remove loss record from ${loss.lost_at} (${loss.total_units} unit(s), ${formatCurrency(loss.total_cost)})?`,
        detail: loss.stock_applied
            ? 'This will restore these units back into their original stock batches.'
            : 'This entry was logged as history only, so current stock counts will not change.',
        confirmText: 'Delete Loss',
        cancelText: 'Cancel',
        variant: 'destructive',
    });
    if (!ok) return;

    deletingId.value = loss.id;
    router.delete(`/inventory/losses/${loss.id}`, {
        preserveScroll: true,
        onFinish: () => {
            deletingId.value = null;
        },
    });
};
</script>

<template>
    <div class="space-y-4">
        <CompactStatStrip :items="summaryStats" />

        <div class="grid grid-cols-1 lg:grid-cols-12 gap-4 items-start">
            <Card class="lg:col-span-7 border-base-300 bg-base-100">
                <template #header>
                    <div class="flex items-center gap-2">
                        <TrendingDown class="w-4 h-4 text-error" />
                        <h2 class="font-display text-sm uppercase text-primary">Select Dead Plants</h2>
                    </div>
                </template>

                <div class="space-y-3">
                    <div class="flex flex-col sm:flex-row gap-2">
                        <label class="input input-sm bg-base-100 border-primary/30 flex items-center gap-2 flex-1 min-w-0">
                            <Search class="w-4 h-4 text-base-content/50 shrink-0" />
                            <input
                                v-model="catalogSearch"
                                type="search"
                                placeholder="Search plant name, size, or category..."
                                class="grow min-w-0"
                            />
                        </label>
                        <div class="flex items-center gap-2">
                            <select
                                v-model="classificationFilter"
                                class="select select-sm bg-base-100 border-primary/30 flex-1 sm:w-44"
                            >
                                <option value="">All Categories</option>
                                <option v-for="c in classifications" :key="c.id" :value="c.id">
                                    {{ c.name }}
                                </option>
                            </select>
                            <div class="join shrink-0">
                                <button
                                    type="button"
                                    :class="['btn btn-sm join-item', stockFilter === 'in_stock' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                                    @click="stockFilter = 'in_stock'"
                                >
                                    In Stock
                                </button>
                                <button
                                    type="button"
                                    :class="['btn btn-sm join-item', stockFilter === 'all' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                                    @click="stockFilter = 'all'"
                                >
                                    All
                                </button>
                            </div>
                        </div>
                    </div>

                    <div class="max-h-[520px] overflow-y-auto rounded-box border border-base-300">
                        <table class="table table-sm table-zebra table-pin-rows">
                            <thead>
                                <tr class="bg-base-200 text-xs uppercase tracking-wider text-base-content/75">
                                    <th>Plant</th>
                                    <th class="text-center">Stock</th>
                                    <th class="hidden sm:table-cell text-right">Est. Cost</th>
                                    <th class="text-right">Dead Qty</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-if="filteredCatalog.length === 0">
                                    <td colspan="4" class="py-8 text-center text-xs text-base-content/60">
                                        No matching plants found.
                                    </td>
                                </tr>
                                <tr v-for="plant in filteredCatalog" :key="plant.id">
                                    <td class="min-w-0">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span class="font-semibold text-base-content leading-snug">{{ plant.name }}</span>
                                            <span v-if="plant.size" :class="plantSizeBadgeClass(plant.size)">{{ plant.size }}</span>
                                        </div>
                                        <div class="text-xs text-base-content/65">
                                            {{ plant.classification_name }}
                                            <span v-if="plant.stock_lots?.length > 1" class="text-primary font-medium">
                                                · {{ plant.stock_lots.length }} batches
                                            </span>
                                        </div>
                                    </td>
                                    <td class="text-center">
                                        <Badge :variant="plant.stock_quantity === 0 ? 'destructive' : plant.stock_quantity <= 5 ? 'warning' : 'success'">
                                            {{ plant.stock_quantity }}
                                        </Badge>
                                    </td>
                                    <td class="hidden sm:table-cell text-right text-xs text-base-content/80">
                                        {{ formatCurrency(plant.cost_price) }}
                                    </td>
                                    <td class="text-right whitespace-nowrap">
                                        <input
                                            type="number"
                                            inputmode="numeric"
                                            min="0"
                                            :max="stockApplied ? plant.stock_quantity : undefined"
                                            step="1"
                                            placeholder="0"
                                            :disabled="stockApplied && plant.stock_quantity <= 0"
                                            :aria-label="`Dead quantity for ${plant.name}`"
                                            :value="getBatchQty(plant.id)"
                                            :class="[
                                                'input input-sm w-16 sm:w-20 text-center font-semibold tabular-nums',
                                                batchPlantIds.has(plant.id)
                                                    ? 'border-error bg-error/10 text-error'
                                                    : 'bg-base-100 border-primary/25 text-base-content',
                                            ]"
                                            @input="setBatchQty(plant, $event.target.value)"
                                        />
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </Card>

            <Card class="lg:col-span-5 lg:sticky lg:top-4 border-error/30 bg-base-100 shadow-md">
                <template #header>
                    <div class="flex items-center justify-between gap-2">
                        <div class="flex items-center gap-2">
                            <TrendingDown class="w-4 h-4 text-error" />
                            <h2 class="font-display text-sm uppercase text-error">Plant Loss Batch</h2>
                            <Badge variant="destructive">{{ batchTotals.varieties }}</Badge>
                        </div>
                        <Button v-if="batchItems.length > 0" size="xs" variant="ghost" @click="clearBatch">
                            Clear
                        </Button>
                    </div>
                </template>

                <form class="space-y-3.5" @submit.prevent="submitBatch">
                    <div v-if="batchError" role="alert" class="alert alert-error py-2 text-xs">
                        <AlertTriangle class="w-4 h-4 shrink-0" />
                        <span>{{ batchError }}</span>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold flex items-center gap-1.5">
                                <Calendar class="w-3.5 h-3.5 text-primary" />
                                Loss Date
                            </legend>
                            <input
                                v-model="lostAt"
                                type="date"
                                required
                                class="input input-sm w-full bg-base-100 border-primary/35 font-medium"
                            />
                        </fieldset>

                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Where It Died</legend>
                            <div class="grid grid-cols-2 gap-1 p-0.5 rounded-box bg-base-200 border border-base-300">
                                <button
                                    type="button"
                                    :class="['btn btn-xs gap-1', location === 'nursery' ? 'btn-primary' : 'btn-ghost text-base-content/75']"
                                    @click="location = 'nursery'; deliveryId = ''"
                                >
                                    <Sprout class="w-3 h-3" />
                                    Nursery
                                </button>
                                <button
                                    type="button"
                                    :class="['btn btn-xs gap-1', location === 'delivery' ? 'btn-warning' : 'btn-ghost text-base-content/75']"
                                    @click="location = 'delivery'"
                                >
                                    <Truck class="w-3 h-3" />
                                    Delivery
                                </button>
                            </div>
                        </fieldset>
                    </div>

                    <fieldset v-if="location === 'delivery'" class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Delivery Trip (optional)</legend>
                        <select v-model="deliveryId" class="select select-sm w-full bg-base-100 border-primary/35">
                            <option value="">Not linked to a specific trip</option>
                            <option v-for="t in deliveryTripOptions" :key="t.id" :value="String(t.id)">
                                {{ t.label }}
                            </option>
                        </select>
                        <p class="mt-1 text-[11px] text-base-content/65">
                            Delivery losses are subtracted from Net Profit without reducing staff commissions.
                        </p>
                    </fieldset>

                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Notes (optional)</legend>
                        <input
                            v-model="notes"
                            type="text"
                            maxlength="500"
                            placeholder="Optional note..."
                            class="input input-sm w-full bg-base-100 border-primary/30"
                        />
                    </fieldset>

                    <label class="flex items-start gap-2.5 rounded-box border border-base-300 bg-base-200 px-3 py-2 cursor-pointer">
                        <input
                            v-model="stockApplied"
                            type="checkbox"
                            class="checkbox checkbox-primary checkbox-sm mt-0.5"
                        />
                        <span class="text-xs leading-snug">
                            <span class="block font-semibold text-base-content">Also subtract quantities from current stock</span>
                            <span class="block text-base-content/70">Uncheck for past history only (won't change current stock).</span>
                        </span>
                    </label>

                    <div class="rounded-box border border-base-300 bg-base-100">
                        <div
                            v-if="enrichedBatchItems.length === 0"
                            class="px-4 py-8 text-center text-xs text-base-content/60"
                        >
                            Enter a dead quantity for any plant on the left to build your loss batch.
                        </div>
                        <div v-else class="max-h-[300px] overflow-y-auto divide-y divide-base-300">
                            <div v-for="entry in enrichedBatchItems" :key="entry.plant_id" class="p-3 space-y-2">
                                <div class="flex items-start justify-between gap-2">
                                    <div class="min-w-0">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span class="font-semibold text-sm text-base-content">{{ entry.plantName }}</span>
                                            <span v-if="entry.plantSize" :class="plantSizeBadgeClass(entry.plantSize)">{{ entry.plantSize }}</span>
                                        </div>
                                        <div class="text-[11px] text-base-content/70">
                                            <span v-if="stockApplied" :class="entry.overStock ? 'text-error font-semibold' : 'text-primary font-medium'">
                                                Stock: {{ entry.currentStock }} → {{ entry.projectedStock }}
                                                <template v-if="entry.overStock"> (Exceeds stock!)</template>
                                            </span>
                                            <span v-else>Current Stock: {{ entry.currentStock }} (history only)</span>
                                        </div>
                                    </div>
                                    <button
                                        type="button"
                                        class="btn btn-ghost btn-xs btn-square text-base-content/60 hover:text-error"
                                        @click="removeFromBatch(entry.plant_id)"
                                    >
                                        <X class="w-3.5 h-3.5" />
                                    </button>
                                </div>

                                <div class="grid grid-cols-12 gap-2 items-end">
                                    <div class="col-span-4">
                                        <label class="block text-[11px] font-medium text-base-content/70 mb-0.5">Qty</label>
                                        <input
                                            v-model.number="batchItems.find((b) => b.plant_id === entry.plant_id).quantity"
                                            type="number"
                                            min="1"
                                            :max="stockApplied ? entry.currentStock : undefined"
                                            required
                                            class="input input-xs w-full bg-base-100 border-error/40 font-semibold"
                                        />
                                    </div>
                                    <div v-if="!stockApplied" class="col-span-4">
                                        <label class="block text-[11px] font-medium text-base-content/70 mb-0.5">Unit Cost</label>
                                        <input
                                            v-model.number="batchItems.find((b) => b.plant_id === entry.plant_id).unit_cost"
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            class="input input-xs w-full bg-base-100 border-primary/35"
                                        />
                                    </div>
                                    <div v-else-if="entry.stockLots.length > 1" class="col-span-5">
                                        <label class="block text-[11px] font-medium text-base-content/70 mb-0.5">Supplier Batch</label>
                                        <select
                                            v-model="batchItems.find((b) => b.plant_id === entry.plant_id).stock_lot_id"
                                            class="select select-xs w-full bg-base-100 border-primary/30"
                                        >
                                            <option value="">Oldest first (Auto)</option>
                                            <option v-for="lot in entry.stockLots" :key="lot.id" :value="String(lot.id)">
                                                {{ lot.source_label }} ({{ lot.remaining_qty }} @ {{ formatCurrency(lot.unit_cost) }})
                                            </option>
                                        </select>
                                    </div>
                                    <div :class="[!stockApplied ? 'col-span-4' : entry.stockLots.length > 1 ? 'col-span-3' : 'col-span-8', 'text-right']">
                                        <span class="block text-[11px] text-base-content/60">Loss</span>
                                        <span class="text-xs font-semibold text-error">{{ formatCurrency(entry.lineTotal) }}</span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="rounded-box border border-base-300 bg-base-200 p-3 space-y-3">
                        <div class="grid grid-cols-3 gap-2 text-center">
                            <div>
                                <div class="text-[11px] uppercase tracking-wider text-base-content/65">Varieties</div>
                                <div class="text-base font-bold text-base-content">{{ batchTotals.varieties }}</div>
                            </div>
                            <div>
                                <div class="text-[11px] uppercase tracking-wider text-base-content/65">Units Lost</div>
                                <div class="text-base font-bold text-error">-{{ batchTotals.units }}</div>
                            </div>
                            <div>
                                <div class="text-[11px] uppercase tracking-wider text-base-content/65">Est. Loss</div>
                                <div class="text-base font-bold text-base-content">{{ formatCurrency(batchTotals.cost) }}</div>
                            </div>
                        </div>

                        <Button
                            type="submit"
                            variant="destructive"
                            class="w-full"
                            :disabled="batchItems.length === 0 || !lostAt || hasOverStock || submitting"
                        >
                            <TrendingDown class="w-4 h-4" />
                            {{ submitting ? 'Recording...' : 'Record Plant Loss Batch' }}
                        </Button>
                    </div>
                </form>
            </Card>
        </div>

        <Card class="border-base-300 bg-base-100">
            <template #header>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="flex items-center gap-2">
                        <ClipboardList class="w-4 h-4 text-primary" />
                        <h2 class="font-display text-sm uppercase text-primary">Plant Loss History</h2>
                        <Badge variant="outline">{{ plantLosses.length }}</Badge>
                    </div>
                    <label class="input input-sm bg-base-100 border-primary/30 flex items-center gap-2 w-full sm:w-72">
                        <Search class="w-3.5 h-3.5 text-base-content/50" />
                        <input
                            v-model="historySearch"
                            type="search"
                            placeholder="Filter by date, location, or plant..."
                            class="grow"
                        />
                    </label>
                </div>
            </template>

            <div v-if="filteredHistory.length === 0" class="py-8 text-center text-xs text-base-content/60">
                No plant loss records yet.
            </div>

            <div v-else class="overflow-x-auto">
                <table class="table table-sm table-zebra">
                    <thead>
                        <tr class="text-xs uppercase tracking-wider text-base-content/70">
                            <th>Loss</th>
                            <th>Date</th>
                            <th>Where</th>
                            <th>Mode</th>
                            <th>Trip / Notes</th>
                            <th class="text-center">Units</th>
                            <th class="text-right">Loss Cost</th>
                            <th class="text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template v-for="loss in filteredHistory" :key="loss.id">
                            <tr>
                                <td class="whitespace-nowrap">
                                    <button
                                        type="button"
                                        class="inline-flex items-center gap-1 font-semibold text-primary hover:underline cursor-pointer"
                                        @click="expandedLossId = expandedLossId === loss.id ? null : loss.id"
                                    >
                                        <ChevronDown v-if="expandedLossId === loss.id" class="w-3.5 h-3.5" />
                                        <ChevronRight v-else class="w-3.5 h-3.5" />
                                        #{{ loss.id }}
                                    </button>
                                </td>
                                <td class="whitespace-nowrap font-semibold text-base-content">{{ loss.lost_at }}</td>
                                <td class="whitespace-nowrap">
                                    <Badge :variant="loss.location === 'delivery' ? 'warning' : 'default'">
                                        {{ loss.location === 'delivery' ? 'Delivery' : 'Nursery' }}
                                    </Badge>
                                </td>
                                <td class="whitespace-nowrap">
                                    <Badge :variant="loss.stock_applied ? 'destructive' : 'outline'">
                                        {{ loss.stock_applied ? 'Stock Subtracted' : 'History Only' }}
                                    </Badge>
                                </td>
                                <td class="text-xs">
                                    <div v-if="loss.delivery_label" class="font-semibold text-primary">{{ loss.delivery_label }}</div>
                                    <div v-if="loss.recorded_by" class="text-[11px] text-base-content/65">Logged by {{ loss.recorded_by }}</div>
                                    <div v-if="loss.notes" class="text-base-content/75">{{ loss.notes }}</div>
                                    <span v-if="!loss.delivery_label && !loss.recorded_by && !loss.notes" class="text-base-content/45">—</span>
                                </td>
                                <td class="text-center font-semibold text-error">-{{ loss.total_units }}</td>
                                <td class="text-right font-semibold text-base-content whitespace-nowrap">{{ formatCurrency(loss.total_cost) }}</td>
                                <td class="text-right whitespace-nowrap">
                                    <Button
                                        size="xs"
                                        variant="ghost"
                                        title="Delete Loss Record"
                                        :disabled="deletingId === loss.id"
                                        @click="deleteLoss(loss)"
                                    >
                                        <Trash2 class="w-3.5 h-3.5 text-error" />
                                    </Button>
                                </td>
                            </tr>
                            <tr v-if="expandedLossId === loss.id" class="bg-base-200">
                                <td colspan="8" class="p-4">
                                    <div class="text-xs font-semibold text-base-content/80 mb-2">Dead Plants in Loss #{{ loss.id }}</div>
                                    <div class="overflow-x-auto rounded-box border border-base-300 bg-base-100">
                                        <table class="table table-xs">
                                            <thead>
                                                <tr class="text-[11px] uppercase tracking-wider text-base-content/65">
                                                    <th>Plant</th>
                                                    <th>Category</th>
                                                    <th>Batch Sources</th>
                                                    <th class="text-right">Qty</th>
                                                    <th class="text-right">Unit Cost</th>
                                                    <th class="text-right">Loss Total</th>
                                                    <th class="text-center">Stock Change</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <tr v-for="item in loss.items" :key="item.id">
                                                    <td class="font-semibold text-base-content">
                                                        <span>{{ item.plant_name }}</span>
                                                        <span v-if="item.plant_size" :class="['ml-1.5', plantSizeBadgeClass(item.plant_size)]">{{ item.plant_size }}</span>
                                                    </td>
                                                    <td class="text-base-content/70">{{ item.classification_name }}</td>
                                                    <td>
                                                        <div v-if="item.lot_allocations?.length" class="flex flex-wrap gap-1">
                                                            <span
                                                                v-for="alloc in item.lot_allocations"
                                                                :key="alloc.id"
                                                                class="badge badge-xs badge-ghost border-base-300 text-[10px]"
                                                            >
                                                                {{ alloc.quantity }}× {{ alloc.supplier_name }} @ {{ formatCurrency(alloc.unit_cost) }}
                                                            </span>
                                                        </div>
                                                        <span v-else class="text-base-content/50">—</span>
                                                    </td>
                                                    <td class="text-right font-semibold text-error">-{{ item.quantity }}</td>
                                                    <td class="text-right">{{ formatCurrency(item.unit_cost) }}</td>
                                                    <td class="text-right font-semibold">{{ formatCurrency(item.line_total) }}</td>
                                                    <td class="text-center text-xs">
                                                        <span v-if="loss.stock_applied && item.previous_stock !== null">
                                                            {{ item.previous_stock }} → {{ item.new_stock }}
                                                        </span>
                                                        <span v-else class="text-base-content/60">History only</span>
                                                    </td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
        </Card>
    </div>
</template>
