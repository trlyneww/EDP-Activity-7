<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import Card from '@/Components/ui/Card.vue';
import Badge from '@/Components/ui/Badge.vue';
import RevenueChart from '@/Components/Dashboard/RevenueChart.vue';
import { TREND_PERIOD_OPTIONS, normalizeTrendSeries } from '@/lib/trendSeries';
import {
    ORDER_STATUS_LABELS,
    ORDER_STATUS_BADGE_VARIANT,
    ORDER_STATUS_DOT_CLASS,
} from '@/lib/statusStyles';
import {
    TrendingUp,
    ShoppingBag,
    Sprout,
    AlertTriangle,
    Users,
    Award,
    ChevronRight,
} from 'lucide-vue-next';

const props = defineProps({
    analytics: {
        type: Object,
        required: true,
    },
});

const statusLabels = ORDER_STATUS_LABELS;
const statusVariants = ORDER_STATUS_BADGE_VARIANT;

const barPeriod = ref('monthly');
const barPeriodOptions = TREND_PERIOD_OPTIONS;
const currentBarMeta = computed(
    () => barPeriodOptions.find((t) => t.key === barPeriod.value) ?? barPeriodOptions[2],
);
const activeBarTrend = computed(() =>
    normalizeTrendSeries(barPeriod.value, {
        daily: props.analytics.daily_trend ?? [],
        weekly: props.analytics.weekly_trend ?? [],
        monthly: props.analytics.monthly_trend ?? [],
        yearly: props.analytics.yearly_trend ?? [],
    }),
);

const formatCurrency = (value) =>
    new Intl.NumberFormat('en-PH', {
        style: 'currency',
        currency: 'PHP',
    }).format(Number(value || 0));

const selectStatus = (status) => {
    router.get(
        '/',
        status && status !== 'delivered' ? { status } : {},
        { preserveState: true, preserveScroll: true },
    );
};
</script>

