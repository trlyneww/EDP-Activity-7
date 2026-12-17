<script setup>
import { computed, nextTick, onBeforeUnmount, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Input from '@/Components/ui/Input.vue';
import SortableHeader from '@/Components/ui/SortableHeader.vue';
import CompactStatStrip from '@/Components/ui/CompactStatStrip.vue';
import { useConfirm } from '@/composables/useConfirm';
import { formatCurrency, formatCompactCurrency } from '@/lib/formatters';
import {
    Plus,
    Search,
    Download,
    Edit3,
    Trash2,
    Wallet,
    Calendar,
    Tag,
    Truck,
    X,
} from 'lucide-vue-next';

const props = defineProps({
    expenses: { type: Object, required: true },
    summary: { type: Object, required: true },
    categories: { type: Array, default: () => [] },
    deliveries: { type: Array, default: () => [] },
    filters: { type: Object, required: true },
});

const { confirmAction } = useConfirm();

const searchInput = ref(props.filters.search ?? '');
const scopeFilter = ref(props.filters.scope ?? 'all');
const categoryFilter = ref(props.filters.category_id ? String(props.filters.category_id) : '');
const dateFrom = ref(props.filters.date_from ?? '');
const dateTo = ref(props.filters.date_to ?? '');
const sortBy = ref(props.filters.sort ?? 'expense_date');
const sortDir = ref(props.filters.dir ?? 'desc');

const showModal = ref(false);
const editingId = ref(null);
const showCategoryModal = ref(false);
const showInlineCategory = ref(false);
const inlineCategoryNotice = ref('');
const inlineCategoryInput = ref(null);
const modalCategoryInput = ref(null);
let inlineNoticeTimer = null;

const clearInlineNotice = () => {
    if (inlineNoticeTimer !== null) {
        clearTimeout(inlineNoticeTimer);
        inlineNoticeTimer = null;
    }
    inlineCategoryNotice.value = '';
};

const setInlineNotice = (msg) => {
    clearInlineNotice();
    inlineCategoryNotice.value = msg;
    inlineNoticeTimer = setTimeout(() => {
        inlineCategoryNotice.value = '';
        inlineNoticeTimer = null;
    }, 3000);
};

onBeforeUnmount(() => {
    clearInlineNotice();
});

const todayStr = () => new Date().toISOString().slice(0, 10);

const form = useForm({
    expense_date: todayStr(),
    expense_category_id: props.categories[0]?.id ? String(props.categories[0].id) : '',
    delivery_id: '',
    amount: '',
    description: '',
});

const categoryForm = useForm({
    name: '',
});

const expenseStats = computed(() => [
    {
        label: 'Total Expenses',
        mobileLabel: 'Total',
        value: formatCurrency(props.summary.total_expenses),
        mobileValue: formatCompactCurrency(props.summary.total_expenses),
        valueClass: 'text-warning',
        icon: Wallet,
        iconClass: 'text-warning',
        title: formatCurrency(props.summary.total_expenses),
    },
    {
        label: 'General Daily',
        mobileLabel: 'Daily',
        value: formatCurrency(props.summary.general_expenses),
        mobileValue: formatCompactCurrency(props.summary.general_expenses),
        title: formatCurrency(props.summary.general_expenses),
    },
    {
        label: 'Delivery Trips',
        mobileLabel: 'Delivery',
        value: formatCurrency(props.summary.delivery_expenses),
        mobileValue: formatCompactCurrency(props.summary.delivery_expenses),
        icon: Truck,
        iconClass: 'text-primary',
        title: formatCurrency(props.summary.delivery_expenses),
    },
    {
        label: 'Recorded Entries',
        mobileLabel: 'Entries',
        value: props.summary.count,
        valueClass: 'text-primary',
    },
]);

const hasActiveFilters = computed(() =>
    Boolean(
        searchInput.value.trim()
        || (scopeFilter.value && scopeFilter.value !== 'all')
        || categoryFilter.value
        || dateFrom.value
        || dateTo.value,
    ),
);

const buildFilterQuery = () => ({
    search: searchInput.value || undefined,
    scope: scopeFilter.value && scopeFilter.value !== 'all' ? scopeFilter.value : undefined,
    category_id: categoryFilter.value || undefined,
    date_from: dateFrom.value || undefined,
    date_to: dateTo.value || undefined,
    sort: sortBy.value,
    dir: sortDir.value,
});

const applyFilters = () => {
    router.get('/expenses', buildFilterQuery(), { preserveState: true, preserveScroll: true });
};

const clearFilters = () => {
    searchInput.value = '';
    scopeFilter.value = 'all';
    categoryFilter.value = '';
    dateFrom.value = '';
    dateTo.value = '';
    applyFilters();
};

const toggleSort = (col) => {
    if (sortBy.value === col) {
        sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc';
    } else {
        sortBy.value = col;
        sortDir.value = col === 'expense_date' || col === 'amount' ? 'desc' : 'asc';
    }
    applyFilters();
};

const exportCsvUrl = computed(() => {
    const params = new URLSearchParams();
    if (searchInput.value) params.set('search', searchInput.value);
    if (scopeFilter.value && scopeFilter.value !== 'all') params.set('scope', scopeFilter.value);
    if (categoryFilter.value) params.set('category_id', categoryFilter.value);
    if (dateFrom.value) params.set('date_from', dateFrom.value);
    if (dateTo.value) params.set('date_to', dateTo.value);
    const qs = params.toString();
    return qs ? `/expenses/export/csv?${qs}` : '/expenses/export/csv';
});

const closeExpenseModal = () => {
    showModal.value = false;
    showInlineCategory.value = false;
    clearInlineNotice();
    categoryForm.reset();
    categoryForm.clearErrors();
};

const openCreate = () => {
    editingId.value = null;
    form.clearErrors();
    showInlineCategory.value = false;
    clearInlineNotice();
    categoryForm.reset();
    categoryForm.clearErrors();
    form.expense_date = todayStr();
    form.expense_category_id = props.categories[0]?.id ? String(props.categories[0].id) : '';
    form.delivery_id = '';
    form.amount = '';
    form.description = '';
    showModal.value = true;
};

const openEdit = (e) => {
    editingId.value = e.id;
    form.clearErrors();
    showInlineCategory.value = false;
    clearInlineNotice();
    categoryForm.reset();
    categoryForm.clearErrors();
    form.expense_date = e.expense_date ?? todayStr();
    form.expense_category_id = e.expense_category_id ? String(e.expense_category_id) : '';
    form.delivery_id = e.delivery_id ? String(e.delivery_id) : '';
    form.amount = e.amount ?? '';
    form.description = e.description ?? '';
    showModal.value = true;
};

const submitExpense = () => {
    const payload = {
        expense_date: form.expense_date,
        expense_category_id: form.expense_category_id ? Number(form.expense_category_id) : null,
        delivery_id: form.delivery_id ? Number(form.delivery_id) : null,
        amount: form.amount === '' ? null : Number(form.amount),
        description: form.description || null,
    };

    if (editingId.value) {
        form.transform(() => payload).put(`/expenses/${editingId.value}`, {
            preserveScroll: true,
            onSuccess: () => {
                closeExpenseModal();
            },
        });
    } else {
        form.transform(() => payload).post('/expenses', {
            preserveScroll: true,
            onSuccess: () => {
                closeExpenseModal();
            },
        });
    }
};

const removeExpense = async (e) => {
    const tripNotice = e.delivery_id
        ? `This will also recalculate Trip #${e.delivery_id}'s delivery expenses and Actual Net Profit.`
        : 'This will remove the daily expense from your Dashboard and Reports totals.';

    const ok = await confirmAction({
        title: 'Delete Expense?',
        message: `Remove ${e.category_name} (${formatCurrency(e.amount)}) on ${e.expense_date}?`,
        detail: tripNotice,
        confirmText: 'Delete',
        cancelText: 'Cancel',
        variant: 'destructive',
    });
    if (!ok) return;

    router.delete(`/expenses/${e.id}`, { preserveScroll: true });
};

const closeInlineCategory = () => {
    showInlineCategory.value = false;
    categoryForm.reset();
    categoryForm.clearErrors();
};

const toggleInlineCategory = () => {
    if (showInlineCategory.value) {
        closeInlineCategory();
        return;
    }
    categoryForm.reset();
    categoryForm.clearErrors();
    clearInlineNotice();
    showInlineCategory.value = true;
    nextTick(() => inlineCategoryInput.value?.focus());
};

const closeCategoryModal = () => {
    showCategoryModal.value = false;
    categoryForm.clearErrors();
};

const openNewCategoryModal = () => {
    showInlineCategory.value = false;
    categoryForm.reset();
    categoryForm.clearErrors();
    showCategoryModal.value = true;
    nextTick(() => modalCategoryInput.value?.focus());
};

const submitCategory = () => {
    const cleanName = categoryForm.name.trim();
    if (!cleanName) {
        categoryForm.setError('name', 'Enter an expense category name.');
        return;
    }

    const addedName = cleanName.toLowerCase();
    categoryForm.post('/expenses/categories', {
        preserveScroll: true,
        preserveState: true,
        onSuccess: (page) => {
            const updatedCategories = page?.props?.categories ?? props.categories;
            const match = updatedCategories.find((c) => c.name.trim().toLowerCase() === addedName);
            if (match && showModal.value) {
                form.expense_category_id = String(match.id);
                form.clearErrors('expense_category_id');
                setInlineNotice(`Added & selected "${match.name}".`);
            }
            showInlineCategory.value = false;
            showCategoryModal.value = false;
            categoryForm.reset();
            categoryForm.clearErrors();
        },
    });
};
</script>

<template>
    <Head title="Expenses" />

    <AppLayout>
        <template #header>
            <h1 class="font-display text-base sm:text-lg uppercase text-primary truncate">Expenses</h1>
        </template>

        <template #actions>
            <div class="flex flex-wrap items-center gap-2">
                <a :href="exportCsvUrl" class="btn btn-sm btn-outline btn-primary gap-1.5">
                    <Download class="w-4 h-4" />
                    <span class="hidden sm:inline">Export CSV</span>
                    <span class="sm:hidden">CSV</span>
                </a>
                <Button size="sm" @click="openCreate">
                    <Plus class="w-4 h-4" />
                    Add Expense
                </Button>
            </div>
        </template>

        <CompactStatStrip :items="expenseStats" />

        <!-- Filter Card -->
        <Card>
            <div class="space-y-2.5">
                <div class="flex flex-wrap items-center gap-2">
                    <form class="w-full sm:flex-1 sm:min-w-56 flex gap-2" @submit.prevent="applyFilters">
                        <label class="input input-sm sm:input-md bg-base-100 border-primary/30 flex items-center gap-2 flex-1 min-w-0">
                            <Search class="w-4 h-4 text-base-content/50 shrink-0" />
                            <input
                                v-model="searchInput"
                                type="search"
                                placeholder="Search note, category, or delivery area..."
                                class="grow min-w-0"
                            />
                        </label>
                        <Button type="submit" size="sm" variant="secondary">Search</Button>
                    </form>

                    <div class="grid grid-cols-2 sm:flex sm:flex-wrap items-center gap-2 w-full sm:w-auto">
                        <select
                            v-model="scopeFilter"
                            class="select select-sm sm:select-md bg-base-100 border-primary/30 w-full sm:w-auto"
                            @change="applyFilters"
                        >
                            <option value="all">All Types</option>
                            <option value="general">General Daily</option>
                            <option value="delivery">Delivery Trips</option>
                        </select>

                        <select
                            v-model="categoryFilter"
                            class="select select-sm sm:select-md bg-base-100 border-primary/30 w-full sm:w-auto"
                            @change="applyFilters"
                        >
                            <option value="">All Categories</option>
                            <option v-for="cat in categories" :key="cat.id" :value="String(cat.id)">
                                {{ cat.name }}
                            </option>
                        </select>
                    </div>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="grid grid-cols-2 sm:flex items-center gap-2 w-full sm:w-auto">
                        <label class="input input-sm bg-base-100 border-primary/30 flex items-center gap-1.5 min-w-0">
                            <span class="text-[11px] font-semibold text-base-content/60 shrink-0">From</span>
                            <input v-model="dateFrom" type="date" class="grow min-w-0 text-xs" @change="applyFilters" />
                        </label>
                        <label class="input input-sm bg-base-100 border-primary/30 flex items-center gap-1.5 min-w-0">
                            <span class="text-[11px] font-semibold text-base-content/60 shrink-0">To</span>
                            <input v-model="dateTo" type="date" class="grow min-w-0 text-xs" @change="applyFilters" />
                        </label>
                    </div>

                    <div class="flex items-center gap-2 w-full sm:w-auto justify-between sm:justify-end">
                        <button
                            type="button"
                            class="btn btn-xs sm:btn-sm btn-ghost text-primary gap-1"
                            @click="openNewCategoryModal"
                        >
                            <Tag class="w-3.5 h-3.5" />
                            + Category
                        </button>
                        <Button v-if="hasActiveFilters" size="xs" variant="ghost" @click="clearFilters">
                            Reset Filters
                        </Button>
                    </div>
                </div>
            </div>
        </Card>

        <!-- Expenses List -->
        <Card>
            <div v-if="expenses.data.length === 0" class="py-10 text-center space-y-3">
                <Wallet class="w-10 h-10 mx-auto text-base-content/35" />
                <div class="text-sm text-base-content/70">
                    {{ hasActiveFilters ? 'No expenses match your current filters.' : 'No expenses recorded yet.' }}
                </div>
                <Button size="sm" @click="openCreate">
                    <Plus class="w-4 h-4" />
                    Record First Expense
                </Button>
            </div>

            <template v-else>
                <!-- Mobile Compact Cards (< 768px) -->
                <div class="md:hidden space-y-2">
                    <div
                        v-for="item in expenses.data"
                        :key="`mob-${item.id}`"
                        class="rounded-box border border-primary/20 bg-base-100 p-2.5 space-y-1.5 shadow-2xs"
                    >
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span class="badge badge-xs badge-soft badge-primary font-semibold">
                                        {{ item.category_name }}
                                    </span>
                                    <span class="inline-flex items-center gap-1 text-[11px] text-base-content/65 tabular-nums">
                                        <Calendar class="w-3 h-3" />
                                        {{ item.expense_date }}
                                    </span>
                                </div>
                                <p v-if="item.description" class="mt-1 text-xs font-medium text-base-content leading-snug">
                                    {{ item.description }}
                                </p>
                            </div>
                            <div class="text-sm font-extrabold text-warning tabular-nums shrink-0">
                                {{ formatCurrency(item.amount) }}
                            </div>
                        </div>

                        <div class="flex items-center justify-between gap-2 pt-1.5 border-t border-base-200">
                            <div class="min-w-0 flex flex-wrap items-center gap-1.5 text-[11px]">
                                <span
                                    v-if="item.delivery_id"
                                    class="badge badge-xs badge-soft badge-warning font-medium truncate max-w-44"
                                >
                                    Trip #{{ item.delivery_id }}
                                </span>
                                <span v-else class="badge badge-xs badge-ghost font-medium">
                                    General Daily
                                </span>
                                <span v-if="item.logged_by" class="text-base-content/55 truncate">
                                    · {{ item.logged_by }}
                                </span>
                            </div>

                            <div class="flex items-center gap-0.5 shrink-0">
                                <Button size="xs" variant="ghost" class="h-8 min-h-8 px-1.5" title="Edit" @click="openEdit(item)">
                                    <Edit3 class="w-4 h-4" />
                                </Button>
                                <Button size="xs" variant="ghost" class="h-8 min-h-8 px-1.5" title="Delete" @click="removeExpense(item)">
                                    <Trash2 class="w-4 h-4 text-error" />
                                </Button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Desktop Table (>= 768px) -->
                <div class="hidden md:block overflow-x-auto">
                    <table class="table table-zebra table-sm">
                        <thead>
                            <tr class="text-xs uppercase tracking-wider text-base-content/70">
                                <SortableHeader label="Date" column="expense_date" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                                <SortableHeader label="Category" column="category" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                                <SortableHeader label="Type / Delivery Trip" column="delivery" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                                <th>Description</th>
                                <SortableHeader label="Amount" column="amount" align="right" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                                <th>Logged By</th>
                                <th class="text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="item in expenses.data" :key="item.id">
                                <td class="whitespace-nowrap font-medium tabular-nums">{{ item.expense_date }}</td>
                                <td>
                                    <span class="badge badge-xs badge-soft badge-primary font-semibold">
                                        {{ item.category_name }}
                                    </span>
                                </td>
                                <td class="text-xs">
                                    <span v-if="item.delivery_label" class="badge badge-xs badge-soft badge-warning font-medium">
                                        {{ item.delivery_label }}
                                    </span>
                                    <span v-else class="badge badge-xs badge-ghost">
                                        General Daily
                                    </span>
                                </td>
                                <td class="text-xs text-base-content/80 max-w-xs">
                                    <span v-if="item.description">{{ item.description }}</span>
                                    <span v-else class="text-base-content/45">—</span>
                                </td>
                                <td class="text-right font-bold text-warning tabular-nums whitespace-nowrap">
                                    {{ formatCurrency(item.amount) }}
                                </td>
                                <td class="text-xs text-base-content/65">
                                    {{ item.logged_by || '—' }}
                                </td>
                                <td class="text-right whitespace-nowrap">
                                    <Button size="xs" variant="ghost" title="Edit" @click="openEdit(item)">
                                        <Edit3 class="w-3.5 h-3.5" />
                                    </Button>
                                    <Button size="xs" variant="ghost" title="Delete" @click="removeExpense(item)">
                                        <Trash2 class="w-3.5 h-3.5 text-error" />
                                    </Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- Pagination -->
                <div v-if="expenses.links?.length > 3" class="mt-4 flex flex-wrap items-center justify-between gap-2 pt-3 border-t border-primary/15">
                    <div class="text-xs text-base-content/65">
                        Showing {{ expenses.from }}–{{ expenses.to }} of {{ expenses.total }}
                    </div>
                    <div class="join flex-wrap">
                        <template v-for="link in expenses.links" :key="link.label">
                            <Link
                                v-if="link.url"
                                :href="link.url"
                                :class="['btn btn-xs join-item', link.active ? 'btn-primary' : 'btn-ghost bg-base-200']"
                                v-html="link.label"
                            />
                        </template>
                    </div>
                </div>
            </template>
        </Card>

        <!-- Add / Edit Expense Modal -->
        <div v-if="showModal" class="modal modal-open modal-bottom sm:modal-middle">
            <div class="modal-box max-w-md max-h-[90dvh] overflow-y-auto bg-base-100 text-base-content border border-primary/25 space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="font-display text-base uppercase text-primary">
                        {{ editingId ? 'Edit Expense' : 'Record Daily Expense' }}
                    </h3>
                    <button type="button" class="btn btn-ghost btn-xs btn-square" @click="closeExpenseModal">
                        <X class="w-4 h-4" />
                    </button>
                </div>

                <form class="space-y-3" @submit.prevent="submitExpense">
                    <div class="grid grid-cols-2 gap-3">
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Date</legend>
                            <Input v-model="form.expense_date" type="date" class="input-sm" required />
                            <p v-if="form.errors.expense_date" class="text-xs text-error mt-1">{{ form.errors.expense_date }}</p>
                        </fieldset>

                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Amount (₱)</legend>
                            <Input v-model="form.amount" type="number" step="0.01" min="0.01" placeholder="0.00" class="input-sm" required />
                            <p v-if="form.errors.amount" class="text-xs text-error mt-1">{{ form.errors.amount }}</p>
                        </fieldset>
                    </div>

                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold flex items-center justify-between w-full">
                            <span>Category</span>
                            <button
                                type="button"
                                class="link link-primary text-[11px] font-semibold cursor-pointer"
                                @click="toggleInlineCategory"
                            >
                                {{ showInlineCategory ? 'Cancel' : '+ New category' }}
                            </button>
                        </legend>
                        <select
                            v-model="form.expense_category_id"
                            class="select select-sm w-full bg-base-100 border-primary/30"
                            required
                            @change="clearInlineNotice"
                        >
                            <option value="" disabled>Select category...</option>
                            <option v-for="cat in categories" :key="cat.id" :value="String(cat.id)">
                                {{ cat.name }}
                            </option>
                        </select>
                        <div
                            v-if="showInlineCategory"
                            class="mt-2 rounded-box border border-primary/30 bg-base-200/75 p-2.5 space-y-1.5"
                        >
                            <div class="text-[11px] font-semibold text-primary">New Expense Category</div>
                            <div class="flex items-center gap-1.5">
                                <input
                                    ref="inlineCategoryInput"
                                    v-model="categoryForm.name"
                                    type="text"
                                    placeholder="e.g. Fertilizers, Delivery Toll..."
                                    class="input input-sm flex-1 min-w-0 bg-base-100 text-base-content border-primary/30 focus:border-primary focus:outline-none"
                                    :disabled="categoryForm.processing"
                                    @keydown.enter.prevent="submitCategory"
                                    @keydown.escape.stop.prevent="closeInlineCategory"
                                />
                                <Button
                                    type="button"
                                    size="sm"
                                    :disabled="categoryForm.processing || !categoryForm.name.trim()"
                                    @click="submitCategory"
                                >
                                    {{ categoryForm.processing ? 'Adding...' : 'Add' }}
                                </Button>
                            </div>
                            <p v-if="categoryForm.errors.name" class="text-xs text-error">{{ categoryForm.errors.name }}</p>
                        </div>
                        <p v-if="inlineCategoryNotice" class="text-xs font-medium text-success mt-1">
                            {{ inlineCategoryNotice }}
                        </p>
                        <p v-if="form.errors.expense_category_id" class="text-xs text-error mt-1">{{ form.errors.expense_category_id }}</p>
                    </fieldset>

                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Link to Delivery Trip (Optional)</legend>
                        <select v-model="form.delivery_id" class="select select-sm w-full bg-base-100 border-primary/30">
                            <option value="">None — General Daily Expense</option>
                            <option v-for="d in deliveries" :key="d.id" :value="String(d.id)">
                                {{ d.label }} ({{ d.status === 'completed' ? 'Completed' : 'Scheduled' }})
                            </option>
                        </select>
                        <p class="text-[11px] text-base-content/60 mt-0.5">
                            Trip-linked expenses automatically appear in that trip's Delivery Summary and update Actual Net Profit.
                        </p>
                        <p v-if="form.errors.delivery_id" class="text-xs text-error mt-1">{{ form.errors.delivery_id }}</p>
                    </fieldset>

                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Notes / Details (Optional)</legend>
                        <Input v-model="form.description" placeholder="e.g. Diesel refill, lunch for helpers, potting bags..." class="input-sm" />
                        <p v-if="form.errors.description" class="text-xs text-error mt-1">{{ form.errors.description }}</p>
                    </fieldset>

                    <div class="modal-action">
                        <Button type="button" variant="outline" size="sm" @click="closeExpenseModal">Cancel</Button>
                        <Button type="submit" size="sm" :disabled="form.processing">
                            {{ form.processing ? 'Saving...' : editingId ? 'Save Changes' : 'Save Expense' }}
                        </Button>
                    </div>
                </form>
            </div>
            <div class="modal-backdrop bg-black/45" @click="closeExpenseModal" />
        </div>

        <!-- Add Custom Expense Category Modal -->
        <div v-if="showCategoryModal" class="modal modal-open modal-bottom sm:modal-middle z-[1050]">
            <div class="modal-box max-w-sm max-h-[90dvh] overflow-y-auto bg-base-100 text-base-content border border-primary/25 space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="font-display text-sm uppercase text-primary">New Expense Category</h3>
                    <button type="button" class="btn btn-ghost btn-xs btn-square" @click="closeCategoryModal">
                        <X class="w-4 h-4" />
                    </button>
                </div>

                <form class="space-y-3" @submit.prevent="submitCategory">
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Category Name</legend>
                        <input
                            ref="modalCategoryInput"
                            v-model="categoryForm.name"
                            type="text"
                            placeholder="e.g. Fertilizers, Delivery Toll..."
                            class="input input-sm w-full bg-base-100 text-base-content border-primary/30 focus:border-primary focus:outline-none"
                            required
                            @keydown.escape.prevent="closeCategoryModal"
                        />
                        <p v-if="categoryForm.errors.name" class="text-xs text-error mt-1">{{ categoryForm.errors.name }}</p>
                    </fieldset>

                    <div class="modal-action">
                        <Button type="button" variant="outline" size="sm" @click="closeCategoryModal">Cancel</Button>
                        <Button type="submit" size="sm" :disabled="categoryForm.processing">
                            {{ categoryForm.processing ? 'Adding...' : 'Add Category' }}
                        </Button>
                    </div>
                </form>
            </div>
            <div class="modal-backdrop bg-black/45" @click="closeCategoryModal" />
        </div>
    </AppLayout>
</template>
