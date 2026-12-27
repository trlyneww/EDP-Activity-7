<script setup>
import { computed, onMounted, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import Input from '@/Components/ui/Input.vue';
import CompactStatStrip from '@/Components/ui/CompactStatStrip.vue';
import { formatCompactCurrency } from '@/lib/formatters';
import { plantSizeBadgeClass } from '@/lib/plantSize';
import { useConfirm } from '@/composables/useConfirm';
import {
    ArrowLeft,
    BookOpen,
    ChevronDown,
    ChevronRight,
    ClipboardList,
    Edit3,
    MapPin,
    Phone,
    Plus,
    Save,
    Search,
    Trash2,
    X,
} from 'lucide-vue-next';

const props = defineProps({
    supplier: { type: Object, required: true },
    pricelistRows: { type: Array, required: true },
    catalogItems: { type: Array, default: () => [] },
    classifications: { type: Array, required: true },
    history: { type: Array, required: true },
});

const { confirmAction } = useConfirm();

const showPricelistModal = ref(false);
const pricelistModalTab = ref('matched');

onMounted(() => {
    try {
        const params = new URLSearchParams(window.location.search);
        if (params.get('open') === 'pricelist') {
            showPricelistModal.value = true;
        }
    } catch {
        // Ignore URL parsing issues
    }
});

const openPricelistModal = (tab = 'matched') => {
    pricelistModalTab.value = tab;
    showPricelistModal.value = true;
};

const buildInitialPriceMap = () => {
    const map = {};
    for (const row of props.pricelistRows) {
        map[row.plant_id] = row.unit_price !== null && row.unit_price !== undefined ? String(row.unit_price) : '';
    }
    return map;
};

const initialPrices = ref(buildInitialPriceMap());
const draftPrices = ref(buildInitialPriceMap());

const priceSearch = ref('');
const classificationFilter = ref('');
const priceModeFilter = ref('all');
const savingPricelist = ref(false);

const catalogFilter = ref('');
const catalogForm = useForm({
    name: '',
    size: 'XL',
    unit_price: '',
});

const filteredCatalogItems = computed(() => {
    const q = catalogFilter.value.trim().toLowerCase();
    if (!q) return props.catalogItems;
    return props.catalogItems.filter(
        (item) =>
            item.name.toLowerCase().includes(q) ||
            (item.size ?? '').toLowerCase().includes(q),
    );
});

const submitCatalogItem = () => {
    if (!catalogForm.name.trim() || catalogForm.unit_price === '') return;
    catalogForm.post(`/suppliers/${props.supplier.id}/catalog-items`, {
        preserveScroll: true,
        onSuccess: () => {
            catalogForm.name = '';
            catalogForm.unit_price = '';
        },
    });
};

const deleteCatalogItem = async (item) => {
    const label = item.size ? `${item.name} (${item.size})` : item.name;
    const ok = await confirmAction({
        title: 'Remove Catalog Offering?',
        message: `Remove '${label}' from ${props.supplier.name}'s supplier catalog?`,
        confirmText: 'Remove',
        cancelText: 'Cancel',
        variant: 'destructive',
    });
    if (!ok) return;

    router.delete(`/suppliers/${props.supplier.id}/catalog-items/${item.id}`, {
        preserveScroll: true,
    });
};

const historyTypeFilter = ref('all');
const historySearch = ref('');
const expandedHistoryUid = ref(null);

const showEditModal = ref(false);
const editForm = useForm({
    name: props.supplier.name,
    contact_no: props.supplier.contact_no ?? '',
    location: props.supplier.location ?? '',
    status: props.supplier.status ?? 'active',
    notes: props.supplier.notes ?? '',
});

const openEdit = () => {
    editForm.name = props.supplier.name;
    editForm.contact_no = props.supplier.contact_no ?? '';
    editForm.location = props.supplier.location ?? '';
    editForm.status = props.supplier.status ?? 'active';
    editForm.notes = props.supplier.notes ?? '';
    showEditModal.value = true;
};

const submitEdit = async () => {
    const ok = await confirmAction({
        title: 'Update Supplier?',
        message: `Save changes to '${editForm.name}'?`,
        confirmText: 'Proceed',
        cancelText: 'No',
    });
    if (!ok) return;

    editForm
        .transform((d) => ({
            ...d,
            contact_no: d.contact_no?.trim() || null,
            location: d.location?.trim() || null,
            notes: d.notes?.trim() || null,
        }))
        .put(`/suppliers/${props.supplier.id}`, {
            preserveScroll: true,
            onSuccess: () => {
                showEditModal.value = false;
            },
        });
};

const changedEntries = computed(() => {
    const changed = [];
    for (const row of props.pricelistRows) {
        const pid = row.plant_id;
        const orig = initialPrices.value[pid] ?? '';
        const curr = String(draftPrices.value[pid] ?? '').trim();
        if (orig !== curr) {
            changed.push({
                plant_id: pid,
                unit_price: curr === '' ? null : Number(curr),
            });
        }
    }
    return changed;
});

const filteredPricelistRows = computed(() => {
    const q = priceSearch.value.trim().toLowerCase();
    const classId = classificationFilter.value ? Number(classificationFilter.value) : null;

    return props.pricelistRows.filter((row) => {
        if (classId && Number(row.classification_id) !== classId) {
            return false;
        }
        const currentVal = String(draftPrices.value[row.plant_id] ?? '').trim();
        if (priceModeFilter.value === 'priced' && currentVal === '') {
            return false;
        }
        if (priceModeFilter.value === 'unpriced' && currentVal !== '') {
            return false;
        }
        if (q !== '') {
            const matchName = row.name.toLowerCase().includes(q);
            const matchClass = (row.classification_name ?? '').toLowerCase().includes(q);
            const matchSize = (row.size ?? '').toLowerCase().includes(q);
            if (!matchName && !matchClass && !matchSize) {
                return false;
            }
        }
        return true;
    });
});

const clearPlantPrice = (plantId) => {
    draftPrices.value[plantId] = '';
};

const savePricelist = async () => {
    const payloadPrices = changedEntries.value.length > 0
        ? changedEntries.value
        : props.pricelistRows.map((row) => ({
              plant_id: row.plant_id,
              unit_price: String(draftPrices.value[row.plant_id] ?? '').trim() === ''
                  ? null
                  : Number(draftPrices.value[row.plant_id]),
          }));

    const ok = await confirmAction({
        title: 'Save Supplier Pricelist?',
        message: `Save ${changedEntries.value.length} updated plant price(s) for '${props.supplier.name}'?`,
        confirmText: 'Save Pricelist',
        cancelText: 'Cancel',
    });
    if (!ok) return;

    savingPricelist.value = true;
    router.put(
        `/suppliers/${props.supplier.id}/pricelist`,
        { prices: payloadPrices },
        {
            preserveScroll: true,
            onSuccess: () => {
                initialPrices.value = buildInitialPriceMap();
                draftPrices.value = buildInitialPriceMap();
            },
            onFinish: () => {
                savingPricelist.value = false;
            },
        },
    );
};

const filteredHistory = computed(() => {
    const q = historySearch.value.trim().toLowerCase();
    return props.history.filter((entry) => {
        if (historyTypeFilter.value !== 'all' && entry.type !== historyTypeFilter.value) {
            return false;
        }
        if (q === '') return true;
        if ((entry.date ?? '').toLowerCase().includes(q)) return true;
        if ((entry.reference ?? '').toLowerCase().includes(q)) return true;
        if ((entry.notes ?? '').toLowerCase().includes(q)) return true;
        return (entry.items ?? []).some((item) => (item.plant_name ?? '').toLowerCase().includes(q));
    });
});

const formatCurrency = (value) =>
    value === null || value === undefined
        ? '—'
        : new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value));

