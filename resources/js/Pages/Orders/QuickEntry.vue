<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import ReceiptModal from '@/Components/Orders/ReceiptModal.vue';
import StatusSelect from '@/Components/ui/StatusSelect.vue';
import BicolAddressInput from '@/Components/ui/BicolAddressInput.vue';
import { useConfirm } from '@/composables/useConfirm';
import { buildStandardTemplate, parseMessengerText, normalizePhoneDigits } from '@/lib/messengerParser';
import { plantSizeBadgeClass } from '@/lib/plantSize';
import {
    ORDER_STATUS_BADGE_VARIANT,
    ORDER_STATUS_BUBBLE_CLASS,
    ORDER_STATUS_DOT_CLASS,
    ORDER_STATUS_LABELS,
    PRICE_TYPE_LABELS,
} from '@/lib/statusStyles';
import {
    AlertTriangle,
    Check,
    CheckCircle2,
    ChevronDown,
    ClipboardPaste,
    Copy,
    FileText,
    Gift,
    History,
    Minus,
    Plus,
    Receipt,
    RotateCcw,
    Search,
    Sparkles,
    Trash2,
    UserCheck,
    UserPlus,
    X,
    Zap,
} from 'lucide-vue-next';

const props = defineProps({
    customers: { type: Array, required: true },
    plants: { type: Array, required: true },
    personnel: { type: Array, required: true },
    addressSuggestions: { type: Array, default: () => [] },
});

const { confirmAction } = useConfirm();

const getTodayLocal = () => {
    const now = new Date();
    const y = now.getFullYear();
    const m = String(now.getMonth() + 1).padStart(2, '0');
    const d = String(now.getDate()).padStart(2, '0');
    return `${y}-${m}-${d}`;
};

const customersList = ref([...props.customers]);
const messengerInput = ref('');
const nameInputRef = ref(null);
const plantSearchRef = ref(null);

const selectedCustomerId = ref(null);
const updateExistingCustomer = ref(false);
const fullName = ref('');
const fbName = ref('');
const contactNo = ref('');
const address = ref('');
const landmark = ref('');
const showNameDropdown = ref(false);

const activePersonnel = computed(() =>
    props.personnel.filter((p) => p.status === 'active'),
);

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

// Sticky defaults preserved across entries
const orderedAt = ref(getTodayLocal());
const dateNa = ref(false);
const orderStatus = ref('waiting_delivery');
const priceType = ref('retail');
const orderDiscount = ref(0);
const shippingFee = ref(0);
const personnelId = ref('');
const commissionRate = ref(DEFAULT_COMMISSION_RATE);
const secondaryPersonnelId = ref('');

const selectedHandler = computed(() =>
    props.personnel.find((p) => Number(p.id) === Number(personnelId.value)) ?? null,
);

const selectedSecondaryHandler = computed(() =>
    props.personnel.find((p) => Number(p.id) === Number(secondaryPersonnelId.value)) ?? null,
);

const isPickupContext = computed(
    () => orderStatus.value === 'will_pickup' || priceType.value === 'pickup' || Boolean(secondaryPersonnelId.value),
);

const onPrimaryHandlerChange = () => {
    if (personnelId.value && Number(personnelId.value) === Number(secondaryPersonnelId.value)) {
        secondaryPersonnelId.value = '';
    }
    const person = props.personnel.find((p) => Number(p.id) === Number(personnelId.value));
    if (person && Number(person.default_commission_rate) > 0) {
        commissionRate.value = Number(person.default_commission_rate);
    } else {
        commissionRate.value = DEFAULT_COMMISSION_RATE;
    }
};

const cartItems = ref([]);
const plantSearch = ref('');
let rowKeySeq = 1;
const nextRowKey = () => `qe-row-${rowKeySeq++}`;

const parseSummary = ref(null);
const unmatchedLines = ref([]);
const clipboardError = ref('');
const showFormatGuide = ref(false);
const copiedTemplate = ref(false);
let copyFeedbackTimer = null;
const templatePreview = computed(() => buildStandardTemplate(orderStatus.value));
const submitError = ref('');
const lastSavedBanner = ref('');
const saving = ref(false);

const sessionLog = ref([]);
const receiptOrder = ref(null);

const plantsById = computed(() => {
    const map = new Map();
    for (const p of props.plants) map.set(p.id, p);
    return map;
});

const resolvePlantPrice = (plantId, tier) => {
    const p = plantsById.value.get(Number(plantId));
    if (!p) return 0;
    if (tier === 'pickup' || tier === 'reseller') return Number(p.pickup_price ?? p.price ?? 0);
    if (tier === 'discounted') return Number(p.discounted_price ?? p.price ?? 0);
    return Number(p.price ?? 0);
};

const selectedCustomer = computed(() =>
    selectedCustomerId.value
        ? customersList.value.find((c) => Number(c.id) === Number(selectedCustomerId.value)) ?? null
        : null,
);

const matchingCustomersByName = computed(() => {
    if (selectedCustomerId.value) return [];
    const q = fbName.value.trim().toLowerCase();
    if (q.length < 2) return [];
    return customersList.value
        .filter(
            (c) =>
                (c.fb_name ?? '').toLowerCase().includes(q) ||
                (c.full_name ?? '').toLowerCase().includes(q) ||
                (c.real_name ?? '').toLowerCase().includes(q) ||
                (c.contact_no ?? '').toLowerCase().includes(q),
        )
        .slice(0, 8);
});

const duplicatePhoneMatch = computed(() => {
    if (selectedCustomerId.value) return null;
    const digits = normalizePhoneDigits(contactNo.value);
    const last10 = digits.slice(-10);
    if (last10.length < 10) return null;

    return (
        customersList.value.find((c) => {
            const cDigits = normalizePhoneDigits(c.contact_no);
            return cDigits.length >= 10 && cDigits.slice(-10) === last10;
        }) ?? null
    );
});

const duplicateFbMatch = computed(() => {
    if (selectedCustomerId.value) return null;
    const needle = fbName.value.trim().replace(/\s+/g, ' ').toLowerCase();
    if (needle.length < 2 || needle === 'n/a') return null;

    const match =
        customersList.value.find((c) => {
            const cFb = (c.fb_name ?? '').trim().replace(/\s+/g, ' ').toLowerCase();
            const cReal = (c.real_name ?? '').trim().replace(/\s+/g, ' ').toLowerCase();
            return (cFb !== '' && cFb !== 'n/a' && cFb === needle) || (cReal !== '' && cReal !== 'n/a' && cReal === needle);
        }) ?? null;
    if (match && duplicatePhoneMatch.value && Number(match.id) === Number(duplicatePhoneMatch.value.id)) {
        return null;
    }
    return match;
});

const duplicateNameMatch = computed(() => {
    if (selectedCustomerId.value) return null;
    const needle = fullName.value.trim().replace(/\s+/g, ' ').toLowerCase();
    if (needle.length < 2 || needle === 'n/a') return null;

    const match =
        customersList.value.find((c) => {
            const cReal = (c.real_name ?? '').trim().replace(/\s+/g, ' ').toLowerCase();
            const cFb = (c.fb_name ?? '').trim().replace(/\s+/g, ' ').toLowerCase();
            return (cReal !== '' && cReal !== 'n/a' && cReal === needle) || (cFb !== '' && cFb !== 'n/a' && cFb === needle);
        }) ?? null;
    if (!match) return null;
    if (duplicatePhoneMatch.value && Number(match.id) === Number(duplicatePhoneMatch.value.id)) return null;
    if (duplicateFbMatch.value && Number(match.id) === Number(duplicateFbMatch.value.id)) return null;
    return match;
});

const duplicatePrompt = ref(null); // { type: 'customer' | 'order', message: string, matches: [] }

const isNaOrBlank = (v) => {
    const t = String(v ?? '').trim();
    return t === '' || t.toUpperCase() === 'N/A';
};

const selectExistingCustomer = (c) => {
    selectedCustomerId.value = c.id;
    fbName.value = !isNaOrBlank(c.fb_name) ? c.fb_name : (c.full_name || '');
    if (!fullName.value && !isNaOrBlank(c.real_name)) fullName.value = c.real_name;
    if (!contactNo.value && !isNaOrBlank(c.contact_no)) contactNo.value = c.contact_no;
    if (!address.value && !isNaOrBlank(c.address)) address.value = c.address;
    if (!landmark.value && !isNaOrBlank(c.landmark)) landmark.value = c.landmark;
    showNameDropdown.value = false;
};

const switchToNewCustomer = () => {
    selectedCustomerId.value = null;
    updateExistingCustomer.value = false;
    showNameDropdown.value = false;
};

