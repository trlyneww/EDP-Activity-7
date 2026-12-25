<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import Input from '@/Components/ui/Input.vue';
import CompactStatStrip from '@/Components/ui/CompactStatStrip.vue';
import StatusSelect from '@/Components/ui/StatusSelect.vue';
import ReceiptModal from '@/Components/Orders/ReceiptModal.vue';
import IncomeTrendChart from '@/Components/Personnel/IncomeTrendChart.vue';
import OrderMathDrawer from '@/Components/Personnel/OrderMathDrawer.vue';
import RecordPayoutModal from '@/Components/Personnel/RecordPayoutModal.vue';
import { formatCompactCurrency } from '@/lib/formatters';
import { formatMonthLabel } from '@/lib/trendSeries';
import { useConfirm } from '@/composables/useConfirm';
import {
    ORDER_STATUS_BADGE_VARIANT,
    ORDER_STATUS_LABELS,
    PERSONNEL_ROLE_BADGE_VARIANT,
    PERSONNEL_ROLE_LABELS,
    PERSONNEL_STATUS_BUBBLE_CLASS,
    PERSONNEL_STATUS_DOT_CLASS,
    PERSONNEL_STATUS_LABELS,
    PRICE_TYPE_LABELS,
} from '@/lib/statusStyles';
import {
    ArrowLeft,
    Calendar,
    ChevronDown,
    Download,
    Edit3,
    Mail,
    MapPin,
    Phone,
    Plus,
    Receipt,
    Search,
    Trash2,
    Truck,
    Users,
    Wallet,
    X,
} from 'lucide-vue-next';

const props = defineProps({
    person: { type: Object, required: true },
    summary: { type: Object, required: true },
    lifetime: { type: Object, required: true },
    incomeTrends: { type: Object, default: () => ({ daily: [], weekly: [], monthly: [], yearly: [] }) },
    monthlyBreakdown: { type: Array, default: () => [] },
    commissionHistory: { type: Array, default: () => [] },
    tripHistory: { type: Array, default: () => [] },
    payouts: { type: Array, default: () => [] },
    allTimePayoutsCount: { type: Number, default: 0 },
    roles: { type: Array, default: () => ['sales_handler', 'driver', 'family_helper'] },
    filters: { type: Object, required: true },
});

const { confirmAction } = useConfirm();

const dateFrom = ref(props.filters.date_from ?? '');
const dateTo = ref(props.filters.date_to ?? '');
const historyScope = ref('earned'); // 'earned' | 'pending' | 'all'
const historySearch = ref('');
const expandedOrderId = ref(null);
const showAllMonths = ref(false);
const receiptOrder = ref(null);
const showEditModal = ref(false);
const showPayoutModal = ref(false);
const editingPayout = ref(null);
const commissionPercent = ref(Number((Number(props.person.default_commission_rate ?? 0) * 100).toFixed(2)));

const lockedPersonnelOptions = computed(() => [
    {
        id: props.person.id,
        full_name: props.person.full_name,
        role: props.person.role,
        unpaid_balance: Number(props.lifetime.unpaid_balance ?? props.summary.unpaid_balance ?? 0),
    },
]);

const openRecordPayout = () => {
    editingPayout.value = null;
    showPayoutModal.value = true;
};

const openEditPayout = (payout) => {
    editingPayout.value = payout;
    showPayoutModal.value = true;
};

const deletePayout = async (payout) => {
    const ok = await confirmAction({
        title: 'Delete Payout Record?',
        message: `Remove payout of ${formatCurrency(payout.amount)} (${payout.payout_date})?`,
        detail: `This amount will be added back to ${props.person.full_name}’s unpaid balance.`,
        confirmText: 'Proceed',
        cancelText: 'Cancel',
        variant: 'destructive',
    });
    if (!ok) return;
    router.delete(`/personnel/payouts/${payout.id}`, { preserveScroll: true });
};

const toggleOrderMath = (orderId) => {
    expandedOrderId.value = expandedOrderId.value === orderId ? null : orderId;
};

const editForm = useForm({
    first_name: props.person.first_name ?? '',
    last_name: props.person.last_name ?? '',
    role: props.person.role ?? 'sales_handler',
    default_commission_rate: Number(props.person.default_commission_rate ?? 0),
    default_trip_fee: Number(props.person.default_trip_fee ?? 0),
    contact_no: props.person.contact_no ?? '',
    email: props.person.email ?? '',
    address: props.person.address ?? '',
    status: props.person.status ?? 'active',
});

const openEdit = () => {
    editForm.clearErrors();
    editForm.first_name = props.person.first_name ?? '';
    editForm.last_name = props.person.last_name ?? '';
    editForm.role = props.person.role ?? 'sales_handler';
    commissionPercent.value = Number((Number(props.person.default_commission_rate ?? 0) * 100).toFixed(2));
    editForm.default_commission_rate = Number(props.person.default_commission_rate ?? 0);
    editForm.default_trip_fee = Number(props.person.default_trip_fee ?? 0);
    editForm.contact_no = props.person.contact_no ?? '';
    editForm.email = props.person.email ?? '';
    editForm.address = props.person.address ?? '';
    editForm.status = props.person.status ?? 'active';
    showEditModal.value = true;
};

