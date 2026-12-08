<script setup>
import { ref, watch } from 'vue';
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
import { ORDER_STATUS_LABELS, ORDER_STATUS_BUBBLE_CLASS, PRICE_TYPE_LABELS } from '@/lib/statusStyles';
import { Plus, Search, Trash2, Edit3, Receipt } from 'lucide-vue-next';

const props = defineProps({
    orders: { type: Object, required: true },
    filters: { type: Object, required: true },
    customers: { type: Array, required: true },
    plants: { type: Array, required: true },
    personnel: { type: Array, required: true },
    deliveries: { type: Array, default: () => [] },
    deliveryCandidates: { type: Array, default: () => [] },
    suppliers: { type: Array, default: () => [] },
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
const receiptOrder = ref(null);
const expandedOrderId = ref(null);

const openCreate = () => {
    editingOrder.value = null;
    showOrderModal.value = true;
};

const openEdit = (order) => {
    editingOrder.value = order;
    showOrderModal.value = true;
};

const changeOrderStatus = async (order, nextStatus, event) => {
    if (nextStatus === order.status) return;
    const fromLabel = statusLabels[order.status] ?? order.status;
    const toLabel = statusLabels[nextStatus] ?? nextStatus;
    const ok = await confirmAction({
        title: `Change Order #${order.id} Status?`,
        message: `Update status from "${fromLabel}" to "${toLabel}"?`,
        detail:
            nextStatus === 'delivered' || order.status === 'delivered'
                ? 'Delivered status updates realized revenue, profit, and staff commission totals.'
                : '',
        confirmText: 'Proceed',
        cancelText: 'No',
        variant: 'warning',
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
            <div class="flex flex-wrap items-center justify-between gap-4 w-full">
                <div>
                    <h1 class="font-display text-lg uppercase text-primary">
                        {{ currentTab === 'deliveries' ? 'Delivery Schedules' : 'Orders' }}
                    </h1>
                    <p class="text-xs text-base-content/70">
                        {{
                            currentTab === 'deliveries'
                                ? 'Group area orders into truck trips & manage pre-delivery supplier sourcing'
                                : `${orders.total} sales orders with live margin & commission tracking`
                        }}
                    </p>
                </div>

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
            @open-receipt="receiptOrder = $event"
        />

        <template v-else>
        <Card>
            <div class="flex flex-wrap items-center gap-3">
                <form class="flex-1 min-w-60 flex gap-2" @submit.prevent="applyFilters">
                    <label class="input bg-base-100 border-primary/30 flex items-center gap-2 flex-1">
                        <Search class="w-4 h-4 text-base-content/50" />
                        <input
                            v-model="searchInput"
                            type="search"
                            placeholder="Search order #, customer, or plant..."
                            class="grow"
                        />
                    </label>
                    <Button type="submit" variant="secondary">Filter</Button>
                </form>

                <select v-model="statusFilter" class="select bg-base-100 border-primary/30 w-auto" @change="applyFilters">
                    <option value="">All Statuses</option>
                    <option v-for="(label, key) in statusLabels" :key="key" :value="key">{{ label }}</option>
                </select>

                <select v-model="priceTypeFilter" class="select bg-base-100 border-primary/30 w-auto" @change="applyFilters">
                    <option value="">All Price Tiers</option>
                    <option value="retail">Retail</option>
                    <option value="pickup">Pickup / Reseller</option>
                    <option value="discounted">Discounted</option>
                </select>
            </div>
        </Card>

        <Card>
            <div class="overflow-x-auto">
                <table class="table table-zebra table-sm">
                    <thead>
                        <tr class="text-xs uppercase tracking-wider text-base-content/70">
                            <SortableHeader label="Order" column="id" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Customer" column="customer" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Items" column="items_qty" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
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
                                        class="link link-primary font-semibold"
                                        @click="expandedOrderId = expandedOrderId === order.id ? null : order.id"
                                    >
                                        #{{ order.id }}
                                    </button>
                                    <div class="text-xs text-base-content/65">{{ order.ordered_at }}</div>
                                </td>
                                <td>
                                    <div class="font-semibold text-base-content">{{ order.customer_name }}</div>
                                    <div v-if="order.customer_contact" class="text-xs text-base-content/65">{{ order.customer_contact }}</div>
                                </td>
                                <td class="text-xs text-base-content/80">
                                    <button
                                        type="button"
                                        class="text-left hover:underline cursor-pointer"
                                        @click="expandedOrderId = expandedOrderId === order.id ? null : order.id"
                                    >
                                        {{ order.items.length }} line(s) ·
                                        {{ order.items.reduce((acc, i) => acc + i.quantity, 0) }} plant(s)
                                    </button>
                                </td>
                                <td class="text-xs">
                                    <Badge variant="outline">{{ PRICE_TYPE_LABELS[order.price_type] ?? order.price_type }}</Badge>
                                    <div v-if="order.personnel_name" class="mt-1 text-base-content/75">
                                        {{ order.personnel_name }} ({{ formatCurrency(order.commission_amount) }})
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
                                    <select
                                        :value="order.status"
                                        :class="[
                                            'select select-xs rounded-full font-semibold border px-3 w-auto min-w-36 shadow-2xs',
                                            ORDER_STATUS_BUBBLE_CLASS[order.status] ?? 'bg-slate-600 text-white border-slate-700',
                                        ]"
                                        @change="changeOrderStatus(order, $event.target.value, $event)"
                                    >
                                        <option
                                            v-for="(label, key) in statusLabels"
                                            :key="key"
                                            :value="key"
                                            class="bg-base-100 text-base-content font-medium"
                                        >
                                            {{ label }}
                                        </option>
                                    </select>
                                </td>
                                <td class="text-right whitespace-nowrap">
                                    <div class="font-semibold text-base-content">{{ formatCurrency(order.net_total) }}</div>
                                    <div class="text-xs text-primary">Profit {{ formatCurrency(order.net_profit) }}</div>
                                </td>
                                <td class="text-right whitespace-nowrap space-x-1">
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
                                    <div class="text-xs font-semibold text-base-content/80 mb-2">Line Items</div>
                                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2">
                                        <div
                                            v-for="item in order.items"
                                            :key="item.id"
                                            class="flex items-center justify-between rounded-box border border-primary/15 bg-base-100 px-3 py-2 text-xs"
                                        >
                                            <div>
                                                <div class="font-semibold text-base-content">{{ item.plant_name }}</div>
                                                <div class="text-base-content/65">
                                                    {{ item.quantity }} × {{ formatCurrency(item.unit_price) }}
                                                    <span v-if="item.item_discount > 0" class="text-accent font-medium">
                                                        (disc -{{ formatCurrency(item.item_discount) }}/ea)
                                                    </span>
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
                                            <div class="font-semibold text-primary">{{ formatCurrency(item.line_total) }}</div>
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
            :customers="customers"
            :plants="plants"
            :personnel="personnel"
            @close="showOrderModal = false"
        />

        <ReceiptModal :order="receiptOrder" @close="receiptOrder = null" />
    </AppLayout>
</template>
