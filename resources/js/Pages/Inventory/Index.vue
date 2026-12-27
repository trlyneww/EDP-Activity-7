<script setup>
import { computed, ref, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import Input from '@/Components/ui/Input.vue';
import SortableHeader from '@/Components/ui/SortableHeader.vue';
import CompactStatStrip from '@/Components/ui/CompactStatStrip.vue';
import BulkRestockPanel from '@/Components/Inventory/BulkRestockPanel.vue';
import PlantLossesPanel from '@/Components/Inventory/PlantLossesPanel.vue';
import { formatCompactCurrency } from '@/lib/formatters';
import { PLANT_SIZES, normalizePlantSize, plantSizeBadgeClass } from '@/lib/plantSize';
import { useConfirm } from '@/composables/useConfirm';
import { fetchRecentRestocks, formatRecentRestockLines } from '@/lib/recentRestockCheck';
import { Plus, Search, PackagePlus, Edit3, Trash2, Tag, X, AlertTriangle, Info, TrendingDown, Sprout, Truck } from 'lucide-vue-next';

const props = defineProps({
    plants: { type: Object, required: true },
    classifications: { type: Array, required: true },
    plantSizes: { type: Array, default: () => PLANT_SIZES },
    summary: { type: Object, required: true },
    filters: { type: Object, required: true },
    activeTab: { type: String, default: 'catalog' },
    allPlants: { type: Array, default: () => [] },
    restocks: { type: Array, default: () => [] },
    plantLosses: { type: Array, default: () => [] },
    lossSummary: { type: Object, default: () => ({}) },
    deliveryTripOptions: { type: Array, default: () => [] },
    suppliers: { type: Array, default: () => [] },
    supplierCatalogSuggestions: { type: Array, default: () => [] },
});

const getTodayLocal = () => {
    const now = new Date();
    const year = now.getFullYear();
    const month = String(now.getMonth() + 1).padStart(2, '0');
    const day = String(now.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
};

const todayDate = getTodayLocal();
const normalizeInventoryTab = (tab) => (['restocks', 'losses'].includes(tab) ? tab : 'catalog');
const currentTab = ref(normalizeInventoryTab(props.activeTab));
watch(
    () => props.activeTab,
    (next) => {
        currentTab.value = normalizeInventoryTab(next);
    },
);

const searchInput = ref(props.filters.search ?? '');
const classificationFilter = ref(props.filters.classification_id ?? '');
const sizeFilter = ref(props.filters.size ?? '');
const stockFilter = ref(props.filters.stock ?? 'all');
const sortBy = ref(props.filters.sort ?? 'name');
const sortDir = ref(props.filters.dir ?? 'asc');

const { confirmAction } = useConfirm();

const showPlantModal = ref(false);
const editingPlantId = ref(null);
const restockPlant = ref(null);
const lossPlant = ref(null);
const showClassModal = ref(false);
const expandedLotsPlantId = ref(null);

const plantForm = useForm({
    classification_id: '',
    name: '',
    size: 'Medium',
    price: 0,
    pickup_price: '',
    discounted_price: '',
    cost_price: '',
    stock_quantity: 0,
    supplier_catalog_item_id: null,
});

const selectedCatalogSuggestion = ref(null);

const matchingCatalogSuggestions = computed(() => {
    if (editingPlantId.value || selectedCatalogSuggestion.value) {
        return [];
    }
    const q = String(plantForm.name ?? '').trim().toLowerCase();
    if (q.length < 2) {
        return [];
    }
    return props.supplierCatalogSuggestions
        .filter(
            (s) =>
                s.name.toLowerCase().includes(q) ||
                s.suggested_plant_name.toLowerCase().includes(q) ||
                (s.size ?? '').toLowerCase().includes(q),
        )
        .slice(0, 6);
});

const applyCatalogSuggestion = (suggestion) => {
    plantForm.name = suggestion.suggested_plant_name;
    plantForm.size = normalizePlantSize(suggestion.size) || 'Medium';
    plantForm.cost_price = suggestion.unit_price;
    plantForm.supplier_catalog_item_id = suggestion.id;
    selectedCatalogSuggestion.value = suggestion;
};

const clearCatalogSuggestion = () => {
    plantForm.supplier_catalog_item_id = null;
    selectedCatalogSuggestion.value = null;
};

const restockForm = useForm({
    quantity: 10,
    cost_price: '',
    restocked_at: todayDate,
    supplier_id: '',
    source: '',
    notes: '',
    stock_applied: true,
    update_supplier_prices: true,
});

const selectedSingleSupplier = computed(
    () => props.suppliers.find((s) => Number(s.id) === Number(restockForm.supplier_id)) ?? null,
);

const onSingleSupplierChange = () => {
    if (!restockPlant.value) return;
    const saved = selectedSingleSupplier.value?.prices?.[String(restockPlant.value.id)];
    if (saved !== undefined && saved !== null) {
        restockForm.cost_price = Number(saved);
    } else {
        restockForm.cost_price = restockPlant.value.cost_price ?? '';
    }
};

const isSingleRestockPastDate = computed(
    () => Boolean(restockForm.restocked_at) && restockForm.restocked_at < todayDate,
);

const lossForm = useForm({
    quantity: 1,
    lost_at: todayDate,
    location: 'nursery',
    delivery_id: '',
    stock_lot_id: '',
    unit_cost: '',
    stock_applied: true,
    notes: '',
});

const openRecordLoss = (plant) => {
    lossPlant.value = plant;
    lossForm.clearErrors();
    lossForm.quantity = 1;
    lossForm.lost_at = todayDate;
    lossForm.location = 'nursery';
    lossForm.delivery_id = '';
    lossForm.stock_lot_id = '';
    lossForm.unit_cost = plant.cost_price !== null && plant.cost_price !== undefined ? Number(plant.cost_price) : '';
    lossForm.stock_applied = Number(plant.stock_quantity || 0) > 0;
    lossForm.notes = '';
};

const submitRecordLoss = async () => {
    if (!lossPlant.value) return;

    const qty = Math.max(1, Number.parseInt(lossForm.quantity || 1, 10) || 1);
    const available = Math.max(0, Number(lossPlant.value.stock_quantity || 0));
    if (lossForm.stock_applied && qty > available) {
        lossForm.setError('quantity', `Only ${available} unit(s) currently in stock. Reduce quantity or uncheck stock subtraction for past history.`);
        return;
    }

    const locLabel = lossForm.location === 'delivery' ? 'Delivery' : 'Nursery';
    const ok = await confirmAction({
        title: `Record ${locLabel} Plant Loss?`,
        message: `Record ${qty} dead unit(s) of '${lossPlant.value.name}' (${lossForm.lost_at || todayDate})?`,
        detail: lossForm.stock_applied
            ? `This will subtract ${qty} unit(s) from current stock.${lossForm.location === 'delivery' ? ' Delivery losses reduce Net Profit.' : ' Nursery losses are tracked separately.'}`
            : 'Past history only — current stock will remain unchanged.',
        confirmText: 'Record Loss',
        cancelText: 'Cancel',
        variant: 'warning',
    });
    if (!ok) return;

    lossForm
        .transform((d) => ({
            quantity: qty,
            lost_at: d.lost_at || todayDate,
            location: d.location,
            delivery_id: d.location === 'delivery' && d.delivery_id ? Number(d.delivery_id) : null,
            stock_lot_id: d.stock_applied && d.stock_lot_id ? Number(d.stock_lot_id) : null,
            unit_cost: !d.stock_applied && d.unit_cost !== '' && d.unit_cost !== null ? Number(d.unit_cost) : null,
            stock_applied: Boolean(d.stock_applied),
            notes: d.notes?.trim() || null,
        }))
        .post(`/inventory/${lossPlant.value.id}/loss`, {
            preserveScroll: true,
            onSuccess: () => {
                lossPlant.value = null;
            },
        });
};

const classForm = useForm({
    name: '',
});

const openCreatePlant = () => {
    editingPlantId.value = null;
    selectedCatalogSuggestion.value = null;
    plantForm.reset();
    plantForm.clearErrors();
    plantForm.classification_id = props.classifications[0]?.id ?? '';
    plantForm.size = 'Medium';
    plantForm.stock_quantity = 0;
    plantForm.supplier_catalog_item_id = null;
    showPlantModal.value = true;
};

const openEditPlant = (plant) => {
    editingPlantId.value = plant.id;
    selectedCatalogSuggestion.value = null;
    plantForm.clearErrors();
    plantForm.classification_id = plant.classification_id;
    plantForm.name = plant.name;
    plantForm.size = plant.size ?? '';
    plantForm.price = plant.price;
    plantForm.pickup_price = plant.pickup_price ?? '';
    plantForm.discounted_price = plant.discounted_price ?? '';
    plantForm.cost_price = plant.cost_price ?? '';
    plantForm.stock_quantity = plant.stock_quantity;
    plantForm.supplier_catalog_item_id = null;
    showPlantModal.value = true;
};

const submitPlant = async () => {
    const isEditing = Boolean(editingPlantId.value);
    const ok = await confirmAction({
        title: isEditing ? 'Update Plant?' : 'Add New Plant?',
        message: `Save changes for '${plantForm.name}'?`,
        confirmText: 'Proceed',
        cancelText: 'No',
    });
    if (!ok) return;

    const payload = {
        ...plantForm.data(),
        size: plantForm.size || null,
        pickup_price: plantForm.pickup_price === '' ? null : Number(plantForm.pickup_price),
        discounted_price: plantForm.discounted_price === '' ? null : Number(plantForm.discounted_price),
        cost_price: plantForm.cost_price === '' ? null : Number(plantForm.cost_price),
    };
    if (!isEditing) {
        delete payload.stock_quantity;
    }

    if (isEditing) {
        plantForm.transform(() => payload).put(`/inventory/${editingPlantId.value}`, {
            preserveScroll: true,
            onSuccess: () => {
                showPlantModal.value = false;
            },
        });
    } else {
        plantForm.transform(() => payload).post('/inventory', {
            preserveScroll: true,
            onSuccess: () => {
                showPlantModal.value = false;
            },
        });
    }
};

const openRestock = (plant) => {
    restockPlant.value = plant;
    restockForm.quantity = 10;
    restockForm.cost_price = plant.cost_price ?? '';
    restockForm.restocked_at = todayDate;
    restockForm.supplier_id = '';
    restockForm.source = '';
    restockForm.notes = '';
    restockForm.stock_applied = true;
    restockForm.update_supplier_prices = true;
};

const submitRestock = async () => {
    if (!restockPlant.value) return;

    const targetDate = restockForm.restocked_at || todayDate;
    let ok = false;

    if (restockForm.stock_applied) {
        const recent = await fetchRecentRestocks({
            plantIds: [restockPlant.value.id],
            restockedAt: targetDate,
        });
        const matches = recent?.matching_restocks ?? [];

        if (matches.length > 0) {
            ok = await confirmAction({
                title: 'Recent Restock Alert!',
                message: `'${restockPlant.value.name}' was already restocked within the last 3 days. Add +${restockForm.quantity} unit(s) again?`,
                detail: `Recent restock(s):\n${formatRecentRestockLines(matches, { showMatchingItems: true })}`,
                confirmText: 'Proceed Anyway',
                cancelText: 'Cancel',
                variant: 'warning',
            });
        } else {
            ok = await confirmAction({
                title: 'Confirm Restock?',
                message: `Add +${restockForm.quantity} unit(s) to '${restockPlant.value.name}' (${targetDate})?`,
                confirmText: 'Proceed',
                cancelText: 'No',
            });
        }
    } else {
        ok = await confirmAction({
            title: 'Confirm Restock?',
            message: `Log ${restockForm.quantity} unit(s) on ${targetDate} as past history without changing stock?`,
            confirmText: 'Proceed',
            cancelText: 'No',
        });
    }

    if (!ok) return;

    restockForm
        .transform((d) => ({
            quantity: Number(d.quantity),
            cost_price: d.cost_price === '' ? null : Number(d.cost_price),
            restocked_at: d.restocked_at || todayDate,
            supplier_id: d.supplier_id ? Number(d.supplier_id) : null,
            source: d.supplier_id ? null : (d.source?.trim() || null),
            notes: d.notes?.trim() || null,
            stock_applied: Boolean(d.stock_applied),
            update_supplier_prices: Boolean(d.supplier_id && d.stock_applied && d.update_supplier_prices),
        }))
        .post(`/inventory/${restockPlant.value.id}/restock`, {
            preserveScroll: true,
            onSuccess: () => {
                restockPlant.value = null;
            },
        });
};

const submitClassification = async () => {
    const ok = await confirmAction({
        title: 'Add Classification?',
        message: `Create classification '${classForm.name}'?`,
        confirmText: 'Proceed',
        cancelText: 'No',
    });
    if (!ok) return;

    classForm.post('/inventory/classifications', {
        preserveScroll: true,
        onSuccess: () => {
            classForm.reset();
            showClassModal.value = false;
        },
    });
};

const deletePlant = async (plant) => {
    const ok = await confirmAction({
        title: 'Delete Plant?',
        message: `Delete '${plant.name}' from inventory?`,
        detail: 'This action cannot be undone if the plant has no order history.',
        confirmText: 'Proceed',
        cancelText: 'No',
        variant: 'destructive',
    });
    if (ok) {
        router.delete(`/inventory/${plant.id}`, { preserveScroll: true });
    }
};

const applyFilters = () => {
    const isDefaultSort = sortBy.value === 'name' && sortDir.value === 'asc';
    router.get(
        '/inventory',
        {
            search: searchInput.value || undefined,
            classification_id: classificationFilter.value || undefined,
            size: sizeFilter.value || undefined,
            stock: stockFilter.value !== 'all' ? stockFilter.value : undefined,
            sort: isDefaultSort ? undefined : sortBy.value,
            dir: isDefaultSort ? undefined : sortDir.value,
        },
        { preserveState: true, replace: true },
    );
};

const numericSortCols = new Set(['price', 'pickup_price', 'discounted_price', 'cost_price', 'stock_quantity']);
const toggleSort = (col) => {
    if (sortBy.value === col) {
        sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc';
    } else {
        sortBy.value = col;
        sortDir.value = numericSortCols.has(col) ? 'desc' : 'asc';
    }
    applyFilters();
};

const formatCurrency = (value) =>
    value === null || value === undefined
        ? '—'
        : new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value));

