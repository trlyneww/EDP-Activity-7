<script setup>
import { computed, ref, watch } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import Input from '@/Components/ui/Input.vue';
import { useConfirm } from '@/composables/useConfirm';
import { PLANT_SIZES, normalizePlantSize, plantSizeBadgeClass } from '@/lib/plantSize';
import { fetchRecentRestocks, formatRecentRestockLines } from '@/lib/recentRestockCheck';
import {
    AlertTriangle,
    Calendar,
    Check,
    ChevronDown,
    ChevronRight,
    ClipboardList,
    Package,
    PackagePlus,
    Plus,
    Search,
    Store,
    Trash2,
    X,
} from 'lucide-vue-next';

const props = defineProps({
    plants: { type: Array, required: true },
    classifications: { type: Array, required: true },
    restocks: { type: Array, required: true },
    suppliers: { type: Array, default: () => [] },
    supplierCatalogSuggestions: { type: Array, default: () => [] },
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

const parseLocalDate = (dateStr) => {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(String(dateStr || ''))) return null;
    const [y, m, d] = String(dateStr).split('-').map(Number);
    return new Date(y, m - 1, d);
};

const recentThreeDayRestocks = computed(() => {
    const ref = parseLocalDate(todayDate);
    if (!ref) return [];
    return (props.restocks ?? []).filter((b) => {
        if (!b.stock_applied) return false;
        const d = parseLocalDate(b.restocked_at);
        if (!d) return false;
        const diffDays = Math.round((ref.getTime() - d.getTime()) / 86400000);
        return diffDays >= 0 && diffDays <= 3;
    });
});

const catalogSearch = ref('');
const classificationFilter = ref('');
const stockFilter = ref('all');

const restockedAt = ref(todayDate);
const selectedSupplierId = ref('');
const source = ref('');
const notes = ref('');
const stockApplied = ref(true);
const updateSupplierPrices = ref(true);
const batchItems = ref([]);
const submitting = ref(false);

const historySearch = ref('');
const expandedBatchId = ref(null);
const deletingId = ref(null);

const showQuickAddModal = ref(false);
const quickAddSuggestion = ref(null);
const quickAddForm = useForm({
    classification_id: props.classifications[0]?.id ?? '',
    name: '',
    size: 'Medium',
    price: '',
    pickup_price: '',
    discounted_price: '',
    cost_price: '',
    supplier_catalog_item_id: null,
    redirect_tab: 'restocks',
});

const matchingSupplierSuggestions = computed(() => {
    const query = catalogSearch.value.trim().toLowerCase();
    if (query.length < 2) {
        return [];
    }

    const activeSupplier = selectedSupplierId.value ? Number(selectedSupplierId.value) : null;
    return props.supplierCatalogSuggestions
        .filter((s) => {
            if (activeSupplier && Number(s.supplier_id) !== activeSupplier) {
                return false;
            }
            return (
                s.name.toLowerCase().includes(query) ||
                s.suggested_plant_name.toLowerCase().includes(query) ||
                (s.size ?? '').toLowerCase().includes(query)
            );
        })
        .slice(0, 8);
});

const openQuickAddFromSuggestion = (suggestion) => {
    quickAddSuggestion.value = suggestion;
    quickAddForm.reset();
    quickAddForm.classification_id = props.classifications[0]?.id ?? '';
    quickAddForm.name = suggestion.suggested_plant_name;
    quickAddForm.size = normalizePlantSize(suggestion.size) || 'Medium';
    quickAddForm.price = '';
    quickAddForm.pickup_price = '';
    quickAddForm.discounted_price = '';
    quickAddForm.cost_price = suggestion.unit_price;
    quickAddForm.supplier_catalog_item_id = suggestion.id;
    quickAddForm.redirect_tab = 'restocks';
    showQuickAddModal.value = true;
};

const submitQuickAddPlant = () => {
    const targetName = quickAddForm.name.trim().toLowerCase();
    const targetCost = quickAddForm.cost_price;

    quickAddForm
        .transform((d) => ({
            ...d,
            price: Number(d.price || 0),
            pickup_price: d.pickup_price === '' ? null : Number(d.pickup_price),
            discounted_price: d.discounted_price === '' ? null : Number(d.discounted_price),
            cost_price: d.cost_price === '' ? null : Number(d.cost_price),
        }))
        .post('/inventory', {
            preserveScroll: true,
            onSuccess: () => {
                showQuickAddModal.value = false;
                if (!selectedSupplierId.value && quickAddSuggestion.value?.supplier_id) {
                    selectedSupplierId.value = quickAddSuggestion.value.supplier_id;
                }
                const created = props.plants.find((p) => p.name.trim().toLowerCase() === targetName);
                if (created) {
                    const existing = batchItems.value.find((i) => i.plant_id === created.id);
                    if (!existing) {
                        batchItems.value.push({
                            plant_id: created.id,
                            quantity: 1,
                            unit_cost: targetCost !== '' && targetCost !== null ? Number(targetCost) : (created.cost_price ?? ''),
                        });
                    }
                }
            },
        });
};

const isPastDate = computed(() => Boolean(restockedAt.value) && restockedAt.value < todayDate);

const plantMap = computed(() => {
    const map = new Map();
    for (const p of props.plants) {
        map.set(p.id, p);
    }
    return map;
});

const selectedSupplier = computed(
    () => props.suppliers.find((s) => Number(s.id) === Number(selectedSupplierId.value)) ?? null,
);

const getSupplierSavedPrice = (plantId) => {
    if (!selectedSupplier.value?.prices) return null;
    const raw = selectedSupplier.value.prices[String(plantId)];
    return raw !== undefined && raw !== null ? Number(raw) : null;
};

watch(selectedSupplierId, () => {
    for (const entry of batchItems.value) {
        const supplierPrice = getSupplierSavedPrice(entry.plant_id);
        if (supplierPrice !== null) {
            entry.unit_cost = supplierPrice;
        } else {
            const plant = plantMap.value.get(entry.plant_id);
            entry.unit_cost = plant?.cost_price !== null && plant?.cost_price !== undefined ? Number(plant.cost_price) : '';
        }
    }
});

const batchPlantIds = computed(() => new Set(batchItems.value.map((i) => i.plant_id)));

const filteredCatalog = computed(() => {
    const query = catalogSearch.value.trim().toLowerCase();
    const classId = classificationFilter.value ? Number(classificationFilter.value) : null;

    return props.plants.filter((plant) => {
        if (classId && Number(plant.classification_id) !== classId) {
            return false;
        }
        if (stockFilter.value === 'out' && plant.stock_quantity > 0) {
            return false;
        }
        if (stockFilter.value === 'low' && (plant.stock_quantity <= 0 || plant.stock_quantity > 5)) {
            return false;
        }
        if (query !== '') {
            const matchesName = plant.name.toLowerCase().includes(query);
            const matchesClass = (plant.classification_name ?? '').toLowerCase().includes(query);
            const matchesSize = (plant.size ?? '').toLowerCase().includes(query);
            if (!matchesName && !matchesClass && !matchesSize) {
                return false;
            }
        }
        return true;
    });
});

const matchingLowOrOutCount = computed(
    () => filteredCatalog.value.filter((p) => p.stock_quantity <= 5 && !batchPlantIds.value.has(p.id)).length,
);

const batchQtyMap = computed(() => {
    const map = new Map();
    for (const item of batchItems.value) {
        map.set(item.plant_id, item.quantity);
    }
    return map;
});

const getBatchQty = (plantId) => {
    const qty = batchQtyMap.value.get(plantId);
    return qty !== undefined && qty !== null && Number(qty) > 0 ? qty : '';
};

const setBatchQty = (plant, rawValue) => {
    const trimmed = String(rawValue ?? '').trim();
    const parsed = trimmed === '' ? 0 : Number.parseInt(trimmed, 10);
    if (!Number.isFinite(parsed) || parsed <= 0) {
        removeFromBatch(plant.id);
        return;
    }

    const existing = batchItems.value.find((i) => i.plant_id === plant.id);
    if (existing) {
        existing.quantity = parsed;
        return;
    }

    const supplierPrice = getSupplierSavedPrice(plant.id);
    const defaultCost =
        supplierPrice ??
        (plant.cost_price !== null && plant.cost_price !== undefined ? Number(plant.cost_price) : '');

    batchItems.value.push({
        plant_id: plant.id,
        quantity: parsed,
        unit_cost: defaultCost,
    });
};

const addToBatch = (plant, defaultQty = 1) => {
    const existing = batchItems.value.find((i) => i.plant_id === plant.id);
    if (existing) {
        existing.quantity = Math.max(1, Number(existing.quantity || 0) + defaultQty);
        return;
    }

    const supplierPrice = getSupplierSavedPrice(plant.id);
    const defaultCost = supplierPrice ?? (plant.cost_price !== null && plant.cost_price !== undefined ? Number(plant.cost_price) : '');

    batchItems.value.push({
        plant_id: plant.id,
        quantity: defaultQty,
        unit_cost: defaultCost,
    });
};

const queueAllLowOrOut = () => {
    for (const plant of filteredCatalog.value) {
        if (plant.stock_quantity <= 5 && !batchPlantIds.value.has(plant.id)) {
            addToBatch(plant, 1);
        }
    }
};

const removeFromBatch = (plantId) => {
    batchItems.value = batchItems.value.filter((i) => i.plant_id !== plantId);
};

const clearBatch = () => {
    batchItems.value = [];
};

const enrichedBatchItems = computed(() =>
    batchItems.value.map((entry) => {
        const plant = plantMap.value.get(entry.plant_id);
        const qty = Math.max(1, Number.parseInt(entry.quantity || 1, 10) || 1);
        const supplierSavedPrice = getSupplierSavedPrice(entry.plant_id);
        const unitCost =
            entry.unit_cost !== '' && entry.unit_cost !== null && entry.unit_cost !== undefined
                ? Number(entry.unit_cost)
                : supplierSavedPrice ?? plant?.cost_price ?? 0;
        const lineTotal = qty * (Number.isFinite(unitCost) ? unitCost : 0);

        return {
            ...entry,
            plant,
            plantName: plant?.name ?? `Plant #${entry.plant_id}`,
            plantSize: plant?.size ?? null,
            classificationName: plant?.classification_name ?? 'Uncategorized',
            currentStock: plant?.stock_quantity ?? 0,
            projectedStock: stockApplied.value ? (plant?.stock_quantity ?? 0) + qty : (plant?.stock_quantity ?? 0),
            supplierSavedPrice,
            lineTotal,
        };
    }),
);

const batchTotals = computed(() => {
    let units = 0;
    let cost = 0;
    for (const item of enrichedBatchItems.value) {
        units += Math.max(1, Number.parseInt(item.quantity || 1, 10) || 1);
        cost += item.lineTotal;
    }
    return {
        varieties: enrichedBatchItems.value.length,
        units,
        cost,
    };
});

const submitBatch = async () => {
    if (batchItems.value.length === 0 || !restockedAt.value) return;

    const actionWord = stockApplied.value
        ? `add +${batchTotals.value.units} total unit(s) to current inventory`
        : `log ${batchTotals.value.units} unit(s) as past history without changing current stock`;

    const supplierLabel = selectedSupplier.value ? ` from ${selectedSupplier.value.name}` : '';
    let ok = false;

    if (stockApplied.value) {
        const recent = await fetchRecentRestocks({
            plantIds: batchItems.value.map((i) => i.plant_id),
            restockedAt: restockedAt.value,
        });
        const matches = recent?.matching_restocks ?? [];
        const recentAll = recent?.recent_restocks ?? [];

        if (matches.length > 0) {
            ok = await confirmAction({
                title: 'Recent Restock Detected!',
                message: `One or more plants in this batch were already restocked within the last 3 days. Save ${batchTotals.value.varieties} variety(ies) (+${batchTotals.value.units} units) anyway?`,
                detail: `Overlapping recent restock(s):\n${formatRecentRestockLines(matches, { showMatchingItems: true })}`,
                confirmText: 'Yes, Restock Anyway',
                cancelText: 'Cancel',
                variant: 'warning',
            });
        } else if (recentAll.length > 0) {
            ok = await confirmAction({
                title: 'Recent Restock Within 3 Days',
                message: `Another restock was already recorded recently. Still save ${batchTotals.value.varieties} variety(ies)${supplierLabel} (+${batchTotals.value.units} units) for ${restockedAt.value}?`,
                detail: `Recent restock(s):\n${formatRecentRestockLines(recentAll, { showMatchingItems: false })}`,
                confirmText: 'Proceed Anyway',
                cancelText: 'Cancel',
                variant: 'warning',
            });
        } else {
            ok = await confirmAction({
                title: 'Record Restock Batch?',
                message: `Save ${batchTotals.value.varieties} plant variety(ies)${supplierLabel} for ${restockedAt.value}?`,
                detail: `This will ${actionWord}.`,
                confirmText: 'Proceed',
                cancelText: 'No',
            });
        }
    } else {
        ok = await confirmAction({
            title: 'Record Restock Batch?',
            message: `Save ${batchTotals.value.varieties} plant variety(ies)${supplierLabel} for ${restockedAt.value}?`,
            detail: `This will ${actionWord}.`,
            confirmText: 'Proceed',
            cancelText: 'No',
        });
    }

    if (!ok) return;

    submitting.value = true;
    router.post(
        '/inventory/restocks/bulk',
        {
            restocked_at: restockedAt.value,
            supplier_id: selectedSupplierId.value ? Number(selectedSupplierId.value) : null,
            source: selectedSupplierId.value ? null : (source.value.trim() || null),
            notes: notes.value.trim() || null,
            stock_applied: stockApplied.value,
            update_supplier_prices: Boolean(selectedSupplierId.value && stockApplied.value && updateSupplierPrices.value),
            items: batchItems.value.map((item) => ({
                plant_id: item.plant_id,
                quantity: Math.max(1, Number.parseInt(item.quantity || 1, 10) || 1),
                unit_cost:
                    item.unit_cost === '' || item.unit_cost === null || item.unit_cost === undefined
                        ? null
                        : Number(item.unit_cost),
            })),
        },
        {
            preserveScroll: true,
            onSuccess: () => {
                batchItems.value = [];
                selectedSupplierId.value = '';
                source.value = '';
                notes.value = '';
                updateSupplierPrices.value = true;
            },
            onFinish: () => {
                submitting.value = false;
            },
        },
    );
};

const filteredHistory = computed(() => {
    const query = historySearch.value.trim().toLowerCase();
    if (query === '') {
        return props.restocks;
    }

    return props.restocks.filter((batch) => {
        if ((batch.restocked_at ?? '').toLowerCase().includes(query)) return true;
        if ((batch.supplier_name ?? '').toLowerCase().includes(query)) return true;
        if ((batch.source ?? '').toLowerCase().includes(query)) return true;
        if ((batch.notes ?? '').toLowerCase().includes(query)) return true;
        return (batch.items ?? []).some((item) => (item.plant_name ?? '').toLowerCase().includes(query));
    });
});

const deleteBatch = async (batch) => {
    const ok = await confirmAction({
        title: `Delete Restock Batch #${batch.id}?`,
        message: `Remove restock record from ${batch.restocked_at} (${batch.total_units} unit(s))?`,
        detail: batch.stock_applied
            ? 'This will subtract these restocked quantities back out of current inventory.'
            : 'This batch was logged as history only, so current stock counts will not change.',
        confirmText: 'Delete Batch',
        cancelText: 'Keep',
        variant: 'destructive',
    });
    if (!ok) return;

    deletingId.value = batch.id;
    router.delete(`/inventory/restocks/${batch.id}`, {
        preserveScroll: true,
        onFinish: () => {
            deletingId.value = null;
            if (expandedBatchId.value === batch.id) {
                expandedBatchId.value = null;
            }
        },
    });
};

const formatCurrency = (value) =>
    value === null || value === undefined
        ? '—'
        : new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value));
