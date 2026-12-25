<script setup>
import { computed, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import Button from '@/Components/ui/Button.vue';
import { useConfirm } from '@/composables/useConfirm';
import { AlertTriangle, Wallet, X } from 'lucide-vue-next';

const props = defineProps({
    open: { type: Boolean, default: false },
    editingPayout: { type: Object, default: null },
    personnelOptions: { type: Array, default: () => [] },
    lockedPersonnelId: { type: [Number, String], default: null },
    initialPersonnelId: { type: [Number, String], default: null },
});

const emit = defineEmits(['close']);
const { confirmAction } = useConfirm();

const getTodayLocal = () => {
    const now = new Date();
    const y = now.getFullYear();
    const m = String(now.getMonth() + 1).padStart(2, '0');
    const d = String(now.getDate()).padStart(2, '0');
    return `${y}-${m}-${d}`;
};

const form = useForm({
    personnel_id: '',
    payout_date: getTodayLocal(),
    amount: '',
    notes: '',
});

const isEditing = computed(() => Boolean(props.editingPayout?.id));

const selectedPerson = computed(() =>
    props.personnelOptions.find((p) => Number(p.id) === Number(form.personnel_id)) ?? null,
);

const availableBalance = computed(() => {
    const base = Number(selectedPerson.value?.unpaid_balance ?? 0);
    if (
        isEditing.value &&
        Number(props.editingPayout.personnel_id) === Number(form.personnel_id)
    ) {
        return Number((base + Number(props.editingPayout.amount || 0)).toFixed(2));
    }
    return Number(Math.max(0, base).toFixed(2));
});

const numericAmount = computed(() => {
    const raw = String(form.amount ?? '').trim();
    if (raw === '') return 0;
    const n = Number(raw);
    return Number.isFinite(n) ? n : 0;
});

const exceedsBalance = computed(() =>
    Boolean(form.personnel_id) && numericAmount.value > availableBalance.value + 0.005,
);

const canSubmit = computed(() =>
    Boolean(form.personnel_id) &&
    Boolean(form.payout_date) &&
    numericAmount.value > 0 &&
    !exceedsBalance.value &&
    !form.processing,
);

const formatCurrency = (value) =>
    new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value || 0));

const fillFullBalance = () => {
    if (availableBalance.value > 0) {
        form.amount = availableBalance.value.toFixed(2);
    }
};

const initForm = () => {
    form.clearErrors();
    if (props.editingPayout?.id) {
        form.personnel_id = String(props.editingPayout.personnel_id);
        form.payout_date = props.editingPayout.payout_date || getTodayLocal();
        form.amount = Number(props.editingPayout.amount || 0).toFixed(2);
        form.notes = props.editingPayout.notes ?? '';
    } else {
        const preferred =
            props.lockedPersonnelId ??
            props.initialPersonnelId ??
            props.personnelOptions.find((p) => Number(p.unpaid_balance) > 0)?.id ??
            props.personnelOptions[0]?.id ??
            '';
        form.personnel_id = preferred !== '' ? String(preferred) : '';
        form.payout_date = getTodayLocal();
        form.amount = '';
        form.notes = '';
    }
};

watch(
    () => [props.open, props.editingPayout, props.lockedPersonnelId, props.initialPersonnelId],
    ([isOpen]) => {
        if (isOpen) {
            initForm();
        }
    },
    { immediate: true },
);

const submit = async () => {
    if (!canSubmit.value) return;

    const name = selectedPerson.value?.full_name ?? 'this staff member';
    const amtLabel = formatCurrency(numericAmount.value);
    const ok = await confirmAction({
        title: isEditing.value ? 'Update Payout Record?' : 'Record Staff Payout?',
        message: isEditing.value
            ? `Save updated payout of ${amtLabel} for ${name}?`
            : `Record a payout of ${amtLabel} for ${name}?`,
        detail: 'This only reduces the staff member’s unpaid balance and does not add an extra business expense.',
        confirmText: 'Proceed',
        cancelText: 'Cancel',
    });
    if (!ok) return;

    const payload = {
        personnel_id: Number(form.personnel_id),
        payout_date: form.payout_date,
        amount: Number(numericAmount.value.toFixed(2)),
        notes: form.notes.trim() || null,
    };

    if (isEditing.value) {
        form.transform(() => payload).put(`/personnel/payouts/${props.editingPayout.id}`, {
            preserveScroll: true,
            onSuccess: () => emit('close'),
        });
    } else {
        form.transform(() => payload).post('/personnel/payouts', {
            preserveScroll: true,
            onSuccess: () => emit('close'),
        });
    }
};
</script>

