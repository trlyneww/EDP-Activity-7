<script setup>
import { ref, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import Input from '@/Components/ui/Input.vue';
import SortableHeader from '@/Components/ui/SortableHeader.vue';
import StatusSelect from '@/Components/ui/StatusSelect.vue';
import BicolAddressInput from '@/Components/ui/BicolAddressInput.vue';
import { useConfirm } from '@/composables/useConfirm';
import {
    LEAD_STATUS_LABELS,
    LEAD_STATUS_BUBBLE_CLASS,
    LEAD_STATUS_DOT_CLASS,
    ORDER_STATUS_LABELS,
    ORDER_STATUS_BADGE_VARIANT,
} from '@/lib/statusStyles';
import { Plus, Search, Download, History, Edit3, Trash2, X, Zap, Phone, MapPin, AlertTriangle } from 'lucide-vue-next';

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
const duplicateMatches = ref([]);
const checkingDuplicates = ref(false);

const form = useForm({
    first_name: '',
    last_name: '',
    fb_name: '',
    contact_no: '',
    address: '',
    landmark: '',
    lead_status: 'converted',
    confirm_duplicate: false,
});

watch(
    () => [form.fb_name, form.first_name, form.last_name, form.contact_no],
    () => {
        if (duplicateMatches.value.length > 0) {
            duplicateMatches.value = [];
        }
        if (form.errors.duplicate_customer) {
            form.clearErrors('duplicate_customer');
        }
    },
);

const isNaOrEmpty = (v) => {
    const t = String(v ?? '').trim();
    return t === '' || t.toUpperCase() === 'N/A';
};

const readXsrfHeaders = () => {
    const headers = { 'Content-Type': 'application/json', Accept: 'application/json' };
    const metaToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
    if (metaToken) headers['X-CSRF-TOKEN'] = metaToken;
    const xsrfCookie = document.cookie.split('; ').find((row) => row.startsWith('XSRF-TOKEN='));
    if (xsrfCookie) headers['X-XSRF-TOKEN'] = decodeURIComponent(xsrfCookie.split('=')[1]);
    return headers;
};

const openCreate = () => {
    editingId.value = null;
    form.reset();
    form.clearErrors();
    form.lead_status = 'converted';
    form.confirm_duplicate = false;
    duplicateMatches.value = [];
    showModal.value = true;
};

const openEdit = (c) => {
    editingId.value = c.id;
    form.clearErrors();
    form.first_name = c.first_name ?? '';
    form.last_name = c.last_name ?? '';
    form.fb_name = isNaOrEmpty(c.fb_name) ? '' : c.fb_name;
    form.contact_no = isNaOrEmpty(c.contact_no) ? '' : c.contact_no;
    form.address = c.address ?? '';
    form.landmark = isNaOrEmpty(c.landmark) ? '' : c.landmark;
    form.lead_status = c.lead_status ?? 'new';
    form.confirm_duplicate = false;
    duplicateMatches.value = [];
    showModal.value = true;
};

const useExistingCustomerMatch = (match) => {
    showModal.value = false;
    duplicateMatches.value = [];
    openHistory(match.id);
};

const submitCustomer = async (forceDuplicate = false) => {
    const isEditing = Boolean(editingId.value);
    const fullName = form.fb_name?.trim() || `${form.first_name ?? ''} ${form.last_name ?? ''}`.trim() || 'this customer';

    if (!forceDuplicate) {
        checkingDuplicates.value = true;
        try {
            const res = await fetch('/customers/check-duplicates', {
                method: 'POST',
                headers: readXsrfHeaders(),
                body: JSON.stringify({
                    fb_name: form.fb_name,
                    first_name: form.first_name,
                    last_name: form.last_name,
                    contact_no: form.contact_no,
                    ignore_id: editingId.value || null,
                }),
            });
            if (res.ok) {
                const data = await res.json();
                if (Array.isArray(data.matches) && data.matches.length > 0) {
                    duplicateMatches.value = data.matches;
                    return;
                }
            }
        } catch {
            // Fall through to server-side validation if pre-check fails
        } finally {
            checkingDuplicates.value = false;
        }
    }

    if (!forceDuplicate) {
        const ok = await confirmAction({
            title: isEditing ? 'Update Customer?' : 'Add Customer?',
            message: `Save customer profile for '${fullName}'?`,
            confirmText: 'Proceed',
            cancelText: 'No',
        });
        if (!ok) return;
    }

    form.confirm_duplicate = Boolean(forceDuplicate);

    if (isEditing) {
        form.put(`/customers/${editingId.value}`, {
            preserveScroll: true,
            onSuccess: () => {
                showModal.value = false;
                duplicateMatches.value = [];
            },
        });
    } else {
        form.post('/customers', {
            preserveScroll: true,
            onSuccess: async (page) => {
                showModal.value = false;
                duplicateMatches.value = [];
                const created = page?.props?.flash?.created_customer;
                if (!created?.id) return;

                const addOrder = await confirmAction({
                    title: 'Add Order Now?',
                    message: `Create an order directly for '${created.name}'?`,
                    confirmText: 'Add Order',
                    cancelText: 'Not Now',
                });
                if (addOrder) {
                    router.visit(`/orders?new_order_customer_id=${created.id}`);
                }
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
                                <span v-if="c.secondary_name" class="text-[11px] font-medium text-base-content/65 ml-1.5">· {{ c.secondary_name }}</span>
                            </div>
                            <div class="mt-0.5 flex flex-wrap items-center gap-x-2.5 gap-y-0.5 text-xs text-base-content/75">
                                <span class="inline-flex items-center gap-1 min-w-0">
                                    <MapPin class="w-3 h-3 text-primary shrink-0" />
                                    <span :class="['truncate', isNaOrEmpty(c.address) ? 'text-base-content/45' : '']">
                                        {{ isNaOrEmpty(c.address) ? 'N/A' : c.address }}
                                    </span>
                                </span>
                                <a
                                    v-if="!isNaOrEmpty(c.contact_no)"
                                    :href="`tel:${c.contact_no}`"
                                    class="inline-flex items-center gap-1 text-primary font-medium hover:underline shrink-0"
                                >
                                    <Phone class="w-3 h-3 shrink-0" />
                                    {{ c.contact_no }}
                                </a>
                                <span v-else class="inline-flex items-center gap-1 text-base-content/45 shrink-0">
                                    <Phone class="w-3 h-3 shrink-0" />
                                    N/A
                                </span>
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
                        <StatusSelect
                            :model-value="c.lead_status"
                            :options="leadLabels"
                            :bubble-classes="LEAD_STATUS_BUBBLE_CLASS"
                            :dot-classes="LEAD_STATUS_DOT_CLASS"
                            min-width-class="min-w-28"
                            :aria-label="`Change lead status for ${c.full_name}`"
                            @select="changeLeadStatus(c, $event)"
                        />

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
                                <div v-if="c.secondary_name" class="text-[11px] text-base-content/65">
                                    Name: {{ c.secondary_name }}
                                </div>
                            </td>
                            <td :class="['text-xs', isNaOrEmpty(c.contact_no) ? 'text-base-content/45' : 'text-base-content/75']">
                                {{ isNaOrEmpty(c.contact_no) ? 'N/A' : c.contact_no }}
                            </td>
                            <td class="text-xs text-base-content/75 max-w-xs">
                                <div :class="['truncate', isNaOrEmpty(c.address) ? 'text-base-content/45' : '']">
                                    {{ isNaOrEmpty(c.address) ? 'N/A' : c.address }}
                                </div>
                                <div :class="['text-[11px] truncate', isNaOrEmpty(c.landmark) ? 'text-base-content/45' : 'text-base-content/60']">
                                    Landmark: {{ isNaOrEmpty(c.landmark) ? 'N/A' : c.landmark }}
                                </div>
                            </td>
                            <td class="whitespace-nowrap">
                                <StatusSelect
                                    :model-value="c.lead_status"
                                    :options="leadLabels"
                                    :bubble-classes="LEAD_STATUS_BUBBLE_CLASS"
                                    :dot-classes="LEAD_STATUS_DOT_CLASS"
                                    min-width-class="min-w-32"
                                    :aria-label="`Change lead status for ${c.full_name}`"
                                    @select="changeLeadStatus(c, $event)"
                                />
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
            <div class="modal-box max-w-lg max-h-[90dvh] overflow-y-auto bg-base-100 text-base-content border border-primary/25 space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="font-display text-base uppercase text-primary">{{ editingId ? 'Edit Customer' : 'New Customer' }}</h3>
                    <button type="button" class="btn btn-ghost btn-xs btn-square" @click="showModal = false">
                        <X class="w-4 h-4" />
                    </button>
                </div>
                <form class="space-y-3" @submit.prevent="submitCustomer(false)">
                    <div
                        v-if="Object.keys(form.errors).length > 0"
                        class="rounded-box bg-error/10 border border-error/30 px-3 py-2 text-xs text-error"
                    >
                        {{ Object.values(form.errors)[0] }}
                    </div>

                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">FB Name (Primary)</legend>
                        <Input
                            v-model="form.fb_name"
                            :required="!String(form.first_name ?? '').trim()"
                            placeholder="Facebook / Messenger profile name"
                        />
                    </fieldset>
                    <div class="grid grid-cols-2 gap-3">
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">First Name (optional)</legend>
                            <Input v-model="form.first_name" placeholder="Optional" />
                        </fieldset>
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Last Name (optional)</legend>
                            <Input v-model="form.last_name" placeholder="Optional" />
                        </fieldset>
                    </div>
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Contact No</legend>
                        <Input v-model="form.contact_no" placeholder="Defaults to N/A if left blank" />
                    </fieldset>
                    <BicolAddressInput v-model="form.address" />
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Landmark</legend>
                        <Input v-model="form.landmark" placeholder="e.g. Near SM Legazpi (defaults to N/A)" />
                    </fieldset>
                    <fieldset v-if="editingId" class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Lead Status</legend>
                        <StatusSelect
                            v-model="form.lead_status"
                            :options="leadLabels"
                            :bubble-classes="LEAD_STATUS_BUBBLE_CLASS"
                            :dot-classes="LEAD_STATUS_DOT_CLASS"
                            variant="field"
                            size="md"
                            aria-label="Customer lead status"
                        />
                    </fieldset>
                    <div
                        v-if="duplicateMatches.length > 0"
                        role="alert"
                        class="rounded-box border border-warning/50 bg-warning/10 p-3 space-y-2.5 text-xs"
                    >
                        <div class="flex items-start gap-2">
                            <AlertTriangle class="w-4 h-4 text-warning shrink-0 mt-0.5" />
                            <div>
                                <div class="font-bold text-base-content">Possible Duplicate Customer Found</div>
                                <p class="text-[11px] text-base-content/75">
                                    Review the matching record(s) below. You can open an existing customer or save a separate record anyway (e.g. family members sharing a phone).
                                </p>
                            </div>
                        </div>

                        <div class="space-y-1.5">
                            <div
                                v-for="match in duplicateMatches"
                                :key="match.id"
                                class="rounded-lg border border-base-300 bg-base-100 p-2 flex items-center justify-between gap-2"
                            >
                                <div class="min-w-0">
                                    <div class="font-semibold text-base-content truncate">
                                        {{ match.full_name }}
                                        <span v-if="match.secondary_name" class="font-normal text-base-content/65">
                                            ({{ match.secondary_name }})
                                        </span>
                                    </div>
                                    <div class="text-[11px] text-base-content/70 truncate">
                                        {{ isNaOrEmpty(match.contact_no) ? 'No phone' : match.contact_no }}
                                        · {{ isNaOrEmpty(match.address) ? 'No address' : match.address }}
                                        · {{ match.orders_count }} order(s)
                                    </div>
                                    <div class="flex flex-wrap gap-1 mt-1">
                                        <span
                                            v-for="reason in match.reasons"
                                            :key="reason"
                                            class="badge badge-warning badge-xs font-medium"
                                        >
                                            {{ reason }}
                                        </span>
                                    </div>
                                </div>
                                <Button
                                    size="xs"
                                    variant="outline"
                                    class="shrink-0"
                                    @click="useExistingCustomerMatch(match)"
                                >
                                    Use Existing
                                </Button>
                            </div>
                        </div>

                        <div class="flex flex-wrap justify-end gap-2 pt-1">
                            <Button size="xs" variant="ghost" @click="duplicateMatches = []">Edit Details</Button>
                            <Button size="xs" variant="secondary" :disabled="form.processing" @click="submitCustomer(true)">
                                Save Anyway
                            </Button>
                        </div>
                    </div>

                    <div class="modal-action">
                        <Button variant="outline" @click="showModal = false">Cancel</Button>
                        <Button type="submit" :disabled="form.processing || checkingDuplicates">
                            {{ checkingDuplicates ? 'Checking...' : form.processing ? 'Saving...' : 'Save' }}
                        </Button>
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
                        <p v-if="historyDrawer.customer.secondary_name" class="text-xs font-medium text-base-content/75">
                            Name: {{ historyDrawer.customer.secondary_name }}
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
