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
import {
    LEAD_STATUS_LABELS,
    LEAD_STATUS_BUBBLE_CLASS,
    ORDER_STATUS_LABELS,
    ORDER_STATUS_BADGE_VARIANT,
} from '@/lib/statusStyles';
import { Plus, Search, Download, History, Edit3, Trash2, X, Zap, Phone, MapPin } from 'lucide-vue-next';

const props = defineProps({
    customers: { type: Object, required: true },
    leadCounts: { type: Object, required: true },
    filters: { type: Object, required: true },
});

const leadLabels = LEAD_STATUS_LABELS;

const searchInput = ref(props.filters.search ?? '');
const sortBy = ref(props.filters.sort ?? 'id');
const sortDir = ref(props.filters.dir ?? 'desc');

const { confirmAction } = useConfirm();
const showModal = ref(false);
const editingId = ref(null);
const historyDrawer = ref(null);
const loadingHistory = ref(false);

const form = useForm({
    first_name: '',
    last_name: '',
    fb_name: '',
    contact_no: '',
    address: '',
    landmark: '',
    lead_status: 'new',
});

const openCreate = () => {
    editingId.value = null;
    form.reset();
    form.lead_status = 'new';
    showModal.value = true;
};

const openEdit = (c) => {
    editingId.value = c.id;
    form.first_name = c.first_name ?? '';
    form.last_name = c.last_name ?? '';
    form.fb_name = c.fb_name ?? '';
    form.contact_no = c.contact_no ?? '';
    form.address = c.address ?? '';
    form.landmark = c.landmark ?? '';
    form.lead_status = c.lead_status ?? 'new';
    showModal.value = true;
};

const submitCustomer = async () => {
    const isEditing = Boolean(editingId.value);
    const fullName = `${form.first_name ?? ''} ${form.last_name ?? ''}`.trim() || 'this customer';
    const ok = await confirmAction({
        title: isEditing ? 'Update Customer?' : 'Add Customer?',
        message: `Save customer profile for '${fullName}'?`,
        confirmText: 'Proceed',
        cancelText: 'No',
    });
    if (!ok) return;

    if (isEditing) {
        form.put(`/customers/${editingId.value}`, {
            preserveScroll: true,
            onSuccess: () => {
                showModal.value = false;
            },
        });
    } else {
        form.post('/customers', {
            preserveScroll: true,
            onSuccess: () => {
                showModal.value = false;
            },
        });
    }
};

const deleteCustomer = async (c) => {
    const ok = await confirmAction({
        title: 'Delete Customer?',
        message: `Delete customer '${c.full_name}'?`,
        detail: 'Customers with existing orders cannot be deleted.',
        confirmText: 'Proceed',
        cancelText: 'No',
        variant: 'destructive',
    });
    if (ok) {
        router.delete(`/customers/${c.id}`, { preserveScroll: true });
    }
};

const changeLeadStatus = async (c, nextStatus, event) => {
    if (nextStatus === c.lead_status) return;
    const fromLabel = leadLabels[c.lead_status] ?? c.lead_status;
    const toLabel = leadLabels[nextStatus] ?? nextStatus;
    const ok = await confirmAction({
        title: 'Change Customer Lead Status?',
        message: `Update lead status for '${c.full_name}' from "${fromLabel}" to "${toLabel}"?`,
        confirmText: 'Proceed',
        cancelText: 'No',
        variant: 'warning',
    });
    if (!ok) {
        if (event?.target) {
            event.target.value = c.lead_status;
        }
        return;
    }
    router.patch(`/customers/${c.id}/status`, { lead_status: nextStatus }, { preserveScroll: true });
};

const openHistory = async (customerId) => {
    loadingHistory.value = true;
    try {
        const res = await fetch(`/customers/${customerId}`);
        historyDrawer.value = await res.json();
    } finally {
        loadingHistory.value = false;
    }
};

const applyFilter = (leadStatus = props.filters.lead_status) => {
    const isDefaultSort = sortBy.value === 'id' && sortDir.value === 'desc';
    router.get(
        '/customers',
        {
            search: searchInput.value || undefined,
            lead_status: leadStatus || undefined,
            sort: isDefaultSort ? undefined : sortBy.value,
            dir: isDefaultSort ? undefined : sortDir.value,
        },
        { preserveState: true, replace: true },
    );
};

