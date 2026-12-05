<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import Input from '@/Components/ui/Input.vue';
import ReceiptModal from '@/Components/Orders/ReceiptModal.vue';
import { ORDER_STATUS_LABELS, ORDER_STATUS_BUBBLE_CLASS } from '@/lib/statusStyles';
import { Plus, Search, Trash2, Edit3, Receipt, X } from 'lucide-vue-next';

const props = defineProps({
    orders: { type: Object, required: true },
    filters: { type: Object, required: true },
    customers: { type: Array, required: true },
    plants: { type: Array, required: true },
    personnel: { type: Array, required: true },
});

const statusLabels = ORDER_STATUS_LABELS;

const searchInput = ref(props.filters.search ?? '');
const statusFilter = ref(props.filters.status ?? '');
const priceTypeFilter = ref(props.filters.price_type ?? '');

const showDrawer = ref(false);
const editingOrderId = ref(null);
const receiptOrder = ref(null);
const expandedOrderId = ref(null);

const plantsById = computed(() => {
    const map = new Map();
    for (const p of props.plants) map.set(p.id, p);
    return map;
});

const form = useForm({
    customer_id: '',
    personnel_id: '',
    ordered_at: new Date().toISOString().slice(0, 10),
    status: 'will_order',
    price_type: 'retail',
    order_discount: 0,
    commission_rate: 0.1,
    commission_amount: '',
    items: [{ plant_id: '', quantity: 1, unit_price: '' }],
});

const resolvePlantPrice = (plantId, priceType) => {
    const p = plantsById.value.get(Number(plantId));
    if (!p) return 0;
    if (priceType === 'pickup') return p.pickup_price ?? p.price;
    if (priceType === 'reseller') return p.reseller_price ?? p.price;
    return p.price;
};

const openCreate = () => {
    editingOrderId.value = null;
    form.reset();
    form.customer_id = props.customers[0]?.id ?? '';
    form.personnel_id = '';
    form.ordered_at = new Date().toISOString().slice(0, 10);
    form.status = 'will_order';
    form.price_type = 'retail';
    form.order_discount = 0;
    form.commission_rate = 0.1;
    form.commission_amount = '';
    form.items = [
        {
            plant_id: props.plants[0]?.id ?? '',
            quantity: 1,
            unit_price: props.plants[0] ? resolvePlantPrice(props.plants[0].id, 'retail') : 0,
        },
    ];
    showDrawer.value = true;
};

const openEdit = (order) => {
    editingOrderId.value = order.id;
    form.customer_id = order.customer_id;
    form.personnel_id = order.personnel_id ?? '';
    form.ordered_at = order.ordered_at ?? new Date().toISOString().slice(0, 10);
    form.status = order.status;
    form.price_type = order.price_type;
    form.order_discount = order.order_discount;
    form.commission_rate = order.commission_rate ?? 0.1;
    form.commission_amount = '';
    form.items = order.items.map((item) => ({
        plant_id: item.plant_id,
        quantity: item.quantity,
        unit_price: item.unit_price,
    }));
    showDrawer.value = true;
};

const onPriceTypeChange = () => {
    for (const item of form.items) {
        if (item.plant_id) {
            item.unit_price = resolvePlantPrice(item.plant_id, form.price_type);
        }
    }
};

const onPlantSelect = (idx) => {
    const item = form.items[idx];
    if (item && item.plant_id) {
        item.unit_price = resolvePlantPrice(item.plant_id, form.price_type);
    }
};

const addItemRow = () => {
    const defaultPlant = props.plants[0];
    form.items.push({
        plant_id: defaultPlant?.id ?? '',
        quantity: 1,
        unit_price: defaultPlant ? resolvePlantPrice(defaultPlant.id, form.price_type) : 0,
    });
};

const removeItemRow = (idx) => {
    if (form.items.length > 1) {
        form.items.splice(idx, 1);
    }
};

const livePreview = computed(() => {
    let gross = 0;
    let cost = 0;
    for (const item of form.items) {
        const qty = Number(item.quantity || 0);
        const unit = Number(item.unit_price || 0);
        const plant = plantsById.value.get(Number(item.plant_id));
        gross += qty * unit;
        cost += qty * Number(plant?.cost_price || 0);
    }
    const discount = Number(form.order_discount || 0);
    const net = Math.max(0, gross - discount);
    const rate = Number(form.commission_rate || 0);
    const grossProfit = Math.max(0, net - cost);
    const commission =
        form.status === 'delivered' && form.personnel_id
            ? form.commission_amount !== '' && form.commission_amount !== null
                ? Number(form.commission_amount)
                : Number((grossProfit * rate).toFixed(2))
            : 0;
    const profit = net - cost - commission;
    return { gross, discount, net, cost, commission, profit };
});

