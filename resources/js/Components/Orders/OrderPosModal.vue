<script setup>
import { computed, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import Button from '@/Components/ui/Button.vue';
import Input from '@/Components/ui/Input.vue';
import StatusSelect from '@/Components/ui/StatusSelect.vue';
import { useConfirm } from '@/composables/useConfirm';
import { ORDER_STATUS_LABELS, ORDER_STATUS_BUBBLE_CLASS, ORDER_STATUS_DOT_CLASS, PERSONNEL_ROLE_LABELS } from '@/lib/statusStyles';
import { plantSizeBadgeClass } from '@/lib/plantSize';
import { Check, ChevronDown, Gift, Minus, Plus, Search, ShoppingBag, Trash2, User, X } from 'lucide-vue-next';

const props = defineProps({
    open: { type: Boolean, default: false },
    editingOrder: { type: Object, default: null },
    initialCustomerId: { type: [Number, String], default: null },
    customers: { type: Array, required: true },
    plants: { type: Array, required: true },
    personnel: { type: Array, required: true },
});

const emit = defineEmits(['close']);

const statusLabels = ORDER_STATUS_LABELS;
const { confirmAction } = useConfirm();

const productSearch = ref('');
const customerSearch = ref('');
const showCustomerDropdown = ref(false);
const dateNa = ref(false);
const selectedRowKey = ref(null);
let rowKeySeq = 1;
const nextRowKey = () => `row-${rowKeySeq++}`;
const mobileTab = ref('catalog');
const showMobileDetails = ref(false);

const totalCartUnits = computed(() =>
    form.items.reduce((acc, item) => acc + Number(item.quantity || 0), 0),
);

const plantsById = computed(() => {
    const map = new Map();
    for (const p of props.plants) map.set(p.id, p);
    return map;
});

const customersById = computed(() => {
    const map = new Map();
    for (const c of props.customers) map.set(c.id, c);
    return map;
});

const DEFAULT_COMMISSION_RATE = 0.1;

const parseCommissionRate = (value, fallback = DEFAULT_COMMISSION_RATE) => {
    if (value === '' || value === null || value === undefined) {
        return fallback;
    }
    const parsed = Number(value);
    if (!Number.isFinite(parsed)) {
        return fallback;
    }
    return Math.max(0, Math.min(1, parsed));
};

const form = useForm({
    customer_id: '',
    personnel_id: '',
    secondary_personnel_id: '',
    ordered_at: new Date().toISOString().slice(0, 10),
    status: 'will_order',
    price_type: 'retail',
    order_discount: 0,
    shipping_fee: 0,
    commission_rate: DEFAULT_COMMISSION_RATE,
    commission_amount: '',
    secondary_commission_rate: 0,
    secondary_commission_amount: '',
    items: [],
});

const resolvePlantPrice = (plantId, priceType) => {
    const p = plantsById.value.get(Number(plantId));
    if (!p) return 0;
    if (priceType === 'pickup' || priceType === 'reseller') return p.pickup_price ?? p.price;
    if (priceType === 'discounted') return p.discounted_price ?? p.price;
    return p.price;
};

const formatCustomerLabel = (c) => (c.contact_no ? `${c.name} (${c.contact_no})` : c.name);

const resetForOpen = () => {
    mobileTab.value = 'catalog';
    showMobileDetails.value = false;
    form.clearErrors();
    productSearch.value = '';
    showCustomerDropdown.value = false;

    if (props.editingOrder) {
        const order = props.editingOrder;
        form.customer_id = order.customer_id;
        form.personnel_id = order.personnel_id ?? '';
        form.secondary_personnel_id = order.secondary_personnel_id ?? '';
        const isNa = !order.ordered_at || order.ordered_at === 'N/A';
        dateNa.value = isNa;
        form.ordered_at = isNa ? '' : order.ordered_at;
        form.status = order.status;
        form.price_type = order.price_type === 'reseller' ? 'pickup' : order.price_type;
        form.order_discount = Number(order.order_discount ?? 0);
        form.shipping_fee = Number(order.shipping_fee ?? 0);
        form.commission_rate = parseCommissionRate(order.commission_rate, DEFAULT_COMMISSION_RATE);
        form.commission_amount = '';
        form.secondary_commission_rate = parseCommissionRate(order.secondary_commission_rate, 0);
        form.secondary_commission_amount = '';
        form.items = (order.items ?? []).map((item) => {
            const isFreebie = Boolean(item.is_freebie);
            const fallbackBase = resolvePlantPrice(item.plant_id, form.price_type);
            const rawUnit = Number(item.base_unit_price ?? item.unit_price ?? 0);
            return {
                row_key: nextRowKey(),
                plant_id: item.plant_id,
                plant_name: item.plant_name ?? plantsById.value.get(item.plant_id)?.name ?? 'Plant',
                plant_size: item.plant_size ?? plantsById.value.get(item.plant_id)?.size ?? null,
                quantity: Number(item.quantity),
                unit_price: isFreebie ? 0 : rawUnit,
                _saved_unit_price: isFreebie ? fallbackBase : rawUnit,
                item_discount: isFreebie ? 0 : Number(item.item_discount ?? 0),
                is_freebie: isFreebie,
            };
        });
        const matchedCust = customersById.value.get(Number(order.customer_id));
        customerSearch.value = matchedCust ? formatCustomerLabel(matchedCust) : order.customer_name ?? '';
        selectedRowKey.value = form.items[0]?.row_key ?? null;
    } else {
        form.reset();
        const preselected = props.initialCustomerId
            ? customersById.value.get(Number(props.initialCustomerId))
            : null;
        form.customer_id = preselected ? preselected.id : '';
        form.personnel_id = '';
        form.secondary_personnel_id = '';
        dateNa.value = false;
        form.ordered_at = new Date().toISOString().slice(0, 10);
        form.status = 'will_order';
        form.price_type = 'retail';
        form.order_discount = 0;
        form.shipping_fee = 0;
        form.commission_rate = DEFAULT_COMMISSION_RATE;
        form.commission_amount = '';
        form.secondary_commission_rate = 0;
        form.secondary_commission_amount = '';
        form.items = [];
        customerSearch.value = preselected ? formatCustomerLabel(preselected) : '';
        selectedRowKey.value = null;
    }
};

watch(
    () => [props.open, props.editingOrder, props.initialCustomerId],
    ([isOpen]) => {
        if (isOpen) {
            resetForOpen();
        }
    },
    { immediate: true },
);

const filteredPlants = computed(() => {
    const q = productSearch.value.trim().toLowerCase();
    if (q === '') return props.plants;
    return props.plants.filter((p) => {
        const nameMatch = p.name.toLowerCase().includes(q);
        const catMatch = (p.classification || '').toLowerCase().includes(q);
        const sizeMatch = (p.size || '').toLowerCase().includes(q);
        return nameMatch || catMatch || sizeMatch;
    });
});

const cartByPlantId = computed(() => {
    const map = new Map();
    for (const item of form.items) {
        const current = map.get(item.plant_id);
        const nextQty = Number(item.quantity || 0);
        if (current) {
            current.quantity += nextQty;
        } else {
            map.set(item.plant_id, { quantity: nextQty });
        }
    }
    return map;
});

const filteredCustomers = computed(() => {
    const q = customerSearch.value.trim().toLowerCase();
    const list = q === ''
        ? props.customers
        : props.customers.filter(
              (c) =>
                  c.name.toLowerCase().includes(q) ||
                  (c.real_name && c.real_name.toLowerCase().includes(q)) ||
                  (c.contact_no && c.contact_no.toLowerCase().includes(q)),
          );
    return list.slice(0, 12);
});

const selectCustomer = (c) => {
    form.customer_id = c.id;
    customerSearch.value = formatCustomerLabel(c);
    showCustomerDropdown.value = false;
};

const clearCustomer = () => {
    form.customer_id = '';
    customerSearch.value = '';
    showCustomerDropdown.value = true;
};

const onCustomerInput = () => {
    showCustomerDropdown.value = true;
    const selected = customersById.value.get(Number(form.customer_id));
    if (selected && formatCustomerLabel(selected) !== customerSearch.value) {
        form.customer_id = '';
    }
};

const addPlantToCart = (plant) => {
    const existing = form.items.find((i) => i.plant_id === plant.id && !i.is_freebie);
    if (existing) {
        existing.quantity = Number(existing.quantity || 0) + 1;
        selectedRowKey.value = existing.row_key;
    } else {
        const basePrice = resolvePlantPrice(plant.id, form.price_type);
        const row = {
            row_key: nextRowKey(),
            plant_id: plant.id,
            plant_name: plant.name,
            plant_size: plant.size ?? null,
            quantity: 1,
            unit_price: basePrice,
            _saved_unit_price: basePrice,
            item_discount: 0,
            is_freebie: false,
        };
        form.items.push(row);
        selectedRowKey.value = row.row_key;
    }
};

const addFreebieLineForPlant = (plantId) => {
    const existing = form.items.find((i) => i.plant_id === plantId && i.is_freebie);
    if (existing) {
        existing.quantity = Number(existing.quantity || 0) + 1;
        selectedRowKey.value = existing.row_key;
        return;
    }
    const plant = plantsById.value.get(Number(plantId));
    if (!plant) return;
    const row = {
        row_key: nextRowKey(),
        plant_id: plant.id,
        plant_name: plant.name,
        plant_size: plant.size ?? null,
        quantity: 1,
        unit_price: 0,
        _saved_unit_price: resolvePlantPrice(plant.id, form.price_type),
        item_discount: 0,
        is_freebie: true,
    };
    form.items.push(row);
    selectedRowKey.value = row.row_key;
};

const toggleItemFreebie = (item) => {
    if (!item.is_freebie) {
        if (Number(item.unit_price || 0) > 0) {
            item._saved_unit_price = Number(item.unit_price);
        }
        item.is_freebie = true;
        item.unit_price = 0;
        item.item_discount = 0;
    } else {
        item.is_freebie = false;
        item.unit_price = Number(item._saved_unit_price || resolvePlantPrice(item.plant_id, form.price_type));
    }
    selectedRowKey.value = item.row_key;
};

const removeCartItem = (rowKey) => {
    const idx = form.items.findIndex((i) => i.row_key === rowKey);
    if (idx === -1) return;
    form.items.splice(idx, 1);
    if (selectedRowKey.value === rowKey) {
        selectedRowKey.value = form.items[0]?.row_key ?? null;
    }
};

const selectedItem = computed(() => form.items.find((i) => i.row_key === selectedRowKey.value) ?? null);

const decrementSelectedQty = () => {
    if (!selectedItem.value) return;
    if (Number(selectedItem.value.quantity) > 1) {
        selectedItem.value.quantity = Number(selectedItem.value.quantity) - 1;
    } else {
        removeCartItem(selectedItem.value.row_key);
    }
};

const incrementSelectedQty = () => {
    if (!selectedItem.value) return;
    selectedItem.value.quantity = Number(selectedItem.value.quantity || 0) + 1;
};

const onPriceTypeChange = () => {
    for (const item of form.items) {
        const tierPrice = resolvePlantPrice(item.plant_id, form.price_type);
        item._saved_unit_price = tierPrice;
        if (!item.is_freebie) {
            item.unit_price = tierPrice;
        }
    }
};

const onStatusChange = (nextStatus) => {
    if (nextStatus === 'will_pickup' && form.price_type !== 'pickup') {
        form.price_type = 'pickup';
        onPriceTypeChange();
    }
};

const onDateNaToggle = () => {
    if (dateNa.value) {
        form.ordered_at = '';
    } else if (!form.ordered_at) {
        form.ordered_at = new Date().toISOString().slice(0, 10);
    }
};

const livePreview = computed(() => {
    let baseSubtotal = 0;
    let bulkDiscount = 0;
    let gross = 0;
    let cost = 0;

    for (const item of form.items) {
        const qty = Number(item.quantity || 0);
        const plant = plantsById.value.get(Number(item.plant_id));
        if (!item.is_freebie) {
            const unit = Number(item.unit_price || 0);
            const itemDisc = Math.max(0, Number(item.item_discount || 0));
            const finalUnit = Math.max(0, unit - itemDisc);
            baseSubtotal += qty * unit;
            bulkDiscount += qty * Math.min(unit, itemDisc);
            gross += qty * finalUnit;
        }
        cost += qty * Number(plant?.cost_price || 0);
    }

    const discount = Number(form.order_discount || 0);
    const shippingFee = Math.max(0, Number(form.shipping_fee || 0));
    const net = Math.max(0, gross - discount) + shippingFee;
    const rate = parseCommissionRate(form.commission_rate, DEFAULT_COMMISSION_RATE);
    const secondaryRate = form.secondary_personnel_id ? parseCommissionRate(form.secondary_commission_rate, 0) : 0;
    const grossProfit = Math.max(0, net - cost);
    const primaryCommission =
        form.status === 'delivered' && form.personnel_id
            ? form.commission_amount !== '' && form.commission_amount !== null
                ? Number(form.commission_amount)
                : Number((grossProfit * rate).toFixed(2))
            : 0;
    const secondaryCommission =
        form.status === 'delivered' && form.secondary_personnel_id
            ? form.secondary_commission_amount !== '' && form.secondary_commission_amount !== null
                ? Number(form.secondary_commission_amount)
                : Number((grossProfit * secondaryRate).toFixed(2))
            : 0;
    const commission = Number((primaryCommission + secondaryCommission).toFixed(2));
    const projectedPrimary = form.personnel_id ? Number((grossProfit * rate).toFixed(2)) : 0;
    const projectedSecondary = form.secondary_personnel_id ? Number((grossProfit * secondaryRate).toFixed(2)) : 0;
    const projectedCommission = Number((projectedPrimary + projectedSecondary).toFixed(2));
    const profit = net - cost - commission;

    return { baseSubtotal, bulkDiscount, gross, discount, shippingFee, net, cost, primaryCommission, secondaryCommission, commission, projectedCommission, profit };
});

const showSecondaryPersonnel = computed(
    () => form.status === 'will_pickup' || form.price_type === 'pickup' || Boolean(form.secondary_personnel_id),
);

const onPersonnelChange = () => {
    if (form.personnel_id && Number(form.personnel_id) === Number(form.secondary_personnel_id)) {
        form.secondary_personnel_id = '';
        form.secondary_commission_rate = 0;
    }
    const person = props.personnel.find((p) => Number(p.id) === Number(form.personnel_id));
    if (person && Number(person.default_commission_rate) > 0) {
        form.commission_rate = Number(person.default_commission_rate);
    } else {
        form.commission_rate = DEFAULT_COMMISSION_RATE;
    }
};

const onSecondaryPersonnelChange = () => {
    if (!form.secondary_personnel_id) {
        form.secondary_commission_rate = 0;
        return;
    }
    const person = props.personnel.find((p) => Number(p.id) === Number(form.secondary_personnel_id));
    if (person && person.default_commission_rate !== undefined && person.default_commission_rate !== null) {
        form.secondary_commission_rate = Number(person.default_commission_rate);
    }
};

const itemLineAmount = (item) => {
    if (item.is_freebie) return 0;
    const qty = Number(item.quantity || 0);
    const unit = Number(item.unit_price || 0);
    const disc = Math.max(0, Number(item.item_discount || 0));
    return qty * Math.max(0, unit - disc);
};

const selectablePersonnel = computed(() =>
    props.personnel.filter(
        (p) =>
            p.status === 'active' ||
            Number(p.id) === Number(form.personnel_id) ||
            Number(p.id) === Number(form.secondary_personnel_id),
    ),
);

const canSaveWithoutItems = computed(() => form.status === 'will_pickup' || form.status === 'will_order');

const readXsrfHeaders = () => {
    const headers = { 'Content-Type': 'application/json', Accept: 'application/json' };
    const metaToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
    if (metaToken) headers['X-CSRF-TOKEN'] = metaToken;
    const xsrfCookie = document.cookie.split('; ').find((row) => row.startsWith('XSRF-TOKEN='));
    if (xsrfCookie) headers['X-XSRF-TOKEN'] = decodeURIComponent(xsrfCookie.split('=')[1]);
    return headers;
};

const submitOrder = async () => {
    if (!form.customer_id || !form.personnel_id || (form.items.length === 0 && !canSaveWithoutItems.value)) return;

    const isEmptyOrder = form.items.length === 0 && canSaveWithoutItems.value;
    const isPickup = form.status === 'will_pickup';
    const isEditing = Boolean(props.editingOrder);

    let confirmDuplicateOrder = false;
    if (!isEditing) {
        try {
            const res = await fetch('/orders/check-duplicates', {
                method: 'POST',
                headers: readXsrfHeaders(),
                body: JSON.stringify({
                    customer_id: Number(form.customer_id),
                    status: form.status,
                    price_type: form.price_type,
                    order_discount: Number(form.order_discount || 0),
                    shipping_fee: Math.max(0, Number(form.shipping_fee || 0)),
                    items: form.items.map((item) => ({
                        plant_id: Number(item.plant_id),
                        quantity: Number(item.quantity),
                        is_freebie: Boolean(item.is_freebie),
                    })),
                }),
            });
            if (res.ok) {
                const data = await res.json();
                if (Array.isArray(data.matches) && data.matches.length > 0) {
                    const match = data.matches[0];
                    const proceedDuplicate = await confirmAction({
                        title: 'Possible Duplicate Order?',
                        message: `Order #${match.id} (${match.items_summary}) was just saved ${match.created_at_human} for this customer.`,
                        detail: 'Click "Save Anyway" only if this is intentionally a second separate order.',
                        confirmText: 'Save Anyway',
                        cancelText: 'Cancel',
                        variant: 'warning',
                    });
                    if (!proceedDuplicate) return;
                    confirmDuplicateOrder = true;
                }
            }
        } catch {
            // Fall through to server-side duplicate check
        }
    }

    if (!confirmDuplicateOrder) {
        const ok = await confirmAction({
            title: isEditing
                ? `Update Order #${props.editingOrder.id}?`
                : isEmptyOrder
                  ? (isPickup ? 'Save Pick-up Visit?' : 'Save Will Order?')
                  : 'Create New Order?',
            message: isEditing
                ? 'Save changes to this order?'
                : isEmptyOrder
                  ? (isPickup
                      ? 'Save this Will Pickup customer with no plants selected yet?'
                      : 'Save this Will Order customer with no plants selected yet?')
                  : 'Create this sales order now?',
            detail: isEmptyOrder
                ? (isPickup
                    ? 'Pick-up visit with no plants selected yet — you can add plants when the customer arrives.'
                    : 'Will Order entry with no plants selected yet — you can add plants once the customer confirms their list.')
                : `Net Total: ${formatCurrency(livePreview.value.net)} (${form.items.length} line item(s))`,
            confirmText: 'Proceed',
            cancelText: 'No',
        });
        if (!ok) return;
    }

    const payload = {
        customer_id: Number(form.customer_id),
        personnel_id: form.personnel_id || null,
        secondary_personnel_id: form.secondary_personnel_id || null,
        ordered_at: dateNa.value ? 'N/A' : form.ordered_at || null,
        status: form.status,
        price_type: form.price_type,
        order_discount: Number(form.order_discount || 0),
        shipping_fee: Math.max(0, Number(form.shipping_fee || 0)),
        commission_rate: parseCommissionRate(form.commission_rate, DEFAULT_COMMISSION_RATE),
        commission_amount: form.commission_amount === '' ? null : Number(form.commission_amount),
        secondary_commission_rate: form.secondary_personnel_id ? parseCommissionRate(form.secondary_commission_rate, 0) : 0,
        secondary_commission_amount: form.secondary_commission_amount === '' ? null : Number(form.secondary_commission_amount),
        confirm_duplicate_order: confirmDuplicateOrder,
        items: form.items.map((item) => ({
            plant_id: Number(item.plant_id),
            quantity: Number(item.quantity),
            unit_price: item.is_freebie ? 0 : Number(item.unit_price),
            item_discount: item.is_freebie ? 0 : Math.max(0, Number(item.item_discount || 0)),
            is_freebie: Boolean(item.is_freebie),
        })),
    };

    if (isEditing) {
        form.transform(() => payload).put(`/orders/${props.editingOrder.id}`, {
            preserveScroll: true,
            onSuccess: () => emit('close'),
        });
    } else {
        form.transform(() => payload).post('/orders', {
            preserveScroll: true,
            onSuccess: () => emit('close'),
        });
    }
};

const formatCurrency = (value) =>
    new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value || 0));

