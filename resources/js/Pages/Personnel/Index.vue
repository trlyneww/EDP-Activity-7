<script setup>
import { ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Input from '@/Components/ui/Input.vue';
import SortableHeader from '@/Components/ui/SortableHeader.vue';
import { useConfirm } from '@/composables/useConfirm';
import { PERSONNEL_STATUS_LABELS, PERSONNEL_STATUS_BUBBLE_CLASS } from '@/lib/statusStyles';
import { Plus, Search, Edit3, Trash2, X } from 'lucide-vue-next';

const props = defineProps({
    personnel: { type: Array, required: true },
    summary: { type: Object, required: true },
    filters: { type: Object, required: true },
});

const searchInput = ref(props.filters.search ?? '');
const statusFilter = ref(props.filters.status ?? '');
const sortBy = ref(props.filters.sort ?? 'commission_total');
const sortDir = ref(props.filters.dir ?? 'desc');
const showModal = ref(false);
const editingId = ref(null);

const { confirmAction } = useConfirm();

const form = useForm({
    first_name: '',
    last_name: '',
    contact_no: '',
    email: '',
    address: '',
    status: 'active',
});

const openCreate = () => {
    editingId.value = null;
    form.reset();
    form.status = 'active';
    showModal.value = true;
};

const openEdit = (p) => {
    editingId.value = p.id;
    form.first_name = p.first_name;
    form.last_name = p.last_name;
    form.contact_no = p.contact_no ?? '';
    form.email = p.email ?? '';
    form.address = p.address ?? '';
    form.status = p.status;
    showModal.value = true;
};

const submit = async () => {
    const isEditing = Boolean(editingId.value);
    const fullName = `${form.first_name ?? ''} ${form.last_name ?? ''}`.trim() || 'this staff member';
    const ok = await confirmAction({
        title: isEditing ? 'Update Personnel?' : 'Add Personnel?',
        message: `Save personnel record for '${fullName}'?`,
        confirmText: 'Proceed',
        cancelText: 'No',
    });
    if (!ok) return;

    if (isEditing) {
        form.put(`/personnel/${editingId.value}`, {
            preserveScroll: true,
            onSuccess: () => {
                showModal.value = false;
            },
        });
    } else {
        form.post('/personnel', {
            preserveScroll: true,
            onSuccess: () => {
                showModal.value = false;
            },
        });
    }
};

const removePerson = async (p) => {
    const ok = await confirmAction({
        title: 'Remove Personnel?',
        message: `Remove '${p.full_name}' from personnel?`,
        detail: 'Historical orders assigned to this staff member will remain intact.',
        confirmText: 'Proceed',
        cancelText: 'No',
        variant: 'destructive',
    });
    if (ok) {
        router.delete(`/personnel/${p.id}`, { preserveScroll: true });
    }
};

const changePersonnelStatus = async (p, nextStatus, event) => {
    if (nextStatus === p.status) return;
    const fromLabel = PERSONNEL_STATUS_LABELS[p.status] ?? p.status;
    const toLabel = PERSONNEL_STATUS_LABELS[nextStatus] ?? nextStatus;
    const ok = await confirmAction({
        title: 'Change Personnel Status?',
        message: `Update status for '${p.full_name}' from "${fromLabel}" to "${toLabel}"?`,
        confirmText: 'Proceed',
        cancelText: 'No',
        variant: 'warning',
    });
    if (!ok) {
        if (event?.target) {
            event.target.value = p.status;
        }
        return;
    }
    router.patch(`/personnel/${p.id}/status`, { status: nextStatus }, { preserveScroll: true });
};

const applyFilters = () => {
    const isDefaultSort = sortBy.value === 'commission_total' && sortDir.value === 'desc';
    router.get(
        '/personnel',
        {
            search: searchInput.value || undefined,
            status: statusFilter.value || undefined,
            sort: isDefaultSort ? undefined : sortBy.value,
            dir: isDefaultSort ? undefined : sortDir.value,
        },
        { preserveState: true, replace: true },
    );
};

const descDefaultCols = new Set(['orders_count', 'net_sales', 'commission_total']);
const toggleSort = (col) => {
    if (sortBy.value === col) {
        sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc';
    } else {
        sortBy.value = col;
        sortDir.value = descDefaultCols.has(col) ? 'desc' : 'asc';
    }
    applyFilters();
};

const formatCurrency = (value) =>
    new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value || 0));
</script>