<template>
    <Head title="Dashboard" />

    <AppLayout>
        <template #header>
            <h1 class="font-display text-base sm:text-lg uppercase text-primary truncate">Dashboard</h1>
        </template>

        <template #actions>
            <div class="flex sm:hidden items-center gap-2 w-full">
                <span class="text-xs font-semibold text-base-content/70 shrink-0">Status</span>
                <div class="relative flex-1 min-w-0 flex items-center">
                    <span
                        :class="[
                            'w-2.5 h-2.5 rounded-full absolute left-3 pointer-events-none',
                            ORDER_STATUS_DOT_CLASS[analytics.active_status] ?? 'bg-slate-400',
                        ]"
                    />
                    <select
                        :value="analytics.active_status"
                        aria-label="Filter dashboard by order status"
                        class="select select-sm w-full pl-8 bg-base-100 border-primary/25 font-semibold text-xs text-base-content"
                        @change="selectStatus($event.target.value)"
                    >
                        <option
                            v-for="row in analytics.status_breakdown"
                            :key="row.status"
                            :value="row.status"
                        >
                            {{ statusLabels[row.status] ?? row.status }} ({{ row.order_count }})
                        </option>
                    </select>
                </div>
            </div>

            <div class="hidden sm:inline-flex join flex-wrap max-w-full">
                <button
                    v-for="row in analytics.status_breakdown"
                    :key="row.status"
                    type="button"
                    :class="[
                        'btn btn-sm join-item gap-1.5',
                        analytics.active_status === row.status ? 'btn-primary' : 'btn-ghost bg-base-200',
                    ]"
                    @click="selectStatus(row.status)"
                >
                    <span
                        :class="['w-2 h-2 rounded-full inline-block', ORDER_STATUS_DOT_CLASS[row.status] ?? 'bg-slate-400']"
                    />
                    {{ statusLabels[row.status] ?? row.status }} ({{ row.order_count }})
                </button>
            </div>
        </template>

        <!-- Compact Mobile 2x2 KPI Grid -->
        <div class="grid grid-cols-2 gap-2.5 md:hidden">
            <div class="rounded-box border border-primary/20 bg-base-100 p-2.5 shadow-2xs min-w-0">
                <div class="flex items-center justify-between gap-1 text-[11px] font-medium text-base-content/70">
                    <span class="truncate">{{ analytics.is_realized_view ? 'Net Revenue' : analytics.active_status === 'cancelled' ? 'Cancelled Value' : 'Pipeline Value' }}</span>
                    <TrendingUp class="w-3.5 h-3.5 text-primary shrink-0" />
                </div>
                <div class="mt-0.5 text-base font-bold text-base-content tabular-nums truncate">
                    {{ formatCurrency(analytics.kpis.net_revenue) }}
                </div>
                <div class="text-[10px] text-base-content/65 truncate">
                    Gross {{ formatCurrency(analytics.kpis.gross_revenue) }}
                </div>
            </div>

            <div class="rounded-box border border-primary/20 bg-base-100 p-2.5 shadow-2xs min-w-0">
                <div class="flex items-center justify-between gap-1 text-[11px] font-medium text-base-content/70">
                    <span class="truncate">{{ analytics.is_realized_view ? 'Net Profit' : analytics.active_status === 'cancelled' ? 'Cancelled Profit' : 'Projected Profit' }}</span>
                    <Award class="w-3.5 h-3.5 text-accent shrink-0" />
                </div>
                <div class="mt-0.5 text-base font-bold text-primary tabular-nums truncate">
                    {{ formatCurrency(analytics.kpis.net_profit) }}
                </div>
                <div class="text-[10px] text-base-content/65 truncate">
                    Cost {{ formatCurrency(analytics.kpis.total_cost) }}
                    <template v-if="analytics.kpis.total_general_expenses > 0">
                        · Gen. Exp {{ formatCurrency(analytics.kpis.total_general_expenses) }}
                    </template>
                    <template v-if="analytics.kpis.total_delivery_plant_losses > 0">
                        · Deliv Loss {{ formatCurrency(analytics.kpis.total_delivery_plant_losses) }}
                    </template>
                </div>
            </div>

            <div class="rounded-box border border-primary/20 bg-base-100 p-2.5 shadow-2xs min-w-0">
                <div class="flex items-center justify-between gap-1 text-[11px] font-medium text-base-content/70">
                    <span class="truncate">{{ analytics.is_realized_view ? 'Delivered Orders' : analytics.active_status === 'cancelled' ? 'Cancelled Orders' : 'Pipeline Orders' }}</span>
                    <ShoppingBag class="w-3.5 h-3.5 text-secondary shrink-0" />
                </div>
                <div class="mt-0.5 text-base font-bold text-base-content tabular-nums truncate">
                    {{ analytics.kpis.total_orders }}
                </div>
                <div class="text-[10px] text-base-content/65 truncate">
                    {{ analytics.kpis.total_items_qty }} plants · {{ analytics.kpis.pending_orders_count }} pending
                </div>
            </div>

            <div class="rounded-box border border-primary/20 bg-base-100 p-2.5 shadow-2xs min-w-0">
                <div class="flex items-center justify-between gap-1 text-[11px] font-medium text-base-content/70">
                    <span class="truncate">Stock &amp; Customers</span>
                    <Sprout class="w-3.5 h-3.5 text-primary shrink-0" />
                </div>
                <div class="mt-0.5 text-base font-bold text-base-content tabular-nums truncate">
                    {{ analytics.kpis.total_stock_units }} units
                </div>
                <div class="text-[10px] text-base-content/65 truncate">
                    {{ analytics.kpis.total_plants }} types · {{ analytics.kpis.low_stock_count }} low
                    <template v-if="analytics.kpis.total_nursery_plant_losses > 0">
                        · Loss {{ formatCurrency(analytics.kpis.total_nursery_plant_losses) }}
                    </template>
                </div>
            </div>
        </div>

        <!-- Desktop Horizontal KPI Bar -->
        <div class="hidden md:stats md:stats-horizontal shadow-sm border border-primary/20 bg-base-100 w-full">
            <div class="stat">
                <div class="stat-figure text-primary">
                    <TrendingUp class="w-6 h-6" />
                </div>
                <div class="stat-title text-base-content/70">
                    {{ analytics.is_realized_view ? 'Realized Net Revenue' : analytics.active_status === 'cancelled' ? 'Cancelled Orders Value' : 'Projected Pipeline Value' }}
                </div>
                <div class="stat-value text-2xl text-base-content">
                    {{ formatCurrency(analytics.kpis.net_revenue) }}
                </div>
                <div class="stat-desc text-base-content/65">
                    Gross {{ formatCurrency(analytics.kpis.gross_revenue) }} · Disc {{ formatCurrency(analytics.kpis.total_discounts) }}
                    <template v-if="analytics.kpis.total_shipping_fees > 0">
                        · Ship {{ formatCurrency(analytics.kpis.total_shipping_fees) }}
                    </template>
                </div>
            </div>

            <div class="stat">
                <div class="stat-figure text-accent">
                    <Award class="w-6 h-6" />
                </div>
                <div class="stat-title text-base-content/70">
                    {{ analytics.is_realized_view ? 'Realized Net Profit' : analytics.active_status === 'cancelled' ? 'Cancelled Profit' : 'Projected Profit' }}
                </div>
                <div class="stat-value text-2xl text-primary">
                    {{ formatCurrency(analytics.kpis.net_profit) }}
                </div>
                <div class="stat-desc text-base-content/65">
                    Cost {{ formatCurrency(analytics.kpis.total_cost) }} · Comm {{ formatCurrency(analytics.kpis.total_commissions) }}
                    <template v-if="analytics.kpis.total_delivery_costs > 0">
                        · Deliv {{ formatCurrency(analytics.kpis.total_delivery_costs) }}
                    </template>
                    <template v-if="analytics.kpis.total_general_expenses > 0">
                        · Gen. Exp {{ formatCurrency(analytics.kpis.total_general_expenses) }}
                    </template>
                    <template v-if="analytics.kpis.total_delivery_plant_losses > 0">
                        · Deliv Loss {{ formatCurrency(analytics.kpis.total_delivery_plant_losses) }}
                    </template>
                </div>
            </div>

            <div class="stat">
                <div class="stat-figure text-secondary">
                    <ShoppingBag class="w-6 h-6" />
                </div>
                <div class="stat-title text-base-content/70">
                    {{ analytics.is_realized_view ? 'Delivered Orders' : analytics.active_status === 'cancelled' ? 'Cancelled Orders' : 'Pipeline Orders' }}
                </div>
                <div class="stat-value text-2xl text-base-content">
                    {{ analytics.kpis.total_orders }}
                </div>
                <div class="stat-desc text-base-content/65">
                    {{ analytics.kpis.total_items_qty }} plants · Pending pipeline: {{ formatCurrency(analytics.kpis.pipeline_value) }} ({{ analytics.kpis.pending_orders_count }})
                </div>
            </div>

            <div class="stat">
                <div class="stat-figure text-primary">
                    <Sprout class="w-6 h-6" />
                </div>
                <div class="stat-title text-base-content/70">Stock &amp; Customers</div>
                <div class="stat-value text-2xl text-base-content">
                    {{ analytics.kpis.total_stock_units }} units
                </div>
                <div class="stat-desc text-base-content/65">
                    {{ analytics.kpis.total_plants }} varieties · {{ analytics.kpis.low_stock_count }} low · {{ analytics.kpis.total_customers }} customers
                    <template v-if="analytics.kpis.total_nursery_plant_losses > 0">
                        · Nursery loss {{ formatCurrency(analytics.kpis.total_nursery_plant_losses) }} ({{ analytics.kpis.total_nursery_plant_loss_units }})
                    </template>
                </div>
            </div>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
            <Card class="lg:col-span-2">
                <template #header>
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 class="text-sm font-semibold text-base-content">
                            {{ currentBarMeta.label }} Revenue, Expenses &amp; Profit
                        </h2>
                        <div class="join">
                            <button
                                v-for="opt in barPeriodOptions"
                                :key="opt.key"
                                type="button"
                                :class="[
                                    'btn btn-xs join-item',
                                    barPeriod === opt.key ? 'btn-primary' : 'btn-ghost bg-base-200',
                                ]"
                                @click="barPeriod = opt.key"
                            >
                                {{ opt.label }}
                            </button>
                        </div>
                    </div>
                </template>
                <RevenueChart
                    :data="activeBarTrend"
                    :period-label="currentBarMeta.singular"
                    :undated-count="analytics.undated_orders_count"
                />
            </Card>

            <Card>
                <template #header>
                    <h2 class="text-sm font-semibold text-base-content">Orders by Status</h2>
                </template>
                <div class="space-y-2.5">
                    <button
                        v-for="row in analytics.status_breakdown"
                        :key="row.status"
                        type="button"
                        :class="[
                            'w-full flex items-center justify-between rounded-box border px-3.5 py-2.5 text-left transition-colors cursor-pointer',
                            analytics.active_status === row.status
                                ? 'border-primary bg-primary/10'
                                : 'border-primary/15 bg-base-200/70 hover:bg-base-200',
                        ]"
                        @click="selectStatus(row.status)"
                    >
                        <div class="flex items-center gap-2.5">
                            <Badge :variant="statusVariants[row.status] ?? 'default'">
                                {{ statusLabels[row.status] ?? row.status }}
                            </Badge>
                            <span class="text-xs text-base-content/70">{{ row.order_count }} orders</span>
                        </div>
                        <span class="text-sm font-semibold text-base-content">
                            {{ formatCurrency(row.net_revenue) }}
                        </span>
                    </button>
                </div>
            </Card>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
            <Card>
                <template #header>
                    <h2 class="text-sm font-semibold text-base-content">Top Selling Plants</h2>
                </template>
                <div class="space-y-3">
                    <div
                        v-for="plant in analytics.top_plants"
                        :key="plant.id"
                        class="flex items-center justify-between text-sm border-b border-primary/10 pb-2.5 last:border-0 last:pb-0"
                    >
                        <div class="min-w-0 pr-3">
                            <div class="font-semibold text-base-content truncate">{{ plant.name }}</div>
                            <div class="text-xs text-base-content/65">
                                {{ plant.classification }} · {{ plant.units_sold }} sold
                            </div>
                        </div>
                        <div class="text-right shrink-0">
                            <div class="font-semibold text-base-content">{{ formatCurrency(plant.revenue) }}</div>
                            <div class="text-xs text-base-content/65">{{ plant.stock_quantity }} left</div>
                        </div>
                    </div>
                </div>
            </Card>

            <Card>
                <template #header>
                    <div class="flex items-center justify-between">
                        <h2 class="text-sm font-semibold text-base-content">Top Personnel (Commissions)</h2>
                        <Users class="w-4 h-4 text-base-content/50" />
                    </div>
                </template>
                <div v-if="analytics.top_personnel.length === 0" class="text-sm text-base-content/65">
                    No personnel assigned to orders yet.
                </div>
                <div v-else class="space-y-1">
                    <Link
                        v-for="person in analytics.top_personnel"
                        :key="person.id"
                        :href="`/personnel/${person.id}`"
                        class="flex items-center justify-between text-sm rounded-box px-2 py-2 -mx-2 border-b border-primary/10 last:border-0 hover:bg-base-200/70 transition-colors group"
                    >
                        <div class="min-w-0 pr-3">
                            <div class="font-semibold text-base-content group-hover:text-primary truncate">{{ person.full_name }}</div>
                            <div class="text-xs text-base-content/65">{{ person.order_count }} assigned orders</div>
                        </div>
                        <div class="flex items-center gap-1.5 shrink-0">
                            <span class="font-semibold text-primary">
                                {{ formatCurrency(person.commission_total) }}
                            </span>
                            <ChevronRight class="w-3.5 h-3.5 text-base-content/40 group-hover:text-primary transition-colors" />
                        </div>
                    </Link>
                </div>
            </Card>

            <Card>
                <template #header>
                    <div class="flex items-center justify-between">
                        <h2 class="text-sm font-semibold text-base-content">Low-Stock Alerts (≤ 5)</h2>
                        <AlertTriangle class="w-4 h-4 text-warning" />
                    </div>
                </template>
                <div v-if="analytics.low_stock_plants.length === 0" class="text-sm text-base-content/65">
                    All plants are well stocked.
                </div>
                <div v-else class="space-y-2.5">
                    <div
                        v-for="plant in analytics.low_stock_plants"
                        :key="plant.id"
                        class="flex items-center justify-between text-sm border-b border-primary/10 pb-2 last:border-0 last:pb-0"
                    >
                        <div class="min-w-0 pr-3">
                            <div class="font-semibold text-base-content truncate">{{ plant.name }}</div>
                            <div class="text-xs text-base-content/65">{{ plant.classification }}</div>
                        </div>
                        <Badge :variant="plant.stock_quantity === 0 ? 'destructive' : 'warning'">
                            {{ plant.stock_quantity }} left
                        </Badge>
                    </div>
                </div>
            </Card>
        </div>
    </AppLayout>
</template>
