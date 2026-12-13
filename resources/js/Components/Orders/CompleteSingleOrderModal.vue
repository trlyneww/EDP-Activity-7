<script setup>
import { computed, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import { PERSONNEL_ROLE_LABELS } from '@/lib/statusStyles';
import { AlertTriangle, Calendar, ChevronDown, MapPin, Package, Store, Truck, UserCheck, Users, X } from 'lucide-vue-next';

const props = defineProps({
    order: { type: Object, default: null },
    areas: { type: Array, default: () => [] },
    personnel: { type: Array, default: () => [] },
    suppliers: { type: Array, default: () => [] },
});

const emit = defineEmits(['close', 'edit-order']);

const mode = ref('delivery'); // 'delivery' | 'pickup'
const deliveryDate = ref(new Date().toISOString().slice(0, 10));
const area = ref('Other');
const customArea = ref('');
const personnelId = ref('');
const driverFee = ref('');
const otherExpenses = ref('');
const notes = ref('');
const pickupPrimaryId = ref('');
const pickupPrimaryRatePct = ref(10);
const pickupSecondaryId = ref('');
const pickupSecondaryRatePct = ref(0);
const showSourcing = ref(false);
const sourcingDraft = ref({});
const submitting = ref(false);
const errorMessage = ref('');

const driverPersonnel = computed(() => props.personnel.filter((p) => p.role === 'driver'));
const otherPersonnel = computed(() => props.personnel.filter((p) => p.role !== 'driver'));

const resolvePersonCommissionPct = (personId) => {
    if (!personId) return 0;
    const person = props.personnel.find((p) => Number(p.id) === Number(personId));
    if (!person) return 0;
    return Number((Number(person.default_commission_rate ?? 0) * 100).toFixed(2));
};

const onPickupPrimaryChange = () => {
    if (pickupPrimaryId.value && pickupPrimaryId.value === pickupSecondaryId.value) {
        pickupSecondaryId.value = '';
        pickupSecondaryRatePct.value = 0;
    }
    pickupPrimaryRatePct.value = pickupPrimaryId.value ? resolvePersonCommissionPct(pickupPrimaryId.value) : 0;
};

const onPickupSecondaryChange = () => {
    pickupSecondaryRatePct.value = pickupSecondaryId.value ? resolvePersonCommissionPct(pickupSecondaryId.value) : 0;
};

const pickupCommissionPreview = computed(() => {
    if (!props.order) return { orderProfit: 0, primaryComm: 0, secondaryComm: 0, totalComm: 0 };
    const orderProfit = Math.max(0, Number(props.order.net_total || 0) - Number(props.order.total_cost || 0));
    const pRate = Math.max(0, Math.min(100, Number(pickupPrimaryRatePct.value || 0))) / 100;
    const sRate = Math.max(0, Math.min(100, Number(pickupSecondaryRatePct.value || 0))) / 100;
    const primaryComm = pickupPrimaryId.value ? Number((orderProfit * pRate).toFixed(2)) : 0;
    const secondaryComm = pickupSecondaryId.value ? Number((orderProfit * sRate).toFixed(2)) : 0;
    return {
        orderProfit,
        primaryComm,
        secondaryComm,
        totalComm: Number((primaryComm + secondaryComm).toFixed(2)),
    };
});

const resolvePersonTripFee = (personId) => {
    if (!personId) return 0;
    const person = props.personnel.find((p) => Number(p.id) === Number(personId));
    if (!person) return 0;
    const fee = Number(person.default_trip_fee || 0);
    if (fee > 0) return fee;
    return person.role === 'driver' ? 1000 : 0;
};

const selectedDefaultFee = computed(() => resolvePersonTripFee(personnelId.value));

const pendingItems = computed(() => {
    if (!props.order?.items) return [];
    return props.order.items
        .map((item) => ({
            ...item,
            needed_qty: Number(item.remaining_quantity ?? item.quantity ?? 0),
        }))
        .filter((item) => item.needed_qty > 0);
});

const hasShortage = computed(() =>
    pendingItems.value.some((item) => Number(item.stock_quantity ?? 0) < item.needed_qty),
);

const availableAreas = computed(() => {
    const base = new Set(props.areas ?? []);
    if (props.order?.resolved_area) base.add(props.order.resolved_area);
    if (props.order?.delivery?.area) base.add(props.order.delivery.area);
    if (base.size === 0) base.add('Other');
    return Array.from(base);
});

watch(
    () => props.order,
    (ord) => {
        errorMessage.value = '';
        if (!ord) return;
        const today = new Date().toISOString().slice(0, 10);
        mode.value = ord.status === 'will_pickup' || ord.price_type === 'pickup' ? 'pickup' : 'delivery';
        deliveryDate.value = ord.delivery?.delivery_date || today;
        const initialArea = ord.delivery?.area || ord.resolved_area || 'Other';
        area.value = availableAreas.value.includes(initialArea) ? initialArea : 'Other';
        customArea.value = availableAreas.value.includes(initialArea) ? '' : initialArea;
        personnelId.value = ord.delivery?.personnel_id ? String(ord.delivery.personnel_id) : '';
        driverFee.value = Number(ord.delivery?.driver_fee || 0) > 0 ? String(ord.delivery.driver_fee) : '';
        otherExpenses.value = Number(ord.delivery?.other_expenses || 0) > 0 ? String(ord.delivery.other_expenses) : '';
        notes.value = ord.delivery?.notes || '';
        pickupPrimaryId.value = ord.personnel_id ? String(ord.personnel_id) : '';
        pickupPrimaryRatePct.value = ord.personnel_id
            ? Number((Number(ord.commission_rate ?? 0.1) * 100).toFixed(2))
            : 0;
        pickupSecondaryId.value = ord.secondary_personnel_id ? String(ord.secondary_personnel_id) : '';
        pickupSecondaryRatePct.value = ord.secondary_personnel_id
            ? Number((Number(ord.secondary_commission_rate ?? 0) * 100).toFixed(2))
            : 0;

        const draft = {};
        let shortageFound = false;
        for (const item of ord.items ?? []) {
            const needed = Number(item.remaining_quantity ?? item.quantity ?? 0);
            const stock = Number(item.stock_quantity ?? 0);
            if (needed > stock) shortageFound = true;
            draft[item.plant_id] = {
                supplier_id: '',
                quantity: Math.max(0, needed - stock),
                unit_cost: '',
            };
        }
        sourcingDraft.value = draft;
        showSourcing.value = shortageFound;
    },
    { immediate: true },
);

const onSourcingSupplierChange = (plantId) => {
    const row = sourcingDraft.value[plantId];
    if (!row) return;
    if (!row.supplier_id) {
        row.unit_cost = '';
        return;
    }
    const supplier = props.suppliers.find((s) => Number(s.id) === Number(row.supplier_id));
    const priced = supplier?.prices?.[String(plantId)];
    if (priced !== undefined && priced !== null) {
        row.unit_cost = String(priced);
    }
};

const formatCurrency = (value) =>
    new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value || 0));