const descDefaultCols = new Set(['id', 'orders_count', 'total_spent']);
const toggleSort = (col) => {
    if (sortBy.value === col) {
        sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc';
    } else {
        sortBy.value = col;
        sortDir.value = descDefaultCols.has(col) ? 'desc' : 'asc';
    }
    applyFilter();
};

const formatCurrency = (value) =>
    new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value || 0));
</script>

<template>
    <Head title="Customers" />

    <AppLayout>
        <template #header>
            <h1 class="font-display text-base sm:text-lg uppercase text-primary truncate">Customers</h1>
        </template>

        <template #actions>
            <div class="flex flex-wrap items-center gap-2">
                <Link href="/orders/quick-entry" class="btn btn-sm btn-outline btn-primary gap-1.5">
                    <Zap class="w-4 h-4" />
                    <span class="hidden sm:inline">Quick Entry</span>
                    <span class="sm:hidden">Quick</span>
                </Link>
                <a href="/customers/export/csv" class="btn btn-sm btn-outline btn-primary">
                    <Download class="w-4 h-4" />
                    <span class="hidden sm:inline">Export CSV</span>
                    <span class="sm:hidden">CSV</span>
                </a>
                <Button size="sm" @click="openCreate">
                    <Plus class="w-4 h-4" />
                    Add Customer
                </Button>
            </div>
        </template>

        <Card>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="join flex-wrap">
                    <button
                        type="button"
                        :class="['btn btn-xs sm:btn-sm join-item', !filters.lead_status ? 'btn-primary' : 'btn-ghost bg-base-200']"
                        @click="applyFilter('')"
                    >
                        All ({{ leadCounts.all }})
                    </button>
                    <button
                        v-for="(label, key) in leadLabels"
                        :key="key"
                        type="button"
                        :class="['btn btn-xs sm:btn-sm join-item', filters.lead_status === key ? 'btn-primary' : 'btn-ghost bg-base-200']"
                        @click="applyFilter(key)"
                    >
                        {{ label }} ({{ leadCounts[key] ?? 0 }})
                    </button>
                </div>

                <form class="flex gap-2 w-full sm:w-auto sm:min-w-64" @submit.prevent="applyFilter()">
                    <label class="input input-sm sm:input-md bg-base-100 border-primary/30 flex items-center gap-2 flex-1 min-w-0">
                        <Search class="w-4 h-4 text-base-content/50 shrink-0" />
                        <input v-model="searchInput" type="search" placeholder="Search name, FB name, contact, address, landmark..." class="grow min-w-0" />
                    </label>
                    <Button type="submit" size="sm" variant="secondary">Search</Button>
                </form>
            </div>
        </Card>

        <Card>
            <!-- Mobile Card View -->
            <div class="md:hidden space-y-2">
                <div v-if="customers.data.length === 0" class="py-8 text-center text-sm text-base-content/65">
                    No customer profiles match this filter.
                </div>
                <div
                    v-for="c in customers.data"
                    :key="`mob-${c.id}`"
                    class="rounded-box border border-primary/20 bg-base-100 p-2.5 space-y-2 shadow-2xs"
                >
                    <div class="flex items-start justify-between gap-2">
                        <div class="min-w-0 flex-1">
                            <div class="font-semibold text-sm text-base-content truncate leading-tight">
                                <span>{{ c.full_name }}</span>
                                <span v-if="c.fb_name" class="text-[11px] font-medium text-primary ml-1.5">· {{ c.fb_name }}</span>
                            </div>
                            <div class="mt-0.5 flex flex-wrap items-center gap-x-2.5 gap-y-0.5 text-xs text-base-content/75">
                                <span v-if="c.address" class="inline-flex items-center gap-1 min-w-0">
                                    <MapPin class="w-3 h-3 text-primary shrink-0" />
                                    <span class="truncate">{{ c.address }}</span>
                                </span>
                                <a
                                    v-if="c.contact_no"
                                    :href="`tel:${c.contact_no}`"
                                    class="inline-flex items-center gap-1 text-primary font-medium hover:underline shrink-0"
                                >
                                    <Phone class="w-3 h-3 shrink-0" />
                                    {{ c.contact_no }}
                                </a>
                            </div>
                        </div>
                        <div class="text-right shrink-0">
                            <div class="font-bold text-sm text-base-content tabular-nums leading-tight">
                                {{ formatCurrency(c.total_spent) }}
                            </div>
                            <div class="text-[11px] text-base-content/65 tabular-nums">{{ c.orders_count }} order(s)</div>
                        </div>
                    </div>

                    <div class="flex items-center justify-between gap-2 pt-1.5 border-t border-base-200">
                        <select
                            :value="c.lead_status"
                            :class="[
                                'select select-xs rounded-full font-semibold border px-2.5 w-auto min-w-28 shadow-2xs',
                                LEAD_STATUS_BUBBLE_CLASS[c.lead_status] ?? 'bg-slate-500/20 text-slate-900 border-slate-500/45 dark:bg-slate-400/20 dark:text-slate-200 dark:border-slate-400/45',
                            ]"
                            @change="changeLeadStatus(c, $event.target.value, $event)"
                        >
                            <option
                                v-for="(label, key) in leadLabels"
                                :key="key"
                                :value="key"
                                class="bg-base-100 text-base-content font-medium"
                            >
                                {{ label }}
                            </option>
                        </select>

                        <div class="flex items-center gap-0.5 shrink-0">
                            <Button size="xs" variant="ghost" class="h-8 min-h-8 px-1.5" title="Order History" @click="openHistory(c.id)">
                                <History class="w-4 h-4 text-primary" />
                            </Button>
                            <Button size="xs" variant="ghost" class="h-8 min-h-8 px-1.5" title="Edit" @click="openEdit(c)">
                                <Edit3 class="w-4 h-4" />
                            </Button>
                            <Button size="xs" variant="ghost" class="h-8 min-h-8 px-1.5" title="Delete" @click="deleteCustomer(c)">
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
                            <SortableHeader label="Customer" column="name" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Contact" column="contact_no" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Address" column="address" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Lead Status" column="lead_status" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Orders / Spent" column="total_spent" align="right" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <th class="text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="c in customers.data" :key="c.id">
                            <td>
                                <div class="font-semibold text-base-content">{{ c.full_name }}</div>
                                <div v-if="c.fb_name" class="text-[11px] font-medium text-primary">FB: {{ c.fb_name }}</div>
                            </td>
                            <td class="text-xs text-base-content/75">{{ c.contact_no || '—' }}</td>
                            <td class="text-xs text-base-content/75 max-w-xs">
                                <div class="truncate">{{ c.address || '—' }}</div>
                                <div v-if="c.landmark" class="text-[11px] text-base-content/60 truncate">Landmark: {{ c.landmark }}</div>
                            </td>
                            <td class="whitespace-nowrap">
                                <select
                                    :value="c.lead_status"
                                    :class="[
                                        'select select-xs rounded-full font-semibold border px-3 w-auto min-w-32 shadow-2xs',
                                        LEAD_STATUS_BUBBLE_CLASS[c.lead_status] ?? 'bg-slate-500/20 text-slate-900 border-slate-500/45 dark:bg-slate-400/20 dark:text-slate-200 dark:border-slate-400/45',
                                    ]"
                                    @change="changeLeadStatus(c, $event.target.value, $event)"
                                >
                                    <option
                                        v-for="(label, key) in leadLabels"
                                        :key="key"
                                        :value="key"
                                        class="bg-base-100 text-base-content font-medium"
                                    >
                                        {{ label }}
                                    </option>
                                </select>
                            </td>
                            <td class="text-right whitespace-nowrap">
                                <div class="font-semibold text-base-content">{{ formatCurrency(c.total_spent) }}</div>
                                <div class="text-xs text-base-content/65">{{ c.orders_count }} order(s)</div>
                            </td>
                            <td class="text-right whitespace-nowrap space-x-1">
                                <Button size="xs" variant="ghost" title="Order History" @click="openHistory(c.id)">
                                    <History class="w-3.5 h-3.5 text-primary" />
                                </Button>
                                <Button size="xs" variant="ghost" title="Edit" @click="openEdit(c)">
                                    <Edit3 class="w-3.5 h-3.5" />
                                </Button>
                                <Button size="xs" variant="ghost" title="Delete" @click="deleteCustomer(c)">
                                    <Trash2 class="w-3.5 h-3.5 text-error" />
                                </Button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div v-if="customers.links?.length > 3" class="mt-4 flex flex-wrap items-center justify-between gap-2 pt-3 border-t border-primary/15">
                <div class="text-xs text-base-content/65">Showing {{ customers.from }}–{{ customers.to }} of {{ customers.total }}</div>
                <div class="join flex-wrap">
                    <template v-for="link in customers.links" :key="link.label">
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

        <div v-if="showModal" class="modal modal-open modal-bottom sm:modal-middle">
            <div class="modal-box max-w-md max-h-[90dvh] overflow-y-auto bg-base-100 text-base-content border border-primary/25 space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="font-display text-base uppercase text-primary">{{ editingId ? 'Edit Customer' : 'New Customer' }}</h3>
                    <button type="button" class="btn btn-ghost btn-xs btn-square" @click="showModal = false">
                        <X class="w-4 h-4" />
                    </button>
                </div>
                <form class="space-y-3" @submit.prevent="submitCustomer">
                    <div class="grid grid-cols-2 gap-3">
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">First Name</legend>
                            <Input v-model="form.first_name" required />
                        </fieldset>
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Last Name</legend>
                            <Input v-model="form.last_name" />
                        </fieldset>
                    </div>
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">FB Name</legend>
                        <Input v-model="form.fb_name" placeholder="Facebook / Messenger profile name" />
                    </fieldset>
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Contact No</legend>
                        <Input v-model="form.contact_no" />
                    </fieldset>
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Address</legend>
                        <Input v-model="form.address" />
                    </fieldset>
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Landmark</legend>
                        <Input v-model="form.landmark" placeholder="e.g. Near SM Legazpi / Tapat ng 7-Eleven" />
                    </fieldset>
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Lead Status</legend>
                        <select v-model="form.lead_status" class="select w-full bg-base-100 border-primary/30">
                            <option v-for="(label, key) in leadLabels" :key="key" :value="key">{{ label }}</option>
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

        <div v-if="historyDrawer" class="fixed inset-0 z-50 flex justify-end bg-neutral/60">
            <div class="w-full max-w-lg bg-base-100 text-base-content h-full overflow-y-auto shadow-2xl p-6 space-y-5 border-l border-primary/20">
                <div class="flex items-center justify-between border-b border-primary/20 pb-4">
                    <div>
                        <h3 class="font-display text-base uppercase text-primary">{{ historyDrawer.customer.full_name }}</h3>
                        <p v-if="historyDrawer.customer.fb_name" class="text-xs font-medium text-primary">
                            FB: {{ historyDrawer.customer.fb_name }}
                        </p>
                        <p class="text-xs text-base-content/70">
                            {{ historyDrawer.customer.contact_no || 'No contact' }} · {{ historyDrawer.customer.address || 'No address' }}
                            <span v-if="historyDrawer.customer.landmark"> · Landmark: {{ historyDrawer.customer.landmark }}</span>
                        </p>
                    </div>
                    <button type="button" class="btn btn-ghost btn-sm btn-square" @click="historyDrawer = null">
                        <X class="w-5 h-5" />
                    </button>
                </div>

                <div v-if="historyDrawer.orders.length === 0" class="text-sm text-base-content/65">
                    No orders recorded for this customer yet.
                </div>

                <div v-else class="space-y-3">
                    <div
                        v-for="ord in historyDrawer.orders"
                        :key="ord.id"
                        class="rounded-box border border-primary/20 bg-base-200/60 p-4 space-y-2 text-xs"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-semibold text-base-content">Order #{{ ord.id }} · {{ ord.ordered_at }}</span>
                            <span class="font-semibold text-primary">{{ formatCurrency(ord.net_total) }}</span>
                        </div>
                        <div class="flex items-center gap-2 text-base-content/70 capitalize">
                            <Badge :variant="ORDER_STATUS_BADGE_VARIANT[ord.status] ?? 'default'">
                                {{ ORDER_STATUS_LABELS[ord.status] ?? ord.status }}
                            </Badge>
                            <span>Tier: {{ ord.price_type }}</span>
                        </div>
                        <ul class="space-y-1 pt-2 border-t border-primary/15">
                            <li v-for="(item, idx) in ord.items" :key="idx" class="flex justify-between">
                                <span>{{ item.quantity }}× {{ item.plant_name }}</span>
                                <span class="font-medium">{{ formatCurrency(item.unit_price) }}</span>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
