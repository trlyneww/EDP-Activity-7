<script setup>
import { computed, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import CompactStatStrip from '@/Components/ui/CompactStatStrip.vue';
import IncomeTrendChart from '@/Components/Personnel/IncomeTrendChart.vue';
import OrderMathDrawer from '@/Components/Personnel/OrderMathDrawer.vue';
import { formatCompactCurrency } from '@/lib/formatters';
import { PERSONNEL_ROLE_BADGE_VARIANT, PERSONNEL_ROLE_LABELS, PRICE_TYPE_LABELS } from '@/lib/statusStyles';
import {
    ChevronDown,
    Edit3,
    Eye,
    Plus,
    Search,
    Trash2,
    Truck,
    Users,
    Wallet,
} from 'lucide-vue-next';

const props = defineProps({
    breakdown: { type: Object, required: true },
    personnelOptions: { type: Array, default: () => [] },
    hasDateFilter: { type: Boolean, default: false },
});

const emit = defineEmits([
    'select-personnel',
    'record-payout',
    'edit-payout',
    'delete-payout',
    'view-invoice',
]);

const detailTab = ref('orders'); // 'orders' | 'trips' | 'payouts'
const detailSearch = ref('');
const expandedOrderKey = ref(null);

const formatCurrency = (value) =>
    new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value || 0));

const formatRatePct = (rate) => `${Number((Number(rate || 0) * 100).toFixed(1))}%`;

const summary = computed(() => props.breakdown?.summary ?? {});
const isAllStaff = computed(() => !props.breakdown?.selected_personnel_id);

const selectedPersonName = computed(() => {
    const id = props.breakdown?.selected_personnel_id;
    if (!id) return 'All Staff';
    return props.personnelOptions.find((p) => Number(p.id) === Number(id))?.full_name ?? 'Staff';
});

const stats = computed(() => [
    {
        label: props.hasDateFilter ? 'Earned in Period' : 'Total Earned',
        mobileLabel: 'Earned',
        value: formatCurrency(summary.value.total_earnings),
        mobileValue: formatCompactCurrency(summary.value.total_earnings),
        valueClass: 'text-primary',
        desc: `${summary.value.orders_count ?? 0} order(s) · ${summary.value.trips_count ?? 0} trip(s)`,
        title: formatCurrency(summary.value.total_earnings),
    },
    {
        label: 'Primary Sales Comm.',
        mobileLabel: 'Primary',
        value: formatCurrency(summary.value.primary_commission),
        mobileValue: formatCompactCurrency(summary.value.primary_commission),
        valueClass: 'text-primary',
        desc: `Assists: ${formatCurrency(summary.value.secondary_commission)}`,
        title: formatCurrency(summary.value.primary_commission),
    },
    {
        label: 'Driver Trip Fees',
        mobileLabel: 'Driver',
        value: formatCurrency(summary.value.driver_fee),
        mobileValue: formatCompactCurrency(summary.value.driver_fee),
        valueClass: 'text-accent',
        desc: props.hasDateFilter
            ? `Paid in period: ${formatCurrency(summary.value.period_paid)}`
            : `Total paid: ${formatCurrency(summary.value.lifetime_paid)}`,
        title: formatCurrency(summary.value.driver_fee),
    },
    {
        label: 'Unpaid Balance',
        mobileLabel: 'Unpaid',
        value: formatCurrency(summary.value.unpaid_balance),
        mobileValue: formatCompactCurrency(summary.value.unpaid_balance),
        valueClass: Number(summary.value.unpaid_balance || 0) > 0 ? 'text-warning' : 'text-success',
        desc: `All-time paid: ${formatCurrency(summary.value.lifetime_paid)}`,
        title: formatCurrency(summary.value.unpaid_balance),
    },
]);

const filteredOrders = computed(() => {
    const q = detailSearch.value.trim().toLowerCase();
    const list = props.breakdown?.order_entries ?? [];
    if (!q) return list;
    return list.filter((row) =>
        [
            `#${row.order_id}`,
            row.personnel_name,
            row.customer_name,
            row.earned_date,
            row.co_staff_name,
            ...(row.math_items ?? []).map((i) => i.plant_name),
        ]
            .filter(Boolean)
            .join(' ')
            .toLowerCase()
            .includes(q),
    );
});