const supplierDetailStats = computed(() => [
    {
        label: 'Matched Nursery Plants',
        mobileLabel: 'Matched',
        value: props.supplier.priced_plants_count,
        valueClass: 'text-primary',
        desc: `+ ${props.supplier.catalog_items_count ?? 0} extra sizes / unlisted`,
    },
    {
        label: 'Inventory Restocks',
        mobileLabel: 'Restocks',
        value: formatCurrency(props.supplier.restock_spend),
        mobileValue: formatCompactCurrency(props.supplier.restock_spend),
        desc: `${props.supplier.restocks_count} batch(es)`,
        title: formatCurrency(props.supplier.restock_spend),
    },
    {
        label: 'Delivery Sourcing',
        mobileLabel: 'Sourcing',
        value: formatCurrency(props.supplier.sourcing_spend),
        mobileValue: formatCompactCurrency(props.supplier.sourcing_spend),
        valueClass: 'text-warning',
        desc: `${props.supplier.sourcing_trips_count} trip(s)`,
        title: formatCurrency(props.supplier.sourcing_spend),
    },
    {
        label: 'Combined Total Spend',
        mobileLabel: 'Total',
        value: formatCurrency(props.supplier.total_spend),
        mobileValue: formatCompactCurrency(props.supplier.total_spend),
        valueClass: 'text-success',
        title: formatCurrency(props.supplier.total_spend),
    },
]);
</script>