const filteredPlants = computed(() => {
    const q = plantSearch.value.trim().toLowerCase();
    if (!q) {
        return props.plants.slice(0, 12);
    }
    return props.plants
        .filter(
            (p) =>
                p.name.toLowerCase().includes(q) ||
                (p.classification ?? '').toLowerCase().includes(q) ||
                (p.size ?? '').toLowerCase().includes(q),
        )
        .slice(0, 12);
});

const addPlant = (plant, qty = 1) => {
    const existing = cartItems.value.find((i) => i.plant_id === plant.id && !i.is_freebie);
    if (existing) {
        existing.quantity = Number(existing.quantity || 0) + qty;
    } else {
        const basePrice = resolvePlantPrice(plant.id, priceType.value);
        cartItems.value.push({
            row_key: nextRowKey(),
            plant_id: plant.id,
            plant_name: plant.name,
            plant_size: plant.size ?? null,
            quantity: qty,
            unit_price: basePrice,
            _saved_unit_price: basePrice,
            item_discount: 0,
            is_freebie: false,
        });
    }
};

const addFreebieForItem = (item) => {
    const existing = cartItems.value.find((i) => i.plant_id === item.plant_id && i.is_freebie);
    if (existing) {
        existing.quantity = Number(existing.quantity || 0) + 1;
        return;
    }
    const basePrice = resolvePlantPrice(item.plant_id, priceType.value);
    cartItems.value.push({
        row_key: nextRowKey(),
        plant_id: item.plant_id,
        plant_name: item.plant_name,
        plant_size: item.plant_size ?? null,
        quantity: 1,
        unit_price: 0,
        _saved_unit_price: basePrice,
        item_discount: 0,
        is_freebie: true,
    });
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
        item.unit_price = Number(item._saved_unit_price || resolvePlantPrice(item.plant_id, priceType.value));
    }
};

const addTopPlantMatch = () => {
    if (filteredPlants.value.length === 0) return;
    addPlant(filteredPlants.value[0], 1);
    plantSearch.value = '';
    nextTick(() => plantSearchRef.value?.focus());
};

const removeCartItem = (rowKey) => {
    cartItems.value = cartItems.value.filter((i) => i.row_key !== rowKey);
};

const onPriceTypeChange = () => {
    for (const item of cartItems.value) {
        const tierPrice = resolvePlantPrice(item.plant_id, priceType.value);
        item._saved_unit_price = tierPrice;
        if (!item.is_freebie) {
            item.unit_price = tierPrice;
        }
    }
};

const onOrderStatusChange = (nextStatus) => {
    orderStatus.value = nextStatus;
    if (nextStatus === 'will_pickup' && priceType.value !== 'pickup') {
        priceType.value = 'pickup';
        onPriceTypeChange();
    }
};

const onDateNaToggle = () => {
    if (dateNa.value) {
        orderedAt.value = '';
    } else if (!orderedAt.value) {
        orderedAt.value = getTodayLocal();
    }
};

const orderTotals = computed(() => {
    let gross = 0;
    let cost = 0;
    let totalUnits = 0;

    for (const item of cartItems.value) {
        const qty = Math.max(1, Number(item.quantity || 1));
        const plant = plantsById.value.get(Number(item.plant_id));

        totalUnits += qty;
        if (!item.is_freebie) {
            const unit = Math.max(0, Number(item.unit_price || 0));
            const disc = Math.max(0, Number(item.item_discount || 0));
            const netUnit = Math.max(0, unit - disc);
            gross += qty * netUnit;
        }
        cost += qty * Number(plant?.cost_price || 0);
    }

    const discount = Math.max(0, Number(orderDiscount.value || 0));
    const shipping = Math.max(0, Number(shippingFee.value || 0));
    const netTotal = Math.max(0, gross - discount) + shipping;
    const estProfit = netTotal - cost;
    const positiveProfit = Math.max(0, estProfit);
    const pRate = selectedHandler.value ? parseCommissionRate(commissionRate.value, DEFAULT_COMMISSION_RATE) : 0;
    const sRate = selectedSecondaryHandler.value ? Number(selectedSecondaryHandler.value.default_commission_rate ?? 0) : 0;
    const estCommission = Number((positiveProfit * pRate + positiveProfit * sRate).toFixed(2));

    return { totalUnits, gross, shipping, netTotal, cost, estProfit, estCommission };
});

const runMessengerAutoFill = () => {
    if (!messengerInput.value.trim()) return;

    const parsed = parseMessengerText(messengerInput.value, {
        plants: props.plants,
        customers: customersList.value,
    });

    if (parsed.matchedCustomer) {
        selectedCustomerId.value = parsed.matchedCustomer.id;
        fbName.value = parsed.fbName || (!isNaOrBlank(parsed.matchedCustomer.fb_name) ? parsed.matchedCustomer.fb_name : parsed.matchedCustomer.full_name) || '';
        fullName.value = parsed.fullName && parsed.fullName.toLowerCase() !== fbName.value.trim().toLowerCase()
            ? parsed.fullName
            : (parsed.matchedCustomer.real_name || '');
        contactNo.value = parsed.contactNo || (!isNaOrBlank(parsed.matchedCustomer.contact_no) ? parsed.matchedCustomer.contact_no : '') || '';
        address.value = parsed.address || (!isNaOrBlank(parsed.matchedCustomer.address) ? parsed.matchedCustomer.address : '') || '';
        landmark.value = parsed.landmark || (!isNaOrBlank(parsed.matchedCustomer.landmark) ? parsed.matchedCustomer.landmark : '') || '';
    } else {
        selectedCustomerId.value = null;
        if (parsed.fbName) fbName.value = parsed.fbName;
        else if (parsed.fullName) fbName.value = parsed.fullName;
        if (parsed.fullName && parsed.fullName.toLowerCase() !== fbName.value.trim().toLowerCase()) {
            fullName.value = parsed.fullName;
        }
        if (parsed.contactNo) contactNo.value = parsed.contactNo;
        if (parsed.address) address.value = parsed.address;
        if (parsed.landmark) landmark.value = parsed.landmark;
    }

    if (parsed.orderStatus) {
        orderStatus.value = parsed.orderStatus;
    }

    const desiredTier = parsed.priceType || (parsed.orderStatus === 'will_pickup' ? 'pickup' : null);
    if (desiredTier && desiredTier !== priceType.value) {
        priceType.value = desiredTier;
        onPriceTypeChange();
    }

    if (parsed.orderDiscount !== null) {
        orderDiscount.value = parsed.orderDiscount;
    }

    if (parsed.shippingFee !== null) {
        shippingFee.value = parsed.shippingFee;
    }

    if (parsed.orderedAt) {
        if (parsed.orderedAt === 'N/A') {
            dateNa.value = true;
            orderedAt.value = '';
        } else {
            dateNa.value = false;
            orderedAt.value = parsed.orderedAt;
        }
    }

    if (parsed.items.length > 0) {
        cartItems.value = [];
        for (const row of parsed.items) {
            const plant = plantsById.value.get(row.plant_id);
            if (plant) {
                addPlant(plant, row.quantity);
            }
        }
    }

    unmatchedLines.value = parsed.unmatchedLines;
    parseSummary.value = {
        customerFound: Boolean(parsed.matchedCustomer),
        hasName: Boolean(parsed.fullName),
        hasFbName: Boolean(parsed.fbName),
        hasPhone: Boolean(parsed.contactNo),
        hasAddress: Boolean(parsed.address),
        hasLandmark: Boolean(parsed.landmark),
        detectedStatus: parsed.orderStatus,
        detectedPriceType: parsed.priceType,
        hasDiscount: parsed.orderDiscount !== null && parsed.orderDiscount > 0,
        itemsMatched: parsed.items.length,
    };
};

const copyStandardTemplate = async () => {
    clipboardError.value = '';
    const text = templatePreview.value;
    if (!navigator.clipboard?.writeText) {
        messengerInput.value = text;
        showFormatGuide.value = true;
        return;
    }
    try {
        await navigator.clipboard.writeText(text);
        copiedTemplate.value = true;
        if (copyFeedbackTimer !== null) clearTimeout(copyFeedbackTimer);
        copyFeedbackTimer = setTimeout(() => {
            copiedTemplate.value = false;
            copyFeedbackTimer = null;
        }, 2000);
    } catch {
        messengerInput.value = text;
        showFormatGuide.value = true;
    }
};

const insertStandardTemplate = () => {
    messengerInput.value = templatePreview.value;
    parseSummary.value = null;
    unmatchedLines.value = [];
    clipboardError.value = '';
};

