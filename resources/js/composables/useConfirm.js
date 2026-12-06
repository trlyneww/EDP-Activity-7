import { reactive } from 'vue';

const confirmState = reactive({
    open: false,
    title: 'Confirm Action',
    message: 'Are you sure you want to proceed?',
    detail: '',
    confirmText: 'Proceed',
    cancelText: 'No',
    variant: 'primary',
});

let resolver = null;

export function confirmAction(options = {}) {
    if (resolver) {
        resolver(false);
        resolver = null;
    }

    confirmState.title = options.title ?? 'Confirm Action';
    confirmState.message = options.message ?? 'Are you sure you want to proceed?';
    confirmState.detail = options.detail ?? '';
    confirmState.confirmText = options.confirmText ?? 'Proceed';
    confirmState.cancelText = options.cancelText ?? 'No';
    confirmState.variant = options.variant ?? 'primary';
    confirmState.open = true;

    return new Promise((resolve) => {
        resolver = resolve;
    });
}

export function acceptConfirm() {
    confirmState.open = false;
    if (resolver) {
        const resolve = resolver;
        resolver = null;
        resolve(true);
    }
}

export function cancelConfirm() {
    confirmState.open = false;
    if (resolver) {
        const resolve = resolver;
        resolver = null;
        resolve(false);
    }
}

export function useConfirm() {
    return {
        confirmState,
        confirmAction,
        acceptConfirm,
        cancelConfirm,
    };
}
