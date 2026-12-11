<script setup>
import { ref, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Input from '@/Components/ui/Input.vue';
import { useConfirm } from '@/composables/useConfirm';
import {
    CheckCircle2,
    AlertTriangle,
    KeyRound,
    RefreshCw,
    Save,
    Send,
    Trash2,
    ChevronDown,
    Edit3,
} from 'lucide-vue-next';

const props = defineProps({
    setting: { type: Object, required: true },
    routes: { type: Array, required: true },
    logs: { type: Array, default: () => [] },
});

const { confirmAction } = useConfirm();

const settingsForm = useForm({
    enabled: Boolean(props.setting.enabled),
    bot_token: '',
});

const routeDrafts = ref([]);
const manualModeKeys = ref({});
const detecting = ref(false);
const savingRoutes = ref(false);
const testingKey = ref(null);
const testingLatest = ref(false);
const showLogs = ref(props.logs.length > 0);

const syncRouteDrafts = (rows) => {
    routeDrafts.value = (rows ?? []).map((r) => ({
        route_key: r.route_key,
        label: r.label,
        chat_id: r.chat_id ?? '',
        chat_title: r.chat_title ?? '',
        enabled: Boolean(r.enabled),
    }));
};

syncRouteDrafts(props.routes);

watch(
    () => props.routes,
    (next) => syncRouteDrafts(next),
    { deep: true },
);

watch(
    () => props.setting.enabled,
    (next) => {
        settingsForm.enabled = Boolean(next);
    },
);

const saveSettings = () => {
    settingsForm.put('/telegram/settings', {
        preserveScroll: true,
        onSuccess: () => {
            settingsForm.bot_token = '';
        },
    });
};

const toggleEnabled = () => {
    if (props.setting.has_token || settingsForm.bot_token.trim() !== '') {
        saveSettings();
    }
};

const clearToken = async () => {
    const ok = await confirmAction({
        title: 'Disconnect Bot Key?',
        message: 'Remove the saved Telegram bot token and pause automatic alerts?',
        detail: 'Your area group mappings stay saved, and you can paste a new key anytime.',
        confirmText: 'Remove Key',
        cancelText: 'Cancel',
        variant: 'destructive',
    });
    if (!ok) return;

    router.put(
        '/telegram/settings',
        { enabled: false, bot_token: null, clear_token: true },
        { preserveScroll: true },
    );
};

const detectGroups = () => {
    if (!props.setting.has_token || detecting.value) return;
    detecting.value = true;
    router.post(
        '/telegram/detect-groups',
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                detecting.value = false;
            },
        },
    );
};

const onSelectGroup = (draft, selectedChatId) => {
    if (selectedChatId === '__manual__') {
        manualModeKeys.value[draft.route_key] = true;
        return;
    }
    manualModeKeys.value[draft.route_key] = false;
    draft.chat_id = selectedChatId;
    if (!selectedChatId) {
        draft.chat_title = '';
        return;
    }
    const found = (props.setting.detected_chats ?? []).find((c) => String(c.chat_id) === String(selectedChatId));
    draft.chat_title = found?.title ?? draft.chat_title ?? '';
};

const isChatInDetected = (chatId) =>
    Boolean(chatId) && (props.setting.detected_chats ?? []).some((c) => String(c.chat_id) === String(chatId));

const saveRoutes = () => {
    if (savingRoutes.value) return;
    savingRoutes.value = true;
    router.put(
        '/telegram/routes',
        {
            routes: routeDrafts.value.map((r) => ({
                route_key: r.route_key,
                chat_id: r.chat_id || null,
                chat_title: r.chat_title || null,
                enabled: Boolean(r.enabled),
            })),
        },
        {
            preserveScroll: true,
            onFinish: () => {
                savingRoutes.value = false;
            },
        },
    );
};

const sendTest = (draft) => {
    if (!props.setting.has_token || !draft.chat_id || testingKey.value) return;
    testingKey.value = draft.route_key;
    router.post(
        `/telegram/routes/${encodeURIComponent(draft.route_key)}/test`,
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                testingKey.value = null;
            },
        },
    );
};

const testLatestOrder = () => {
    if (!props.setting.has_token || testingLatest.value) return;
    testingLatest.value = true;
    router.post(
        '/telegram/test-latest-order',
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                testingLatest.value = false;
            },
        },
    );
};
</script>

