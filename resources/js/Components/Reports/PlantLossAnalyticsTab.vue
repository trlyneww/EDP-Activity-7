<script setup>
import { computed } from 'vue';
import Card from '@/Components/ui/Card.vue';
import Badge from '@/Components/ui/Badge.vue';
import CompactStatStrip from '@/Components/ui/CompactStatStrip.vue';
import { formatCompactCurrency } from '@/lib/formatters';
import { plantSizeBadgeClass } from '@/lib/plantSize';
import { Sprout, TrendingDown, Truck } from 'lucide-vue-next';

const props = defineProps({
    analytics: {
        type: Object,
        default: () => ({ summary: {}, byLocation: [], topPlants: [], recentLosses: [] }),
    },
});

const formatCurrency = (value) =>
    new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value || 0));

const summary = computed(() => props.analytics?.summary ?? {});
const byLocation = computed(() => props.analytics?.byLocation ?? []);
const topPlants = computed(() => props.analytics?.topPlants ?? []);
const recentLosses = computed(() => props.analytics?.recentLosses ?? []);

const stats = computed(() => [
    {
        label: 'Total Units Lost',
        mobileLabel: 'Lost',
        value: summary.value.total_units ?? 0,
        valueClass: 'text-error',
        desc: `${summary.value.total_records ?? 0} loss record(s)`,
    },
    {
        label: 'Total Loss Value',
        mobileLabel: 'Total',
        value: formatCurrency(summary.value.total_cost ?? 0),
        mobileValue: formatCompactCurrency(summary.value.total_cost ?? 0),
        valueClass: 'text-error',
        title: formatCurrency(summary.value.total_cost ?? 0),
    },
    {
        label: 'Nursery Losses',
        mobileLabel: 'Nursery',
        value: formatCurrency(summary.value.nursery_cost ?? 0),
        mobileValue: formatCompactCurrency(summary.value.nursery_cost ?? 0),
        desc: `${summary.value.nursery_units ?? 0} unit(s) · tracked separately`,
        title: formatCurrency(summary.value.nursery_cost ?? 0),
    },
    {
        label: 'Delivery Losses',
        mobileLabel: 'Delivery',
        value: formatCurrency(summary.value.delivery_cost ?? 0),
        mobileValue: formatCompactCurrency(summary.value.delivery_cost ?? 0),
        valueClass: 'text-warning',
        desc: `${summary.value.delivery_units ?? 0} unit(s) · deducted from profit`,
        title: formatCurrency(summary.value.delivery_cost ?? 0),
    },
]);
</script>

