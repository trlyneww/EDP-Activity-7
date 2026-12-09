<script setup>
import { computed, ref, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import Input from '@/Components/ui/Input.vue';
import SortableHeader from '@/Components/ui/SortableHeader.vue';
import { useConfirm } from '@/composables/useConfirm';
import {
    PERSONNEL_STATUS_LABELS,
    PERSONNEL_STATUS_BUBBLE_CLASS,
    PERSONNEL_ROLE_LABELS,
    PERSONNEL_ROLE_BADGE_VARIANT,
} from '@/lib/statusStyles';
import { Calculator, Check, Plus, Search, Edit3, Trash2, X, Phone } from 'lucide-vue-next';

const props = defineProps({
    personnel: { type: Array, required: true },
    summary: { type: Object, required: true },
    roles: { type: Array, default: () => ['sales_handler', 'driver', 'family_helper'] },
    filters: { type: Object, required: true },
});

const searchInput = ref(props.filters.search ?? '');
const statusFilter = ref(props.filters.status ?? '');
const roleFilter = ref(props.filters.role ?? '');
const dateFrom = ref(props.filters.date_from ?? '');
const dateTo = ref(props.filters.date_to ?? '');
const sortBy = ref(props.filters.sort ?? 'total_earnings');
const sortDir = ref(props.filters.dir ?? 'desc');
const showModal = ref(false);
const editingId = ref(null);
const commissionPercent = ref(10);

const { confirmAction } = useConfirm();

const form = useForm({
    first_name: '',
    last_name: '',
    role: 'sales_handler',
    default_commission_rate: 0.1,
    default_trip_fee: 0,
    contact_no: '',
    email: '',
    address: '',
    status: 'active',
});

const ROLE_DEFAULT_COMMISSION = {
    sales_handler: 10,
    driver: 0,
    family_helper: 0,
};

const ROLE_DEFAULT_TRIP_FEE = {
    sales_handler: 0,
    driver: 1000,
    family_helper: 0,
};

const onRoleChange = () => {
    if (!editingId.value) {
        commissionPercent.value = ROLE_DEFAULT_COMMISSION[form.role] ?? 0;
        form.default_trip_fee = ROLE_DEFAULT_TRIP_FEE[form.role] ?? 0;
    } else if (form.role === 'driver' && Number(form.default_trip_fee || 0) === 0) {
        form.default_trip_fee = 1000;
    } else if (form.role === 'family_helper') {
        commissionPercent.value = 0;
        form.default_trip_fee = 0;
    }
};

const openCreate = () => {
    editingId.value = null;
    form.reset();
    form.role = 'sales_handler';
    commissionPercent.value = 10;
    form.default_commission_rate = 0.1;
    form.default_trip_fee = 0;
    form.status = 'active';
    showModal.value = true;
};

const openEdit = (p) => {
    editingId.value = p.id;
    form.first_name = p.first_name;
    form.last_name = p.last_name;
    form.role = p.role ?? 'sales_handler';
    commissionPercent.value = Number(((Number(p.default_commission_rate ?? 0)) * 100).toFixed(2));
    form.default_commission_rate = Number(p.default_commission_rate ?? 0);
    form.default_trip_fee = Number(p.default_trip_fee ?? 0);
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

    form.default_commission_rate = Number((Math.max(0, Math.min(100, Number(commissionPercent.value || 0))) / 100).toFixed(4));
    form.default_trip_fee = Number(Math.max(0, Number(form.default_trip_fee || 0)).toFixed(2));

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
    const isDefaultSort = sortBy.value === 'total_earnings' && sortDir.value === 'desc';
    router.get(
        '/personnel',
        {
            search: searchInput.value || undefined,
            status: statusFilter.value || undefined,
            role: roleFilter.value || undefined,
            date_from: dateFrom.value || undefined,
            date_to: dateTo.value || undefined,
            sort: isDefaultSort ? undefined : sortBy.value,
            dir: isDefaultSort ? undefined : sortDir.value,
        },
        { preserveState: true, replace: true },
    );
};

const clearDateFilters = () => {
    dateFrom.value = '';
    dateTo.value = '';
    applyFilters();
};

const descDefaultCols = new Set(['orders_count', 'trips_count', 'net_sales', 'commission_total', 'driver_fee_total', 'total_earnings']);
const toggleSort = (col) => {
    if (sortBy.value === col) {
        sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc';
    } else {
        sortBy.value = col;
        sortDir.value = descDefaultCols.has(col) ? 'desc' : 'asc';
    }
    applyFilters();
};

const salesHandlers = computed(() => props.personnel.filter((p) => p.role === 'sales_handler'));
const previewHandlerId = ref(salesHandlers.value[0]?.id ?? '');
const previewRatePct = ref(
    salesHandlers.value[0]
        ? Number(((salesHandlers.value[0].default_commission_rate ?? 0.1) * 100).toFixed(1))
        : 10,
);

const previewHandler = computed(() =>
    salesHandlers.value.find((p) => Number(p.id) === Number(previewHandlerId.value)) ?? salesHandlers.value[0] ?? null,
);

watch(previewHandler, (handler) => {
    if (handler && previewHandlerId.value !== handler.id) {
        previewHandlerId.value = handler.id;
    }
});

const selectPreviewHandler = (id) => {
    previewHandlerId.value = id;
    const h = salesHandlers.value.find((p) => Number(p.id) === Number(id));
    if (h) {
        previewRatePct.value = Number(((h.default_commission_rate ?? 0.1) * 100).toFixed(1));
    }
};

const previewEstimatedPay = computed(() => {
    if (!previewHandler.value) return 0;
    const profit = Number(previewHandler.value.eligible_profit || 0);
    const pct = Math.max(0, Math.min(100, Number(previewRatePct.value || 0)));
    return Number((profit * (pct / 100)).toFixed(2));
});

const previewRemainingProfit = computed(() => {
    if (!previewHandler.value) return 0;
    return Math.max(0, Number(previewHandler.value.eligible_profit || 0) - previewEstimatedPay.value);
});

const applyPreviewRateAsDefault = async () => {
    if (!previewHandler.value) return;
    const pct = Math.max(0, Math.min(100, Number(previewRatePct.value || 0)));
    const ok = await confirmAction({
        title: `Set ${pct}% Default Rate for ${previewHandler.value.full_name}?`,
        message: `New orders assigned to ${previewHandler.value.full_name} will default to ${pct}% of profit after delivery costs.`,
        detail: 'Existing completed orders will keep their recorded amounts unless edited.',
        confirmText: 'Proceed',
        cancelText: 'Cancel',
    });
    if (!ok) return;

    router.patch(
        `/personnel/${previewHandler.value.id}/rate`,
        { default_commission_rate: Number((pct / 100).toFixed(4)) },
        { preserveScroll: true },
    );
};

const formatCurrency = (value) =>
    new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value || 0));