const submit = () => {
    if (!props.order || props.order.items.length === 0) return;

    submitting.value = true;
    errorMessage.value = '';

    const isDeliveryMode = mode.value === 'delivery';
    const effectiveArea = customArea.value.trim() || area.value || 'Other';

    const sourcing = [];
    if (isDeliveryMode) {
        for (const item of pendingItems.value) {
            const row = sourcingDraft.value[item.plant_id];
            if (row && row.supplier_id && Number(row.quantity) > 0) {
                sourcing.push({
                    plant_id: Number(item.plant_id),
                    supplier_id: Number(row.supplier_id),
                    quantity: Math.min(item.needed_qty, Number(row.quantity)),
                    unit_cost: Number(row.unit_cost || 0),
                });
            }
        }
    }

    const payload = {
        status: 'delivered',
        record_delivery: isDeliveryMode,
        delivery_date: deliveryDate.value || new Date().toISOString().slice(0, 10),
        ...(isDeliveryMode
            ? {
                  area: effectiveArea,
                  personnel_id: personnelId.value ? Number(personnelId.value) : null,
                  driver_fee: driverFee.value !== '' ? Number(driverFee.value) : 0,
                  other_expenses: otherExpenses.value !== '' ? Number(otherExpenses.value) : 0,
                  notes: notes.value.trim() || null,
                  sourcing,
              }
            : {
                  primary_personnel_id: pickupPrimaryId.value ? Number(pickupPrimaryId.value) : null,
                  primary_commission_rate: pickupPrimaryId.value
                      ? Number((Math.max(0, Math.min(100, Number(pickupPrimaryRatePct.value || 0))) / 100).toFixed(4))
                      : 0,
                  secondary_personnel_id: pickupSecondaryId.value ? Number(pickupSecondaryId.value) : null,
                  secondary_commission_rate: pickupSecondaryId.value
                      ? Number((Math.max(0, Math.min(100, Number(pickupSecondaryRatePct.value || 0))) / 100).toFixed(4))
                      : 0,
              }),
    };

    router.patch(`/orders/${props.order.id}/status`, payload, {
        preserveScroll: true,
        onSuccess: () => emit('close'),
        onError: (errors) => {
            errorMessage.value =
                Object.values(errors ?? {}).flat().find(Boolean) ||
                'Could not mark this order delivered. Please check the fields.';
        },
        onFinish: () => {
            submitting.value = false;
        },
    });
};
</script>

