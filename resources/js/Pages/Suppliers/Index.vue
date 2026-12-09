<script setup>
import { ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import Input from '@/Components/ui/Input.vue';
import { useConfirm } from '@/composables/useConfirm';
import { PERSONNEL_STATUS_BUBBLE_CLASS } from '@/lib/statusStyles';
import { Plus, Search, Store, Edit3, Trash2, BookOpen, Phone, MapPin, X } from 'lucide-vue-next';

const props = defineProps({
    suppliers: { type: Array, required: true },
    summary: { type: Object, required: true },
    filters: { type: Object, required: true },
});

const searchInput = ref(props.filters.search ?? '');
const statusFilter = ref(props.filters.status ?? '');

const { confirmAction } = useConfirm();

const showModal = ref(false);
const editingSupplierId = ref(null);

const form = useForm({
    name: '',
    contact_no: '',
    location: '',
    status: 'active',
    notes: '',
});

const openCreate = () => {
    editingSupplierId.value = null;
    form.reset();
    form.status = 'active';
    showModal.value = true;
};

const openEdit = (supplier) => {
    editingSupplierId.value = supplier.id;
    form.name = supplier.name;
    form.contact_no = supplier.contact_no ?? '';
    form.location = supplier.location ?? '';
    form.status = supplier.status ?? 'active';
    form.notes = supplier.notes ?? '';
    showModal.value = true;
};

const submitSupplier = async () => {
    const isEditing = Boolean(editingSupplierId.value);
    const ok = await confirmAction({
        title: isEditing ? 'Update Supplier?' : 'Add New Supplier?',
        message: `Save supplier '${form.name}'?`,
        confirmText: 'Proceed',
        cancelText: 'No',
    });
    if (!ok) return;

    const payload = {
        ...form.data(),
        contact_no: form.contact_no?.trim() || null,
        location: form.location?.trim() || null,
        notes: form.notes?.trim() || null,
    };

    if (isEditing) {
        form.transform(() => payload).put(`/suppliers/${editingSupplierId.value}`, {
            preserveScroll: true,
            onSuccess: () => {
                showModal.value = false;
            },
        });
    } else {
        form.transform(() => payload).post('/suppliers', {
            preserveScroll: true,
            onSuccess: () => {
                showModal.value = false;
            },
        });
    }
};

const changeStatus = async (supplier, nextStatus, event) => {
    if (nextStatus === supplier.status) return;
    const ok = await confirmAction({
        title: 'Change Supplier Status?',
        message: `Mark '${supplier.name}' as ${nextStatus}?`,
        confirmText: 'Proceed',
        cancelText: 'No',
    });
    if (!ok) {
        if (event?.target) event.target.value = supplier.status;
        return;
    }

    router.patch(`/suppliers/${supplier.id}/status`, { status: nextStatus }, { preserveScroll: true });
};

const deleteSupplier = async (supplier) => {
    const ok = await confirmAction({
        title: 'Delete Supplier?',
        message: `Delete '${supplier.name}' and its saved pricelist?`,
        detail: 'Suppliers with restock or delivery purchase history cannot be deleted (set Inactive instead).',
        confirmText: 'Delete',
        cancelText: 'Cancel',
        variant: 'destructive',
    });
    if (ok) {
        router.delete(`/suppliers/${supplier.id}`, { preserveScroll: true });
    }
};

const applyFilters = () => {
    router.get(
        '/suppliers',
        {
            search: searchInput.value || undefined,
            status: statusFilter.value || undefined,
        },
        { preserveState: true, replace: true },
    );
};

const formatCurrency = (value) =>
    new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value ?? 0));
</script>

