<script setup>
import { ref, watch } from 'vue';
import Button from '@/Components/ui/Button.vue';
import { ORDER_STATUS_LABELS, PRICE_TYPE_LABELS } from '@/lib/statusStyles';
import { formatInvoicePlantLabel } from '@/lib/plantSize';
import { exportInvoicePng } from '@/lib/exportInvoicePng';
import { ArrowLeftRight, DollarSign, Download, FileText, Printer, X } from 'lucide-vue-next';

const props = defineProps({
    order: {
        type: Object,
        default: null,
    },
});

const emit = defineEmits(['close']);

const viewMode = ref('choice');
const exporting = ref(false);

watch(
    () => props.order,
    (next) => {
        if (next) {
            viewMode.value = 'choice';
        }
    },
);

const formatCurrency = (value) =>
    'PHP ' +
    Number(value || 0).toLocaleString('en-US', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });

const formatInvoiceDate = (raw) => {
    if (raw && /^\d{4}-\d{2}-\d{2}/.test(String(raw))) {
        const [y, m, d] = String(raw).slice(0, 10).split('-');
        return `${m} / ${d} / ${y}`;
    }
    const now = new Date();
    const m = String(now.getMonth() + 1).padStart(2, '0');
    const d = String(now.getDate()).padStart(2, '0');
    const y = now.getFullYear();
    return `${m} / ${d} / ${y}`;
};

const lineProfit = (item) => {
    const qty = Number(item.quantity || 0);
    const total = Number(item.line_total ?? Number(item.unit_price || 0) * qty);
    const cost = Number(item.cost_price || 0) * qty;
    return total - cost;
};

const printReceipt = () => {
    window.print();
};

const handleExportPng = async (mode) => {
    if (!props.order || exporting.value) return;
    exporting.value = true;
    try {
        await exportInvoicePng(props.order, mode);
    } finally {
        exporting.value = false;
    }
};
</script>

