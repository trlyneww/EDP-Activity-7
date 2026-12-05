<script setup>
import { ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import Input from '@/Components/ui/Input.vue';
import {
    LEAD_STATUS_LABELS,
    LEAD_STATUS_BADGE_VARIANT,
    ORDER_STATUS_LABELS,
    ORDER_STATUS_BADGE_VARIANT,
} from '@/lib/statusStyles';
import { Plus, Search, Download, History, Edit3, Trash2, X } from 'lucide-vue-next';

const props = defineProps({
    customers: { type: Object, required: true },
    leadCounts: { type: Object, required: true },
    filters: { type: Object, required: true },
});

const leadLabels = LEAD_STATUS_LABELS;
const leadVariants = LEAD_STATUS_BADGE_VARIANT;

const searchInput = ref(props.filters.search ?? '');
const showModal = ref(false);
const editingId = ref(null);
const historyDrawer = ref(null);
const loadingHistory = ref(false);

const form = useForm({
    first_name: '',
    last_name: '',
    contact_no: '',
    address: '',
    lead_status: 'new',
});

const openCreate = () => {
    editingId.value = null;
    form.reset();
    form.lead_status = 'new';
    showModal.value = true;
};

const openEdit = (c) => {
    editingId.value = c.id;
    form.first_name = c.first_name ?? '';
    form.last_name = c.last_name ?? '';
    form.contact_no = c.contact_no ?? '';
    form.address = c.address ?? '';
    form.lead_status = c.lead_status ?? 'new';
    showModal.value = true;
};

const submitCustomer = () => {
    if (editingId.value) {
        form.put(`/customers/${editingId.value}`, {
            preserveScroll: true,
            onSuccess: () => {
                showModal.value = false;
            },
        });
    } else {
        form.post('/customers', {
            preserveScroll: true,
            onSuccess: () => {
                showModal.value = false;
            },
        });
    }
};

const deleteCustomer = (c) => {
    if (confirm(`Delete customer ${c.full_name}?`)) {
        router.delete(`/customers/${c.id}`, { preserveScroll: true });
    }
};

const openHistory = async (customerId) => {
    loadingHistory.value = true;
    try {
        const res = await fetch(`/customers/${customerId}`);
        historyDrawer.value = await res.json();
    } finally {
        loadingHistory.value = false;
    }
};

const applyFilter = (leadStatus = props.filters.lead_status) => {
    router.get(
        '/customers',
        {
            search: searchInput.value || undefined,
            lead_status: leadStatus || undefined,
        },
        { preserveState: true, replace: true },
    );
};

const formatCurrency = (value) =>
    new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value || 0));
</script>