<template>
    <div class="space-y-4">
        <CompactStatStrip :items="stats" />

        <div class="grid grid-cols-1 lg:grid-cols-12 gap-4 items-start">
            <Card class="lg:col-span-4 border-primary/20 bg-base-100">
                <template #header>
                    <h2 class="font-display text-sm uppercase text-primary">Nursery vs. Delivery</h2>
                </template>
                <div class="space-y-3">
                    <div
                        v-for="row in byLocation"
                        :key="row.location"
                        class="rounded-box border border-base-300 bg-base-200/60 p-3 space-y-2"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <span class="inline-flex items-center gap-1.5 font-semibold text-sm text-base-content">
                                <Truck v-if="row.location === 'delivery'" class="w-4 h-4 text-warning" />
                                <Sprout v-else class="w-4 h-4 text-primary" />
                                {{ row.label }}
                            </span>
                            <Badge :variant="row.location === 'delivery' ? 'warning' : 'default'">
                                {{ row.share_pct }}%
                            </Badge>
                        </div>
                        <div class="flex items-baseline justify-between text-xs">
                            <span class="text-base-content/70">{{ row.units }} unit(s) lost</span>
                            <strong class="text-base text-base-content">{{ formatCurrency(row.cost) }}</strong>
                        </div>
                        <progress
                            :class="['progress w-full h-2', row.location === 'delivery' ? 'progress-warning' : 'progress-primary']"
                            :value="row.share_pct"
                            max="100"
                        />
                    </div>
                    <p class="text-[11px] text-base-content/65">
                        Only <strong>Delivery</strong> plant losses are subtracted from Net Profit. <strong>Nursery</strong> losses reduce inventory stock and are tracked separately here.
                    </p>
                </div>
            </Card>

            <Card class="lg:col-span-8 border-primary/20 bg-base-100">
                <template #header>
                    <div class="flex items-center gap-2">
                        <TrendingDown class="w-4 h-4 text-error" />
                        <h2 class="font-display text-sm uppercase text-primary">Top Affected Plants</h2>
                    </div>
                </template>
                <div v-if="topPlants.length === 0" class="py-8 text-center text-xs text-base-content/60">
                    No plant losses recorded for this period.
                </div>
                <div v-else class="overflow-x-auto">
                    <table class="table table-sm table-zebra">
                        <thead>
                            <tr class="text-xs uppercase tracking-wider text-base-content/70">
                                <th>Plant</th>
                                <th>Category</th>
                                <th class="text-right">Nursery</th>
                                <th class="text-right">Delivery</th>
                                <th class="text-right">Total Qty</th>
                                <th class="text-right">Loss Value</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="p in topPlants" :key="p.plant_id">
                                <td class="font-semibold text-base-content">
                                    <span>{{ p.plant_name }}</span>
                                    <span v-if="p.plant_size" :class="['ml-1.5', plantSizeBadgeClass(p.plant_size)]">{{ p.plant_size }}</span>
                                </td>
                                <td class="text-xs text-base-content/70">{{ p.classification }}</td>
                                <td class="text-right text-xs">{{ p.nursery_units }}</td>
                                <td class="text-right text-xs text-warning font-medium">{{ p.delivery_units }}</td>
                                <td class="text-right font-semibold text-error">{{ p.total_units }}</td>
                                <td class="text-right font-semibold whitespace-nowrap">{{ formatCurrency(p.total_cost) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </Card>
        </div>

        <Card class="border-primary/20 bg-base-100">
            <template #header>
                <div class="flex items-center gap-2">
                    <h2 class="font-display text-sm uppercase text-primary">Recent Loss Records</h2>
                    <Badge variant="outline">{{ recentLosses.length }}</Badge>
                </div>
            </template>
            <div v-if="recentLosses.length === 0" class="py-8 text-center text-xs text-base-content/60">
                No plant loss records for this date range.
            </div>
            <div v-else class="overflow-x-auto">
                <table class="table table-sm table-zebra">
                    <thead>
                        <tr class="text-xs uppercase tracking-wider text-base-content/70">
                            <th>Date</th>
                            <th>Where</th>
                            <th>Plants</th>
                            <th>Trip / Notes</th>
                            <th class="text-center">Units</th>
                            <th class="text-right">Loss Value</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="loss in recentLosses" :key="loss.id">
                            <td class="whitespace-nowrap font-semibold">{{ loss.lost_at }}</td>
                            <td class="whitespace-nowrap">
                                <Badge :variant="loss.location === 'delivery' ? 'warning' : 'default'">
                                    {{ loss.location === 'delivery' ? 'Delivery' : 'Nursery' }}
                                </Badge>
                            </td>
                            <td class="text-xs font-medium text-base-content">{{ loss.items_summary }}</td>
                            <td class="text-xs text-base-content/70">
                                <span v-if="loss.delivery_label" class="font-semibold text-primary block">{{ loss.delivery_label }}</span>
                                <span v-if="loss.notes">{{ loss.notes }}</span>
                                <span v-if="!loss.delivery_label && !loss.notes">—</span>
                            </td>
                            <td class="text-center font-semibold text-error">-{{ loss.total_units }}</td>
                            <td class="text-right font-semibold whitespace-nowrap">{{ formatCurrency(loss.total_cost) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </Card>
    </div>
</template>