<template>
    <Head title="Suppliers" />

    <AppLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-4 w-full">
                <div>
                    <h1 class="font-display text-lg uppercase text-primary">Suppliers</h1>
                    <p class="text-xs text-base-content/70">Partner nurseries, plant pricelists, restock &amp; delivery sourcing spend</p>
                </div>

                <Button size="sm" @click="openCreate">
                    <Plus class="w-4 h-4" />
                    Add Supplier
                </Button>
            </div>
        </template>

        <div class="stats stats-vertical md:stats-horizontal shadow-sm border border-primary/20 bg-base-100 w-full">
            <div class="stat">
                <div class="stat-title text-base-content/70">Total Suppliers</div>
                <div class="stat-value text-2xl">{{ summary.total_suppliers }}</div>
            </div>
            <div class="stat">
                <div class="stat-title text-base-content/70">Active Suppliers</div>
                <div class="stat-value text-2xl text-success">{{ summary.active_suppliers }}</div>
            </div>
            <div class="stat">
                <div class="stat-title text-base-content/70">Priced Plant Entries</div>
                <div class="stat-value text-2xl text-primary">{{ summary.priced_plant_entries }}</div>
            </div>
            <div class="stat">
                <div class="stat-title text-base-content/70">Total Supplier Spend</div>
                <div class="stat-value text-2xl">{{ formatCurrency(summary.total_supplier_spend) }}</div>
            </div>
        </div>

        <Card>
            <div class="flex flex-wrap items-center gap-3">
                <form class="w-full sm:flex-1 sm:min-w-60 flex gap-2" @submit.prevent="applyFilters">
                    <label class="input input-sm sm:input-md bg-base-100 border-primary/30 flex items-center gap-2 flex-1 min-w-0">
                        <Search class="w-4 h-4 text-base-content/50 shrink-0" />
                        <input
                            v-model="searchInput"
                            type="search"
                            placeholder="Search supplier name, location, or contact..."
                            class="grow min-w-0"
                        />
                    </label>
                    <Button type="submit" size="sm" variant="secondary">Search</Button>
                </form>

                <select v-model="statusFilter" class="select select-sm sm:select-md bg-base-100 border-primary/30 w-full sm:w-auto" @change="applyFilters">
                    <option value="">All Statuses</option>
                    <option value="active">Active</option>
                    <option value="inactive">Inactive</option>
                </select>
            </div>
        </Card>

        <Card>
            <div v-if="suppliers.length === 0" class="py-10 text-center space-y-3">
                <Store class="w-10 h-10 mx-auto text-base-content/35" />
                <div class="text-sm text-base-content/70">No suppliers added yet.</div>
                <Button size="sm" @click="openCreate">
                    <Plus class="w-4 h-4" />
                    Add Your First Supplier
                </Button>
            </div>

            <template v-else>
                <!-- Mobile Card View -->
                <div class="md:hidden space-y-3">
                    <div
                        v-for="supplier in suppliers"
                        :key="`mob-${supplier.id}`"
                        class="rounded-box border border-primary/20 bg-base-100 p-3.5 space-y-2.5 shadow-2xs"
                    >
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <Link
                                    :href="`/suppliers/${supplier.id}`"
                                    class="font-semibold text-base text-base-content hover:text-primary hover:underline block truncate"
                                >
                                    {{ supplier.name }}
                                </Link>
                                <div v-if="supplier.notes" class="text-xs text-base-content/65 line-clamp-1">
                                    {{ supplier.notes }}
                                </div>
                            </div>
                            <div class="text-right shrink-0">
                                <div class="font-bold text-sm text-base-content">{{ formatCurrency(supplier.total_spend) }}</div>
                                <div class="text-[10px] text-base-content/60">Total spend</div>
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center gap-3 text-xs text-base-content/75">
                            <a
                                v-if="supplier.contact_no"
                                :href="`tel:${supplier.contact_no}`"
                                class="inline-flex items-center gap-1 text-primary font-medium hover:underline"
                            >
                                <Phone class="w-3.5 h-3.5" />
                                {{ supplier.contact_no }}
                            </a>
                            <span v-if="supplier.location" class="inline-flex items-center gap-1">
                                <MapPin class="w-3.5 h-3.5 text-base-content/50" />
                                {{ supplier.location }}
                            </span>
                        </div>

                        <div class="flex flex-wrap items-center gap-1.5">
                            <Badge :variant="supplier.priced_plants_count > 0 ? 'primary' : 'default'">
                                {{ supplier.priced_plants_count }} matched
                            </Badge>
                            <Badge v-if="supplier.catalog_items_count > 0" variant="outline">
                                +{{ supplier.catalog_items_count }} catalog
                            </Badge>
                        </div>

                        <div class="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-base-200">
                            <select
                                :value="supplier.status"
                                :class="[
                                    'select select-xs rounded-full font-semibold border px-3 w-auto min-w-28 shadow-2xs',
                                    PERSONNEL_STATUS_BUBBLE_CLASS[supplier.status] ?? '',
                                ]"
                                @change="changeStatus(supplier, $event.target.value, $event)"
                            >
                                <option value="active" class="bg-base-100 text-base-content font-medium">Active</option>
                                <option value="inactive" class="bg-base-100 text-base-content font-medium">Inactive</option>
                            </select>

                            <div class="flex items-center gap-1">
                                <Link :href="`/suppliers/${supplier.id}?open=pricelist`" class="btn btn-xs btn-outline btn-primary gap-1">
                                    <BookOpen class="w-3.5 h-3.5" />
                                    Pricelist
                                </Link>
                                <Button size="xs" variant="ghost" title="Edit Supplier" @click="openEdit(supplier)">
                                    <Edit3 class="w-4 h-4" />
                                </Button>
                                <Button size="xs" variant="ghost" title="Delete Supplier" @click="deleteSupplier(supplier)">
                                    <Trash2 class="w-4 h-4 text-error" />
                                </Button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Desktop Table View -->
                <div class="hidden md:block overflow-x-auto">
                <table class="table table-zebra table-sm">
                    <thead>
                        <tr class="text-xs uppercase tracking-wider text-base-content/70">
                            <th>Supplier</th>
                            <th>Contact &amp; Location</th>
                            <th class="text-center">Pricelist</th>
                            <th class="text-right">Total Spend</th>
                            <th>Status</th>
                            <th class="text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="supplier in suppliers" :key="supplier.id">
                            <td>
                                <Link
                                    :href="`/suppliers/${supplier.id}`"
                                    class="font-semibold text-base-content hover:text-primary hover:underline"
                                >
                                    {{ supplier.name }}
                                </Link>
                                <div v-if="supplier.notes" class="text-xs text-base-content/65 line-clamp-1">
                                    {{ supplier.notes }}
                                </div>
                            </td>
                            <td class="text-xs text-base-content/80">
                                <div v-if="supplier.contact_no" class="flex items-center gap-1">
                                    <Phone class="w-3 h-3 text-base-content/50" />
                                    {{ supplier.contact_no }}
                                </div>
                                <div v-if="supplier.location" class="flex items-center gap-1 mt-0.5 text-base-content/65">
                                    <MapPin class="w-3 h-3 text-base-content/50" />
                                    {{ supplier.location }}
                                </div>
                                <span v-if="!supplier.contact_no && !supplier.location" class="text-base-content/45">—</span>
                            </td>
                            <td class="text-center">
                                <Link :href="`/suppliers/${supplier.id}?open=pricelist`" class="inline-flex flex-wrap items-center justify-center gap-1">
                                    <Badge :variant="supplier.priced_plants_count > 0 ? 'primary' : 'default'">
                                        {{ supplier.priced_plants_count }} matched
                                    </Badge>
                                    <Badge v-if="supplier.catalog_items_count > 0" variant="outline">
                                        +{{ supplier.catalog_items_count }} catalog
                                    </Badge>
                                </Link>
                            </td>
                            <td class="text-right whitespace-nowrap">
                                <div class="font-semibold text-base-content">{{ formatCurrency(supplier.total_spend) }}</div>
                                <div v-if="supplier.total_spend > 0" class="text-[11px] text-base-content/65">
                                    Restock {{ formatCurrency(supplier.total_restock_spend) }} · Trip {{ formatCurrency(supplier.total_sourcing_spend) }}
                                </div>
                            </td>
                            <td class="whitespace-nowrap">
                                <select
                                    :value="supplier.status"
                                    :class="[
                                        'select select-xs rounded-full font-semibold border px-3 w-auto min-w-28 shadow-2xs',
                                        PERSONNEL_STATUS_BUBBLE_CLASS[supplier.status] ?? '',
                                    ]"
                                    @change="changeStatus(supplier, $event.target.value, $event)"
                                >
                                    <option value="active" class="bg-base-100 text-base-content font-medium">Active</option>
                                    <option value="inactive" class="bg-base-100 text-base-content font-medium">Inactive</option>
                                </select>
                            </td>
                            <td class="text-right whitespace-nowrap space-x-1">
                                <Link :href="`/suppliers/${supplier.id}?open=pricelist`" class="btn btn-xs btn-outline btn-primary gap-1">
                                    <BookOpen class="w-3.5 h-3.5" />
                                    Pricelist
                                </Link>
                                <Button size="xs" variant="ghost" title="Edit Supplier" @click="openEdit(supplier)">
                                    <Edit3 class="w-3.5 h-3.5" />
                                </Button>
                                <Button size="xs" variant="ghost" title="Delete Supplier" @click="deleteSupplier(supplier)">
                                    <Trash2 class="w-3.5 h-3.5 text-error" />
                                </Button>
                            </td>
                        </tr>
                    </tbody>
                </table>
                </div>
            </template>
        </Card>

        <div v-if="showModal" class="modal modal-open modal-bottom sm:modal-middle">
            <div class="modal-box max-w-lg max-h-[90dvh] overflow-y-auto bg-base-100 text-base-content border border-primary/25 space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="font-display text-base uppercase text-primary">
                        {{ editingSupplierId ? 'Edit Supplier' : 'Add New Supplier' }}
                    </h3>
                    <button type="button" class="btn btn-ghost btn-xs btn-square" @click="showModal = false">
                        <X class="w-4 h-4" />
                    </button>
                </div>

                <form class="space-y-3" @submit.prevent="submitSupplier">
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Supplier / Nursery Name</legend>
                        <Input v-model="form.name" placeholder="e.g. Laguna Nursery" required />
                        <p v-if="form.errors.name" class="mt-1 text-xs text-error">{{ form.errors.name }}</p>
                    </fieldset>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Contact Number (optional)</legend>
                            <Input v-model="form.contact_no" placeholder="09XX..." />
                        </fieldset>
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Status</legend>
                            <select v-model="form.status" class="select w-full bg-base-100 border-primary/30">
                                <option value="active">Active</option>
                                <option value="inactive">Inactive</option>
                            </select>
                        </fieldset>
                    </div>

                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Location / Address (optional)</legend>
                        <Input v-model="form.location" placeholder="e.g. Bay, Laguna or Legazpi City" />
                    </fieldset>

                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Notes (optional)</legend>
                        <textarea
                            v-model="form.notes"
                            rows="2"
                            class="textarea w-full bg-base-100 border-primary/30"
                            placeholder="Specialties, payment terms, pickup notes..."
                        />
                    </fieldset>

                    <div class="modal-action">
                        <Button variant="outline" @click="showModal = false">Cancel</Button>
                        <Button type="submit" :disabled="form.processing">
                            {{ form.processing ? 'Saving...' : 'Save Supplier' }}
                        </Button>
                    </div>
                </form>
            </div>
            <div class="modal-backdrop" @click="showModal = false" />
        </div>
    </AppLayout>
</template>
