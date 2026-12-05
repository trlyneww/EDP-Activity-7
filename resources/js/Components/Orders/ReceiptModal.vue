<script setup>
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import { ORDER_STATUS_LABELS, ORDER_STATUS_BADGE_VARIANT } from '@/lib/statusStyles';
import { Printer, X } from 'lucide-vue-next';

defineProps({
    order: {
        type: Object,
        default: null,
    },
});

defineEmits(['close']);

const formatCurrency = (value) =>
    new Intl.NumberFormat('en-PH', {
        style: 'currency',
        currency: 'PHP',
    }).format(Number(value || 0));

const printReceipt = () => {
    window.print();
};
</script>

<template>
    <div v-if="order" class="modal modal-open print:static print:bg-transparent">
        <div class="modal-box max-w-lg bg-base-100 text-base-content border border-primary/25 p-0 overflow-hidden print:border-0 print:shadow-none">
            <div class="flex items-center justify-between px-6 py-4 border-b border-primary/15 bg-base-200 print:hidden">
                <h3 class="text-sm font-semibold text-base-content">Order Receipt · #{{ order.id }}</h3>
                <div class="flex items-center gap-2">
                    <Button size="sm" @click="printReceipt">
                        <Printer class="w-3.5 h-3.5" />
                        Print
                    </Button>
                    <button type="button" class="btn btn-ghost btn-sm btn-square" @click="$emit('close')">
                        <X class="w-4 h-4" />
                    </button>
                </div>
            </div>

            <div class="p-6 space-y-5 text-sm">
                <div class="flex items-start justify-between border-b border-primary/20 pb-4">
                    <div class="flex items-center gap-3">
                        <img src="/images/logo.png" alt="RootStock" class="h-11 w-11 rounded-lg object-cover border border-primary/20" />
                        <div>
                            <div class="font-display text-primary text-base">ROOTSTOCK</div>
                            <div class="text-xs text-base-content/70">Order Receipt</div>
                        </div>
                    </div>
                    <div class="text-right text-xs text-base-content/80">
                        <div class="font-semibold text-base-content">Order #{{ order.id }}</div>
                        <div>Date: {{ order.ordered_at }}</div>
                        <div class="capitalize">Tier: {{ order.price_type }}</div>
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-4 text-xs">
                    <div>
                        <div class="text-base-content/60 uppercase tracking-wider">Customer</div>
                        <div class="mt-1 font-semibold text-base-content">{{ order.customer_name }}</div>
                        <div v-if="order.customer_contact" class="text-base-content/75">{{ order.customer_contact }}</div>
                        <div v-if="order.customer_address" class="text-base-content/75">{{ order.customer_address }}</div>
                    </div>
                    <div class="text-right space-y-1">
                        <div class="text-base-content/60 uppercase tracking-wider">Assigned Personnel</div>
                        <div class="font-semibold text-base-content">{{ order.personnel_name || 'Unassigned' }}</div>
                        <div>
                            <Badge :variant="ORDER_STATUS_BADGE_VARIANT[order.status] ?? 'default'">
                                {{ ORDER_STATUS_LABELS[order.status] ?? order.status }}
                            </Badge>
                        </div>
                    </div>
                </div>

                <div class="overflow-x-auto">
                    <table class="table table-xs border-y border-primary/20">
                        <thead>
                            <tr class="text-base-content/70 uppercase">
                                <th>Plant</th>
                                <th class="text-right">Qty</th>
                                <th class="text-right">Unit</th>
                                <th class="text-right">Amount</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="item in order.items" :key="item.id">
                                <td class="font-medium">{{ item.plant_name }}</td>
                                <td class="text-right">{{ item.quantity }}</td>
                                <td class="text-right">{{ formatCurrency(item.unit_price) }}</td>
                                <td class="text-right font-semibold">{{ formatCurrency(item.line_total) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="space-y-1.5 text-xs">
                    <div class="flex justify-between text-base-content/75">
                        <span>Subtotal</span>
                        <span>{{ formatCurrency(order.gross_total) }}</span>
                    </div>
                    <div class="flex justify-between text-base-content/75">
                        <span>Order Discount</span>
                        <span>-{{ formatCurrency(order.order_discount) }}</span>
                    </div>
                    <div class="flex justify-between text-base font-semibold text-base-content border-t border-primary/20 pt-2">
                        <span>Total Due</span>
                        <span class="text-primary">{{ formatCurrency(order.net_total) }}</span>
                    </div>
                </div>
            </div>
        </div>
        <div class="modal-backdrop print:hidden" @click="$emit('close')" />
    </div>
</template>