<template>
    <div v-if="order" class="modal modal-open print:static print:bg-transparent">
        <!-- View 1: Invoice Options Chooser (Customer vs Admin) -->
        <div
            v-if="viewMode === 'choice'"
            class="modal-box max-w-lg w-[94vw] max-h-[92dvh] overflow-y-auto bg-base-100 text-base-content rounded-xl shadow-2xl p-5 sm:p-7 border border-primary/25 space-y-5"
        >
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h2 class="font-display text-xl uppercase text-primary tracking-wide">Invoice Options</h2>
                    <p class="mt-1 text-sm font-semibold text-base-content/70">
                        Order #{{ order.id }} — {{ order.customer_name || 'Customer' }}
                    </p>
                </div>
                <button
                    type="button"
                    class="btn btn-ghost btn-sm btn-square text-base-content/60 hover:text-base-content"
                    aria-label="Close invoice options"
                    @click="emit('close')"
                >
                    <X class="w-4 h-4" />
                </button>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <button
                    type="button"
                    class="group flex flex-col items-start text-left rounded-xl border-2 border-base-300 bg-base-200/70 p-5 transition-all cursor-pointer hover:border-primary hover:bg-primary/10 hover:-translate-y-0.5 hover:shadow-md"
                    @click="viewMode = 'customer'"
                >
                    <div class="w-10 h-10 rounded-lg bg-primary/15 text-primary flex items-center justify-center mb-3">
                        <FileText class="w-5 h-5" />
                    </div>
                    <div class="text-base font-extrabold text-base-content mb-1">Customer Invoice</div>
                    <p class="text-xs leading-relaxed text-base-content/70">
                        Standard customer receipt showing selling price, item quantities, and order total.
                    </p>
                </button>

                <button
                    type="button"
                    class="group flex flex-col items-start text-left rounded-xl border-2 border-base-300 bg-base-200/70 p-5 transition-all cursor-pointer hover:border-info hover:bg-info/10 hover:-translate-y-0.5 hover:shadow-md"
                    @click="viewMode = 'admin'"
                >
                    <div class="w-10 h-10 rounded-lg bg-info/15 text-info flex items-center justify-center mb-3">
                        <DollarSign class="w-5 h-5" />
                    </div>
                    <div class="text-base font-extrabold text-base-content mb-1">Admin Invoice</div>
                    <p class="text-xs leading-relaxed text-base-content/70">
                        Audit breakdown including cost price, selling price, unit profit, and total profit.
                    </p>
                </button>
            </div>

            <div class="flex justify-end pt-1">
                <Button variant="outline" size="sm" @click="emit('close')">Cancel</Button>
            </div>
        </div>

        <!-- View 2: Customer Invoice (v1 Paper Layout) -->
        <div
            v-else-if="viewMode === 'customer'"
            class="modal-box max-w-[660px] w-[96vw] max-h-[92dvh] overflow-y-auto bg-white text-[#1e2d3d] rounded-lg shadow-2xl p-5 sm:p-10 relative print:max-h-none print:w-full print:shadow-none print:p-4"
        >
            <button
                type="button"
                class="btn btn-ghost btn-sm btn-square absolute top-3.5 right-4 text-slate-500 hover:text-slate-900 print:hidden"
                aria-label="Close invoice"
                @click="emit('close')"
            >
                <X class="w-5 h-5" />
            </button>

            <div class="flex items-end justify-between mb-6 pr-8 print:pr-0">
                <div class="flex-1 h-[2px] bg-[#1e2d3d] mr-4 mb-2" />
                <div class="text-right">
                    <span
                        v-if="order.status === 'partially_delivered'"
                        class="inline-block px-2.5 py-0.5 rounded bg-amber-100 text-amber-800 border border-amber-300 text-[10px] font-extrabold uppercase tracking-wider mb-1"
                    >
                        Partially Delivered
                    </span>
                    <h2 class="text-2xl sm:text-3xl font-black tracking-wider text-[#1e2d3d] leading-none">INVOICE</h2>
                </div>
            </div>

            <div class="flex flex-col sm:flex-row justify-between gap-6 mb-7">
                <div class="flex-1">
                    <div class="text-xs font-extrabold uppercase tracking-wider text-[#1e2d3d] mb-1">ISSUED TO:</div>
                    <p class="text-sm font-bold text-slate-800">{{ order.customer_name || 'Valued Customer' }}</p>
                    <p class="text-sm text-slate-600 leading-snug">{{ order.customer_address || 'N/A' }}</p>
                    <p class="text-sm text-slate-600">{{ order.customer_contact || 'N/A' }}</p>

                    <div class="text-xs font-extrabold uppercase tracking-wider text-[#1e2d3d] mt-4 mb-1">FROM:</div>
                    <p class="text-sm font-bold text-slate-800">Leni's Nursery</p>
                    <p class="text-sm text-slate-600 leading-snug">Sitio Mabatano, Purok 7,</p>
                    <p class="text-sm text-slate-600 leading-snug">Brgy. Bubulusan, Guinobatan,</p>
                    <p class="text-sm text-slate-600 leading-snug">Albay, 4503</p>
                    <p class="text-sm text-slate-600">09764718866</p>
                </div>

                <div class="sm:text-right space-y-1.5 shrink-0">
                    <div class="text-sm font-extrabold text-[#1e2d3d]">
                        INVOICE NO: <span class="font-semibold text-slate-600 ml-1">#{{ order.id }}</span>
                    </div>
                    <div class="text-sm font-extrabold text-[#1e2d3d]">
                        DATE: <span class="font-semibold text-slate-600 ml-1">{{ formatInvoiceDate(order.ordered_at) }}</span>
                    </div>
                    <div class="text-sm font-extrabold text-[#1e2d3d]">
                        TIER:
                        <span class="font-semibold text-slate-600 ml-1">
                            {{ PRICE_TYPE_LABELS[order.price_type] ?? order.price_type }}
                        </span>
                    </div>
                </div>
            </div>

            <div class="overflow-x-auto my-6">
                <table class="w-full border-collapse text-sm">
                    <thead>
                        <tr class="bg-[#f4f6f8] border-y border-slate-200 text-[#1e2d3d] text-xs font-extrabold uppercase tracking-wider">
                            <th class="py-2.5 px-3.5 text-left">PRODUCT</th>
                            <th class="py-2.5 px-3.5 text-center">QUANTITY</th>
                            <th class="py-2.5 px-3.5 text-right">PRICE</th>
                            <th class="py-2.5 px-3.5 text-right">AMOUNT</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!order.items || order.items.length === 0">
                            <td colspan="4" class="py-6 text-center text-slate-500">No products in this order.</td>
                        </tr>
                        <tr v-for="item in order.items" :key="item.id" class="border-b border-slate-100">
                            <td class="py-3 px-3.5 font-semibold text-slate-800">
                                {{ formatInvoicePlantLabel(item.plant_name, item.plant_size) }}
                                <span
                                    v-if="item.is_freebie"
                                    class="inline-block ml-1.5 px-1.5 py-0.5 rounded bg-emerald-100 text-emerald-800 text-[10px] font-extrabold uppercase tracking-wide align-middle"
                                >
                                    Freebie
                                </span>
                                <span v-else-if="item.item_discount > 0" class="block text-[11px] font-medium text-[#075b3e]">
                                    Bulk disc -{{ formatCurrency(item.item_discount) }}/ea
                                </span>
                            </td>
                            <td class="py-3 px-3.5 text-center text-slate-700">{{ item.quantity }}</td>
                            <td class="py-3 px-3.5 text-right text-slate-700 whitespace-nowrap">
                                {{ item.is_freebie ? 'FREE' : formatCurrency(item.unit_price) }}
                            </td>
                            <td class="py-3 px-3.5 text-right font-bold text-slate-900 whitespace-nowrap">
                                {{ item.is_freebie ? 'FREE' : formatCurrency(item.line_total) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="px-3.5 space-y-2 mb-6">
                <div v-if="Number(order.order_discount || 0) > 0" class="flex items-center justify-between text-sm font-semibold text-slate-600">
                    <span>ORDER DISCOUNT</span>
                    <span>-{{ formatCurrency(order.order_discount) }}</span>
                </div>
                <div v-if="Number(order.shipping_fee || 0) > 0" class="flex items-center justify-between text-sm font-semibold text-slate-600">
                    <span>SHIPPING FEE</span>
                    <span>{{ formatCurrency(order.shipping_fee) }}</span>
                </div>
                <div class="flex items-center justify-between text-base font-extrabold text-[#1e2d3d]">
                    <span>TOTAL</span>
                    <span>{{ formatCurrency(order.net_total) }}</span>
                </div>
            </div>

            <div class="h-[2px] bg-[#1e2d3d] w-full mb-5" />

            <div class="flex flex-wrap items-center justify-between gap-2 pt-1 print:hidden">
                <button
                    type="button"
                    class="btn btn-sm btn-outline border-blue-600 text-blue-600 hover:bg-blue-600 hover:text-white"
                    @click="viewMode = 'admin'"
                >
                    <ArrowLeftRight class="w-3.5 h-3.5" />
                    Admin View
                </button>
                <div class="flex items-center gap-2 ml-auto">
                    <button
                        type="button"
                        class="btn btn-sm btn-outline border-slate-300 text-slate-700 hover:bg-slate-100"
                        @click="printReceipt"
                    >
                        <Printer class="w-3.5 h-3.5" />
                        Print
                    </button>
                    <button
                        type="button"
                        class="btn btn-sm bg-[#075b3e] hover:bg-[#06442c] text-white border-none"
                        :disabled="exporting"
                        @click="handleExportPng('customer')"
                    >
                        <Download class="w-3.5 h-3.5" />
                        {{ exporting ? 'Exporting...' : 'Export as PNG' }}
                    </button>
                </div>
            </div>
        </div>

        <!-- View 3: Admin Audit Invoice (v1 Paper Layout) -->
        <div
            v-else
            class="modal-box max-w-[860px] w-[96vw] max-h-[92dvh] overflow-y-auto bg-white text-[#1e2d3d] rounded-lg shadow-2xl p-5 sm:p-10 relative print:max-h-none print:w-full print:shadow-none print:p-4"
        >
            <button
                type="button"
                class="btn btn-ghost btn-sm btn-square absolute top-3.5 right-4 text-slate-500 hover:text-slate-900 print:hidden"
                aria-label="Close admin invoice"
                @click="emit('close')"
            >
                <X class="w-5 h-5" />
            </button>

            <div class="flex items-end justify-between mb-6 pr-8 print:pr-0">
                <div class="flex-1 h-[2px] bg-[#1e2d3d] mr-4 mb-2" />
                <div class="text-right">
                    <span class="inline-block px-2.5 py-0.5 rounded bg-blue-100 text-blue-700 text-[10px] font-extrabold uppercase tracking-wider mb-1">
                        Admin Audit View
                    </span>
                    <h2 class="text-2xl sm:text-3xl font-black tracking-wider text-[#1e2d3d] leading-none">
                        ADMIN INVOICE
                    </h2>
                </div>
            </div>

            <div class="flex flex-col sm:flex-row justify-between gap-6 mb-7">
                <div class="flex-1">
                    <div class="text-xs font-extrabold uppercase tracking-wider text-[#1e2d3d] mb-1">
                        CUSTOMER INFORMATION:
                    </div>
                    <p class="text-sm font-bold text-slate-800">{{ order.customer_name || 'Valued Customer' }}</p>
                    <p class="text-sm text-slate-600 leading-snug">{{ order.customer_address || 'N/A' }}</p>
                    <p class="text-sm text-slate-600">{{ order.customer_contact || 'N/A' }}</p>
                </div>

                <div class="sm:text-right space-y-1.5 shrink-0">
                    <div class="text-sm font-extrabold text-[#1e2d3d]">
                        ORDER NO: <span class="font-semibold text-slate-600 ml-1">#{{ order.id }}</span>
                    </div>
                    <div class="text-sm font-extrabold text-[#1e2d3d]">
                        DATE: <span class="font-semibold text-slate-600 ml-1">{{ formatInvoiceDate(order.ordered_at) }}</span>
                    </div>
                    <div class="text-sm font-extrabold text-[#1e2d3d]">
                        STATUS:
                        <span class="font-semibold text-slate-600 ml-1 uppercase">
                            {{ ORDER_STATUS_LABELS[order.status] ?? order.status }}
                        </span>
                    </div>
                    <div class="text-sm font-extrabold text-[#1e2d3d]">
                        TIER:
                        <span class="font-semibold text-slate-600 ml-1 uppercase">
                            {{ PRICE_TYPE_LABELS[order.price_type] ?? order.price_type }}
                        </span>
                    </div>
                </div>
            </div>

            <div class="overflow-x-auto my-6">
                <table class="w-full border-collapse text-sm">
                    <thead>
                        <tr class="bg-[#1e293b] text-white text-xs font-extrabold uppercase tracking-wider">
                            <th class="py-2.5 px-3 text-left">PRODUCT</th>
                            <th class="py-2.5 px-3 text-center">QTY</th>
                            <th class="py-2.5 px-3 text-right">COST PRICE</th>
                            <th class="py-2.5 px-3 text-right">SELLING PRICE</th>
                            <th class="py-2.5 px-3 text-right">TOTAL AMOUNT</th>
                            <th class="py-2.5 px-3 text-right">PROFIT</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!order.items || order.items.length === 0">
                            <td colspan="6" class="py-6 text-center text-slate-500">No products in this order.</td>
                        </tr>
                        <tr v-for="item in order.items" :key="item.id" class="border-b border-slate-100">
                            <td class="py-2.5 px-3 font-semibold text-slate-800">
                                {{ formatInvoicePlantLabel(item.plant_name, item.plant_size) }}
                                <span
                                    v-if="item.is_freebie"
                                    class="inline-block ml-1.5 px-1.5 py-0.5 rounded bg-emerald-100 text-emerald-800 text-[10px] font-extrabold uppercase tracking-wide align-middle"
                                >
                                    Freebie
                                </span>
                                <span v-else-if="item.item_discount > 0" class="block text-[11px] font-medium text-[#075b3e]">
                                    Bulk disc -{{ formatCurrency(item.item_discount) }}/ea
                                </span>
                            </td>
                            <td class="py-2.5 px-3 text-center text-slate-700">{{ item.quantity }}</td>
                            <td class="py-2.5 px-3 text-right text-slate-600 whitespace-nowrap">{{ formatCurrency(item.cost_price) }}</td>
                            <td class="py-2.5 px-3 text-right text-slate-700 whitespace-nowrap">
                                {{ item.is_freebie ? 'FREE' : formatCurrency(item.unit_price) }}
                            </td>
                            <td class="py-2.5 px-3 text-right font-bold text-slate-900 whitespace-nowrap">
                                {{ item.is_freebie ? 'FREE' : formatCurrency(item.line_total) }}
                            </td>
                            <td
                                :class="[
                                    'py-2.5 px-3 text-right font-bold whitespace-nowrap',
                                    lineProfit(item) >= 0 ? 'text-[#075b3e]' : 'text-red-700',
                                ]"
                            >
                                {{ formatCurrency(lineProfit(item)) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div
                v-if="Number(order.order_discount || 0) > 0 || Number(order.shipping_fee || 0) > 0"
                class="flex flex-wrap items-center justify-end gap-x-5 gap-y-1 px-3 text-xs font-semibold text-slate-600 mb-3"
            >
                <span v-if="Number(order.order_discount || 0) > 0">
                    Order Discount: <strong class="text-slate-800">-{{ formatCurrency(order.order_discount) }}</strong>
                </span>
                <span v-if="Number(order.shipping_fee || 0) > 0">
                    Shipping Fee: <strong class="text-[#075b3e]">+{{ formatCurrency(order.shipping_fee) }}</strong>
                </span>
            </div>

            <div class="bg-slate-50 border border-slate-200 rounded-lg p-5 my-5 grid grid-cols-2 sm:grid-cols-3 md:grid-cols-5 gap-4">
                <div>
                    <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Total Revenue</div>
                    <div class="mt-1 text-base font-extrabold text-slate-900">{{ formatCurrency(order.net_total) }}</div>
                </div>
                <div>
                    <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Total Cost</div>
                    <div class="mt-1 text-base font-extrabold text-slate-700">{{ formatCurrency(order.total_cost) }}</div>
                </div>
                <div>
                    <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Total Profit</div>
                    <div
                        :class="[
                            'mt-1 text-base font-extrabold',
                            Number(order.net_profit || 0) >= 0 ? 'text-[#075b3e]' : 'text-red-700',
                        ]"
                    >
                        {{ formatCurrency(order.net_profit) }}
                    </div>
                </div>
                <div v-if="order.personnel_name || order.secondary_personnel_name">
                    <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Staff</div>
                    <div class="mt-1 text-sm font-extrabold text-slate-900">
                        {{ [order.personnel_name, order.secondary_personnel_name].filter(Boolean).join(' & ') }}
                    </div>
                </div>
                <div v-if="order.personnel_name || order.secondary_personnel_name">
                    <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Commission</div>
                    <div class="mt-1 text-base font-extrabold text-[#075b3e]">
                        {{ formatCurrency(order.total_commission_amount ?? (Number(order.commission_amount || 0) + Number(order.secondary_commission_amount || 0))) }}
                    </div>
                    <div
                        v-if="order.personnel_name && order.secondary_personnel_name"
                        class="text-[11px] text-slate-600"
                    >
                        {{ formatCurrency(order.commission_amount) }} + {{ formatCurrency(order.secondary_commission_amount) }}
                    </div>
                </div>
            </div>

            <div class="h-[2px] bg-[#1e2d3d] w-full mb-5" />

            <div class="flex flex-wrap items-center justify-between gap-2 pt-1 print:hidden">
                <button
                    type="button"
                    class="btn btn-sm btn-outline border-[#075b3e] text-[#075b3e] hover:bg-[#075b3e] hover:text-white"
                    @click="viewMode = 'customer'"
                >
                    <ArrowLeftRight class="w-3.5 h-3.5" />
                    Customer View
                </button>
                <div class="flex items-center gap-2 ml-auto">
                    <button
                        type="button"
                        class="btn btn-sm btn-outline border-slate-300 text-slate-700 hover:bg-slate-100"
                        @click="printReceipt"
                    >
                        <Printer class="w-3.5 h-3.5" />
                        Print
                    </button>
                    <button
                        type="button"
                        class="btn btn-sm bg-blue-600 hover:bg-blue-700 text-white border-none"
                        :disabled="exporting"
                        @click="handleExportPng('admin')"
                    >
                        <Download class="w-3.5 h-3.5" />
                        {{ exporting ? 'Exporting...' : 'Export as PNG' }}
                    </button>
                </div>
            </div>
        </div>

        <div class="modal-backdrop bg-black/45 print:hidden" @click="emit('close')" />
    </div>
</template>