const formatRatePct = (rate) => `${Number(((Number(rate || 0)) * 100).toFixed(1))}%`;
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
                <div class="stat-title text-base-content/70">Active Staff</div>
                <div class="stat-value text-2xl">{{ summary.active_personnel }} / {{ summary.total_personnel }}</div>
                <div class="stat-desc text-base-content/65">
                    {{ summary.total_assigned_orders }} orders · {{ summary.total_completed_trips }} trips
                </div>
            </div>
            <div class="stat">
                <div class="stat-title text-base-content/70">Sales Commissions</div>
                <div class="stat-value text-2xl text-info">{{ formatCurrency(summary.total_commissions) }}</div>
                <div class="stat-desc text-base-content/65">From sales handlers</div>
            </div>
            <div class="stat">
                <div class="stat-title text-base-content/70">Driver Trip Fees</div>
                <div class="stat-value text-2xl text-warning">{{ formatCurrency(summary.total_driver_fees) }}</div>
                <div class="stat-desc text-base-content/65">Per completed delivery</div>
            </div>
            <div class="stat">
                <div class="stat-title text-base-content/70">Total Staff Pay</div>
                <div class="stat-value text-2xl text-primary">{{ formatCurrency(summary.total_earnings) }}</div>
                <div class="stat-desc text-base-content/65">Commissions + driver contracts</div>
            </div>
        </div>

        <Card>
            <div class="flex flex-wrap items-end gap-3">
                <form class="w-full sm:flex-1 sm:min-w-56 flex gap-2" @submit.prevent="applyFilters">
                    <label class="input input-sm bg-base-100 border-primary/30 flex items-center gap-2 flex-1 min-w-0">
                        <Search class="w-4 h-4 text-base-content/50 shrink-0" />
                        <input v-model="searchInput" type="search" placeholder="Search name, contact, email..." class="grow min-w-0" />
                    </label>
                    <Button type="submit" size="sm" variant="secondary">Search</Button>
                </form>

                <select v-model="roleFilter" class="select select-sm bg-base-100 border-primary/30 w-full sm:w-auto" @change="applyFilters">
                    <option value="">All Roles</option>
                    <option v-for="r in roles" :key="r" :value="r">{{ PERSONNEL_ROLE_LABELS[r] ?? r }}</option>
                </select>

                <select v-model="statusFilter" class="select select-sm bg-base-100 border-primary/30 w-full sm:w-auto" @change="applyFilters">
                    <option value="">All Statuses</option>
                    <option value="active">Active</option>
                    <option value="inactive">Inactive</option>
                </select>

                <div class="flex flex-wrap items-center gap-2 w-full sm:w-auto">
                    <input v-model="dateFrom" type="date" aria-label="From Date" class="input input-sm bg-base-100 border-primary/30 flex-1 sm:w-auto" @change="applyFilters" />
                    <span class="text-xs text-base-content/60">to</span>
                    <input v-model="dateTo" type="date" aria-label="To Date" class="input input-sm bg-base-100 border-primary/30 flex-1 sm:w-auto" @change="applyFilters" />
                    <Button v-if="dateFrom || dateTo" size="xs" variant="ghost" @click="clearDateFilters">Clear</Button>
                </div>
            </div>
        </Card>

        <Card v-if="previewHandler" class="border-info/30 bg-info/5">
            <template #header>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex items-center gap-2">
                        <Calculator class="w-4 h-4 text-info" />
                        <h2 class="text-sm font-bold text-base-content">Sales Handler Rate Preview</h2>
                    </div>
                    <span class="text-xs text-base-content/65">
                        Test percentages against eligible profit (after plant costs &amp; delivery fees)
                    </span>
                </div>
            </template>

            <div class="grid grid-cols-1 lg:grid-cols-12 gap-4 items-end">
                <div class="lg:col-span-3">
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Sales Handler</legend>
                        <select
                            :value="previewHandler.id"
                            class="select select-sm w-full bg-base-100 border-primary/30"
                            @change="selectPreviewHandler($event.target.value)"
                        >
                            <option v-for="h in salesHandlers" :key="h.id" :value="h.id">
                                {{ h.full_name }} (Current: {{ formatRatePct(h.default_commission_rate) }})
                            </option>
                        </select>
                    </fieldset>
                </div>

                <div class="lg:col-span-4 space-y-1.5">
                    <div class="text-xs font-semibold text-base-content/80">Test Percentage</div>
                    <div class="flex flex-wrap items-center gap-1.5">
                        <button
                            v-for="preset in [5, 8, 10, 12, 15]"
                            :key="preset"
                            type="button"
                            :class="['btn btn-xs', Number(previewRatePct) === preset ? 'btn-primary' : 'btn-ghost bg-base-100 border border-base-300']"
                            @click="previewRatePct = preset"
                        >
                            {{ preset }}%
                        </button>
                        <label class="input input-xs w-20 bg-base-100 border-primary/30 flex items-center gap-1">
                            <input v-model.number="previewRatePct" type="number" step="0.5" min="0" max="100" class="w-full" />
                            <span>%</span>
                        </label>
                    </div>
                </div>

                <div class="lg:col-span-3 grid grid-cols-3 gap-2 rounded-box bg-base-100 border border-base-300 px-3 py-2 text-xs">
                    <div>
                        <div class="text-[10px] uppercase text-base-content/60">Eligible Profit</div>
                        <div class="font-bold">{{ formatCurrency(previewHandler.eligible_profit) }}</div>
                    </div>
                    <div>
                        <div class="text-[10px] uppercase text-info">Handler Pay</div>
                        <div class="font-bold text-info">{{ formatCurrency(previewEstimatedPay) }}</div>
                    </div>
                    <div>
                        <div class="text-[10px] uppercase text-primary">Owner Keeps</div>
                        <div class="font-bold text-primary">{{ formatCurrency(previewRemainingProfit) }}</div>
                    </div>
                </div>

                <div class="lg:col-span-2 flex justify-end">
                    <Button size="sm" class="w-full" @click="applyPreviewRateAsDefault">
                        <Check class="w-3.5 h-3.5" />
                        Apply {{ previewRatePct }}%
                    </Button>
                </div>
            </div>
        </Card>

        <Card>
            <!-- Mobile Card View -->
            <div class="md:hidden space-y-3">
                <div v-if="personnel.length === 0" class="py-8 text-center text-sm text-base-content/65">
                    No personnel records match this filter. Click <span class="font-semibold">Add Personnel</span> to register staff or drivers.
                </div>
                <div
                    v-for="p in personnel"
                    :key="`mob-${p.id}`"
                    class="rounded-box border border-primary/20 bg-base-100 p-3.5 space-y-2.5 shadow-2xs"
                >
                    <div class="flex items-start justify-between gap-2">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span class="font-semibold text-base-content">{{ p.full_name }}</span>
                                <Badge :variant="PERSONNEL_ROLE_BADGE_VARIANT[p.role] ?? 'default'">
                                    {{ PERSONNEL_ROLE_LABELS[p.role] ?? p.role }}
                                </Badge>
                            </div>
                            <div class="text-[11px] text-base-content/65 mt-0.5">
                                <template v-if="p.role === 'driver'">Default: {{ formatCurrency(p.default_trip_fee) }} / trip</template>
                                <template v-else-if="p.role === 'sales_handler'">Default: {{ formatRatePct(p.default_commission_rate) }} of profit</template>
                                <template v-else>No automatic pay</template>
                            </div>
                            <a
                                v-if="p.contact_no"
                                :href="`tel:${p.contact_no}`"
                                class="inline-flex items-center gap-1 text-xs text-primary font-medium mt-1"
                            >
                                <Phone class="w-3 h-3" />
                                {{ p.contact_no }}
                            </a>
                        </div>
                        <div class="text-right shrink-0 text-xs text-base-content/70">
                            <div>{{ p.orders_count }} order(s)</div>
                            <div v-if="p.trips_count > 0" class="text-warning font-semibold">{{ p.trips_count }} trip(s)</div>
                        </div>
                    </div>

                    <div class="grid grid-cols-3 gap-2 rounded-box bg-base-200/70 p-2 text-xs text-center">
                        <div>
                            <div class="text-[10px] uppercase text-base-content/60">Sales Comm</div>
                            <div class="font-semibold text-info">{{ formatCurrency(p.commission_total) }}</div>
                        </div>
                        <div>
                            <div class="text-[10px] uppercase text-base-content/60">Driver Fees</div>
                            <div class="font-semibold text-warning">{{ formatCurrency(p.driver_fee_total) }}</div>
                        </div>
                        <div>
                            <div class="text-[10px] uppercase text-base-content/60">Total</div>
                            <div class="font-bold text-primary">{{ formatCurrency(p.total_earnings) }}</div>
                        </div>
                    </div>

                    <div class="flex items-center justify-between gap-2 pt-2 border-t border-base-200">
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

                        <div class="flex items-center gap-1">
                            <Button size="xs" variant="ghost" title="Edit" @click="openEdit(p)">
                                <Edit3 class="w-4 h-4" />
                            </Button>
                            <Button size="xs" variant="ghost" title="Remove" @click="removePerson(p)">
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
                            <SortableHeader label="Name & Role" column="name" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Contact" column="contact_no" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Status" column="status" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Orders / Trips" column="orders_count" align="right" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Net Sales" column="net_sales" align="right" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Sales Comm" column="commission_total" align="right" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Driver Fees" column="driver_fee_total" align="right" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Total Earned" column="total_earnings" align="right" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <th class="text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="personnel.length === 0">
                            <td colspan="9" class="py-8 text-center text-sm text-base-content/65">
                                No personnel records match this filter. Click <span class="font-semibold">Add Personnel</span> to register staff or drivers.
                            </td>
                        </tr>
                        <tr v-for="p in personnel" :key="p.id">
                            <td>
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span class="font-semibold text-base-content">{{ p.full_name }}</span>
                                    <Badge :variant="PERSONNEL_ROLE_BADGE_VARIANT[p.role] ?? 'default'">
                                        {{ PERSONNEL_ROLE_LABELS[p.role] ?? p.role }}
                                    </Badge>
                                </div>
                                <div class="text-[11px] text-base-content/65">
                                    <template v-if="p.role === 'driver'">Default: {{ formatCurrency(p.default_trip_fee) }} / trip</template>
                                    <template v-else-if="p.role === 'sales_handler'">Default: {{ formatRatePct(p.default_commission_rate) }} of profit</template>
                                    <template v-else>No automatic pay</template>
                                </div>
                            </td>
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
                            <td class="text-right text-xs">
                                <div>{{ p.orders_count }} order(s)</div>
                                <div v-if="p.trips_count > 0" class="text-warning font-semibold">{{ p.trips_count }} trip(s)</div>
                            </td>
                            <td class="text-right font-medium">{{ formatCurrency(p.net_sales) }}</td>
                            <td class="text-right font-medium text-info">{{ formatCurrency(p.commission_total) }}</td>
                            <td class="text-right font-medium text-warning">{{ formatCurrency(p.driver_fee_total) }}</td>
                            <td class="text-right font-bold text-primary">{{ formatCurrency(p.total_earnings) }}</td>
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

        <div v-if="showModal" class="modal modal-open modal-bottom sm:modal-middle">
            <div class="modal-box max-w-md max-h-[90dvh] overflow-y-auto bg-base-100 text-base-content border border-primary/25 space-y-4">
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
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Role</legend>
                            <select v-model="form.role" class="select w-full bg-base-100 border-primary/30" @change="onRoleChange">
                                <option v-for="r in roles" :key="r" :value="r">{{ PERSONNEL_ROLE_LABELS[r] ?? r }}</option>
                            </select>
                        </fieldset>
                        <fieldset v-if="form.role === 'driver'" class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Default Contract Fee (₱)</legend>
                            <Input v-model.number="form.default_trip_fee" type="number" step="50" min="0" />
                        </fieldset>
                        <fieldset v-else-if="form.role === 'sales_handler'" class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Default Commission (%)</legend>
                            <Input v-model.number="commissionPercent" type="number" step="0.5" min="0" max="100" />
                        </fieldset>
                        <div v-else class="flex items-center text-xs text-base-content/65 pt-5">
                            No automatic commission or trip fee
                        </div>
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
