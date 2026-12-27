<script setup>
import { computed, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import TripExpensesEditor from '@/Components/Orders/TripExpensesEditor.vue';
import { PERSONNEL_ROLE_LABELS } from '@/lib/statusStyles';
import { AlertTriangle, Calendar, ChevronDown, MapPin, Package, Plus, Store, Truck, UserCheck, Users, X } from 'lucide-vue-next';

const props = defineProps({
    order: { type: Object, default: null },
    areas: { type: Array, default: () => [] },
    personnel: { type: Array, default: () => [] },
    suppliers: { type: Array, default: () => [] },
    expenseCategories: { type: Array, default: () => [] },
});

const emit = defineEmits(['close', 'edit-order']);

const mode = ref('delivery'); // 'delivery' | 'pickup'
const deliveryDate = ref(new Date().toISOString().slice(0, 10));
const area = ref('Other');
const customArea = ref('');
const personnelId = ref('');
const driverFee = ref('');
const tripExpenses = ref([]);
const notes = ref('');

const tripExpensesTotal = computed(() =>
    Number(
        tripExpenses.value
            .reduce((sum, row) => {
                const val = Number(row?.amount || 0);
                return sum + (Number.isFinite(val) && val > 0 ? val : 0);
            }, 0)
            .toFixed(2),
    ),
);

const getFallbackOtherCategoryId = () => {
    const other = (props.expenseCategories ?? []).find(
        (c) => String(c.name).trim().toLowerCase() === 'other',
    );
    return String(other?.id ?? props.expenseCategories?.[0]?.id ?? '');
};
const pickupPrimaryId = ref('');
const pickupPrimaryRatePct = ref(10);
const pickupSecondaryId = ref('');
const pickupSecondaryRatePct = ref(0);
const showSourcing = ref(false);
const skipStockDeduction = ref(false);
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
    if (pickupPrimaryId.value) {
        const pct = resolvePersonCommissionPct(pickupPrimaryId.value);
        pickupPrimaryRatePct.value = pct > 0 ? pct : 10;
    } else {
        pickupPrimaryRatePct.value = 0;
    }
};

const onPickupSecondaryChange = () => {
    pickupSecondaryRatePct.value = pickupSecondaryId.value ? resolvePersonCommissionPct(pickupSecondaryId.value) : 0;
};

const pendingItems = computed(() => {
    if (!props.order?.items) return [];
    const byPlant = new Map();
    for (const item of props.order.items) {
        const needed = Number(item.remaining_quantity ?? item.quantity ?? 0);
        if (needed <= 0) continue;
        const pid = Number(item.plant_id);
        const existing = byPlant.get(pid);
        if (existing) {
            existing.needed_qty += needed;
        } else {
            byPlant.set(pid, {
                ...item,
                plant_id: pid,
                needed_qty: needed,
                stock_quantity: Number(item.stock_quantity ?? 0),
            });
        }
    }
    return Array.from(byPlant.values());
});

const getPlantSourcedQty = (plantId, maxNeed) => {
    const splits = sourcingDraft.value[plantId];
    if (!Array.isArray(splits)) return 0;
    let total = 0;
    for (const row of splits) {
        if (row.supplier_id && Number(row.quantity) > 0) {
            total += Number(row.quantity);
        }
    }
    return Math.min(Number(maxNeed || 0), total);
};

const getPlantSourcedCost = (plantId, maxNeed) => {
    const splits = sourcingDraft.value[plantId];
    if (!Array.isArray(splits)) return 0;
    let remaining = Number(maxNeed || 0);
    let cost = 0;
    for (const row of splits) {
        if (!row.supplier_id || remaining <= 0) continue;
        const rawQty = Math.max(0, Number(row.quantity || 0));
        if (rawQty <= 0) continue;
        const take = Math.min(remaining, rawQty);
        cost += take * Math.max(0, Number(row.unit_cost || 0));
        remaining -= take;
    }
    return cost;
};