const selectedCustomerSummary = computed(() => {
    const c = customersById.value.get(Number(form.customer_id));
    return c?.name || customerSearch.value.trim() || '';
});

const openMobileCustomerPicker = () => {
    mobileTab.value = 'catalog';
    showMobileDetails.value = true;
};
</script>

<template>
    <div v-if="open" class="modal modal-open">
        <div
            class="modal-box w-full h-[100dvh] max-h-[100dvh] rounded-none sm:rounded-box sm:max-w-6xl sm:w-[96vw] lg:h-[88vh] sm:max-h-[92vh] p-0 bg-white dark:bg-base-100 text-base-content border border-primary/25 shadow-2xl flex flex-col overflow-hidden"
        >
            <!-- Top Title Bar -->
            <div class="px-3 sm:px-5 py-2 sm:py-3 border-b border-primary/15 bg-slate-50 dark:bg-base-200 flex items-center justify-between gap-3 shrink-0">
                <div class="flex items-center gap-2.5 min-w-0">
                    <div class="p-1.5 rounded-lg bg-primary/15 text-primary shrink-0">
                        <ShoppingBag class="w-4 h-4" />
                    </div>
                    <div class="min-w-0">
                        <h2 class="font-display text-sm sm:text-base uppercase text-primary truncate">
                            {{ editingOrder ? `Edit Order #${editingOrder.id}` : 'New Sales Order · POS' }}
                        </h2>
                        <p class="text-[11px] text-base-content/70 hidden sm:block">
                            Click plant cards on the left to build the order cart on the right
                        </p>
                    </div>
                </div>
                <button type="button" class="btn btn-ghost btn-sm btn-square shrink-0" aria-label="Close" @click="emit('close')">
                    <X class="w-4 h-4" />
                </button>
            </div>

            <!-- Mobile View Switcher (Catalog vs. Cart) -->
            <div role="tablist" class="tabs tabs-box tabs-sm lg:hidden mx-3 mt-2 shrink-0">
                <button
                    type="button"
                    role="tab"
                    :class="['tab flex-1 font-semibold', mobileTab === 'catalog' ? 'tab-active' : '']"
                    @click="mobileTab = 'catalog'"
                >
                    Plants
                </button>
                <button
                    type="button"
                    role="tab"
                    :class="['tab flex-1 font-semibold', mobileTab === 'cart' ? 'tab-active' : '']"
                    @click="mobileTab = 'cart'"
                >
                    Cart ({{ totalCartUnits }})
                </button>
            </div>

            <!-- Two-Column POS Body -->
            <form class="flex-1 min-h-0 flex flex-col lg:grid lg:grid-cols-12 overflow-hidden" @submit.prevent="submitOrder">
                <!-- Left Panel: Order Header + Filter Pills + Plant Catalog Grid -->
                <div
                    :class="[
                        'lg:col-span-7 flex-1 flex-col min-h-0 border-b lg:border-b-0 lg:border-r border-primary/15 bg-slate-50/80 dark:bg-base-200/40',
                        mobileTab === 'catalog' ? 'flex' : 'hidden lg:flex',
                    ]"
                >
                    <!-- Top Controls Strip -->
                    <div class="p-2.5 sm:p-4 border-b border-primary/15 bg-white dark:bg-base-100 space-y-2 sm:space-y-3 shrink-0">
                        <!-- Mobile Collapsible Customer & Order Details Bar -->
                        <button
                            type="button"
                            :class="[
                                'lg:hidden w-full flex items-center justify-between gap-2 px-2.5 py-1.5 rounded-lg border text-left text-xs transition-colors',
                                form.customer_id
                                    ? 'border-primary/25 bg-base-200/50 text-base-content'
                                    : 'border-warning/50 bg-warning/10 text-base-content',
                            ]"
                            @click="showMobileDetails = !showMobileDetails"
                        >
                            <span class="flex items-center gap-1.5 min-w-0 truncate">
                                <User class="w-3.5 h-3.5 text-primary shrink-0" />
                                <span v-if="form.customer_id" class="font-semibold truncate">
                                    {{ selectedCustomerSummary }}
                                </span>
                                <span v-else class="font-semibold text-warning truncate">
                                    Select customer &amp; details
                                </span>
                                <span class="text-[11px] text-base-content/65 shrink-0">
                                    · {{ statusLabels[form.status] ?? form.status }} · {{ form.price_type }}
                                </span>
                            </span>
                            <span class="inline-flex items-center gap-1 text-[11px] font-semibold text-primary shrink-0">
                                {{ showMobileDetails ? 'Hide' : 'Edit' }}
                                <ChevronDown :class="['w-3.5 h-3.5 transition-transform', showMobileDetails ? 'rotate-180' : '']" />
                            </span>
                        </button>

                        <div :class="showMobileDetails ? 'grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2' : 'hidden lg:grid lg:grid-cols-4 gap-2.5'">
                            <!-- Searchable Customer Picker -->
                            <div class="relative sm:col-span-2">
                                <label class="block text-[11px] font-semibold uppercase tracking-wider text-base-content/70 mb-1">
                                    Customer
                                </label>
                                <div class="relative flex items-center">
                                    <input
                                        v-model="customerSearch"
                                        type="text"
                                        placeholder="Search customer name or phone..."
                                        class="input input-sm w-full bg-white dark:bg-base-100 border-primary/30 pr-12"
                                        autocomplete="off"
                                        @focus="showCustomerDropdown = true"
                                        @blur="showCustomerDropdown = false"
                                        @input="onCustomerInput"
                                    />
                                    <div class="absolute right-2 flex items-center gap-1">
                                        <Check v-if="form.customer_id" class="w-3.5 h-3.5 text-success" />
                                        <button
                                            v-if="customerSearch"
                                            type="button"
                                            class="btn btn-ghost btn-xs btn-circle h-5 w-5 min-h-0"
                                            title="Clear customer"
                                            @mousedown.prevent="clearCustomer"
                                        >
                                            <X class="w-3 h-3" />
                                        </button>
                                    </div>
                                </div>
                                <div
                                    v-if="showCustomerDropdown"
                                    class="absolute z-30 mt-1 w-full max-h-52 overflow-y-auto rounded-box border border-primary/25 bg-white dark:bg-base-100 shadow-xl divide-y divide-base-200"
                                >
                                    <div v-if="filteredCustomers.length === 0" class="px-3 py-2 text-xs text-base-content/60">
                                        No matching customers.
                                    </div>
                                    <button
                                        v-for="c in filteredCustomers"
                                        :key="c.id"
                                        type="button"
                                        class="w-full text-left px-3 py-2 text-xs hover:bg-primary/10 flex items-center justify-between gap-2 cursor-pointer"
                                        @mousedown.prevent="selectCustomer(c)"
                                    >
                                        <span class="font-semibold text-base-content truncate">
                                            {{ c.name }}
                                            <span v-if="c.real_name" class="font-normal text-[11px] text-base-content/60 ml-1">({{ c.real_name }})</span>
                                        </span>
                                        <span v-if="c.contact_no" class="text-[11px] text-base-content/60">{{ c.contact_no }}</span>
                                    </button>
                                </div>
                            </div>

                            <!-- Status -->
                            <div>
                                <label class="block text-[11px] font-semibold uppercase tracking-wider text-base-content/70 mb-1">
                                    Status
                                </label>
                                <StatusSelect
                                    v-model="form.status"
                                    :options="statusLabels"
                                    :bubble-classes="ORDER_STATUS_BUBBLE_CLASS"
                                    :dot-classes="ORDER_STATUS_DOT_CLASS"
                                    variant="field"
                                    size="sm"
                                    aria-label="Order status"
                                    @select="onStatusChange"
                                />
                            </div>

                            <!-- Pricing Tier -->
                            <div>
                                <label class="block text-[11px] font-semibold uppercase tracking-wider text-base-content/70 mb-1">
                                    Pricing Tier
                                </label>
                                <select v-model="form.price_type" class="select select-sm w-full bg-white dark:bg-base-100 border-primary/30" @change="onPriceTypeChange">
                                    <option value="retail">Retail</option>
                                    <option value="pickup">Pickup / Reseller</option>
                                    <option value="discounted">Discounted</option>
                                </select>
                            </div>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-12 gap-2.5 items-end">
                            <!-- Search Product -->
                            <div :class="showMobileDetails ? 'sm:col-span-7' : 'col-span-12 lg:col-span-7'">
                                <label class="hidden lg:block text-[11px] font-semibold uppercase tracking-wider text-base-content/70 mb-1">
                                    Search Product ({{ filteredPlants.length }} / {{ plants.length }})
                                </label>
                                <label class="input input-sm bg-white dark:bg-base-100 border-primary/30 flex items-center gap-2 w-full">
                                    <Search class="w-3.5 h-3.5 text-base-content/50" />
                                    <input
                                        v-model="productSearch"
                                        type="search"
                                        :placeholder="`Search plants (${filteredPlants.length}/${plants.length})...`"
                                        class="grow"
                                    />
                                </label>
                            </div>

                            <!-- Date + N/A toggle -->
                            <div :class="showMobileDetails ? 'block sm:col-span-5' : 'hidden lg:block lg:col-span-5'">
                                <div class="flex items-center justify-between mb-1">
                                    <label class="text-[11px] font-semibold uppercase tracking-wider text-base-content/70">
                                        Order Date
                                    </label>
                                    <label class="inline-flex items-center gap-1 text-[11px] text-base-content/70 cursor-pointer">
                                        <input
                                            v-model="dateNa"
                                            type="checkbox"
                                            class="checkbox checkbox-xs checkbox-primary"
                                            @change="onDateNaToggle"
                                        />
                                        <span>N/A</span>
                                    </label>
                                </div>
                                <Input
                                    v-model="form.ordered_at"
                                    type="date"
                                    :disabled="dateNa"
                                    class="input-sm"
                                />
                            </div>
                        </div>
                    </div>

                    <!-- Clickable Plant Catalog Grid -->
                    <div class="flex-1 min-h-56 lg:min-h-0 overflow-y-auto p-2.5 sm:p-3.5">
                        <div v-if="filteredPlants.length === 0" class="py-12 text-center text-sm text-base-content/60">
                            No plants match "{{ productSearch }}".
                        </div>
                        <div v-else class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-1.5 sm:gap-3">
                            <button
                                v-for="p in filteredPlants"
                                :key="p.id"
                                type="button"
                                :class="[
                                    'text-left rounded-box border px-2.5 py-2 sm:p-3.5 transition-all cursor-pointer flex flex-col justify-between gap-1 sm:gap-2.5 bg-white dark:bg-base-100 shadow-2xs hover:border-primary hover:shadow-md',
                                    cartByPlantId.has(p.id)
                                        ? 'border-primary ring-2 ring-primary/30 bg-emerald-50/60 dark:bg-primary/10'
                                        : 'border-slate-200 dark:border-primary/20',
                                ]"
                                @click="addPlantToCart(p)"
                            >
                                <!-- Mobile Compact Horizontal Card -->
                                <div class="flex sm:hidden items-center justify-between gap-2 w-full">
                                    <div class="min-w-0 flex-1">
                                        <div class="flex flex-wrap items-center gap-1">
                                            <span class="text-xs font-bold text-base-content truncate leading-tight">
                                                {{ p.name }}
                                            </span>
                                            <span v-if="p.size" :class="plantSizeBadgeClass(p.size)">{{ p.size }}</span>
                                        </div>
                                        <div class="flex items-center gap-1.5 text-[11px] text-base-content/65 mt-0.5 truncate">
                                            <span class="truncate">{{ p.classification }}</span>
                                            <span>·</span>
                                            <span
                                                :class="[
                                                    'font-semibold shrink-0',
                                                    p.stock_quantity === 0
                                                        ? 'text-error'
                                                        : p.stock_quantity <= 5
                                                          ? 'text-warning'
                                                          : 'text-success',
                                                ]"
                                            >
                                                {{ p.stock_quantity }} left
                                            </span>
                                        </div>
                                    </div>
                                    <div class="flex items-center gap-1.5 shrink-0">
                                        <span class="text-xs font-extrabold text-primary tabular-nums">
                                            {{ formatCurrency(resolvePlantPrice(p.id, form.price_type)) }}
                                        </span>
                                        <span
                                            v-if="cartByPlantId.has(p.id)"
                                            class="badge badge-primary badge-xs font-bold"
                                        >
                                            ×{{ cartByPlantId.get(p.id).quantity }}
                                        </span>
                                    </div>
                                </div>

                                <!-- Desktop Rich Card -->
                                <div class="hidden sm:flex sm:flex-col sm:justify-between sm:gap-2.5 sm:w-full">
                                    <div class="flex items-start justify-between gap-2">
                                        <div class="min-w-0">
                                            <div class="text-sm font-bold text-base-content leading-snug line-clamp-2">
                                                {{ p.name }}
                                            </div>
                                            <div class="flex flex-wrap items-center gap-1.5 text-xs text-base-content/65 mt-0.5">
                                                <span class="truncate">{{ p.classification }}</span>
                                                <span v-if="p.size" :class="plantSizeBadgeClass(p.size)">{{ p.size }}</span>
                                            </div>
                                        </div>
                                        <span
                                            v-if="cartByPlantId.has(p.id)"
                                            class="badge badge-primary badge-sm font-bold shrink-0"
                                        >
                                            ×{{ cartByPlantId.get(p.id).quantity }}
                                        </span>
                                    </div>
                                    <div class="flex items-center justify-between gap-2 pt-2 border-t border-slate-100 dark:border-base-200">
                                        <span class="text-base font-extrabold text-primary">
                                            {{ formatCurrency(resolvePlantPrice(p.id, form.price_type)) }}
                                        </span>
                                        <span
                                            :class="[
                                                'text-xs font-semibold px-2 py-0.5 rounded-full',
                                                p.stock_quantity === 0
                                                    ? 'bg-error/15 text-error'
                                                    : p.stock_quantity <= 5
                                                      ? 'bg-amber-500/20 text-amber-900 dark:text-warning'
                                                      : 'bg-emerald-500/15 text-emerald-800 dark:text-success',
                                            ]"
                                        >
                                            {{ p.stock_quantity }} left
                                        </span>
                                    </div>
                                </div>
                            </button>
                        </div>
                    </div>

                    <!-- Mobile Sticky Review Cart Footer -->
                    <div class="lg:hidden px-4 py-2.5 bg-primary text-primary-content dark:bg-neutral dark:text-neutral-content dark:border-t dark:border-primary/25 flex items-center justify-between gap-3 shrink-0">
                        <div class="min-w-0 text-xs">
                            <div class="font-bold">{{ formatCurrency(livePreview.net) }}</div>
                            <div class="opacity-85">{{ totalCartUnits }} plant(s) · {{ form.items.length }} line(s)</div>
                        </div>
                        <button
                            type="button"
                            class="btn btn-sm bg-primary-content text-primary dark:bg-primary dark:text-primary-content border-none font-bold"
                            @click="mobileTab = 'cart'"
                        >
                            Review Cart ({{ totalCartUnits }})
                        </button>
                    </div>
                </div>

                <!-- Right Panel: Live Cart + Grand Total + Item Inspector + Submit -->
                <div
                    :class="[
                        'lg:col-span-5 flex-1 flex-col min-h-0 bg-white dark:bg-base-100',
                        mobileTab === 'cart' ? 'flex' : 'hidden lg:flex',
                    ]"
                >
                    <!-- Grand Total Summary Banner -->
                    <div class="px-4 py-3 bg-primary text-primary-content dark:bg-neutral dark:text-neutral-content dark:border-b dark:border-primary/25 shrink-0">
                        <div class="flex items-baseline justify-between gap-2">
                            <span class="text-[11px] font-semibold uppercase tracking-wider opacity-85">Grand Total</span>
                            <span class="text-xl font-bold">{{ formatCurrency(livePreview.net) }}</span>
                        </div>
                        <div class="mt-1 flex flex-wrap items-center justify-between gap-2 text-[11px] opacity-85">
                            <span>Est. Profit: <strong>{{ formatCurrency(livePreview.profit) }}</strong></span>
                            <span>
                                Cost {{ formatCurrency(livePreview.cost) }}
                                <template v-if="livePreview.commission > 0"> · Comm {{ formatCurrency(livePreview.commission) }}</template>
                                <template v-else-if="form.status !== 'delivered' && form.status !== 'cancelled' && livePreview.projectedCommission > 0">
                                    · Est. comm on delivery {{ formatCurrency(livePreview.projectedCommission) }}
                                </template>
                                <template v-if="livePreview.shippingFee > 0"> · Ship +{{ formatCurrency(livePreview.shippingFee) }}</template>
                                <template v-if="livePreview.bulkDiscount > 0"> · Bulk -{{ formatCurrency(livePreview.bulkDiscount) }}</template>
                            </span>
                        </div>
                    </div>

                    <button
                        v-if="!form.customer_id"
                        type="button"
                        class="lg:hidden px-3 py-2 bg-warning/15 border-b border-warning/30 text-xs font-semibold text-warning text-left flex items-center justify-between gap-2 shrink-0"
                        @click="openMobileCustomerPicker"
                    >
                        <span>Customer not selected yet — Tap to choose customer</span>
                        <User class="w-3.5 h-3.5 shrink-0" />
                    </button>

                    <!-- Order Discount / Shipping / Personnel / Commission Strip -->
                    <div class="px-4 py-2.5 border-b border-primary/15 bg-slate-50 dark:bg-base-200/50 space-y-2 shrink-0">
                        <div class="grid grid-cols-2 gap-2">
                            <div>
                                <label class="block text-[10px] font-semibold uppercase text-base-content/70 mb-0.5">
                                    Order Disc (₱)
                                </label>
                                <Input v-model.number="form.order_discount" type="number" step="0.01" min="0" class="input-xs bg-white dark:bg-base-100" />
                            </div>
                            <div>
                                <label class="block text-[10px] font-semibold uppercase text-base-content/70 mb-0.5">
                                    Shipping Fee (₱)
                                </label>
                                <Input v-model.number="form.shipping_fee" type="number" step="0.01" min="0" placeholder="0.00" class="input-xs bg-white dark:bg-base-100" />
                            </div>
                        </div>

                        <div class="grid grid-cols-3 gap-2">
                            <div class="col-span-2">
                                <label class="block text-[10px] font-semibold uppercase text-base-content/70 mb-0.5">
                                    {{ showSecondaryPersonnel ? 'Staff 1 (Selling)' : 'Sales Handler' }} <span class="text-error">*</span>
                                </label>
                                <select
                                    v-model="form.personnel_id"
                                    required
                                    :class="[
                                        'select select-xs w-full bg-white dark:bg-base-100',
                                        form.personnel_id ? 'border-primary/30' : 'border-warning/80',
                                    ]"
                                    @change="onPersonnelChange"
                                >
                                    <option value="">Select staff...</option>
                                    <option
                                        v-for="person in selectablePersonnel"
                                        :key="person.id"
                                        :value="person.id"
                                        :disabled="Boolean(form.secondary_personnel_id) && Number(form.secondary_personnel_id) === Number(person.id)"
                                    >
                                        {{ person.name }} ({{ PERSONNEL_ROLE_LABELS[person.role] ?? 'Staff' }})
                                    </option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-[10px] font-semibold uppercase text-base-content/70 mb-0.5">
                                    {{ showSecondaryPersonnel ? 'Rate 1' : 'Comm Rate' }}
                                </label>
                                <input
                                    v-model="form.commission_rate"
                                    type="number"
                                    inputmode="decimal"
                                    step="0.01"
                                    min="0"
                                    max="1"
                                    placeholder="0.1"
                                    class="input input-xs w-full bg-white dark:bg-base-100 border-primary/30 focus:border-primary focus:outline-none"
                                    @blur="form.commission_rate = parseCommissionRate(form.commission_rate, DEFAULT_COMMISSION_RATE)"
                                />
                            </div>
                        </div>

                        <div
                            v-if="showSecondaryPersonnel"
                            class="grid grid-cols-3 gap-2 pt-2 border-t border-primary/15"
                        >
                            <div class="col-span-2">
                                <label class="block text-[10px] font-semibold uppercase text-primary mb-0.5">
                                    Staff 2 · Pick-up / Tending (optional)
                                </label>
                                <select
                                    v-model="form.secondary_personnel_id"
                                    class="select select-xs w-full bg-white dark:bg-base-100 border-primary/35"
                                    @change="onSecondaryPersonnelChange"
                                >
                                    <option value="">None (1 staff only)</option>
                                    <option
                                        v-for="person in selectablePersonnel"
                                        :key="person.id"
                                        :value="person.id"
                                        :disabled="Boolean(form.personnel_id) && Number(form.personnel_id) === Number(person.id)"
                                    >
                                        {{ person.name }} ({{ PERSONNEL_ROLE_LABELS[person.role] ?? 'Staff' }})
                                    </option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-[10px] font-semibold uppercase text-primary mb-0.5">
                                    Rate 2
                                </label>
                                <input
                                    v-model="form.secondary_commission_rate"
                                    type="number"
                                    inputmode="decimal"
                                    step="0.01"
                                    min="0"
                                    max="1"
                                    placeholder="0"
                                    :disabled="!form.secondary_personnel_id"
                                    class="input input-xs w-full bg-white dark:bg-base-100 border-primary/30 focus:border-primary focus:outline-none"
                                    @blur="form.secondary_commission_rate = parseCommissionRate(form.secondary_commission_rate, 0)"
                                />
                            </div>
                        </div>
                    </div>

                    <!-- Live Cart Rows -->
                    <div class="flex-1 min-h-40 lg:min-h-0 overflow-y-auto px-4 py-2 divide-y divide-base-200">
                        <div v-if="form.items.length === 0" class="py-10 text-center text-xs text-base-content/60">
                            {{
                                form.status === 'will_pickup'
                                    ? 'No plants selected yet. You can save this Will Pickup now and add plants when the customer arrives.'
                                    : form.status === 'will_order'
                                      ? 'No plants selected yet. You can save this Will Order now and add plants once the customer confirms their items.'
                                      : 'No items selected yet. Click any plant on the left to add it to this order.'
                            }}
                        </div>
                        <div
                            v-for="item in form.items"
                            :key="item.row_key"
                            :class="[
                                'py-2 px-2 -mx-2 rounded-lg flex items-center justify-between gap-2 cursor-pointer transition-colors text-xs',
                                selectedRowKey === item.row_key ? 'bg-primary/10' : 'hover:bg-base-200/70',
                            ]"
                            @click="selectedRowKey = item.row_key"
                        >
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span class="font-semibold text-base-content truncate">{{ item.plant_name }}</span>
                                    <span v-if="item.plant_size" :class="plantSizeBadgeClass(item.plant_size)">{{ item.plant_size }}</span>
                                    <span v-if="item.is_freebie" class="badge badge-accent badge-xs font-bold uppercase">Freebie</span>
                                </div>
                                <div class="text-[11px] text-base-content/65">
                                    <template v-if="item.is_freebie">
                                        {{ item.quantity }} × Free
                                    </template>
                                    <template v-else>
                                        {{ item.quantity }} × {{ formatCurrency(item.unit_price) }}
                                        <span v-if="item.item_discount > 0" class="text-accent font-medium">
                                            (-{{ formatCurrency(item.item_discount) }}/ea)
                                        </span>
                                    </template>
                                </div>
                            </div>
                            <div
                                :class="[
                                    'text-right font-semibold whitespace-nowrap',
                                    item.is_freebie ? 'text-accent' : 'text-primary',
                                ]"
                            >
                                {{ item.is_freebie ? 'FREE' : formatCurrency(itemLineAmount(item)) }}
                            </div>
                            <button
                                type="button"
                                :class="[
                                    'btn btn-xs btn-square shrink-0',
                                    item.is_freebie ? 'btn-accent' : 'btn-ghost text-base-content/55 hover:text-accent',
                                ]"
                                :title="item.is_freebie ? 'Mark as Paid' : 'Toggle Freebie'"
                                @click.stop="toggleItemFreebie(item)"
                            >
                                <Gift class="w-3.5 h-3.5" />
                            </button>
                            <button
                                type="button"
                                class="btn btn-ghost btn-xs btn-square text-error shrink-0"
                                title="Remove item"
                                @click.stop="removeCartItem(item.row_key)"
                            >
                                <Trash2 class="w-3.5 h-3.5" />
                            </button>
                        </div>
                    </div>

                    <!-- Selected Item Inspector & Submit Footer -->
                    <div class="p-4 border-t border-primary/15 bg-slate-50 dark:bg-base-200/60 space-y-3 shrink-0">
                        <div v-if="selectedItem" class="rounded-box border border-primary/20 bg-white dark:bg-base-100 p-3 space-y-2.5">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="text-xs font-semibold text-primary truncate flex items-center gap-1.5 min-w-0">
                                    <span class="truncate">Selected: {{ selectedItem.plant_name }}</span>
                                    <span v-if="selectedItem.plant_size" :class="plantSizeBadgeClass(selectedItem.plant_size)">{{ selectedItem.plant_size }}</span>
                                    <span v-if="selectedItem.is_freebie" class="badge badge-accent badge-xs font-bold uppercase">Freebie</span>
                                </span>
                                <span class="text-[11px] text-base-content/60 shrink-0">
                                    Line: {{ selectedItem.is_freebie ? 'FREE' : formatCurrency(itemLineAmount(selectedItem)) }}
                                </span>
                            </div>

                            <div class="flex flex-wrap items-center gap-1.5">
                                <button
                                    type="button"
                                    :class="[
                                        'btn btn-xs gap-1',
                                        selectedItem.is_freebie ? 'btn-accent' : 'btn-outline btn-accent',
                                    ]"
                                    @click="toggleItemFreebie(selectedItem)"
                                >
                                    <Gift class="w-3 h-3" />
                                    {{ selectedItem.is_freebie ? 'Freebie: ON' : 'Mark as Freebie' }}
                                </button>
                                <button
                                    v-if="!selectedItem.is_freebie"
                                    type="button"
                                    class="btn btn-xs btn-outline btn-accent"
                                    @click="addFreebieLineForPlant(selectedItem.plant_id)"
                                >
                                    +1 Freebie
                                </button>
                            </div>

                            <div class="grid grid-cols-3 gap-2">
                                <div>
                                    <label class="block text-[10px] font-semibold uppercase text-base-content/70 mb-1">
                                        Qty
                                    </label>
                                    <div class="join w-full">
                                        <button
                                            type="button"
                                            class="btn btn-xs join-item btn-outline border-primary/30"
                                            aria-label="Decrease quantity"
                                            @click="decrementSelectedQty"
                                        >
                                            <Minus class="w-3 h-3" />
                                        </button>
                                        <input
                                            v-model.number="selectedItem.quantity"
                                            type="number"
                                            min="1"
                                            class="input input-xs join-item w-full text-center border-primary/30 px-1"
                                        />
                                        <button
                                            type="button"
                                            class="btn btn-xs join-item btn-outline border-primary/30"
                                            aria-label="Increase quantity"
                                            @click="incrementSelectedQty"
                                        >
                                            <Plus class="w-3 h-3" />
                                        </button>
                                    </div>
                                </div>

                                <div>
                                    <label class="block text-[10px] font-semibold uppercase text-base-content/70 mb-1">
                                        Unit Price (₱)
                                    </label>
                                    <Input v-model.number="selectedItem.unit_price" type="number" step="0.01" min="0" :disabled="selectedItem.is_freebie" class="input-xs" />
                                </div>

                                <div>
                                    <label class="block text-[10px] font-semibold uppercase text-base-content/70 mb-1">
                                        Bulk Disc/ea
                                    </label>
                                    <Input v-model.number="selectedItem.item_discount" type="number" step="0.01" min="0" :disabled="selectedItem.is_freebie" class="input-xs" />
                                </div>
                            </div>
                        </div>

                        <div
                            v-if="Object.keys(form.errors).length > 0"
                            class="rounded-box bg-error/10 border border-error/30 px-3 py-2 text-xs text-error"
                        >
                            {{ Object.values(form.errors)[0] }}
                        </div>

                        <div
                            v-if="!form.personnel_id"
                            class="rounded-box bg-warning/15 border border-warning/40 px-3 py-1.5 text-[11px] font-medium text-base-content"
                        >
                            Please select a sales handler before saving this order.
                        </div>

                        <div class="flex items-center justify-between gap-2">
                            <span class="text-[11px] text-base-content/65">
                                {{ form.items.length }} line(s) ·
                                {{ form.items.reduce((acc, i) => acc + Number(i.quantity || 0), 0) }} plant(s)
                            </span>
                            <div class="flex items-center gap-2">
                                <Button variant="outline" size="sm" @click="emit('close')">Cancel</Button>
                                <Button
                                    type="submit"
                                    size="sm"
                                    :disabled="form.processing || (!canSaveWithoutItems && form.items.length === 0) || !form.customer_id || !form.personnel_id"
                                >
                                    {{
                                        form.processing
                                            ? 'Saving...'
                                            : editingOrder
                                              ? 'Save Order'
                                              : canSaveWithoutItems && form.items.length === 0
                                                ? (form.status === 'will_pickup' ? 'Save Pick-up' : 'Save Will Order')
                                                : 'Create Order'
                                    }}
                                </Button>
                            </div>
                        </div>
                    </div>
                </div>
            </form>
        </div>
        <div class="modal-backdrop bg-black/45" @click="emit('close')" />
    </div>
</template>