const filteredTrips = computed(() => {
    const q = detailSearch.value.trim().toLowerCase();
    const list = props.breakdown?.trip_entries ?? [];
    if (!q) return list;
    return list.filter((t) =>
        [`#${t.id}`, t.personnel_name, t.area, t.delivery_date, t.notes]
            .filter(Boolean)
            .join(' ')
            .toLowerCase()
            .includes(q),
    );
});

const filteredPayouts = computed(() => {
    const q = detailSearch.value.trim().toLowerCase();
    const list = props.breakdown?.payouts ?? [];
    if (!q) return list;
    return list.filter((p) =>
        [p.personnel_name, p.payout_date, p.notes]
            .filter(Boolean)
            .join(' ')
            .toLowerCase()
            .includes(q),
    );
});

const toggleOrderRow = (key) => {
    expandedOrderKey.value = expandedOrderKey.value === key ? null : key;
};
</script>

<template>
    <div class="space-y-4 lg:space-y-6">
        <!-- Scope Bar: Staff filter + Record Payout -->
        <div class="flex flex-wrap items-center justify-between gap-2.5 rounded-box border border-primary/20 bg-base-100 p-3 shadow-2xs">
            <div class="flex flex-wrap items-center gap-2 min-w-0">
                <Users class="w-4 h-4 text-primary shrink-0" />
                <span class="text-xs font-semibold text-base-content/75">Viewing:</span>
                <select
                    :value="breakdown.selected_personnel_id ?? ''"
                    aria-label="Filter income breakdown by staff member"
                    class="select select-sm bg-base-100 border-primary/30 min-w-48"
                    @change="emit('select-personnel', $event.target.value ? Number($event.target.value) : null)"
                >
                    <option value="">All Staff (Team Breakdown)</option>
                    <option v-for="p in personnelOptions" :key="p.id" :value="p.id">
                        {{ p.full_name }} ({{ formatCurrency(p.unpaid_balance) }} unpaid)
                    </option>
                </select>
            </div>

            <Button size="sm" @click="emit('record-payout', breakdown.selected_personnel_id ?? null)">
                <Plus class="w-4 h-4" />
                Record Payout
            </Button>
        </div>

        <CompactStatStrip :items="stats" />

        <!-- 3-Source Trend Chart -->
        <Card>
            <template #header>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 class="text-sm font-bold text-base-content">
                            {{ selectedPersonName }} · Income Breakdown Chart
                        </h2>
                        <p class="text-xs text-base-content/65">
                            Grouped by delivery / pick-up completion date (falls back to order date for older records)
                        </p>
                    </div>
                </div>
            </template>

            <IncomeTrendChart :trends="breakdown.trends ?? {}" default-period="monthly" />
        </Card>

        <!-- Per-Staff Summary Split (shown when viewing All Staff) -->
        <Card v-if="isAllStaff && (breakdown.staff_breakdown?.length ?? 0) > 0">
            <template #header>
                <div class="flex items-center justify-between gap-2">
                    <h2 class="text-sm font-bold text-base-content">Earnings Split by Staff</h2>
                    <Badge variant="outline">{{ breakdown.staff_breakdown.length }} staff</Badge>
                </div>
            </template>

            <div class="md:hidden space-y-2.5">
                <div
                    v-for="row in breakdown.staff_breakdown"
                    :key="`mob-sb-${row.id}`"
                    class="rounded-box border border-primary/20 bg-base-100 p-3 space-y-2"
                >
                    <div class="flex items-start justify-between gap-2">
                        <div>
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span class="font-semibold text-sm text-base-content">{{ row.full_name }}</span>
                                <Badge :variant="PERSONNEL_ROLE_BADGE_VARIANT[row.role] ?? 'default'">
                                    {{ PERSONNEL_ROLE_LABELS[row.role] ?? row.role }}
                                </Badge>
                            </div>
                            <div class="text-[11px] text-base-content/65 mt-0.5">
                                {{ row.orders_count }} order(s) · {{ row.trips_count }} trip(s)
                            </div>
                        </div>
                        <div class="text-right tabular-nums">
                            <div class="font-bold text-sm text-primary">{{ formatCurrency(row.total_earnings) }}</div>
                            <div class="text-[10px] uppercase text-base-content/60">Earned</div>
                        </div>
                    </div>

                    <div class="grid grid-cols-3 gap-1.5 rounded-lg bg-base-200/70 p-2 text-[11px] text-center tabular-nums">
                        <div>
                            <div class="text-[10px] uppercase text-base-content/60">Primary</div>
                            <div class="font-semibold text-primary">{{ formatCurrency(row.primary_commission) }}</div>
                        </div>
                        <div>
                            <div class="text-[10px] uppercase text-base-content/60">Assist</div>
                            <div class="font-semibold text-info">{{ formatCurrency(row.secondary_commission) }}</div>
                        </div>
                        <div>
                            <div class="text-[10px] uppercase text-base-content/60">Driver</div>
                            <div class="font-semibold text-accent">{{ formatCurrency(row.driver_fee) }}</div>
                        </div>
                    </div>

                    <div class="flex items-center justify-between gap-2 pt-1 border-t border-base-200 text-xs">
                        <span>
                            Unpaid:
                            <strong :class="row.unpaid_balance > 0 ? 'text-warning' : 'text-success'">
                                {{ formatCurrency(row.unpaid_balance) }}
                            </strong>
                        </span>
                        <div class="flex items-center gap-1">
                            <Button
                                v-if="row.unpaid_balance > 0"
                                size="xs"
                                variant="primary"
                                @click="emit('record-payout', row.id)"
                            >
                                Pay
                            </Button>
                            <Link :href="`/personnel/${row.id}`" class="btn btn-xs btn-ghost text-primary gap-1">
                                <Eye class="w-3.5 h-3.5" />
                                Profile
                            </Link>
                        </div>
                    </div>
                </div>
            </div>

            <div class="hidden md:block overflow-x-auto">
                <table class="table table-zebra table-sm w-full">
                    <thead>
                        <tr class="text-xs uppercase tracking-wider text-base-content/70">
                            <th>Staff</th>
                            <th class="text-right">Primary Comm.</th>
                            <th class="text-right">Pick-up Assists</th>
                            <th class="text-right">Driver Fees</th>
                            <th class="text-right">Earned</th>
                            <th class="text-right">Unpaid Balance</th>
                            <th class="text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="tabular-nums">
                        <tr v-for="row in breakdown.staff_breakdown" :key="row.id">
                            <td>
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <button
                                        type="button"
                                        class="font-semibold text-base-content hover:text-primary hover:underline cursor-pointer"
                                        @click="emit('select-personnel', row.id)"
                                    >
                                        {{ row.full_name }}
                                    </button>
                                    <Badge :variant="PERSONNEL_ROLE_BADGE_VARIANT[row.role] ?? 'default'">
                                        {{ PERSONNEL_ROLE_LABELS[row.role] ?? row.role }}
                                    </Badge>
                                </div>
                                <div class="text-[11px] text-base-content/65">
                                    {{ row.orders_count }} order(s) · {{ row.trips_count }} trip(s)
                                </div>
                            </td>
                            <td class="text-right font-medium text-primary">{{ formatCurrency(row.primary_commission) }}</td>
                            <td class="text-right font-medium text-info">{{ formatCurrency(row.secondary_commission) }}</td>
                            <td class="text-right font-medium text-accent">{{ formatCurrency(row.driver_fee) }}</td>
                            <td class="text-right font-bold text-base-content">{{ formatCurrency(row.total_earnings) }}</td>
                            <td class="text-right">
                                <div :class="['font-bold', row.unpaid_balance > 0 ? 'text-warning' : 'text-success']">
                                    {{ formatCurrency(row.unpaid_balance) }}
                                </div>
                                <div class="text-[10px] text-base-content/60">Paid {{ formatCurrency(row.lifetime_paid) }}</div>
                            </td>
                            <td class="text-right whitespace-nowrap space-x-1">
                                <Button
                                    v-if="row.unpaid_balance > 0"
                                    size="xs"
                                    variant="primary"
                                    @click="emit('record-payout', row.id)"
                                >
                                    Pay
                                </Button>
                                <Link :href="`/personnel/${row.id}`" class="btn btn-ghost btn-xs text-primary" title="Open Profile">
                                    <Eye class="w-3.5 h-3.5" />
                                </Link>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </Card>

        <!-- Detailed Entries: Order Commissions / Driver Trips / Payout History -->
        <Card>
            <template #header>
                <div class="flex flex-wrap items-center justify-between gap-2.5">
                    <div class="join">
                        <button
                            type="button"
                            :class="['btn btn-xs join-item', detailTab === 'orders' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                            @click="detailTab = 'orders'"
                        >
                            Orders ({{ filteredOrders.length }})
                        </button>
                        <button
                            type="button"
                            :class="['btn btn-xs join-item', detailTab === 'trips' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                            @click="detailTab = 'trips'"
                        >
                            Driver Trips ({{ filteredTrips.length }})
                        </button>
                        <button
                            type="button"
                            :class="['btn btn-xs join-item', detailTab === 'payouts' ? 'btn-primary' : 'btn-ghost bg-base-200']"
                            @click="detailTab = 'payouts'"
                        >
                            Payouts ({{ filteredPayouts.length }})
                        </button>
                    </div>

                    <label class="input input-xs bg-base-100 border-primary/30 flex items-center gap-1.5 flex-1 sm:flex-none sm:w-56">
                        <Search class="w-3.5 h-3.5 text-base-content/50 shrink-0" />
                        <input
                            v-model="detailSearch"
                            type="search"
                            placeholder="Search order, staff, area, note..."
                            class="grow min-w-0"
                        />
                    </label>
                </div>
            </template>

            <!-- Order Commissions with Expandable Plant Math -->
            <template v-if="detailTab === 'orders'">
                <div v-if="filteredOrders.length === 0" class="py-8 text-center text-sm text-base-content/60">
                    No completed order commissions match this filter.
                </div>
                <template v-else>
                    <p class="text-[11px] text-base-content/65 mb-2.5">
                        Tap any order row to expand the full plant-by-plant sales, cost, profit, and commission math.
                    </p>

                    <div class="md:hidden space-y-2.5">
                        <div
                            v-for="row in filteredOrders"
                            :key="`mob-${row.entry_key}`"
                            class="rounded-box border border-primary/20 bg-base-100 overflow-hidden"
                        >
                            <button
                                type="button"
                                class="w-full p-3 text-left space-y-2 cursor-pointer"
                                @click="toggleOrderRow(row.entry_key)"
                            >
                                <div class="flex items-start justify-between gap-2">
                                    <div class="min-w-0">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span class="font-bold text-sm text-primary">#{{ row.order_id }}</span>
                                            <span class="font-semibold text-sm text-base-content truncate">{{ row.customer_name }}</span>
                                        </div>
                                        <div class="text-[11px] text-base-content/65 mt-0.5">
                                            {{ row.earned_date }} · {{ row.personnel_name }} · {{ PRICE_TYPE_LABELS[row.price_type] ?? row.price_type }}
                                        </div>
                                    </div>
                                    <ChevronDown
                                        :class="[
                                            'w-4 h-4 text-base-content/60 shrink-0 transition-transform mt-0.5',
                                            expandedOrderKey === row.entry_key ? 'rotate-180 text-primary' : '',
                                        ]"
                                    />
                                </div>

                                <div class="flex flex-wrap items-center justify-between gap-2 text-xs tabular-nums">
                                    <Badge :variant="row.assignment_role === 'secondary' ? 'purple' : 'info'">
                                        {{ row.assignment_role === 'secondary' ? 'Pick-up Assist' : 'Primary Sales' }}
                                    </Badge>
                                    <span>
                                        Profit {{ formatCurrency(row.order_profit) }} × {{ formatRatePct(row.commission_rate) }} =
                                        <strong class="text-primary">{{ formatCurrency(row.commission_amount) }}</strong>
                                    </span>
                                </div>
                            </button>

                            <div v-if="expandedOrderKey === row.entry_key" class="px-3 pb-3">
                                <OrderMathDrawer :row="row" @view-invoice="emit('view-invoice', $event)" />
                            </div>
                        </div>
                    </div>

                    <div class="hidden md:block overflow-x-auto">
                        <table class="table table-zebra table-sm w-full">
                            <thead>
                                <tr class="text-xs uppercase tracking-wider text-base-content/70">
                                    <th>Date &amp; Order</th>
                                    <th>Staff &amp; Role</th>
                                    <th>Customer</th>
                                    <th class="text-right">Net Sales</th>
                                    <th class="text-right">Cost</th>
                                    <th class="text-right">Profit</th>
                                    <th class="text-right">Rate</th>
                                    <th class="text-right">Earned</th>
                                    <th class="w-8" />
                                </tr>
                            </thead>
                            <tbody class="tabular-nums">
                                <template v-for="row in filteredOrders" :key="row.entry_key">
                                    <tr
                                        class="cursor-pointer hover:bg-base-200/80 transition-colors"
                                        @click="toggleOrderRow(row.entry_key)"
                                    >
                                        <td class="whitespace-nowrap">
                                            <div class="font-bold text-primary">#{{ row.order_id }}</div>
                                            <div class="text-[11px] text-base-content/65">{{ row.earned_date }}</div>
                                        </td>
                                        <td>
                                            <div class="font-semibold text-base-content">{{ row.personnel_name }}</div>
                                            <Badge :variant="row.assignment_role === 'secondary' ? 'purple' : 'info'" class="mt-0.5">
                                                {{ row.assignment_role === 'secondary' ? 'Pick-up Assist' : 'Primary Sales' }}
                                            </Badge>
                                        </td>
                                        <td>
                                            <div class="font-medium text-base-content">{{ row.customer_name }}</div>
                                            <div class="text-[11px] text-base-content/65">{{ row.delivered_qty }} plant(s)</div>
                                        </td>
                                        <td class="text-right">{{ formatCurrency(row.net_total) }}</td>
                                        <td class="text-right text-base-content/75">{{ formatCurrency(row.total_cost) }}</td>
                                        <td class="text-right font-medium">{{ formatCurrency(row.order_profit) }}</td>
                                        <td class="text-right text-xs">{{ formatRatePct(row.commission_rate) }}</td>
                                        <td class="text-right font-bold text-primary">{{ formatCurrency(row.commission_amount) }}</td>
                                        <td class="text-right">
                                            <ChevronDown
                                                :class="[
                                                    'w-4 h-4 text-base-content/60 inline-block transition-transform',
                                                    expandedOrderKey === row.entry_key ? 'rotate-180 text-primary' : '',
                                                ]"
                                            />
                                        </td>
                                    </tr>
                                    <tr v-if="expandedOrderKey === row.entry_key" class="bg-base-200/40">
                                        <td colspan="9" class="p-3">
                                            <OrderMathDrawer :row="row" @view-invoice="emit('view-invoice', $event)" />
                                        </td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>
                </template>
            </template>

            <!-- Driver Trips -->
            <template v-else-if="detailTab === 'trips'">
                <div v-if="filteredTrips.length === 0" class="py-8 text-center text-sm text-base-content/60">
                    No completed driver trips match this filter.
                </div>
                <template v-else>
                    <div class="md:hidden space-y-2">
                        <div
                            v-for="trip in filteredTrips"
                            :key="`mob-t-${trip.id}`"
                            class="rounded-box border border-primary/20 bg-base-100 p-3 flex items-center justify-between gap-2"
                        >
                            <div class="min-w-0">
                                <div class="font-semibold text-sm text-base-content flex items-center gap-1.5">
                                    <Truck class="w-3.5 h-3.5 text-accent shrink-0" />
                                    <span class="truncate">Trip #{{ trip.id }} · {{ trip.area }}</span>
                                </div>
                                <div class="text-[11px] text-base-content/65 mt-0.5">
                                    {{ trip.delivery_date }} · {{ trip.personnel_name }} · {{ trip.orders_count }} order(s)
                                </div>
                                <div v-if="trip.notes" class="text-[11px] text-base-content/60 italic truncate">{{ trip.notes }}</div>
                            </div>
                            <div class="text-right font-bold text-accent shrink-0 tabular-nums">
                                {{ formatCurrency(trip.driver_fee) }}
                            </div>
                        </div>
                    </div>

                    <div class="hidden md:block overflow-x-auto">
                        <table class="table table-zebra table-sm w-full">
                            <thead>
                                <tr class="text-xs uppercase tracking-wider text-base-content/70">
                                    <th>Trip</th>
                                    <th>Date</th>
                                    <th>Driver</th>
                                    <th>Area / Route</th>
                                    <th class="text-right">Orders / Plants</th>
                                    <th class="text-right">Driver Fee</th>
                                </tr>
                            </thead>
                            <tbody class="tabular-nums">
                                <tr v-for="trip in filteredTrips" :key="trip.id">
                                    <td class="font-bold text-primary">#{{ trip.id }}</td>
                                    <td class="whitespace-nowrap">{{ trip.delivery_date }}</td>
                                    <td class="font-medium">{{ trip.personnel_name }}</td>
                                    <td>
                                        <div>{{ trip.area }}</div>
                                        <div v-if="trip.notes" class="text-[11px] text-base-content/60">{{ trip.notes }}</div>
                                    </td>
                                    <td class="text-right text-xs">
                                        {{ trip.orders_count }} order(s)
                                        <span v-if="trip.plants_count > 0" class="text-base-content/60"> · {{ trip.plants_count }} pcs</span>
                                    </td>
                                    <td class="text-right font-bold text-accent">{{ formatCurrency(trip.driver_fee) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </template>
            </template>

            <!-- Payout History -->
            <template v-else>
                <div v-if="filteredPayouts.length === 0" class="py-8 text-center text-sm text-base-content/60 space-y-2">
                    <p>No payouts recorded in this period yet.</p>
                    <Button size="xs" variant="outline" @click="emit('record-payout', breakdown.selected_personnel_id ?? null)">
                        <Wallet class="w-3.5 h-3.5" />
                        Record First Payout
                    </Button>
                </div>
                <template v-else>
                    <div class="md:hidden space-y-2">
                        <div
                            v-for="p in filteredPayouts"
                            :key="`mob-p-${p.id}`"
                            class="rounded-box border border-primary/20 bg-base-100 p-3 space-y-1.5"
                        >
                            <div class="flex items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <div class="font-semibold text-sm text-base-content">{{ p.personnel_name }}</div>
                                    <div class="text-[11px] text-base-content/65">{{ p.payout_date }}</div>
                                </div>
                                <div class="font-bold text-primary tabular-nums shrink-0">{{ formatCurrency(p.amount) }}</div>
                            </div>
                            <div v-if="p.notes" class="text-xs text-base-content/75">{{ p.notes }}</div>
                            <div class="flex justify-end gap-1 pt-1 border-t border-base-200">
                                <Button size="xs" variant="ghost" title="Edit payout" @click="emit('edit-payout', p)">
                                    <Edit3 class="w-3.5 h-3.5" />
                                </Button>
                                <Button size="xs" variant="ghost" title="Delete payout" @click="emit('delete-payout', p)">
                                    <Trash2 class="w-3.5 h-3.5 text-error" />
                                </Button>
                            </div>
                        </div>
                    </div>

                    <div class="hidden md:block overflow-x-auto">
                        <table class="table table-zebra table-sm w-full">
                            <thead>
                                <tr class="text-xs uppercase tracking-wider text-base-content/70">
                                    <th>Date</th>
                                    <th>Staff</th>
                                    <th>Note</th>
                                    <th class="text-right">Amount Paid</th>
                                    <th class="text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="tabular-nums">
                                <tr v-for="p in filteredPayouts" :key="p.id">
                                    <td class="whitespace-nowrap">{{ p.payout_date }}</td>
                                    <td class="font-semibold text-base-content">{{ p.personnel_name }}</td>
                                    <td class="text-xs text-base-content/75">{{ p.notes || '—' }}</td>
                                    <td class="text-right font-bold text-primary">{{ formatCurrency(p.amount) }}</td>
                                    <td class="text-right whitespace-nowrap space-x-1">
                                        <Button size="xs" variant="ghost" title="Edit payout" @click="emit('edit-payout', p)">
                                            <Edit3 class="w-3.5 h-3.5" />
                                        </Button>
                                        <Button size="xs" variant="ghost" title="Delete payout" @click="emit('delete-payout', p)">
                                            <Trash2 class="w-3.5 h-3.5 text-error" />
                                        </Button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </template>
            </template>
        </Card>
    </div>
</template>
