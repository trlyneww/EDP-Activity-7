<script setup>
import { computed, ref, watch } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { formatCurrency } from '@/lib/formatters';
import { ORDER_STATUS_LABELS, ORDER_STATUS_BADGE_VARIANT } from '@/lib/statusStyles';
import { useConfirm } from '@/composables/useConfirm';
import Badge from '@/Components/ui/Badge.vue';
import {
    Calendar,
    CheckCircle2,
    Download,
    FileSpreadsheet,
    MapPin,
    Plus,
    Printer,
    Receipt,
    Store,
    Trash2,
    TrendingDown,
    Truck,
    Users,
    Wallet,
    X,
} from 'lucide-vue-next';

const props = defineProps({
    trip: {
        type: Object,
        default: null,
    },
    expenseCategories: {
        type: Array,
        default: () => [],
    },
});

const emit = defineEmits(['close', 'edit-sourcing', 'complete-delivery', 'open-receipt']);

const { confirmAction } = useConfirm();

const showQuickExpense = ref(false);
const quickExpenseForm = useForm({
    expense_date: '',
    expense_category_id: '',
    amount: '',
    description: '',
});

const tripExpenses = computed(() => props.trip?.expenses ?? []);
const tripPlantLosses = computed(() => props.trip?.plant_losses ?? []);

watch(
    () => props.trip?.id,
    (nextId, prevId) => {
        if (nextId && nextId !== prevId) {
            showQuickExpense.value = false;
            quickExpenseForm.clearErrors();
            quickExpenseForm.expense_date = props.trip?.delivery_date || new Date().toISOString().slice(0, 10);
            quickExpenseForm.expense_category_id = props.expenseCategories[0]?.id
                ? String(props.expenseCategories[0].id)
                : '';
            quickExpenseForm.amount = '';
            quickExpenseForm.description = '';
        }
    },
    { immediate: true },
);

watch(
    () => props.expenseCategories,
    (cats) => {
        if (!quickExpenseForm.expense_category_id && cats?.length) {
            quickExpenseForm.expense_category_id = String(cats[0].id);
        }
    },
    { immediate: true },
);

const toggleQuickExpenseForm = () => {
    showQuickExpense.value = !showQuickExpense.value;
    if (showQuickExpense.value && props.trip) {
        quickExpenseForm.clearErrors();
        if (!quickExpenseForm.expense_date) {
            quickExpenseForm.expense_date = props.trip.delivery_date || new Date().toISOString().slice(0, 10);
        }
        if (!quickExpenseForm.expense_category_id && props.expenseCategories.length > 0) {
            quickExpenseForm.expense_category_id = String(props.expenseCategories[0].id);
        }
    }
};

const submitQuickExpense = () => {
    if (!props.trip) return;
    quickExpenseForm
        .transform((data) => ({
            expense_date: data.expense_date,
            expense_category_id: Number(data.expense_category_id),
            delivery_id: props.trip.id,
            amount: data.amount === '' ? null : Number(data.amount),
            description: data.description || null,
        }))
        .post('/expenses', {
            preserveScroll: true,
            onSuccess: () => {
                quickExpenseForm.amount = '';
                quickExpenseForm.description = '';
                showQuickExpense.value = false;
            },
        });
};

const deleteTripExpense = async (exp) => {
    const ok = await confirmAction({
        title: 'Delete Trip Expense?',
        message: `Remove ${exp.category_name} (${formatCurrency(exp.amount)}) from Trip #${props.trip.id}?`,
        detail: 'Other Trip Expenses and Actual Net Profit will update immediately.',
        confirmText: 'Delete',
        cancelText: 'Cancel',
        variant: 'destructive',
    });
    if (!ok) return;

    router.delete(`/expenses/${exp.id}`, { preserveScroll: true });
};

const sheetRows = computed(() => props.trip?.revenue_sheet ?? []);
const sourceSubtotals = computed(() => props.trip?.source_subtotals ?? []);
const tripOrders = computed(() => props.trip?.orders ?? []);

const sheetTotals = computed(() => {
    const provided = props.trip?.revenue_sheet_totals;
    if (provided) {
        return {
            total_qty: Number(provided.total_qty || 0),
            total_capital: Number(provided.total_capital || 0),
            total_sales: Number(provided.total_sales || 0),
            total_subprofit: Number(provided.total_subprofit || 0),
            total_order_discounts: Number(provided.total_order_discounts || 0),
            total_shipping_fees: Number(provided.total_shipping_fees || 0),
        };
    }

    const rows = sheetRows.value;
    return {
        total_qty: rows.reduce((sum, r) => sum + Number(r.qty || 0), 0),
        total_capital: rows.reduce((sum, r) => sum + Number(r.total_cost || 0), 0),
        total_sales: rows.reduce((sum, r) => sum + Number(r.revenue || 0), 0),
        total_subprofit: rows.reduce((sum, r) => sum + Number(r.sub_profit || 0), 0),
        total_order_discounts: 0,
        total_shipping_fees: 0,
    };
});

