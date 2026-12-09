<script setup>
import { computed, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import SortableHeader from '@/Components/ui/SortableHeader.vue';
import { useConfirm } from '@/composables/useConfirm';
import {
    DatabaseBackup,
    Download,
    RotateCcw,
    HardDrive,
    ShieldCheck,
    Upload,
} from 'lucide-vue-next';

const props = defineProps({
    snapshots: {
        type: Array,
        required: true,
    },
    locations: {
        type: Object,
        required: true,
    },
});

const creating = ref(false);
const restoringSnapshot = ref(null);
const uploadFile = ref(null);
const uploadInputRef = ref(null);
const uploading = ref(false);
const { confirmAction } = useConfirm();

const createBackup = async () => {
    const ok = await confirmAction({
        title: 'Create Backup Snapshot?',
        message: 'Create a verified dual-location database snapshot now?',
        confirmText: 'Proceed',
        cancelText: 'No',
    });
    if (!ok) return;

    creating.value = true;
    router.post(
        '/backups',
        { label: 'manual' },
        {
            preserveScroll: true,
            onFinish: () => {
                creating.value = false;
            },
        },
    );
};

const confirmRestore = async (snapshotName) => {
    const ok = await confirmAction({
        title: 'Restore Snapshot?',
        message: `Replace the live v2 database with '${snapshotName}'?`,
        detail: 'A safety pre-restore backup of your current database will be created automatically first.',
        confirmText: 'Proceed',
        cancelText: 'No',
        variant: 'destructive',
    });
    if (!ok) return;

    restoringSnapshot.value = snapshotName;
    router.post(
        `/backups/${encodeURIComponent(snapshotName)}/restore`,
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                restoringSnapshot.value = null;
            },
        },
    );
};

const onBackupFileSelected = (event) => {
    uploadFile.value = event.target?.files?.[0] ?? null;
};

const submitUploadRestore = async () => {
    if (!uploadFile.value) return;

    const ok = await confirmAction({
        title: 'Upload & Restore Backup File?',
        message: `Replace the live database using '${uploadFile.value.name}'?`,
        detail: 'A safety snapshot of the current database will be created first. If your login belongs only to the old database, you will sign back in using the restored account.',
        confirmText: 'Proceed',
        cancelText: 'No',
        variant: 'destructive',
    });
    if (!ok) return;

    uploading.value = true;
    const formData = new FormData();
    formData.append('backup_file', uploadFile.value);

    router.post('/backups/upload-restore', formData, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            uploadFile.value = null;
            if (uploadInputRef.value) {
                uploadInputRef.value.value = '';
            }
        },
        onFinish: () => {
            uploading.value = false;
        },
    });
};

const formatBytes = (bytes) => {
    if (!bytes) return '—';
    const kb = bytes / 1024;
    if (kb < 1024) return `${kb.toFixed(1)} KB`;
    return `${(kb / 1024).toFixed(2)} MB`;
};

const formatDate = (iso) => {
    if (!iso) return '—';
    const d = new Date(iso);
    return Number.isNaN(d.getTime()) ? iso : d.toLocaleString();
};

const sortBy = ref('created_at');
const sortDir = ref('desc');
const toggleSort = (col) => {
    if (sortBy.value === col) {
        sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc';
    } else {
        sortBy.value = col;
        sortDir.value = col === 'name' ? 'asc' : 'desc';
    }
};

const snapshotSortValue = (snap, col) => {
    if (col === 'records') return snap.row_counts?.orders ?? snap.row_counts?.PLANT_ORDER ?? 0;
    if (col === 'mirrored') return snap.mirrored ? 1 : 0;
    if (col === 'sqlite_bytes') return Number(snap.sqlite_bytes ?? 0);
    return snap[col] ?? '';
};

const sortedSnapshots = computed(() => {
    const mult = sortDir.value === 'asc' ? 1 : -1;
    return [...props.snapshots].sort((a, b) => {
        const va = snapshotSortValue(a, sortBy.value);
        const vb = snapshotSortValue(b, sortBy.value);
        if (typeof va === 'number' && typeof vb === 'number') {
            return (va - vb) * mult;
        }
        return String(va).localeCompare(String(vb), undefined, { numeric: true, sensitivity: 'base' }) * mult;
    });
});
</script>