const unresolvedShortages = computed(() => {
    const list = [];
    for (const item of pendingItems.value) {
        const stock = Math.max(0, Number(item.stock_quantity ?? 0));
        const sourced = getPlantSourcedQty(item.plant_id, item.needed_qty);
        const unresolved = Math.max(0, item.needed_qty - stock - sourced);
        if (unresolved > 0) {
            list.push({
                plant_id: item.plant_id,
                plant_name: item.plant_name,
                needed_qty: item.needed_qty,
                stock_quantity: stock,
                sourced_qty: sourced,
                unresolved_qty: unresolved,
            });
        }
    }
    return list;
});

const hasShortage = computed(() =>
    pendingItems.value.some((item) => Number(item.stock_quantity ?? 0) < item.needed_qty),
);

const adjustedOrderProfit = computed(() => {
    if (!props.order) return 0;
    let adjustedCost = 0;
    const remainingSourcedByPlant = new Map();
    const remainingSourcedCostByPlant = new Map();

    for (const p of pendingItems.value) {
        remainingSourcedByPlant.set(p.plant_id, getPlantSourcedQty(p.plant_id, p.needed_qty));
        remainingSourcedCostByPlant.set(p.plant_id, getPlantSourcedCost(p.plant_id, p.needed_qty));
    }

    for (const item of props.order.items ?? []) {
        const pid = Number(item.plant_id);
        const qty = Number(item.quantity || 0);
        const alreadyDelivered = Number(item.delivered_quantity || 0);
        const remaining = Math.max(0, qty - alreadyDelivered);
        const baseUnitCost = Number(item.cost_price || 0);

        const availQty = remainingSourcedByPlant.get(pid) ?? 0;
        const takeQty = Math.min(remaining, availQty);
        let takeCost = 0;
        if (takeQty > 0 && availQty > 0) {
            const availCost = remainingSourcedCostByPlant.get(pid) ?? 0;
            takeCost = takeQty >= availQty ? availCost : availCost * (takeQty / availQty);
            remainingSourcedByPlant.set(pid, availQty - takeQty);
            remainingSourcedCostByPlant.set(pid, Math.max(0, availCost - takeCost));
        }
        const ownQty = Math.max(0, qty - takeQty);
        adjustedCost += ownQty * baseUnitCost + takeCost;
    }

    return Number(Math.max(0, Number(props.order.net_total || 0) - adjustedCost).toFixed(2));
});

