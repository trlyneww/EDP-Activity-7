<script setup>
import { computed } from 'vue';
import { Plus, Trash2 } from 'lucide-vue-next';

const props = defineProps({
    modelValue: {
        type: Array,
        default: () => [],
    },
    categories: {
        type: Array,
        default: () => [],
    },
    title: {
        type: String,
        default: 'Trip Expenses',
    },
});

const emit = defineEmits(['update:modelValue']);

const defaultCategoryId = computed(() => {
    const fuel = props.categories.find((c) => String(c.name).trim().toLowerCase().includes('fuel'));
    return String(fuel?.id ?? props.categories[0]?.id ?? '');
});

const totalAmount = computed(() =>
    props.modelValue.reduce((sum, row) => {
        const val = Number(row?.amount || 0);
        return sum + (Number.isFinite(val) && val > 0 ? val : 0);
    }, 0),
);

const formatCurrency = (value) =>
    new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value || 0));

const addRow = () => {
    emit('update:modelValue', [
        ...props.modelValue,
        {
            expense_category_id: defaultCategoryId.value,
            amount: '',
            description: '',
        },
    ]);
};

const updateRow = (index, field, value) => {
    const next = props.modelValue.map((row, idx) =>
        idx === index ? { ...row, [field]: value } : row,
    );
    emit('update:modelValue', next);
};

const removeRow = (index) => {
    emit(
        'update:modelValue',
        props.modelValue.filter((_, idx) => idx !== index),
    );
};
</script>

<template>
    <div class="rounded-box border border-primary/20 bg-base-200/50 p-2.5 sm:p-3 space-y-2">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-2 min-w-0">
                <span class="text-xs font-bold text-slate-700 dark:text-base-content/85">{{ title }}</span>
                <span
                    v-if="totalAmount > 0"
                    class="badge badge-xs badge-primary badge-soft font-semibold tabular-nums"
                >
                    Total {{ formatCurrency(totalAmount) }}
                </span>
            </div>
            <button
                type="button"
                class="btn btn-xs btn-outline btn-primary shrink-0"
                :disabled="categories.length === 0"
                @click="addRow"
            >
                <Plus class="w-3 h-3" />
                Add Expense
            </button>
        </div>

        <p v-if="modelValue.length === 0" class="text-[11px] text-base-content/60">
            No trip expenses added yet (e.g., Fuel, Food, Toll, Helper Fee).
        </p>

        <div v-else class="space-y-1.5">
            <div
                v-for="(row, idx) in modelValue"
                :key="idx"
                class="grid grid-cols-12 gap-1.5 items-center"
            >
                <select
                    :value="row.expense_category_id"
                    aria-label="Expense category"
                    class="select select-xs col-span-6 sm:col-span-4 w-full bg-base-100 border-primary/30"
                    @change="updateRow(idx, 'expense_category_id', $event.target.value)"
                >
                    <option v-for="c in categories" :key="c.id" :value="String(c.id)">
                        {{ c.name }}
                    </option>
                </select>
                <input
                    :value="row.amount"
                    type="number"
                    step="0.01"
                    min="0"
                    inputmode="decimal"
                    placeholder="₱ Amount"
                    aria-label="Expense amount"
                    class="input input-xs col-span-6 sm:col-span-3 w-full bg-base-100 border-primary/30 tabular-nums"
                    @input="updateRow(idx, 'amount', $event.target.value)"
                />
                <input
                    :value="row.description"
                    type="text"
                    maxlength="255"
                    placeholder="Note (opt)"
                    aria-label="Expense note"
                    class="input input-xs col-span-10 sm:col-span-4 w-full bg-base-100 border-primary/30"
                    @input="updateRow(idx, 'description', $event.target.value)"
                />
                <button
                    type="button"
                    class="btn btn-ghost btn-xs btn-square col-span-2 sm:col-span-1 text-error justify-self-end"
                    title="Remove expense"
                    aria-label="Remove expense"
                    @click="removeRow(idx)"
                >
                    <Trash2 class="w-3.5 h-3.5" />
                </button>
            </div>
        </div>
    </div>
</template>
