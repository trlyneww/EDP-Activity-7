<script setup>
import { ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import Input from '@/Components/ui/Input.vue';
import SortableHeader from '@/Components/ui/SortableHeader.vue';
import { useConfirm } from '@/composables/useConfirm';
import { Plus, Search, PackagePlus, Edit3, Trash2, Tag, X } from 'lucide-vue-next';

const props = defineProps({
    plants: { type: Object, required: true },
    classifications: { type: Array, required: true },
    summary: { type: Object, required: true },
    filters: { type: Object, required: true },
});

const searchInput = ref(props.filters.search ?? '');
const classificationFilter = ref(props.filters.classification_id ?? '');
const stockFilter = ref(props.filters.stock ?? 'all');
const sortBy = ref(props.filters.sort ?? 'name');
const sortDir = ref(props.filters.dir ?? 'asc');

const { confirmAction } = useConfirm();

const showPlantModal = ref(false);
const editingPlantId = ref(null);
const restockPlant = ref(null);
const showClassModal = ref(false);

const plantForm = useForm({
    classification_id: '',
    name: '',
    price: 0,
    pickup_price: '',
    discounted_price: '',
    cost_price: '',
    stock_quantity: 40,
});

const restockForm = useForm({
    quantity: 10,
    cost_price: '',
});

const classForm = useForm({
    name: '',
});

const openCreatePlant = () => {
    editingPlantId.value = null;
    plantForm.reset();
    plantForm.classification_id = props.classifications[0]?.id ?? '';
    plantForm.stock_quantity = 40;
    showPlantModal.value = true;
};

const openEditPlant = (plant) => {
    editingPlantId.value = plant.id;
    plantForm.classification_id = plant.classification_id;
    plantForm.name = plant.name;
    plantForm.price = plant.price;
    plantForm.pickup_price = plant.pickup_price ?? '';
    plantForm.discounted_price = plant.discounted_price ?? '';
    plantForm.cost_price = plant.cost_price ?? '';
    plantForm.stock_quantity = plant.stock_quantity;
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
        pickup_price: plantForm.pickup_price === '' ? null : Number(plantForm.pickup_price),
        discounted_price: plantForm.discounted_price === '' ? null : Number(plantForm.discounted_price),
        cost_price: plantForm.cost_price === '' ? null : Number(plantForm.cost_price),
    };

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
};