const inventoryStats = computed(() => [
    {
        label: 'Plant Varieties',
        mobileLabel: 'Varieties',
        value: props.summary.total_varieties,
    },
    {
        label: 'Total Stock Units',
        mobileLabel: 'Stock',
        value: props.summary.total_units,
    },
    {
        label: 'Low / Out of Stock',
        mobileLabel: 'Low / Out',
        value: props.summary.low_stock_count,
        valueClass: 'text-warning',
    },
    {
        label: 'Inventory Cost Value',
        mobileLabel: 'Cost Val',
        value: formatCurrency(props.summary.inventory_cost_value),
        mobileValue: formatCompactCurrency(props.summary.inventory_cost_value),
        valueClass: 'text-primary',
        title: formatCurrency(props.summary.inventory_cost_value),
    },
]);
</script>

<template>
    <Head title="Inventory" />

    <AppLayout>
        <template #header>
            <h1 class="font-display text-base sm:text-lg uppercase text-primary truncate">
                {{
                    currentTab === 'restocks'
                        ? 'Bulk Restock'
                        : currentTab === 'losses'
                          ? 'Plant Losses'
                          : 'Plant Catalog'
                }}
            </h1>
        </template>

        <template #actions>
            <div class="flex flex-wrap items-center gap-2">
                <Button size="sm" variant="outline" @click="showClassModal = true">
                    <Tag class="w-4 h-4" />
                    Add Classification
                </Button>
                <Button size="sm" @click="openCreatePlant">
                    <Plus class="w-4 h-4" />
                    Add Plant
                </Button>
            </div>
        </template>

        <CompactStatStrip :items="inventoryStats" />

        <BulkRestockPanel
            v-if="currentTab === 'restocks'"
            :plants="allPlants"
            :classifications="classifications"
            :restocks="restocks"
            :suppliers="suppliers"
            :supplier-catalog-suggestions="supplierCatalogSuggestions"
        />

        <PlantLossesPanel
            v-else-if="currentTab === 'losses'"
            :plants="allPlants"
            :classifications="classifications"
            :plant-losses="plantLosses"
            :loss-summary="lossSummary"
            :delivery-trip-options="deliveryTripOptions"
        />

        <template v-else>
        <Card>
            <div class="flex flex-wrap items-center gap-3">
                <form class="w-full sm:flex-1 sm:min-w-60 flex gap-2" @submit.prevent="applyFilters">
                    <label class="input input-sm sm:input-md bg-base-100 border-primary/30 flex items-center gap-2 flex-1 min-w-0">
                        <Search class="w-4 h-4 text-base-content/50 shrink-0" />
                        <input v-model="searchInput" type="search" placeholder="Search plant name..." class="grow min-w-0" />
                    </label>
                    <Button type="submit" size="sm" variant="secondary">Search</Button>
                </form>

                <select v-model="classificationFilter" class="select select-sm sm:select-md bg-base-100 border-primary/30 w-full sm:w-auto" @change="applyFilters">
                    <option value="">All Classifications</option>
                    <option v-for="c in classifications" :key="c.id" :value="c.id">
                        {{ c.name }} ({{ c.plants_count }})
                    </option>
                </select>

                <select v-model="sizeFilter" class="select select-sm sm:select-md bg-base-100 border-primary/30 w-full sm:w-auto" @change="applyFilters">
                    <option value="">All Sizes</option>
                    <option v-for="sz in plantSizes" :key="sz" :value="sz">{{ sz }}</option>
                    <option value="none">No Size</option>
                </select>

                <select v-model="stockFilter" class="select select-sm sm:select-md bg-base-100 border-primary/30 w-full sm:w-auto" @change="applyFilters">
                    <option value="all">All Stock Levels</option>
                    <option value="low">Low Stock (1–5)</option>
                    <option value="out">Out of Stock (0)</option>
                </select>
            </div>
        </Card>

        <Card>
            <!-- Mobile Card View -->
            <div class="md:hidden space-y-3">
                <div v-if="plants.data.length === 0" class="py-8 text-center text-sm text-base-content/65">
                    No plants match your filters.
                </div>
                <div
                    v-for="plant in plants.data"
                    :key="`mob-${plant.id}`"
                    class="rounded-box border border-primary/20 bg-base-100 p-3.5 space-y-2.5 shadow-2xs"
                >
                    <div class="flex items-start justify-between gap-2">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span class="font-semibold text-base-content truncate">{{ plant.name }}</span>
                                <span v-if="plant.size" :class="plantSizeBadgeClass(plant.size)">{{ plant.size }}</span>
                            </div>
                            <div class="text-xs text-base-content/65 truncate">{{ plant.classification_name }}</div>
                        </div>
                        <button
                            type="button"
                            class="inline-flex flex-col items-end gap-0.5 shrink-0 cursor-pointer"
                            @click="plant.stock_lots?.length ? (expandedLotsPlantId = expandedLotsPlantId === plant.id ? null : plant.id) : null"
                        >
                            <Badge :variant="plant.stock_quantity === 0 ? 'destructive' : plant.stock_quantity <= 5 ? 'warning' : 'success'">
                                {{ plant.stock_quantity }} stock
                            </Badge>
                            <span v-if="plant.stock_lots?.length > 1" class="text-[10px] font-semibold text-primary underline">
                                {{ plant.stock_lots.length }} batches
                            </span>
                        </button>
                    </div>

                    <div class="grid grid-cols-2 gap-2 rounded-box bg-base-200/70 p-2 text-xs">
                        <div>
                            <span class="text-base-content/60">Retail:</span>
                            <strong class="ml-1 text-base-content">{{ formatCurrency(plant.price) }}</strong>
                        </div>
                        <div>
                            <span class="text-base-content/60">Pickup:</span>
                            <strong class="ml-1 text-base-content">{{ formatCurrency(plant.pickup_price) }}</strong>
                        </div>
                        <div>
                            <span class="text-base-content/60">Discounted:</span>
                            <strong class="ml-1 text-primary">{{ formatCurrency(plant.discounted_price) }}</strong>
                        </div>
                        <div>
                            <span class="text-base-content/60">Cost:</span>
                            <strong class="ml-1 text-base-content">{{ formatCurrency(plant.cost_price) }}</strong>
                        </div>
                    </div>

                    <div v-if="expandedLotsPlantId === plant.id && plant.stock_lots?.length" class="space-y-1.5 pt-1">
                        <div
                            v-for="lot in plant.stock_lots"
                            :key="lot.id"
                            class="rounded-box border border-base-300 bg-base-200/50 px-2.5 py-1.5 flex items-center justify-between text-xs"
                        >
                            <div>
                                <div class="font-semibold text-base-content">{{ lot.source_label }}</div>
                                <div class="text-[11px] text-base-content/65">Received {{ lot.received_at }}</div>
                            </div>
                            <div class="text-right">
                                <div class="font-bold text-primary">{{ lot.remaining_qty }} left</div>
                                <div class="text-[11px] text-base-content/75">@ {{ formatCurrency(lot.unit_cost) }}</div>
                            </div>
                        </div>
                    </div>

                    <div class="flex items-center justify-end gap-1.5 pt-2 border-t border-base-200">
                        <Button size="xs" variant="outline" @click="openRestock(plant)">
                            <PackagePlus class="w-3.5 h-3.5 text-primary" />
                            Restock
                        </Button>
                        <Button size="xs" variant="outline" title="Record Dead Plant Loss" @click="openRecordLoss(plant)">
                            <TrendingDown class="w-3.5 h-3.5 text-error" />
                            Loss
                        </Button>
                        <Button size="xs" variant="ghost" title="Edit" @click="openEditPlant(plant)">
                            <Edit3 class="w-4 h-4" />
                        </Button>
                        <Button size="xs" variant="ghost" title="Delete" @click="deletePlant(plant)">
                            <Trash2 class="w-4 h-4 text-error" />
                        </Button>
                    </div>
                </div>
            </div>

            <!-- Desktop Table View -->
            <div class="hidden md:block overflow-x-auto">
                <table class="table table-zebra table-sm">
                    <thead>
                        <tr class="text-xs uppercase tracking-wider text-base-content/70">
                            <SortableHeader label="Plant" column="name" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Size" column="size" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Classification" column="classification" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Retail" column="price" align="right" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Pickup / Reseller" column="pickup_price" align="right" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Discounted" column="discounted_price" align="right" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Cost (Prev)" column="cost_price" align="right" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Stock" column="stock_quantity" align="center" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <th class="text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template v-for="plant in plants.data" :key="plant.id">
                            <tr>
                                <td class="font-semibold text-base-content">{{ plant.name }}</td>
                                <td class="whitespace-nowrap">
                                    <span v-if="plant.size" :class="plantSizeBadgeClass(plant.size)">{{ plant.size }}</span>
                                    <span v-else class="text-xs text-base-content/40">—</span>
                                </td>
                                <td class="text-xs text-base-content/75">{{ plant.classification_name }}</td>
                                <td class="text-right font-semibold text-base-content">{{ formatCurrency(plant.price) }}</td>
                                <td class="text-right text-xs text-base-content/75">{{ formatCurrency(plant.pickup_price) }}</td>
                                <td class="text-right text-xs font-medium text-primary">{{ formatCurrency(plant.discounted_price) }}</td>
                                <td class="text-right text-xs text-base-content/75">
                                    <span>{{ formatCurrency(plant.cost_price) }}</span>
                                    <span v-if="plant.previous_cost_price !== null" class="block text-[11px] text-base-content/50">
                                        prev {{ formatCurrency(plant.previous_cost_price) }}
                                    </span>
                                </td>
                                <td class="text-center">
                                    <button
                                        type="button"
                                        class="inline-flex flex-col items-center gap-0.5 cursor-pointer"
                                        :title="plant.stock_lots?.length ? 'Click to view FIFO supplier batches' : 'Stock quantity'"
                                        @click="plant.stock_lots?.length ? (expandedLotsPlantId = expandedLotsPlantId === plant.id ? null : plant.id) : null"
                                    >
                                        <Badge :variant="plant.stock_quantity === 0 ? 'destructive' : plant.stock_quantity <= 5 ? 'warning' : 'success'">
                                            {{ plant.stock_quantity }}
                                        </Badge>
                                        <span v-if="plant.stock_lots?.length > 1" class="text-[10px] font-semibold text-primary underline">
                                            {{ plant.stock_lots.length }} batches
                                        </span>
                                    </button>
                                </td>
                                <td class="text-right whitespace-nowrap space-x-1">
                                    <Button size="xs" variant="ghost" title="Restock" @click="openRestock(plant)">
                                        <PackagePlus class="w-3.5 h-3.5 text-primary" />
                                    </Button>
                                    <Button size="xs" variant="ghost" title="Record Loss" @click="openRecordLoss(plant)">
                                        <TrendingDown class="w-3.5 h-3.5 text-error" />
                                    </Button>
                                    <Button size="xs" variant="ghost" title="Edit" @click="openEditPlant(plant)">
                                        <Edit3 class="w-3.5 h-3.5" />
                                    </Button>
                                    <Button size="xs" variant="ghost" title="Delete" @click="deletePlant(plant)">
                                        <Trash2 class="w-3.5 h-3.5 text-error" />
                                    </Button>
                                </td>
                            </tr>
                            <tr v-if="expandedLotsPlantId === plant.id && plant.stock_lots?.length" class="bg-base-200/80">
                                <td colspan="9" class="p-3">
                                    <div class="text-xs font-semibold text-base-content/80 mb-2">
                                        Active FIFO Stock Batches for {{ plant.name }} (oldest sold first)
                                    </div>
                                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2">
                                        <div
                                            v-for="lot in plant.stock_lots"
                                            :key="lot.id"
                                            class="rounded-box border border-base-300 bg-base-100 px-3 py-2 flex items-center justify-between text-xs"
                                        >
                                            <div>
                                                <div class="font-semibold text-base-content">{{ lot.source_label }}</div>
                                                <div class="text-[11px] text-base-content/65">Received {{ lot.received_at }}</div>
                                            </div>
                                            <div class="text-right">
                                                <div class="font-bold text-primary">{{ lot.remaining_qty }} left</div>
                                                <div class="text-[11px] text-base-content/75">@ {{ formatCurrency(lot.unit_cost) }}</div>
                                            </div>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>

            <div v-if="plants.links?.length > 3" class="mt-4 flex flex-wrap items-center justify-between gap-2 pt-3 border-t border-primary/15">
                <div class="text-xs text-base-content/65">Showing {{ plants.from }}–{{ plants.to }} of {{ plants.total }}</div>
                <div class="join flex-wrap">
                    <template v-for="link in plants.links" :key="link.label">
                        <Link
                            v-if="link.url"
                            :href="link.url"
                            :class="['btn btn-xs join-item', link.active ? 'btn-primary' : 'btn-ghost bg-base-200']"
                            v-html="link.label"
                        />
                    </template>
                </div>
            </div>
        </Card>
        </template>

        <div v-if="showPlantModal" class="modal modal-open modal-bottom sm:modal-middle">
            <div class="modal-box max-w-lg max-h-[90dvh] overflow-y-auto bg-base-100 text-base-content border border-primary/25 space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="font-display text-base uppercase text-primary">
                        {{ editingPlantId ? 'Edit Plant' : 'Add New Plant' }}
                    </h3>
                    <button type="button" class="btn btn-ghost btn-xs btn-square" @click="showPlantModal = false">
                        <X class="w-4 h-4" />
                    </button>
                </div>

                <form class="space-y-3" @submit.prevent="submitPlant">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <fieldset class="fieldset sm:col-span-2">
                            <legend class="fieldset-legend text-xs font-semibold">Plant Name</legend>
                            <Input v-model="plantForm.name" required />
                            <p v-if="plantForm.errors.name" class="mt-1 text-xs font-medium text-error">{{ plantForm.errors.name }}</p>
                            <div
                                v-if="selectedCatalogSuggestion"
                                class="mt-1.5 flex items-center justify-between rounded-box border border-primary/30 bg-primary/10 px-2.5 py-1.5 text-xs"
                            >
                                <span>
                                    Linked from <strong>{{ selectedCatalogSuggestion.supplier_name }}</strong> ({{ formatCurrency(selectedCatalogSuggestion.unit_price) }})
                                </span>
                                <button type="button" class="btn btn-ghost btn-xs" @click="clearCatalogSuggestion">Clear</button>
                            </div>
                            <div
                                v-else-if="matchingCatalogSuggestions.length > 0"
                                class="mt-1.5 rounded-box border border-base-300 bg-base-200 p-2 space-y-1"
                            >
                                <div class="text-[11px] font-semibold uppercase tracking-wider text-base-content/65">
                                    Suggestions from Supplier Catalogs
                                </div>
                                <button
                                    v-for="s in matchingCatalogSuggestions"
                                    :key="s.id"
                                    type="button"
                                    class="w-full flex items-center justify-between rounded-box bg-base-100 hover:bg-primary/10 border border-base-300 px-2.5 py-1.5 text-xs text-left cursor-pointer"
                                    @click="applyCatalogSuggestion(s)"
                                >
                                    <span>
                                        <strong>{{ s.suggested_plant_name }}</strong>
                                        <span class="text-base-content/65"> · {{ s.supplier_name }}</span>
                                    </span>
                                    <span class="font-semibold text-primary">{{ formatCurrency(s.unit_price) }}</span>
                                </button>
                            </div>
                        </fieldset>
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Classification</legend>
                            <select v-model="plantForm.classification_id" required class="select w-full bg-base-100 border-primary/30">
                                <option v-for="c in classifications" :key="c.id" :value="c.id">{{ c.name }}</option>
                            </select>
                        </fieldset>
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Size</legend>
                            <select v-model="plantForm.size" class="select w-full bg-base-100 border-primary/30">
                                <option v-for="sz in plantSizes" :key="sz" :value="sz">{{ sz }}</option>
                                <option value="">No Size / N/A</option>
                            </select>
                        </fieldset>
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Retail Price</legend>
                            <Input v-model.number="plantForm.price" type="number" step="0.01" min="0" required />
                        </fieldset>
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Cost Price</legend>
                            <Input v-model.number="plantForm.cost_price" type="number" step="0.01" min="0" />
                        </fieldset>
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Pickup / Reseller Price</legend>
                            <Input v-model.number="plantForm.pickup_price" type="number" step="0.01" min="0" />
                        </fieldset>
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Discounted Price</legend>
                            <Input v-model.number="plantForm.discounted_price" type="number" step="0.01" min="0" />
                        </fieldset>
                        <fieldset v-if="editingPlantId" class="fieldset sm:col-span-2">
                            <legend class="fieldset-legend text-xs font-semibold">Stock Quantity</legend>
                            <Input v-model.number="plantForm.stock_quantity" type="number" min="0" required />
                        </fieldset>
                        <div
                            v-else
                            role="alert"
                            class="alert alert-info alert-soft text-xs py-2 sm:col-span-2"
                        >
                            <Info class="w-4 h-4 shrink-0" />
                            <span>
                                New plants start at <strong>0 stock</strong>. Use <strong>Restock</strong> or <strong>Bulk Restock</strong> after saving to add stock with its supplier and unit cost.
                            </span>
                        </div>
                    </div>

                    <div class="modal-action">
                        <Button variant="outline" @click="showPlantModal = false">Cancel</Button>
                        <Button type="submit" :disabled="plantForm.processing">
                            {{ plantForm.processing ? 'Saving...' : 'Save Plant' }}
                        </Button>
                    </div>
                </form>
            </div>
            <div class="modal-backdrop" @click="showPlantModal = false" />
        </div>

        <div v-if="restockPlant" class="modal modal-open modal-bottom sm:modal-middle">
            <div class="modal-box max-w-md max-h-[90dvh] overflow-y-auto bg-base-100 text-base-content border border-primary/25 space-y-4">
                <h3 class="font-display text-base uppercase text-primary">Restock {{ restockPlant.name }}</h3>
                <form class="space-y-3" @submit.prevent="submitRestock">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">
                                Quantity (Current: {{ restockPlant.stock_quantity }})
                            </legend>
                            <Input v-model.number="restockForm.quantity" type="number" min="1" required />
                        </fieldset>
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Updated Unit Cost</legend>
                            <Input v-model.number="restockForm.cost_price" type="number" step="0.01" min="0" />
                        </fieldset>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Restock Date</legend>
                            <Input v-model="restockForm.restocked_at" type="date" required />
                        </fieldset>
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Supplier</legend>
                            <select
                                v-model="restockForm.supplier_id"
                                class="select w-full bg-base-100 border-primary/30"
                                @change="onSingleSupplierChange"
                            >
                                <option value="">Custom / Walk-in</option>
                                <option v-for="s in suppliers" :key="s.id" :value="s.id">
                                    {{ s.name }}
                                    <template v-if="s.prices?.[String(restockPlant.id)] !== undefined">
                                        ({{ formatCurrency(s.prices[String(restockPlant.id)]) }})
                                    </template>
                                </option>
                            </select>
                        </fieldset>
                    </div>

                    <div v-if="isSingleRestockPastDate" role="alert" class="alert alert-warning alert-soft text-xs py-2">
                        <AlertTriangle class="w-4 h-4 shrink-0" />
                        <span>Past date selected. Uncheck below if already counted or sold.</span>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <fieldset v-if="!restockForm.supplier_id" class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Source (optional)</legend>
                            <Input v-model="restockForm.source" placeholder="e.g. Walk-in" />
                        </fieldset>
                        <fieldset :class="['fieldset', restockForm.supplier_id ? 'sm:col-span-2' : '']">
                            <legend class="fieldset-legend text-xs font-semibold">Notes (optional)</legend>
                            <Input v-model="restockForm.notes" placeholder="Optional note" />
                        </fieldset>
                    </div>

                    <label class="flex items-start gap-2.5 rounded-box border border-base-300 bg-base-200 px-3 py-2 cursor-pointer">
                        <input
                            v-model="restockForm.stock_applied"
                            type="checkbox"
                            class="checkbox checkbox-primary checkbox-sm mt-0.5"
                        />
                        <span class="text-xs leading-snug">
                            <span class="block font-semibold text-base-content">Also add quantity to current stock</span>
                            <span class="block text-base-content/70">Uncheck for past history-only entry.</span>
                        </span>
                    </label>

                    <label
                        v-if="restockForm.supplier_id && restockForm.stock_applied && !isSingleRestockPastDate"
                        class="flex items-start gap-2.5 rounded-box border border-primary/30 bg-primary/5 px-3 py-2 cursor-pointer"
                    >
                        <input
                            v-model="restockForm.update_supplier_prices"
                            type="checkbox"
                            class="checkbox checkbox-primary checkbox-sm mt-0.5"
                        />
                        <span class="text-xs leading-snug">
                            <span class="block font-semibold text-base-content">Save price to {{ selectedSingleSupplier?.name }}'s pricelist</span>
                        </span>
                    </label>

                    <div class="modal-action">
                        <Button variant="outline" @click="restockPlant = null">Cancel</Button>
                        <Button type="submit" :disabled="restockForm.processing">
                            {{ restockForm.stock_applied ? 'Add Stock' : 'Log Past Restock' }}
                        </Button>
                    </div>
                </form>
            </div>
            <div class="modal-backdrop" @click="restockPlant = null" />
        </div>

        <div v-if="lossPlant" class="modal modal-open modal-bottom sm:modal-middle">
            <div class="modal-box max-w-md max-h-[90dvh] overflow-y-auto bg-base-100 text-base-content border border-error/30 space-y-4">
                <div class="flex items-start justify-between gap-2">
                    <div>
                        <h3 class="font-display text-base uppercase text-error">Record Loss · {{ lossPlant.name }}</h3>
                        <p class="text-xs text-base-content/65">
                            Current stock: <strong>{{ lossPlant.stock_quantity }}</strong>
                            <span v-if="lossPlant.size"> · {{ lossPlant.size }}</span>
                        </p>
                    </div>
                    <button type="button" class="btn btn-ghost btn-xs btn-square" @click="lossPlant = null">
                        <X class="w-4 h-4" />
                    </button>
                </div>

                <form class="space-y-3" @submit.prevent="submitRecordLoss">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Dead Qty</legend>
                            <Input
                                v-model.number="lossForm.quantity"
                                type="number"
                                min="1"
                                :max="lossForm.stock_applied ? Math.max(1, lossPlant.stock_quantity) : undefined"
                                required
                            />
                            <p v-if="lossForm.errors.quantity" class="mt-1 text-xs text-error">{{ lossForm.errors.quantity }}</p>
                        </fieldset>
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Date</legend>
                            <Input v-model="lossForm.lost_at" type="date" required />
                        </fieldset>
                    </div>

                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Where It Died</legend>
                        <div class="grid grid-cols-2 gap-1.5 p-1 rounded-box bg-base-200 border border-base-300">
                            <button
                                type="button"
                                :class="['btn btn-xs sm:btn-sm gap-1.5', lossForm.location === 'nursery' ? 'btn-primary' : 'btn-ghost text-base-content/75']"
                                @click="lossForm.location = 'nursery'; lossForm.delivery_id = ''"
                            >
                                <Sprout class="w-3.5 h-3.5" />
                                Nursery
                            </button>
                            <button
                                type="button"
                                :class="['btn btn-xs sm:btn-sm gap-1.5', lossForm.location === 'delivery' ? 'btn-warning' : 'btn-ghost text-base-content/75']"
                                @click="lossForm.location = 'delivery'"
                            >
                                <Truck class="w-3.5 h-3.5" />
                                Delivery
                            </button>
                        </div>
                    </fieldset>

                    <fieldset v-if="lossForm.location === 'delivery'" class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Delivery Trip (optional)</legend>
                        <select v-model="lossForm.delivery_id" class="select select-sm w-full bg-base-100 border-primary/30">
                            <option value="">Not linked to a specific trip</option>
                            <option v-for="t in deliveryTripOptions" :key="t.id" :value="String(t.id)">
                                {{ t.label }}
                            </option>
                        </select>
                        <p class="mt-1 text-[11px] text-base-content/65">
                            Subtracted from Net Profit without reducing staff commissions.
                        </p>
                    </fieldset>

                    <fieldset v-if="lossForm.stock_applied && lossPlant.stock_lots?.length > 1" class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Supplier Batch (optional)</legend>
                        <select v-model="lossForm.stock_lot_id" class="select select-sm w-full bg-base-100 border-primary/30">
                            <option value="">Auto — Oldest batch first (FIFO)</option>
                            <option v-for="lot in lossPlant.stock_lots" :key="lot.id" :value="String(lot.id)">
                                {{ lot.source_label }} ({{ lot.remaining_qty }} left @ {{ formatCurrency(lot.unit_cost) }})
                            </option>
                        </select>
                    </fieldset>

                    <fieldset v-if="!lossForm.stock_applied" class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Unit Cost (₱)</legend>
                        <Input v-model.number="lossForm.unit_cost" type="number" step="0.01" min="0" />
                    </fieldset>

                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Notes (optional)</legend>
                        <Input v-model="lossForm.notes" placeholder="Optional note" />
                    </fieldset>

                    <label class="flex items-start gap-2.5 rounded-box border border-base-300 bg-base-200 px-3 py-2 cursor-pointer">
                        <input
                            v-model="lossForm.stock_applied"
                            type="checkbox"
                            class="checkbox checkbox-primary checkbox-sm mt-0.5"
                            :disabled="lossPlant.stock_quantity <= 0"
                        />
                        <span class="text-xs leading-snug">
                            <span class="block font-semibold text-base-content">Also subtract quantity from current stock</span>
                            <span v-if="lossPlant.stock_quantity <= 0" class="block text-warning">
                                Current stock is 0 — saving as past history only.
                            </span>
                            <span v-else class="block text-base-content/70">Uncheck for past history-only entry.</span>
                        </span>
                    </label>

                    <p v-if="lossForm.errors.items" class="text-xs text-error">{{ lossForm.errors.items }}</p>

                    <div class="modal-action">
                        <Button variant="outline" @click="lossPlant = null">Cancel</Button>
                        <Button type="submit" variant="destructive" :disabled="lossForm.processing">
                            {{ lossForm.stock_applied ? 'Record Loss' : 'Log Past Loss' }}
                        </Button>
                    </div>
                </form>
            </div>
            <div class="modal-backdrop" @click="lossPlant = null" />
        </div>

        <div v-if="showClassModal" class="modal modal-open modal-bottom sm:modal-middle">
            <div class="modal-box max-w-sm max-h-[90dvh] overflow-y-auto bg-base-100 text-base-content border border-primary/25 space-y-4">
                <h3 class="font-display text-base uppercase text-primary">New Classification</h3>
                <form class="space-y-4" @submit.prevent="submitClassification">
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Name</legend>
                        <Input v-model="classForm.name" placeholder="e.g. Herbs" required />
                        <p v-if="classForm.errors.name" class="mt-1 text-xs text-error">{{ classForm.errors.name }}</p>
                    </fieldset>
                    <div class="modal-action">
                        <Button variant="outline" @click="showClassModal = false">Cancel</Button>
                        <Button type="submit" :disabled="classForm.processing">Create</Button>
                    </div>
                </form>
            </div>
            <div class="modal-backdrop" @click="showClassModal = false" />
        </div>
    </AppLayout>
</template>