const pickupCommissionPreview = computed(() => {
    if (!props.order) return { orderProfit: 0, primaryComm: 0, secondaryComm: 0, totalComm: 0 };
    const orderProfit = adjustedOrderProfit.value;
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

const deliveryCommissionPreview = computed(() => {
    if (!props.order) return null;
    if (!props.order.personnel_id && !props.order.secondary_personnel_id) return null;

    const orderProfit = adjustedOrderProfit.value;
    const pRate = Number(props.order.commission_rate ?? 0);
    const sRate = Number(props.order.secondary_commission_rate ?? 0);
    const primaryComm = props.order.personnel_id ? Number((orderProfit * pRate).toFixed(2)) : 0;
    const secondaryComm = props.order.secondary_personnel_id ? Number((orderProfit * sRate).toFixed(2)) : 0;

    return {
        orderProfit,
        primaryName: props.order.personnel_name,
        primaryRatePct: Number((pRate * 100).toFixed(1)),
        primaryComm,
        secondaryName: props.order.secondary_personnel_name,
        secondaryRatePct: Number((sRate * 100).toFixed(1)),
        secondaryComm,
    };
});

const isBlockedByShortages = computed(
    () => !skipStockDeduction.value && unresolvedShortages.value.length > 0,
);

const canSubmit = computed(() => {
    if (!props.order || props.order.items.length === 0 || submitting.value) return false;
    if (isBlockedByShortages.value) return false;
    if (mode.value === 'pickup' && !pickupPrimaryId.value) return false;
    return true;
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
        if (Array.isArray(ord.delivery?.expenses) && ord.delivery.expenses.length > 0) {
            tripExpenses.value = ord.delivery.expenses.map((e) => ({
                expense_category_id: String(e.expense_category_id),
                amount: String(e.amount),
                description: e.description ?? '',
            }));
        } else if (Number(ord.delivery?.other_expenses || 0) > 0) {
            tripExpenses.value = [
                {
                    expense_category_id: getFallbackOtherCategoryId(),
                    amount: String(ord.delivery.other_expenses),
                    description: 'Trip expense',
                },
            ];
        } else {
            tripExpenses.value = [];
        }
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
        const neededByPlant = new Map();
        const stockByPlant = new Map();
        const costByPlant = new Map();
        for (const item of ord.items ?? []) {
            const needed = Number(item.remaining_quantity ?? item.quantity ?? 0);
            if (needed <= 0) continue;
            const pid = Number(item.plant_id);
            neededByPlant.set(pid, (neededByPlant.get(pid) ?? 0) + needed);
            stockByPlant.set(pid, Number(item.stock_quantity ?? 0));
            costByPlant.set(pid, Number(item.cost_price ?? 0));
        }
        for (const [pid, needed] of neededByPlant.entries()) {
            const stock = stockByPlant.get(pid) ?? 0;
            const ownCost = costByPlant.get(pid) ?? 0;
            const short = Math.max(0, needed - stock);
            if (short > 0) shortageFound = true;
            draft[pid] = [
                {
                    supplier_id: '',
                    quantity: short > 0 ? short : needed,
                    unit_cost: ownCost > 0 ? String(ownCost) : '',
                },
            ];
        }
        sourcingDraft.value = draft;
        showSourcing.value = shortageFound;
        skipStockDeduction.value = false;
    },
    { immediate: true },
);

const onSourcingSupplierChange = (plantId, splitIdx) => {
    const splits = sourcingDraft.value[plantId];
    const row = Array.isArray(splits) ? splits[splitIdx] : null;
    if (!row) return;
    const item = pendingItems.value.find((i) => Number(i.plant_id) === Number(plantId));
    const fallbackCost = Number(item?.cost_price ?? 0);
    if (!row.supplier_id) {
        row.unit_cost = fallbackCost > 0 ? String(fallbackCost) : '';
        return;
    }
    const supplier = props.suppliers.find((s) => Number(s.id) === Number(row.supplier_id));
    const priced = supplier?.prices?.[String(plantId)];
    if (priced !== undefined && priced !== null) {
        row.unit_cost = String(priced);
    } else if (row.unit_cost === '' && fallbackCost > 0) {
        row.unit_cost = String(fallbackCost);
    }
};

const addSourcingSplit = (item) => {
    const splits = sourcingDraft.value[item.plant_id];
    if (!Array.isArray(splits)) return;
    const currentSourced = getPlantSourcedQty(item.plant_id, item.needed_qty);
    const remainingShort = Math.max(1, item.needed_qty - Number(item.stock_quantity ?? 0) - currentSourced);
    const fallbackCost = Number(item.cost_price ?? 0);
    splits.push({
        supplier_id: '',
        quantity: Math.min(item.needed_qty, remainingShort),
        unit_cost: fallbackCost > 0 ? String(fallbackCost) : '',
    });
};

const removeSourcingSplit = (plantId, splitIdx) => {
    const splits = sourcingDraft.value[plantId];
    if (!Array.isArray(splits) || splits.length <= 1) return;
    splits.splice(splitIdx, 1);
};

const formatCurrency = (value) =>
    new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value || 0));