<template>
    <Head :title="`Supplier · ${supplier.name}`" />

    <AppLayout>
        <template #header>
            <div class="flex items-center gap-2 min-w-0">
                <Link href="/suppliers" class="btn btn-ghost btn-sm btn-square shrink-0" title="Back to Suppliers">
                    <ArrowLeft class="w-4 h-4" />
                </Link>
                <h1 class="font-display text-base sm:text-lg uppercase text-primary truncate">{{ supplier.name }}</h1>
            </div>
        </template>

        <template #actions>
            <div class="flex flex-wrap items-center justify-between gap-3 w-full">
                <div class="flex flex-wrap items-center gap-2 text-xs text-base-content/70 min-w-0">
                    <Badge :variant="supplier.status === 'active' ? 'success' : 'default'">
                        {{ supplier.status }}
                    </Badge>
                    <span v-if="supplier.contact_no" class="inline-flex items-center gap-1">
                        <Phone class="w-3 h-3" /> {{ supplier.contact_no }}
                    </span>
                    <span v-if="supplier.location" class="inline-flex items-center gap-1">
                        <MapPin class="w-3 h-3" /> {{ supplier.location }}
                    </span>
                    <span v-if="supplier.notes" class="truncate">· {{ supplier.notes }}</span>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <Button size="sm" @click="openPricelistModal('matched')">
                        <BookOpen class="w-4 h-4" />
                        Open Pricelist
                        <span class="badge badge-xs bg-base-100 text-primary border-none font-bold">
                            {{ supplier.priced_plants_count + (supplier.catalog_items_count ?? 0) }}
                        </span>
                    </Button>

                    <Button size="sm" variant="outline" @click="openEdit">
                        <Edit3 class="w-4 h-4" />
                        Edit Info
                    </Button>
                </div>
            </div>
        </template>

        <CompactStatStrip :items="supplierDetailStats" />

        <Card>
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div class="space-y-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <BookOpen class="w-4 h-4 text-primary" />
                        <h2 class="font-display text-sm uppercase text-primary">Supplier Pricelist</h2>
                    </div>
                    <p class="text-xs text-base-content/75">
                        <strong>{{ supplier.priced_plants_count }}</strong> matched nursery plant(s) and
                        <strong>{{ supplier.catalog_items_count ?? 0 }}</strong> extra sizes / unlisted varieties saved for {{ supplier.name }}.
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <Button size="sm" @click="openPricelistModal('matched')">
                        <BookOpen class="w-4 h-4" />
                        Edit Matched Prices ({{ supplier.priced_plants_count }})
                    </Button>
                    <Button size="sm" variant="outline" @click="openPricelistModal('catalog')">
                        Extra Sizes &amp; Unlisted ({{ supplier.catalog_items_count ?? 0 }})
                    </Button>
                </div>
            </div>
        </Card>

        <Card>
            <template #header>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 class="font-display text-sm uppercase text-primary">Unified Purchase History</h2>
                        <p class="text-xs text-base-content/70">
                            Shows both regular nursery restocks and direct delivery sourcing purchases from {{ supplier.name }}.
                        </p>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <div class="join">
                            <button
                                type="button"
                                :class="['btn btn-xs join-item', historyTypeFilter === 'all' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                                @click="historyTypeFilter = 'all'"
                            >
                                All
                            </button>
                            <button
                                type="button"
                                :class="['btn btn-xs join-item', historyTypeFilter === 'restock' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                                @click="historyTypeFilter = 'restock'"
                            >
                                Inventory Restocks
                            </button>
                            <button
                                type="button"
                                :class="['btn btn-xs join-item', historyTypeFilter === 'delivery_sourcing' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                                @click="historyTypeFilter = 'delivery_sourcing'"
                            >
                                Delivery Sourcing
                            </button>
                        </div>

                        <label class="input input-sm bg-base-100 border-primary/30 flex items-center gap-2 w-56">
                            <Search class="w-3.5 h-3.5 text-base-content/50" />
                            <input
                                v-model="historySearch"
                                type="search"
                                placeholder="Search date, ref, plant..."
                                class="grow"
                            />
                        </label>
                    </div>
                </div>
            </template>

            <div v-if="filteredHistory.length === 0" class="py-10 text-center text-xs text-base-content/60">
                No purchase records found for this supplier yet.
            </div>

            <div v-else class="overflow-x-auto">
                <table class="table table-sm table-zebra">
                    <thead>
                        <tr class="text-xs uppercase tracking-wider text-base-content/70">
                            <th>Reference</th>
                            <th>Date</th>
                            <th>Type</th>
                            <th>Status</th>
                            <th class="text-center">Units</th>
                            <th class="text-right">Total Cost</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template v-for="entry in filteredHistory" :key="entry.uid">
                            <tr>
                                <td class="whitespace-nowrap">
                                    <button
                                        type="button"
                                        class="inline-flex items-center gap-1 font-semibold text-primary hover:underline cursor-pointer"
                                        @click="expandedHistoryUid = expandedHistoryUid === entry.uid ? null : entry.uid"
                                    >
                                        <ChevronDown v-if="expandedHistoryUid === entry.uid" class="w-3.5 h-3.5" />
                                        <ChevronRight v-else class="w-3.5 h-3.5" />
                                        {{ entry.reference }}
                                    </button>
                                </td>
                                <td class="whitespace-nowrap font-semibold">{{ entry.date }}</td>
                                <td class="whitespace-nowrap">
                                    <Badge :variant="entry.type === 'restock' ? 'primary' : 'warning'">
                                        {{ entry.type === 'restock' ? 'Inventory Restock' : 'Delivery Sourcing' }}
                                    </Badge>
                                </td>
                                <td class="text-xs text-base-content/75">{{ entry.status }}</td>
                                <td class="text-center font-semibold">{{ entry.total_units }}</td>
                                <td class="text-right font-semibold text-base-content">{{ formatCurrency(entry.total_cost) }}</td>
                            </tr>
                            <tr v-if="expandedHistoryUid === entry.uid" class="bg-base-200/80">
                                <td colspan="6" class="p-4">
                                    <div v-if="entry.notes" class="text-xs text-base-content/75 mb-2">
                                        Notes: {{ entry.notes }}
                                    </div>
                                    <div class="overflow-x-auto rounded-box border border-base-300 bg-base-100">
                                        <table class="table table-xs">
                                            <thead>
                                                <tr class="text-[11px] uppercase tracking-wider text-base-content/65">
                                                    <th>Plant</th>
                                                    <th>Classification</th>
                                                    <th class="text-right">Qty</th>
                                                    <th class="text-right">Unit Cost</th>
                                                    <th class="text-right">Line Total</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <tr v-for="item in entry.items" :key="item.id">
                                                    <td class="font-semibold">
                                                        <span>{{ item.plant_name }}</span>
                                                        <span v-if="item.plant_size" :class="['ml-1.5', plantSizeBadgeClass(item.plant_size)]">{{ item.plant_size }}</span>
                                                    </td>
                                                    <td class="text-base-content/70">{{ item.classification_name }}</td>
                                                    <td class="text-right font-semibold">{{ item.quantity }}</td>
                                                    <td class="text-right">{{ formatCurrency(item.unit_cost) }}</td>
                                                    <td class="text-right font-semibold">{{ formatCurrency(item.line_total) }}</td>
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

        <div v-if="showPricelistModal" class="modal modal-open">
            <div class="modal-box max-w-5xl w-11/12 bg-base-100 text-base-content border border-primary/25 p-0 overflow-hidden flex flex-col max-h-[90vh]">
                <div class="px-5 py-4 border-b border-base-300 bg-base-100 flex flex-wrap items-center justify-between gap-3 shrink-0">
                    <div class="flex flex-wrap items-center gap-3">
                        <h3 class="font-display text-base uppercase text-primary">{{ supplier.name }} · Pricelist</h3>
                        <div class="join">
                            <button
                                type="button"
                                :class="['btn btn-xs join-item gap-1', pricelistModalTab === 'matched' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                                @click="pricelistModalTab = 'matched'"
                            >
                                Matched Nursery Plants
                                <span class="badge badge-xs">{{ supplier.priced_plants_count }}</span>
                            </button>
                            <button
                                type="button"
                                :class="['btn btn-xs join-item gap-1', pricelistModalTab === 'catalog' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                                @click="pricelistModalTab = 'catalog'"
                            >
                                Extra Sizes &amp; Unlisted
                                <span class="badge badge-xs">{{ catalogItems.length }}</span>
                            </button>
                        </div>
                    </div>

                    <div class="flex items-center gap-2">
                        <Badge v-if="pricelistModalTab === 'matched' && changedEntries.length > 0" variant="warning">
                            {{ changedEntries.length }} unsaved
                        </Badge>
                        <Button
                            v-if="pricelistModalTab === 'matched'"
                            size="xs"
                            :disabled="savingPricelist"
                            @click="savePricelist"
                        >
                            <Save class="w-3.5 h-3.5" />
                            {{ savingPricelist ? 'Saving...' : 'Save Pricelist' }}
                        </Button>
                        <button
                            type="button"
                            class="btn btn-ghost btn-xs btn-square"
                            title="Close"
                            @click="showPricelistModal = false"
                        >
                            <X class="w-4 h-4" />
                        </button>
                    </div>
                </div>

                <div class="p-5 overflow-y-auto flex-1 space-y-4">
                    <template v-if="pricelistModalTab === 'matched'">
                        <div class="flex flex-wrap items-center gap-2.5">
                            <label class="input input-sm bg-base-100 border-primary/30 flex items-center gap-2 flex-1 min-w-52">
                                <Search class="w-3.5 h-3.5 text-base-content/50" />
                                <input
                                    v-model="priceSearch"
                                    type="search"
                                    placeholder="Search plant or classification..."
                                    class="grow"
                                />
                            </label>

                            <select v-model="classificationFilter" class="select select-sm bg-base-100 border-primary/30 w-auto">
                                <option value="">All Classifications</option>
                                <option v-for="c in classifications" :key="c.id" :value="c.id">{{ c.name }}</option>
                            </select>

                            <div class="join">
                                <button
                                    type="button"
                                    :class="['btn btn-xs join-item', priceModeFilter === 'all' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                                    @click="priceModeFilter = 'all'"
                                >
                                    All Plants
                                </button>
                                <button
                                    type="button"
                                    :class="['btn btn-xs join-item', priceModeFilter === 'priced' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                                    @click="priceModeFilter = 'priced'"
                                >
                                    Priced Only
                                </button>
                                <button
                                    type="button"
                                    :class="['btn btn-xs join-item', priceModeFilter === 'unpriced' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                                    @click="priceModeFilter = 'unpriced'"
                                >
                                    Unpriced
                                </button>
                            </div>
                        </div>

                        <div class="max-h-[55vh] overflow-y-auto rounded-box border border-base-300">
                            <table class="table table-sm table-zebra table-pin-rows">
                                <thead>
                                    <tr class="text-xs uppercase tracking-wider bg-base-200 text-base-content/75">
                                        <th>Plant</th>
                                        <th>Classification</th>
                                        <th class="text-right">Retail Price</th>
                                        <th class="text-right">Current Nursery Cost</th>
                                        <th class="text-right w-44">Supplier Price (₱)</th>
                                        <th class="text-right w-12">Clear</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-if="filteredPricelistRows.length === 0">
                                        <td colspan="6" class="py-8 text-center text-xs text-base-content/60">
                                            No plants match the current filter.
                                        </td>
                                    </tr>
                                    <tr v-for="row in filteredPricelistRows" :key="row.plant_id">
                                        <td class="font-semibold text-base-content">
                                            <span>{{ row.name }}</span>
                                            <span v-if="row.size" :class="['ml-1.5', plantSizeBadgeClass(row.size)]">{{ row.size }}</span>
                                            <span
                                                v-if="(initialPrices[row.plant_id] ?? '') !== String(draftPrices[row.plant_id] ?? '').trim()"
                                                class="ml-1 badge badge-warning badge-xs font-semibold"
                                            >
                                                edited
                                            </span>
                                        </td>
                                        <td class="text-xs text-base-content/70">{{ row.classification_name }}</td>
                                        <td class="text-right text-xs text-base-content/80">{{ formatCurrency(row.price) }}</td>
                                        <td class="text-right text-xs text-base-content/70">{{ formatCurrency(row.cost_price) }}</td>
                                        <td class="text-right">
                                            <input
                                                v-model="draftPrices[row.plant_id]"
                                                type="number"
                                                step="0.01"
                                                min="0"
                                                placeholder="Not set"
                                                class="input input-xs w-36 text-right bg-base-100 border-primary/35 font-semibold"
                                            />
                                        </td>
                                        <td class="text-right">
                                            <button
                                                v-if="String(draftPrices[row.plant_id] ?? '').trim() !== ''"
                                                type="button"
                                                class="btn btn-ghost btn-xs btn-square text-base-content/60 hover:text-error"
                                                title="Clear supplier price"
                                                @click="clearPlantPrice(row.plant_id)"
                                            >
                                                <X class="w-3.5 h-3.5" />
                                            </button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </template>

                    <template v-else>
                        <form class="grid grid-cols-1 sm:grid-cols-12 gap-2.5 items-end rounded-box border border-base-300 bg-base-200 p-3" @submit.prevent="submitCatalogItem">
                            <fieldset class="fieldset sm:col-span-5">
                                <legend class="fieldset-legend text-xs font-semibold">Variety Name</legend>
                                <input
                                    v-model="catalogForm.name"
                                    type="text"
                                    required
                                    placeholder="e.g. Chocanan Mango"
                                    class="input input-sm w-full bg-base-100 border-primary/30"
                                />
                            </fieldset>
                            <fieldset class="fieldset sm:col-span-3">
                                <legend class="fieldset-legend text-xs font-semibold">Size (optional)</legend>
                                <input
                                    v-model="catalogForm.size"
                                    type="text"
                                    list="supplier-size-options"
                                    placeholder="Medium, XL, Super..."
                                    class="input input-sm w-full bg-base-100 border-primary/30"
                                />
                                <datalist id="supplier-size-options">
                                    <option value="Small" />
                                    <option value="Medium" />
                                    <option value="XL" />
                                    <option value="Super" />
                                    <option value="Blue Drum" />
                                </datalist>
                            </fieldset>
                            <fieldset class="fieldset sm:col-span-2">
                                <legend class="fieldset-legend text-xs font-semibold">Price (₱)</legend>
                                <input
                                    v-model="catalogForm.unit_price"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    required
                                    placeholder="0.00"
                                    class="input input-sm w-full bg-base-100 border-primary/30"
                                />
                            </fieldset>
                            <div class="sm:col-span-2">
                                <Button type="submit" size="sm" class="w-full" :disabled="catalogForm.processing">
                                    <Plus class="w-4 h-4" />
                                    Add
                                </Button>
                            </div>
                        </form>

                        <label class="input input-sm bg-base-100 border-primary/30 flex items-center gap-2 w-full sm:w-72">
                            <Search class="w-3.5 h-3.5 text-base-content/50" />
                            <input
                                v-model="catalogFilter"
                                type="search"
                                placeholder="Search extra sizes or unlisted..."
                                class="grow"
                            />
                        </label>

                        <div class="max-h-[45vh] overflow-y-auto rounded-box border border-base-300">
                            <table class="table table-sm table-zebra table-pin-rows">
                                <thead>
                                    <tr class="text-xs uppercase tracking-wider bg-base-200 text-base-content/75">
                                        <th>Variety Name</th>
                                        <th>Size</th>
                                        <th class="text-right">Supplier Price</th>
                                        <th class="text-right w-14">Remove</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-if="filteredCatalogItems.length === 0">
                                        <td colspan="4" class="py-8 text-center text-xs text-base-content/60">
                                            No extra size or unlisted catalog entries match your search.
                                        </td>
                                    </tr>
                                    <tr v-for="item in filteredCatalogItems" :key="item.id">
                                        <td class="font-semibold text-base-content">{{ item.name }}</td>
                                        <td>
                                            <Badge v-if="item.size" variant="outline">{{ item.size }}</Badge>
                                            <span v-else class="text-xs text-base-content/50">Standard</span>
                                        </td>
                                        <td class="text-right font-semibold text-primary">{{ formatCurrency(item.unit_price) }}</td>
                                        <td class="text-right">
                                            <button
                                                type="button"
                                                class="btn btn-ghost btn-xs btn-square text-error"
                                                title="Remove catalog entry"
                                                @click="deleteCatalogItem(item)"
                                            >
                                                <Trash2 class="w-3.5 h-3.5" />
                                            </button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </template>
                </div>

                <div class="px-5 py-3 border-t border-base-300 bg-base-200 flex items-center justify-between gap-2 shrink-0">
                    <span class="text-xs text-base-content/70">
                        {{ pricelistModalTab === 'matched' ? 'Click Save Pricelist after editing prices.' : 'Add extra sizes or varieties carried by this supplier.' }}
                    </span>
                    <div class="flex items-center gap-2">
                        <Button size="sm" variant="outline" @click="showPricelistModal = false">Close</Button>
                        <Button
                            v-if="pricelistModalTab === 'matched'"
                            size="sm"
                            :disabled="savingPricelist"
                            @click="savePricelist"
                        >
                            <Save class="w-4 h-4" />
                            {{ savingPricelist ? 'Saving...' : 'Save Pricelist' }}
                        </Button>
                    </div>
                </div>
            </div>
            <div class="modal-backdrop" @click="showPricelistModal = false" />
        </div>

        <div v-if="showEditModal" class="modal modal-open">
            <div class="modal-box max-w-lg bg-base-100 text-base-content border border-primary/25 space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="font-display text-base uppercase text-primary">Edit Supplier</h3>
                    <button type="button" class="btn btn-ghost btn-xs btn-square" @click="showEditModal = false">
                        <X class="w-4 h-4" />
                    </button>
                </div>

                <form class="space-y-3" @submit.prevent="submitEdit">
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Supplier / Nursery Name</legend>
                        <Input v-model="editForm.name" required />
                        <p v-if="editForm.errors.name" class="mt-1 text-xs text-error">{{ editForm.errors.name }}</p>
                    </fieldset>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Contact Number</legend>
                            <Input v-model="editForm.contact_no" />
                        </fieldset>
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Status</legend>
                            <select v-model="editForm.status" class="select w-full bg-base-100 border-primary/30">
                                <option value="active">Active</option>
                                <option value="inactive">Inactive</option>
                            </select>
                        </fieldset>
                    </div>
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Location</legend>
                        <Input v-model="editForm.location" />
                    </fieldset>
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Notes</legend>
                        <textarea v-model="editForm.notes" rows="2" class="textarea w-full bg-base-100 border-primary/30" />
                    </fieldset>

                    <div class="modal-action">
                        <Button variant="outline" @click="showEditModal = false">Cancel</Button>
                        <Button type="submit" :disabled="editForm.processing">Save Changes</Button>
                    </div>
                </form>
            </div>
            <div class="modal-backdrop" @click="showEditModal = false" />
        </div>
    </AppLayout>
</template>
