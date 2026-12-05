<script setup>
import { ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import Input from '@/Components/ui/Input.vue';
import { Download, FileSpreadsheet } from 'lucide-vue-next';

const props = defineProps({
    summary: { type: Object, required: true },
    byClassification: { type: Array, required: true },
    byPriceTier: { type: Array, required: true },
    exportHistory: { type: Array, required: true },
    reportTypes: { type: Array, required: true },
    filters: { type: Object, required: true },
});

const dateFrom = ref(props.filters.date_from ?? '');
const dateTo = ref(props.filters.date_to ?? '');
const status = ref(props.filters.status || 'delivered');
const generatingType = ref(null);

const applyFilters = () => {
    router.get(
        '/reports',
        {
            date_from: dateFrom.value || undefined,
            date_to: dateTo.value || undefined,
            status: status.value || undefined,
        },
        { preserveState: true, replace: true },
    );
};

const generateReport = (reportType) => {
    generatingType.value = reportType;
    router.post(
        '/reports/export',
        {
            report_type: reportType,
            date_from: dateFrom.value || null,
            date_to: dateTo.value || null,
            status: status.value || null,
        },
        {
            preserveScroll: true,
            onFinish: () => {
                generatingType.value = null;
            },
        },
    );
};

const formatCurrency = (value) =>
    new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value || 0));

const formatBytes = (bytes) => {
    if (!bytes) return '—';
    const kb = bytes / 1024;
    return kb < 1024 ? `${kb.toFixed(1)} KB` : `${(kb / 1024).toFixed(2)} MB`;
};
</script>

<template>
    <Head title="Reports &amp; Exports" />

    <AppLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-4 w-full">
                <div>
                    <h1 class="font-display text-lg uppercase text-primary">Reports</h1>
                    <p class="text-xs text-base-content/70">Live financial breakdowns and downloadable archive</p>
                </div>

                <div class="flex flex-wrap gap-2">
                    <Button
                        v-for="rt in reportTypes"
                        :key="rt"
                        size="sm"
                        variant="outline"
                        :disabled="generatingType === rt"
                        @click="generateReport(rt)"
                    >
                        <FileSpreadsheet class="w-3.5 h-3.5" />
                        {{ generatingType === rt ? 'Generating...' : `Export ${rt.replace(' Report', '')}` }}
                    </Button>
                </div>
            </div>
        </template>

        <Card>
            <form class="flex flex-wrap items-end gap-3" @submit.prevent="applyFilters">
                <fieldset class="fieldset">
                    <legend class="fieldset-legend text-xs font-semibold">From Date</legend>
                    <Input v-model="dateFrom" type="date" />
                </fieldset>
                <fieldset class="fieldset">
                    <legend class="fieldset-legend text-xs font-semibold">To Date</legend>
                    <Input v-model="dateTo" type="date" />
                </fieldset>
                <fieldset class="fieldset">
                    <legend class="fieldset-legend text-xs font-semibold">Order Status</legend>
                    <select v-model="status" class="select bg-base-100 border-primary/30 w-auto">
                        <option value="delivered">Delivered (Realized Sales)</option>
                        <option value="will_order">Will Order (Pipeline)</option>
                        <option value="waiting_delivery">Waiting Delivery (Pipeline)</option>
                        <option value="will_pickup">Will Pickup (Pipeline)</option>
                    </select>
                </fieldset>
                <Button type="submit" variant="secondary">Apply</Button>
            </form>
        </Card>

        <div class="stats stats-vertical md:stats-horizontal shadow-sm border border-primary/20 bg-base-100 w-full">
            <div class="stat">
                <div class="stat-title text-base-content/70">Orders / Units</div>
                <div class="stat-value text-2xl">{{ summary.order_count }}</div>
                <div class="stat-desc text-base-content/65">{{ summary.units_sold }} plants sold</div>
            </div>
            <div class="stat">
                <div class="stat-title text-base-content/70">Net Revenue</div>
                <div class="stat-value text-2xl">{{ formatCurrency(summary.net_revenue) }}</div>
                <div class="stat-desc text-base-content/65">Discounts: {{ formatCurrency(summary.discounts) }}</div>
            </div>
            <div class="stat">
                <div class="stat-title text-base-content/70">Cost &amp; Commissions</div>
                <div class="stat-value text-2xl">{{ formatCurrency(summary.cost + summary.commissions) }}</div>
                <div class="stat-desc text-base-content/65">Cost {{ formatCurrency(summary.cost) }} · Comm {{ formatCurrency(summary.commissions) }}</div>
            </div>
            <div class="stat">
                <div class="stat-title text-base-content/70">Net Profit</div>
                <div class="stat-value text-2xl text-primary">{{ formatCurrency(summary.net_profit) }}</div>
            </div>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <Card>
                <template #header>
                    <h2 class="text-sm font-semibold text-base-content">Revenue by Classification</h2>
                </template>
                <div class="space-y-2.5 text-sm">
                    <div
                        v-for="row in byClassification"
                        :key="row.classification"
                        class="flex items-center justify-between border-b border-primary/10 pb-2 last:border-0 last:pb-0"
                    >
                        <div>
                            <span class="font-semibold text-base-content">{{ row.classification }}</span>
                            <span class="ml-2 text-xs text-base-content/65">{{ row.units_sold }} units</span>
                        </div>
                        <span class="font-semibold text-base-content">{{ formatCurrency(row.revenue) }}</span>
                    </div>
                </div>
            </Card>

            <Card>
                <template #header>
                    <h2 class="text-sm font-semibold text-base-content">Revenue by Price Tier</h2>
                </template>
                <div class="space-y-3 text-sm">
                    <div
                        v-for="tier in byPriceTier"
                        :key="tier.price_type"
                        class="flex items-center justify-between rounded-box border border-primary/15 bg-base-200/70 px-3.5 py-2.5"
                    >
                        <div class="flex items-center gap-2">
                            <Badge variant="outline" class="capitalize">{{ tier.price_type }}</Badge>
                            <span class="text-xs text-base-content/70">{{ tier.order_count }} orders</span>
                        </div>
                        <span class="font-semibold text-base-content">{{ formatCurrency(tier.revenue) }}</span>
                    </div>
                </div>
            </Card>
        </div>

        <Card>
            <template #header>
                <h2 class="text-sm font-semibold text-base-content">
                    Export History ({{ exportHistory.length }} stored files)
                </h2>
            </template>
            <div class="overflow-x-auto">
                <table class="table table-zebra table-sm">
                    <thead>
                        <tr class="text-xs uppercase tracking-wider text-base-content/70">
                            <th>File Name</th>
                            <th>Report Type</th>
                            <th>Exported By</th>
                            <th>Date</th>
                            <th class="text-right">Size</th>
                            <th class="text-right">Download</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="exp in exportHistory" :key="exp.id">
                            <td class="font-semibold text-base-content">{{ exp.file_name }}</td>
                            <td>
                                <Badge variant="outline">{{ exp.report_type }}</Badge>
                            </td>
                            <td class="text-xs text-base-content/75">{{ exp.exported_by }}</td>
                            <td class="text-xs text-base-content/75 whitespace-nowrap">{{ exp.exported_at }}</td>
                            <td class="text-right text-xs text-base-content/75">{{ formatBytes(exp.file_bytes) }}</td>
                            <td class="text-right">
                                <a :href="`/reports/exports/${exp.id}/download`" class="btn btn-xs btn-outline btn-primary">
                                    <Download class="w-3.5 h-3.5" />
                                    Download
                                </a>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </Card>
    </AppLayout>
</template>
