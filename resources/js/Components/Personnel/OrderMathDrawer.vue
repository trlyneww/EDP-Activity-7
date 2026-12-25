<script setup>
import Button from '@/Components/ui/Button.vue';
import { Receipt } from 'lucide-vue-next';

const props = defineProps({
    row: { type: Object, required: true },
});

const emit = defineEmits(['view-invoice']);

const formatCurrency = (value) =>
    new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value || 0));

const formatRatePct = (rate) => `${Number((Number(rate || 0) * 100).toFixed(1))}%`;
</script>

<template>
    <div class="rounded-box border border-primary/20 bg-base-200/60 p-3 space-y-2.5 text-xs">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="font-semibold text-base-content">
                Order #{{ row.order_id }} Calculation Breakdown
                <span v-if="row.status === 'partially_delivered'" class="text-warning font-normal ml-1">
                    (Partial: {{ row.delivered_qty }}/{{ row.total_qty }} delivered)
                </span>
            </div>
            <Button
                v-if="row.invoice_order"
                size="xs"
                variant="outline"
                @click="emit('view-invoice', row.invoice_order)"
            >
                <Receipt class="w-3.5 h-3.5" />
                View Invoice
            </Button>
        </div>

        <div v-if="!row.math_items?.length" class="text-base-content/60 italic">
            No plant items recorded on this order yet.
        </div>

        <template v-else>
            <!-- Mobile plant math list -->
            <div class="sm:hidden space-y-1.5">
                <div
                    v-for="item in row.math_items"
                    :key="`mob-m-${item.id}`"
                    class="rounded-lg border border-base-300 bg-base-100 px-2.5 py-2 space-y-1"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span class="font-semibold text-base-content truncate">{{ item.plant_name }}</span>
                        <span class="font-bold text-primary shrink-0 tabular-nums">{{ formatCurrency(item.line_profit) }}</span>
                    </div>
                    <div class="text-[11px] text-base-content/70 flex flex-wrap items-center justify-between gap-1 tabular-nums">
                        <span>
                            {{ item.effective_qty }} × {{ formatCurrency(item.unit_price) }}
                            <span v-if="item.item_discount > 0">(disc -{{ formatCurrency(item.item_discount) }})</span>
                            = {{ formatCurrency(item.line_sales) }}
                        </span>
                        <span>Cost {{ formatCurrency(item.line_cost) }}</span>
                    </div>
                </div>
            </div>

            <!-- Desktop plant math table -->
            <div class="hidden sm:block overflow-x-auto rounded-lg border border-base-300 bg-base-100">
                <table class="table table-xs w-full">
                    <thead>
                        <tr class="text-[10px] uppercase tracking-wider text-base-content/65">
                            <th>Plant</th>
                            <th class="text-right">Qty</th>
                            <th class="text-right">Unit Price</th>
                            <th class="text-right">Sales</th>
                            <th class="text-right">Unit Cost</th>
                            <th class="text-right">Cost</th>
                            <th class="text-right">Item Profit</th>
                        </tr>
                    </thead>
                    <tbody class="tabular-nums">
                        <tr v-for="item in row.math_items" :key="item.id">
                            <td class="font-medium text-base-content">
                                {{ item.plant_name }}
                                <span v-if="item.item_discount > 0" class="text-[10px] text-base-content/60 ml-1">
                                    (after -{{ formatCurrency(item.item_discount) }}/ea disc)
                                </span>
                            </td>
                            <td class="text-right">
                                {{ item.effective_qty }}
                                <span v-if="row.status === 'partially_delivered' && item.effective_qty !== item.quantity" class="text-base-content/50">
                                    /{{ item.quantity }}
                                </span>
                            </td>
                            <td class="text-right">{{ formatCurrency(item.unit_price) }}</td>
                            <td class="text-right font-medium">{{ formatCurrency(item.line_sales) }}</td>
                            <td class="text-right text-base-content/75">{{ formatCurrency(item.cost_price) }}</td>
                            <td class="text-right text-base-content/75">{{ formatCurrency(item.line_cost) }}</td>
                            <td class="text-right font-semibold text-primary">{{ formatCurrency(item.line_profit) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </template>

        <!-- Step-by-step Formula Bar -->
        <div class="rounded-lg border border-primary/20 bg-base-100 px-3 py-2 flex flex-wrap items-center justify-between gap-2 text-[11px] sm:text-xs tabular-nums">
            <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-base-content/80">
                <span>Sales <strong>{{ formatCurrency(row.gross_sales) }}</strong></span>
                <span v-if="Number(row.applied_discount || 0) > 0">− Disc <strong>{{ formatCurrency(row.applied_discount) }}</strong></span>
                <span v-if="Number(row.applied_shipping || 0) > 0">+ Ship <strong>{{ formatCurrency(row.applied_shipping) }}</strong></span>
                <span>= Net <strong>{{ formatCurrency(row.net_total) }}</strong></span>
                <span>− Cost <strong>{{ formatCurrency(row.total_cost) }}</strong></span>
                <span>= Profit <strong class="text-base-content">{{ formatCurrency(row.order_profit) }}</strong></span>
            </div>
            <div class="font-bold text-primary whitespace-nowrap">
                {{ formatCurrency(row.order_profit) }} × {{ formatRatePct(row.commission_rate) }} =
                <template v-if="row.is_realized">
                    {{ formatCurrency(row.commission_amount) }}
                </template>
                <template v-else>
                    <span class="text-base-content/65">Est. {{ formatCurrency(row.projected_commission) }} (pending)</span>
                </template>
            </div>
        </div>
    </div>
</template>