const pasteFromClipboard = async () => {
    clipboardError.value = '';
    if (!navigator.clipboard?.readText) {
        clipboardError.value = 'Clipboard button is unavailable on this browser — tap inside the box and paste manually.';
        return;
    }
    try {
        const text = await navigator.clipboard.readText();
        if (!text || !text.trim()) {
            clipboardError.value = 'Clipboard is empty — copy a Messenger chat first, then tap Paste.';
            return;
        }
        messengerInput.value = text;
        runMessengerAutoFill();
    } catch {
        clipboardError.value = 'Clipboard access blocked — tap inside the box and paste manually.';
    }
};

const clearEntryForm = () => {
    messengerInput.value = '';
    clipboardError.value = '';
    selectedCustomerId.value = null;
    updateExistingCustomer.value = false;
    fullName.value = '';
    fbName.value = '';
    contactNo.value = '';
    address.value = '';
    landmark.value = '';
    showNameDropdown.value = false;
    orderDiscount.value = 0;
    shippingFee.value = 0;
    secondaryPersonnelId.value = '';
    cartItems.value = [];
    plantSearch.value = '';
    parseSummary.value = null;
    unmatchedLines.value = [];
    submitError.value = '';
    duplicatePrompt.value = null;
};

const readXsrfHeaders = () => {
    const headers = {
        'Content-Type': 'application/json',
        Accept: 'application/json',
    };

    const metaToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
    if (metaToken) {
        headers['X-CSRF-TOKEN'] = metaToken;
    }

    const xsrfCookie = document.cookie
        .split('; ')
        .find((row) => row.startsWith('XSRF-TOKEN='));
    if (xsrfCookie) {
        headers['X-XSRF-TOKEN'] = decodeURIComponent(xsrfCookie.split('=')[1]);
    }

    return headers;
};

const willSaveEmptyOrder = computed(
    () => cartItems.value.length === 0 && (orderStatus.value === 'will_pickup' || orderStatus.value === 'will_order'),
);

const willCreateOrder = computed(() => cartItems.value.length > 0 || willSaveEmptyOrder.value);
const needsSalesHandler = computed(() => willCreateOrder.value && !personnelId.value);

const canSubmit = computed(() =>
    Boolean(selectedCustomerId.value || fullName.value.trim().length > 0 || fbName.value.trim().length > 0) &&
    !needsSalesHandler.value &&
    !saving.value,
);

const useDuplicatePromptCustomer = (match) => {
    const localMatch = customersList.value.find((c) => Number(c.id) === Number(match.id)) ?? match;
    selectExistingCustomer(localMatch);
    duplicatePrompt.value = null;
};

const saveAndNext = async (options = {}) => {
    const confirmDuplicate = Boolean(options?.confirmDuplicate);
    const confirmDuplicateOrder = Boolean(options?.confirmDuplicateOrder);
    if (!canSubmit.value) return;
    saving.value = true;
    submitError.value = '';
    duplicatePrompt.value = null;
    lastSavedBanner.value = '';

    try {
        const res = await fetch('/orders/quick-entry', {
            method: 'POST',
            headers: readXsrfHeaders(),
            body: JSON.stringify({
                customer_id: selectedCustomerId.value || null,
                full_name: fullName.value.trim() || null,
                fb_name: fbName.value.trim() || null,
                contact_no: contactNo.value.trim() || null,
                address: address.value.trim() || null,
                landmark: landmark.value.trim() || null,
                update_existing_customer: Boolean(updateExistingCustomer.value),
                confirm_duplicate: confirmDuplicate,
                confirm_duplicate_order: confirmDuplicateOrder,
                ordered_at: dateNa.value ? 'N/A' : (orderedAt.value || getTodayLocal()),
                status: orderStatus.value,
                price_type: priceType.value,
                order_discount: Number(orderDiscount.value || 0),
                shipping_fee: Math.max(0, Number(shippingFee.value || 0)),
                personnel_id: personnelId.value ? Number(personnelId.value) : null,
                commission_rate: personnelId.value ? parseCommissionRate(commissionRate.value, DEFAULT_COMMISSION_RATE) : null,
                secondary_personnel_id: secondaryPersonnelId.value ? Number(secondaryPersonnelId.value) : null,
                secondary_commission_rate: selectedSecondaryHandler.value
                    ? Number(selectedSecondaryHandler.value.default_commission_rate ?? 0)
                    : null,
                items: cartItems.value.map((item) => ({
                    plant_id: item.plant_id,
                    quantity: Math.max(1, Number(item.quantity || 1)),
                    unit_price: item.is_freebie ? 0 : Number(item.unit_price || 0),
                    item_discount: item.is_freebie ? 0 : Math.max(0, Number(item.item_discount || 0)),
                    is_freebie: Boolean(item.is_freebie),
                })),
            }),
        });

        const data = await res.json();
        if (res.status === 409 && data?.duplicate_type) {
            duplicatePrompt.value = {
                type: data.duplicate_type,
                message: data.message || 'Possible duplicate detected.',
                matches: Array.isArray(data.matches) ? data.matches : [],
            };
            return;
        }
        if (!res.ok) {
            const firstErr = data?.errors ? Object.values(data.errors).flat()[0] : null;
            submitError.value = firstErr || data?.message || 'Unable to save entry. Check fields and try again.';
            return;
        }

        // Update local customer list so duplicate detection works immediately on the very next entry
        if (data.customer) {
            const existingIdx = customersList.value.findIndex((c) => Number(c.id) === Number(data.customer.id));
            if (existingIdx >= 0) {
                customersList.value.splice(existingIdx, 1, data.customer);
            } else {
                customersList.value.unshift(data.customer);
            }
        }

        sessionLog.value.unshift({
            uid: `${Date.now()}-${Math.random().toString(36).slice(2, 6)}`,
            mode: data.mode,
            customer_created: data.customer_created,
            customer: data.customer,
            order: data.order,
            savedAt: new Date().toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' }),
        });

        lastSavedBanner.value =
            data.mode === 'order'
                ? (data.order?.items?.length ?? 0) === 0
                  ? (data.order?.status === 'will_pickup'
                      ? `Saved ${data.customer.full_name} · Pick-up #${data.order.id} (No plants yet)`
                      : `Saved ${data.customer.full_name} · Will Order #${data.order.id} (No plants yet)`)
                  : `Saved ${data.customer.full_name} · Order #${data.order.id} (${formatCurrency(data.order.net_total)})`
                : `Saved customer: ${data.customer.full_name}`;
        scheduleSavedBannerDismiss();

        clearEntryForm();
        await nextTick();
        if (openSections.value.customer) {
            nameInputRef.value?.focus();
        }
    } catch {
        submitError.value = 'Network error while saving. Please try again.';
    } finally {
        saving.value = false;
    }
};

const handleFormKeydown = (event) => {
    if ((event.ctrlKey || event.metaKey) && event.key === 'Enter') {
        event.preventDefault();
        saveAndNext();
    }
};

const undoSessionEntry = async (entry) => {
    const label = entry.order
        ? `Order #${entry.order.id} for ${entry.customer.full_name}`
        : `Customer '${entry.customer.full_name}'`;

    const ok = await confirmAction({
        title: 'Undo Entry?',
        message: `Remove ${label}?`,
        detail: entry.order && entry.customer_created
            ? 'This deletes the order (and if no other orders exist, removes the customer too).'
            : undefined,
        confirmText: 'Remove',
        cancelText: 'Keep',
        variant: 'destructive',
    });
    if (!ok) return;

    if (entry.order) {
        router.delete(`/orders/${entry.order.id}`, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                sessionLog.value = sessionLog.value.filter((e) => e.uid !== entry.uid);
            },
        });
    } else {
        router.delete(`/customers/${entry.customer.id}`, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                sessionLog.value = sessionLog.value.filter((e) => e.uid !== entry.uid);
                customersList.value = customersList.value.filter((c) => Number(c.id) !== Number(entry.customer.id));
            },
        });
    }
};

const sessionTotals = computed(() => {
    let ordersCount = 0;
    let customersOnlyCount = 0;
    let totalRevenue = 0;

    for (const entry of sessionLog.value) {
        if (entry.mode === 'order' && entry.order) {
            ordersCount++;
            totalRevenue += Number(entry.order.net_total || 0);
        } else {
            customersOnlyCount++;
        }
    }

    return {
        total: sessionLog.value.length,
        ordersCount,
        customersOnlyCount,
        totalRevenue,
    };
});

const formatCurrency = (value) =>
    new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value || 0));

const isDesktopViewport = () => typeof window !== 'undefined' && window.innerWidth >= 1024;

const openSections = ref({
    messenger: isDesktopViewport(),
    customer: isDesktopViewport(),
    order: isDesktopViewport(),
    session: isDesktopViewport(),
});