<template>
    <Head title="Personnel &amp; Commissions" />

    <AppLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-4 w-full">
                <div>
                    <h1 class="font-display text-lg uppercase text-primary">Personnel</h1>
                    <p class="text-xs text-base-content/70">Nursery sales staff, assigned orders, and earned commissions</p>
                </div>

                <Button size="sm" @click="openCreate">
                    <Plus class="w-4 h-4" />
                    Add Personnel
                </Button>
            </div>
        </template>

        <div class="stats stats-vertical md:stats-horizontal shadow-sm border border-primary/20 bg-base-100 w-full">
            <div class="stat">
                <div class="stat-title text-base-content/70">Total Personnel</div>
                <div class="stat-value text-2xl">{{ summary.total_personnel }}</div>
            </div>
            <div class="stat">
                <div class="stat-title text-base-content/70">Active Staff</div>
                <div class="stat-value text-2xl text-primary">{{ summary.active_personnel }}</div>
            </div>
            <div class="stat">
                <div class="stat-title text-base-content/70">Assigned Orders</div>
                <div class="stat-value text-2xl">{{ summary.total_assigned_orders }}</div>
            </div>
            <div class="stat">
                <div class="stat-title text-base-content/70">Total Commissions</div>
                <div class="stat-value text-2xl text-primary">{{ formatCurrency(summary.total_commissions) }}</div>
            </div>
        </div>

        <Card>
            <div class="flex flex-wrap items-center gap-3">
                <form class="flex-1 min-w-60 flex gap-2" @submit.prevent="applyFilters">
                    <label class="input bg-base-100 border-primary/30 flex items-center gap-2 flex-1">
                        <Search class="w-4 h-4 text-base-content/50" />
                        <input v-model="searchInput" type="search" placeholder="Search name, contact, email..." class="grow" />
                    </label>
                    <Button type="submit" variant="secondary">Search</Button>
                </form>

                <select v-model="statusFilter" class="select bg-base-100 border-primary/30 w-auto" @change="applyFilters">
                    <option value="">All Statuses</option>
                    <option value="active">Active</option>
                    <option value="inactive">Inactive</option>
                </select>
            </div>
        </Card>

        <Card>
            <div class="overflow-x-auto">
                <table class="table table-zebra table-sm">
                    <thead>
                        <tr class="text-xs uppercase tracking-wider text-base-content/70">
                            <SortableHeader label="Name" column="name" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Contact & Email" column="contact_no" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Status" column="status" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Assigned Orders" column="orders_count" align="right" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Net Sales" column="net_sales" align="right" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Commission Earned" column="commission_total" align="right" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <th class="text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="personnel.length === 0">
                            <td colspan="7" class="py-8 text-center text-sm text-base-content/65">
                                No personnel records yet. Click <span class="font-semibold">Add Personnel</span> to register real staff.
                            </td>
                        </tr>
                        <tr v-for="p in personnel" :key="p.id">
                            <td class="font-semibold text-base-content">{{ p.full_name }}</td>
                            <td class="text-xs text-base-content/75">
                                <div>{{ p.contact_no || '—' }}</div>
                                <div v-if="p.email" class="text-base-content/55">{{ p.email }}</div>
                            </td>
                            <td class="whitespace-nowrap">
                                <select
                                    :value="p.status"
                                    :class="[
                                        'select select-xs rounded-full font-semibold border px-3 w-auto min-w-28 shadow-2xs',
                                        PERSONNEL_STATUS_BUBBLE_CLASS[p.status] ?? 'bg-slate-500/20 text-slate-900 border-slate-500/45',
                                    ]"
                                    @change="changePersonnelStatus(p, $event.target.value, $event)"
                                >
                                    <option
                                        v-for="(label, key) in PERSONNEL_STATUS_LABELS"
                                        :key="key"
                                        :value="key"
                                        class="bg-base-100 text-base-content font-medium"
                                    >
                                        {{ label }}
                                    </option>
                                </select>
                            </td>
                            <td class="text-right">{{ p.orders_count }}</td>
                            <td class="text-right font-medium">{{ formatCurrency(p.net_sales) }}</td>
                            <td class="text-right font-semibold text-primary">{{ formatCurrency(p.commission_total) }}</td>
                            <td class="text-right whitespace-nowrap space-x-1">
                                <Button size="xs" variant="ghost" title="Edit" @click="openEdit(p)">
                                    <Edit3 class="w-3.5 h-3.5" />
                                </Button>
                                <Button size="xs" variant="ghost" title="Remove" @click="removePerson(p)">
                                    <Trash2 class="w-3.5 h-3.5 text-error" />
                                </Button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </Card>

        <div v-if="showModal" class="modal modal-open">
            <div class="modal-box max-w-md bg-base-100 text-base-content border border-primary/25 space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="font-display text-base uppercase text-primary">{{ editingId ? 'Edit Personnel' : 'Add Personnel' }}</h3>
                    <button type="button" class="btn btn-ghost btn-xs btn-square" @click="showModal = false">
                        <X class="w-4 h-4" />
                    </button>
                </div>

                <form class="space-y-3" @submit.prevent="submit">
                    <div class="grid grid-cols-2 gap-3">
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">First Name</legend>
                            <Input v-model="form.first_name" required />
                        </fieldset>
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Last Name</legend>
                            <Input v-model="form.last_name" required />
                        </fieldset>
                    </div>
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Contact No</legend>
                        <Input v-model="form.contact_no" />
                    </fieldset>
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Email</legend>
                        <Input v-model="form.email" type="email" />
                    </fieldset>
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Address</legend>
                        <Input v-model="form.address" />
                    </fieldset>
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Status</legend>
                        <select v-model="form.status" class="select w-full bg-base-100 border-primary/30">
                            <option value="active">Active</option>
                            <option value="inactive">Inactive</option>
                        </select>
                    </fieldset>
                    <div class="modal-action">
                        <Button variant="outline" @click="showModal = false">Cancel</Button>
                        <Button type="submit" :disabled="form.processing">Save</Button>
                    </div>
                </form>
            </div>
            <div class="modal-backdrop" @click="showModal = false" />
        </div>
    </AppLayout>
</template>