const grossMarginPct = computed(() => {
    if (sheetTotals.value.total_sales <= 0) return 0;
    return ((sheetTotals.value.total_subprofit / sheetTotals.value.total_sales) * 100).toFixed(1);
});

const customerOrdersTotal = computed(() =>
    tripOrders.value.reduce((sum, ord) => sum + Number(ord.net_total || 0), 0),
);

const csvCell = (val) => {
    const str = String(val ?? '');
    if (/[",\r\n]/.test(str)) {
        return `"${str.replace(/"/g, '""')}"`;
    }
    return str;
};

const exportSummaryCsv = () => {
    if (!props.trip) return;
    const t = props.trip;
    const totals = sheetTotals.value;
    const lines = [];

    lines.push(['Delivery Summary', `Trip #${t.id}`].map(csvCell).join(','));
    lines.push(['Location', t.area ?? ''].map(csvCell).join(','));
    lines.push(['Date', t.delivery_date ?? ''].map(csvCell).join(','));
    lines.push(['Status', t.status === 'completed' ? 'Completed' : 'Scheduled'].map(csvCell).join(','));
    lines.push(['Driver', t.personnel_name ?? 'Unassigned'].map(csvCell).join(','));
    lines.push([]);

    lines.push([
        'Plant',
        'Source',
        'Subquantity',
        'QTY',
        'Capital',
        'Selling Price',
        'Total Capital',
        'Total Sales',
        'Subprofit',
    ].map(csvCell).join(','));

    for (const row of sheetRows.value) {
        lines.push([
            row.plant_name,
            row.source_name,
            row.subquantity_label || String(row.qty),
            row.qty,
            Number(row.unit_cost || 0).toFixed(2),
            Number(row.avg_unit_price || 0).toFixed(2),
            Number(row.total_cost || 0).toFixed(2),
            Number(row.revenue || 0).toFixed(2),
            Number(row.sub_profit || 0).toFixed(2),
        ].map(csvCell).join(','));
    }

    lines.push([
        'TOTAL',
        '',
        '',
        totals.total_qty,
        '',
        '',
        totals.total_capital.toFixed(2),
        totals.total_sales.toFixed(2),
        totals.total_subprofit.toFixed(2),
    ].map(csvCell).join(','));

    if (sourceSubtotals.value.length > 0) {
        lines.push([]);
        lines.push(['Source Subtotals', 'QTY', 'Total Capital', 'Total Sales', 'Subprofit', 'Share %'].map(csvCell).join(','));
        for (const src of sourceSubtotals.value) {
            lines.push([
                src.source_name,
                src.qty,
                Number(src.cost || 0).toFixed(2),
                Number(src.revenue || 0).toFixed(2),
                Number(src.sub_profit || 0).toFixed(2),
                `${src.revenue_share_pct ?? 0}%`,
            ].map(csvCell).join(','));
        }
    }

    lines.push([]);
    lines.push(['Customer Name', 'Address', 'Order Total'].map(csvCell).join(','));
    for (const ord of tripOrders.value) {
        lines.push([
            ord.customer_name,
            ord.customer_address || 'N/A',
            Number(ord.net_total || 0).toFixed(2),
        ].map(csvCell).join(','));
    }
    lines.push(['TOTAL', '', customerOrdersTotal.value.toFixed(2)].map(csvCell).join(','));

    lines.push([]);
    lines.push(['Profit & Expenses Reconciliation', 'Amount'].map(csvCell).join(','));
    lines.push(['Plant Subprofit', totals.total_subprofit.toFixed(2)].map(csvCell).join(','));
    if (totals.total_shipping_fees > 0) {
        lines.push(['Shipping Fees Collected', totals.total_shipping_fees.toFixed(2)].map(csvCell).join(','));
    }
    lines.push(['Driver Fee', (-Number(t.driver_fee || 0)).toFixed(2)].map(csvCell).join(','));
    lines.push(['Other Trip Expenses', (-Number(t.other_expenses || 0)).toFixed(2)].map(csvCell).join(','));
    if (Number(t.plant_losses_cost || 0) > 0) {
        lines.push(['Dead Plants on Trip', (-Number(t.plant_losses_cost || 0)).toFixed(2)].map(csvCell).join(','));
    }
    lines.push(['Actual Net Profit', Number(t.total_profit || 0).toFixed(2)].map(csvCell).join(','));

    if (tripExpenses.value.length > 0) {
        lines.push([]);
        lines.push(['Itemized Trip Expenses', 'Date', 'Description', 'Logged By', 'Amount'].map(csvCell).join(','));
        for (const exp of tripExpenses.value) {
            lines.push([
                exp.category_name,
                exp.expense_date,
                exp.description || '',
                exp.logged_by || '',
                Number(exp.amount || 0).toFixed(2),
            ].map(csvCell).join(','));
        }
    }

    const csvContent = `\uFEFF${lines.join('\r\n')}`;
    const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = `delivery-summary-trip-${t.id}-${t.delivery_date || 'sheet'}.csv`;
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    URL.revokeObjectURL(url);
};

const printSummary = () => {
    window.print();
};
</script>

<template>
    <div v-if="trip" class="modal modal-open modal-bottom sm:modal-middle print:static print:bg-transparent">
        <div class="modal-box max-w-5xl w-full sm:w-[96vw] max-h-[94dvh] p-0 bg-base-100 text-base-content border border-primary/25 shadow-2xl flex flex-col overflow-hidden print:max-h-none print:max-w-none print:w-full print:shadow-none print:border-0">
            <!-- Header Banner -->
            <div class="px-4 sm:px-6 py-4 bg-primary text-primary-content dark:bg-neutral dark:text-neutral-content dark:border-b dark:border-primary/25 shrink-0 print:bg-base-200 print:text-base-content print:border-b print:border-base-300">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0 space-y-1.5">
                        <div class="flex flex-wrap items-center gap-2">
                            <FileSpreadsheet class="w-5 h-5 shrink-0 opacity-90" />
                            <h2 class="font-display text-base sm:text-xl tracking-wide leading-tight">
                                Delivery Summary · Trip #{{ trip.id }}
                            </h2>
                            <span
                                :class="[
                                    'badge badge-sm font-bold border-none',
                                    trip.status === 'completed'
                                        ? 'bg-primary-content text-primary dark:bg-primary dark:text-primary-content'
                                        : 'bg-warning text-warning-content',
                                ]"
                            >
                                {{ trip.status === 'completed' ? 'Completed' : 'Scheduled' }}
                            </span>
                        </div>

                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs opacity-90">
                            <span class="inline-flex items-center gap-1 font-semibold">
                                <MapPin class="w-3.5 h-3.5 shrink-0" />
                                {{ trip.area }}
                            </span>
                            <span class="inline-flex items-center gap-1 font-semibold">
                                <Calendar class="w-3.5 h-3.5 shrink-0" />
                                {{ trip.delivery_date }}
                            </span>
                            <span v-if="trip.personnel_name" class="inline-flex items-center gap-1">
                                <Users class="w-3.5 h-3.5 shrink-0" />
                                {{ trip.personnel_name }}
                            </span>
                            <span class="inline-flex items-center gap-1">
                                <Truck class="w-3.5 h-3.5 shrink-0" />
                                {{ trip.orders_count }} order(s) · {{ trip.total_plants }} plant(s)
                            </span>
                        </div>

                        <p v-if="trip.notes" class="text-[11px] opacity-80 italic">
                            Note: {{ trip.notes }}
                        </p>
                    </div>

                    <button
                        type="button"
                        class="btn btn-ghost btn-sm btn-square text-primary-content/80 hover:text-primary-content dark:text-neutral-content/80 dark:hover:text-neutral-content shrink-0 print:hidden"
                        aria-label="Close delivery summary"
                        @click="emit('close')"
                    >
                        <X class="w-4 h-4" />
                    </button>
                </div>
            </div>

            <!-- Scrollable Content -->
            <div class="p-4 sm:p-6 space-y-5 overflow-y-auto flex-1 print:overflow-visible">
                <!-- Top KPI Summary Strip -->
                <div class="grid grid-cols-2 lg:grid-cols-4 gap-2.5 sm:gap-3">
                    <div class="card card-border bg-base-100 border-base-300 shadow-xs">
                        <div class="card-body p-3 sm:p-4 gap-0.5">
                            <span class="text-[11px] font-bold uppercase tracking-wider text-base-content/65">
                                Total Sales
                            </span>
                            <span class="text-base sm:text-xl font-extrabold text-base-content tabular-nums">
                                {{ formatCurrency(trip.total_revenue ?? (sheetTotals.total_sales + sheetTotals.total_shipping_fees)) }}
                            </span>
                            <span class="text-[11px] text-base-content/60">
                                {{ trip.orders_count }} order(s)
                                <template v-if="sheetTotals.total_shipping_fees > 0">
                                    · incl. {{ formatCurrency(sheetTotals.total_shipping_fees) }} shipping
                                </template>
                            </span>
                        </div>
                    </div>

                    <div class="card card-border bg-base-100 border-base-300 shadow-xs">
                        <div class="card-body p-3 sm:p-4 gap-0.5">
                            <span class="text-[11px] font-bold uppercase tracking-wider text-base-content/65">
                                Total Capital
                            </span>
                            <span class="text-base sm:text-xl font-extrabold text-base-content tabular-nums">
                                {{ formatCurrency(sheetTotals.total_capital) }}
                            </span>
                            <span class="text-[11px] text-base-content/60">
                                {{ sheetTotals.total_qty }} plant(s)
                            </span>
                        </div>
                    </div>

                    <div class="card card-border bg-base-100 border-base-300 shadow-xs">
                        <div class="card-body p-3 sm:p-4 gap-0.5">
                            <span class="text-[11px] font-bold uppercase tracking-wider text-base-content/65">
                                Plant Subprofit
                            </span>
                            <span class="text-base sm:text-xl font-extrabold text-base-content tabular-nums">
                                {{ formatCurrency(sheetTotals.total_subprofit) }}
                            </span>
                            <span class="text-[11px] text-base-content/60">
                                {{ grossMarginPct }}% gross margin
                            </span>
                        </div>
                    </div>

                    <div class="card card-border bg-primary/5 border-primary/35 shadow-xs">
                        <div class="card-body p-3 sm:p-4 gap-0.5">
                            <span class="text-[11px] font-bold uppercase tracking-wider text-primary">
                                Actual Net Profit
                            </span>
                            <span class="text-base sm:text-xl font-extrabold text-primary tabular-nums">
                                {{ formatCurrency(trip.total_profit) }}
                            </span>
                            <span class="text-[11px] text-base-content/65">
                                After driver &amp; trip expenses
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Section 1: Plant Sourcing & Profit Breakdown -->
                <div class="card card-border bg-base-100 border-base-300 shadow-xs">
                    <div class="px-4 py-3 border-b border-base-300 flex flex-wrap items-center justify-between gap-2 bg-base-200/50 rounded-t-box">
                        <div class="flex items-center gap-2">
                            <Store class="w-4 h-4 text-primary shrink-0" />
                            <h3 class="text-sm font-bold text-base-content">
                                Plant Sourcing &amp; Profit Breakdown
                            </h3>
                        </div>
                        <span class="badge badge-soft badge-primary badge-xs font-semibold">
                            {{ sheetRows.length }} line(s) · {{ sourceSubtotals.length }} source(s)
                        </span>
                    </div>

                    <div v-if="sheetRows.length === 0" class="p-6 text-center text-xs text-base-content/60">
                        No plant items recorded in this delivery trip yet.
                    </div>

                    <template v-else>
                        <!-- Mobile Stacked Breakdown (< 640px) -->
                        <div class="sm:hidden print:hidden divide-y divide-base-200">
                            <div
                                v-for="(row, rIdx) in sheetRows"
                                :key="`m-${row.plant_id}-${row.source_key}-${rIdx}`"
                                class="p-3 space-y-2"
                            >
                                <div class="flex items-start justify-between gap-2">
                                    <div class="min-w-0">
                                        <div class="text-xs font-bold text-base-content leading-snug">
                                            {{ row.plant_name }}
                                        </div>
                                        <div class="mt-0.5 flex flex-wrap items-center gap-1.5 text-[11px] text-base-content/70">
                                            <span>Subqty: <strong class="text-base-content">{{ row.subquantity_label || row.qty }}</strong></span>
                                            <span>·</span>
                                            <span>Qty: <strong class="text-base-content">{{ row.qty }}</strong></span>
                                            <span>·</span>
                                            <span>Cap {{ formatCurrency(row.unit_cost) }}</span>
                                            <span>·</span>
                                            <span>Sell {{ formatCurrency(row.avg_unit_price) }}</span>
                                        </div>
                                    </div>
                                    <span
                                        :class="[
                                            'badge badge-xs badge-soft font-semibold shrink-0',
                                            row.is_own ? 'badge-success' : 'badge-warning',
                                        ]"
                                    >
                                        {{ row.source_name }}
                                    </span>
                                </div>

                                <div class="grid grid-cols-3 gap-2 rounded-box bg-base-200/60 px-2.5 py-1.5 text-[11px] tabular-nums">
                                    <div>
                                        <div class="text-base-content/60">Total Capital</div>
                                        <div class="font-semibold text-base-content">{{ formatCurrency(row.total_cost) }}</div>
                                    </div>
                                    <div>
                                        <div class="text-base-content/60">Total Sales</div>
                                        <div class="font-semibold text-base-content">{{ formatCurrency(row.revenue) }}</div>
                                    </div>
                                    <div class="text-right">
                                        <div class="text-base-content/60">Subprofit</div>
                                        <div class="font-bold text-primary">{{ formatCurrency(row.sub_profit) }}</div>
                                    </div>
                                </div>
                            </div>

                            <div class="p-3 bg-base-200/80 grid grid-cols-3 gap-2 text-xs tabular-nums">
                                <div>
                                    <div class="text-[10px] font-bold uppercase text-base-content/65">Total Capital</div>
                                    <div class="font-extrabold text-base-content">{{ formatCurrency(sheetTotals.total_capital) }}</div>
                                </div>
                                <div>
                                    <div class="text-[10px] font-bold uppercase text-base-content/65">Total Sales</div>
                                    <div class="font-extrabold text-base-content">{{ formatCurrency(sheetTotals.total_sales) }}</div>
                                </div>
                                <div class="text-right">
                                    <div class="text-[10px] font-bold uppercase text-primary">Total Subprofit</div>
                                    <div class="font-extrabold text-primary">{{ formatCurrency(sheetTotals.total_subprofit) }}</div>
                                </div>
                            </div>
                        </div>

                        <!-- Desktop & Print Table (>= 640px) -->
                        <div class="hidden sm:block print:block overflow-x-auto">
                            <table class="table table-zebra table-xs sm:table-sm w-full">
                                <thead>
                                    <tr class="text-[11px] uppercase tracking-wider text-base-content/70 bg-base-200/40">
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
                                    <tr v-for="(row, rIdx) in sheetRows" :key="`${row.plant_id}-${row.source_key}-${rIdx}`">
                                        <td class="font-semibold text-base-content">{{ row.plant_name }}</td>
                                        <td>
                                            <span
                                                :class="[
                                                    'badge badge-xs badge-soft font-semibold whitespace-nowrap',
                                                    row.is_own ? 'badge-success' : 'badge-warning',
                                                ]"
                                            >
                                                {{ row.source_name }}
                                            </span>
                                        </td>
                                        <td class="text-center text-xs text-base-content/80 whitespace-nowrap tabular-nums">
                                            {{ row.subquantity_label || row.qty }}
                                        </td>
                                        <td class="text-right font-semibold tabular-nums">{{ row.qty }}</td>
                                        <td class="text-right text-base-content/80 tabular-nums">{{ formatCurrency(row.unit_cost) }}</td>
                                        <td class="text-right text-base-content/80 tabular-nums">{{ formatCurrency(row.avg_unit_price) }}</td>
                                        <td class="text-right tabular-nums">{{ formatCurrency(row.total_cost) }}</td>
                                        <td class="text-right font-semibold tabular-nums">{{ formatCurrency(row.revenue) }}</td>
                                        <td class="text-right font-bold text-primary tabular-nums">{{ formatCurrency(row.sub_profit) }}</td>
                                    </tr>
                                </tbody>
                                <tfoot>
                                    <tr class="bg-base-200/80 font-bold text-base-content border-t-2 border-base-300">
                                        <td colspan="3" class="text-right uppercase text-[11px] tracking-wider text-base-content/75">
                                            Totals
                                        </td>
                                        <td class="text-right tabular-nums">{{ sheetTotals.total_qty }}</td>
                                        <td colspan="2" />
                                        <td class="text-right tabular-nums">{{ formatCurrency(sheetTotals.total_capital) }}</td>
                                        <td class="text-right tabular-nums">{{ formatCurrency(sheetTotals.total_sales) }}</td>
                                        <td class="text-right text-primary tabular-nums">{{ formatCurrency(sheetTotals.total_subprofit) }}</td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </template>

                    <!-- Source Subtotals Strip -->
                    <div
                        v-if="sourceSubtotals.length > 0"
                        class="px-4 py-3 border-t border-base-200 bg-base-200/40 rounded-b-box flex flex-wrap items-center gap-2 text-xs"
                    >
                        <span class="text-[11px] font-bold uppercase tracking-wider text-base-content/65 mr-1">
                            By Source:
                        </span>
                        <div
                            v-for="srcSub in sourceSubtotals"
                            :key="srcSub.source_key"
                            class="rounded-field border border-base-300 bg-base-100 px-2.5 py-1 flex flex-wrap items-center gap-1.5"
                        >
                            <span
                                :class="[
                                    'badge badge-xs badge-soft font-semibold',
                                    srcSub.is_own ? 'badge-success' : 'badge-warning',
                                ]"
                            >
                                {{ srcSub.source_name }}
                            </span>
                            <span class="text-base-content/75 tabular-nums">{{ srcSub.qty }} pcs</span>
                            <span class="text-base-content/40">·</span>
                            <span class="text-base-content/80 tabular-nums">Cap {{ formatCurrency(srcSub.cost) }}</span>
                            <span class="text-base-content/40">·</span>
                            <span class="font-semibold text-base-content tabular-nums">Sales {{ formatCurrency(srcSub.revenue) }}</span>
                            <span class="font-bold text-primary tabular-nums">(+{{ formatCurrency(srcSub.sub_profit) }})</span>
                        </div>
                    </div>
                </div>

                <!-- Section 2: Customer Summary + Expenses & Profit Reconciliation -->
                <div class="grid grid-cols-1 lg:grid-cols-12 gap-4">
                    <!-- Left: Customer Summary -->
                    <div class="lg:col-span-7 card card-border bg-base-100 border-base-300 shadow-xs">
                        <div class="px-4 py-3 border-b border-base-300 flex items-center justify-between gap-2 bg-base-200/50 rounded-t-box">
                            <div class="flex items-center gap-2">
                                <Users class="w-4 h-4 text-primary shrink-0" />
                                <h3 class="text-sm font-bold text-base-content">
                                    Customer Order Summary ({{ tripOrders.length }})
                                </h3>
                            </div>
                        </div>

                        <div v-if="tripOrders.length === 0" class="p-5 text-center text-xs text-base-content/60">
                            No orders linked to this delivery trip.
                        </div>

                        <template v-else>
                            <!-- Mobile Customer Rows -->
                            <div class="sm:hidden print:hidden divide-y divide-base-200">
                                <div
                                    v-for="ord in tripOrders"
                                    :key="`mc-${ord.id}`"
                                    class="px-3.5 py-2.5 flex items-center justify-between gap-2"
                                >
                                    <div class="min-w-0">
                                        <div class="flex items-center gap-1.5">
                                            <span class="text-xs font-bold text-base-content truncate">{{ ord.customer_name }}</span>
                                            <Badge :variant="ORDER_STATUS_BADGE_VARIANT[ord.status] ?? 'default'" class="badge-xs">
                                                {{ ORDER_STATUS_LABELS[ord.status] ?? ord.status }}
                                            </Badge>
                                        </div>
                                        <div class="text-[11px] text-base-content/65 truncate mt-0.5">
                                            {{ ord.customer_address || 'No address' }}
                                        </div>
                                    </div>
                                    <div class="flex items-center gap-1.5 shrink-0">
                                        <span class="text-xs font-bold text-base-content tabular-nums">
                                            {{ formatCurrency(ord.net_total) }}
                                        </span>
                                        <button
                                            type="button"
                                            class="btn btn-ghost btn-xs btn-square print:hidden"
                                            title="View Invoice"
                                            @click="emit('open-receipt', ord.full_order ?? ord)"
                                        >
                                            <Receipt class="w-3.5 h-3.5" />
                                        </button>
                                    </div>
                                </div>
                                <div class="px-3.5 py-2.5 bg-base-200/80 flex items-center justify-between text-xs font-extrabold">
                                    <span>Total Orders ({{ tripOrders.length }})</span>
                                    <span class="text-primary tabular-nums">{{ formatCurrency(customerOrdersTotal) }}</span>
                                </div>
                            </div>

                            <!-- Desktop & Print Customer Table -->
                            <div class="hidden sm:block print:block overflow-x-auto">
                                <table class="table table-zebra table-xs sm:table-sm w-full">
                                    <thead>
                                        <tr class="text-[11px] uppercase tracking-wider text-base-content/70 bg-base-200/40">
                                            <th>Customer Name</th>
                                            <th>Address</th>
                                            <th class="text-right">Order Total</th>
                                            <th class="w-8 print:hidden" />
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr v-for="ord in tripOrders" :key="ord.id">
                                            <td class="font-semibold text-base-content">
                                                <div>{{ ord.customer_name }}</div>
                                                <div class="text-[11px] font-normal text-base-content/60">
                                                    #{{ ord.id }} · {{ ORDER_STATUS_LABELS[ord.status] ?? ord.status }}
                                                </div>
                                            </td>
                                            <td class="text-xs text-base-content/75">
                                                {{ ord.customer_address || 'N/A' }}
                                            </td>
                                            <td class="text-right font-bold text-base-content tabular-nums whitespace-nowrap">
                                                {{ formatCurrency(ord.net_total) }}
                                            </td>
                                            <td class="text-right print:hidden">
                                                <button
                                                    type="button"
                                                    class="btn btn-ghost btn-xs btn-square"
                                                    title="View Order / Invoice"
                                                    @click="emit('open-receipt', ord.full_order ?? ord)"
                                                >
                                                    <Receipt class="w-3.5 h-3.5" />
                                                </button>
                                            </td>
                                        </tr>
                                    </tbody>
                                    <tfoot>
                                        <tr class="bg-base-200/80 font-bold text-base-content border-t-2 border-base-300">
                                            <td colspan="2" class="text-right uppercase text-[11px] tracking-wider text-base-content/75">
                                                Total
                                            </td>
                                            <td class="text-right text-primary tabular-nums whitespace-nowrap">
                                                {{ formatCurrency(customerOrdersTotal) }}
                                            </td>
                                            <td class="print:hidden" />
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>
                        </template>
                    </div>

                    <!-- Right: Profit & Expenses Reconciliation -->
                    <div class="lg:col-span-5 card card-border bg-base-100 border-primary/25 shadow-xs">
                        <div class="px-4 py-3 border-b border-base-300 bg-base-200/50 rounded-t-box">
                            <h3 class="text-sm font-bold text-base-content">
                                Profit &amp; Expenses Breakdown
                            </h3>
                        </div>

                        <div class="card-body p-4 space-y-2 text-xs sm:text-sm">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-base-content/80">Plant Subprofit</span>
                                <span class="font-bold text-base-content tabular-nums">
                                    {{ formatCurrency(sheetTotals.total_subprofit) }}
                                </span>
                            </div>

                            <div v-if="sheetTotals.total_shipping_fees > 0" class="flex items-center justify-between gap-2">
                                <span class="text-base-content/80">Shipping Fees Collected</span>
                                <span class="font-semibold text-primary tabular-nums">
                                    +{{ formatCurrency(sheetTotals.total_shipping_fees) }}
                                </span>
                            </div>

                            <div class="flex items-center justify-between gap-2">
                                <span class="text-base-content/80">
                                    Driver Fee
                                    <span v-if="trip.personnel_name" class="text-[11px] text-base-content/60">
                                        ({{ trip.personnel_name }})
                                    </span>
                                </span>
                                <span
                                    v-if="Number(trip.driver_fee || 0) > 0"
                                    class="font-semibold text-warning tabular-nums"
                                >
                                    -{{ formatCurrency(trip.driver_fee) }}
                                </span>
                                <span v-else-if="trip.status !== 'completed'" class="text-xs italic text-base-content/55">
                                    TBD
                                </span>
                                <span v-else class="text-base-content/55 tabular-nums">
                                    {{ formatCurrency(0) }}
                                </span>
                            </div>

                            <div class="flex items-center justify-between gap-2">
                                <span class="text-base-content/80">Other Trip Expenses</span>
                                <span
                                    :class="[
                                        'tabular-nums',
                                        Number(trip.other_expenses || 0) > 0 ? 'font-semibold text-warning' : 'text-base-content/55',
                                    ]"
                                >
                                    {{ Number(trip.other_expenses || 0) > 0 ? `-${formatCurrency(trip.other_expenses)}` : formatCurrency(0) }}
                                </span>
                            </div>

                            <div v-if="Number(trip.plant_losses_cost || 0) > 0" class="flex items-center justify-between gap-2">
                                <span class="text-base-content/80">
                                    Dead Plants on Trip
                                    <span class="text-[11px] text-base-content/60">({{ trip.plant_losses_units }} plant(s))</span>
                                </span>
                                <span class="font-semibold text-error tabular-nums">
                                    -{{ formatCurrency(trip.plant_losses_cost) }}
                                </span>
                            </div>

                            <div class="divider my-1" />

                            <div class="flex items-baseline justify-between gap-2">
                                <span class="text-sm font-extrabold text-base-content">Actual Net Profit</span>
                                <span class="text-lg font-extrabold text-primary tabular-nums">
                                    {{ formatCurrency(trip.total_profit) }}
                                </span>
                            </div>

                            <div class="pt-2 space-y-1 text-[11px] text-base-content/65">
                                <p v-if="sheetTotals.total_order_discounts > 0">
                                    Includes {{ formatCurrency(sheetTotals.total_order_discounts) }} in order discounts already deducted from Total Sales.
                                </p>
                            </div>

                            <!-- Itemized Trip Expense History -->
                            <div class="pt-2 border-t border-base-200 space-y-2">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="inline-flex items-center gap-1.5 text-xs font-bold uppercase tracking-wider text-base-content/80">
                                        <Wallet class="w-3.5 h-3.5 text-warning" />
                                        Trip Expense History ({{ tripExpenses.length }})
                                    </span>
                                    <button
                                        v-if="expenseCategories.length > 0"
                                        type="button"
                                        class="btn btn-xs btn-outline btn-primary gap-1 print:hidden"
                                        @click="toggleQuickExpenseForm"
                                    >
                                        <Plus class="w-3 h-3" />
                                        {{ showQuickExpense ? 'Cancel' : 'Add Expense' }}
                                    </button>
                                </div>

                                <form
                                    v-if="showQuickExpense"
                                    class="rounded-box border border-primary/25 bg-base-200/70 p-2.5 space-y-2 print:hidden"
                                    @submit.prevent="submitQuickExpense"
                                >
                                    <div class="grid grid-cols-2 gap-2">
                                        <div>
                                            <label class="block text-[10px] font-semibold uppercase text-base-content/65 mb-0.5">Category</label>
                                            <select
                                                v-model="quickExpenseForm.expense_category_id"
                                                class="select select-xs w-full bg-base-100 border-primary/30"
                                                required
                                            >
                                                <option v-for="cat in expenseCategories" :key="cat.id" :value="String(cat.id)">
                                                    {{ cat.name }}
                                                </option>
                                            </select>
                                        </div>
                                        <div>
                                            <label class="block text-[10px] font-semibold uppercase text-base-content/65 mb-0.5">Amount (₱)</label>
                                            <input
                                                v-model="quickExpenseForm.amount"
                                                type="number"
                                                step="0.01"
                                                min="0.01"
                                                placeholder="0.00"
                                                class="input input-xs w-full bg-base-100 border-primary/30"
                                                required
                                            />
                                        </div>
                                    </div>
                                    <div class="grid grid-cols-5 gap-2 items-end">
                                        <div class="col-span-2">
                                            <label class="block text-[10px] font-semibold uppercase text-base-content/65 mb-0.5">Date</label>
                                            <input
                                                v-model="quickExpenseForm.expense_date"
                                                type="date"
                                                class="input input-xs w-full bg-base-100 border-primary/30"
                                                required
                                            />
                                        </div>
                                        <div class="col-span-3">
                                            <label class="block text-[10px] font-semibold uppercase text-base-content/65 mb-0.5">Note</label>
                                            <input
                                                v-model="quickExpenseForm.description"
                                                type="text"
                                                placeholder="Fuel, lunch, toll..."
                                                class="input input-xs w-full bg-base-100 border-primary/30"
                                            />
                                        </div>
                                    </div>
                                    <p v-if="quickExpenseForm.errors.amount" class="text-[11px] text-error">
                                        {{ quickExpenseForm.errors.amount }}
                                    </p>
                                    <div class="flex justify-end">
                                        <button
                                            type="submit"
                                            class="btn btn-xs btn-primary"
                                            :disabled="quickExpenseForm.processing"
                                        >
                                            {{ quickExpenseForm.processing ? 'Saving...' : 'Save Expense' }}
                                        </button>
                                    </div>
                                </form>

                                <div v-if="tripExpenses.length === 0" class="text-[11px] text-base-content/55 italic">
                                    No itemized trip expenses recorded yet.
                                </div>

                                <div v-else class="space-y-1.5 max-h-48 overflow-y-auto print:max-h-none print:overflow-visible">
                                    <div
                                        v-for="exp in tripExpenses"
                                        :key="exp.id"
                                        class="rounded-field border border-base-300 bg-base-200/50 px-2.5 py-1.5 flex items-center justify-between gap-2 text-xs"
                                    >
                                        <div class="min-w-0">
                                            <div class="flex flex-wrap items-center gap-1.5">
                                                <span class="badge badge-xs badge-soft badge-primary font-semibold">
                                                    {{ exp.category_name }}
                                                </span>
                                                <span class="text-[11px] text-base-content/60 tabular-nums">{{ exp.expense_date }}</span>
                                            </div>
                                            <div v-if="exp.description || exp.logged_by" class="text-[11px] text-base-content/75 truncate mt-0.5">
                                                <span v-if="exp.description">{{ exp.description }}</span>
                                                <span v-if="exp.logged_by" class="text-base-content/55">
                                                    {{ exp.description ? ` · ${exp.logged_by}` : exp.logged_by }}
                                                </span>
                                            </div>
                                        </div>
                                        <div class="flex items-center gap-1 shrink-0">
                                            <span class="font-bold text-warning tabular-nums">
                                                -{{ formatCurrency(exp.amount) }}
                                            </span>
                                            <button
                                                type="button"
                                                class="btn btn-ghost btn-xs btn-square text-error print:hidden"
                                                title="Delete expense"
                                                @click="deleteTripExpense(exp)"
                                            >
                                                <Trash2 class="w-3.5 h-3.5" />
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div v-if="tripPlantLosses.length > 0" class="pt-2 border-t border-base-200 space-y-2">
                                <span class="inline-flex items-center gap-1.5 text-xs font-bold uppercase tracking-wider text-error">
                                    <TrendingDown class="w-3.5 h-3.5" />
                                    Dead Plants on Trip ({{ tripPlantLosses.length }})
                                </span>
                                <div class="space-y-1.5">
                                    <div
                                        v-for="loss in tripPlantLosses"
                                        :key="loss.id"
                                        class="rounded-field border border-error/25 bg-error/5 px-2.5 py-1.5 flex items-center justify-between gap-2 text-xs"
                                    >
                                        <div class="min-w-0">
                                            <div class="font-semibold text-base-content truncate">{{ loss.items_summary }}</div>
                                            <div class="text-[11px] text-base-content/65">
                                                {{ loss.lost_at }}
                                                <template v-if="loss.notes"> · {{ loss.notes }}</template>
                                            </div>
                                        </div>
                                        <span class="font-bold text-error tabular-nums shrink-0">
                                            -{{ formatCurrency(loss.total_cost) }}
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Footer Actions -->
            <div class="px-4 sm:px-6 py-3 border-t border-base-300 bg-base-200/60 flex flex-wrap items-center justify-between gap-2 shrink-0 print:hidden">
                <div class="flex flex-wrap items-center gap-2">
                    <template v-if="trip.status !== 'completed'">
                        <button
                            type="button"
                            class="btn btn-sm btn-outline btn-primary gap-1.5"
                            @click="emit('edit-sourcing', trip)"
                        >
                            <Store class="w-3.5 h-3.5" />
                            Edit Sourcing
                        </button>
                        <button
                            type="button"
                            class="btn btn-sm btn-primary gap-1.5"
                            @click="emit('complete-delivery', trip)"
                        >
                            <CheckCircle2 class="w-3.5 h-3.5" />
                            Complete Delivery
                        </button>
                    </template>
                </div>

                <div class="flex flex-wrap items-center gap-2 ml-auto">
                    <button
                        type="button"
                        class="btn btn-sm btn-outline gap-1.5"
                        @click="exportSummaryCsv"
                    >
                        <Download class="w-3.5 h-3.5" />
                        Export CSV
                    </button>
                    <button
                        type="button"
                        class="btn btn-sm btn-outline gap-1.5"
                        @click="printSummary"
                    >
                        <Printer class="w-3.5 h-3.5" />
                        Print
                    </button>
                    <button
                        type="button"
                        class="btn btn-sm btn-ghost"
                        @click="emit('close')"
                    >
                        Close
                    </button>
                </div>
            </div>
        </div>

        <div class="modal-backdrop bg-black/50 print:hidden" @click="emit('close')" />
    </div>
</template>