const submitRestock = async () => {
    if (!restockPlant.value) return;
    const ok = await confirmAction({
        title: 'Confirm Restock?',
        message: `Add +${restockForm.quantity} unit(s) to '${restockPlant.value.name}'?`,
        confirmText: 'Proceed',
        cancelText: 'No',
    });
    if (!ok) return;

    restockForm
        .transform((d) => ({
            quantity: Number(d.quantity),
            cost_price: d.cost_price === '' ? null : Number(d.cost_price),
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
</script>

<template>
    <Head title="Inventory" />

    <AppLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-4 w-full">
                <div>
                    <h1 class="font-display text-lg uppercase text-primary">Inventory</h1>
                    <p class="text-xs text-base-content/70">Multi-tier pricing, cost tracking, and restock ledger</p>
                </div>

                <div class="flex items-center gap-2">
                    <Button size="sm" variant="outline" @click="showClassModal = true">
                        <Tag class="w-4 h-4" />
                        Add Classification
                    </Button>
                    <Button size="sm" @click="openCreatePlant">
                        <Plus class="w-4 h-4" />
                        Add Plant
                    </Button>
                </div>
            </div>
        </template>

        <div class="stats stats-vertical md:stats-horizontal shadow-sm border border-primary/20 bg-base-100 w-full">
            <div class="stat">
                <div class="stat-title text-base-content/70">Plant Varieties</div>
                <div class="stat-value text-2xl">{{ summary.total_varieties }}</div>
            </div>
            <div class="stat">
                <div class="stat-title text-base-content/70">Total Stock Units</div>
                <div class="stat-value text-2xl">{{ summary.total_units }}</div>
            </div>
            <div class="stat">
                <div class="stat-title text-base-content/70">Low / Out of Stock</div>
                <div class="stat-value text-2xl text-warning">{{ summary.low_stock_count }}</div>
            </div>
            <div class="stat">
                <div class="stat-title text-base-content/70">Inventory Cost Value</div>
                <div class="stat-value text-2xl text-primary">{{ formatCurrency(summary.inventory_cost_value) }}</div>
            </div>
        </div>

        <Card>
            <div class="flex flex-wrap items-center gap-3">
                <form class="flex-1 min-w-60 flex gap-2" @submit.prevent="applyFilters">
                    <label class="input bg-base-100 border-primary/30 flex items-center gap-2 flex-1">
                        <Search class="w-4 h-4 text-base-content/50" />
                        <input v-model="searchInput" type="search" placeholder="Search plant name..." class="grow" />
                    </label>
                    <Button type="submit" variant="secondary">Search</Button>
                </form>

                <select v-model="classificationFilter" class="select bg-base-100 border-primary/30 w-auto" @change="applyFilters">
                    <option value="">All Classifications</option>
                    <option v-for="c in classifications" :key="c.id" :value="c.id">
                        {{ c.name }} ({{ c.plants_count }})
                    </option>
                </select>

                <select v-model="stockFilter" class="select bg-base-100 border-primary/30 w-auto" @change="applyFilters">
                    <option value="all">All Stock Levels</option>
                    <option value="low">Low Stock (1–5)</option>
                    <option value="out">Out of Stock (0)</option>
                </select>
            </div>
        </Card>

        <Card>
            <div class="overflow-x-auto">
                <table class="table table-zebra table-sm">
                    <thead>
                        <tr class="text-xs uppercase tracking-wider text-base-content/70">
                            <SortableHeader label="Plant" column="name" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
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
                        <tr v-for="plant in plants.data" :key="plant.id">
                            <td class="font-semibold text-base-content">{{ plant.name }}</td>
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
                                <Badge :variant="plant.stock_quantity === 0 ? 'destructive' : plant.stock_quantity <= 5 ? 'warning' : 'success'">
                                    {{ plant.stock_quantity }}
                                </Badge>
                            </td>
                            <td class="text-right whitespace-nowrap space-x-1">
                                <Button size="xs" variant="ghost" title="Restock" @click="openRestock(plant)">
                                    <PackagePlus class="w-3.5 h-3.5 text-primary" />
                                </Button>
                                <Button size="xs" variant="ghost" title="Edit" @click="openEditPlant(plant)">
                                    <Edit3 class="w-3.5 h-3.5" />
                                </Button>
                                <Button size="xs" variant="ghost" title="Delete" @click="deletePlant(plant)">
                                    <Trash2 class="w-3.5 h-3.5 text-error" />
                                </Button>
                            </td>
                        </tr>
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

        <div v-if="showPlantModal" class="modal modal-open">
            <div class="modal-box max-w-lg bg-base-100 text-base-content border border-primary/25 space-y-4">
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
                        </fieldset>
                        <fieldset class="fieldset sm:col-span-2">
                            <legend class="fieldset-legend text-xs font-semibold">Classification</legend>
                            <select v-model="plantForm.classification_id" required class="select w-full bg-base-100 border-primary/30">
                                <option v-for="c in classifications" :key="c.id" :value="c.id">{{ c.name }}</option>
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
                        <fieldset class="fieldset sm:col-span-2">
                            <legend class="fieldset-legend text-xs font-semibold">Stock Quantity</legend>
                            <Input v-model.number="plantForm.stock_quantity" type="number" min="0" required />
                        </fieldset>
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

        <div v-if="restockPlant" class="modal modal-open">
            <div class="modal-box max-w-md bg-base-100 text-base-content border border-primary/25 space-y-4">
                <h3 class="font-display text-base uppercase text-primary">Restock {{ restockPlant.name }}</h3>
                <form class="space-y-4" @submit.prevent="submitRestock">
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">
                            Quantity to Add (Current: {{ restockPlant.stock_quantity }})
                        </legend>
                        <Input v-model.number="restockForm.quantity" type="number" min="1" required />
                    </fieldset>
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Updated Unit Cost (optional)</legend>
                        <Input v-model.number="restockForm.cost_price" type="number" step="0.01" min="0" />
                    </fieldset>
                    <div class="modal-action">
                        <Button variant="outline" @click="restockPlant = null">Cancel</Button>
                        <Button type="submit" :disabled="restockForm.processing">Add Stock</Button>
                    </div>
                </form>
            </div>
            <div class="modal-backdrop" @click="restockPlant = null" />
        </div>

        <div v-if="showClassModal" class="modal modal-open">
            <div class="modal-box max-w-sm bg-base-100 text-base-content border border-primary/25 space-y-4">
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