<template>
    <Head title="Backup &amp; Restore Center" />

    <AppLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-4 w-full">
                <div>
                    <h1 class="font-display text-lg uppercase text-primary">Backups</h1>
                    <p class="text-xs text-base-content/70">Dual-location verified snapshots for all sales &amp; inventory data</p>
                </div>

                <Button size="sm" :disabled="creating" @click="createBackup">
                    <DatabaseBackup class="w-4 h-4" />
                    <span>{{ creating ? 'Creating Snapshot...' : 'Create Backup Now' }}</span>
                </Button>
            </div>
        </template>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <Card>
                <div class="flex items-start gap-3">
                    <HardDrive class="w-5 h-5 text-primary mt-0.5 shrink-0" />
                    <div class="min-w-0">
                        <div class="text-xs font-semibold uppercase tracking-wider text-base-content/65">
                            Local Snapshot Directory (Gitignored)
                        </div>
                        <div class="mt-1 text-xs font-mono text-base-content break-all">
                            {{ locations.local }}
                        </div>
                    </div>
                </div>
            </Card>

            <Card>
                <div class="flex items-start gap-3">
                    <ShieldCheck class="w-5 h-5 text-primary mt-0.5 shrink-0" />
                    <div class="min-w-0">
                        <div class="text-xs font-semibold uppercase tracking-wider text-base-content/65">
                            External Off-Repo Mirror (Daily at 23:55)
                        </div>
                        <div class="mt-1 text-xs font-mono text-base-content break-all">
                            {{ locations.external || 'Not configured (download snapshots manually)' }}
                        </div>
                    </div>
                </div>
            </Card>
        </div>

        <Card>
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div class="flex items-start gap-3">
                    <Upload class="w-5 h-5 text-primary mt-0.5 shrink-0" />
                    <div>
                        <h2 class="text-sm font-semibold text-base-content">Upload &amp; Restore Backup File</h2>
                        <p class="text-xs text-base-content/70">
                            Import a saved SQLite backup file (<code>.sqlite</code> or <code>.db</code>) from another computer or local setup to replace live records safely.
                        </p>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2 w-full sm:w-auto">
                    <input
                        ref="uploadInputRef"
                        type="file"
                        accept=".sqlite,.db,application/x-sqlite3,application/octet-stream"
                        class="file-input file-input-bordered file-input-sm bg-base-100 border-primary/30 w-full sm:w-64"
                        @change="onBackupFileSelected"
                    />
                    <Button
                        size="sm"
                        variant="outline"
                        :disabled="!uploadFile || uploading"
                        @click="submitUploadRestore"
                    >
                        <Upload class="w-4 h-4" />
                        <span>{{ uploading ? 'Restoring...' : 'Upload & Restore' }}</span>
                    </Button>
                </div>
            </div>
        </Card>

        <Card>
            <template #header>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-sm font-semibold text-base-content">
                        Snapshot History ({{ snapshots.length }})
                    </h2>
                    <span class="text-xs text-base-content/65">
                        Every snapshot includes SQLite integrity verification &amp; SHA-256 manifest
                    </span>
                </div>
            </template>

            <div class="overflow-x-auto">
                <table class="table table-zebra table-sm">
                    <thead>
                        <tr class="text-xs uppercase tracking-wider text-base-content/70">
                            <SortableHeader label="Snapshot" column="name" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Created" column="created_at" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Records" column="records" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Size" column="sqlite_bytes" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <SortableHeader label="Mirror" column="mirrored" :active-sort="sortBy" :direction="sortDir" @sort="toggleSort" />
                            <th class="text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="snap in sortedSnapshots" :key="snap.name">
                            <td>
                                <div class="font-semibold text-base-content">{{ snap.name }}</div>
                                <div class="mt-1 flex items-center gap-1.5">
                                    <Badge variant="outline">{{ snap.label }}</Badge>
                                    <Badge v-if="snap.integrity_check === 'ok'" variant="success">OK</Badge>
                                </div>
                            </td>
                            <td class="text-xs text-base-content/75 whitespace-nowrap">
                                {{ formatDate(snap.created_at) }}
                            </td>
                            <td class="text-xs text-base-content/75">
                                <template v-if="snap.row_counts?.orders !== undefined">
                                    {{ snap.row_counts.orders }} orders · {{ snap.row_counts.customers }} customers · {{ snap.row_counts.plants }} plants
                                </template>
                                <template v-else-if="snap.row_counts?.PLANT_ORDER !== undefined">
                                    {{ snap.row_counts.PLANT_ORDER }} orders · {{ snap.row_counts.CUSTOMER }} customers (v1)
                                </template>
                                <template v-else>
                                    Original v1 archive
                                </template>
                            </td>
                            <td class="text-xs text-base-content/75 whitespace-nowrap">
                                {{ formatBytes(snap.sqlite_bytes) }}
                            </td>
                            <td class="whitespace-nowrap">
                                <Badge :variant="snap.mirrored ? 'success' : 'default'">
                                    {{ snap.mirrored ? 'Dual Mirror' : 'Local Only' }}
                                </Badge>
                            </td>
                            <td class="text-right whitespace-nowrap space-x-1.5">
                                <a
                                    v-if="snap.has_sqlite"
                                    :href="`/backups/${encodeURIComponent(snap.name)}/download/sqlite`"
                                    class="btn btn-xs btn-outline btn-primary"
                                >
                                    <Download class="w-3.5 h-3.5" />
                                    SQLite
                                </a>
                                <a
                                    v-if="snap.has_json"
                                    :href="`/backups/${encodeURIComponent(snap.name)}/download/json`"
                                    class="btn btn-xs btn-outline btn-primary"
                                >
                                    <Download class="w-3.5 h-3.5" />
                                    JSON
                                </a>
                                <Button
                                    v-if="snap.restorable"
                                    size="xs"
                                    variant="outline"
                                    :disabled="restoringSnapshot === snap.name"
                                    @click="confirmRestore(snap.name)"
                                >
                                    <RotateCcw class="w-3.5 h-3.5" />
                                    {{ restoringSnapshot === snap.name ? 'Restoring...' : 'Restore' }}
                                </Button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </Card>
    </AppLayout>
</template>