const onRoleChange = () => {
    if (editForm.role === 'driver' && Number(editForm.default_trip_fee || 0) === 0) {
        editForm.default_trip_fee = 1000;
    } else if (editForm.role === 'family_helper') {
        commissionPercent.value = 0;
        editForm.default_trip_fee = 0;
    }
};

const submitEdit = async () => {
    const fullName = `${editForm.first_name ?? ''} ${editForm.last_name ?? ''}`.trim() || props.person.full_name;
    const ok = await confirmAction({
        title: 'Update Personnel?',
        message: `Save personnel record for '${fullName}'?`,
        confirmText: 'Proceed',
        cancelText: 'No',
    });
    if (!ok) return;

    editForm.default_commission_rate = Number((Math.max(0, Math.min(100, Number(commissionPercent.value || 0))) / 100).toFixed(4));
    editForm.default_trip_fee = Number(Math.max(0, Number(editForm.default_trip_fee || 0)).toFixed(2));

    editForm.put(`/personnel/${props.person.id}`, {
        preserveScroll: true,
        onSuccess: () => {
            showEditModal.value = false;
        },
    });
};

const applyDateFilter = () => {
    router.get(
        `/personnel/${props.person.id}`,
        {
            date_from: dateFrom.value || undefined,
            date_to: dateTo.value || undefined,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    );
};

const toIsoDate = (d) => {
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${y}-${m}-${day}`;
};

const applyPreset = (preset) => {
    const now = new Date();
    if (preset === 'all') {
        dateFrom.value = '';
        dateTo.value = '';
    } else if (preset === 'this_month') {
        dateFrom.value = toIsoDate(new Date(now.getFullYear(), now.getMonth(), 1));
        dateTo.value = toIsoDate(now);
    } else if (preset === 'last_30') {
        const start = new Date(now);
        start.setDate(start.getDate() - 29);
        dateFrom.value = toIsoDate(start);
        dateTo.value = toIsoDate(now);
    }
    applyDateFilter();
};

const hasDateFilter = computed(() => Boolean(dateFrom.value || dateTo.value));

const exportCsvUrl = computed(() => {
    const params = new URLSearchParams();
    if (dateFrom.value) params.set('date_from', dateFrom.value);
    if (dateTo.value) params.set('date_to', dateTo.value);
    const qs = params.toString();
    return qs ? `/personnel/${props.person.id}/export/csv?${qs}` : `/personnel/${props.person.id}/export/csv`;
});

const formatCurrency = (value) =>
    new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value || 0));

const formatRatePct = (rate) => `${Number((Number(rate || 0) * 100).toFixed(1))}%`;

const formatMonth = (key) => (key === 'Undated' ? 'Undated Orders' : formatMonthLabel(key));

const profileStats = computed(() => {
    const primaryComm = Number(props.summary.primary_commission_total || 0);
    const secondaryComm = Number(props.summary.secondary_commission_total || 0);
    const commDesc =
        secondaryComm > 0
            ? `Primary ${formatCurrency(primaryComm)} · Assists ${formatCurrency(secondaryComm)}`
            : props.summary.pending_orders_count > 0
              ? `${props.summary.orders_count} completed · ${props.summary.pending_orders_count} pending`
              : `${props.summary.orders_count} completed order(s)`;

    return [
        {
            label: hasDateFilter.value ? 'Period Earnings' : 'Total Earnings',
            mobileLabel: 'Earned',
            value: formatCurrency(props.summary.total_earnings),
            mobileValue: formatCompactCurrency(props.summary.total_earnings),
            valueClass: 'text-primary',
            desc: hasDateFilter.value
                ? `All-time: ${formatCurrency(props.lifetime.total_earnings)}`
                : 'Commissions + driver fees',
            title: formatCurrency(props.summary.total_earnings),
        },
        {
            label: 'Unpaid Balance',
            mobileLabel: 'Unpaid',
            value: formatCurrency(props.lifetime.unpaid_balance),
            mobileValue: formatCompactCurrency(props.lifetime.unpaid_balance),
            valueClass: Number(props.lifetime.unpaid_balance || 0) > 0 ? 'text-warning' : 'text-success',
            desc: `All-time paid: ${formatCurrency(props.lifetime.total_paid)}`,
            title: formatCurrency(props.lifetime.unpaid_balance),
        },
        {
            label: 'Sales Commissions',
            mobileLabel: 'Comm.',
            value: formatCurrency(props.summary.commission_total),
            mobileValue: formatCompactCurrency(props.summary.commission_total),
            valueClass: 'text-info',
            desc: commDesc,
            title: formatCurrency(props.summary.commission_total),
        },
        {
            label: 'Driver Trip Fees',
            mobileLabel: 'Trips',
            value: formatCurrency(props.summary.driver_fee_total),
            mobileValue: formatCompactCurrency(props.summary.driver_fee_total),
            valueClass: 'text-warning',
            desc: `${props.summary.trips_count} completed trip(s)`,
            title: formatCurrency(props.summary.driver_fee_total),
        },
    ];
});

const earnedCount = computed(() => props.commissionHistory.filter((r) => r.is_realized).length);
const pendingCount = computed(() => props.commissionHistory.filter((r) => r.is_pending).length);

const filteredCommissionHistory = computed(() => {
    const q = historySearch.value.trim().toLowerCase();
    return props.commissionHistory.filter((row) => {
        if (historyScope.value === 'earned' && !row.is_realized) return false;
        if (historyScope.value === 'pending' && !row.is_pending) return false;
        if (q === '') return true;

        const haystack = [
            `#${row.order_id}`,
            row.customer_name,
            row.customer_address,
            row.ordered_at,
            row.delivered_at,
            row.co_staff_name,
            ...(row.invoice_order?.items ?? []).map((i) => i.plant_name),
        ]
            .filter(Boolean)
            .join(' ')
            .toLowerCase();

        return haystack.includes(q);
    });
});