const submit = () => {
    if (!canSubmit.value) return;

    submitting.value = true;
    errorMessage.value = '';

    const isDeliveryMode = mode.value === 'delivery';
    const effectiveArea = customArea.value.trim() || area.value || 'Other';

    const sourcing = [];
    for (const item of pendingItems.value) {
        const splits = sourcingDraft.value[item.plant_id];
        if (!Array.isArray(splits)) continue;
        let remaining = Number(item.needed_qty || 0);
        for (const row of splits) {
            if (!row.supplier_id || remaining <= 0) continue;
            const rawQty = Math.max(0, Number(row.quantity || 0));
            if (rawQty <= 0) continue;
            const take = Math.min(remaining, rawQty);
            sourcing.push({
                plant_id: Number(item.plant_id),
                supplier_id: Number(row.supplier_id),
                quantity: take,
                unit_cost: Number(row.unit_cost || 0),
            });
            remaining -= take;
        }
    }

    const payload = {
        status: 'delivered',
        record_delivery: isDeliveryMode,
        skip_stock_deduction: Boolean(skipStockDeduction.value),
        delivery_date: deliveryDate.value || new Date().toISOString().slice(0, 10),
        sourcing,
        ...(isDeliveryMode
            ? {
                  area: effectiveArea,
                  personnel_id: personnelId.value ? Number(personnelId.value) : null,
                  driver_fee: driverFee.value !== '' ? Number(driverFee.value) : 0,
                  other_expenses: tripExpensesTotal.value,
                  expenses: tripExpenses.value
                      .map((row) => ({
                          expense_category_id: Number(row?.expense_category_id || 0),
                          amount: Number(row?.amount || 0),
                          description: String(row?.description ?? '').trim() || null,
                      }))
                      .filter((row) => row.expense_category_id > 0 && Number.isFinite(row.amount) && row.amount > 0),
                  notes: notes.value.trim() || null,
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

                    <TripExpensesEditor
                        v-model="tripExpenses"
                        :categories="expenseCategories"
                        title="Trip Expenses"
                    />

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

                </template>

                <div v-else class="space-y-3">
                    <div class="rounded-box border border-primary/20 bg-base-200/50 p-3 space-y-2.5">
                        <div class="flex items-center gap-1.5 text-xs font-semibold text-base-content">
                            <Users class="w-3.5 h-3.5 text-primary shrink-0" />
                            <span>Pick-up Staff (up to 2 · selling &amp; tending)</span>
                        </div>

                        <div class="grid grid-cols-12 gap-2 items-end">
                            <fieldset class="fieldset col-span-8">
                                <legend class="fieldset-legend text-[11px] font-semibold">
                                    Staff 1 (Selling / Handler) <span class="text-error">*</span>
                                </legend>
                                <select
                                    v-model="pickupPrimaryId"
                                    required
                                    :class="[
                                        'select select-xs sm:select-sm w-full bg-base-100',
                                        pickupPrimaryId ? 'border-primary/30' : 'border-warning/80',
                                    ]"
                                    @change="onPickupPrimaryChange"
                                >
                                    <option value="">Select staff...</option>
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

                    <div
                        v-if="!pickupPrimaryId"
                        class="rounded-box bg-warning/15 border border-warning/40 px-3 py-1.5 text-[11px] font-medium text-base-content"
                    >
                        Please select a sales handler before marking this pick-up delivered.
                    </div>

                    <div class="rounded-lg bg-base-200/70 border border-base-300 px-3 py-2 text-xs text-base-content/80">
                        Nursery pick-up deducts plant stock, records the pick-up date, and updates realized sales &amp; profit-based order commission without creating a road delivery trip.
                    </div>
                </div>

                <!-- Plant Stock & Supplier Sourcing (shared by Delivery Trip and Nursery Pick-up) -->
                <div
                    :class="[
                        'rounded-box border overflow-hidden',
                        isBlockedByShortages ? 'border-error/50 bg-error/5' : 'border-primary/20 bg-base-200/50',
                    ]"
                >
                    <button
                        type="button"
                        class="w-full px-3 py-2 flex items-center justify-between gap-2 text-xs font-semibold text-base-content hover:bg-base-200/80 transition cursor-pointer"
                        @click="showSourcing = !showSourcing"
                    >
                        <span class="flex items-center gap-1.5 min-w-0">
                            <Store :class="['w-3.5 h-3.5 shrink-0', isBlockedByShortages ? 'text-error' : 'text-primary']" />
                            <span class="truncate">Plant Stock &amp; Supplier Sourcing</span>
                            <Badge v-if="isBlockedByShortages" variant="destructive">
                                {{ unresolvedShortages.length }} Unresolved
                            </Badge>
                            <Badge v-else-if="skipStockDeduction && unresolvedShortages.length > 0" variant="info">
                                Past Entry
                            </Badge>
                            <Badge v-else-if="hasShortage" variant="success">Suppliers Resolved</Badge>
                        </span>
                        <ChevronDown :class="['w-4 h-4 shrink-0 transition-transform', showSourcing ? 'rotate-180' : '']" />
                    </button>

                    <div v-if="showSourcing" class="px-3 pb-3 pt-1.5 border-t border-base-300 space-y-2.5">
                        <p class="text-[11px] text-base-content/70">
                            Plants with 0 or insufficient nursery stock must have external supplier(s) assigned for the missing units (or be restocked first) before completing.
                        </p>

                        <div
                            v-if="suppliers.length === 0 && hasShortage"
                            role="alert"
                            class="alert alert-error alert-soft py-2 text-xs"
                        >
                            <AlertTriangle class="w-4 h-4 shrink-0" />
                            <span>No active suppliers found. Add a supplier under Suppliers or restock these plants in Inventory first.</span>
                        </div>

                        <div
                            v-for="item in pendingItems"
                            :key="item.plant_id"
                            :class="[
                                'rounded-lg border bg-base-100 p-2.5 space-y-2 text-xs',
                                Math.max(0, item.needed_qty - item.stock_quantity - getPlantSourcedQty(item.plant_id, item.needed_qty)) > 0
                                    ? 'border-error/45'
                                    : 'border-base-300',
                            ]"
                        >
                            <div class="flex items-center justify-between gap-2">
                                <div class="flex items-center gap-1.5 font-semibold text-base-content min-w-0">
                                    <Package class="w-3.5 h-3.5 text-primary shrink-0" />
                                    <span class="truncate">{{ item.plant_name }}</span>
                                </div>
                                <div class="text-[11px] shrink-0 flex items-center gap-1.5">
                                    <span class="font-semibold">Need {{ item.needed_qty }}</span>
                                    <span :class="item.stock_quantity < item.needed_qty ? 'text-error font-semibold' : 'text-base-content/65'">
                                        (Stock: {{ item.stock_quantity }})
                                    </span>
                                    <span
                                        v-if="Math.max(0, item.needed_qty - item.stock_quantity - getPlantSourcedQty(item.plant_id, item.needed_qty)) > 0"
                                        class="badge badge-error badge-xs font-bold"
                                    >
                                        Need {{ Math.max(0, item.needed_qty - item.stock_quantity - getPlantSourcedQty(item.plant_id, item.needed_qty)) }} more
                                    </span>
                                    <span
                                        v-else-if="item.stock_quantity < item.needed_qty"
                                        class="badge badge-success badge-xs font-bold"
                                    >
                                        Resolved
                                    </span>
                                </div>
                            </div>

                            <div v-if="suppliers.length && Array.isArray(sourcingDraft[item.plant_id])" class="space-y-1.5">
                                <div
                                    v-for="(row, sIdx) in sourcingDraft[item.plant_id]"
                                    :key="sIdx"
                                    class="grid grid-cols-12 gap-1.5 items-center"
                                >
                                    <select
                                        v-model="row.supplier_id"
                                        :class="[
                                            'select select-xs bg-base-100 border-primary/30',
                                            sourcingDraft[item.plant_id].length > 1 ? 'col-span-5' : 'col-span-6',
                                        ]"
                                        @change="onSourcingSupplierChange(item.plant_id, sIdx)"
                                    >
                                        <option value="">Own Nursery Stock</option>
                                        <option v-for="sup in suppliers" :key="sup.id" :value="String(sup.id)">
                                            {{ sup.name }}
                                        </option>
                                    </select>
                                    <input
                                        v-model.number="row.quantity"
                                        type="number"
                                        min="0"
                                        :max="item.needed_qty"
                                        :disabled="!row.supplier_id"
                                        placeholder="Qty"
                                        class="input input-xs col-span-3 bg-base-100 border-primary/30 text-center"
                                    />
                                    <input
                                        v-model.number="row.unit_cost"
                                        type="number"
                                        min="0"
                                        step="0.01"
                                        :disabled="!row.supplier_id"
                                        placeholder="Cost"
                                        class="input input-xs col-span-3 bg-base-100 border-primary/30 text-right"
                                    />
                                    <div v-if="sourcingDraft[item.plant_id].length > 1" class="col-span-1 flex justify-end">
                                        <button
                                            type="button"
                                            class="btn btn-ghost btn-xs btn-square text-error"
                                            title="Remove supplier"
                                            @click="removeSourcingSplit(item.plant_id, sIdx)"
                                        >
                                            <X class="w-3.5 h-3.5" />
                                        </button>
                                    </div>
                                </div>

                                <div class="flex items-center justify-between text-[11px] text-base-content/65 pt-0.5">
                                    <span>
                                        Own: <strong>{{ Math.max(0, item.needed_qty - getPlantSourcedQty(item.plant_id, item.needed_qty)) }}</strong>
                                        · Sourced: <strong class="text-warning">{{ getPlantSourcedQty(item.plant_id, item.needed_qty) }}</strong> / {{ item.needed_qty }}
                                    </span>
                                    <button
                                        v-if="getPlantSourcedQty(item.plant_id, item.needed_qty) < item.needed_qty"
                                        type="button"
                                        class="btn btn-ghost btn-xs text-primary gap-1 h-6 min-h-6 px-1.5"
                                        @click="addSourcingSplit(item)"
                                    >
                                        <Plus class="w-3 h-3" />
                                        Split supplier
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Profit-Based Staff Commission Preview (Delivery Trip mode) -->
                <div
                    v-if="mode === 'delivery' && deliveryCommissionPreview"
                    class="rounded-box border border-primary/20 bg-base-200/50 px-3 py-2 text-[11px] text-base-content/80 space-y-1"
                >
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span>
                            Order Profit:
                            <strong class="text-base-content">{{ formatCurrency(deliveryCommissionPreview.orderProfit) }}</strong>
                        </span>
                        <span>
                            <template v-if="deliveryCommissionPreview.primaryName">
                                {{ deliveryCommissionPreview.primaryName }} ({{ deliveryCommissionPreview.primaryRatePct }}%):
                                <strong class="text-primary">{{ formatCurrency(deliveryCommissionPreview.primaryComm) }}</strong>
                            </template>
                            <template v-if="deliveryCommissionPreview.primaryName && deliveryCommissionPreview.secondaryName"> · </template>
                            <template v-if="deliveryCommissionPreview.secondaryName">
                                {{ deliveryCommissionPreview.secondaryName }} ({{ deliveryCommissionPreview.secondaryRatePct }}%):
                                <strong class="text-primary">{{ formatCurrency(deliveryCommissionPreview.secondaryComm) }}</strong>
                            </template>
                        </span>
                    </div>
                    <div class="text-[10px] text-base-content/60">
                        Commission is calculated from order profit (sales minus plant costs) and is registered upon delivery.
                    </div>
                </div>

                <label class="flex items-start gap-2.5 rounded-box border border-primary/30 bg-primary/5 px-3 py-2.5 cursor-pointer">
                    <input
                        v-model="skipStockDeduction"
                        type="checkbox"
                        class="checkbox checkbox-primary checkbox-sm mt-0.5 shrink-0"
                    />
                    <span class="text-xs leading-snug">
                        <span class="block font-semibold text-base-content">Past delivery / pick-up (already happened — keep current stock unchanged)</span>
                        <span class="block text-[11px] text-base-content/70 mt-0.5">
                            Skip the stock shortage check and don't deduct from today's shelf count. Still assign any external suppliers above.
                        </span>
                    </span>
                </label>

                <div
                    v-if="isBlockedByShortages"
                    role="alert"
                    class="rounded-box border border-error/45 bg-error/10 px-3 py-2 text-xs text-error flex items-start gap-2"
                >
                    <AlertTriangle class="w-4 h-4 shrink-0 mt-0.5" />
                    <div>
                        <div class="font-bold">Resolve short-stock supplier(s) before marking delivered</div>
                        <div class="text-[11px] text-base-content/80 mt-0.5">
                            Still unresolved:
                            {{ unresolvedShortages.map((s) => `${s.plant_name} (${s.unresolved_qty} short)`).join(', ') }}.
                            Assign supplier(s) above or restock first.
                        </div>
                    </div>
                </div>

                <div class="modal-action">
                    <Button variant="outline" size="sm" @click="emit('close')">Cancel</Button>
                    <Button size="sm" :disabled="!canSubmit" @click="submit">
                        {{ submitting ? 'Saving...' : mode === 'delivery' ? 'Complete & Record Delivery' : 'Mark Picked Up / Delivered' }}
                    </Button>
                </div>
            </template>
        </div>
        <div class="modal-backdrop bg-black/45" @click="emit('close')" />
    </div>
</template>