<template>
    <Head title="Telegram Alerts" />

    <AppLayout>
        <template #header>
            <h1 class="font-display text-base sm:text-lg uppercase text-primary truncate">Telegram Alerts</h1>
        </template>

        <template #actions>
            <div class="flex flex-wrap items-center gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    :disabled="!setting.has_token || testingLatest"
                    @click="testLatestOrder"
                >
                    <Send class="w-4 h-4" />
                    <span>{{ testingLatest ? 'Testing...' : 'Test Latest Order' }}</span>
                </Button>
                <Button
                    size="sm"
                    variant="outline"
                    :disabled="!setting.has_token || detecting"
                    @click="detectGroups"
                >
                    <RefreshCw :class="['w-4 h-4', detecting ? 'animate-spin' : '']" />
                    <span>{{ detecting ? 'Detecting...' : 'Detect Groups' }}</span>
                </Button>
                <Button size="sm" :disabled="savingRoutes" @click="saveRoutes">
                    <Save class="w-4 h-4" />
                    <span>{{ savingRoutes ? 'Saving...' : 'Save Group Mapping' }}</span>
                </Button>
            </div>
        </template>

        <!-- Step 1: Bot Connection -->
        <Card>
            <template #header>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex items-center gap-2">
                        <Send class="w-4 h-4 text-primary shrink-0" />
                        <h2 class="text-sm sm:text-base font-bold text-base-content">1. Bot Connection</h2>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <span
                            v-if="setting.bot_username"
                            class="badge badge-sm badge-soft badge-success font-semibold"
                        >
                            @{{ setting.bot_username }}
                        </span>
                        <span
                            v-else-if="setting.has_token"
                            class="badge badge-sm badge-soft badge-info font-semibold"
                        >
                            Key Saved
                        </span>
                        <span v-else class="badge badge-sm badge-ghost">
                            Not Connected
                        </span>
                    </div>
                </div>
            </template>

            <form class="space-y-4" @submit.prevent="saveSettings">
                <label class="flex items-center justify-between gap-3 rounded-box border border-primary/20 bg-base-200/50 px-3.5 py-2.5 cursor-pointer">
                    <div>
                        <div class="text-sm font-bold text-base-content">Enable Automatic Order Alerts</div>
                        <div class="text-xs text-base-content/65">
                            Send new customer &amp; plant details automatically whenever an order is created.
                        </div>
                    </div>
                    <input
                        v-model="settingsForm.enabled"
                        type="checkbox"
                        class="toggle toggle-primary shrink-0"
                        @change="toggleEnabled"
                    />
                </label>

                <div
                    v-if="setting.has_token && !setting.enabled"
                    role="alert"
                    class="alert alert-warning alert-soft text-xs py-2.5"
                >
                    <AlertTriangle class="w-4 h-4 shrink-0" />
                    <span>
                        <strong>Automatic order alerts are currently paused.</strong> Test messages still work, but new orders will not notify your groups until you switch on <strong>Enable Automatic Order Alerts</strong> above.
                    </span>
                </div>

                <div class="grid grid-cols-1 lg:grid-cols-12 gap-3 items-end">
                    <fieldset class="fieldset lg:col-span-7">
                        <legend class="fieldset-legend text-xs font-semibold flex items-center gap-1.5">
                            <KeyRound class="w-3.5 h-3.5 text-primary" />
                            Bot Secret Key (from @BotFather)
                        </legend>
                        <Input
                            v-model="settingsForm.bot_token"
                            type="password"
                            autocomplete="off"
                            :placeholder="setting.has_token ? `Saved key: ${setting.masked_token} (leave blank to keep)` : 'Paste your @BotFather secret key here'"
                            class="input-sm sm:input-md"
                        />
                        <p v-if="settingsForm.errors.bot_token" class="text-xs text-error mt-1">
                            {{ settingsForm.errors.bot_token }}
                        </p>
                    </fieldset>

                    <div class="lg:col-span-5 flex flex-wrap items-center gap-2">
                        <Button type="submit" size="sm" :disabled="settingsForm.processing">
                            <Save class="w-4 h-4" />
                            {{ settingsForm.processing ? 'Saving...' : 'Save Bot Settings' }}
                        </Button>
                        <Button
                            v-if="setting.has_token"
                            type="button"
                            size="sm"
                            variant="outline"
                            :disabled="detecting"
                            @click="detectGroups"
                        >
                            <RefreshCw :class="['w-4 h-4', detecting ? 'animate-spin' : '']" />
                            {{ detecting ? 'Scanning...' : 'Detect My Telegram Groups' }}
                        </Button>
                        <button
                            v-if="setting.has_token"
                            type="button"
                            class="btn btn-ghost btn-sm text-error"
                            title="Remove saved key"
                            @click="clearToken"
                        >
                            <Trash2 class="w-4 h-4" />
                        </button>
                    </div>
                </div>

                <div class="rounded-box bg-base-200/70 border border-base-300 px-3 py-2 text-xs text-base-content/75 flex flex-wrap items-center justify-between gap-2">
                    <span>
                        Add your bot as a member of each Telegram group and send <strong class="text-base-content">/start</strong> inside every group, then click <strong class="text-base-content">Detect My Telegram Groups</strong>.
                    </span>
                    <span v-if="setting.detected_chats?.length > 0" class="badge badge-xs badge-soft badge-primary font-semibold">
                        {{ setting.detected_chats.length }} group(s) found
                    </span>
                </div>
            </form>
        </Card>

        <!-- Step 2: Area & Group Routing -->
        <Card>
            <template #header>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 class="text-sm sm:text-base font-bold text-base-content">2. Area, Pick-up &amp; No Address Routing</h2>
                        <div class="mt-1 flex flex-wrap items-center gap-1.5 text-[11px] text-base-content/70">
                            <span class="badge badge-xs badge-soft badge-info">1. Will Pickup → Pick-up</span>
                            <span class="badge badge-xs badge-soft badge-warning">2. Blank / N/A Address → No Address</span>
                            <span class="badge badge-xs badge-soft badge-success">3. Customer Address → Area Group</span>
                        </div>
                    </div>
                    <Button size="sm" :disabled="savingRoutes" @click="saveRoutes">
                        <Save class="w-4 h-4" />
                        <span>{{ savingRoutes ? 'Saving...' : 'Save Mapping' }}</span>
                    </Button>
                </div>
            </template>

            <div class="divide-y divide-base-200">
                <div
                    v-for="draft in routeDrafts"
                    :key="draft.route_key"
                    class="py-3 first:pt-0 last:pb-0 flex flex-col lg:flex-row lg:items-center justify-between gap-2.5"
                >
                    <div class="flex items-center justify-between lg:justify-start gap-2.5 lg:w-64 shrink-0">
                        <div class="flex items-center gap-2 min-w-0">
                            <input
                                v-model="draft.enabled"
                                type="checkbox"
                                class="toggle toggle-xs toggle-primary shrink-0"
                                :aria-label="`Enable ${draft.label}`"
                            />
                            <span class="font-semibold text-sm text-base-content truncate">
                                {{ draft.label }}
                            </span>
                        </div>
                        <span
                            :class="[
                                'badge badge-xs font-semibold shrink-0',
                                draft.chat_id ? 'badge-soft badge-success' : 'badge-ghost',
                            ]"
                        >
                            {{ draft.chat_id ? 'Linked' : 'Not linked' }}
                        </span>
                    </div>

                    <div class="flex flex-wrap sm:flex-nowrap items-center gap-2 flex-1 min-w-0">
                        <div class="flex-1 min-w-48">
                            <select
                                v-if="!manualModeKeys[draft.route_key] && (isChatInDetected(draft.chat_id) || !draft.chat_id)"
                                :value="draft.chat_id"
                                class="select select-sm w-full bg-base-100 border-primary/30"
                                @change="onSelectGroup(draft, $event.target.value)"
                            >
                                <option value="">— Not linked —</option>
                                <option
                                    v-for="chat in setting.detected_chats"
                                    :key="chat.chat_id"
                                    :value="chat.chat_id"
                                >
                                    {{ chat.title }}
                                </option>
                                <option value="__manual__">Enter Group Chat ID manually...</option>
                            </select>

                            <div v-else class="flex items-center gap-1.5">
                                <input
                                    v-model="draft.chat_id"
                                    type="text"
                                    placeholder="Group Chat ID (e.g. -1001234567890)"
                                    class="input input-sm flex-1 bg-base-100 border-primary/30 font-mono text-xs"
                                />
                                <input
                                    v-model="draft.chat_title"
                                    type="text"
                                    placeholder="Group name"
                                    class="input input-sm w-32 sm:w-40 bg-base-100 border-primary/30 text-xs"
                                />
                            </div>
                        </div>

                        <button
                            type="button"
                            class="btn btn-xs btn-ghost shrink-0"
                            :title="manualModeKeys[draft.route_key] ? 'Pick from detected list' : 'Edit Chat ID manually'"
                            @click="manualModeKeys[draft.route_key] = !manualModeKeys[draft.route_key]"
                        >
                            <Edit3 class="w-3.5 h-3.5" />
                        </button>

                        <Button
                            size="xs"
                            variant="outline"
                            :disabled="!setting.has_token || !draft.chat_id || testingKey === draft.route_key"
                            class="shrink-0"
                            @click="sendTest(draft)"
                        >
                            <Send class="w-3.5 h-3.5" />
                            <span>{{ testingKey === draft.route_key ? 'Sending...' : 'Test' }}</span>
                        </Button>
                    </div>
                </div>
            </div>

            <div class="mt-4 pt-3 border-t border-base-200 flex justify-end">
                <Button size="sm" :disabled="savingRoutes" @click="saveRoutes">
                    <Save class="w-4 h-4" />
                    <span>{{ savingRoutes ? 'Saving...' : 'Save Group Mapping' }}</span>
                </Button>
            </div>
        </Card>

        <!-- Step 3: Recent Delivery Log -->
        <Card>
            <template #header>
                <button
                    type="button"
                    class="w-full flex items-center justify-between gap-2 text-left"
                    @click="showLogs = !showLogs"
                >
                    <div class="flex items-center gap-2">
                        <h2 class="text-sm sm:text-base font-bold text-base-content">
                            3. Recent Telegram Alert Log ({{ logs.length }})
                        </h2>
                    </div>
                    <ChevronDown
                        :class="[
                            'w-4 h-4 text-base-content/60 transition-transform duration-200',
                            showLogs ? 'rotate-180 text-primary' : '',
                        ]"
                    />
                </button>
            </template>

            <div v-if="showLogs">
                <div v-if="logs.length === 0" class="py-6 text-center text-xs text-base-content/60">
                    No Telegram alerts sent yet. Send a Test message above or add an order to see logs here.
                </div>

                <div v-else class="overflow-x-auto">
                    <table class="table table-zebra table-xs sm:table-sm w-full">
                        <thead>
                            <tr class="text-[11px] uppercase tracking-wider text-base-content/70">
                                <th>Time</th>
                                <th>Order</th>
                                <th>Route / Group</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="log in logs" :key="log.id">
                                <td class="whitespace-nowrap text-xs text-base-content/70 tabular-nums">{{ log.sent_at }}</td>
                                <td class="text-xs font-semibold">
                                    <Link v-if="log.order_id" :href="`/orders?search=${log.order_id}`" class="link link-primary">
                                        Order #{{ log.order_id }}
                                    </Link>
                                    <span v-else class="text-base-content/60">Test Message</span>
                                </td>
                                <td class="text-xs">
                                    <span class="font-medium text-base-content">{{ log.chat_title || log.route_key }}</span>
                                    <div v-if="log.error_message" class="text-[11px] text-error mt-0.5">
                                        {{ log.error_message }}
                                    </div>
                                </td>
                                <td>
                                    <span
                                        v-if="log.status === 'sent'"
                                        class="badge badge-xs badge-soft badge-success gap-1 font-semibold"
                                    >
                                        <CheckCircle2 class="w-3 h-3" />
                                        Sent
                                    </span>
                                    <span
                                        v-else-if="log.status === 'skipped'"
                                        class="badge badge-xs badge-soft badge-warning gap-1 font-semibold"
                                    >
                                        <AlertTriangle class="w-3 h-3" />
                                        Skipped
                                    </span>
                                    <span
                                        v-else
                                        class="badge badge-xs badge-soft badge-error gap-1 font-semibold"
                                    >
                                        <AlertTriangle class="w-3 h-3" />
                                        Failed
                                    </span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </Card>
    </AppLayout>
</template>