<template>
    <div v-if="order" class="modal modal-open modal-bottom sm:modal-middle">
        <div class="modal-box max-w-lg max-h-[92dvh] overflow-y-auto bg-base-100 text-base-content border border-primary/25 space-y-4">
            <div class="flex items-start justify-between gap-2">
                <div class="min-w-0">
                    <h3 class="font-display text-base uppercase text-primary">
                        Mark Delivered · Order #{{ order.id }}
                    </h3>
                    <div class="text-xs text-base-content/80 font-semibold truncate">
                        {{ order.customer_name }} · {{ formatCurrency(order.net_total) }}
                    </div>
                    <div v-if="order.customer_address && order.customer_address.toUpperCase() !== 'N/A'" class="flex items-center gap-1 text-[11px] text-base-content/65 mt-0.5">
                        <MapPin class="w-3 h-3 text-primary shrink-0" />
                        <span class="truncate">{{ order.customer_address }}</span>
                    </div>
                </div>
                <button type="button" class="btn btn-ghost btn-xs btn-square shrink-0" @click="emit('close')">
                    <X class="w-4 h-4" />
                </button>
            </div>

            <div v-if="errorMessage" role="alert" class="alert alert-error py-2 text-xs">
                <AlertTriangle class="w-4 h-4 shrink-0" />
                <span>{{ errorMessage }}</span>
            </div>

            <!-- Zero-item pick-up guard -->
            <div v-if="order.items.length === 0" class="rounded-box border border-warning/40 bg-warning/10 p-3.5 space-y-2.5 text-xs">
                <div class="flex items-start gap-2 text-base-content">
                    <AlertTriangle class="w-4 h-4 text-warning shrink-0 mt-0.5" />
                    <div>
                        <div class="font-semibold">This order has no plants listed yet.</div>
                        <p class="text-base-content/75 mt-0.5">
                            Add the plants first so inventory and sales totals are recorded accurately.
                        </p>
                    </div>
                </div>
                <div class="flex justify-end gap-2">
                    <Button variant="outline" size="xs" @click="emit('close')">Cancel</Button>
                    <Button size="xs" @click="emit('edit-order', order)">Edit Order &amp; Add Plants</Button>
                </div>
            </div>

            <template v-else>
                <!-- Fulfilment Type Switch -->
                <div class="grid grid-cols-2 gap-1.5 p-1 rounded-box bg-base-200/80 border border-base-300">
                    <button
                        type="button"
                        :class="[
                            'btn btn-xs sm:btn-sm gap-1.5',
                            mode === 'delivery' ? 'btn-primary' : 'btn-ghost text-base-content/75',
                        ]"
                        @click="mode = 'delivery'"
                    >
                        <Truck class="w-3.5 h-3.5" />
                        Delivery Trip
                    </button>
                    <button
                        type="button"
                        :class="[
                            'btn btn-xs sm:btn-sm gap-1.5',
                            mode === 'pickup' ? 'btn-primary' : 'btn-ghost text-base-content/75',
                        ]"
                        @click="mode = 'pickup'"
                    >
                        <UserCheck class="w-3.5 h-3.5" />
                        Nursery Pick-up
                    </button>
                </div>

                <div v-if="order.delivery && order.delivery.status === 'scheduled' && mode === 'delivery'" class="rounded-lg bg-info/10 border border-info/30 px-3 py-2 text-xs text-base-content/85">
                    Linked to scheduled Trip #{{ order.delivery.id }} ({{ order.delivery.delivery_date }}). Completing here will log its final delivery details.
                </div>

                <!-- Delivery / Pick-up Date -->
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold flex items-center gap-1">
                            <Calendar class="w-3.5 h-3.5 text-primary" />
                            {{ mode === 'delivery' ? 'Delivery Date' : 'Pick-up Date' }}
                        </legend>
                        <input
                            v-model="deliveryDate"
                            type="date"
                            required
                            class="input input-sm w-full bg-base-100 border-primary/30"
                        />
                    </fieldset>

                    <fieldset v-if="mode === 'delivery'" class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Area / Province</legend>
                        <select v-model="area" class="select select-sm w-full bg-base-100 border-primary/30">
                            <option v-for="a in availableAreas" :key="a" :value="a">{{ a }}</option>
                        </select>
                    </fieldset>
                </div>

                <template v-if="mode === 'delivery'">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Route / Town Label (optional)</legend>
                            <input
                                v-model="customArea"
                                type="text"
                                placeholder="e.g. Gubat, Sorsogon"
                                class="input input-sm w-full bg-base-100 border-primary/30"
                            />
                        </fieldset>

                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Driver / Staff (optional)</legend>
                            <select v-model="personnelId" class="select select-sm w-full bg-base-100 border-primary/30">
                                <option value="">None / Self-delivered</option>
                                <optgroup v-if="driverPersonnel.length" label="Drivers">
                                    <option v-for="d in driverPersonnel" :key="d.id" :value="String(d.id)">
                                        {{ d.name }}
                                    </option>
                                </optgroup>
                                <optgroup v-if="otherPersonnel.length" label="Other Staff">
                                    <option v-for="s in otherPersonnel" :key="s.id" :value="String(s.id)">
                                        {{ s.name }}
                                    </option>
                                </optgroup>
                            </select>
                        </fieldset>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold flex items-center justify-between gap-2 w-full">
                                <span>Driver Fee (PHP)</span>
                                <button
                                    v-if="selectedDefaultFee > 0"
                                    type="button"
                                    class="link link-primary text-[11px] font-medium"
                                    @click="driverFee = String(selectedDefaultFee)"
                                >
                                    Use {{ formatCurrency(selectedDefaultFee) }}
                                </button>
                            </legend>
                            <input
                                v-model="driverFee"
                                type="number"
                                min="0"
                                step="0.01"
                                inputmode="decimal"
                                placeholder="0.00"
                                class="input input-sm w-full bg-base-100 border-primary/30"
                            />
                        </fieldset>

                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Other Trip Expenses (PHP)</legend>
                            <input
                                v-model="otherExpenses"
                                type="number"
                                min="0"
                                step="0.01"
                                inputmode="decimal"
                                placeholder="Fuel, toll, snacks..."
                                class="input input-sm w-full bg-base-100 border-primary/30"
                            />
                        </fieldset>
                    </div>

                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Delivery Notes (optional)</legend>
                        <input
                            v-model="notes"
                            type="text"
                            maxlength="500"
                            placeholder="e.g. Delivered to customer gate / COD settled"
                            class="input input-sm w-full bg-base-100 border-primary/30"
                        />
                    </fieldset>

                    <!-- Plant Stock & Optional Supplier Sourcing -->
                    <div class="rounded-box border border-primary/20 bg-base-200/50 overflow-hidden">
                        <button
                            type="button"
                            class="w-full px-3 py-2 flex items-center justify-between gap-2 text-xs font-semibold text-base-content hover:bg-base-200/80 transition cursor-pointer"
                            @click="showSourcing = !showSourcing"
                        >
                            <span class="flex items-center gap-1.5">
                                <Store class="w-3.5 h-3.5 text-primary shrink-0" />
                                <span>Plant Stock &amp; Supplier Sourcing</span>
                                <Badge v-if="hasShortage" variant="warning">Stock Short</Badge>
                            </span>
                            <ChevronDown :class="['w-4 h-4 transition-transform', showSourcing ? 'rotate-180' : '']" />
                        </button>

                        <div v-if="showSourcing" class="px-3 pb-3 pt-1.5 border-t border-base-300 space-y-2.5">
                            <p class="text-[11px] text-base-content/70">
                                Leave supplier blank to deduct from own nursery stock, or pick a supplier if plants were sourced externally.
                            </p>

                            <div
                                v-for="item in pendingItems"
                                :key="item.plant_id"
                                class="rounded-lg border border-base-300 bg-base-100 p-2.5 space-y-2 text-xs"
                            >
                                <div class="flex items-center justify-between gap-2">
                                    <div class="flex items-center gap-1.5 font-semibold text-base-content min-w-0">
                                        <Package class="w-3.5 h-3.5 text-primary shrink-0" />
                                        <span class="truncate">{{ item.plant_name }}</span>
                                    </div>
                                    <div class="text-[11px] shrink-0">
                                        <span class="font-semibold">Need {{ item.needed_qty }}</span>
                                        <span
                                            :class="[
                                                'ml-1.5',
                                                Number(item.stock_quantity ?? 0) < item.needed_qty ? 'text-warning font-semibold' : 'text-base-content/65',
                                            ]"
                                        >
                                            (Stock: {{ item.stock_quantity ?? 0 }})
                                        </span>
                                    </div>
                                </div>

                                <div v-if="suppliers.length && sourcingDraft[item.plant_id]" class="grid grid-cols-12 gap-2">
                                    <select
                                        v-model="sourcingDraft[item.plant_id].supplier_id"
                                        class="select select-xs col-span-6 bg-base-100 border-primary/30"
                                        @change="onSourcingSupplierChange(item.plant_id)"
                                    >
                                        <option value="">Own Nursery Stock</option>
                                        <option v-for="sup in suppliers" :key="sup.id" :value="String(sup.id)">
                                            {{ sup.name }}
                                        </option>
                                    </select>
                                    <input
                                        v-model.number="sourcingDraft[item.plant_id].quantity"
                                        type="number"
                                        min="0"
                                        :max="item.needed_qty"
                                        :disabled="!sourcingDraft[item.plant_id].supplier_id"
                                        placeholder="Qty"
                                        class="input input-xs col-span-3 bg-base-100 border-primary/30 text-center"
                                    />
                                    <input
                                        v-model="sourcingDraft[item.plant_id].unit_cost"
                                        type="number"
                                        min="0"
                                        step="0.01"
                                        :disabled="!sourcingDraft[item.plant_id].supplier_id"
                                        placeholder="Cost"
                                        class="input input-xs col-span-3 bg-base-100 border-primary/30 text-right"
                                    />
                                </div>
                            </div>
                        </div>
                    </div>
                </template>

                <div v-else class="space-y-3">
                    <div class="rounded-box border border-primary/20 bg-base-200/50 p-3 space-y-2.5">
                        <div class="flex items-center gap-1.5 text-xs font-semibold text-base-content">
                            <Users class="w-3.5 h-3.5 text-primary shrink-0" />
                            <span>Pick-up Staff (up to 2 · selling &amp; tending)</span>
                        </div>

                        <div class="grid grid-cols-12 gap-2 items-end">
                            <fieldset class="fieldset col-span-8">
                                <legend class="fieldset-legend text-[11px] font-semibold">Staff 1 (Selling / Handler)</legend>
                                <select
                                    v-model="pickupPrimaryId"
                                    class="select select-xs sm:select-sm w-full bg-base-100 border-primary/30"
                                    @change="onPickupPrimaryChange"
                                >
                                    <option value="">None</option>
                                    <option
                                        v-for="s in personnel"
                                        :key="s.id"
                                        :value="String(s.id)"
                                        :disabled="Boolean(pickupSecondaryId) && Number(pickupSecondaryId) === Number(s.id)"
                                    >
                                        {{ s.name }} ({{ PERSONNEL_ROLE_LABELS[s.role] ?? 'Staff' }})
                                    </option>
                                </select>
                            </fieldset>
                            <fieldset class="fieldset col-span-4">
                                <legend class="fieldset-legend text-[11px] font-semibold">Rate (%)</legend>
                                <input
                                    v-model.number="pickupPrimaryRatePct"
                                    type="number"
                                    min="0"
                                    max="100"
                                    step="0.5"
                                    :disabled="!pickupPrimaryId"
                                    class="input input-xs sm:input-sm w-full bg-base-100 border-primary/30 text-right"
                                />
                            </fieldset>
                        </div>

                        <div class="grid grid-cols-12 gap-2 items-end">
                            <fieldset class="fieldset col-span-8">
                                <legend class="fieldset-legend text-[11px] font-semibold">Staff 2 (Tending / Assisting — optional)</legend>
                                <select
                                    v-model="pickupSecondaryId"
                                    class="select select-xs sm:select-sm w-full bg-base-100 border-primary/30"
                                    @change="onPickupSecondaryChange"
                                >
                                    <option value="">None (1 staff only)</option>
                                    <option
                                        v-for="s in personnel"
                                        :key="s.id"
                                        :value="String(s.id)"
                                        :disabled="Boolean(pickupPrimaryId) && Number(pickupPrimaryId) === Number(s.id)"
                                    >
                                        {{ s.name }} ({{ PERSONNEL_ROLE_LABELS[s.role] ?? 'Staff' }})
                                    </option>
                                </select>
                            </fieldset>
                            <fieldset class="fieldset col-span-4">
                                <legend class="fieldset-legend text-[11px] font-semibold">Rate (%)</legend>
                                <input
                                    v-model.number="pickupSecondaryRatePct"
                                    type="number"
                                    min="0"
                                    max="100"
                                    step="0.5"
                                    :disabled="!pickupSecondaryId"
                                    class="input input-xs sm:input-sm w-full bg-base-100 border-primary/30 text-right"
                                />
                            </fieldset>
                        </div>

                        <div
                            v-if="pickupPrimaryId || pickupSecondaryId"
                            class="pt-2 border-t border-base-300 flex flex-wrap items-center justify-between gap-2 text-[11px] text-base-content/75"
                        >
                            <span>Order Profit: <strong class="text-base-content">{{ formatCurrency(pickupCommissionPreview.orderProfit) }}</strong></span>
                            <span>
                                <template v-if="pickupPrimaryId">Staff 1: <strong class="text-primary">{{ formatCurrency(pickupCommissionPreview.primaryComm) }}</strong></template>
                                <template v-if="pickupPrimaryId && pickupSecondaryId"> · </template>
                                <template v-if="pickupSecondaryId">Staff 2: <strong class="text-primary">{{ formatCurrency(pickupCommissionPreview.secondaryComm) }}</strong></template>
                            </span>
                        </div>
                    </div>

                    <div class="rounded-lg bg-base-200/70 border border-base-300 px-3 py-2 text-xs text-base-content/80">
                        Nursery pick-up deducts plant stock, records the pick-up date, and updates realized sales &amp; order commission without creating a road delivery trip.
                    </div>
                </div>

                <div class="modal-action">
                    <Button variant="outline" size="sm" @click="emit('close')">Cancel</Button>
                    <Button size="sm" :disabled="submitting" @click="submit">
                        {{ submitting ? 'Saving...' : mode === 'delivery' ? 'Complete & Record Delivery' : 'Mark Picked Up / Delivered' }}
                    </Button>
                </div>
            </template>
        </div>
        <div class="modal-backdrop bg-black/45" @click="emit('close')" />
    </div>
</template>
