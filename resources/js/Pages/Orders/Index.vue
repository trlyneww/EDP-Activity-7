<script setup>
import { computed, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import SortableHeader from '@/Components/ui/SortableHeader.vue';
import { useConfirm } from '@/composables/useConfirm';
import ReceiptModal from '@/Components/Orders/ReceiptModal.vue';
import OrderPosModal from '@/Components/Orders/OrderPosModal.vue';
import DeliverySchedulePanel from '@/Components/Orders/DeliverySchedulePanel.vue';
import CompleteSingleOrderModal from '@/Components/Orders/CompleteSingleOrderModal.vue';
import StatusSelect from '@/Components/ui/StatusSelect.vue';
import { ORDER_STATUS_LABELS, ORDER_STATUS_BUBBLE_CLASS, ORDER_STATUS_DOT_CLASS, PRICE_TYPE_LABELS } from '@/lib/statusStyles';
import { plantSizeBadgeClass } from '@/lib/plantSize';
import { Plus, Search, Trash2, Edit3, Receipt, Zap, Phone, MapPin, ChevronDown, ClipboardCheck, CheckCircle2, Minus, X } from 'lucide-vue-next';

const props = defineProps({
    orders: { type: Object, required: true },
    filters: { type: Object, required: true },
    customers: { type: Array, required: true },
    plants: { type: Array, required: true },
    personnel: { type: Array, required: true },
    deliveries: { type: Array, default: () => [] },
    deliveryCandidates: { type: Array, default: () => [] },
    suppliers: { type: Array, default: () => [] },
    expenseCategories: { type: Array, default: () => [] },
    initialOrderCustomerId: { type: Number, default: null },
    deliveryAreas: {
        type: Array,
        default: () => [
            'Albay',
            'Camarines Norte',
            'Camarines Sur',
            'Camarines Sur (Partido)',
            'Catanduanes',
            'Masbate',
            'Sorsogon',
            'Other',
        ],
    },
    activeTab: { type: String, default: 'orders' },
});

const statusLabels = ORDER_STATUS_LABELS;
const currentTab = ref(props.activeTab === 'deliveries' ? 'deliveries' : 'orders');
watch(
    () => props.activeTab,
    (next) => {
        currentTab.value = next === 'deliveries' ? 'deliveries' : 'orders';
    },
);

const searchInput = ref(props.filters.search ?? '');
const statusFilter = ref(props.filters.status ?? '');
const priceTypeFilter = ref(props.filters.price_type ?? '');
const sortBy = ref(props.filters.sort ?? 'id');
const sortDir = ref(props.filters.dir ?? 'desc');

const { confirmAction } = useConfirm();

const showOrderModal = ref(false);
const editingOrder = ref(null);
const preselectedCustomerId = ref(null);
const receiptOrder = ref(null);
const deliveringOrder = ref(null);
const expandedOrderId = ref(null);
const fulfillmentOrder = ref(null);
const fulfillmentDraft = ref({});
const savingFulfillment = ref(false);

const openFulfillment = (order) => {
    fulfillmentOrder.value = order;
    const draft = {};
    for (const item of order.items ?? []) {
        draft[item.id] = Number(item.delivered_quantity ?? 0);
    }
    fulfillmentDraft.value = draft;
};

const fillAllFulfillment = () => {
    if (!fulfillmentOrder.value) return;
    for (const item of fulfillmentOrder.value.items ?? []) {
        fulfillmentDraft.value[item.id] = Number(item.quantity || 0);
    }
};

const submitFulfillment = () => {
    if (!fulfillmentOrder.value) return;
    savingFulfillment.value = true;
    const items = (fulfillmentOrder.value.items ?? []).map((item) => ({
        order_item_id: item.id,
        delivered_quantity: Math.max(0, Math.min(Number(item.quantity || 0), Number(fulfillmentDraft.value[item.id] ?? 0))),
    }));

    router.patch(
        `/orders/${fulfillmentOrder.value.id}/fulfillment`,
        { items },
        {
            preserveScroll: true,
            onSuccess: () => {
                fulfillmentOrder.value = null;
            },
            onFinish: () => {
                savingFulfillment.value = false;
            },
        },
    );
};

const closePartialOrder = async (order) => {
    const ok = await confirmAction({
        title: `Close Order #${order.id} & Cancel Leftover?`,
        message: `Remove the ${order.remaining_qty} undelivered plant(s) and mark Order #${order.id} as Delivered?`,
        detail: `Only the ${order.delivered_qty} already-delivered plant(s) will remain on this order.`,
        confirmText: 'Close & Mark Delivered',
        cancelText: 'Cancel',
        variant: 'warning',
    });
    if (!ok) return;

    router.post(`/orders/${order.id}/close-partial`, {}, { preserveScroll: true });
};

const openCreate = () => {
    editingOrder.value = null;
    preselectedCustomerId.value = null;
    showOrderModal.value = true;
};

const openEdit = (order) => {
    editingOrder.value = order;
    preselectedCustomerId.value = null;
    showOrderModal.value = true;
};

watch(
    () => props.initialOrderCustomerId,
    (customerId) => {
        if (!customerId) return;
        const matched = props.customers.find((c) => Number(c.id) === Number(customerId));
        if (!matched) return;

        currentTab.value = 'orders';
        editingOrder.value = null;
        preselectedCustomerId.value = matched.id;
        showOrderModal.value = true;

        if (typeof window !== 'undefined') {
            const url = new URL(window.location.href);
            if (url.searchParams.has('new_order_customer_id')) {
                url.searchParams.delete('new_order_customer_id');
                window.history.replaceState(window.history.state, '', url.pathname + url.search + url.hash);
            }
        }
    },
    { immediate: true },
);

const changeOrderStatus = async (order, nextStatus, event) => {
    if (nextStatus === order.status) return;
    if (nextStatus === 'delivered') {
        deliveringOrder.value = order;
        return;
    }
    const fromLabel = statusLabels[order.status] ?? order.status;
    const toLabel = statusLabels[nextStatus] ?? nextStatus;
    const wasDelivered = order.status === 'delivered' || order.status === 'partially_delivered';
    const ok = await confirmAction({
        title: `Change Order #${order.id} Status?`,
        message: `Update status from "${fromLabel}" to "${toLabel}"?`,
        detail:
            nextStatus === 'cancelled'
                ? 'Cancelled orders are excluded from active delivery schedules, pipeline, and realized sales. Any deducted stock and commissions will be restored automatically.'
                : wasDelivered && nextStatus !== 'delivered' && nextStatus !== 'partially_delivered'
                  ? 'Reverting a delivered order restores plant stock, removes its realized revenue, profit, and staff commission, and unlinks it from any completed delivery trip so it can be rescheduled.'
                  : nextStatus === 'will_pickup' && order.price_type !== 'pickup'
                    ? 'Pricing tier will automatically switch to Pickup / Reseller and update plant unit prices accordingly.'
                    : nextStatus === 'delivered' || wasDelivered
                      ? 'Delivered status updates realized revenue, profit, and staff commission totals.'
                      : '',
        confirmText: 'Proceed',
        cancelText: 'No',
        variant: nextStatus === 'cancelled' ? 'destructive' : 'warning',
    });
    if (!ok) {
        if (event?.target) {
            event.target.value = order.status;
        }
        return;
    }
    router.patch(`/orders/${order.id}/status`, { status: nextStatus }, { preserveScroll: true });
};

const deleteOrder = async (order) => {
    const ok = await confirmAction({
        title: `Delete Order #${order.id}?`,
        message: `Delete Order #${order.id} for ${order.customer_name}?`,
        detail: 'Stock quantities for all line items will be restored automatically.',
        confirmText: 'Proceed',
        cancelText: 'No',
        variant: 'destructive',
    });
    if (ok) {
        router.delete(`/orders/${order.id}`, { preserveScroll: true });
    }
};

const applyFilters = () => {
    const isDefaultSort = sortBy.value === 'id' && sortDir.value === 'desc';
    router.get(
        '/orders',
        {
            search: searchInput.value || undefined,
            status: statusFilter.value || undefined,
            price_type: priceTypeFilter.value || undefined,
            sort: isDefaultSort ? undefined : sortBy.value,
            dir: isDefaultSort ? undefined : sortDir.value,
        },
        { preserveState: true, replace: true },
    );
};

const descDefaultCols = new Set(['id', 'ordered_at', 'items_qty', 'net_total']);
const toggleSort = (col) => {
    if (sortBy.value === col) {
        sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc';
    } else {
        sortBy.value = col;
        sortDir.value = descDefaultCols.has(col) ? 'desc' : 'asc';
    }
    applyFilters();
};

const mobileSortValue = computed(() => `${sortBy.value}:${sortDir.value}`);

const onMobileSortChange = (event) => {
    const [col, dir] = String(event.target.value || 'id:desc').split(':');
    sortBy.value = col || 'id';
    sortDir.value = dir === 'asc' ? 'asc' : 'desc';
    applyFilters();
};

const formatAddressParts = (address) => {
    const raw = String(address ?? '').trim();
    if (!raw || raw.toUpperCase() === 'N/A') {
        return null;
    }
    const commaIdx = raw.indexOf(',');
    if (commaIdx === -1) {
        return { province: raw, rest: '' };
    }
    const province = raw.slice(0, commaIdx).trim();
    const rest = raw.slice(commaIdx + 1).trim();
    return {
        province: province || raw,
        rest,
    };
};

const formatCurrency = (value) =>
    new Intl.NumberFormat('en-PH', {
        style: 'currency',
        currency: 'PHP',
    }).format(Number(value || 0));
</script>

<template>
    <Head title="Orders &amp; POS" />

    <AppLayout>
        <template #header>
            <h1 class="font-display text-base sm:text-lg uppercase text-primary truncate">
                {{ currentTab === 'deliveries' ? 'Delivery Schedules' : 'Orders' }}
            </h1>
        </template>

        <template #actions>
            <div class="flex flex-wrap items-center gap-2">
                <Link href="/orders/quick-entry" class="btn btn-sm btn-outline btn-primary gap-1.5">
                    <Zap class="w-4 h-4" />
                    <span class="hidden sm:inline">Quick Entry</span>
                    <span class="sm:hidden">Quick</span>
                </Link>
                <Button size="sm" @click="openCreate">
                    <Plus class="w-4 h-4" />
                    Add Order
                </Button>
            </div>
        </template>

        <DeliverySchedulePanel
            v-if="currentTab === 'deliveries'"
            :deliveries="deliveries"
            :candidates="deliveryCandidates"
            :areas="deliveryAreas"
            :personnel="personnel"
            :suppliers="suppliers"
            :expense-categories="expenseCategories"
            @open-receipt="receiptOrder = $event"
        />

        <template v-else>
        <Card>
            <div class="flex flex-wrap items-center gap-3">
                <form class="w-full sm:flex-1 sm:min-w-60 flex gap-2" @submit.prevent="applyFilters">
                    <label class="input input-sm sm:input-md bg-base-100 border-primary/30 flex items-center gap-2 flex-1 min-w-0">
                        <Search class="w-4 h-4 text-base-content/50 shrink-0" />
                        <input
                            v-model="searchInput"
                            type="search"
                            placeholder="Search order #, customer, address, or plant..."
                            class="grow min-w-0"
                        />
                    </label>
                    <Button type="submit" size="sm" variant="secondary">Filter</Button>
                </form>

                <select v-model="statusFilter" class="select select-sm sm:select-md bg-base-100 border-primary/30 w-full sm:w-auto" @change="applyFilters">
                    <option value="">All Statuses</option>
                    <option v-for="(label, key) in statusLabels" :key="key" :value="key">{{ label }}</option>
                </select>

                <select v-model="priceTypeFilter" class="select select-sm sm:select-md bg-base-100 border-primary/30 w-full sm:w-auto" @change="applyFilters">
                    <option value="">All Price Tiers</option>
                    <option value="retail">Retail</option>
                    <option value="pickup">Pickup / Reseller</option>
                    <option value="discounted">Discounted</option>
                </select>

                <select
                    :value="mobileSortValue"
                    aria-label="Sort orders"
                    class="select select-sm bg-base-100 border-primary/30 w-full md:hidden"
                    @change="onMobileSortChange"
                >
                    <option value="id:desc">Sort: Newest</option>
                    <option value="address:asc">Sort: Address (A–Z)</option>
                    <option value="address:desc">Sort: Address (Z–A)</option>
                    <option value="customer:asc">Sort: Customer (A–Z)</option>
                    <option value="status:asc">Sort: Status</option>
                    <option value="net_total:desc">Sort: Highest Total</option>
                </select>
            </div>
        </Card>

        <Card>
            <!-- Mobile Card View -->
            <div class="md:hidden space-y-2">
                <div v-if="orders.data.length === 0" class="py-8 text-center text-sm text-base-content/65">
                    No orders match your filters.
                </div>
                <div
                    v-for="order in orders.data"
                    :key="`mob-${order.id}`"
                    class="rounded-box border border-primary/20 bg-base-100 p-2.5 space-y-2 shadow-2xs"
                >
                    <div class="flex items-start justify-between gap-2">
                        <div class="min-w-0 flex-1">
                            <div class="font-semibold text-sm text-base-content truncate leading-tight">
                                {{ order.customer_name }}
                            </div>
                            <div
                                v-if="formatAddressParts(order.customer_address)"
                                class="flex items-center gap-1 text-xs text-base-content/80 mt-0.5 min-w-0"
                            >
                                <MapPin class="w-3 h-3 text-primary shrink-0" />
                                <span class="truncate">
                                    <span class="font-semibold text-base-content">{{ formatAddressParts(order.customer_address).province }}</span><span v-if="formatAddressParts(order.customer_address).rest">, {{ formatAddressParts(order.customer_address).rest }}</span>
                                </span>
                            </div>
                            <div v-else class="flex items-center gap-1 text-xs text-base-content/45 mt-0.5">
                                <MapPin class="w-3 h-3 shrink-0" />
                                <span>N/A</span>
                            </div>
                        </div>
                        <div class="text-right shrink-0">
                            <template v-if="order.items.length === 0 && (order.status === 'will_pickup' || order.status === 'will_order')">
                                <div class="font-semibold text-xs text-base-content/75 leading-tight">No plants yet</div>
                                <div class="text-[11px] font-medium text-primary">
                                    {{ order.status === 'will_pickup' ? 'Pick-up TBD' : 'Will Order · TBD' }}
                                </div>
                            </template>
                            <template v-else>
                                <div class="font-bold text-sm text-base-content tabular-nums leading-tight">
                                    {{ formatCurrency(order.net_total) }}
                                </div>
                                <div v-if="Number(order.shipping_fee || 0) > 0" class="text-[10px] text-base-content/60 tabular-nums">
                                    +{{ formatCurrency(order.shipping_fee) }} ship
                                </div>
                                <div class="text-[11px] font-semibold text-primary tabular-nums">
                                    Profit {{ formatCurrency(order.net_profit) }}
                                </div>
                            </template>
                        </div>
                    </div>

                    <div class="flex items-center justify-between gap-1.5 pt-1.5 border-t border-base-200">
                        <div class="flex items-center gap-1 min-w-0">
                            <StatusSelect
                                :model-value="order.status"
                                :options="statusLabels"
                                :bubble-classes="ORDER_STATUS_BUBBLE_CLASS"
                                :dot-classes="ORDER_STATUS_DOT_CLASS"
                                :disabled-keys="order.status === 'partially_delivered' ? [] : ['partially_delivered']"
                                min-width-class="min-w-28 max-w-40"
                                :aria-label="`Change status for Order #${order.id}`"
                                @select="changeOrderStatus(order, $event)"
                            />
                            <span
                                v-if="order.status === 'partially_delivered'"
                                class="text-[10px] font-bold text-warning shrink-0"
                            >
                                {{ order.delivered_qty }}/{{ order.total_qty }}
                            </span>
                        </div>

                        <div class="flex items-center gap-0.5 shrink-0">
                            <button
                                type="button"
                                class="btn btn-xs btn-ghost h-8 min-h-8 px-1.5 gap-0.5 text-primary"
                                title="View Items & Details"
                                @click="expandedOrderId = expandedOrderId === order.id ? null : order.id"
                            >
                                <span>{{ order.items.reduce((acc, i) => acc + i.quantity, 0) }}</span>
                                <ChevronDown :class="['w-3.5 h-3.5 transition-transform', expandedOrderId === order.id ? 'rotate-180' : '']" />
                            </button>
                            <Button
                                v-if="order.status !== 'delivered'"
                                size="xs"
                                variant="ghost"
                                class="h-8 min-h-8 px-1.5"
                                title="Record Partial Delivery"
                                @click="openFulfillment(order)"
                            >
                                <ClipboardCheck class="w-4 h-4 text-warning" />
                            </Button>
                            <Button
                                v-if="order.status === 'partially_delivered'"
                                size="xs"
                                variant="ghost"
                                class="h-8 min-h-8 px-1.5"
                                title="Close & Cancel Leftover"
                                @click="closePartialOrder(order)"
                            >
                                <CheckCircle2 class="w-4 h-4 text-success" />
                            </Button>
                            <Button size="xs" variant="ghost" class="h-8 min-h-8 px-1.5" title="Receipt" @click="receiptOrder = order">
                                <Receipt class="w-4 h-4" />
                            </Button>
                            <Button size="xs" variant="ghost" class="h-8 min-h-8 px-1.5" title="Edit" @click="openEdit(order)">
                                <Edit3 class="w-4 h-4" />
                            </Button>
                            <Button size="xs" variant="ghost" class="h-8 min-h-8 px-1.5" title="Delete" @click="deleteOrder(order)">
                                <Trash2 class="w-4 h-4 text-error" />
                            </Button>
                        </div>
                    </div>

                    <div v-if="expandedOrderId === order.id" class="pt-2 border-t border-base-200 space-y-1.5">
                        <div class="flex flex-wrap items-center gap-x-2.5 gap-y-1 text-[11px] text-base-content/75 pb-1">
                            <span class="font-semibold text-primary">#{{ order.id }} · {{ order.ordered_at }}</span>
                            <span v-if="order.status === 'delivered' && order.delivered_at" class="text-success font-medium">
                                Delivered: {{ order.delivered_at }}
                            </span>
                            <Badge variant="outline">{{ PRICE_TYPE_LABELS[order.price_type] ?? order.price_type }}</Badge>
                            <span v-if="order.customer_real_name" class="text-base-content/75 font-medium">{{ order.customer_real_name }}</span>
                            <a
                                v-if="order.customer_contact && order.customer_contact.toUpperCase() !== 'N/A'"
                                :href="`tel:${order.customer_contact}`"
                                class="inline-flex items-center gap-1 hover:text-primary"
                            >
                                <Phone class="w-3 h-3 shrink-0" />
                                {{ order.customer_contact }}
                            </a>
                            <span v-if="order.personnel_name">
                                {{ order.personnel_name }} ({{ formatCurrency(order.commission_amount) }})
                            </span>
                            <span v-if="order.secondary_personnel_name">
                                + {{ order.secondary_personnel_name }} ({{ formatCurrency(order.secondary_commission_amount) }})
                            </span>
                            <span v-if="Number(order.shipping_fee || 0) > 0" class="badge badge-xs badge-ghost border-base-300">
                                Shipping: {{ formatCurrency(order.shipping_fee) }}
                            </span>
                            <button
                                v-if="order.delivery"
                                type="button"
                                class="badge badge-xs badge-outline border-primary/40 text-primary cursor-pointer"
                                @click="router.get('/orders', { tab: 'deliveries' })"
                            >
                                Trip #{{ order.delivery.id }} · {{ order.delivery.delivery_date }}
                            </button>
                        </div>
                        <div
                            v-for="item in order.items"
                            :key="item.id"
                            class="flex items-center justify-between rounded-box bg-base-200/70 px-2.5 py-1.5 text-xs"
                        >
                            <div class="min-w-0 pr-2">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span class="font-semibold text-base-content truncate">{{ item.plant_name }}</span>
                                    <span v-if="item.plant_size" :class="plantSizeBadgeClass(item.plant_size)">{{ item.plant_size }}</span>
                                    <span v-if="item.is_freebie" class="badge badge-accent badge-xs font-bold uppercase">Freebie</span>
                                </div>
                                <div class="text-base-content/65">
                                    <template v-if="item.is_freebie">{{ item.quantity }} × Free</template>
                                    <template v-else>
                                        {{ item.quantity }} × {{ formatCurrency(item.unit_price) }}
                                        <span v-if="item.item_discount > 0" class="text-accent">(-{{ formatCurrency(item.item_discount) }}/ea)</span>
                                    </template>
                                </div>
                            </div>
                            <div :class="['font-semibold shrink-0', item.is_freebie ? 'text-accent' : 'text-primary']">
                                {{ item.is_freebie ? 'FREE' : formatCurrency(item.line_total) }}
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Desktop Table View -->
            <div class="hidden md:block overflow-x-auto">
                <table class="table table-zebra table-sm">
                    <thead>
                        <tr class="text-xs uppercase tracking-wider text-base-content/70">
                            <SortableHeader label="Order" column="id" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Customer" column="customer" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Address" column="address" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Tier & Staff" column="price_type" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Status" column="status" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Net / Profit" column="net_total" align="right" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <th class="text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template v-for="order in orders.data" :key="order.id">
                            <tr>
                                <td class="whitespace-nowrap">
                                    <button
                                        type="button"
                                        title="Click to view line items"
                                        class="link link-primary font-semibold"
                                        @click="expandedOrderId = expandedOrderId === order.id ? null : order.id"
                                    >
                                        #{{ order.id }}
                                    </button>
                                    <div class="text-xs text-base-content/65">{{ order.ordered_at }}</div>
                                    <div
                                        v-if="order.status === 'delivered' && order.delivered_at"
                                        class="text-[11px] text-success font-medium"
                                    >
                                        Delivered: {{ order.delivered_at }}
                                    </div>
                                </td>
                                <td>
                                    <div class="font-semibold text-base-content">{{ order.customer_name }}</div>
                                    <div v-if="order.customer_real_name" class="text-[11px] text-base-content/65">{{ order.customer_real_name }}</div>
                                    <div v-if="order.customer_contact && order.customer_contact.toUpperCase() !== 'N/A'" class="text-xs text-base-content/65">{{ order.customer_contact }}</div>
                                </td>
                                <td>
                                    <template v-if="formatAddressParts(order.customer_address)">
                                        <div class="max-w-56 text-xs text-base-content/85">
                                            <MapPin class="w-3 h-3 text-primary inline-block mr-1 -mt-0.5 shrink-0" />
                                            <span class="font-semibold text-base-content">{{ formatAddressParts(order.customer_address).province }}</span><span v-if="formatAddressParts(order.customer_address).rest">, {{ formatAddressParts(order.customer_address).rest }}</span>
                                        </div>
                                        <div
                                            v-if="order.customer_landmark && order.customer_landmark.toUpperCase() !== 'N/A'"
                                            class="text-[11px] text-base-content/60 truncate max-w-56"
                                        >
                                            {{ order.customer_landmark }}
                                        </div>
                                    </template>
                                    <span v-else class="text-xs text-base-content/45">N/A</span>
                                </td>
                                <td class="text-xs">
                                    <Badge variant="outline">{{ PRICE_TYPE_LABELS[order.price_type] ?? order.price_type }}</Badge>
                                    <div v-if="order.personnel_name" class="mt-1 text-base-content/75">
                                        {{ order.personnel_name }} ({{ formatCurrency(order.commission_amount) }})
                                    </div>
                                    <div v-if="order.secondary_personnel_name" class="text-base-content/75">
                                        + {{ order.secondary_personnel_name }} ({{ formatCurrency(order.secondary_commission_amount) }})
                                    </div>
                                    <div v-if="order.delivery" class="mt-1">
                                        <button
                                            type="button"
                                            class="badge badge-xs badge-outline border-primary/40 text-primary cursor-pointer"
                                            @click="router.get('/orders', { tab: 'deliveries' })"
                                        >
                                            Trip #{{ order.delivery.id }} · {{ order.delivery.delivery_date }}
                                        </button>
                                    </div>
                                </td>
                                <td class="whitespace-nowrap">
                                    <StatusSelect
                                        :model-value="order.status"
                                        :options="statusLabels"
                                        :bubble-classes="ORDER_STATUS_BUBBLE_CLASS"
                                        :dot-classes="ORDER_STATUS_DOT_CLASS"
                                        :disabled-keys="order.status === 'partially_delivered' ? [] : ['partially_delivered']"
                                        min-width-class="min-w-36"
                                        :aria-label="`Change status for Order #${order.id}`"
                                        @select="changeOrderStatus(order, $event)"
                                    />
                                </td>
                                <td class="text-right whitespace-nowrap">
                                    <template v-if="order.items.length === 0 && (order.status === 'will_pickup' || order.status === 'will_order')">
                                        <div class="font-semibold text-xs text-base-content/75">No plants yet</div>
                                        <div class="text-xs text-primary font-medium">
                                            {{ order.status === 'will_pickup' ? 'Pick-up TBD' : 'Will Order · TBD' }}
                                        </div>
                                    </template>
                                    <template v-else>
                                        <div class="font-semibold text-base-content">{{ formatCurrency(order.net_total) }}</div>
                                        <div v-if="Number(order.shipping_fee || 0) > 0" class="text-[11px] text-base-content/65">
                                            incl. {{ formatCurrency(order.shipping_fee) }} shipping
                                        </div>
                                        <div v-if="order.status === 'partially_delivered'" class="text-[11px] text-warning font-medium">
                                            {{ order.delivered_qty }}/{{ order.total_qty }} delivered · {{ formatCurrency(order.delivered_net_total) }}
                                        </div>
                                        <div v-else class="text-xs text-primary">Profit {{ formatCurrency(order.net_profit) }}</div>
                                    </template>
                                </td>
                                <td class="text-right whitespace-nowrap space-x-1">
                                    <Button
                                        v-if="order.status !== 'delivered'"
                                        size="xs"
                                        variant="ghost"
                                        title="Record Partial Delivery"
                                        @click="openFulfillment(order)"
                                    >
                                        <ClipboardCheck class="w-3.5 h-3.5 text-warning" />
                                    </Button>
                                    <Button
                                        v-if="order.status === 'partially_delivered'"
                                        size="xs"
                                        variant="ghost"
                                        title="Close & Cancel Leftover"
                                        @click="closePartialOrder(order)"
                                    >
                                        <CheckCircle2 class="w-3.5 h-3.5 text-success" />
                                    </Button>
                                    <Button size="xs" variant="ghost" title="Receipt" @click="receiptOrder = order">
                                        <Receipt class="w-3.5 h-3.5" />
                                    </Button>
                                    <Button size="xs" variant="ghost" title="Edit" @click="openEdit(order)">
                                        <Edit3 class="w-3.5 h-3.5" />
                                    </Button>
                                    <Button size="xs" variant="ghost" title="Delete" @click="deleteOrder(order)">
                                        <Trash2 class="w-3.5 h-3.5 text-error" />
                                    </Button>
                                </td>
                            </tr>
                            <tr v-if="expandedOrderId === order.id" class="bg-base-200/80">
                                <td colspan="7" class="p-4">
                                    <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
                                        <div class="text-xs font-semibold text-base-content/80">Line Items</div>
                                        <div
                                            v-if="Number(order.order_discount || 0) > 0 || Number(order.shipping_fee || 0) > 0"
                                            class="flex flex-wrap items-center gap-2 text-[11px] text-base-content/75"
                                        >
                                            <span v-if="Number(order.order_discount || 0) > 0">
                                                Order Discount: <strong>-{{ formatCurrency(order.order_discount) }}</strong>
                                            </span>
                                            <span v-if="Number(order.shipping_fee || 0) > 0">
                                                Shipping Fee: <strong class="text-primary">+{{ formatCurrency(order.shipping_fee) }}</strong>
                                            </span>
                                        </div>
                                    </div>
                                    <div v-if="order.items.length === 0" class="text-xs text-base-content/60 italic">
                                        No plants selected yet.
                                    </div>
                                    <div v-else class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2">
                                        <div
                                            v-for="item in order.items"
                                            :key="item.id"
                                            class="flex items-center justify-between rounded-box border border-primary/15 bg-base-100 px-3 py-2 text-xs"
                                        >
                                            <div>
                                                <div class="flex flex-wrap items-center gap-1.5">
                                                    <span class="font-semibold text-base-content">{{ item.plant_name }}</span>
                                                    <span v-if="item.plant_size" :class="plantSizeBadgeClass(item.plant_size)">{{ item.plant_size }}</span>
                                                    <span v-if="item.is_freebie" class="badge badge-accent badge-xs font-bold uppercase">Freebie</span>
                                                </div>
                                                <div class="text-base-content/65">
                                                    <template v-if="item.is_freebie">{{ item.quantity }} × Free</template>
                                                    <template v-else>
                                                        {{ item.quantity }} × {{ formatCurrency(item.unit_price) }}
                                                        <span v-if="item.item_discount > 0" class="text-accent font-medium">
                                                            (disc -{{ formatCurrency(item.item_discount) }}/ea)
                                                        </span>
                                                    </template>
                                                </div>
                                                <div v-if="item.lot_allocations?.length" class="mt-1 flex flex-wrap gap-1">
                                                    <span
                                                        v-for="alloc in item.lot_allocations"
                                                        :key="alloc.id"
                                                        class="badge badge-xs badge-ghost border-base-300 text-[10px]"
                                                    >
                                                        {{ alloc.quantity }}× {{ alloc.supplier_name }} @ {{ formatCurrency(alloc.unit_cost) }}
                                                    </span>
                                                </div>
                                            </div>
                                            <div :class="['font-semibold', item.is_freebie ? 'text-accent' : 'text-primary']">
                                                {{ item.is_freebie ? 'FREE' : formatCurrency(item.line_total) }}
                                            </div>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>

            <div v-if="orders.links?.length > 3" class="mt-4 flex flex-wrap items-center justify-between gap-2 pt-3 border-t border-primary/15">
                <div class="text-xs text-base-content/65">
                    Showing {{ orders.from }}–{{ orders.to }} of {{ orders.total }}
                </div>
                <div class="join flex-wrap">
                    <template v-for="link in orders.links" :key="link.label">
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

        <OrderPosModal
            :open="showOrderModal"
            :editing-order="editingOrder"
            :initial-customer-id="preselectedCustomerId"
            :customers="customers"
            :plants="plants"
            :personnel="personnel"
            @close="showOrderModal = false; preselectedCustomerId = null"
        />

        <ReceiptModal :order="receiptOrder" @close="receiptOrder = null" />

        <CompleteSingleOrderModal
            :order="deliveringOrder"
            :areas="deliveryAreas"
            :personnel="personnel"
            :suppliers="suppliers"
            :expense-categories="expenseCategories"
            @close="deliveringOrder = null"
            @edit-order="(ord) => { deliveringOrder = null; openEdit(ord); }"
        />

        <!-- Record Partial Delivery Modal -->
        <div v-if="fulfillmentOrder" class="modal modal-open modal-bottom sm:modal-middle">
            <div class="modal-box max-w-md max-h-[90dvh] overflow-y-auto bg-base-100 text-base-content border border-primary/25 space-y-4">
                <div class="flex items-center justify-between gap-2">
                    <div>
                        <h3 class="font-display text-base uppercase text-primary">
                            Record Delivery · Order #{{ fulfillmentOrder.id }}
                        </h3>
                        <p class="text-xs text-base-content/70">{{ fulfillmentOrder.customer_name }}</p>
                    </div>
                    <button type="button" class="btn btn-ghost btn-xs btn-square" @click="fulfillmentOrder = null">
                        <X class="w-4 h-4" />
                    </button>
                </div>

                <div class="flex items-center justify-between gap-2 text-xs">
                    <span class="text-base-content/75">Enter total quantity delivered so far for each plant:</span>
                    <button type="button" class="btn btn-xs btn-outline btn-primary" @click="fillAllFulfillment">
                        Mark All Delivered
                    </button>
                </div>

                <div class="rounded-box border border-base-300 bg-base-200/60 divide-y divide-base-300">
                    <div
                        v-for="item in fulfillmentOrder.items"
                        :key="item.id"
                        class="p-3 flex items-center justify-between gap-3 text-xs"
                    >
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span class="font-semibold text-base-content truncate">{{ item.plant_name }}</span>
                                <span v-if="item.plant_size" :class="plantSizeBadgeClass(item.plant_size)">{{ item.plant_size }}</span>
                            </div>
                            <div class="text-base-content/65">Ordered: {{ item.quantity }}</div>
                        </div>
                        <div class="join shrink-0">
                            <button
                                type="button"
                                class="btn btn-xs join-item btn-outline border-base-300"
                                @click="fulfillmentDraft[item.id] = Math.max(0, Number(fulfillmentDraft[item.id] ?? 0) - 1)"
                            >
                                <Minus class="w-3 h-3" />
                            </button>
                            <input
                                v-model.number="fulfillmentDraft[item.id]"
                                type="number"
                                min="0"
                                :max="item.quantity"
                                class="input input-xs join-item w-14 text-center border-base-300 px-1 font-semibold bg-base-100"
                            />
                            <button
                                type="button"
                                class="btn btn-xs join-item btn-outline border-base-300"
                                @click="fulfillmentDraft[item.id] = Math.min(Number(item.quantity), Number(fulfillmentDraft[item.id] ?? 0) + 1)"
                            >
                                <Plus class="w-3 h-3" />
                            </button>
                        </div>
                    </div>
                </div>

                <div class="modal-action">
                    <Button variant="outline" size="sm" @click="fulfillmentOrder = null">Cancel</Button>
                    <Button size="sm" :disabled="savingFulfillment" @click="submitFulfillment">
                        {{ savingFulfillment ? 'Saving...' : 'Save Delivered Qty' }}
                    </Button>
                </div>
            </div>
            <div class="modal-backdrop bg-black/45" @click="fulfillmentOrder = null" />
        </div>
    </AppLayout>
</template>