const visibleMonths = computed(() =>
    showAllMonths.value ? props.monthlyBreakdown : props.monthlyBreakdown.slice(0, 6),
);

const showTripsSection = computed(() => props.person.role === 'driver' || props.tripHistory.length > 0);
</script>

<template>
    <Head :title="`${person.full_name} · Earnings Profile`" />

    <AppLayout>
        <template #header>
            <div class="flex items-center gap-2 min-w-0">
                <Link
                    href="/personnel"
                    class="btn btn-ghost btn-xs sm:btn-sm btn-square shrink-0"
                    title="Back to Personnel"
                >
                    <ArrowLeft class="w-4 h-4" />
                </Link>
                <h1 class="font-display text-base sm:text-lg uppercase text-primary truncate">
                    {{ person.full_name }}
                </h1>
            </div>
        </template>

        <template #actions>
            <div class="flex flex-wrap items-center gap-2">
                <Button size="sm" @click="openRecordPayout">
                    <Wallet class="w-4 h-4" />
                    <span class="hidden sm:inline">Record Payout</span>
                    <span class="sm:hidden">Pay</span>
                </Button>
                <a :href="exportCsvUrl" class="btn btn-sm btn-outline btn-primary gap-1.5">
                    <Download class="w-4 h-4" />
                    <span class="hidden sm:inline">Export CSV</span>
                    <span class="sm:hidden">CSV</span>
                </a>
                <Button size="sm" variant="secondary" @click="openEdit">
                    <Edit3 class="w-4 h-4" />
                    <span class="hidden sm:inline">Edit Profile</span>
                    <span class="sm:hidden">Edit</span>
                </Button>
            </div>
        </template>

        <!-- Profile Header Details + Date Filter -->
        <Card>
            <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
                <div class="space-y-1.5 min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                        <Badge :variant="PERSONNEL_ROLE_BADGE_VARIANT[person.role] ?? 'default'">
                            {{ PERSONNEL_ROLE_LABELS[person.role] ?? person.role }}
                        </Badge>
                        <Badge :variant="person.status === 'active' ? 'success' : 'outline'">
                            {{ PERSONNEL_STATUS_LABELS[person.status] ?? person.status }}
                        </Badge>
                        <span class="text-xs font-semibold text-base-content/75">
                            <template v-if="person.role === 'driver'">
                                Default Trip Fee: {{ formatCurrency(person.default_trip_fee) }} / trip
                            </template>
                            <template v-else-if="person.role === 'sales_handler'">
                                Default Rate: {{ formatRatePct(person.default_commission_rate) }} of order profit
                            </template>
                            <template v-else>
                                Default Rate: {{ formatRatePct(person.default_commission_rate) }}
                            </template>
                        </span>
                    </div>

                    <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-base-content/75">
                        <a
                            v-if="person.contact_no"
                            :href="`tel:${person.contact_no}`"
                            class="inline-flex items-center gap-1 hover:text-primary font-medium"
                        >
                            <Phone class="w-3.5 h-3.5 text-primary shrink-0" />
                            {{ person.contact_no }}
                        </a>
                        <span v-if="person.email" class="inline-flex items-center gap-1">
                            <Mail class="w-3.5 h-3.5 text-primary shrink-0" />
                            {{ person.email }}
                        </span>
                        <span v-if="person.address" class="inline-flex items-center gap-1">
                            <MapPin class="w-3.5 h-3.5 text-primary shrink-0" />
                            {{ person.address }}
                        </span>
                        <span v-if="!person.contact_no && !person.email && !person.address" class="text-base-content/55">
                            No contact details saved yet
                        </span>
                    </div>
                </div>

                <!-- Date Range Controls -->
                <div class="flex flex-wrap items-center gap-2 shrink-0">
                    <div class="join">
                        <button
                            type="button"
                            :class="['btn btn-xs join-item', !hasDateFilter ? 'btn-primary' : 'btn-ghost bg-base-200']"
                            @click="applyPreset('all')"
                        >
                            All Time
                        </button>
                        <button
                            type="button"
                            class="btn btn-xs join-item btn-ghost bg-base-200"
                            @click="applyPreset('this_month')"
                        >
                            This Month
                        </button>
                        <button
                            type="button"
                            class="btn btn-xs join-item btn-ghost bg-base-200"
                            @click="applyPreset('last_30')"
                        >
                            30 Days
                        </button>
                    </div>

                    <div class="flex items-center gap-1.5 w-full sm:w-auto">
                        <input
                            v-model="dateFrom"
                            type="date"
                            aria-label="From Date"
                            class="input input-xs sm:input-sm bg-base-100 border-primary/30 flex-1 sm:w-auto"
                            @change="applyDateFilter"
                        />
                        <span class="text-xs text-base-content/60">to</span>
                        <input
                            v-model="dateTo"
                            type="date"
                            aria-label="To Date"
                            class="input input-xs sm:input-sm bg-base-100 border-primary/30 flex-1 sm:w-auto"
                            @change="applyDateFilter"
                        />
                    </div>
                </div>
            </div>
        </Card>

        <CompactStatStrip :items="profileStats" />

        <!-- Income Breakdown Chart -->
        <Card>
            <template #header>
                <div>
                    <h2 class="text-sm font-bold text-base-content">Income Breakdown Chart</h2>
                    <p class="text-xs text-base-content/65">
                        Primary sales commissions, pick-up assists, and driver trip fees by delivery / pick-up date
                    </p>
                </div>
            </template>

            <IncomeTrendChart :trends="incomeTrends" default-period="monthly" />
        </Card>

        <!-- Monthly Earnings Breakdown -->
        <Card v-if="monthlyBreakdown.length > 0">
            <template #header>
                <div class="flex items-center justify-between gap-2">
                    <div class="flex items-center gap-2">
                        <Calendar class="w-4 h-4 text-primary shrink-0" />
                        <h2 class="text-sm font-bold text-base-content">Monthly Earnings Breakdown</h2>
                    </div>
                    <Badge variant="outline">{{ monthlyBreakdown.length }} month(s)</Badge>
                </div>
            </template>

            <div class="overflow-x-auto">
                <table class="table table-zebra table-xs sm:table-sm w-full">
                    <thead>
                        <tr class="text-[11px] uppercase tracking-wider text-base-content/70">
                            <th>Month</th>
                            <th class="text-right">Orders / Trips</th>
                            <th class="text-right hidden sm:table-cell">Order Profit</th>
                            <th class="text-right">Commissions</th>
                            <th class="text-right">Driver Fees</th>
                            <th class="text-right">Total Earned</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in visibleMonths" :key="row.month">
                            <td class="font-semibold text-base-content whitespace-nowrap">
                                {{ formatMonth(row.month) }}
                            </td>
                            <td class="text-right text-xs whitespace-nowrap">
                                <span v-if="row.orders_count > 0">{{ row.orders_count }} order(s)</span>
                                <span v-if="row.orders_count > 0 && row.trips_count > 0" class="text-base-content/45"> · </span>
                                <span v-if="row.trips_count > 0" class="text-warning font-semibold">{{ row.trips_count }} trip(s)</span>
                            </td>
                            <td class="text-right tabular-nums hidden sm:table-cell">
                                {{ formatCurrency(row.order_profit) }}
                            </td>
                            <td class="text-right font-medium text-info tabular-nums whitespace-nowrap">
                                {{ formatCurrency(row.commission_total) }}
                            </td>
                            <td class="text-right font-medium text-warning tabular-nums whitespace-nowrap">
                                {{ formatCurrency(row.driver_fee_total) }}
                            </td>
                            <td class="text-right font-bold text-primary tabular-nums whitespace-nowrap">
                                {{ formatCurrency(row.total_earnings) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div v-if="monthlyBreakdown.length > 6" class="flex justify-center pt-3">
                <button
                    type="button"
                    class="btn btn-xs btn-ghost text-primary gap-1"
                    @click="showAllMonths = !showAllMonths"
                >
                    <span>{{ showAllMonths ? 'Show recent 6 months' : `Show all ${monthlyBreakdown.length} months` }}</span>
                    <ChevronDown :class="['w-3.5 h-3.5 transition-transform', showAllMonths ? 'rotate-180' : '']" />
                </button>
            </div>
        </Card>

        <!-- Commission History (Orders) -->
        <Card>
            <template #header>
                <div class="flex flex-wrap items-center justify-between gap-2.5">
                    <div class="flex items-center gap-2">
                        <Wallet class="w-4 h-4 text-info shrink-0" />
                        <h2 class="text-sm font-bold text-base-content">Commission History</h2>
                        <Badge variant="outline">{{ filteredCommissionHistory.length }}</Badge>
                    </div>

                    <div class="flex flex-wrap items-center gap-2 w-full sm:w-auto">
                        <div class="join">
                            <button
                                type="button"
                                :class="['btn btn-xs join-item', historyScope === 'earned' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                                @click="historyScope = 'earned'"
                            >
                                Earned ({{ earnedCount }})
                            </button>
                            <button
                                type="button"
                                :class="['btn btn-xs join-item', historyScope === 'pending' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                                @click="historyScope = 'pending'"
                            >
                                Pending ({{ pendingCount }})
                            </button>
                            <button
                                type="button"
                                :class="['btn btn-xs join-item', historyScope === 'all' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                                @click="historyScope = 'all'"
                            >
                                All ({{ commissionHistory.length }})
                            </button>
                        </div>

                        <label class="input input-xs bg-base-100 border-primary/30 flex items-center gap-1.5 flex-1 sm:w-52">
                            <Search class="w-3.5 h-3.5 text-base-content/50 shrink-0" />
                            <input
                                v-model="historySearch"
                                type="search"
                                placeholder="Search order #, customer, plant..."
                                class="grow min-w-0"
                            />
                        </label>
                    </div>
                </div>
            </template>

            <div v-if="filteredCommissionHistory.length === 0" class="py-8 text-center text-sm text-base-content/60">
                <template v-if="historyScope === 'earned'">
                    No earned commissions recorded in this period yet.
                </template>
                <template v-else-if="historyScope === 'pending'">
                    No pending assigned orders in this period.
                </template>
                <template v-else>
                    No orders assigned to {{ person.full_name }} match this filter.
                </template>
            </div>

            <template v-else>
                <!-- Mobile Stacked History Cards -->
                <div class="md:hidden space-y-2.5">
                    <div
                        v-for="row in filteredCommissionHistory"
                        :key="`mob-ord-${row.order_id}`"
                        class="rounded-box border border-primary/20 bg-base-100 overflow-hidden shadow-2xs"
                    >
                        <div class="p-3 space-y-2 cursor-pointer" @click="toggleOrderMath(row.order_id)">
                            <div class="flex items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <span class="font-bold text-sm text-primary">#{{ row.order_id }}</span>
                                        <span class="font-semibold text-sm text-base-content truncate">{{ row.customer_name }}</span>
                                    </div>
                                    <div class="text-[11px] text-base-content/65 mt-0.5 flex flex-wrap items-center gap-1.5">
                                        <span>{{ row.earned_date || row.ordered_at }}</span>
                                        <span v-if="row.delivered_at" class="text-success font-medium">· Done {{ row.delivered_at }}</span>
                                        <span>· {{ PRICE_TYPE_LABELS[row.price_type] ?? row.price_type }}</span>
                                    </div>
                                </div>
                                <div class="flex items-center gap-0.5 shrink-0">
                                    <Button
                                        size="xs"
                                        variant="ghost"
                                        title="View Invoice"
                                        @click.stop="receiptOrder = row.invoice_order"
                                    >
                                        <Receipt class="w-4 h-4" />
                                    </Button>
                                    <ChevronDown
                                        :class="[
                                            'w-4 h-4 text-base-content/60 transition-transform',
                                            expandedOrderId === row.order_id ? 'rotate-180 text-primary' : '',
                                        ]"
                                    />
                                </div>
                            </div>

                            <div class="flex flex-wrap items-center gap-1.5 text-[11px]">
                                <Badge :variant="ORDER_STATUS_BADGE_VARIANT[row.status] ?? 'default'">
                                    {{ ORDER_STATUS_LABELS[row.status] ?? row.status }}
                                </Badge>
                                <Badge :variant="row.assignment_role === 'secondary' ? 'purple' : 'info'">
                                    {{ row.assignment_role === 'secondary' ? '2nd Staff (Pick-up)' : 'Primary Handler' }}
                                </Badge>
                                <span v-if="row.co_staff_name" class="text-base-content/65 inline-flex items-center gap-1">
                                    <Users class="w-3 h-3" />
                                    w/ {{ row.co_staff_name }}
                                </span>
                            </div>

                            <div class="grid grid-cols-3 gap-2 rounded-box bg-base-200/70 p-2 text-xs text-center tabular-nums">
                                <div>
                                    <div class="text-[10px] uppercase text-base-content/60">Order Profit</div>
                                    <div class="font-semibold text-base-content">{{ formatCurrency(row.order_profit) }}</div>
                                </div>
                                <div>
                                    <div class="text-[10px] uppercase text-base-content/60">Rate</div>
                                    <div class="font-semibold text-base-content">{{ formatRatePct(row.commission_rate) }}</div>
                                </div>
                                <div>
                                    <div class="text-[10px] uppercase text-base-content/60">
                                        {{ row.is_realized ? 'Earned' : 'Pending' }}
                                    </div>
                                    <div
                                        :class="[
                                            'font-bold',
                                            row.is_realized ? 'text-primary' : 'text-base-content/55',
                                        ]"
                                    >
                                        {{ formatCurrency(row.commission_amount) }}
                                    </div>
                                    <div v-if="row.is_pending && row.projected_commission > 0" class="text-[10px] text-base-content/55">
                                        Est. {{ formatCurrency(row.projected_commission) }}
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div v-if="expandedOrderId === row.order_id" class="px-3 pb-3">
                            <OrderMathDrawer :row="row" @view-invoice="receiptOrder = $event" />
                        </div>
                    </div>
                </div>

                <!-- Desktop Commission History Table -->
                <div class="hidden md:block overflow-x-auto">
                    <table class="table table-zebra table-sm w-full">
                        <thead>
                            <tr class="text-xs uppercase tracking-wider text-base-content/70">
                                <th>Order &amp; Date</th>
                                <th>Customer</th>
                                <th>Role</th>
                                <th>Status</th>
                                <th class="text-right">Net Sales</th>
                                <th class="text-right">Order Profit</th>
                                <th class="text-right">Rate</th>
                                <th class="text-right">Commission</th>
                                <th class="text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <template v-for="row in filteredCommissionHistory" :key="row.order_id">
                                <tr
                                    class="cursor-pointer hover:bg-base-200/80 transition-colors"
                                    @click="toggleOrderMath(row.order_id)"
                                >
                                    <td class="whitespace-nowrap">
                                        <div class="font-bold text-primary">#{{ row.order_id }}</div>
                                        <div class="text-[11px] text-base-content/65">{{ row.ordered_at }}</div>
                                        <div v-if="row.delivered_at" class="text-[11px] text-success font-medium">
                                            Done: {{ row.delivered_at }}
                                        </div>
                                    </td>
                                    <td>
                                        <div class="font-semibold text-base-content">{{ row.customer_name }}</div>
                                        <div class="text-[11px] text-base-content/65">
                                            {{ PRICE_TYPE_LABELS[row.price_type] ?? row.price_type }}
                                            <span v-if="row.total_qty > 0"> · {{ row.total_qty }} plant(s)</span>
                                        </div>
                                    </td>
                                    <td class="text-xs">
                                        <Badge :variant="row.assignment_role === 'secondary' ? 'purple' : 'info'">
                                            {{ row.assignment_role === 'secondary' ? '2nd Staff (Pick-up)' : 'Primary Handler' }}
                                        </Badge>
                                        <div v-if="row.co_staff_name" class="text-[11px] text-base-content/65 mt-0.5">
                                            w/ {{ row.co_staff_name }}
                                        </div>
                                    </td>
                                    <td class="whitespace-nowrap">
                                        <Badge :variant="ORDER_STATUS_BADGE_VARIANT[row.status] ?? 'default'">
                                            {{ ORDER_STATUS_LABELS[row.status] ?? row.status }}
                                        </Badge>
                                    </td>
                                    <td class="text-right tabular-nums whitespace-nowrap">
                                        {{ formatCurrency(row.net_total) }}
                                    </td>
                                    <td class="text-right font-medium tabular-nums whitespace-nowrap">
                                        {{ formatCurrency(row.order_profit) }}
                                    </td>
                                    <td class="text-right text-xs tabular-nums whitespace-nowrap">
                                        {{ formatRatePct(row.commission_rate) }}
                                    </td>
                                    <td class="text-right whitespace-nowrap tabular-nums">
                                        <div :class="['font-bold', row.is_realized ? 'text-primary' : 'text-base-content/50']">
                                            {{ formatCurrency(row.commission_amount) }}
                                        </div>
                                        <div v-if="row.is_pending && row.projected_commission > 0" class="text-[11px] text-base-content/55">
                                            Pending (Est. {{ formatCurrency(row.projected_commission) }})
                                        </div>
                                    </td>
                                    <td class="text-right whitespace-nowrap space-x-0.5">
                                        <Button
                                            size="xs"
                                            variant="ghost"
                                            title="View Invoice"
                                            @click.stop="receiptOrder = row.invoice_order"
                                        >
                                            <Receipt class="w-3.5 h-3.5" />
                                        </Button>
                                        <ChevronDown
                                            :class="[
                                                'w-4 h-4 text-base-content/60 inline-block transition-transform',
                                                expandedOrderId === row.order_id ? 'rotate-180 text-primary' : '',
                                            ]"
                                        />
                                    </td>
                                </tr>
                                <tr v-if="expandedOrderId === row.order_id" class="bg-base-200/40">
                                    <td colspan="9" class="p-3">
                                        <OrderMathDrawer :row="row" @view-invoice="receiptOrder = $event" />
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </template>
        </Card>

        <!-- Driver Trip History -->
        <Card v-if="showTripsSection">
            <template #header>
                <div class="flex items-center justify-between gap-2">
                    <div class="flex items-center gap-2">
                        <Truck class="w-4 h-4 text-warning shrink-0" />
                        <h2 class="text-sm font-bold text-base-content">Driver Trip History</h2>
                    </div>
                    <Badge variant="outline">{{ tripHistory.length }} trip(s)</Badge>
                </div>
            </template>

            <div v-if="tripHistory.length === 0" class="py-8 text-center text-sm text-base-content/60">
                No delivery trips recorded in this period yet.
            </div>

            <template v-else>
                <div class="md:hidden space-y-2.5">
                    <div
                        v-for="trip in tripHistory"
                        :key="`mob-trip-${trip.id}`"
                        class="rounded-box border border-primary/20 bg-base-100 p-3 flex items-center justify-between gap-2 shadow-2xs"
                    >
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span class="font-bold text-sm text-base-content">Trip #{{ trip.id }} · {{ trip.area }}</span>
                                <Badge :variant="trip.status === 'completed' ? 'success' : 'warning'">
                                    {{ trip.status === 'completed' ? 'Completed' : 'Scheduled' }}
                                </Badge>
                            </div>
                            <div class="text-[11px] text-base-content/65 mt-0.5">
                                {{ trip.delivery_date }} · {{ trip.orders_count }} order(s)
                                <template v-if="trip.plants_count > 0"> · {{ trip.plants_count }} plant(s)</template>
                            </div>
                            <div v-if="trip.notes" class="text-[11px] text-base-content/60 italic mt-0.5 truncate">
                                {{ trip.notes }}
                            </div>
                        </div>
                        <div class="text-right shrink-0 tabular-nums">
                            <div class="font-bold text-warning">
                                {{ trip.status === 'completed' ? formatCurrency(trip.driver_fee) : 'TBD' }}
                            </div>
                            <div class="text-[10px] uppercase text-base-content/55">Trip Fee</div>
                        </div>
                    </div>
                </div>

                <div class="hidden md:block overflow-x-auto">
                    <table class="table table-zebra table-sm w-full">
                        <thead>
                            <tr class="text-xs uppercase tracking-wider text-base-content/70">
                                <th>Trip</th>
                                <th>Delivery Date</th>
                                <th>Area / Route</th>
                                <th>Status</th>
                                <th class="text-right">Orders</th>
                                <th class="text-right">Driver Fee</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="trip in tripHistory" :key="trip.id">
                                <td class="font-bold text-primary whitespace-nowrap">#{{ trip.id }}</td>
                                <td class="whitespace-nowrap tabular-nums">{{ trip.delivery_date }}</td>
                                <td>
                                    <div class="font-semibold text-base-content">{{ trip.area }}</div>
                                    <div v-if="trip.notes" class="text-[11px] text-base-content/60">{{ trip.notes }}</div>
                                </td>
                                <td class="whitespace-nowrap">
                                    <Badge :variant="trip.status === 'completed' ? 'success' : 'warning'">
                                        {{ trip.status === 'completed' ? 'Completed' : 'Scheduled' }}
                                    </Badge>
                                </td>
                                <td class="text-right text-xs whitespace-nowrap">
                                    {{ trip.orders_count }} order(s)
                                    <span v-if="trip.plants_count > 0" class="text-base-content/60"> · {{ trip.plants_count }} pcs</span>
                                </td>
                                <td class="text-right font-bold text-warning tabular-nums whitespace-nowrap">
                                    {{ trip.status === 'completed' ? formatCurrency(trip.driver_fee) : 'TBD' }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </template>
        </Card>

        <!-- Payout History -->
        <Card>
            <template #header>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex items-center gap-2">
                        <Wallet class="w-4 h-4 text-primary shrink-0" />
                        <h2 class="text-sm font-bold text-base-content">Payout History</h2>
                        <Badge variant="outline">{{ payouts.length }}</Badge>
                    </div>

                    <div class="flex items-center gap-2">
                        <span class="text-xs text-base-content/70">
                            Unpaid:
                            <strong :class="Number(lifetime.unpaid_balance || 0) > 0 ? 'text-warning' : 'text-success'">
                                {{ formatCurrency(lifetime.unpaid_balance) }}
                            </strong>
                        </span>
                        <Button size="xs" @click="openRecordPayout">
                            <Plus class="w-3.5 h-3.5" />
                            Record Payout
                        </Button>
                    </div>
                </div>
            </template>

            <div v-if="payouts.length === 0" class="py-8 text-center text-sm text-base-content/60">
                No payouts recorded for {{ person.full_name }} in this period yet.
            </div>

            <template v-else>
                <div class="md:hidden space-y-2">
                    <div
                        v-for="p in payouts"
                        :key="`mob-pay-${p.id}`"
                        class="rounded-box border border-primary/20 bg-base-100 p-3 space-y-1.5"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-semibold text-sm text-base-content">{{ p.payout_date }}</span>
                            <span class="font-bold text-primary tabular-nums">{{ formatCurrency(p.amount) }}</span>
                        </div>
                        <div v-if="p.notes" class="text-xs text-base-content/75">{{ p.notes }}</div>
                        <div class="flex justify-end gap-1 pt-1 border-t border-base-200">
                            <Button size="xs" variant="ghost" title="Edit payout" @click="openEditPayout(p)">
                                <Edit3 class="w-3.5 h-3.5" />
                            </Button>
                            <Button size="xs" variant="ghost" title="Delete payout" @click="deletePayout(p)">
                                <Trash2 class="w-3.5 h-3.5 text-error" />
                            </Button>
                        </div>
                    </div>
                </div>

                <div class="hidden md:block overflow-x-auto">
                    <table class="table table-zebra table-sm w-full">
                        <thead>
                            <tr class="text-xs uppercase tracking-wider text-base-content/70">
                                <th>Payout Date</th>
                                <th>Note</th>
                                <th class="text-right">Amount Paid</th>
                                <th class="text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="tabular-nums">
                            <tr v-for="p in payouts" :key="p.id">
                                <td class="whitespace-nowrap font-medium">{{ p.payout_date }}</td>
                                <td class="text-xs text-base-content/75">{{ p.notes || '—' }}</td>
                                <td class="text-right font-bold text-primary">{{ formatCurrency(p.amount) }}</td>
                                <td class="text-right whitespace-nowrap space-x-1">
                                    <Button size="xs" variant="ghost" title="Edit payout" @click="openEditPayout(p)">
                                        <Edit3 class="w-3.5 h-3.5" />
                                    </Button>
                                    <Button size="xs" variant="ghost" title="Delete payout" @click="deletePayout(p)">
                                        <Trash2 class="w-3.5 h-3.5 text-error" />
                                    </Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </template>
        </Card>

        <!-- Edit Personnel Modal -->
        <div v-if="showEditModal" class="modal modal-open modal-bottom sm:modal-middle">
            <div class="modal-box max-w-md max-h-[90dvh] overflow-y-auto bg-base-100 text-base-content border border-primary/25 space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="font-display text-base uppercase text-primary">Edit Personnel</h3>
                    <button type="button" class="btn btn-ghost btn-xs btn-square" @click="showEditModal = false">
                        <X class="w-4 h-4" />
                    </button>
                </div>

                <form class="space-y-3" @submit.prevent="submitEdit">
                    <div
                        v-if="Object.keys(editForm.errors).length > 0"
                        class="rounded-box bg-error/10 border border-error/30 px-3 py-2 text-xs text-error"
                    >
                        {{ Object.values(editForm.errors)[0] }}
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">First Name</legend>
                            <Input v-model="editForm.first_name" required />
                            <p v-if="editForm.errors.first_name" class="mt-1 text-xs text-error">{{ editForm.errors.first_name }}</p>
                        </fieldset>
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Last Name</legend>
                            <Input v-model="editForm.last_name" required />
                            <p v-if="editForm.errors.last_name" class="mt-1 text-xs text-error">{{ editForm.errors.last_name }}</p>
                        </fieldset>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Role</legend>
                            <select v-model="editForm.role" class="select w-full bg-base-100 border-primary/30" @change="onRoleChange">
                                <option v-for="r in roles" :key="r" :value="r">{{ PERSONNEL_ROLE_LABELS[r] ?? r }}</option>
                            </select>
                        </fieldset>
                        <fieldset v-if="editForm.role === 'driver'" class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Default Contract Fee (₱)</legend>
                            <Input v-model.number="editForm.default_trip_fee" type="number" step="50" min="0" />
                        </fieldset>
                        <fieldset v-else-if="editForm.role === 'sales_handler'" class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Default Commission (%)</legend>
                            <Input v-model.number="commissionPercent" type="number" step="0.5" min="0" max="100" />
                        </fieldset>
                        <div v-else class="flex items-center text-xs text-base-content/65 pt-5">
                            No automatic commission or trip fee
                        </div>
                    </div>
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Contact No</legend>
                        <Input v-model="editForm.contact_no" />
                        <p v-if="editForm.errors.contact_no" class="mt-1 text-xs text-error">{{ editForm.errors.contact_no }}</p>
                    </fieldset>
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Email</legend>
                        <Input v-model="editForm.email" type="email" />
                        <p v-if="editForm.errors.email" class="mt-1 text-xs text-error">{{ editForm.errors.email }}</p>
                    </fieldset>
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Address</legend>
                        <Input v-model="editForm.address" />
                    </fieldset>
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Status</legend>
                        <StatusSelect
                            v-model="editForm.status"
                            :options="PERSONNEL_STATUS_LABELS"
                            :bubble-classes="PERSONNEL_STATUS_BUBBLE_CLASS"
                            :dot-classes="PERSONNEL_STATUS_DOT_CLASS"
                            variant="field"
                            size="md"
                            aria-label="Personnel status"
                        />
                    </fieldset>
                    <div class="modal-action">
                        <Button variant="outline" @click="showEditModal = false">Cancel</Button>
                        <Button type="submit" :disabled="editForm.processing">Save</Button>
                    </div>
                </form>
            </div>
            <div class="modal-backdrop" @click="showEditModal = false" />
        </div>

        <RecordPayoutModal
            :open="showPayoutModal"
            :editing-payout="editingPayout"
            :personnel-options="lockedPersonnelOptions"
            :locked-personnel-id="person.id"
            @close="showPayoutModal = false; editingPayout = null"
        />

        <ReceiptModal :order="receiptOrder" @close="receiptOrder = null" />
    </AppLayout>
</template>
