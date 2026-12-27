<script setup>
import { computed, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import Input from '@/Components/ui/Input.vue';
import DeliverySummaryModal from '@/Components/Orders/DeliverySummaryModal.vue';
import TripExpensesEditor from '@/Components/Orders/TripExpensesEditor.vue';
import { useConfirm } from '@/composables/useConfirm';
import { ORDER_STATUS_LABELS, ORDER_STATUS_BADGE_VARIANT } from '@/lib/statusStyles';
import {
    Plus,
    Minus,
    AlertTriangle,
    Calendar,
    Check,
    CheckCircle2,
    ChevronDown,
    ClipboardCopy,
    FileSpreadsheet,
    MapPin,
    Package,
    Receipt,
    Save,
    Search,
    Store,
    Trash2,
    Truck,
    Users,
    X,
} from 'lucide-vue-next';

const props = defineProps({
    deliveries: { type: Array, required: true },
    candidates: { type: Array, required: true },
    areas: { type: Array, required: true },
    personnel: { type: Array, required: true },
    suppliers: { type: Array, default: () => [] },
    expenseCategories: { type: Array, default: () => [] },
});

const emit = defineEmits(['open-receipt']);

const { confirmAction } = useConfirm();

const selectedArea = ref('__all__');
const plannerSearch = ref('');
const customTripArea = ref('');
const deliveryDate = ref(new Date().toISOString().slice(0, 10));
const deliveryMode = ref('scheduled');
const skipStockDeduction = ref(false);
const selectedPersonnelId = ref('');
const driverFee = ref('');
const plannerExpenses = ref([]);
const notes = ref('');

const sumExpenseRows = (rows) =>
    (rows ?? []).reduce((sum, row) => {
        const val = Number(row?.amount || 0);
        return sum + (Number.isFinite(val) && val > 0 ? val : 0);
    }, 0);

const buildExpensePayload = (rows) =>
    (rows ?? [])
        .map((row) => ({
            expense_category_id: Number(row?.expense_category_id || 0),
            amount: Number(row?.amount || 0),
            description: String(row?.description ?? '').trim() || null,
        }))
        .filter((row) => row.expense_category_id > 0 && Number.isFinite(row.amount) && row.amount > 0);

const plannerOtherExpensesTotal = computed(() => Number(sumExpenseRows(plannerExpenses.value).toFixed(2)));

const getFallbackOtherCategoryId = () => {
    const other = (props.expenseCategories ?? []).find(
        (c) => String(c.name).trim().toLowerCase() === 'other',
    );
    return String(other?.id ?? props.expenseCategories?.[0]?.id ?? '');
};
const showMobileTripDetails = ref(false);

const includeNaOrders = ref(false);
const includeDeliveredOrders = ref(false);
const includePickupOrders = ref(false);
const selectedOrderIds = ref([]);
const submitting = ref(false);
const plannerError = ref('');

const copiedOrderId = ref(null);
const expandedTripId = ref(null);
const summaryModalTripId = ref(null);
const summaryModalTrip = computed(
    () => props.deliveries.find((d) => Number(d.id) === Number(summaryModalTripId.value)) ?? null,
);

const openSummaryModal = (trip) => {
    summaryModalTripId.value = trip.id;
};

const handleEditSourcingFromSummary = (trip) => {
    summaryModalTripId.value = null;
    expandedTripId.value = trip.id;
    tripSourcingDrafts.value[trip.id] = createDraftFromTrip(trip);
};

const handleCompleteFromSummary = (trip) => {
    summaryModalTripId.value = null;
    openCompleteModal(trip);
};

const completeModalTrip = ref(null);
const completePersonnelId = ref('');
const completeDriverFee = ref('');
const completeExpenses = ref([]);
const completeOtherExpensesTotal = computed(() => Number(sumExpenseRows(completeExpenses.value).toFixed(2)));
const completeDate = ref('');
const completingId = ref(null);
const completeSourcingDraft = ref({});
const completeDeliveredDraft = ref({});
const showAdjustDelivered = ref(false);
const completeSkipStockDeduction = ref(false);
const completeModalError = ref('');

const driverPersonnel = computed(() => props.personnel.filter((p) => p.role === 'driver'));
const otherPersonnel = computed(() => props.personnel.filter((p) => p.role !== 'driver'));

const resolvePersonTripFee = (personId) => {
    if (!personId) return 0;
    const person = props.personnel.find((p) => Number(p.id) === Number(personId));
    if (!person) return 0;
    const fee = Number(person.default_trip_fee || 0);
    if (fee > 0) return fee;
    return person.role === 'driver' ? 1000 : 0;
};

const completeDriverDefaultFee = computed(() => resolvePersonTripFee(completePersonnelId.value));

const mobileTripDetailsSummary = computed(() => {
    const modeLabel = deliveryMode.value === 'completed' ? 'Backfill' : 'Upcoming';
    const driverObj = props.personnel.find((p) => Number(p.id) === Number(selectedPersonnelId.value));
    const driverLabel = driverObj ? driverObj.name : 'No driver';
    const feeLabel = Number(driverFee.value || 0) > 0 ? `Fee ${formatCurrency(driverFee.value)}` : 'Fee TBD';
    return `${resolvedTripArea.value} · ${deliveryDate.value} · ${modeLabel} · ${driverLabel} · ${feeLabel}`;
});

const plannerSourcing = ref({});
const tripSourcingDrafts = ref({});
const savingSourcingTripId = ref(null);

const getSupplierPrice = (supplierId, plantId) => {
    const supplier = props.suppliers.find((s) => Number(s.id) === Number(supplierId));
    if (!supplier?.prices) return null;
    const raw = supplier.prices[String(plantId)];
    return raw !== undefined && raw !== null ? Number(raw) : null;
};

const formatSupplierOption = (supplier, plantId) => {
    const price = getSupplierPrice(supplier.id, plantId);
    return price !== null ? `${supplier.name} — ${formatCurrency(price)}` : `${supplier.name} (no saved price)`;
};

const areaCandidateStats = computed(() => {
    const map = {
        __all__: { ready: 0, followUp: 0 },
    };
    for (const a of props.areas) {
        map[a] = { ready: 0, followUp: 0 };
    }
    for (const ord of props.candidates) {
        const isReady = ord.status === 'waiting_delivery' || ord.status === 'partially_delivered';
        const isFollowUp = ord.status === 'will_order';
        if (!ord.is_na_address || includeNaOrders.value) {
            if (isReady) map.__all__.ready++;
            if (isFollowUp) map.__all__.followUp++;
        }
        const bucketArea = ord.is_na_address ? 'Other' : ord.area;
        if (!map[bucketArea]) continue;
        if (isReady) map[bucketArea].ready++;
        if (isFollowUp) map[bucketArea].followUp++;
    }
    return map;
});

const matchingCandidates = computed(() => {
    const q = plannerSearch.value.trim().toLowerCase();
    return props.candidates.filter((ord) => {
        if (q !== '') {
            const areaMatch =
                selectedArea.value === '__all__'
                || ord.is_na_address
                || (selectedArea.value === 'Other' ? ord.area === 'Other' : ord.area === selectedArea.value);
            if (!areaMatch) return false;

            const haystack = [
                `#${ord.id}`,
                ord.customer_name,
                ord.customer_fb_name,
                ord.customer_address,
                ord.customer_landmark,
                ord.customer_contact,
                ord.municipality,
                ord.area,
                ...(ord.items ?? []).map((i) => i.plant_name),
            ]
                .filter(Boolean)
                .join(' ')
                .toLowerCase();

            return haystack.includes(q);
        }

        if (ord.is_na_address) {
            return includeNaOrders.value || selectedArea.value === 'Other';
        }
        if (selectedArea.value === '__all__') {
            return true;
        }
        return ord.area === selectedArea.value;
    });
});

const groupByMunicipality = (list) => {
    const groups = new Map();
    for (const ord of list) {
        const town = ord.is_na_address
            ? 'Unspecified (N/A)'
            : selectedArea.value === '__all__'
              ? `${ord.area} · ${ord.municipality || 'General'}`
              : ord.municipality || 'General';
        if (!groups.has(town)) groups.set(town, []);
        groups.get(town).push(ord);
    }
    return Array.from(groups.entries())
        .sort(([a], [b]) => a.localeCompare(b))
        .map(([municipality, orders]) => ({ municipality, orders }));
};

const orderBuckets = computed(() => {
    const ready = matchingCandidates.value.filter(
        (o) => o.status === 'waiting_delivery' || o.status === 'partially_delivered',
    );
    const followUp = matchingCandidates.value.filter((o) => o.status === 'will_order');
    const pickup = includePickupOrders.value
        ? matchingCandidates.value.filter((o) => o.status === 'will_pickup')
        : [];
    const delivered = includeDeliveredOrders.value
        ? matchingCandidates.value.filter((o) => o.status === 'delivered')
        : [];

    const buckets = [
        {
            key: 'ready',
            title: 'Ready for Delivery',
            subtitle: 'Waiting Delivery orders in this area',
            badgeVariant: 'warning',
            headerClass: 'bg-amber-500/15 border-amber-500/30 dark:bg-amber-400/15 dark:border-amber-400/30',
            allowCopyPhone: false,
            orders: ready,
            groups: groupByMunicipality(ready),
        },
        {
            key: 'follow_up',
            title: 'Follow-Up / Convince',
            subtitle: 'Will Order leads nearby — message to include in this trip (auto-promoted when saved)',
            badgeVariant: 'info',
            headerClass: 'bg-sky-500/15 border-sky-500/30 dark:bg-sky-400/15 dark:border-sky-400/30',
            allowCopyPhone: true,
            orders: followUp,
            groups: groupByMunicipality(followUp),
        },
    ];

    if (includePickupOrders.value) {
        buckets.push({
            key: 'pickup',
            title: 'Will Pickup Orders',
            subtitle: 'Pickup customers in this area if converting to delivery',
            badgeVariant: 'purple',
            headerClass: 'bg-violet-500/15 border-violet-500/30 dark:bg-violet-400/15 dark:border-violet-400/30',
            allowCopyPhone: true,
            orders: pickup,
            groups: groupByMunicipality(pickup),
        });
    }

    if (includeDeliveredOrders.value) {
        buckets.push({
            key: 'delivered',
            title: 'Unbatched Delivered (Historical Backfill)',
            subtitle: 'Previously delivered orders not yet grouped into a delivery record',
            badgeVariant: 'success',
            headerClass: 'bg-emerald-500/15 border-emerald-500/30 dark:bg-emerald-400/15 dark:border-emerald-400/30',
            allowCopyPhone: false,
            orders: delivered,
            groups: groupByMunicipality(delivered),
        });
    }

    return buckets;
});

const selectedSet = computed(() => new Set(selectedOrderIds.value));

const selectedOrders = computed(() =>
    props.candidates.filter((o) => selectedSet.value.has(o.id)),
);

const toggleOrderSelection = (orderId) => {
    const idx = selectedOrderIds.value.indexOf(orderId);
    if (idx === -1) {
        selectedOrderIds.value.push(orderId);
    } else {
        selectedOrderIds.value.splice(idx, 1);
    }
};

const selectMany = (orders, select = true) => {
    const next = new Set(selectedOrderIds.value);
    for (const o of orders) {
        if (select) next.add(o.id);
        else next.delete(o.id);
    }
    selectedOrderIds.value = Array.from(next);
};

const allInGroupSelected = (orders) =>
    orders.length > 0 && orders.every((o) => selectedSet.value.has(o.id));

const switchArea = (area) => {
    selectedArea.value = area;
    selectedOrderIds.value = [];
};

const resolvedTripArea = computed(() => {
    const manual = customTripArea.value.trim();
    if (manual !== '') return manual;
    if (selectedArea.value !== '__all__') return selectedArea.value;

    const selectedAreas = Array.from(
        new Set(
            selectedOrders.value
                .map((o) => o.area)
                .filter((a) => Boolean(a) && a !== 'Other'),
        ),
    );
    if (selectedAreas.length === 1) return selectedAreas[0];
    if (selectedAreas.length === 2) return selectedAreas.join(' & ');
    if (selectedAreas.length > 2) return 'Mixed Route';
    if (selectedOrders.value.length > 0) return 'Other';
    return 'All Areas';
});

const onModeChange = () => {
    if (deliveryMode.value === 'completed') {
        includeDeliveredOrders.value = true;
    } else {
        skipStockDeduction.value = false;
    }
};

const copyPhone = async (order) => {
    if (!order.customer_contact) return;
    try {
        await navigator.clipboard.writeText(order.customer_contact);
        copiedOrderId.value = order.id;
        setTimeout(() => {
            if (copiedOrderId.value === order.id) copiedOrderId.value = null;
        }, 1800);
    } catch {
        // Ignore clipboard errors in restricted environments
    }
};

const loadSummary = computed(() => {
    const map = new Map();
    let totalPlants = 0;
    let totalRevenue = 0;
    let totalOrderDiscount = 0;
    let naDateCount = 0;

    for (const ord of selectedOrders.value) {
        totalRevenue += Number(ord.net_total || 0);
        totalOrderDiscount += Number(ord.order_discount || 0);
        if (!ord.ordered_at || ord.ordered_at === 'N/A') {
            naDateCount++;
        }
        for (const item of ord.items) {
            const qty = Number(item.remaining_quantity ?? item.quantity ?? 0);
            totalPlants += qty;
            if (!map.has(item.plant_id)) {
                map.set(item.plant_id, {
                    plant_id: item.plant_id,
                    plant_name: item.plant_name,
                    needed_qty: 0,
                    stock_quantity: Number(item.stock_quantity || 0),
                    own_cost_price: Number(item.own_cost_price ?? item.cost_price ?? 0),
                });
            }
            map.get(item.plant_id).needed_qty += qty;
        }
    }

    const loadList = Array.from(map.values())
        .map((row) => {
            const shortageQty = Math.max(0, row.needed_qty - row.stock_quantity);
            const draft = plannerSourcing.value[row.plant_id];
            const sourcedQty = getDraftSourcedQty(draft, row.needed_qty);
            const sourcingCost = getDraftSourcingCost(draft, row.needed_qty);
            const ownQty = Math.max(0, row.needed_qty - sourcedQty);
            const totalPlantCost = ownQty * row.own_cost_price + sourcingCost;

            return {
                ...row,
                shortage_qty: shortageQty,
                sourced_qty: sourcedQty,
                sourcing_cost: sourcingCost,
                total_plant_cost: totalPlantCost,
            };
        })
        .sort((a, b) => b.needed_qty - a.needed_qty);

    const shortageCount = loadList.filter((l) => l.shortage_qty > 0).length;
    const totalCost = loadList.reduce((acc, row) => acc + row.total_plant_cost, 0);
    const totalSourcingCost = loadList.reduce((acc, row) => acc + row.sourcing_cost, 0);
    const parsedDriverFee = Math.max(0, Number(driverFee.value || 0));
    const parsedOtherExpenses = plannerOtherExpensesTotal.value;
    const deliveryCosts = parsedDriverFee + parsedOtherExpenses;

    return {
        loadList,
        shortageCount,
        totalPlants,
        totalRevenue,
        totalCost,
        totalSourcingCost,
        driverFee: parsedDriverFee,
        otherExpenses: parsedOtherExpenses,
        deliveryCosts,
        netProfit: totalRevenue - totalCost - deliveryCosts,
        naDateCount,
    };
});

const createDefaultSplit = (qty, ownCost) => ({
    supplier_id: '',
    quantity: Math.max(0, Number(qty || 0)),
    unit_cost: Number(ownCost || 0) > 0 ? Number(ownCost) : '',
});

const getDraftSourcedQty = (draft, maxNeeded = Infinity) => {
    if (!draft?.enabled || !Array.isArray(draft.splits)) return 0;
    const rawSum = draft.splits.reduce((acc, s) => {
        if (!s.supplier_id) return acc;
        return acc + Math.max(0, Number.parseInt(s.quantity || 0, 10) || 0);
    }, 0);
    return Math.min(maxNeeded, rawSum);
};

const getDraftSourcingCost = (draft, maxNeeded = Infinity) => {
    if (!draft?.enabled || !Array.isArray(draft.splits)) return 0;
    let remaining = maxNeeded;
    let total = 0;
    for (const s of draft.splits) {
        if (!s.supplier_id || remaining <= 0) continue;
        const qty = Math.min(remaining, Math.max(0, Number.parseInt(s.quantity || 0, 10) || 0));
        if (qty <= 0) continue;
        total += qty * Number(s.unit_cost || 0);
        remaining -= qty;
    }
    return total;
};

const getDraftRawSplitTotal = (draft) =>
    Array.isArray(draft?.splits)
        ? draft.splits.reduce((acc, s) => acc + Math.max(0, Number.parseInt(s.quantity || 0, 10) || 0), 0)
        : 0;

const hasAnySupplierSelected = (draft) =>
    Boolean(draft?.enabled && Array.isArray(draft.splits) && draft.splits.some((s) => Boolean(s.supplier_id) && Number(s.quantity || 0) > 0));

const addSupplierSplit = (draft, row) => {
    if (!draft) return;
    if (!Array.isArray(draft.splits)) {
        draft.splits = [];
    }
    const used = getDraftRawSplitTotal(draft);
    const needed = Number(row.needed_qty || 0);
    const remaining = Math.max(1, needed - used);
    draft.enabled = true;
    draft.splits.push(createDefaultSplit(remaining, row.own_cost_price));
};

const removeSupplierSplit = (draft, idx) => {
    if (!draft || !Array.isArray(draft.splits) || draft.splits.length <= 1) return;
    draft.splits.splice(idx, 1);
};

const onSplitSupplierChange = (split, plantId, ownCost) => {
    if (!split) return;
    if (!split.supplier_id) {
        split.unit_cost = Number(ownCost || 0) > 0 ? Number(ownCost) : '';
        return;
    }
    const price = getSupplierPrice(split.supplier_id, plantId);
    if (price !== null) {
        split.unit_cost = price;
    }
};

watch(
    selectedOrders,
    () => {
        const plantRows = new Map();
        for (const ord of selectedOrders.value) {
            for (const item of ord.items) {
                if (!plantRows.has(item.plant_id)) {
                    plantRows.set(item.plant_id, {
                        needed_qty: 0,
                        stock_quantity: Number(item.stock_quantity || 0),
                        own_cost_price: Number(item.own_cost_price ?? item.cost_price ?? 0),
                    });
                }
                plantRows.get(item.plant_id).needed_qty += Number(item.remaining_quantity ?? item.quantity ?? 0);
            }
        }

        const next = {};
        for (const [pid, info] of plantRows.entries()) {
            const shortage = Math.max(0, info.needed_qty - info.stock_quantity);
            const existing = plannerSourcing.value[pid];
            if (existing && Array.isArray(existing.splits) && existing.splits.length > 0) {
                next[pid] = {
                    enabled: existing.enabled || shortage > 0,
                    splits: existing.splits.map((s) => ({
                        ...s,
                        quantity: s.quantity > 0 ? Math.min(info.needed_qty, s.quantity) : (shortage > 0 ? shortage : info.needed_qty),
                    })),
                };
            } else {
                next[pid] = {
                    enabled: shortage > 0,
                    splits: [createDefaultSplit(shortage > 0 ? shortage : info.needed_qty, info.own_cost_price)],
                };
            }
        }
        plannerSourcing.value = next;
    },
    { deep: true },
);

const togglePlannerSourcing = (row) => {
    const existing = plannerSourcing.value[row.plant_id];
    const shortage = Math.max(0, row.needed_qty - row.stock_quantity);
    if (!existing) {
        plannerSourcing.value[row.plant_id] = {
            enabled: true,
            splits: [createDefaultSplit(shortage > 0 ? shortage : row.needed_qty, row.own_cost_price)],
        };
        return;
    }
    existing.enabled = !existing.enabled;
    if (existing.enabled && (!Array.isArray(existing.splits) || existing.splits.length === 0)) {
        existing.splits = [createDefaultSplit(shortage > 0 ? shortage : row.needed_qty, row.own_cost_price)];
    }
};

const buildSourcingPayload = (draftMap, loadList) => {
    const payload = [];
    for (const row of loadList) {
        const draft = draftMap[row.plant_id];
        if (!draft?.enabled || !Array.isArray(draft.splits)) continue;
        let remaining = Number(row.needed_qty || 0);
        for (const split of draft.splits) {
            if (!split.supplier_id || remaining <= 0) continue;
            const rawQty = Number.parseInt(split.quantity || 0, 10);
            if (!rawQty || rawQty <= 0) continue;
            const qty = Math.min(remaining, rawQty);
            payload.push({
                plant_id: row.plant_id,
                supplier_id: Number(split.supplier_id),
                quantity: qty,
                unit_cost: Number(split.unit_cost || 0),
            });
            remaining -= qty;
        }
    }
    return payload;
};

const plannerUnresolvedShortages = computed(() => {
    const freshByPlant = new Map();
    for (const ord of selectedOrders.value) {
        if (ord.status === 'delivered') continue;
        for (const item of ord.items ?? []) {
            const need = Number(item.remaining_quantity ?? item.quantity ?? 0);
            if (need <= 0) continue;
            const pid = Number(item.plant_id);
            if (!freshByPlant.has(pid)) {
                freshByPlant.set(pid, {
                    plant_id: pid,
                    plant_name: item.plant_name,
                    needed_qty: 0,
                    stock_quantity: Math.max(0, Number(item.stock_quantity ?? 0)),
                });
            }
            freshByPlant.get(pid).needed_qty += need;
        }
    }

    const list = [];
    for (const info of freshByPlant.values()) {
        const sourced = getDraftSourcedQty(plannerSourcing.value[info.plant_id], info.needed_qty);
        const unresolved = Math.max(0, info.needed_qty - info.stock_quantity - sourced);
        if (unresolved > 0) {
            list.push({
                ...info,
                sourced_qty: sourced,
                unresolved_qty: unresolved,
            });
        }
    }
    return list;
});

const plannerBlockedByShortages = computed(
    () => deliveryMode.value === 'completed' && !skipStockDeduction.value && plannerUnresolvedShortages.value.length > 0,
);

const submitDelivery = async () => {
    if (selectedOrders.value.length === 0 || !deliveryDate.value) return;
    if (plannerBlockedByShortages.value) return;

    plannerError.value = '';
    const isCompleted = deliveryMode.value === 'completed';
    const isSkipStock = isCompleted && Boolean(skipStockDeduction.value);
    const promotedCount = selectedOrders.value.filter((o) => o.status === 'will_order').length;
    const sourcingPayload = buildSourcingPayload(plannerSourcing.value, loadSummary.value.loadList);
    const details = [
        `${selectedOrders.value.length} order(s) · ${loadSummary.value.totalPlants} plants · ${formatCurrency(loadSummary.value.totalRevenue)}`,
    ];
    if (isSkipStock) {
        details.push('Past delivery mode: current nursery stock will stay unchanged.');
    }
    if (sourcingPayload.length > 0) {
        details.push(`${sourcingPayload.length} external supplier purchase(s) totaling ${formatCurrency(loadSummary.value.totalSourcingCost)}.`);
    }
    if (!isCompleted && promotedCount > 0) {
        details.push(`${promotedCount} "Will Order" order(s) will promote to Waiting Delivery.`);
    }
    if (isCompleted && loadSummary.value.naDateCount > 0) {
        details.push(`${loadSummary.value.naDateCount} N/A-date order(s) will use ${deliveryDate.value}.`);
    }

    const tripArea = resolvedTripArea.value === 'All Areas' ? 'Other' : resolvedTripArea.value;

    const ok = await confirmAction({
        title: isCompleted ? 'Log Completed Delivery?' : 'Schedule Delivery Batch?',
        message: `${isCompleted ? 'Record completed delivery' : 'Save scheduled delivery'} for ${tripArea} on ${deliveryDate.value}?`,
        detail: details.join(' '),
        confirmText: 'Proceed',
        cancelText: 'No',
        variant: isCompleted ? 'warning' : 'primary',
    });
    if (!ok) return;

    const plannerExpensesPayload = buildExpensePayload(plannerExpenses.value);
    submitting.value = true;
    router.post(
        '/deliveries',
        {
            delivery_date: deliveryDate.value,
            area: tripArea,
            personnel_id: selectedPersonnelId.value || null,
            driver_fee: driverFee.value === '' || driverFee.value === null ? null : Math.max(0, Number(driverFee.value)),
            other_expenses: plannerOtherExpensesTotal.value,
            expenses: plannerExpensesPayload,
            status: deliveryMode.value,
            skip_stock_deduction: isSkipStock,
            notes: notes.value || null,
            order_ids: selectedOrderIds.value,
            sourcing: sourcingPayload,
        },
        {
            preserveScroll: true,
            onSuccess: () => {
                selectedOrderIds.value = [];
                plannerSourcing.value = {};
                customTripArea.value = '';
                driverFee.value = '';
                plannerExpenses.value = [];
                notes.value = '';
                skipStockDeduction.value = false;
                plannerError.value = '';
            },
            onError: (errors) => {
                plannerError.value =
                    Object.values(errors ?? {}).flat().find(Boolean) ||
                    'Could not save this delivery trip. Please review the details.';
            },
            onFinish: () => {
                submitting.value = false;
            },
        },
    );
};

const createDraftFromTrip = (trip) => {
    const map = {};
    for (const row of trip.load_sheet ?? []) {
        const savedSources = Array.isArray(row.sources) && row.sources.length > 0
            ? row.sources
            : Number(row.sourced_qty || 0) > 0 && Boolean(row.supplier_id)
              ? [{ supplier_id: row.supplier_id, quantity: Number(row.sourced_qty), unit_cost: Number(row.sourcing_unit_cost ?? 0) }]
              : [];
        const shortage = Math.max(0, Number(row.shortage_qty || 0));
        map[row.plant_id] = {
            enabled: savedSources.length > 0 || shortage > 0,
            splits: savedSources.length > 0
                ? savedSources.map((src) => ({
                    supplier_id: src.supplier_id,
                    quantity: Number(src.quantity || 0),
                    unit_cost: Number(src.unit_cost ?? 0),
                }))
                : [createDefaultSplit(shortage > 0 ? shortage : Number(row.needed_qty || 0), row.own_cost_price)],
        };
    }
    return map;
};

const toggleTripExpanded = (trip) => {
    if (expandedTripId.value === trip.id) {
        expandedTripId.value = null;
        return;
    }
    expandedTripId.value = trip.id;
    tripSourcingDrafts.value[trip.id] = createDraftFromTrip(trip);
};

const saveTripSourcing = async (trip) => {
    const draftMap = tripSourcingDrafts.value[trip.id] ?? {};
    const payload = buildSourcingPayload(draftMap, trip.load_sheet ?? []);

    const ok = await confirmAction({
        title: `Save Supplier Sourcing for Trip #${trip.id}?`,
        message: `Update external supplier purchases (${payload.length} plant variety(ies)) and recalculate trip cost?`,
        confirmText: 'Save Sourcing',
        cancelText: 'Cancel',
    });
    if (!ok) return;

    savingSourcingTripId.value = trip.id;
    router.put(
        `/deliveries/${trip.id}/sourcing`,
        { sourcing: payload },
        {
            preserveScroll: true,
            onSuccess: () => {
                const updated = props.deliveries.find((d) => d.id === trip.id);
                if (updated) {
                    tripSourcingDrafts.value[trip.id] = createDraftFromTrip(updated);
                }
            },
            onFinish: () => {
                savingSourcingTripId.value = null;
            },
        },
    );
};

const openCompleteModal = (trip) => {
    completeModalTrip.value = trip;
    completePersonnelId.value = trip.personnel_id ?? '';
    completeDriverFee.value = Number(trip.driver_fee || 0) > 0 ? Number(trip.driver_fee) : '';
    if (Array.isArray(trip.expenses) && trip.expenses.length > 0) {
        completeExpenses.value = trip.expenses.map((e) => ({
            expense_category_id: String(e.expense_category_id),
            amount: String(e.amount),
            description: e.description ?? '',
        }));
    } else if (Number(trip.other_expenses || 0) > 0) {
        completeExpenses.value = [
            {
                expense_category_id: getFallbackOtherCategoryId(),
                amount: String(trip.other_expenses),
                description: 'Trip expense',
            },
        ];
    } else {
        completeExpenses.value = [];
    }
    completeDate.value = trip.delivery_date ?? new Date().toISOString().slice(0, 10);
    completeSourcingDraft.value = createDraftFromTrip(trip);
    showAdjustDelivered.value = false;
    completeSkipStockDeduction.value = false;
    completeModalError.value = '';

    const draft = {};
    for (const ord of trip.orders ?? []) {
        for (const item of ord.items ?? []) {
            draft[item.id] = Number(item.remaining_quantity ?? item.quantity ?? 0);
        }
    }
    completeDeliveredDraft.value = draft;
};

const completeDeliveryStats = computed(() => {
    if (!completeModalTrip.value) {
        return { totalRemaining: 0, totalDelivering: 0, forgotten: 0 };
    }
    let totalRemaining = 0;
    let totalDelivering = 0;
    for (const ord of completeModalTrip.value.orders ?? []) {
        for (const item of ord.items ?? []) {
            const rem = Number(item.remaining_quantity ?? item.quantity ?? 0);
            const deliv = Math.max(0, Math.min(rem, Number(completeDeliveredDraft.value[item.id] ?? rem)));
            totalRemaining += rem;
            totalDelivering += deliv;
        }
    }
    return {
        totalRemaining,
        totalDelivering,
        forgotten: Math.max(0, totalRemaining - totalDelivering),
    };
});

const toggleOrderDelivered = (ord, checked) => {
    for (const item of ord.items ?? []) {
        completeDeliveredDraft.value[item.id] = checked
            ? Number(item.remaining_quantity ?? item.quantity ?? 0)
            : 0;
    }
};

const isOrderCheckedInComplete = (ord) =>
    (ord.items ?? []).some((item) => Number(completeDeliveredDraft.value[item.id] ?? 0) > 0);

const completeDeliveringByPlant = computed(() => {
    const map = new Map();
    if (!completeModalTrip.value) return map;
    for (const ord of completeModalTrip.value.orders ?? []) {
        const isAlreadyDelivered = ord.status === 'delivered';
        for (const item of ord.items ?? []) {
            const rem = Number(item.remaining_quantity ?? item.quantity ?? 0);
            const deliv = Math.max(0, Math.min(rem, Number(completeDeliveredDraft.value[item.id] ?? rem)));
            const pid = Number(item.plant_id);
            if (!map.has(pid)) {
                map.set(pid, { delivering: 0, freshDelivering: 0 });
            }
            map.get(pid).delivering += deliv;
            if (!isAlreadyDelivered) {
                map.get(pid).freshDelivering += deliv;
            }
        }
    }
    return map;
});

const completeModalRows = computed(() => {
    if (!completeModalTrip.value) return [];
    return (completeModalTrip.value.load_sheet ?? [])
        .map((row) => {
            const counts = completeDeliveringByPlant.value.get(Number(row.plant_id)) ?? {
                delivering: Number(row.needed_qty || 0),
                freshDelivering: Number(row.needed_qty || 0),
            };
            const stock = Math.max(0, Number(row.current_stock ?? 0));
            const liveShortage = Math.max(0, counts.freshDelivering - stock);
            const sourced = getDraftSourcedQty(completeSourcingDraft.value[row.plant_id], counts.delivering);
            const unresolved = Math.max(0, counts.freshDelivering - stock - sourced);
            return {
                ...row,
                delivering_qty: counts.delivering,
                fresh_delivering_qty: counts.freshDelivering,
                live_shortage_qty: liveShortage,
                live_sourced_qty: sourced,
                unresolved_qty: unresolved,
            };
        })
        .filter((row) => {
            const draft = completeSourcingDraft.value[row.plant_id];
            return row.live_shortage_qty > 0 || (row.delivering_qty > 0 && Boolean(draft?.enabled));
        });
});

const completeUnresolvedShortages = computed(() =>
    completeModalRows.value.filter((row) => row.unresolved_qty > 0),
);

const completeBlockedByShortages = computed(
    () => !completeSkipStockDeduction.value && completeUnresolvedShortages.value.length > 0,
);

const submitCompleteTrip = async () => {
    if (!completeModalTrip.value) return;
    if (completeBlockedByShortages.value || completeDeliveryStats.value.totalDelivering <= 0) return;

    completeModalError.value = '';
    const trip = completeModalTrip.value;
    const effectiveLoadList = (trip.load_sheet ?? []).map((row) => ({
        ...row,
        needed_qty: completeDeliveringByPlant.value.get(Number(row.plant_id))?.delivering ?? Number(row.needed_qty || 0),
    }));
    const sourcingPayload = buildSourcingPayload(completeSourcingDraft.value, effectiveLoadList);
    const deliveredItemsPayload = [];
    for (const ord of trip.orders ?? []) {
        for (const item of ord.items ?? []) {
            const rem = Number(item.remaining_quantity ?? item.quantity ?? 0);
            deliveredItemsPayload.push({
                order_item_id: item.id,
                quantity: Math.max(0, Math.min(rem, Number(completeDeliveredDraft.value[item.id] ?? rem))),
            });
        }
    }
    const { forgotten, totalDelivering, totalRemaining } = completeDeliveryStats.value;
    const isSkipStock = Boolean(completeSkipStockDeduction.value);

    const ok = await confirmAction({
        title: `Complete Delivery #${trip.id}?`,
        message: forgotten > 0
            ? `Record ${totalDelivering} of ${totalRemaining} remaining plants delivered (${forgotten} forgotten)?`
            : `Mark all ${trip.orders_count} order(s) in ${trip.area} as Delivered?`,
        detail: isSkipStock
            ? 'Past delivery mode: current nursery stock will stay unchanged while trip totals and supplier costs are finalized.'
            : forgotten > 0
                ? 'Forgotten plants will stay undelivered on each order (Partially Delivered) so they re-appear in your Delivery Planner for the next trip.'
                : 'Own nursery stock will now be deducted (excluding supplier-bought units) and trip totals finalized.',
        confirmText: 'Proceed',
        cancelText: 'No',
        variant: 'warning',
    });
    if (!ok) return;

    const completeExpensesPayload = buildExpensePayload(completeExpenses.value);
    completingId.value = trip.id;
    router.post(
        `/deliveries/${trip.id}/complete`,
        {
            personnel_id: completePersonnelId.value || null,
            driver_fee: completeDriverFee.value === '' || completeDriverFee.value === null ? 0 : Math.max(0, Number(completeDriverFee.value)),
            other_expenses: completeOtherExpensesTotal.value,
            expenses: completeExpensesPayload,
            delivery_date: completeDate.value || null,
            skip_stock_deduction: isSkipStock,
            delivered_items: deliveredItemsPayload,
            sourcing: sourcingPayload,
        },
        {
            preserveScroll: true,
            onSuccess: () => {
                completeModalTrip.value = null;
                completeModalError.value = '';
            },
            onError: (errors) => {
                completeModalError.value =
                    Object.values(errors ?? {}).flat().find(Boolean) ||
                    'Could not complete this delivery. Please resolve any short-stock suppliers first.';
            },
            onFinish: () => {
                completingId.value = null;
            },
        },
    );
};

const deleteTrip = async (trip) => {
    const ok = await confirmAction({
        title: `Delete Schedule #${trip.id}?`,
        message: `Remove ${trip.area} (${trip.delivery_date}) delivery schedule?`,
        detail: 'Linked orders will NOT be deleted—they will simply be unlinked from this trip.',
        confirmText: 'Proceed',
        cancelText: 'No',
        variant: 'destructive',
    });
    if (!ok) return;

    router.delete(`/deliveries/${trip.id}`, { preserveScroll: true });
};

const formatCurrency = (value) =>
    new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value || 0));