<template>
    <div v-if="open" class="modal modal-open modal-bottom sm:modal-middle">
        <div class="modal-box max-w-md max-h-[90dvh] overflow-y-auto bg-base-100 text-base-content border border-primary/25 space-y-4">
            <div class="flex items-center justify-between gap-2">
                <div class="flex items-center gap-2">
                    <Wallet class="w-4 h-4 text-primary shrink-0" />
                    <h3 class="font-display text-base uppercase text-primary">
                        {{ isEditing ? 'Edit Payout' : 'Record Payout' }}
                    </h3>
                </div>
                <button type="button" class="btn btn-ghost btn-xs btn-square" aria-label="Close" @click="emit('close')">
                    <X class="w-4 h-4" />
                </button>
            </div>

            <form class="space-y-3" @submit.prevent="submit">
                <div
                    v-if="Object.keys(form.errors).length > 0"
                    class="rounded-box bg-error/10 border border-error/30 px-3 py-2 text-xs text-error"
                >
                    {{ Object.values(form.errors)[0] }}
                </div>

                <fieldset class="fieldset">
                    <legend class="fieldset-legend text-xs font-semibold">Staff Member</legend>
                    <select
                        v-model="form.personnel_id"
                        required
                        :disabled="Boolean(lockedPersonnelId)"
                        class="select select-sm w-full bg-base-100 border-primary/30"
                    >
                        <option value="">Select staff...</option>
                        <option
                            v-for="person in personnelOptions"
                            :key="person.id"
                            :value="String(person.id)"
                        >
                            {{ person.full_name }} (Unpaid: {{ formatCurrency(person.unpaid_balance) }})
                        </option>
                    </select>
                </fieldset>

                <div
                    v-if="selectedPerson"
                    class="rounded-box border border-primary/20 bg-base-200/70 px-3 py-2.5 flex items-center justify-between gap-2 text-xs"
                >
                    <div>
                        <div class="text-[10px] uppercase tracking-wider text-base-content/65">
                            {{ isEditing ? 'Available Balance (incl. this payout)' : 'Current Unpaid Balance' }}
                        </div>
                        <div :class="['text-base font-bold tabular-nums', availableBalance > 0 ? 'text-primary' : 'text-base-content/60']">
                            {{ formatCurrency(availableBalance) }}
                        </div>
                    </div>
                    <button
                        v-if="availableBalance > 0"
                        type="button"
                        class="btn btn-xs btn-outline btn-primary shrink-0"
                        @click="fillFullBalance"
                    >
                        Pay Full Balance
                    </button>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Payout Date</legend>
                        <input
                            v-model="form.payout_date"
                            type="date"
                            required
                            class="input input-sm w-full bg-base-100 border-primary/30 focus:border-primary focus:outline-none"
                        />
                    </fieldset>

                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Amount (PHP)</legend>
                        <input
                            v-model="form.amount"
                            type="number"
                            inputmode="decimal"
                            step="0.01"
                            min="0.01"
                            :max="availableBalance > 0 ? availableBalance : undefined"
                            placeholder="0.00"
                            required
                            :class="[
                                'input input-sm w-full bg-base-100 focus:outline-none tabular-nums',
                                exceedsBalance ? 'border-error focus:border-error' : 'border-primary/30 focus:border-primary',
                            ]"
                        />
                    </fieldset>
                </div>

                <div
                    v-if="exceedsBalance"
                    role="alert"
                    class="rounded-box bg-error/10 border border-error/30 px-3 py-2 text-xs text-error flex items-center gap-2"
                >
                    <AlertTriangle class="w-4 h-4 shrink-0" />
                    <span>Amount cannot exceed the unpaid balance of {{ formatCurrency(availableBalance) }}.</span>
                </div>

                <div
                    v-else-if="selectedPerson && availableBalance <= 0 && !isEditing"
                    class="rounded-box bg-info/10 border border-info/30 px-3 py-2 text-xs text-base-content/85"
                >
                    {{ selectedPerson.full_name }} is already fully paid up right now (₱0.00 unpaid).
                </div>

                <fieldset class="fieldset">
                    <legend class="fieldset-legend text-xs font-semibold">Note (optional)</legend>
                    <input
                        v-model="form.notes"
                        type="text"
                        maxlength="500"
                        placeholder="e.g. Settled cash on Dec 25 / GCash ref"
                        class="input input-sm w-full bg-base-100 border-primary/30 focus:border-primary focus:outline-none"
                    />
                </fieldset>

                <p class="text-[11px] text-base-content/65">
                    Payouts only lower the staff member’s unpaid balance. They do not add a separate business expense.
                </p>

                <div class="modal-action">
                    <Button variant="outline" size="sm" @click="emit('close')">Cancel</Button>
                    <Button type="submit" size="sm" :disabled="!canSubmit">
                        {{ form.processing ? 'Saving...' : isEditing ? 'Save Changes' : 'Record Payout' }}
                    </Button>
                </div>
            </form>
        </div>
        <div class="modal-backdrop bg-black/45" @click="emit('close')" />
    </div>
</template>