const toggleSection = (key) => {
    openSections.value[key] = !openSections.value[key];
};

const messengerSummary = computed(() => {
    if (parseSummary.value) {
        const st = parseSummary.value.detectedStatus
            ? `${ORDER_STATUS_LABELS[parseSummary.value.detectedStatus] ?? parseSummary.value.detectedStatus} · `
            : '';
        return `Parsed · ${st}${parseSummary.value.itemsMatched} plant(s) matched`;
    }
    if (messengerInput.value.trim()) {
        return 'Text pasted · tap to auto-fill';
    }
    return 'Optional · paste standard format or chat to auto-fill';
});

const customerSummary = computed(() => {
    const primaryName = fbName.value.trim() || fullName.value.trim();
    if (primaryName) {
        return [primaryName, address.value.trim() || contactNo.value.trim()].filter(Boolean).join(' · ');
    }
    return 'Tap to enter customer (new customers auto-created)';
});

const orderSummary = computed(() => {
    const statusLabel = ORDER_STATUS_LABELS[orderStatus.value] ?? orderStatus.value;
    if (cartItems.value.length > 0) {
        return `${orderTotals.value.totalUnits} unit(s) · ${formatCurrency(orderTotals.value.netTotal)} · ${statusLabel}`;
    }
    const tierLabel = PRICE_TYPE_LABELS[priceType.value] ?? priceType.value;
    if (orderStatus.value === 'will_pickup' || orderStatus.value === 'will_order') {
        return `No plants yet · ${statusLabel} · ${tierLabel}`;
    }
    return `Optional (customer only) · ${statusLabel} · ${tierLabel}`;
});

const sessionSummary = computed(() => {
    if (sessionTotals.value.total > 0) {
        return `${sessionTotals.value.ordersCount} order(s) · ${sessionTotals.value.customersOnlyCount} customer(s) · ${formatCurrency(sessionTotals.value.totalRevenue)}`;
    }
    return 'No entries saved yet';
});

let savedBannerTimer = null;

const clearSavedBannerTimer = () => {
    if (savedBannerTimer !== null) {
        clearTimeout(savedBannerTimer);
        savedBannerTimer = null;
    }
};

const dismissSavedBanner = () => {
    clearSavedBannerTimer();
    lastSavedBanner.value = '';
};

const scheduleSavedBannerDismiss = () => {
    clearSavedBannerTimer();
    savedBannerTimer = setTimeout(() => {
        lastSavedBanner.value = '';
        savedBannerTimer = null;
    }, 3000);
};

onMounted(() => {
    if (openSections.value.customer) {
        nameInputRef.value?.focus();
    }
});

onBeforeUnmount(() => {
    clearSavedBannerTimer();
    if (copyFeedbackTimer !== null) clearTimeout(copyFeedbackTimer);
});
</script>