const submitOrder = () => {
    const payload = {
        ...form.data(),
        personnel_id: form.personnel_id || null,
        commission_amount: form.commission_amount === '' ? null : Number(form.commission_amount),
    };

    if (editingOrderId.value) {
        form.transform(() => payload).put(`/orders/${editingOrderId.value}`, {
            preserveScroll: true,
            onSuccess: () => {
                showDrawer.value = false;
            },
        });
    } else {
        form.transform(() => payload).post('/orders', {
            preserveScroll: true,
            onSuccess: () => {
                showDrawer.value = false;
            },
        });
    }
};

const changeOrderStatus = (orderId, nextStatus) => {
    router.patch(`/orders/${orderId}/status`, { status: nextStatus }, { preserveScroll: true });
};

const deleteOrder = (order) => {
    if (confirm(`Delete Order #${order.id} for ${order.customer_name}? Stock quantities will be restored.`)) {
        router.delete(`/orders/${order.id}`, { preserveScroll: true });
    }
};

const applyFilters = () => {
    router.get(
        '/orders',
        {
            search: searchInput.value || undefined,
            status: statusFilter.value || undefined,
            price_type: priceTypeFilter.value || undefined,
        },
        { preserveState: true, replace: true },
    );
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
                    <h1 class="font-display text-lg uppercase text-primary">Orders</h1>
                    <p class="text-xs text-base-content/70">{{ orders.total }} sales orders with live margin &amp; commission tracking</p>
                </div>

                <Button size="sm" @click="openCreate">
                    <Plus class="w-4 h-4" />
                    Add Order
                </Button>
            </div>
        </template>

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
                    <option value="pickup">Pickup</option>
                    <option value="reseller">Reseller</option>
                </select>
            </div>
        </Card>

        <Card>
            <div class="overflow-x-auto">
                <table class="table table-zebra table-sm">
                    <thead>
                        <tr class="text-xs uppercase tracking-wider text-base-content/70">
                            <th>Order</th>
                            <th>Customer</th>
                            <th>Items</th>
                            <th>Tier &amp; Staff</th>
                            <th>Status</th>
                            <th class="text-right">Net / Profit</th>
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
                                    <Badge variant="outline" class="capitalize">{{ order.price_type }}</Badge>
                                    <div v-if="order.personnel_name" class="mt-1 text-base-content/75">
                                        {{ order.personnel_name }} ({{ formatCurrency(order.commission_amount) }})
                                    </div>
                                </td>
                                <td class="whitespace-nowrap">
                                    <select
                                        :value="order.status"
                                        :class="[
                                            'select select-xs rounded-full font-semibold border px-3 w-auto min-w-36 shadow-2xs',
                                            ORDER_STATUS_BUBBLE_CLASS[order.status] ?? 'bg-slate-600 text-white border-slate-700',
                                        ]"
                                        @change="changeOrderStatus(order.id, $event.target.value)"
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
                                                <div class="text-base-content/65">{{ item.quantity }} × {{ formatCurrency(item.unit_price) }}</div>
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

        <div v-if="showDrawer" class="fixed inset-0 z-50 flex justify-end bg-neutral/60">
            <div class="w-full max-w-2xl bg-base-100 text-base-content h-full overflow-y-auto shadow-2xl flex flex-col border-l border-primary/20">
                <div class="px-6 py-4 border-b border-primary/15 bg-base-200 flex items-center justify-between sticky top-0 z-10">
                    <div>
                        <h2 class="font-display text-base uppercase text-primary">
                            {{ editingOrderId ? `Edit Order #${editingOrderId}` : 'New Sales Order' }}
                        </h2>
                        <p class="text-xs text-base-content/70">Snapshot pricing, stock deduction &amp; commission preview</p>
                    </div>
                    <button type="button" class="btn btn-ghost btn-sm btn-square" @click="showDrawer = false">
                        <X class="w-5 h-5" />
                    </button>
                </div>

                <form class="p-6 space-y-5 flex-1" @submit.prevent="submitOrder">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Customer</legend>
                            <select v-model="form.customer_id" required class="select w-full bg-base-100 border-primary/30">
                                <option v-for="c in customers" :key="c.id" :value="c.id">
                                    {{ c.name }} {{ c.contact_no ? `(${c.contact_no})` : '' }}
                                </option>
                            </select>
                        </fieldset>

                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Order Date</legend>
                            <Input v-model="form.ordered_at" type="text" placeholder="YYYY-MM-DD" />
                        </fieldset>

                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Status</legend>
                            <select v-model="form.status" class="select w-full bg-base-100 border-primary/30">
                                <option v-for="(label, key) in statusLabels" :key="key" :value="key">{{ label }}</option>
                            </select>
                        </fieldset>

                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Price Tier</legend>
                            <select v-model="form.price_type" class="select w-full bg-base-100 border-primary/30" @change="onPriceTypeChange">
                                <option value="retail">Retail</option>
                                <option value="pickup">Pickup</option>
                                <option value="reseller">Reseller</option>
                            </select>
                        </fieldset>
                    </div>

                    <div class="space-y-3">
                        <div class="flex items-center justify-between">
                            <span class="text-xs font-semibold uppercase tracking-wider text-base-content/75">Order Items</span>
                            <Button size="sm" variant="outline" @click="addItemRow">
                                <Plus class="w-3.5 h-3.5" />
                                Add Plant
                            </Button>
                        </div>

                        <div
                            v-for="(item, idx) in form.items"
                            :key="idx"
                            class="grid grid-cols-12 gap-2 items-center rounded-box border border-primary/20 p-2.5 bg-base-200/70"
                        >
                            <div class="col-span-6">
                                <select
                                    v-model="item.plant_id"
                                    required
                                    class="select select-sm w-full bg-base-100 border-primary/30"
                                    @change="onPlantSelect(idx)"
                                >
                                    <option v-for="p in plants" :key="p.id" :value="p.id">
                                        {{ p.name }} (Stock: {{ p.stock_quantity }})
                                    </option>
                                </select>
                            </div>
                            <div class="col-span-2">
                                <Input v-model.number="item.quantity" type="number" min="1" placeholder="Qty" class="input-sm" />
                            </div>
                            <div class="col-span-3">
                                <Input v-model.number="item.unit_price" type="number" step="0.01" min="0" placeholder="Price" class="input-sm" />
                            </div>
                            <div class="col-span-1 text-right">
                                <button type="button" class="btn btn-ghost btn-xs btn-square text-error" @click="removeItemRow(idx)">
                                    <Trash2 class="w-4 h-4" />
                                </button>
                            </div>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Order Discount (PHP)</legend>
                            <Input v-model.number="form.order_discount" type="number" step="0.01" min="0" />
                        </fieldset>
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Personnel</legend>
                            <select v-model="form.personnel_id" class="select w-full bg-base-100 border-primary/30">
                                <option value="">None</option>
                                <option v-for="person in personnel" :key="person.id" :value="person.id">
                                    {{ person.name }}
                                </option>
                            </select>
                        </fieldset>
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Commission Rate</legend>
                            <Input v-model.number="form.commission_rate" type="number" step="0.01" min="0" max="1" />
                        </fieldset>
                    </div>

                    <div class="rounded-box border border-primary/25 bg-primary/10 p-4 space-y-1.5 text-xs">
                        <div class="flex justify-between">
                            <span>Subtotal</span>
                            <span class="font-semibold">{{ formatCurrency(livePreview.gross) }}</span>
                        </div>
                        <div class="flex justify-between">
                            <span>Discount</span>
                            <span>-{{ formatCurrency(livePreview.discount) }}</span>
                        </div>
                        <div class="flex justify-between">
                            <span>Estimated Cost · Commission</span>
                            <span>{{ formatCurrency(livePreview.cost) }} · {{ formatCurrency(livePreview.commission) }}</span>
                        </div>
                        <div class="flex justify-between text-sm font-semibold border-t border-primary/20 pt-2">
                            <span>Net Total / Est. Profit</span>
                            <span class="text-primary">
                                {{ formatCurrency(livePreview.net) }} / {{ formatCurrency(livePreview.profit) }}
                            </span>
                        </div>
                    </div>

                    <div class="flex justify-end gap-2 pt-2">
                        <Button variant="outline" @click="showDrawer = false">Cancel</Button>
                        <Button type="submit" :disabled="form.processing">
                            {{ form.processing ? 'Saving...' : (editingOrderId ? 'Save Order' : 'Create Order') }}
                        </Button>
                    </div>
                </form>
            </div>
        </div>

        <ReceiptModal :order="receiptOrder" @close="receiptOrder = null" />
    </AppLayout>
</template>