</script>

<template>
    <div class="space-y-6">
        <div
            v-if="recentThreeDayRestocks.length > 0"
            role="alert"
            class="alert alert-warning alert-soft text-xs py-2.5 border border-warning/35"
        >
            <AlertTriangle class="w-4 h-4 shrink-0" />
            <div class="min-w-0">
                <span class="font-semibold">Recent restock activity (last 3 days):</span>
                {{ recentThreeDayRestocks.length }} batch(es) logged — latest on {{ recentThreeDayRestocks[0].restocked_at }}
                <span v-if="recentThreeDayRestocks[0].recorded_by"> by {{ recentThreeDayRestocks[0].recorded_by }}</span>
                (+{{ recentThreeDayRestocks[0].total_units }} units). Check Restock History below before adding duplicates.
            </div>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
            <Card class="lg:col-span-7 border-base-300 bg-base-100">
                <template #header>
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="flex items-center gap-2">
                            <Package class="w-4 h-4 text-primary" />
                            <div>
                                <h2 class="font-display text-sm uppercase text-primary">Plant Catalog</h2>
                                <p class="hidden sm:block text-xs text-base-content/65">
                                    Lowest stock shown first — type a quantity to add into your restock batch
                                </p>
                            </div>
                        </div>

                        <Button
                            v-if="matchingLowOrOutCount > 0"
                            size="xs"
                            variant="outline"
                            @click="queueAllLowOrOut"
                        >
                            <Plus class="w-3.5 h-3.5" />
                            Queue All Low/Out ({{ matchingLowOrOutCount }})
                        </Button>
                    </div>
                </template>

                <div class="space-y-3 sm:space-y-4">
                    <div class="flex flex-col sm:flex-row sm:flex-wrap sm:items-center gap-2">
                        <label class="input input-sm bg-base-100 border-primary/30 flex items-center gap-2 w-full sm:flex-1 sm:min-w-52">
                            <Search class="w-3.5 h-3.5 text-base-content/50 shrink-0" />
                            <input
                                v-model="catalogSearch"
                                type="search"
                                placeholder="Search plant or classification..."
                                class="grow min-w-0"
                            />
                        </label>

                        <div class="flex items-center gap-2 w-full sm:w-auto">
                            <select
                                v-model="classificationFilter"
                                class="select select-sm bg-base-100 border-primary/30 flex-1 min-w-0 sm:flex-none sm:w-44"
                            >
                                <option value="">All Classifications</option>
                                <option v-for="c in classifications" :key="c.id" :value="c.id">
                                    {{ c.name }}
                                </option>
                            </select>

                            <div class="join shrink-0">
                                <button
                                    type="button"
                                    :class="['btn btn-sm join-item', stockFilter === 'all' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                                    @click="stockFilter = 'all'"
                                >
                                    All
                                </button>
                                <button
                                    type="button"
                                    :class="['btn btn-sm join-item', stockFilter === 'out' ? 'btn-error text-error-content' : 'btn-ghost bg-base-200']"
                                    @click="stockFilter = 'out'"
                                >
                                    <span class="sm:hidden">Out</span>
                                    <span class="hidden sm:inline">Out (0)</span>
                                </button>
                                <button
                                    type="button"
                                    :class="['btn btn-sm join-item', stockFilter === 'low' ? 'btn-warning' : 'btn-ghost bg-base-200']"
                                    @click="stockFilter = 'low'"
                                >
                                    <span class="sm:hidden">Low</span>
                                    <span class="hidden sm:inline">Low (1–5)</span>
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
                                    <th class="hidden sm:table-cell text-right">{{ selectedSupplier ? 'Supplier / Cost' : 'Unit Cost' }}</th>
                                    <th class="text-right">Add Qty</th>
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
                                            <span>{{ plant.classification_name }}</span>
                                            <span class="sm:hidden">
                                                ·
                                                <span
                                                    v-if="selectedSupplier && getSupplierSavedPrice(plant.id) !== null"
                                                    class="font-semibold text-primary"
                                                >
                                                    {{ formatCurrency(getSupplierSavedPrice(plant.id)) }}
                                                </span>
                                                <span v-else>{{ formatCurrency(plant.cost_price) }}</span>
                                            </span>
                                        </div>
                                    </td>
                                    <td class="text-center">
                                        <Badge
                                            :variant="plant.stock_quantity === 0 ? 'destructive' : plant.stock_quantity <= 5 ? 'warning' : 'success'"
                                        >
                                            {{ plant.stock_quantity }}
                                        </Badge>
                                    </td>
                                    <td class="hidden sm:table-cell text-right text-xs text-base-content/80">
                                        <template v-if="selectedSupplier && getSupplierSavedPrice(plant.id) !== null">
                                            <span class="font-semibold text-primary">
                                                {{ formatCurrency(getSupplierSavedPrice(plant.id)) }}
                                            </span>
                                        </template>
                                        <template v-else>
                                            {{ formatCurrency(plant.cost_price) }}
                                        </template>
                                    </td>
                                    <td class="text-right whitespace-nowrap">
                                        <input
                                            type="number"
                                            inputmode="numeric"
                                            min="0"
                                            step="1"
                                            placeholder="0"
                                            :aria-label="`Restock quantity for ${plant.name}`"
                                            :value="getBatchQty(plant.id)"
                                            :class="[
                                                'input input-sm w-16 sm:w-20 text-center font-semibold tabular-nums',
                                                batchPlantIds.has(plant.id)
                                                    ? 'border-primary bg-primary/10 text-primary'
                                                    : 'bg-base-100 border-primary/25 text-base-content',
                                            ]"
                                            @input="setBatchQty(plant, $event.target.value)"
                                        />
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div
                        v-if="matchingSupplierSuggestions.length > 0"
                        class="rounded-box border border-primary/30 bg-primary/5 p-3 space-y-2"
                    >
                        <div class="flex items-center justify-between text-xs font-bold uppercase tracking-wider text-primary">
                            <span class="inline-flex items-center gap-1.5">
                                <Store class="w-3.5 h-3.5" />
                                Not Yet in Inventory — Available from Suppliers
                            </span>
                            <span class="text-[11px] font-normal text-base-content/70">Add to catalog &amp; queue for restock</span>
                        </div>
                        <div class="space-y-1.5">
                            <div
                                v-for="s in matchingSupplierSuggestions"
                                :key="s.id"
                                class="flex flex-wrap items-center justify-between gap-2 rounded-box border border-base-300 bg-base-100 px-3 py-2 text-xs"
                            >
                                <div>
                                    <span class="font-semibold text-base-content">{{ s.suggested_plant_name }}</span>
                                    <span v-if="s.size" class="ml-1.5 badge badge-xs badge-outline">{{ s.size }}</span>
                                    <div class="text-[11px] text-base-content/70">
                                        {{ s.supplier_name }} · Cost {{ formatCurrency(s.unit_price) }}
                                    </div>
                                </div>
                                <Button size="xs" variant="outline" @click="openQuickAddFromSuggestion(s)">
                                    <Plus class="w-3 h-3" />
                                    Add to Inventory &amp; Queue
                                </Button>
                            </div>
                        </div>
                    </div>
                </div>
            </Card>

            <Card class="lg:col-span-5 lg:sticky lg:top-4 border-primary/40 bg-base-100 shadow-md">
                <template #header>
                    <div class="flex items-center justify-between gap-2">
                        <div class="flex items-center gap-2">
                            <PackagePlus class="w-4 h-4 text-primary" />
                            <h2 class="font-display text-sm uppercase text-primary">Bulk Restock Batch</h2>
                            <Badge variant="primary">{{ batchTotals.varieties }}</Badge>
                        </div>

                        <Button
                            v-if="batchItems.length > 0"
                            size="xs"
                            variant="ghost"
                            class="text-base-content/70"
                            @click="clearBatch"
                        >
                            Clear
                        </Button>
                    </div>
                </template>

                <form class="space-y-4" @submit.prevent="submitBatch">
                    <div class="space-y-3">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                            <fieldset class="fieldset">
                                <legend class="fieldset-legend text-xs font-semibold flex items-center gap-1.5">
                                    <Calendar class="w-3.5 h-3.5 text-primary" />
                                    Restock Date
                                </legend>
                                <input
                                    v-model="restockedAt"
                                    type="date"
                                    required
                                    class="input input-sm w-full bg-base-100 border-primary/35 font-medium"
                                />
                            </fieldset>

                            <fieldset class="fieldset">
                                <legend class="fieldset-legend text-xs font-semibold flex items-center gap-1.5">
                                    <Store class="w-3.5 h-3.5 text-primary" />
                                    Supplier (auto-fills prices)
                                </legend>
                                <select
                                    v-model="selectedSupplierId"
                                    class="select select-sm w-full bg-base-100 border-primary/35"
                                >
                                    <option value="">Custom / Walk-in</option>
                                    <option v-for="s in suppliers" :key="s.id" :value="s.id">
                                        {{ s.name }}
                                    </option>
                                </select>
                            </fieldset>
                        </div>

                        <div v-if="isPastDate" role="alert" class="alert alert-warning alert-soft text-xs py-2.5">
                            <AlertTriangle class="w-4 h-4 shrink-0" />
                            <div>
                                <span class="font-semibold">Past date selected.</span>
                                Uncheck <span class="font-semibold">"Also add quantities to current stock"</span> below if these plants were already counted or sold.
                            </div>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                            <fieldset v-if="!selectedSupplierId" class="fieldset">
                                <legend class="fieldset-legend text-xs font-semibold">Custom Source (optional)</legend>
                                <input
                                    v-model="source"
                                    type="text"
                                    maxlength="120"
                                    placeholder="e.g. Walk-in grower"
                                    class="input input-sm w-full bg-base-100 border-primary/30"
                                />
                            </fieldset>
                            <fieldset :class="['fieldset', selectedSupplierId ? 'sm:col-span-2' : '']">
                                <legend class="fieldset-legend text-xs font-semibold">Notes (optional)</legend>
                                <input
                                    v-model="notes"
                                    type="text"
                                    maxlength="500"
                                    placeholder="e.g. Morning delivery"
                                    class="input input-sm w-full bg-base-100 border-primary/30"
                                />
                            </fieldset>
                        </div>

                        <label class="flex items-start gap-2.5 rounded-box border border-base-300 bg-base-200 px-3 py-2.5 cursor-pointer">
                            <input
                                v-model="stockApplied"
                                type="checkbox"
                                class="checkbox checkbox-primary checkbox-sm mt-0.5"
                            />
                            <span class="text-xs leading-snug">
                                <span class="block font-semibold text-base-content">Also add quantities to current stock</span>
                                <span class="block text-base-content/70">
                                    Uncheck to log a past restock record for history without changing current stock counts.
                                </span>
                            </span>
                        </label>

                        <label
                            v-if="selectedSupplierId && stockApplied && !isPastDate"
                            class="flex items-start gap-2.5 rounded-box border border-primary/30 bg-primary/5 px-3 py-2 cursor-pointer"
                        >
                            <input
                                v-model="updateSupplierPrices"
                                type="checkbox"
                                class="checkbox checkbox-primary checkbox-sm mt-0.5"
                            />
                            <span class="text-xs leading-snug">
                                <span class="block font-semibold text-base-content">Save edited/new prices to {{ selectedSupplier?.name }}'s pricelist</span>
                                <span class="block text-base-content/70">Keeps your supplier pricelist and nursery cost up to date.</span>
                            </span>
                        </label>
                    </div>

                    <div class="rounded-box border border-base-300 bg-base-100">
                        <div
                            v-if="enrichedBatchItems.length === 0"
                            class="px-4 py-8 text-center text-xs text-base-content/60"
                        >
                            Enter a restock quantity for any plant above to build your restock batch.
                        </div>

                        <div v-else class="max-h-[300px] overflow-y-auto divide-y divide-base-300">
                            <div
                                v-for="entry in enrichedBatchItems"
                                :key="entry.plant_id"
                                class="p-3 space-y-2"
                            >
                                <div class="flex items-start justify-between gap-2">
                                    <div>
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span class="font-semibold text-sm text-base-content">{{ entry.plantName }}</span>
                                            <span v-if="entry.plantSize" :class="plantSizeBadgeClass(entry.plantSize)">{{ entry.plantSize }}</span>
                                            <span
                                                v-if="selectedSupplier && entry.supplierSavedPrice !== null"
                                                class="badge badge-xs badge-primary badge-soft font-semibold"
                                            >
                                                Pricelist
                                            </span>
                                            <span
                                                v-else-if="selectedSupplier"
                                                class="badge badge-xs badge-ghost text-[10px]"
                                            >
                                                No saved price
                                            </span>
                                        </div>
                                        <div class="text-[11px] text-base-content/70">
                                            {{ entry.classificationName }} ·
                                            <span v-if="stockApplied" class="font-medium text-primary">
                                                Stock: {{ entry.currentStock }} → {{ entry.projectedStock }}
                                            </span>
                                            <span v-else>
                                                Current Stock: {{ entry.currentStock }} (history only)
                                            </span>
                                        </div>
                                    </div>
                                    <button
                                        type="button"
                                        class="btn btn-ghost btn-xs btn-square text-base-content/60 hover:text-error"
                                        title="Remove from batch"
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
                                            required
                                            class="input input-xs w-full bg-base-100 border-primary/35 font-semibold"
                                        />
                                    </div>
                                    <div class="col-span-4">
                                        <label class="block text-[11px] font-medium text-base-content/70 mb-0.5">Unit Cost</label>
                                        <input
                                            v-model.number="batchItems.find((b) => b.plant_id === entry.plant_id).unit_cost"
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            placeholder="Optional"
                                            class="input input-xs w-full bg-base-100 border-primary/35"
                                        />
                                    </div>
                                    <div class="col-span-4 text-right">
                                        <span class="block text-[11px] text-base-content/60">Subtotal</span>
                                        <span class="text-xs font-semibold text-base-content">{{ formatCurrency(entry.lineTotal) }}</span>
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
                                <div class="text-[11px] uppercase tracking-wider text-base-content/65">Total Units</div>
                                <div class="text-base font-bold text-primary">+{{ batchTotals.units }}</div>
                            </div>
                            <div>
                                <div class="text-[11px] uppercase tracking-wider text-base-content/65">Est. Cost</div>
                                <div class="text-base font-bold text-base-content">{{ formatCurrency(batchTotals.cost) }}</div>
                            </div>
                        </div>

                        <Button
                            type="submit"
                            class="w-full"
                            :disabled="batchItems.length === 0 || !restockedAt || submitting"
                        >
                            <PackagePlus class="w-4 h-4" />
                            {{ submitting ? 'Recording...' : 'Record Restock Batch' }}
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
                        <h2 class="font-display text-sm uppercase text-primary">Restock History</h2>
                        <Badge variant="outline">{{ restocks.length }}</Badge>
                    </div>

                    <label class="input input-sm bg-base-100 border-primary/30 flex items-center gap-2 w-full sm:w-72">
                        <Search class="w-3.5 h-3.5 text-base-content/50" />
                        <input
                            v-model="historySearch"
                            type="search"
                            placeholder="Filter by date, supplier, or plant..."
                            class="grow"
                        />
                    </label>
                </div>
            </template>

            <div v-if="filteredHistory.length === 0" class="py-8 text-center text-xs text-base-content/60">
                No restock records match your search yet.
            </div>

            <div v-else class="overflow-x-auto">
                <table class="table table-sm table-zebra">
                    <thead>
                        <tr class="text-xs uppercase tracking-wider text-base-content/70">
                            <th>Batch</th>
                            <th>Restock Date</th>
                            <th>Mode</th>
                            <th>Supplier / Notes</th>
                            <th class="text-center">Varieties / Units</th>
                            <th class="text-right">Total Cost</th>
                            <th class="text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template v-for="batch in filteredHistory" :key="batch.id">
                            <tr>
                                <td class="whitespace-nowrap">
                                    <button
                                        type="button"
                                        class="inline-flex items-center gap-1 font-semibold text-primary hover:underline cursor-pointer"
                                        @click="expandedBatchId = expandedBatchId === batch.id ? null : batch.id"
                                    >
                                        <ChevronDown v-if="expandedBatchId === batch.id" class="w-3.5 h-3.5" />
                                        <ChevronRight v-else class="w-3.5 h-3.5" />
                                        #{{ batch.id }}
                                    </button>
                                </td>
                                <td class="whitespace-nowrap font-semibold text-base-content">
                                    {{ batch.restocked_at }}
                                </td>
                                <td class="whitespace-nowrap">
                                    <Badge :variant="batch.stock_applied ? 'success' : 'outline'">
                                        {{ batch.stock_applied ? 'Stock Added' : 'History Only' }}
                                    </Badge>
                                </td>
                                <td class="text-xs">
                                    <div v-if="batch.supplier_name || batch.source" class="font-semibold text-base-content">
                                        {{ batch.supplier_name || batch.source }}
                                    </div>
                                    <div v-if="batch.recorded_by" class="text-[11px] text-base-content/65">
                                        Logged by {{ batch.recorded_by }}
                                    </div>
                                    <div v-if="batch.notes" class="text-base-content/70">{{ batch.notes }}</div>
                                    <span v-if="!batch.supplier_name && !batch.source && !batch.recorded_by && !batch.notes" class="text-base-content/45">—</span>
                                </td>
                                <td class="text-center whitespace-nowrap text-xs">
                                    <span class="font-semibold text-base-content">{{ batch.items_count }} plant(s)</span>
                                    <span class="text-primary font-semibold"> · +{{ batch.total_units }} units</span>
                                </td>
                                <td class="text-right whitespace-nowrap font-semibold text-base-content">
                                    {{ formatCurrency(batch.total_cost) }}
                                </td>
                                <td class="text-right whitespace-nowrap">
                                    <Button
                                        size="xs"
                                        variant="ghost"
                                        title="Delete Restock Batch"
                                        :disabled="deletingId === batch.id"
                                        @click="deleteBatch(batch)"
                                    >
                                        <Trash2 class="w-3.5 h-3.5 text-error" />
                                    </Button>
                                </td>
                            </tr>
                            <tr v-if="expandedBatchId === batch.id" class="bg-base-200">
                                <td colspan="7" class="p-4">
                                    <div class="text-xs font-semibold text-base-content/80 mb-2">Restocked Plants</div>
                                    <div class="overflow-x-auto rounded-box border border-base-300 bg-base-100">
                                        <table class="table table-xs">
                                            <thead>
                                                <tr class="text-[11px] uppercase tracking-wider text-base-content/65">
                                                    <th>Plant</th>
                                                    <th>Classification</th>
                                                    <th class="text-right">Qty</th>
                                                    <th class="text-right">Unit Cost</th>
                                                    <th class="text-right">Line Total</th>
                                                    <th class="text-center">Stock Change</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <tr v-for="item in batch.items" :key="item.id">
                                                    <td class="font-semibold text-base-content">
                                                        <span>{{ item.plant_name }}</span>
                                                        <span v-if="item.plant_size" :class="['ml-1.5', plantSizeBadgeClass(item.plant_size)]">{{ item.plant_size }}</span>
                                                    </td>
                                                    <td class="text-base-content/70">{{ item.classification_name }}</td>
                                                    <td class="text-right font-semibold text-primary">+{{ item.quantity }}</td>
                                                    <td class="text-right">{{ formatCurrency(item.unit_cost) }}</td>
                                                    <td class="text-right font-semibold">{{ formatCurrency(item.line_total) }}</td>
                                                    <td class="text-center text-xs">
                                                        <span v-if="batch.stock_applied && item.previous_stock !== null">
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
        <div v-if="showQuickAddModal" class="modal modal-open">
            <div class="modal-box max-w-md bg-base-100 text-base-content border border-primary/25 space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="font-display text-base uppercase text-primary">Add From Supplier Catalog</h3>
                    <button type="button" class="btn btn-ghost btn-xs btn-square" @click="showQuickAddModal = false">
                        <X class="w-4 h-4" />
                    </button>
                </div>

                <p class="text-xs text-base-content/75">
                    Creates this plant in Inventory (starting at 0 stock), links its price under <strong>{{ quickAddSuggestion?.supplier_name }}</strong>, and adds it straight into your Bulk Restock batch.
                </p>

                <form class="space-y-3" @submit.prevent="submitQuickAddPlant">
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Plant Name</legend>
                        <Input v-model="quickAddForm.name" required />
                    </fieldset>
                    <div class="grid grid-cols-2 gap-3">
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Classification</legend>
                            <select v-model="quickAddForm.classification_id" required class="select w-full bg-base-100 border-primary/30">
                                <option v-for="c in classifications" :key="c.id" :value="c.id">{{ c.name }}</option>
                            </select>
                        </fieldset>
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Size</legend>
                            <select v-model="quickAddForm.size" class="select w-full bg-base-100 border-primary/30">
                                <option v-for="sz in PLANT_SIZES" :key="sz" :value="sz">{{ sz }}</option>
                                <option value="">No Size / N/A</option>
                            </select>
                        </fieldset>
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Retail Price (₱)</legend>
                            <Input v-model.number="quickAddForm.price" type="number" step="0.01" min="0" required />
                        </fieldset>
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Supplier Cost (₱)</legend>
                            <Input v-model.number="quickAddForm.cost_price" type="number" step="0.01" min="0" />
                        </fieldset>
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Pickup Price (opt)</legend>
                            <Input v-model.number="quickAddForm.pickup_price" type="number" step="0.01" min="0" />
                        </fieldset>
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Discounted (opt)</legend>
                            <Input v-model.number="quickAddForm.discounted_price" type="number" step="0.01" min="0" />
                        </fieldset>
                    </div>
                    <div class="modal-action">
                        <Button variant="outline" @click="showQuickAddModal = false">Cancel</Button>
                        <Button type="submit" :disabled="quickAddForm.processing">
                            {{ quickAddForm.processing ? 'Adding...' : 'Add & Queue for Restock' }}
                        </Button>
                    </div>
                </form>
            </div>
            <div class="modal-backdrop" @click="showQuickAddModal = false" />
        </div>
    </div>
</template>