<template>
    <Head title="Quick Entry" />

    <AppLayout>
        <template #header>
            <h1 class="font-display text-base sm:text-lg uppercase text-primary flex items-center gap-2 truncate">
                <Zap class="w-4 h-4 shrink-0" />
                <span class="truncate">Quick Entry</span>
                <span class="hidden sm:inline shrink-0">(Messenger Batch)</span>
            </h1>
        </template>

        <template #actions>
            <div class="flex flex-wrap items-center gap-2">
                <Link href="/orders" class="btn btn-sm btn-outline btn-primary">Orders List</Link>
                <Link href="/customers" class="btn btn-sm btn-ghost hidden sm:inline-flex">Customers</Link>
            </div>
        </template>

        <div class="grid grid-cols-1 lg:grid-cols-12 gap-2.5 lg:gap-5 items-start pb-20 lg:pb-0" @keydown="handleFormKeydown">
            <div class="lg:col-span-7 space-y-2.5 lg:space-y-4">
                <Transition
                    enter-active-class="transition ease-out duration-200"
                    enter-from-class="opacity-0 -translate-y-1"
                    enter-to-class="opacity-100 translate-y-0"
                    leave-active-class="transition ease-in duration-150"
                    leave-from-class="opacity-100 translate-y-0"
                    leave-to-class="opacity-0 -translate-y-1"
                >
                    <div v-if="lastSavedBanner" role="alert" class="alert alert-success alert-soft py-2.5 text-xs flex items-center justify-between gap-2">
                        <div class="flex items-center gap-2 min-w-0">
                            <CheckCircle2 class="w-4 h-4 shrink-0" />
                            <span class="font-semibold">{{ lastSavedBanner }} — Ready for next chat!</span>
                        </div>
                        <button
                            type="button"
                            aria-label="Close notification"
                            class="btn btn-ghost btn-xs btn-square shrink-0"
                            @click="dismissSavedBanner"
                        >
                            <X class="w-3.5 h-3.5" />
                        </button>
                    </div>
                </Transition>

                <div v-if="submitError" role="alert" class="alert alert-error alert-soft py-2.5 text-xs flex items-center justify-between gap-2">
                    <div class="flex items-center gap-2 min-w-0">
                        <AlertTriangle class="w-4 h-4 shrink-0" />
                        <span>{{ submitError }}</span>
                    </div>
                    <button
                        type="button"
                        aria-label="Close error message"
                        class="btn btn-ghost btn-xs btn-square shrink-0"
                        @click="submitError = ''"
                    >
                        <X class="w-3.5 h-3.5" />
                    </button>
                </div>

                <!-- 1. Paste from Messenger -->
                <div class="card card-border bg-base-100 border-primary/30 shadow-sm overflow-hidden">
                    <button
                        type="button"
                        class="w-full px-4 py-3 flex items-center justify-between gap-2 text-left cursor-pointer hover:bg-base-200/40 transition-colors"
                        @click="toggleSection('messenger')"
                    >
                        <div class="flex items-center gap-2.5 min-w-0">
                            <ClipboardPaste class="w-4 h-4 text-primary shrink-0" />
                            <div class="min-w-0">
                                <h2 class="font-display text-sm uppercase text-primary leading-tight">Paste from Messenger</h2>
                                <p v-if="!openSections.messenger" class="text-[11px] text-base-content/65 truncate mt-0.5">
                                    {{ messengerSummary }}
                                </p>
                            </div>
                        </div>
                        <ChevronDown :class="['w-4 h-4 text-primary shrink-0 transition-transform duration-200', openSections.messenger ? 'rotate-180' : '']" />
                    </button>

                    <div v-show="openSections.messenger" class="p-4 border-t border-primary/15 space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-1.5">
                            <Button
                                size="xs"
                                variant="ghost"
                                @click="showFormatGuide = !showFormatGuide"
                            >
                                <FileText class="w-3.5 h-3.5" />
                                {{ showFormatGuide ? 'Hide Format' : 'Standard Format' }}
                            </Button>

                            <div class="flex flex-wrap items-center justify-end gap-1.5">
                                <Button
                                    v-if="messengerInput.trim()"
                                    size="xs"
                                    variant="ghost"
                                    @click="messengerInput = ''; clipboardError = ''; parseSummary = null; unmatchedLines = []"
                                >
                                    Clear
                                </Button>
                                <Button
                                    size="xs"
                                    variant="outline"
                                    @click="pasteFromClipboard"
                                >
                                    <ClipboardPaste class="w-3.5 h-3.5" />
                                    Paste &amp; Fill
                                </Button>
                                <Button
                                    size="xs"
                                    :disabled="!messengerInput.trim()"
                                    @click="runMessengerAutoFill"
                                >
                                    <Sparkles class="w-3.5 h-3.5" />
                                    Auto-Fill
                                </Button>
                            </div>
                        </div>

                        <div v-if="showFormatGuide" class="rounded-box border border-primary/20 bg-base-200/60 p-3 space-y-2.5 text-xs">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="font-semibold text-primary">Standard Quick-Entry Format</span>
                                <div class="flex items-center gap-1.5">
                                    <Button size="xs" variant="outline" @click="copyStandardTemplate">
                                        <Check v-if="copiedTemplate" class="w-3.5 h-3.5 text-success" />
                                        <Copy v-else class="w-3.5 h-3.5" />
                                        {{ copiedTemplate ? 'Copied!' : 'Copy Format' }}
                                    </Button>
                                    <Button size="xs" variant="secondary" @click="insertStandardTemplate">
                                        Insert Template
                                    </Button>
                                </div>
                            </div>
                            <div class="flex flex-wrap items-center gap-1">
                                <span class="text-[11px] text-base-content/70 mr-1">Status preset:</span>
                                <button
                                    v-for="key in ['waiting_delivery', 'will_order', 'will_pickup', 'delivered']"
                                    :key="key"
                                    type="button"
                                    :class="[
                                        'btn btn-xs h-6 min-h-6 px-2 text-[11px]',
                                        orderStatus === key ? 'btn-primary' : 'btn-ghost bg-base-100',
                                    ]"
                                    @click="onOrderStatusChange(key)"
                                >
                                    {{ ORDER_STATUS_LABELS[key] }}
                                </button>
                            </div>
                            <pre class="rounded-lg bg-base-100 border border-base-300 p-2.5 text-[11px] leading-relaxed font-mono whitespace-pre-wrap text-base-content/85 select-all">{{ templatePreview }}</pre>
                            <p class="text-[11px] text-base-content/65">
                                You can also add <span class="font-semibold">Discount: 50</span> or <span class="font-semibold">Date: 2026-12-12</span>, or write <span class="font-semibold">Orders: None</span> for Will Order / Will Pickup with no plants yet.
                            </p>
                        </div>

                        <div v-if="clipboardError" role="alert" class="alert alert-info alert-soft text-xs py-2">
                            <span>{{ clipboardError }}</span>
                        </div>
                        <textarea
                            v-model="messengerInput"
                            rows="4"
                            class="textarea w-full bg-base-100 border-primary/30 text-xs leading-relaxed"
                            placeholder="Paste Messenger chat or standard format, e.g.&#10;Status: Will Order (or Waiting Delivery / Will Pickup)&#10;Name: Maria Santos · 0917 123 4567&#10;Address: Legazpi, Albay near Petron&#10;Orders: 2x Guimaras Mango, 3 Calamansi XL"
                        />

                        <div v-if="parseSummary" class="flex flex-wrap items-center gap-1.5 text-xs">
                            <Badge v-if="parseSummary.detectedStatus" :variant="ORDER_STATUS_BADGE_VARIANT[parseSummary.detectedStatus] ?? 'info'">
                                Status: {{ ORDER_STATUS_LABELS[parseSummary.detectedStatus] ?? parseSummary.detectedStatus }}
                            </Badge>
                            <Badge v-if="parseSummary.detectedPriceType" variant="outline">
                                Tier: {{ PRICE_TYPE_LABELS[parseSummary.detectedPriceType] ?? parseSummary.detectedPriceType }}
                            </Badge>
                            <Badge v-if="parseSummary.hasDiscount" variant="warning">Discount Filled</Badge>
                            <Badge v-if="parseSummary.customerFound" variant="success">Matched Existing Customer</Badge>
                            <Badge v-if="parseSummary.hasFbName" variant="outline">FB Name Filled</Badge>
                            <Badge v-if="parseSummary.hasName" variant="outline">Name Filled</Badge>
                            <Badge v-if="parseSummary.hasPhone" variant="outline">Phone Filled</Badge>
                            <Badge v-if="parseSummary.hasAddress" variant="outline">Address Filled</Badge>
                            <Badge v-if="parseSummary.hasLandmark" variant="outline">Landmark Filled</Badge>
                            <Badge variant="primary">{{ parseSummary.itemsMatched }} Plant(s) Matched</Badge>
                        </div>

                        <div v-if="unmatchedLines.length > 0" role="alert" class="alert alert-warning alert-soft text-xs py-2">
                            <AlertTriangle class="w-4 h-4 shrink-0" />
                            <div>
                                <span class="font-semibold">Unrecognized lines (check manually):</span>
                                {{ unmatchedLines.join(' · ') }}
                            </div>
                        </div>
                    </div>
                </div>

                <!-- 2. Customer Details -->
                <div class="card card-border bg-base-100 border-primary/25 shadow-sm overflow-hidden">
                    <button
                        type="button"
                        class="w-full px-4 py-3 flex items-center justify-between gap-2 text-left cursor-pointer hover:bg-base-200/40 transition-colors"
                        @click="toggleSection('customer')"
                    >
                        <div class="flex items-center gap-2.5 min-w-0">
                            <component :is="selectedCustomer ? UserCheck : UserPlus" class="w-4 h-4 text-primary shrink-0" />
                            <div class="min-w-0">
                                <h2 class="font-display text-sm uppercase text-primary leading-tight">Customer Details</h2>
                                <p v-if="!openSections.customer" class="text-[11px] text-base-content/70 truncate mt-0.5">
                                    {{ customerSummary }}
                                </p>
                            </div>
                        </div>
                        <div class="flex items-center gap-2 shrink-0">
                            <Badge v-if="selectedCustomer" variant="success">
                                Returning (#{{ selectedCustomer.id }})
                            </Badge>
                            <Badge v-else variant="outline">New</Badge>
                            <ChevronDown :class="['w-4 h-4 text-primary transition-transform duration-200', openSections.customer ? 'rotate-180' : '']" />
                        </div>
                    </button>

                    <div v-show="openSections.customer" class="p-4 border-t border-primary/15 space-y-3">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 items-start">
                            <div class="relative">
                                <fieldset class="fieldset">
                                    <legend class="fieldset-legend text-xs font-semibold">FB Name (Primary)</legend>
                                    <div class="flex items-center gap-2">
                                        <input
                                            ref="nameInputRef"
                                            v-model="fbName"
                                            type="text"
                                            :disabled="Boolean(selectedCustomer)"
                                            placeholder="Exact Facebook / Messenger name (or search)..."
                                            class="input input-sm w-full bg-base-100 border-primary/35 font-semibold"
                                            @focus="showNameDropdown = true"
                                            @input="showNameDropdown = true"
                                        />
                                        <Button
                                            v-if="selectedCustomer"
                                            size="xs"
                                            variant="outline"
                                            class="shrink-0"
                                            @click="switchToNewCustomer"
                                        >
                                            Switch to New
                                        </Button>
                                    </div>
                                </fieldset>

                                <div
                                    v-if="showNameDropdown && matchingCustomersByName.length > 0"
                                    class="absolute left-0 right-0 z-20 mt-1 rounded-box border border-primary/30 bg-base-100 shadow-lg max-h-48 overflow-y-auto divide-y divide-base-200"
                                >
                                    <button
                                        v-for="c in matchingCustomersByName"
                                        :key="c.id"
                                        type="button"
                                        class="w-full px-3 py-2 text-left text-xs hover:bg-primary/10 flex items-center justify-between gap-2 cursor-pointer"
                                        @click="selectExistingCustomer(c)"
                                    >
                                        <div>
                                            <div class="font-semibold text-base-content">
                                                {{ c.full_name }}
                                                <span v-if="c.secondary_name" class="text-[11px] font-normal text-base-content/65 ml-1">({{ c.secondary_name }})</span>
                                            </div>
                                            <div class="text-[11px] text-base-content/65">
                                                {{ c.contact_no || 'No phone' }} · {{ c.address || 'No address' }}
                                            </div>
                                        </div>
                                    </button>
                                </div>
                            </div>

                            <fieldset class="fieldset">
                                <legend class="fieldset-legend text-xs font-semibold">Full Name (Optional)</legend>
                                <input
                                    v-model="fullName"
                                    type="text"
                                    placeholder="Optional real / full name"
                                    class="input input-sm w-full bg-base-100 border-primary/30"
                                />
                            </fieldset>
                        </div>

                        <div v-if="duplicatePhoneMatch" role="alert" class="alert alert-warning alert-soft py-2 text-xs">
                            <AlertTriangle class="w-4 h-4 shrink-0" />
                            <div class="flex-1">
                                Matching phone number found: <strong>{{ duplicatePhoneMatch.full_name }}</strong>
                                <span v-if="duplicatePhoneMatch.fb_name"> · FB: {{ duplicatePhoneMatch.fb_name }}</span>
                                ({{ duplicatePhoneMatch.address || 'No address' }})
                            </div>
                            <Button size="xs" variant="outline" @click="selectExistingCustomer(duplicatePhoneMatch)">
                                Use Existing
                            </Button>
                        </div>

                        <div v-if="duplicateFbMatch" role="alert" class="alert alert-warning alert-soft py-2 text-xs">
                            <AlertTriangle class="w-4 h-4 shrink-0" />
                            <div class="flex-1">
                                Matching FB name found: <strong>{{ duplicateFbMatch.full_name }}</strong>
                                ({{ duplicateFbMatch.contact_no || 'No phone' }} · {{ duplicateFbMatch.address || 'No address' }})
                            </div>
                            <Button size="xs" variant="outline" @click="selectExistingCustomer(duplicateFbMatch)">
                                Use Existing
                            </Button>
                        </div>

                        <div v-if="duplicateNameMatch" role="alert" class="alert alert-warning alert-soft py-2 text-xs">
                            <AlertTriangle class="w-4 h-4 shrink-0" />
                            <div class="flex-1">
                                Matching customer name found: <strong>{{ duplicateNameMatch.full_name }}</strong>
                                ({{ duplicateNameMatch.contact_no || 'No phone' }} · {{ duplicateNameMatch.address || 'No address' }})
                            </div>
                            <Button size="xs" variant="outline" @click="selectExistingCustomer(duplicateNameMatch)">
                                Use Existing
                            </Button>
                        </div>

                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Contact Number</legend>
                            <input
                                v-model="contactNo"
                                type="text"
                                placeholder="09XX XXX XXXX"
                                class="input input-sm w-full bg-base-100 border-primary/30"
                            />
                        </fieldset>

                        <BicolAddressInput v-model="address" compact />

                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Nearest Landmark (optional)</legend>
                            <input
                                v-model="landmark"
                                type="text"
                                placeholder="e.g. Near SM Legazpi / Tapat ng 7-Eleven"
                                class="input input-sm w-full bg-base-100 border-primary/30"
                            />
                        </fieldset>

                        <label v-if="selectedCustomer" class="flex items-center gap-2 text-xs text-base-content/75 cursor-pointer">
                            <input v-model="updateExistingCustomer" type="checkbox" class="checkbox checkbox-xs checkbox-primary" />
                            <span>Update this returning customer's saved FB name, phone, address, or landmark with what I typed above</span>
                        </label>
                    </div>
                </div>

                <!-- 3. Order & Plant Picker -->
                <div class="card card-border bg-base-100 border-primary/25 shadow-sm overflow-hidden">
                    <button
                        type="button"
                        class="w-full px-4 py-3 flex items-center justify-between gap-2 text-left cursor-pointer hover:bg-base-200/40 transition-colors"
                        @click="toggleSection('order')"
                    >
                        <div class="min-w-0">
                            <h2 class="font-display text-sm uppercase text-primary leading-tight">Order Items &amp; Sticky Settings</h2>
                            <p v-if="!openSections.order" class="text-[11px] text-base-content/70 truncate mt-0.5">
                                {{ orderSummary }}
                            </p>
                            <p v-else class="text-[11px] text-base-content/65 mt-0.5 hidden sm:block">
                                Leave plants empty to save a Customer profile only · Date, Status &amp; Tier stay remembered across entries
                            </p>
                        </div>
                        <div class="flex items-center gap-2 shrink-0">
                            <Badge variant="outline">{{ cartItems.length }} plant(s)</Badge>
                            <ChevronDown :class="['w-4 h-4 text-primary transition-transform duration-200', openSections.order ? 'rotate-180' : '']" />
                        </div>
                    </button>

                    <div v-show="openSections.order" class="p-4 border-t border-primary/15 space-y-4">
                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5 rounded-box border border-base-300 bg-base-200/70 p-3">
                            <fieldset class="fieldset">
                                <legend class="fieldset-legend text-[11px] font-semibold flex items-center justify-between w-full">
                                    <span>Order Date</span>
                                    <label class="inline-flex items-center gap-1 cursor-pointer font-normal">
                                        <input v-model="dateNa" type="checkbox" class="checkbox checkbox-xs" @change="onDateNaToggle" />
                                        <span>N/A</span>
                                    </label>
                                </legend>
                                <input
                                    v-model="orderedAt"
                                    type="date"
                                    :disabled="dateNa"
                                    class="input input-xs w-full bg-base-100 border-primary/30"
                                />
                            </fieldset>

                            <fieldset class="fieldset">
                                <legend class="fieldset-legend text-[11px] font-semibold">Order Status</legend>
                                <StatusSelect
                                    v-model="orderStatus"
                                    :options="ORDER_STATUS_LABELS"
                                    :bubble-classes="ORDER_STATUS_BUBBLE_CLASS"
                                    :dot-classes="ORDER_STATUS_DOT_CLASS"
                                    variant="field"
                                    size="xs"
                                    aria-label="Order status"
                                    @select="onOrderStatusChange"
                                />
                            </fieldset>

                            <fieldset class="fieldset">
                                <legend class="fieldset-legend text-[11px] font-semibold">Price Tier</legend>
                                <select v-model="priceType" class="select select-xs w-full bg-base-100 border-primary/30" @change="onPriceTypeChange">
                                    <option v-for="(label, key) in PRICE_TYPE_LABELS" :key="key" :value="key">{{ label }}</option>
                                </select>
                            </fieldset>
                        </div>

                        <div class="space-y-2">
                            <label class="input input-sm bg-base-100 border-primary/35 flex items-center gap-2">
                                <Search class="w-4 h-4 text-base-content/50" />
                                <input
                                    ref="plantSearchRef"
                                    v-model="plantSearch"
                                    type="search"
                                    placeholder="Type plant name & press Enter to add top match immediately..."
                                    class="grow"
                                    @keydown.enter.prevent="addTopPlantMatch"
                                />
                            </label>

                            <div class="flex flex-wrap gap-1.5">
                                <button
                                    v-for="p in filteredPlants"
                                    :key="p.id"
                                    type="button"
                                    class="btn btn-xs btn-ghost bg-base-200 hover:btn-primary border border-base-300 font-normal"
                                    @click="addPlant(p, 1)"
                                >
                                    <Plus class="w-3 h-3" />
                                    <span class="font-medium">{{ p.name }}</span>
                                    <span v-if="p.size" :class="plantSizeBadgeClass(p.size)">{{ p.size }}</span>
                                    <span class="opacity-70">{{ formatCurrency(resolvePlantPrice(p.id, priceType)) }}</span>
                                </button>
                            </div>
                        </div>

                        <div v-if="cartItems.length > 0" class="rounded-box border border-base-300 divide-y divide-base-300">
                            <div
                                v-for="item in cartItems"
                                :key="item.row_key"
                                class="px-3 py-2 flex flex-wrap items-center justify-between gap-2 text-xs"
                            >
                                <div class="min-w-36 flex-1">
                                    <div class="flex flex-wrap items-center gap-1.5 font-semibold text-base-content">
                                        <span>{{ item.plant_name }}</span>
                                        <span v-if="item.plant_size" :class="plantSizeBadgeClass(item.plant_size)">{{ item.plant_size }}</span>
                                        <span v-if="item.is_freebie" class="badge badge-accent badge-xs font-bold uppercase">Freebie</span>
                                    </div>
                                </div>

                                <div class="flex flex-wrap items-center gap-2">
                                    <div class="join">
                                        <button
                                            type="button"
                                            class="btn btn-xs join-item btn-ghost bg-base-200"
                                            @click="item.quantity > 1 ? (item.quantity--) : removeCartItem(item.row_key)"
                                        >
                                            <Minus class="w-3 h-3" />
                                        </button>
                                        <input
                                            v-model.number="item.quantity"
                                            type="number"
                                            min="1"
                                            class="input input-xs join-item w-14 text-center bg-base-100 border-primary/30 font-semibold"
                                        />
                                        <button
                                            type="button"
                                            class="btn btn-xs join-item btn-ghost bg-base-200"
                                            @click="item.quantity++"
                                        >
                                            <Plus class="w-3 h-3" />
                                        </button>
                                    </div>

                                    <label class="flex items-center gap-1">
                                        <span class="text-base-content/60">₱</span>
                                        <input
                                            v-model.number="item.unit_price"
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            :disabled="item.is_freebie"
                                            class="input input-xs w-20 text-right bg-base-100 border-primary/30"
                                        />
                                    </label>

                                    <label class="flex items-center gap-1" title="Per-unit discount">
                                        <span class="text-base-content/60">-</span>
                                        <input
                                            v-model.number="item.item_discount"
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            :disabled="item.is_freebie"
                                            class="input input-xs w-16 text-right bg-base-100 border-base-300"
                                        />
                                    </label>

                                    <span :class="['font-semibold w-20 text-right', item.is_freebie ? 'text-accent' : 'text-primary']">
                                        {{ item.is_freebie ? 'FREE' : formatCurrency(Math.max(0, Number(item.unit_price || 0) - Number(item.item_discount || 0)) * Number(item.quantity || 0)) }}
                                    </span>

                                    <button
                                        type="button"
                                        :class="[
                                            'btn btn-xs gap-1',
                                            item.is_freebie ? 'btn-accent' : 'btn-ghost text-base-content/60 hover:text-accent',
                                        ]"
                                        :title="item.is_freebie ? 'Mark as Paid' : 'Toggle Freebie'"
                                        @click="toggleItemFreebie(item)"
                                    >
                                        <Gift class="w-3.5 h-3.5" />
                                    </button>

                                    <button
                                        v-if="!item.is_freebie"
                                        type="button"
                                        class="btn btn-xs btn-outline btn-accent"
                                        title="Add a separate freebie line for this plant"
                                        @click="addFreebieForItem(item)"
                                    >
                                        +Free
                                    </button>

                                    <button
                                        type="button"
                                        class="btn btn-ghost btn-xs btn-square text-base-content/55 hover:text-error"
                                        @click="removeCartItem(item.row_key)"
                                    >
                                        <X class="w-3.5 h-3.5" />
                                    </button>
                                </div>
                            </div>
                        </div>

                        <div
                            v-if="cartItems.length > 0 || willSaveEmptyOrder"
                            class="space-y-2.5 pt-1"
                        >
                            <div class="grid grid-cols-2 gap-3">
                                <fieldset class="fieldset">
                                    <legend class="fieldset-legend text-xs font-semibold">Order Discount (₱ optional)</legend>
                                    <input
                                        v-model.number="orderDiscount"
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        class="input input-xs w-full bg-base-100 border-primary/30"
                                    />
                                </fieldset>
                                <fieldset class="fieldset">
                                    <legend class="fieldset-legend text-xs font-semibold">Shipping Fee (₱ optional)</legend>
                                    <input
                                        v-model.number="shippingFee"
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        placeholder="0.00"
                                        class="input input-xs w-full bg-base-100 border-primary/30"
                                    />
                                </fieldset>
                            </div>

                            <div :class="['grid grid-cols-1 gap-3', isPickupContext ? 'sm:grid-cols-2' : '']">
                                <div class="grid grid-cols-3 gap-2">
                                    <fieldset class="fieldset col-span-2">
                                        <legend class="fieldset-legend text-xs font-semibold">
                                            {{ isPickupContext ? 'Staff 1 · Selling' : 'Sales Handler' }} <span class="text-error">*</span>
                                        </legend>
                                        <select
                                            v-model="personnelId"
                                            :class="[
                                                'select select-xs w-full bg-base-100',
                                                personnelId ? 'border-primary/30' : 'border-warning/80',
                                            ]"
                                            @change="onPrimaryHandlerChange"
                                        >
                                            <option value="">Select sales handler...</option>
                                            <option
                                                v-for="person in activePersonnel"
                                                :key="person.id"
                                                :value="person.id"
                                                :disabled="Boolean(secondaryPersonnelId) && Number(secondaryPersonnelId) === Number(person.id)"
                                            >
                                                {{ person.name }}{{ person.role === 'sales_handler' ? ` (${Math.round((person.default_commission_rate ?? 0.1) * 100)}%)` : '' }}
                                            </option>
                                        </select>
                                    </fieldset>
                                    <fieldset class="fieldset col-span-1">
                                        <legend class="fieldset-legend text-xs font-semibold">Comm Rate</legend>
                                        <input
                                            v-model="commissionRate"
                                            type="number"
                                            inputmode="decimal"
                                            step="0.01"
                                            min="0"
                                            max="1"
                                            placeholder="0.1"
                                            class="input input-xs w-full bg-base-100 border-primary/30 focus:border-primary focus:outline-none"
                                            @blur="commissionRate = parseCommissionRate(commissionRate, DEFAULT_COMMISSION_RATE)"
                                        />
                                    </fieldset>
                                </div>
                                <fieldset v-if="isPickupContext" class="fieldset">
                                    <legend class="fieldset-legend text-xs font-semibold text-primary">
                                        Staff 2 · Pick-up / Tending (optional)
                                    </legend>
                                    <select v-model="secondaryPersonnelId" class="select select-xs w-full bg-base-100 border-primary/35">
                                        <option value="">None (1 staff only)</option>
                                        <option
                                            v-for="person in activePersonnel"
                                            :key="person.id"
                                            :value="person.id"
                                            :disabled="Boolean(personnelId) && Number(personnelId) === Number(person.id)"
                                        >
                                            {{ person.name }}{{ person.role === 'sales_handler' ? ` (${Math.round((person.default_commission_rate ?? 0.1) * 100)}%)` : '' }}
                                        </option>
                                    </select>
                                </fieldset>
                            </div>
                        </div>

                        <div
                            v-if="needsSalesHandler"
                            class="rounded-box bg-warning/15 border border-warning/40 px-3 py-2 text-xs font-medium text-base-content"
                        >
                            Please select a sales handler before saving this order.
                        </div>

                        <div class="rounded-box border border-base-300 bg-base-200 p-3.5 flex flex-wrap items-center justify-between gap-3">
                            <div v-if="cartItems.length > 0" class="text-xs space-y-0.5">
                                <div class="text-base-content/75">
                                    {{ orderTotals.totalUnits }} plant(s)
                                    <template v-if="orderTotals.shipping > 0">
                                        · Ship +{{ formatCurrency(orderTotals.shipping) }}
                                    </template>
                                    · Net Total:
                                    <strong class="text-base text-primary ml-1">{{ formatCurrency(orderTotals.netTotal) }}</strong>
                                </div>
                                <div class="text-base-content/65">
                                    Est. Profit (before comm): <strong>{{ formatCurrency(orderTotals.estProfit) }}</strong>
                                    <template v-if="orderTotals.estCommission > 0 && orderStatus === 'delivered'">
                                        · Comm (from profit): <strong class="text-primary">{{ formatCurrency(orderTotals.estCommission) }}</strong>
                                    </template>
                                    <template v-else-if="orderTotals.estCommission > 0 && orderStatus !== 'cancelled'">
                                        · Est. comm on delivery: <strong>{{ formatCurrency(orderTotals.estCommission) }}</strong>
                                    </template>
                                </div>
                            </div>
                            <div v-else class="text-xs text-base-content/70">
                                {{
                                    willSaveEmptyOrder
                                        ? (orderStatus === 'will_pickup'
                                            ? 'No plants added — will save as a Will Pickup entry (add plants when customer arrives).'
                                            : 'No plants added — will save as a Will Order entry (add plants once customer confirms).')
                                        : 'No plants added — will save Customer profile only.'
                                }}
                            </div>

                            <div class="flex items-center gap-2">
                                <Button size="sm" variant="ghost" @click="clearEntryForm">
                                    <RotateCcw class="w-3.5 h-3.5" />
                                    Reset
                                </Button>
                                <Button size="sm" :disabled="!canSubmit" @click="saveAndNext">
                                    <Zap class="w-4 h-4" />
                                    {{
                                        saving
                                            ? 'Saving...'
                                            : cartItems.length > 0
                                              ? 'Save Customer + Order & Next'
                                              : willSaveEmptyOrder
                                                ? (orderStatus === 'will_pickup' ? 'Save Pick-up & Next' : 'Save Will Order & Next')
                                                : 'Save Customer & Next'
                                    }}
                                </Button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Right Column: Sticky Session Log -->
            <div class="lg:col-span-5 lg:sticky lg:top-24 space-y-2.5 lg:space-y-4">
                <div class="card card-border bg-base-100 border-primary/30 shadow-md overflow-hidden">
                    <button
                        type="button"
                        class="w-full px-4 py-3 flex items-center justify-between gap-2 text-left cursor-pointer hover:bg-base-200/40 transition-colors"
                        @click="toggleSection('session')"
                    >
                        <div class="flex items-center gap-2.5 min-w-0">
                            <History class="w-4 h-4 text-primary shrink-0" />
                            <div class="min-w-0">
                                <h2 class="font-display text-sm uppercase text-primary leading-tight">Encoded This Session</h2>
                                <p v-if="!openSections.session" class="text-[11px] text-base-content/70 truncate mt-0.5">
                                    {{ sessionSummary }}
                                </p>
                            </div>
                        </div>
                        <div class="flex items-center gap-2 shrink-0">
                            <Badge variant="primary">{{ sessionTotals.total }}</Badge>
                            <ChevronDown :class="['w-4 h-4 text-primary transition-transform duration-200', openSections.session ? 'rotate-180' : '']" />
                        </div>
                    </button>

                    <div v-show="openSections.session" class="p-4 border-t border-primary/15 space-y-4">
                        <div class="grid grid-cols-3 gap-2 rounded-box bg-base-200 p-2.5 text-center text-xs">
                            <div>
                                <div class="text-[10px] uppercase text-base-content/65">Orders</div>
                                <div class="text-base font-bold text-primary">{{ sessionTotals.ordersCount }}</div>
                            </div>
                            <div>
                                <div class="text-[10px] uppercase text-base-content/65">Customers Only</div>
                                <div class="text-base font-bold text-base-content">{{ sessionTotals.customersOnlyCount }}</div>
                            </div>
                            <div>
                                <div class="text-[10px] uppercase text-base-content/65">Revenue</div>
                                <div class="text-base font-bold text-base-content">{{ formatCurrency(sessionTotals.totalRevenue) }}</div>
                            </div>
                        </div>

                        <div v-if="sessionLog.length === 0" class="py-10 text-center text-xs text-base-content/60">
                            Entries you save during this session will appear here so you can check totals, view invoices, or undo mistakes.
                        </div>

                        <div v-else class="max-h-[520px] overflow-y-auto space-y-2.5">
                            <div
                                v-for="entry in sessionLog"
                                :key="entry.uid"
                                class="rounded-box border border-base-300 bg-base-100 p-3 space-y-1.5 text-xs"
                            >
                                <div class="flex items-start justify-between gap-2">
                                    <div>
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span class="font-semibold text-sm text-base-content">{{ entry.customer.full_name }}</span>
                                            <Badge :variant="entry.customer_created ? 'info' : 'outline'">
                                                {{ entry.customer_created ? 'New' : 'Returning' }}
                                            </Badge>
                                        </div>
                                        <div v-if="entry.customer.secondary_name" class="text-[11px] text-base-content/65">
                                            Name: {{ entry.customer.secondary_name }}
                                        </div>
                                        <div class="text-[11px] text-base-content/65">
                                            {{ entry.customer.contact_no || 'No phone' }} · {{ entry.customer.address || 'No address' }}
                                            <span v-if="entry.customer.landmark"> · Landmark: {{ entry.customer.landmark }}</span>
                                        </div>
                                    </div>
                                    <span class="text-[10px] text-base-content/55 shrink-0">{{ entry.savedAt }}</span>
                                </div>

                                <div class="flex items-center justify-between gap-2 pt-1.5 border-t border-base-200">
                                    <div v-if="entry.order" class="flex flex-wrap items-center gap-1.5">
                                        <span class="font-semibold text-primary">#{{ entry.order.id }}</span>
                                        <Badge :variant="ORDER_STATUS_BADGE_VARIANT[entry.order.status] ?? 'default'">
                                            {{ ORDER_STATUS_LABELS[entry.order.status] ?? entry.order.status }}
                                        </Badge>
                                        <span class="font-bold text-base-content">{{ formatCurrency(entry.order.net_total) }}</span>
                                    </div>
                                    <div v-else class="text-base-content/75">
                                        <Badge variant="outline">Customer profile only</Badge>
                                    </div>

                                    <div class="flex items-center gap-1 shrink-0">
                                        <Button
                                            v-if="entry.order"
                                            size="xs"
                                            variant="ghost"
                                            title="View Invoice"
                                            @click="receiptOrder = entry.order"
                                        >
                                            <Receipt class="w-3.5 h-3.5" />
                                        </Button>
                                        <Button
                                            size="xs"
                                            variant="ghost"
                                            title="Undo / Remove"
                                            @click="undoSessionEntry(entry)"
                                        >
                                            <Trash2 class="w-3.5 h-3.5 text-error" />
                                        </Button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="lg:hidden fixed bottom-0 left-0 right-0 z-20 bg-base-100/95 backdrop-blur border-t border-primary/20 px-3 pt-2 pb-[calc(0.5rem+env(safe-area-inset-bottom))] shadow-lg flex items-center justify-between gap-2">
            <div class="min-w-0 text-xs">
                <template v-if="needsSalesHandler">
                    <button
                        type="button"
                        class="text-left text-warning font-semibold truncate block w-full"
                        @click="openSections.order = true"
                    >
                        Select sales handler first
                    </button>
                    <div class="text-[11px] text-base-content/65">Tap to open Order section</div>
                </template>
                <template v-else-if="cartItems.length > 0">
                    <div class="font-bold text-primary truncate">{{ formatCurrency(orderTotals.netTotal) }}</div>
                    <div class="text-[11px] text-base-content/70">{{ orderTotals.totalUnits }} plant(s) in cart</div>
                </template>
                <template v-else>
                    <div class="font-semibold text-base-content truncate">{{ fbName.trim() || fullName.trim() || 'New Entry' }}</div>
                    <div class="text-[11px] text-base-content/65">
                        {{
                            willSaveEmptyOrder
                                ? (orderStatus === 'will_pickup' ? 'Will Pickup · No plants yet' : 'Will Order · No plants yet')
                                : 'Customer Profile Only'
                        }}
                    </div>
                </template>
            </div>
            <Button size="sm" :disabled="!canSubmit" @click="saveAndNext">
                <Zap class="w-4 h-4" />
                {{
                    saving
                        ? 'Saving...'
                        : cartItems.length > 0
                          ? 'Save Order'
                          : willSaveEmptyOrder
                            ? (orderStatus === 'will_pickup' ? 'Save Pick-up' : 'Save Will Order')
                            : 'Save Customer'
                }}
            </Button>
        </div>

        <!-- Duplicate Customer / Order Warning Dialog -->
        <div v-if="duplicatePrompt" class="modal modal-open modal-bottom sm:modal-middle">
            <div class="modal-box max-w-md max-h-[90dvh] overflow-y-auto bg-base-100 text-base-content border border-warning/40 space-y-4">
                <div class="flex items-start justify-between gap-2">
                    <div class="flex items-start gap-2">
                        <AlertTriangle class="w-5 h-5 text-warning shrink-0 mt-0.5" />
                        <div>
                            <h3 class="font-display text-sm sm:text-base uppercase text-warning">
                                {{ duplicatePrompt.type === 'customer' ? 'Possible Duplicate Customer' : 'Possible Duplicate Order' }}
                            </h3>
                            <p class="text-xs text-base-content/75 mt-0.5">{{ duplicatePrompt.message }}</p>
                        </div>
                    </div>
                    <button type="button" class="btn btn-ghost btn-xs btn-square shrink-0" @click="duplicatePrompt = null">
                        <X class="w-4 h-4" />
                    </button>
                </div>

                <div v-if="duplicatePrompt.type === 'customer'" class="space-y-2">
                    <div
                        v-for="match in duplicatePrompt.matches"
                        :key="match.id"
                        class="rounded-box border border-base-300 bg-base-200/70 p-2.5 flex items-center justify-between gap-2 text-xs"
                    >
                        <div class="min-w-0">
                            <div class="font-semibold text-base-content truncate">
                                {{ match.full_name }}
                                <span v-if="match.secondary_name" class="font-normal text-base-content/65">
                                    ({{ match.secondary_name }})
                                </span>
                            </div>
                            <div class="text-[11px] text-base-content/70 truncate">
                                {{ isNaOrBlank(match.contact_no) ? 'No phone' : match.contact_no }}
                                · {{ isNaOrBlank(match.address) ? 'No address' : match.address }}
                                · {{ match.orders_count }} order(s)
                            </div>
                            <div class="flex flex-wrap gap-1 mt-1">
                                <span
                                    v-for="reason in match.reasons"
                                    :key="reason"
                                    class="badge badge-warning badge-xs font-medium"
                                >
                                    {{ reason }}
                                </span>
                            </div>
                        </div>
                        <Button size="xs" variant="primary" class="shrink-0" @click="useDuplicatePromptCustomer(match)">
                            Use Existing
                        </Button>
                    </div>
                </div>

                <div v-else class="space-y-2">
                    <div
                        v-for="ord in duplicatePrompt.matches"
                        :key="ord.id"
                        class="rounded-box border border-base-300 bg-base-200/70 p-2.5 text-xs space-y-0.5"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-bold text-primary">Order #{{ ord.id }}</span>
                            <span class="font-semibold text-base-content">{{ formatCurrency(ord.net_total) }}</span>
                        </div>
                        <div class="text-base-content/80">{{ ord.items_summary }}</div>
                        <div class="text-[11px] text-base-content/65">Saved {{ ord.created_at_human }}</div>
                    </div>
                </div>

                <div class="modal-action flex-wrap">
                    <Button size="sm" variant="outline" @click="duplicatePrompt = null">Cancel</Button>
                    <Button
                        v-if="duplicatePrompt.type === 'customer'"
                        size="sm"
                        variant="secondary"
                        :disabled="saving"
                        @click="saveAndNext({ confirmDuplicate: true })"
                    >
                        Save as New Anyway
                    </Button>
                    <Button
                        v-else
                        size="sm"
                        variant="secondary"
                        :disabled="saving"
                        @click="saveAndNext({ confirmDuplicateOrder: true })"
                    >
                        Save Order Anyway
                    </Button>
                </div>
            </div>
            <div class="modal-backdrop bg-black/45" @click="duplicatePrompt = null" />
        </div>

        <ReceiptModal :order="receiptOrder" @close="receiptOrder = null" />
    </AppLayout>
</template>
