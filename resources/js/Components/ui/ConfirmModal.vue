<script setup>
import { nextTick, onBeforeUnmount, ref, watch } from 'vue';
import Button from '@/Components/ui/Button.vue';
import { acceptConfirm, cancelConfirm, useConfirm } from '@/composables/useConfirm';
import { AlertTriangle, HelpCircle, X } from 'lucide-vue-next';

const { confirmState } = useConfirm();
const dialogRef = ref(null);

watch(
    () => confirmState.open,
    async (isOpen) => {
        if (isOpen) {
            await nextTick();
            if (dialogRef.value && !dialogRef.value.open) {
                dialogRef.value.showModal();
            }
        } else if (dialogRef.value?.open) {
            dialogRef.value.close();
        }
    },
);

onBeforeUnmount(() => {
    if (dialogRef.value?.open) {
        dialogRef.value.close();
    }
});
</script>

<template>
    <dialog
        ref="dialogRef"
        id="rootstock-confirm-modal"
        class="modal modal-middle"
        @cancel.prevent="cancelConfirm"
    >
        <div class="modal-box max-w-md bg-base-100 text-base-content border border-primary/25 space-y-4">
            <div class="flex items-start gap-3">
                <div
                    :class="[
                        'rounded-full p-2 shrink-0 mt-0.5',
                        confirmState.variant === 'destructive'
                            ? 'bg-error/15 text-error'
                            : confirmState.variant === 'warning'
                              ? 'bg-warning/15 text-warning'
                              : 'bg-primary/15 text-primary',
                    ]"
                >
                    <AlertTriangle v-if="confirmState.variant === 'destructive' || confirmState.variant === 'warning'" class="w-5 h-5" />
                    <HelpCircle v-else class="w-5 h-5" />
                </div>

                <div class="flex-1 min-w-0">
                    <div class="flex items-start justify-between gap-2">
                        <h3
                            :class="[
                                'font-display text-base uppercase leading-snug',
                                confirmState.variant === 'destructive' ? 'text-error' : 'text-primary',
                            ]"
                        >
                            {{ confirmState.title }}
                        </h3>
                        <button
                            type="button"
                            class="btn btn-ghost btn-xs btn-square shrink-0"
                            aria-label="Close"
                            @click="cancelConfirm"
                        >
                            <X class="w-4 h-4" />
                        </button>
                    </div>
                    <p class="mt-1 text-sm text-base-content/80">
                        {{ confirmState.message }}
                    </p>
                    <div
                        v-if="confirmState.detail"
                        class="mt-2.5 rounded-box bg-base-200/80 border border-base-300 px-3 py-2 text-xs text-base-content/80 whitespace-pre-line"
                    >
                        {{ confirmState.detail }}
                    </div>
                </div>
            </div>

            <div class="modal-action">
                <Button variant="outline" @click="cancelConfirm">
                    {{ confirmState.cancelText }}
                </Button>
                <Button
                    :variant="
                        confirmState.variant === 'destructive'
                            ? 'destructive'
                            : confirmState.variant === 'warning'
                              ? 'secondary'
                              : 'default'
                    "
                    @click="acceptConfirm"
                >
                    {{ confirmState.confirmText }}
                </Button>
            </div>
        </div>
        <form method="dialog" class="modal-backdrop">
            <button type="button" @click="cancelConfirm">close</button>
        </form>
    </dialog>
</template>