<template>
    <Head title="Customers" />

    <AppLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-4 w-full">
                <div>
                    <h1 class="font-display text-lg uppercase text-primary">Customers</h1>
                    <p class="text-xs text-base-content/70">{{ leadCounts.all }} total customer profiles</p>
                </div>

                <div class="flex items-center gap-2">
                    <a href="/customers/export/csv" class="btn btn-sm btn-outline btn-primary">
                        <Download class="w-4 h-4" />
                        Export CSV
                    </a>
                    <Button size="sm" @click="openCreate">
                        <Plus class="w-4 h-4" />
                        Add Customer
                    </Button>
                </div>
            </div>
        </template>

        <Card>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="join flex-wrap">
                    <button
                        type="button"
                        :class="['btn btn-xs sm:btn-sm join-item', !filters.lead_status ? 'btn-primary' : 'btn-ghost bg-base-200']"
                        @click="applyFilter('')"
                    >
                        All ({{ leadCounts.all }})
                    </button>
                    <button
                        v-for="(label, key) in leadLabels"
                        :key="key"
                        type="button"
                        :class="['btn btn-xs sm:btn-sm join-item', filters.lead_status === key ? 'btn-primary' : 'btn-ghost bg-base-200']"
                        @click="applyFilter(key)"
                    >
                        {{ label }} ({{ leadCounts[key] ?? 0 }})
                    </button>
                </div>

                <form class="flex gap-2 min-w-64" @submit.prevent="applyFilter()">
                    <label class="input bg-base-100 border-primary/30 flex items-center gap-2 flex-1">
                        <Search class="w-4 h-4 text-base-content/50" />
                        <input v-model="searchInput" type="search" placeholder="Search name, contact, address..." class="grow" />
                    </label>
                    <Button type="submit" variant="secondary">Search</Button>
                </form>
            </div>
        </Card>

        <Card>
            <div class="overflow-x-auto">
                <table class="table table-zebra table-sm">
                    <thead>
                        <tr class="text-xs uppercase tracking-wider text-base-content/70">
                            <th>Customer</th>
                            <th>Contact</th>
                            <th>Address</th>
                            <th>Lead Status</th>
                            <th class="text-right">Orders / Spent</th>
                            <th class="text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="c in customers.data" :key="c.id">
                            <td class="font-semibold text-base-content">{{ c.full_name }}</td>
                            <td class="text-xs text-base-content/75">{{ c.contact_no || '—' }}</td>
                            <td class="text-xs text-base-content/75 max-w-xs truncate">{{ c.address || '—' }}</td>
                            <td>
                                <Badge :variant="leadVariants[c.lead_status] ?? 'default'">
                                    {{ leadLabels[c.lead_status] ?? c.lead_status }}
                                </Badge>
                            </td>
                            <td class="text-right whitespace-nowrap">
                                <div class="font-semibold text-base-content">{{ formatCurrency(c.total_spent) }}</div>
                                <div class="text-xs text-base-content/65">{{ c.orders_count }} order(s)</div>
                            </td>
                            <td class="text-right whitespace-nowrap space-x-1">
                                <Button size="xs" variant="ghost" title="Order History" @click="openHistory(c.id)">
                                    <History class="w-3.5 h-3.5 text-primary" />
                                </Button>
                                <Button size="xs" variant="ghost" title="Edit" @click="openEdit(c)">
                                    <Edit3 class="w-3.5 h-3.5" />
                                </Button>
                                <Button size="xs" variant="ghost" title="Delete" @click="deleteCustomer(c)">
                                    <Trash2 class="w-3.5 h-3.5 text-error" />
                                </Button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div v-if="customers.links?.length > 3" class="mt-4 flex flex-wrap items-center justify-between gap-2 pt-3 border-t border-primary/15">
                <div class="text-xs text-base-content/65">Showing {{ customers.from }}–{{ customers.to }} of {{ customers.total }}</div>
                <div class="join flex-wrap">
                    <template v-for="link in customers.links" :key="link.label">
                        <Link
                            v-if="link.url"
                            :href="link.url"
                            :class="['btn btn-xs join-item', link.active ? 'btn-primary' : 'btn-ghost bg-base-200']"
                            v-html="link.label"
                        />
                    </template>
                </div>
            </div>
        </Card>

        <div v-if="showModal" class="modal modal-open">
            <div class="modal-box max-w-md bg-base-100 text-base-content border border-primary/25 space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="font-display text-base uppercase text-primary">{{ editingId ? 'Edit Customer' : 'New Customer' }}</h3>
                    <button type="button" class="btn btn-ghost btn-xs btn-square" @click="showModal = false">
                        <X class="w-4 h-4" />
                    </button>
                </div>
                <form class="space-y-3" @submit.prevent="submitCustomer">
                    <div class="grid grid-cols-2 gap-3">
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">First Name</legend>
                            <Input v-model="form.first_name" required />
                        </fieldset>
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Last Name</legend>
                            <Input v-model="form.last_name" />
                        </fieldset>
                    </div>
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Contact No</legend>
                        <Input v-model="form.contact_no" />
                    </fieldset>
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Address</legend>
                        <Input v-model="form.address" />
                    </fieldset>
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Lead Status</legend>
                        <select v-model="form.lead_status" class="select w-full bg-base-100 border-primary/30">
                            <option v-for="(label, key) in leadLabels" :key="key" :value="key">{{ label }}</option>
                        </select>
                    </fieldset>
                    <div class="modal-action">
                        <Button variant="outline" @click="showModal = false">Cancel</Button>
                        <Button type="submit" :disabled="form.processing">Save</Button>
                    </div>
                </form>
            </div>
            <div class="modal-backdrop" @click="showModal = false" />
        </div>

        <div v-if="historyDrawer" class="fixed inset-0 z-50 flex justify-end bg-neutral/60">
            <div class="w-full max-w-lg bg-base-100 text-base-content h-full overflow-y-auto shadow-2xl p-6 space-y-5 border-l border-primary/20">
                <div class="flex items-center justify-between border-b border-primary/20 pb-4">
                    <div>
                        <h3 class="font-display text-base uppercase text-primary">{{ historyDrawer.customer.full_name }}</h3>
                        <p class="text-xs text-base-content/70">
                            {{ historyDrawer.customer.contact_no || 'No contact' }} · {{ historyDrawer.customer.address || 'No address' }}
                        </p>
                    </div>
                    <button type="button" class="btn btn-ghost btn-sm btn-square" @click="historyDrawer = null">
                        <X class="w-5 h-5" />
                    </button>
                </div>

                <div v-if="historyDrawer.orders.length === 0" class="text-sm text-base-content/65">
                    No orders recorded for this customer yet.
                </div>

                <div v-else class="space-y-3">
                    <div
                        v-for="ord in historyDrawer.orders"
                        :key="ord.id"
                        class="rounded-box border border-primary/20 bg-base-200/60 p-4 space-y-2 text-xs"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-semibold text-base-content">Order #{{ ord.id }} · {{ ord.ordered_at }}</span>
                            <span class="font-semibold text-primary">{{ formatCurrency(ord.net_total) }}</span>
                        </div>
                        <div class="flex items-center gap-2 text-base-content/70 capitalize">
                            <Badge :variant="ORDER_STATUS_BADGE_VARIANT[ord.status] ?? 'default'">
                                {{ ORDER_STATUS_LABELS[ord.status] ?? ord.status }}
                            </Badge>
                            <span>Tier: {{ ord.price_type }}</span>
                        </div>
                        <ul class="space-y-1 pt-2 border-t border-primary/15">
                            <li v-for="(item, idx) in ord.items" :key="idx" class="flex justify-between">
                                <span>{{ item.quantity }}× {{ item.plant_name }}</span>
                                <span class="font-medium">{{ formatCurrency(item.unit_price) }}</span>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