</script>

<template>
    <div class="space-y-6">
        <div :class="['space-y-6', summaryModalTrip ? 'print:hidden' : '']">
        <!-- Planner Card -->
        <Card>
            <template #header>
                <div class="flex flex-wrap items-center justify-between gap-2.5 sm:gap-4">
                    <div class="flex items-center gap-2 sm:gap-3">
                        <div class="p-1.5 sm:p-2 rounded-xl bg-primary/15 text-primary shrink-0">
                            <Truck class="w-4 h-4 sm:w-5 sm:h-5" />
                        </div>
                        <div>
                            <h2 class="text-sm sm:text-base font-bold text-base-content">Delivery Trip Planner &amp; Backfill</h2>
                            <p class="hidden sm:block text-xs sm:text-sm text-base-content/75">
                                Pick an area to group Waiting Delivery orders &amp; nearby Will Order follow-ups onto one truck
                            </p>
                        </div>
                    </div>

                    <div class="flex flex-col sm:items-end gap-1.5 w-full sm:w-auto">
                        <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2 w-full sm:w-auto">
                            <div class="flex items-center gap-2 w-full sm:w-auto">
                                <span class="inline-flex items-center gap-1 text-xs font-bold uppercase tracking-wider text-primary shrink-0">
                                    <MapPin class="w-4 h-4" />
                                    Area
                                </span>
                                <select
                                    :value="selectedArea"
                                    class="select select-sm sm:select-md bg-white dark:bg-base-100 border-primary/40 text-sm font-bold text-slate-900 dark:text-base-content shadow-xs w-full sm:w-auto sm:min-w-68"
                                    aria-label="Delivery Area"
                                    @change="switchArea($event.target.value)"
                                >
                                    <option value="__all__">
                                        All Areas ({{ areaCandidateStats.__all__?.ready ?? 0 }} ready ·
                                        {{ areaCandidateStats.__all__?.followUp ?? 0 }} lead)
                                    </option>
                                    <option v-for="area in areas" :key="area" :value="area">
                                        {{ area }} ({{ areaCandidateStats[area]?.ready ?? 0 }} ready ·
                                        {{ areaCandidateStats[area]?.followUp ?? 0 }} lead)
                                    </option>
                                </select>
                            </div>

                            <label class="input input-sm sm:input-md bg-white dark:bg-base-100 border-primary/35 flex items-center gap-2 w-full sm:w-64">
                                <Search class="w-4 h-4 text-base-content/50 shrink-0" />
                                <input
                                    v-model="plannerSearch"
                                    type="search"
                                    placeholder="Search customer, city (e.g. Gubat)..."
                                    class="grow min-w-0 text-xs sm:text-sm"
                                />
                                <button
                                    v-if="plannerSearch"
                                    type="button"
                                    class="btn btn-ghost btn-xs btn-square"
                                    aria-label="Clear search"
                                    @click="plannerSearch = ''"
                                >
                                    <X class="w-3.5 h-3.5" />
                                </button>
                            </label>
                        </div>
                        <p
                            v-if="selectedArea === 'Camarines Sur (Partido)'"
                            class="text-xs font-medium text-amber-800 dark:text-amber-300"
                        >
                            Partido subgroup (Goa, Tigaon, San Jose, Tinambac, Lagonoy, Caramoan, etc.) — separated due to travel distance.
                        </p>
                    </div>
                </div>
            </template>

            <div class="space-y-3 lg:space-y-5">
                <!-- Mobile Collapsible Trip Details & Filters Bar -->
                <button
                    type="button"
                    class="lg:hidden w-full flex items-center justify-between gap-2 px-3 py-2 rounded-box border border-primary/25 bg-base-200/60 text-left text-xs transition-colors"
                    @click="showMobileTripDetails = !showMobileTripDetails"
                >
                    <span class="min-w-0 truncate text-base-content/85 font-medium">
                        {{ mobileTripDetailsSummary }}
                    </span>
                    <span class="inline-flex items-center gap-1 font-semibold text-primary shrink-0">
                        {{ showMobileTripDetails ? 'Hide' : 'Trip Details' }}
                        <ChevronDown :class="['w-3.5 h-3.5 transition-transform', showMobileTripDetails ? 'rotate-180' : '']" />
                    </span>
                </button>

                <!-- Schedule Controls -->
                <div :class="showMobileTripDetails ? 'grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-2.5 lg:gap-3 bg-slate-50 dark:bg-base-200/60 border border-slate-200 dark:border-primary/20 rounded-box p-3 lg:p-4' : 'hidden lg:grid lg:grid-cols-5 gap-3 bg-slate-50 dark:bg-base-200/60 border border-slate-200 dark:border-primary/20 rounded-box p-4'">
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-bold text-slate-700 dark:text-base-content/85">Route / Area Label</legend>
                        <Input
                            v-model="customTripArea"
                            :placeholder="`Auto: ${resolvedTripArea}`"
                            class="input-sm bg-white dark:bg-base-100 border-slate-300 dark:border-primary/30 text-slate-900 dark:text-base-content font-medium"
                        />
                    </fieldset>

                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-bold text-slate-700 dark:text-base-content/85">Delivery Date</legend>
                        <Input v-model="deliveryDate" type="date" class="input-sm bg-white dark:bg-base-100 border-slate-300 dark:border-primary/30 text-slate-900 dark:text-base-content font-medium" />
                    </fieldset>

                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-bold text-slate-700 dark:text-base-content/85">Trip Mode</legend>
                        <select
                            v-model="deliveryMode"
                            class="select select-sm w-full bg-white dark:bg-base-100 border-slate-300 dark:border-primary/30 text-slate-900 dark:text-base-content font-medium"
                            @change="onModeChange"
                        >
                            <option value="scheduled">Schedule Upcoming Delivery</option>
                            <option value="completed">Log Completed / Past Backfill</option>
                        </select>
                    </fieldset>

                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-bold text-slate-700 dark:text-base-content/85">Driver</legend>
                        <select v-model="selectedPersonnelId" class="select select-sm w-full bg-white dark:bg-base-100 border-slate-300 dark:border-primary/30 text-slate-900 dark:text-base-content font-medium">
                            <option value="">Assign later</option>
                            <optgroup v-if="driverPersonnel.length > 0" label="Drivers">
                                <option v-for="person in driverPersonnel" :key="person.id" :value="person.id">
                                    {{ person.name }} ({{ formatCurrency(person.default_trip_fee || 1000) }})
                                </option>
                            </optgroup>
                            <optgroup v-if="otherPersonnel.length > 0" label="Other Staff / Family">
                                <option v-for="person in otherPersonnel" :key="person.id" :value="person.id">
                                    {{ person.name }}
                                </option>
                            </optgroup>
                        </select>
                    </fieldset>

                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-bold text-slate-700 dark:text-base-content/85">Driver Fee (₱ · optional)</legend>
                        <Input v-model="driverFee" type="number" step="50" min="0" placeholder="TBD (set on delivery)" class="input-sm bg-white dark:bg-base-100 border-slate-300 dark:border-primary/30 text-slate-900 dark:text-base-content font-medium" />
                    </fieldset>

                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-bold text-slate-700 dark:text-base-content/85">Trip Notes</legend>
                        <Input v-model="notes" placeholder="e.g. Route Legazpi–Daraga van..." class="input-sm bg-white dark:bg-base-100 border-slate-300 dark:border-primary/30 text-slate-900 dark:text-base-content" />
                    </fieldset>
                </div>

                <!-- Categorized Trip Expenses -->
                <div :class="showMobileTripDetails ? 'block' : 'hidden lg:block'">
                    <TripExpensesEditor
                        v-model="plannerExpenses"
                        :categories="expenseCategories"
                        title="Trip Expenses (Fuel, Food, Toll, etc.)"
                    />
                </div>

                <!-- Helper Filter Checkboxes -->
                <div :class="showMobileTripDetails ? 'flex flex-wrap items-center gap-3 sm:gap-5 text-xs sm:text-sm font-medium text-base-content/85 px-1' : 'hidden lg:flex flex-wrap items-center gap-5 text-xs sm:text-sm font-medium text-base-content/85 px-1'">
                    <label class="inline-flex items-center gap-2 cursor-pointer">
                        <input v-model="includeNaOrders" type="checkbox" class="checkbox checkbox-sm checkbox-primary" />
                        <span>Also show N/A address orders</span>
                    </label>
                    <label class="inline-flex items-center gap-2 cursor-pointer">
                        <input v-model="includeDeliveredOrders" type="checkbox" class="checkbox checkbox-sm checkbox-primary" />
                        <span>Include unbatched Delivered orders (historical backfill)</span>
                    </label>
                    <label class="inline-flex items-center gap-2 cursor-pointer">
                        <input v-model="includePickupOrders" type="checkbox" class="checkbox checkbox-sm checkbox-primary" />
                        <span>Include Will Pickup orders</span>
                    </label>
                </div>

                <!-- Two-Column Workspace -->
                <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
                    <!-- Left: Area-Suggested Orders Grouped by Municipality -->
                    <div class="lg:col-span-7 space-y-4">
                        <div
                            v-for="bucket in orderBuckets"
                            :key="bucket.key"
                            class="rounded-box border border-slate-200 dark:border-primary/25 bg-white dark:bg-base-100 shadow-xs overflow-hidden"
                        >
                            <div
                                :class="[
                                    'px-4 py-3 border-b flex flex-wrap items-center justify-between gap-2',
                                    bucket.headerClass,
                                ]"
                            >
                                <div>
                                    <div class="flex items-center gap-2">
                                        <span class="text-sm font-bold text-slate-900 dark:text-base-content">
                                            {{ bucket.title }}
                                        </span>
                                        <Badge :variant="bucket.badgeVariant">{{ bucket.orders.length }}</Badge>
                                    </div>
                                    <p class="text-xs text-slate-700 dark:text-base-content/75 mt-0.5">{{ bucket.subtitle }}</p>
                                </div>
                                <button
                                    v-if="bucket.orders.length > 0"
                                    type="button"
                                    class="btn btn-xs btn-outline btn-primary"
                                    @click="selectMany(bucket.orders, !allInGroupSelected(bucket.orders))"
                                >
                                    {{ allInGroupSelected(bucket.orders) ? 'Unselect All' : 'Select All' }}
                                </button>
                            </div>

                            <div v-if="bucket.groups.length === 0" class="px-4 py-8 text-center text-sm text-base-content/60">
                                No {{ bucket.title.toLowerCase() }} orders found for {{ selectedArea }}.
                            </div>

                            <div v-else class="divide-y divide-slate-200 dark:divide-base-200 max-h-[460px] overflow-y-auto">
                                <div v-for="group in bucket.groups" :key="group.municipality" class="p-3.5 space-y-2.5">
                                    <div class="flex items-center justify-between gap-2 px-3 py-1.5 rounded-lg bg-slate-100 dark:bg-base-200/80">
                                        <div class="inline-flex items-center gap-1.5 text-xs sm:text-sm font-bold text-primary">
                                            <MapPin class="w-4 h-4 shrink-0" />
                                            <span>{{ group.municipality }}</span>
                                            <span class="text-slate-500 dark:text-base-content/60 font-semibold">({{ group.orders.length }})</span>
                                        </div>
                                        <button
                                            type="button"
                                            class="text-xs font-bold text-primary hover:underline cursor-pointer"
                                            @click="selectMany(group.orders, !allInGroupSelected(group.orders))"
                                        >
                                            {{ allInGroupSelected(group.orders) ? 'Clear town' : 'Select town' }}
                                        </button>
                                    </div>

                                    <div class="space-y-2">
                                        <div
                                            v-for="ord in group.orders"
                                            :key="ord.id"
                                            :class="[
                                                'rounded-xl border p-3 transition-all flex flex-wrap sm:flex-nowrap items-center gap-2.5 sm:gap-3 cursor-pointer shadow-2xs',
                                                selectedSet.has(ord.id)
                                                    ? 'border-primary bg-emerald-50/75 dark:bg-primary/15 ring-1 ring-primary/40'
                                                    : 'border-slate-200 dark:border-base-300 bg-white dark:bg-base-100 hover:border-primary/50 hover:shadow-xs',
                                            ]"
                                            @click="toggleOrderSelection(ord.id)"
                                        >
                                            <input
                                                type="checkbox"
                                                class="checkbox checkbox-sm checkbox-primary shrink-0"
                                                :checked="selectedSet.has(ord.id)"
                                                @click.stop="toggleOrderSelection(ord.id)"
                                            />
                                            <div class="min-w-0 flex-1">
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <span class="text-sm font-bold text-slate-900 dark:text-base-content">
                                                        #{{ ord.id }} · {{ ord.customer_name }}
                                                    </span>
                                                    <span v-if="ord.customer_real_name" class="text-xs font-medium text-base-content/70">
                                                        ({{ ord.customer_real_name }})
                                                    </span>
                                                    <span v-if="ord.status === 'partially_delivered'" class="badge badge-warning badge-xs font-bold">
                                                        Partially Delivered · {{ ord.remaining_qty }}/{{ ord.total_qty }} left
                                                    </span>
                                                    <span v-if="!ord.ordered_at || ord.ordered_at === 'N/A'" class="badge badge-ghost badge-xs font-semibold">
                                                        Date: N/A
                                                    </span>
                                                </div>
                                                <div class="text-xs text-slate-600 dark:text-base-content/75 truncate mt-0.5">
                                                    {{ ord.customer_address || 'No address' }}
                                                    <span v-if="ord.customer_landmark" class="text-slate-600 dark:text-base-content/70">
                                                        · Landmark: {{ ord.customer_landmark }}
                                                    </span>
                                                    <span class="text-slate-500 dark:text-base-content/60 font-medium">
                                                        · {{ ord.items.length }} line(s) · {{ ord.items.reduce((s, i) => s + Number(i.remaining_quantity ?? i.quantity), 0) }} plant(s)
                                                    </span>
                                                </div>
                                            </div>
                                            <div class="flex items-center gap-2 shrink-0">
                                                <div class="text-right whitespace-nowrap mr-1">
                                                    <div class="text-sm font-bold text-slate-900 dark:text-base-content">
                                                        {{ formatCurrency(ord.net_total) }}
                                                    </div>
                                                    <div class="text-xs font-semibold text-emerald-700 dark:text-primary">
                                                        Profit {{ formatCurrency(ord.net_profit) }}
                                                    </div>
                                                </div>
                                                <button
                                                    v-if="bucket.allowCopyPhone && ord.customer_contact"
                                                    type="button"
                                                    class="btn btn-xs btn-outline border-primary/40 text-xs font-semibold gap-1"
                                                    :title="`Copy ${ord.customer_contact}`"
                                                    @click.stop="copyPhone(ord)"
                                                >
                                                    <Check v-if="copiedOrderId === ord.id" class="w-3.5 h-3.5 text-success" />
                                                    <ClipboardCopy v-else class="w-3.5 h-3.5" />
                                                    <span>{{ copiedOrderId === ord.id ? 'Copied' : ord.customer_contact }}</span>
                                                </button>
                                                <Button
                                                    size="xs"
                                                    variant="ghost"
                                                    title="View Order / Invoice"
                                                    class="text-slate-600 dark:text-base-content/75 hover:text-primary"
                                                    @click.stop="emit('open-receipt', ord)"
                                                >
                                                    <Receipt class="w-4 h-4" />
                                                </Button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Right: Sticky Live Truck Packing List & Save Action -->
                    <div class="lg:col-span-5 lg:sticky lg:top-24 rounded-box border border-primary/30 bg-white dark:bg-base-100 shadow-md overflow-hidden">
                        <div class="px-5 py-4 bg-primary text-primary-content dark:bg-neutral dark:text-neutral-content dark:border-b dark:border-primary/25">
                            <div class="flex items-center justify-between">
                                <span class="text-sm font-bold uppercase tracking-wider">Truck Load Sheet</span>
                                <span class="badge badge-sm bg-primary-content text-primary dark:bg-primary dark:text-primary-content font-bold border-none">
                                    {{ selectedOrders.length }} order(s)
                                </span>
                            </div>
                            <div class="mt-3 grid grid-cols-3 gap-3">
                                <div>
                                    <div class="opacity-85 text-xs uppercase font-semibold">Total Plants</div>
                                    <div class="text-lg font-extrabold">{{ loadSummary.totalPlants }}</div>
                                </div>
                                <div>
                                    <div class="opacity-85 text-xs uppercase font-semibold">Revenue</div>
                                    <div class="text-lg font-extrabold">{{ formatCurrency(loadSummary.totalRevenue) }}</div>
                                </div>
                                <div>
                                    <div class="opacity-85 text-xs uppercase font-semibold">Est. Net Profit</div>
                                    <div class="text-lg font-extrabold">{{ formatCurrency(loadSummary.netProfit) }}</div>
                                </div>
                            </div>
                            <div
                                v-if="loadSummary.deliveryCosts > 0"
                                class="mt-2 pt-2 border-t border-primary-content/20 dark:border-primary/25 flex flex-wrap items-center justify-between gap-2 text-[11px] opacity-90"
                            >
                                <span>
                                    Driver + Trip Exp: <strong>-{{ formatCurrency(loadSummary.deliveryCosts) }}</strong>
                                </span>
                            </div>
                        </div>

                        <div class="p-4 space-y-3.5">
                            <div
                                v-if="loadSummary.shortageCount > 0"
                                role="alert"
                                class="alert alert-warning alert-soft py-2.5 px-3.5 text-xs font-medium"
                            >
                                <AlertTriangle class="w-4 h-4 shrink-0" />
                                <span>
                                    {{ loadSummary.shortageCount }} plant variety(ies) exceed current nursery stock — select a supplier below to source lacking plants.
                                </span>
                            </div>

                            <div v-if="loadSummary.loadList.length === 0" class="py-10 text-center text-sm text-base-content/60">
                                Check orders on the left to build your consolidated plant load list.
                            </div>

                            <div v-else class="max-h-96 overflow-y-auto border border-base-300 rounded-box divide-y divide-base-300 bg-base-100">
                                <div v-for="row in loadSummary.loadList" :key="row.plant_id" class="p-3 space-y-2">
                                    <div class="flex items-center justify-between gap-2">
                                        <div class="min-w-0">
                                            <div class="text-sm font-semibold text-base-content truncate">{{ row.plant_name }}</div>
                                            <div class="text-xs text-base-content/70 flex flex-wrap items-center gap-2">
                                                <span>Need <strong class="text-primary">{{ row.needed_qty }}</strong></span>
                                                <span>·</span>
                                                <span :class="row.shortage_qty > 0 ? 'text-error font-bold' : ''">
                                                    In Stock {{ row.stock_quantity }}
                                                </span>
                                                <span v-if="row.shortage_qty > 0" class="badge badge-error badge-xs font-bold">
                                                    Short -{{ row.shortage_qty }}
                                                </span>
                                            </div>
                                        </div>

                                        <button
                                            type="button"
                                            :class="[
                                                'btn btn-xs shrink-0 gap-1',
                                                plannerSourcing[row.plant_id]?.enabled ? 'btn-warning' : 'btn-ghost bg-base-200',
                                            ]"
                                            @click="togglePlannerSourcing(row)"
                                        >
                                            <Store class="w-3 h-3" />
                                            {{ plannerSourcing[row.plant_id]?.enabled ? 'Sourcing' : 'Buy Outside' }}
                                        </button>
                                    </div>

                                    <div
                                        v-if="plannerSourcing[row.plant_id]?.enabled"
                                        class="rounded-box bg-base-200 p-2.5 space-y-2"
                                    >
                                        <div
                                            v-for="(split, sIdx) in plannerSourcing[row.plant_id].splits"
                                            :key="sIdx"
                                            class="grid grid-cols-12 gap-2 items-end"
                                        >
                                            <div class="col-span-3">
                                                <label v-if="sIdx === 0" class="block text-[10px] font-semibold uppercase text-base-content/70 mb-0.5">Buy Qty</label>
                                                <input
                                                    v-model.number="split.quantity"
                                                    type="number"
                                                    min="1"
                                                    :max="row.needed_qty"
                                                    class="input input-xs w-full bg-base-100 border-primary/35 font-semibold"
                                                />
                                            </div>
                                            <div :class="plannerSourcing[row.plant_id].splits.length > 1 ? 'col-span-5' : 'col-span-6'">
                                                <label v-if="sIdx === 0" class="block text-[10px] font-semibold uppercase text-base-content/70 mb-0.5">Supplier</label>
                                                <select
                                                    v-model="split.supplier_id"
                                                    class="select select-xs w-full bg-base-100 border-primary/35"
                                                    @change="onSplitSupplierChange(split, row.plant_id, row.own_cost_price)"
                                                >
                                                    <option value="">Select supplier...</option>
                                                    <option v-for="s in suppliers" :key="s.id" :value="s.id">
                                                        {{ formatSupplierOption(s, row.plant_id) }}
                                                    </option>
                                                </select>
                                            </div>
                                            <div class="col-span-3">
                                                <label v-if="sIdx === 0" class="block text-[10px] font-semibold uppercase text-base-content/70 mb-0.5">Unit ₱</label>
                                                <input
                                                    v-model.number="split.unit_cost"
                                                    type="number"
                                                    step="0.01"
                                                    min="0"
                                                    class="input input-xs w-full bg-base-100 border-primary/35"
                                                />
                                            </div>
                                            <div v-if="plannerSourcing[row.plant_id].splits.length > 1" class="col-span-1 flex justify-end">
                                                <button
                                                    type="button"
                                                    class="btn btn-ghost btn-xs btn-square text-error"
                                                    title="Remove supplier split"
                                                    @click="removeSupplierSplit(plannerSourcing[row.plant_id], sIdx)"
                                                >
                                                    <X class="w-3.5 h-3.5" />
                                                </button>
                                            </div>
                                        </div>

                                        <div class="flex flex-wrap items-center justify-between gap-2 pt-1 border-t border-base-300/70 text-[11px]">
                                            <span class="text-base-content/70">
                                                Own Stock: <strong class="text-base-content">{{ Math.max(0, row.needed_qty - getDraftSourcedQty(plannerSourcing[row.plant_id], row.needed_qty)) }}</strong>
                                                · Sourced: <strong class="text-warning">{{ getDraftSourcedQty(plannerSourcing[row.plant_id], row.needed_qty) }}</strong> / {{ row.needed_qty }}
                                                <span v-if="getDraftRawSplitTotal(plannerSourcing[row.plant_id]) > row.needed_qty" class="ml-1 text-error font-semibold">
                                                    (capped at {{ row.needed_qty }})
                                                </span>
                                            </span>
                                            <button
                                                v-if="getDraftSourcedQty(plannerSourcing[row.plant_id], row.needed_qty) < row.needed_qty"
                                                type="button"
                                                class="btn btn-ghost btn-xs text-primary gap-1 h-6 min-h-6 px-1.5"
                                                @click="addSupplierSplit(plannerSourcing[row.plant_id], row)"
                                            >
                                                <Plus class="w-3 h-3" />
                                                Split supplier
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div
                                v-if="loadSummary.totalSourcingCost > 0"
                                class="flex items-center justify-between rounded-box bg-base-200 px-3 py-2 text-xs"
                            >
                                <span class="font-medium text-base-content/80">External Supplier Purchases</span>
                                <span class="font-bold text-warning">{{ formatCurrency(loadSummary.totalSourcingCost) }}</span>
                            </div>

                            <div
                                v-if="plannerError"
                                role="alert"
                                class="alert alert-error alert-soft py-2 text-xs"
                            >
                                <AlertTriangle class="w-4 h-4 shrink-0" />
                                <span>{{ plannerError }}</span>
                            </div>

                            <label
                                v-if="deliveryMode === 'completed'"
                                class="flex items-start gap-2.5 rounded-box border border-primary/30 bg-primary/5 px-3 py-2.5 cursor-pointer"
                            >
                                <input
                                    v-model="skipStockDeduction"
                                    type="checkbox"
                                    class="checkbox checkbox-primary checkbox-sm mt-0.5 shrink-0"
                                />
                                <span class="text-xs leading-snug">
                                    <span class="block font-semibold text-base-content">Past delivery (already happened — keep current stock unchanged)</span>
                                    <span class="block text-[11px] text-base-content/70 mt-0.5">
                                        Skip the stock shortage check and don't deduct from today's shelf count. Own-stock plants still record as Own Nursery at their own cost; still assign external suppliers above.
                                    </span>
                                </span>
                            </label>

                            <div
                                v-if="plannerBlockedByShortages"
                                role="alert"
                                class="rounded-box border border-error/45 bg-error/10 px-3 py-2 text-xs text-error flex items-start gap-2"
                            >
                                <AlertTriangle class="w-4 h-4 shrink-0 mt-0.5" />
                                <div>
                                    <div class="font-bold">Resolve short-stock supplier(s) before logging completed</div>
                                    <div class="text-[11px] text-base-content/80 mt-0.5">
                                        Unresolved:
                                        {{ plannerUnresolvedShortages.map((s) => `${s.plant_name} (${s.unresolved_qty} short)`).join(', ') }}.
                                        Assign supplier(s) above, restock first, or schedule as Upcoming instead.
                                    </div>
                                </div>
                            </div>

                            <Button
                                class="w-full"
                                :disabled="submitting || selectedOrders.length === 0 || !deliveryDate || plannerBlockedByShortages"
                                @click="submitDelivery"
                            >
                                <Truck class="w-4 h-4" />
                                {{
                                    submitting
                                        ? 'Saving...'
                                        : deliveryMode === 'completed'
                                          ? 'Log Completed Delivery'
                                          : 'Schedule Delivery'
                                }}
                            </Button>
                        </div>
                    </div>
                </div>
            </div>
        </Card>

        <!-- Saved Delivery Trips History -->
        <Card>
            <template #header>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 class="text-base font-bold text-base-content">Scheduled &amp; Completed Deliveries</h2>
                        <p class="text-xs sm:text-sm text-base-content/70">{{ deliveries.length }} recorded delivery trip(s)</p>
                    </div>
                </div>
            </template>

            <div v-if="deliveries.length === 0" class="py-10 text-center text-sm text-base-content/60">
                No delivery trips recorded yet. Use the planner above to schedule a trip or backfill past deliveries.
            </div>

            <div v-else class="space-y-3">
                <div
                    v-for="trip in deliveries"
                    :key="trip.id"
                    :class="[
                        'rounded-box border border-slate-200 dark:border-primary/25 border-l-4 bg-white dark:bg-base-100 shadow-xs overflow-hidden',
                        trip.status === 'completed' ? 'border-l-emerald-600' : 'border-l-amber-500',
                    ]"
                >
                    <div
                        class="px-4 py-3.5 flex flex-wrap items-center justify-between gap-3 cursor-pointer hover:bg-base-200/60 transition-colors"
                        @click="toggleTripExpanded(trip)"
                    >
                        <div class="flex flex-wrap items-center gap-3 min-w-0">
                            <ChevronDown
                                :class="[
                                    'w-4 h-4 text-slate-500 dark:text-base-content/65 transition-transform duration-200 shrink-0',
                                    expandedTripId === trip.id ? 'rotate-180 text-primary' : '',
                                ]"
                            />
                            <div>
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-bold text-base text-slate-900 dark:text-base-content">
                                        Trip #{{ trip.id }} · {{ trip.area }}
                                    </span>
                                    <Badge :variant="trip.status === 'completed' ? 'success' : 'warning'">
                                        {{ trip.status === 'completed' ? 'Completed' : 'Scheduled' }}
                                    </Badge>
                                    <span class="inline-flex items-center gap-1 text-xs font-medium text-slate-600 dark:text-base-content/75">
                                        <Calendar class="w-3.5 h-3.5" />
                                        {{ trip.delivery_date }}
                                    </span>
                                </div>
                                <div class="text-xs sm:text-sm text-slate-600 dark:text-base-content/75 mt-0.5 flex flex-wrap items-center gap-2">
                                    <span>{{ trip.orders_count }} order(s) · {{ trip.total_plants }} plants</span>
                                    <span v-if="trip.personnel_name" class="inline-flex items-center gap-1 font-medium">
                                        · <Users class="w-3.5 h-3.5" /> {{ trip.personnel_name }}
                                    </span>
                                    <span v-if="trip.driver_fee > 0" class="font-medium text-warning">
                                        · Driver {{ formatCurrency(trip.driver_fee) }}
                                    </span>
                                    <span v-else-if="trip.status !== 'completed'" class="text-base-content/60 italic">
                                        · Driver fee TBD
                                    </span>
                                    <span v-if="trip.other_expenses > 0" class="font-medium">
                                        · Exp {{ formatCurrency(trip.other_expenses) }}
                                    </span>
                                    <span v-if="trip.notes">· {{ trip.notes }}</span>
                                </div>
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center gap-3" @click.stop>
                            <div class="text-right">
                                <div class="text-sm font-bold text-slate-900 dark:text-base-content">{{ formatCurrency(trip.total_revenue) }}</div>
                                <div class="text-xs font-semibold text-emerald-700 dark:text-primary">
                                    Profit {{ formatCurrency(trip.total_profit) }}
                                </div>
                            </div>

                            <Button
                                size="sm"
                                variant="outline"
                                title="View Delivery Summary & Revenue Breakdown"
                                @click="openSummaryModal(trip)"
                            >
                                <FileSpreadsheet class="w-4 h-4" />
                                <span>Summary</span>
                            </Button>

                            <Button
                                v-if="trip.status !== 'completed'"
                                size="sm"
                                :disabled="completingId === trip.id"
                                @click="openCompleteModal(trip)"
                            >
                                <CheckCircle2 class="w-4 h-4" />
                                Complete Delivery
                            </Button>

                            <Button
                                size="xs"
                                variant="ghost"
                                title="Delete schedule"
                                @click="deleteTrip(trip)"
                            >
                                <Trash2 class="w-4 h-4 text-error" />
                            </Button>
                        </div>
                    </div>

                    <div v-if="expandedTripId === trip.id" class="border-t border-slate-200 dark:border-primary/15 bg-slate-50/70 dark:bg-base-200/40 p-4 space-y-4">
                      <div class="grid grid-cols-1 lg:grid-cols-12 gap-4">
                        <!-- Trip Orders -->
                        <div class="lg:col-span-7 space-y-2">
                            <div class="text-xs font-bold uppercase tracking-wider text-slate-700 dark:text-base-content/80">
                                Orders in This Trip ({{ trip.orders.length }})
                            </div>
                            <div class="space-y-2">
                                <div
                                    v-for="ord in trip.orders"
                                    :key="ord.id"
                                    class="rounded-xl border border-slate-200 dark:border-primary/20 bg-white dark:bg-base-100 px-3.5 py-2.5 flex flex-wrap sm:flex-nowrap items-center justify-between gap-2 shadow-2xs"
                                >
                                    <div class="min-w-0">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span class="text-sm font-bold text-slate-900 dark:text-base-content">#{{ ord.id }} · {{ ord.customer_name }}</span>
                                            <span v-if="ord.customer_real_name" class="text-xs font-medium text-base-content/70">({{ ord.customer_real_name }})</span>
                                            <Badge :variant="ORDER_STATUS_BADGE_VARIANT[ord.status] ?? 'default'">
                                                {{ ORDER_STATUS_LABELS[ord.status] ?? ord.status }}
                                            </Badge>
                                        </div>
                                        <div class="text-xs text-slate-600 dark:text-base-content/75 truncate mt-0.5">
                                            {{ ord.customer_address || 'No address' }}<span v-if="ord.customer_landmark"> · Landmark: {{ ord.customer_landmark }}</span> · {{ ord.ordered_at }}
                                        </div>
                                    </div>
                                    <div class="flex items-center gap-2 shrink-0">
                                        <div class="text-right whitespace-nowrap">
                                            <div class="text-sm font-bold text-slate-900 dark:text-base-content">{{ formatCurrency(ord.net_total) }}</div>
                                            <div class="text-xs font-semibold text-emerald-700 dark:text-primary">Profit {{ formatCurrency(ord.net_profit) }}</div>
                                        </div>
                                        <Button size="xs" variant="ghost" title="View Order / Invoice" @click="emit('open-receipt', ord.full_order ?? ord)">
                                            <Receipt class="w-4 h-4" />
                                        </Button>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Trip Load Sheet & Pre-Delivery Supplier Sourcing -->
                        <div class="lg:col-span-5 space-y-3">
                            <div class="flex items-center justify-between gap-2">
                                <div class="inline-flex items-center gap-1.5 text-xs font-bold uppercase tracking-wider text-base-content/80">
                                    <Package class="w-4 h-4 text-primary" />
                                    Load List &amp; Supplier Sourcing
                                </div>
                                <Button
                                    v-if="trip.status !== 'completed'"
                                    size="xs"
                                    :disabled="savingSourcingTripId === trip.id"
                                    @click="saveTripSourcing(trip)"
                                >
                                    <Save class="w-3.5 h-3.5" />
                                    {{ savingSourcingTripId === trip.id ? 'Saving...' : 'Save Sourcing' }}
                                </Button>
                            </div>

                            <div
                                v-if="trip.status !== 'completed' && tripSourcingDrafts[trip.id]"
                                class="rounded-box border border-base-300 bg-base-100 divide-y divide-base-300 shadow-2xs"
                            >
                                <div
                                    v-for="row in trip.load_sheet"
                                    :key="row.plant_id"
                                    class="p-2.5 space-y-2 text-xs"
                                >
                                    <div class="flex items-center justify-between gap-2">
                                        <div>
                                            <span class="font-semibold text-base-content">{{ row.plant_name }}</span>
                                            <div class="text-[11px] text-base-content/70 flex items-center gap-1.5">
                                                <span>Need <strong>{{ row.needed_qty }}</strong></span>
                                                <span>·</span>
                                                <span :class="row.shortage_qty > 0 ? 'text-error font-semibold' : ''">
                                                    In Stock {{ row.current_stock }}
                                                </span>
                                                <span v-if="row.shortage_qty > 0" class="badge badge-error badge-xs font-bold">
                                                    Short -{{ row.shortage_qty }}
                                                </span>
                                            </div>
                                        </div>

                                        <button
                                            type="button"
                                            :class="[
                                                'btn btn-xs gap-1',
                                                tripSourcingDrafts[trip.id][row.plant_id]?.enabled ? 'btn-warning' : 'btn-ghost bg-base-200',
                                            ]"
                                            @click="tripSourcingDrafts[trip.id][row.plant_id].enabled = !tripSourcingDrafts[trip.id][row.plant_id].enabled"
                                        >
                                            <Store class="w-3 h-3" />
                                            {{ tripSourcingDrafts[trip.id][row.plant_id]?.enabled ? 'Sourcing' : 'Buy Outside' }}
                                        </button>
                                    </div>

                                    <div
                                        v-if="tripSourcingDrafts[trip.id][row.plant_id]?.enabled"
                                        class="rounded-box bg-base-200 p-2 space-y-2"
                                    >
                                        <div
                                            v-for="(split, sIdx) in tripSourcingDrafts[trip.id][row.plant_id].splits"
                                            :key="sIdx"
                                            class="grid grid-cols-12 gap-2 items-end"
                                        >
                                            <div class="col-span-3">
                                                <label v-if="sIdx === 0" class="block text-[10px] font-semibold uppercase text-base-content/70 mb-0.5">Qty</label>
                                                <input
                                                    v-model.number="split.quantity"
                                                    type="number"
                                                    min="1"
                                                    :max="row.needed_qty"
                                                    class="input input-xs w-full bg-base-100 border-primary/35 font-semibold"
                                                />
                                            </div>
                                            <div :class="tripSourcingDrafts[trip.id][row.plant_id].splits.length > 1 ? 'col-span-5' : 'col-span-6'">
                                                <label v-if="sIdx === 0" class="block text-[10px] font-semibold uppercase text-base-content/70 mb-0.5">Supplier</label>
                                                <select
                                                    v-model="split.supplier_id"
                                                    class="select select-xs w-full bg-base-100 border-primary/35"
                                                    @change="onSplitSupplierChange(split, row.plant_id, row.own_cost_price)"
                                                >
                                                    <option value="">Select supplier...</option>
                                                    <option v-for="s in suppliers" :key="s.id" :value="s.id">
                                                        {{ formatSupplierOption(s, row.plant_id) }}
                                                    </option>
                                                </select>
                                            </div>
                                            <div class="col-span-3">
                                                <label v-if="sIdx === 0" class="block text-[10px] font-semibold uppercase text-base-content/70 mb-0.5">Unit ₱</label>
                                                <input
                                                    v-model.number="split.unit_cost"
                                                    type="number"
                                                    step="0.01"
                                                    min="0"
                                                    class="input input-xs w-full bg-base-100 border-primary/35"
                                                />
                                            </div>
                                            <div v-if="tripSourcingDrafts[trip.id][row.plant_id].splits.length > 1" class="col-span-1 flex justify-end">
                                                <button
                                                    type="button"
                                                    class="btn btn-ghost btn-xs btn-square text-error"
                                                    title="Remove supplier split"
                                                    @click="removeSupplierSplit(tripSourcingDrafts[trip.id][row.plant_id], sIdx)"
                                                >
                                                    <X class="w-3.5 h-3.5" />
                                                </button>
                                            </div>
                                        </div>

                                        <div class="flex flex-wrap items-center justify-between gap-2 pt-1 border-t border-base-300/70 text-[11px]">
                                            <span class="text-base-content/70">
                                                Own: <strong class="text-base-content">{{ Math.max(0, row.needed_qty - getDraftSourcedQty(tripSourcingDrafts[trip.id][row.plant_id], row.needed_qty)) }}</strong>
                                                · Sourced: <strong class="text-warning">{{ getDraftSourcedQty(tripSourcingDrafts[trip.id][row.plant_id], row.needed_qty) }}</strong> / {{ row.needed_qty }}
                                                <span v-if="getDraftRawSplitTotal(tripSourcingDrafts[trip.id][row.plant_id]) > row.needed_qty" class="ml-1 text-error font-semibold">
                                                    (capped at {{ row.needed_qty }})
                                                </span>
                                            </span>
                                            <button
                                                v-if="getDraftSourcedQty(tripSourcingDrafts[trip.id][row.plant_id], row.needed_qty) < row.needed_qty"
                                                type="button"
                                                class="btn btn-ghost btn-xs text-primary gap-1 h-6 min-h-6 px-1.5"
                                                @click="addSupplierSplit(tripSourcingDrafts[trip.id][row.plant_id], row)"
                                            >
                                                <Plus class="w-3 h-3" />
                                                Split supplier
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <template v-else>
                                <div class="rounded-box border border-base-300 bg-base-100 p-3 space-y-2 text-xs sm:text-sm shadow-2xs">
                                    <div
                                        v-for="row in trip.load_sheet"
                                        :key="row.plant_id"
                                        class="flex items-center justify-between border-b border-base-200 pb-1.5 last:border-0 last:pb-0"
                                    >
                                        <span class="font-semibold text-base-content">{{ row.plant_name }}</span>
                                        <span class="font-bold text-primary">{{ row.needed_qty }} pcs</span>
                                    </div>
                                </div>

                                <div
                                    v-if="trip.sourcing_items && trip.sourcing_items.length > 0"
                                    class="rounded-box border border-warning/40 bg-warning/10 p-3 space-y-1.5 text-xs"
                                >
                                    <div class="font-bold uppercase tracking-wider text-base-content flex items-center justify-between">
                                        <span class="inline-flex items-center gap-1">
                                            <Store class="w-3.5 h-3.5 text-warning" />
                                            Supplier Purchases
                                        </span>
                                        <span>{{ formatCurrency(trip.total_sourcing_cost) }}</span>
                                    </div>
                                    <div
                                        v-for="src in trip.sourcing_items"
                                        :key="src.id"
                                        class="flex items-center justify-between gap-2 text-base-content/85"
                                    >
                                        <span>{{ src.plant_name }} ({{ src.quantity }} × {{ formatCurrency(src.unit_cost) }}) · <strong>{{ src.supplier_name }}</strong></span>
                                        <span class="font-semibold">{{ formatCurrency(src.line_total) }}</span>
                                    </div>
                                </div>
                            </template>
                        </div>
                      </div>

                      <!-- Delivery Revenue Sheet (By Plant & Source) -->
                      <div
                          v-if="trip.revenue_sheet && trip.revenue_sheet.length > 0"
                          class="rounded-box border border-primary/20 bg-base-100 p-3.5 space-y-3 shadow-2xs"
                      >
                          <div class="flex flex-wrap items-center justify-between gap-2">
                              <div>
                                  <div class="text-xs font-bold uppercase tracking-wider text-base-content/85 flex items-center gap-1.5">
                                      <Receipt class="w-4 h-4 text-primary" />
                                      Delivery Revenue Sheet (Plant × Source)
                                  </div>
                                  <div class="text-[11px] text-base-content/70 mt-0.5">
                                      Plant-level revenue &amp; sub-profit before driver fee &amp; trip expenses
                                  </div>
                              </div>
                              <Button
                                  size="xs"
                                  variant="outline"
                                  @click="openSummaryModal(trip)"
                              >
                                  <FileSpreadsheet class="w-3.5 h-3.5" />
                                  <span>Full Summary</span>
                              </Button>
                          </div>

                          <div class="overflow-x-auto">
                              <table class="table table-zebra table-xs w-full">
                                  <thead>
                                      <tr class="text-[11px] uppercase tracking-wider text-base-content/70">
                                          <th>Plant</th>
                                          <th>Source</th>
                                          <th class="text-center">Subqty</th>
                                          <th class="text-right">QTY</th>
                                          <th class="text-right">Capital</th>
                                          <th class="text-right">Selling Price</th>
                                          <th class="text-right">Total Capital</th>
                                          <th class="text-right">Total Sales</th>
                                          <th class="text-right">Subprofit</th>
                                      </tr>
                                  </thead>
                                  <tbody>
                                      <tr v-for="(sRow, rIdx) in trip.revenue_sheet" :key="`${sRow.plant_id}-${sRow.source_key}-${rIdx}`">
                                          <td class="font-semibold text-base-content">{{ sRow.plant_name }}</td>
                                          <td>
                                              <span
                                                  :class="[
                                                      'badge badge-xs font-semibold',
                                                      sRow.is_own ? 'badge-success badge-soft' : 'badge-warning badge-soft',
                                                  ]"
                                              >
                                                  {{ sRow.source_name }}
                                              </span>
                                          </td>
                                          <td class="text-center text-base-content/75 tabular-nums whitespace-nowrap">{{ sRow.subquantity_label || sRow.qty }}</td>
                                          <td class="text-right font-medium tabular-nums">{{ sRow.qty }}</td>
                                          <td class="text-right text-base-content/80 tabular-nums">{{ formatCurrency(sRow.unit_cost) }}</td>
                                          <td class="text-right text-base-content/80 tabular-nums">{{ formatCurrency(sRow.avg_unit_price) }}</td>
                                          <td class="text-right tabular-nums">{{ formatCurrency(sRow.total_cost) }}</td>
                                          <td class="text-right font-semibold tabular-nums">{{ formatCurrency(sRow.revenue) }}</td>
                                          <td class="text-right font-bold text-primary tabular-nums">{{ formatCurrency(sRow.sub_profit) }}</td>
                                      </tr>
                                  </tbody>
                                  <tfoot v-if="trip.revenue_sheet_totals">
                                      <tr class="bg-base-200/80 font-bold text-base-content">
                                          <td colspan="3" class="text-right uppercase text-[10px] tracking-wider text-base-content/75">Totals</td>
                                          <td class="text-right tabular-nums">{{ trip.revenue_sheet_totals.total_qty }}</td>
                                          <td colspan="2" />
                                          <td class="text-right tabular-nums">{{ formatCurrency(trip.revenue_sheet_totals.total_capital) }}</td>
                                          <td class="text-right tabular-nums">{{ formatCurrency(trip.revenue_sheet_totals.total_sales) }}</td>
                                          <td class="text-right text-primary tabular-nums">{{ formatCurrency(trip.revenue_sheet_totals.total_subprofit) }}</td>
                                      </tr>
                                  </tfoot>
                              </table>
                          </div>

                          <div
                              v-if="trip.source_subtotals && trip.source_subtotals.length > 0"
                              class="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-base-200 text-xs"
                          >
                              <div class="flex flex-wrap items-center gap-2">
                                  <div
                                      v-for="srcSub in trip.source_subtotals"
                                      :key="srcSub.source_key"
                                      class="rounded-btn border border-base-300 bg-base-200/70 px-2.5 py-1 flex items-center gap-2"
                                  >
                                      <span
                                          :class="[
                                              'badge badge-xs font-semibold',
                                              srcSub.is_own ? 'badge-success badge-soft' : 'badge-warning badge-soft',
                                          ]"
                                      >
                                          {{ srcSub.source_name }}
                                      </span>
                                      <span class="text-base-content/80">{{ srcSub.qty }} pcs</span>
                                      <span class="font-semibold">{{ formatCurrency(srcSub.revenue) }}</span>
                                      <span class="font-bold text-primary">(+{{ formatCurrency(srcSub.sub_profit) }})</span>
                                  </div>
                              </div>
                              <div class="text-right text-base-content/80">
                                  Sub-Profit <strong class="text-base-content">{{ formatCurrency(trip.gross_profit_before_delivery) }}</strong>
                                  <template v-if="trip.total_delivery_costs > 0">
                                      · Delivery -<strong class="text-warning">{{ formatCurrency(trip.total_delivery_costs) }}</strong>
                                  </template>
                                  = <strong class="text-primary">{{ formatCurrency(trip.total_profit) }}</strong>
                              </div>
                          </div>
                      </div>
                    </div>
                </div>
            </div>
        </Card>

        <!-- Complete Delivery Modal -->
        <div v-if="completeModalTrip" class="modal modal-open modal-bottom sm:modal-middle">
            <div class="modal-box max-w-lg max-h-[90dvh] overflow-y-auto bg-base-100 text-base-content border border-primary/25 space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="font-display text-base uppercase text-primary">
                        Complete Delivery #{{ completeModalTrip.id }}
                    </h3>
                    <button type="button" class="btn btn-ghost btn-xs btn-square" @click="completeModalTrip = null">
                        <X class="w-4 h-4" />
                    </button>
                </div>

                <p class="text-xs text-base-content/75">
                    This will mark all <strong>{{ completeModalTrip.orders_count }}</strong> order(s) in
                    <strong>{{ completeModalTrip.area }}</strong> as <strong>Delivered</strong>, deduct your own nursery stock, apply blended supplier costs, and record the driver contract fee and trip expenses.
                </p>

                <div v-if="completeModalError" role="alert" class="alert alert-error py-2 text-xs">
                    <AlertTriangle class="w-4 h-4 shrink-0" />
                    <span>{{ completeModalError }}</span>
                </div>

                <div class="space-y-3">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Delivery Date</legend>
                            <Input v-model="completeDate" type="date" class="input-sm" />
                        </fieldset>
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Driver</legend>
                            <select v-model="completePersonnelId" class="select select-sm w-full bg-base-100 border-primary/30">
                                <option value="">None (No driver assigned)</option>
                                <optgroup v-if="driverPersonnel.length > 0" label="Drivers">
                                    <option v-for="person in driverPersonnel" :key="person.id" :value="person.id">
                                        {{ person.name }} ({{ formatCurrency(person.default_trip_fee || 1000) }})
                                    </option>
                                </optgroup>
                                <optgroup v-if="otherPersonnel.length > 0" label="Other Staff / Family">
                                    <option v-for="person in otherPersonnel" :key="person.id" :value="person.id">
                                        {{ person.name }}
                                    </option>
                                </optgroup>
                            </select>
                        </fieldset>
                    </div>
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold flex items-center justify-between w-full">
                            <span>Driver Contract Fee (₱)</span>
                            <button
                                v-if="completeDriverDefaultFee > 0 && (completeDriverFee === '' || Number(completeDriverFee) === 0)"
                                type="button"
                                class="link link-primary text-[11px] font-semibold"
                                @click="completeDriverFee = completeDriverDefaultFee"
                            >
                                Use {{ formatCurrency(completeDriverDefaultFee) }}
                            </button>
                        </legend>
                        <Input v-model="completeDriverFee" type="number" step="50" min="0" placeholder="Enter actual fee" class="input-sm" />
                    </fieldset>

                    <TripExpensesEditor
                        v-model="completeExpenses"
                        :categories="expenseCategories"
                        title="Trip Expenses"
                    />

                    <!-- Partial Delivery / Forgotten Plants Toggle -->
                    <div class="rounded-box border border-primary/25 bg-base-200/60 p-3 space-y-2.5">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="text-xs">
                                <span class="font-bold text-base-content">
                                    Delivering {{ completeDeliveryStats.totalDelivering }} of {{ completeDeliveryStats.totalRemaining }} plant(s)
                                </span>
                                <span v-if="completeDeliveryStats.forgotten > 0" class="badge badge-warning badge-xs font-bold ml-1.5">
                                    {{ completeDeliveryStats.forgotten }} forgotten
                                </span>
                            </div>
                            <button
                                type="button"
                                class="btn btn-xs btn-outline btn-primary"
                                @click="showAdjustDelivered = !showAdjustDelivered"
                            >
                                {{ showAdjustDelivered ? 'Hide Qty Editor' : 'Some plants forgotten? Adjust qty' }}
                            </button>
                        </div>

                        <div v-if="showAdjustDelivered" class="max-h-60 overflow-y-auto space-y-2 pt-1">
                            <div
                                v-for="ord in completeModalTrip.orders"
                                :key="ord.id"
                                class="rounded-box border border-base-300 bg-base-100 p-2.5 space-y-2 text-xs"
                            >
                                <label class="flex items-center justify-between gap-2 cursor-pointer font-semibold text-base-content">
                                    <span class="flex items-center gap-2 min-w-0">
                                        <input
                                            type="checkbox"
                                            class="checkbox checkbox-xs checkbox-primary"
                                            :checked="isOrderCheckedInComplete(ord)"
                                            @change="toggleOrderDelivered(ord, $event.target.checked)"
                                        />
                                        <span class="truncate">#{{ ord.id }} · {{ ord.customer_name }}</span>
                                    </span>
                                    <span v-if="!isOrderCheckedInComplete(ord)" class="badge badge-ghost badge-xs shrink-0">
                                        Return to Waiting
                                    </span>
                                </label>

                                <div class="space-y-1.5 pl-5">
                                    <div
                                        v-for="item in ord.items"
                                        :key="item.id"
                                        class="flex items-center justify-between gap-2"
                                    >
                                        <span class="text-base-content/80 truncate">
                                            {{ item.plant_name }}
                                            <span class="text-[11px] text-base-content/55">
                                                (of {{ item.remaining_quantity ?? item.quantity }})
                                            </span>
                                        </span>
                                        <div class="join shrink-0">
                                            <button
                                                type="button"
                                                class="btn btn-xs join-item btn-outline border-base-300"
                                                @click="completeDeliveredDraft[item.id] = Math.max(0, Number(completeDeliveredDraft[item.id] ?? 0) - 1)"
                                            >
                                                <Minus class="w-3 h-3" />
                                            </button>
                                            <input
                                                v-model.number="completeDeliveredDraft[item.id]"
                                                type="number"
                                                min="0"
                                                :max="item.remaining_quantity ?? item.quantity"
                                                class="input input-xs join-item w-12 text-center border-base-300 px-1 font-semibold"
                                            />
                                            <button
                                                type="button"
                                                class="btn btn-xs join-item btn-outline border-base-300"
                                                @click="completeDeliveredDraft[item.id] = Math.min(Number(item.remaining_quantity ?? item.quantity), Number(completeDeliveredDraft[item.id] ?? 0) + 1)"
                                            >
                                                <Plus class="w-3 h-3" />
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div v-if="completeModalRows.length > 0" class="space-y-2">
                        <div class="text-xs font-bold uppercase tracking-wider text-base-content/80 flex items-center gap-1.5">
                            <Store class="w-3.5 h-3.5 text-warning" />
                            Lacking Stock &amp; Supplier Purchases
                        </div>

                        <div v-if="completeBlockedByShortages" role="alert" class="rounded-box border border-error/45 bg-error/10 px-3 py-2 text-xs text-error flex items-start gap-2">
                            <AlertTriangle class="w-4 h-4 shrink-0 mt-0.5" />
                            <div>
                                <div class="font-bold">
                                    {{ completeUnresolvedShortages.length }} lacking plant(s) must be resolved before completing
                                </div>
                                <div class="text-[11px] text-base-content/80 mt-0.5">
                                    Unresolved:
                                    {{ completeUnresolvedShortages.map((r) => `${r.plant_name} (${r.unresolved_qty} short)`).join(', ') }}.
                                    Assign external supplier(s) below, restock first, or reduce delivered quantities above if plants were undelivered.
                                </div>
                            </div>
                        </div>

                        <div class="max-h-56 overflow-y-auto rounded-box border border-base-300 bg-base-200/70 divide-y divide-base-300">
                            <div v-for="row in completeModalRows" :key="row.plant_id" class="p-2.5 space-y-2 text-xs">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="font-semibold text-base-content">{{ row.plant_name }}</span>
                                    <span class="text-base-content/75">
                                        Delivering <strong>{{ row.delivering_qty }}</strong> · In Stock <strong>{{ row.current_stock }}</strong>
                                        <span v-if="row.unresolved_qty > 0" class="ml-1 badge badge-error badge-xs font-bold">
                                            Need {{ row.unresolved_qty }} more
                                        </span>
                                        <span v-else-if="row.live_shortage_qty > 0" class="ml-1 badge badge-success badge-xs font-bold">
                                            Resolved
                                        </span>
                                    </span>
                                </div>

                                <div class="space-y-2">
                                    <div
                                        v-for="(split, sIdx) in completeSourcingDraft[row.plant_id].splits"
                                        :key="sIdx"
                                        class="grid grid-cols-12 gap-2 items-end"
                                    >
                                        <div class="col-span-3">
                                            <label v-if="sIdx === 0" class="block text-[10px] font-semibold uppercase text-base-content/70 mb-0.5">Buy Qty</label>
                                            <input
                                                v-model.number="split.quantity"
                                                type="number"
                                                min="0"
                                                :max="row.delivering_qty"
                                                class="input input-xs w-full bg-base-100 border-primary/35 font-semibold"
                                            />
                                        </div>
                                        <div :class="completeSourcingDraft[row.plant_id].splits.length > 1 ? 'col-span-5' : 'col-span-6'">
                                            <label v-if="sIdx === 0" class="block text-[10px] font-semibold uppercase text-base-content/70 mb-0.5">Supplier</label>
                                            <select
                                                v-model="split.supplier_id"
                                                class="select select-xs w-full bg-base-100 border-primary/35"
                                                @change="onSplitSupplierChange(split, row.plant_id, row.own_cost_price)"
                                            >
                                                <option value="">None (Own stock only)</option>
                                                <option v-for="s in suppliers" :key="s.id" :value="s.id">
                                                    {{ formatSupplierOption(s, row.plant_id) }}
                                                </option>
                                            </select>
                                        </div>
                                        <div class="col-span-3">
                                            <label v-if="sIdx === 0" class="block text-[10px] font-semibold uppercase text-base-content/70 mb-0.5">Unit ₱</label>
                                            <input
                                                v-model.number="split.unit_cost"
                                                type="number"
                                                step="0.01"
                                                min="0"
                                                class="input input-xs w-full bg-base-100 border-primary/35"
                                            />
                                        </div>
                                        <div v-if="completeSourcingDraft[row.plant_id].splits.length > 1" class="col-span-1 flex justify-end">
                                            <button
                                                type="button"
                                                class="btn btn-ghost btn-xs btn-square text-error"
                                                title="Remove supplier split"
                                                @click="removeSupplierSplit(completeSourcingDraft[row.plant_id], sIdx)"
                                            >
                                                <X class="w-3.5 h-3.5" />
                                            </button>
                                        </div>
                                    </div>

                                    <div class="flex flex-wrap items-center justify-between gap-2 pt-1 border-t border-base-300/70 text-[11px]">
                                        <span class="text-base-content/70">
                                            Own Stock: <strong class="text-base-content">{{ Math.max(0, row.delivering_qty - getDraftSourcedQty(completeSourcingDraft[row.plant_id], row.delivering_qty)) }}</strong>
                                            · Sourced: <strong class="text-warning">{{ getDraftSourcedQty(completeSourcingDraft[row.plant_id], row.delivering_qty) }}</strong> / {{ row.delivering_qty }}
                                            <span v-if="getDraftRawSplitTotal(completeSourcingDraft[row.plant_id]) > row.delivering_qty" class="ml-1 text-error font-semibold">
                                                (capped at {{ row.delivering_qty }})
                                            </span>
                                        </span>
                                        <button
                                            v-if="getDraftSourcedQty(completeSourcingDraft[row.plant_id], row.delivering_qty) < row.delivering_qty"
                                            type="button"
                                            class="btn btn-ghost btn-xs text-primary gap-1 h-6 min-h-6 px-1.5"
                                            @click="addSupplierSplit(completeSourcingDraft[row.plant_id], { ...row, needed_qty: row.delivering_qty })"
                                        >
                                            <Plus class="w-3 h-3" />
                                            Split supplier
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <label class="flex items-start gap-2.5 rounded-box border border-primary/30 bg-primary/5 px-3 py-2.5 cursor-pointer">
                    <input
                        v-model="completeSkipStockDeduction"
                        type="checkbox"
                        class="checkbox checkbox-primary checkbox-sm mt-0.5 shrink-0"
                    />
                    <span class="text-xs leading-snug">
                        <span class="block font-semibold text-base-content">Past delivery (already happened — keep current stock unchanged)</span>
                        <span class="block text-[11px] text-base-content/70 mt-0.5">
                            Skip the stock shortage check and don't deduct from today's shelf count. Own-stock plants still record as Own Nursery at their own cost; still assign external suppliers above.
                        </span>
                    </span>
                </label>

                <div class="modal-action">
                    <Button variant="outline" size="sm" @click="completeModalTrip = null">Cancel</Button>
                    <Button
                        size="sm"
                        :disabled="completingId === completeModalTrip.id || completeBlockedByShortages || completeDeliveryStats.totalDelivering <= 0"
                        @click="submitCompleteTrip"
                    >
                        <CheckCircle2 class="w-4 h-4" />
                        Confirm Complete
                    </Button>
                </div>
            </div>
            <div class="modal-backdrop bg-black/45" @click="completeModalTrip = null" />
        </div>
        </div>

        <DeliverySummaryModal
            :trip="summaryModalTrip"
            :expense-categories="expenseCategories"
            @close="summaryModalTripId = null"
            @edit-sourcing="handleEditSourcingFromSummary"
            @complete-delivery="handleCompleteFromSummary"
            @open-receipt="(ord) => emit('open-receipt', ord)"
        />
    </div>
</template>
