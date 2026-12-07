<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { api, extractApiError } from '@/lib/api';
import { useAuthStore } from '@/stores/auth';
import type { ApiKeyItem, ApiKeyProviderName, QuotaGuideRow } from '@/types/studio';

const props = defineProps<{
    open: boolean;
    provider: ApiKeyProviderName;
    quotaGuide: { gemini?: QuotaGuideRow[]; cloudflare?: QuotaGuideRow[] };
    tutorialVideoUrl?: string;
}>();

const emit = defineEmits<{
    close: [];
}>();

const { t, tm } = useI18n();
const authStore = useAuthStore();

const keys = ref<ApiKeyItem[]>([]);
const loading = ref(false);
const testing = ref(false);
const saving = ref(false);
const errorMessage = ref<string | null>(null);
const successMessage = ref<string | null>(null);

const label = ref('');
const apiKey = ref('');
const cfMode = ref<'standard' | 'custom'>('standard');
const cfAccountId = ref('');
const cfApiToken = ref('');
const cfWorkerUrl = ref('');
const cfWorkerSecret = ref('');

const maxKeys = computed(() => authStore.user?.key_counts.max ?? 10);
const steps = computed(() =>
    (props.provider === 'gemini' ? tm('keys.gemini_steps') : tm('keys.cloudflare_steps')) as string[],
);
const guideRows = computed<QuotaGuideRow[]>(() =>
    props.provider === 'gemini' ? (props.quotaGuide.gemini ?? []) : (props.quotaGuide.cloudflare ?? []),
);

const externalConsoleUrl = computed(() =>
    props.provider === 'gemini'
        ? 'https://aistudio.google.com/apikey'
        : 'https://dash.cloudflare.com/',
);

async function loadKeys(): Promise<void> {
    loading.value = true;
    errorMessage.value = null;
    try {
        const res = await api.getKeys(props.provider);
        keys.value = res.keys;
        authStore.updateKeyCounts(res.counts);
    } catch (err) {
        errorMessage.value = extractApiError(err).message;
    } finally {
        loading.value = false;
    }
}

function buildPayload(): Record<string, unknown> {
    if (props.provider === 'gemini') {
        return {
            label: label.value.trim() || null,
            api_key: apiKey.value.trim(),
        };
    }

    if (cfMode.value === 'custom') {
        return {
            label: label.value.trim() || null,
            worker_url: cfWorkerUrl.value.trim(),
            worker_secret: cfWorkerSecret.value.trim(),
        };
    }

    return {
        label: label.value.trim() || null,
        account_id: cfAccountId.value.trim(),
        api_token: cfApiToken.value.trim(),
    };
}

function resetForm(): void {
    label.value = '';
    apiKey.value = '';
    cfAccountId.value = '';
    cfApiToken.value = '';
    cfWorkerUrl.value = '';
    cfWorkerSecret.value = '';
}

async function handleTest(): Promise<void> {
    testing.value = true;
    errorMessage.value = null;
    successMessage.value = null;
    try {
        const res = await api.testKey(props.provider, buildPayload());
        successMessage.value = res.message;
    } catch (err) {
        errorMessage.value = extractApiError(err).message;
    } finally {
        testing.value = false;
    }
}

async function handleSave(): Promise<void> {
    saving.value = true;
    errorMessage.value = null;
    successMessage.value = null;
    try {
        const res = await api.saveKey(props.provider, buildPayload());
        keys.value = [...keys.value, res.key].sort((a, b) => a.slot - b.slot);
        authStore.updateKeyCounts(res.counts);
        successMessage.value = res.message;
        resetForm();
    } catch (err) {
        errorMessage.value = extractApiError(err).message;
    } finally {
        saving.value = false;
    }
}

async function handleRetest(item: ApiKeyItem): Promise<void> {
    errorMessage.value = null;
    successMessage.value = null;
    try {
        const res = await api.testKey(props.provider, { id: item.id });
        if (res.key) {
            keys.value = keys.value.map((k) => (k.id === item.id ? res.key! : k));
        }
        successMessage.value = res.message;
    } catch (err) {
        errorMessage.value = extractApiError(err).message;
        await loadKeys();
    }
}

async function handleDelete(item: ApiKeyItem): Promise<void> {
    errorMessage.value = null;
    successMessage.value = null;
    try {
        const res = await api.deleteKey(props.provider, item.id);
        keys.value = keys.value.filter((k) => k.id !== item.id);
        authStore.updateKeyCounts(res.counts);
        successMessage.value = res.message;
    } catch (err) {
        errorMessage.value = extractApiError(err).message;
    }
}

watch(
    () => [props.open, props.provider],
    ([isOpen]) => {
        if (isOpen) {
            errorMessage.value = null;
            successMessage.value = null;
            loadKeys();
        }
    },
);
</script>

<template>
    <div
        v-if="open"
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 p-4 backdrop-blur-sm"
        role="dialog"
        aria-modal="true"
        @keydown.esc="emit('close')"
    >
        <div class="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-2xl border border-slate-800 bg-slate-900 p-6 shadow-2xl">
            <div class="flex items-start justify-between gap-4 border-b border-slate-800 pb-4">
                <div>
                    <h2 class="text-lg font-bold text-amber-400">
                        {{ provider === 'gemini' ? t('keys.gemini_title') : t('keys.cloudflare_title') }}
                    </h2>
                </div>
                <button
                    type="button"
                    class="rounded-lg border border-slate-700 px-3 py-1 text-xs text-slate-300 hover:bg-slate-800"
                    :aria-label="t('app.close')"
                    @click="emit('close')"
                >
                    {{ t('app.close') }}
                </button>
            </div>

            <div class="mt-4 rounded-xl border border-slate-800 bg-slate-950/60 p-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h3 class="text-xs font-semibold tracking-wider text-slate-300 uppercase">
                        {{ t('keys.guide_title') }}
                    </h3>
                    <div class="flex gap-2">
                        <a
                            :href="externalConsoleUrl"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="rounded-lg bg-amber-400/15 px-3 py-1 text-xs font-medium text-amber-300 hover:bg-amber-400/25"
                        >
                            {{ provider === 'gemini' ? t('keys.open_aistudio') : t('keys.open_cloudflare') }}
                        </a>
                        <a
                            v-if="tutorialVideoUrl"
                            :href="tutorialVideoUrl"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="rounded-lg border border-slate-700 px-3 py-1 text-xs text-slate-300 hover:bg-slate-800"
                        >
                            {{ t('keys.watch_tutorial') }}
                        </a>
                    </div>
                </div>
                <ol class="mt-3 list-inside list-decimal space-y-1 text-xs text-slate-400">
                    <li v-for="(step, idx) in steps" :key="idx">{{ step }}</li>
                </ol>
            </div>

            <div v-if="errorMessage" class="mt-4 rounded-lg border border-rose-500/30 bg-rose-500/10 p-3 text-xs text-rose-300">
                {{ errorMessage }}
            </div>
            <div v-if="successMessage" class="mt-4 rounded-lg border border-emerald-500/30 bg-emerald-500/10 p-3 text-xs text-emerald-300">
                {{ successMessage }}
            </div>

            <form class="mt-4 space-y-3" @submit.prevent="handleSave">
                <div v-if="provider === 'cloudflare'" class="flex gap-2">
                    <button
                        type="button"
                        class="rounded-lg px-3 py-1.5 text-xs font-medium"
                        :class="cfMode === 'standard' ? 'bg-amber-400 text-slate-950' : 'border border-slate-700 text-slate-300'"
                        @click="cfMode = 'standard'"
                    >
                        {{ t('keys.mode_standard') }}
                    </button>
                    <button
                        type="button"
                        class="rounded-lg px-3 py-1.5 text-xs font-medium"
                        :class="cfMode === 'custom' ? 'bg-amber-400 text-slate-950' : 'border border-slate-700 text-slate-300'"
                        @click="cfMode = 'custom'"
                    >
                        {{ t('keys.mode_custom') }}
                    </button>
                </div>

                <div>
                    <label class="mb-1 block text-xs text-slate-400">{{ t('keys.label_field') }}</label>
                    <input
                        v-model="label"
                        type="text"
                        maxlength="60"
                        :placeholder="t('keys.label_placeholder')"
                        class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-slate-100 focus:border-amber-400 focus:outline-none"
                    />
                </div>

                <div v-if="provider === 'gemini'">
                    <label class="mb-1 block text-xs text-slate-400">{{ t('keys.gemini_input') }}</label>
                    <input
                        v-model="apiKey"
                        type="password"
                        required
                        :placeholder="t('keys.gemini_placeholder')"
                        class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-slate-100 focus:border-amber-400 focus:outline-none"
                    />
                </div>

                <template v-else-if="cfMode === 'standard'">
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-xs text-slate-400">{{ t('keys.cf_account_id') }}</label>
                            <input
                                v-model="cfAccountId"
                                type="text"
                                required
                                :placeholder="t('keys.cf_account_placeholder')"
                                class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-slate-100 focus:border-amber-400 focus:outline-none"
                            />
                        </div>
                        <div>
                            <label class="mb-1 block text-xs text-slate-400">{{ t('keys.cf_api_token') }}</label>
                            <input
                                v-model="cfApiToken"
                                type="password"
                                required
                                :placeholder="t('keys.cf_token_placeholder')"
                                class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-slate-100 focus:border-amber-400 focus:outline-none"
                            />
                        </div>
                    </div>
                </template>

                <template v-else>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-xs text-slate-400">{{ t('keys.cf_worker_url') }}</label>
                            <input
                                v-model="cfWorkerUrl"
                                type="url"
                                required
                                :placeholder="t('keys.cf_worker_url_placeholder')"
                                class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-slate-100 focus:border-amber-400 focus:outline-none"
                            />
                        </div>
                        <div>
                            <label class="mb-1 block text-xs text-slate-400">{{ t('keys.cf_worker_secret') }}</label>
                            <input
                                v-model="cfWorkerSecret"
                                type="password"
                                class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-slate-100 focus:border-amber-400 focus:outline-none"
                            />
                        </div>
                    </div>
                </template>

                <div class="flex flex-wrap gap-2 pt-1">
                    <button
                        type="button"
                        :disabled="testing || saving"
                        class="rounded-lg border border-slate-700 px-4 py-2 text-xs font-medium text-slate-200 hover:bg-slate-800 disabled:opacity-50"
                        @click="handleTest"
                    >
                        {{ t('keys.test_btn') }}
                    </button>
                    <button
                        type="submit"
                        :disabled="testing || saving"
                        class="rounded-lg bg-amber-400 px-4 py-2 text-xs font-semibold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                    >
                        {{ saving ? t('keys.saving_btn') : t('keys.save_btn') }}
                    </button>
                </div>
            </form>

            <div class="mt-6">
                <h3 class="text-xs font-semibold tracking-wider text-slate-300 uppercase">
                    {{ t('keys.slots_title', { count: keys.length, max: maxKeys }) }}
                </h3>

                <div v-if="loading" class="mt-2 text-xs text-slate-400">{{ t('app.loading') }}</div>
                <div
                    v-else-if="keys.length === 0"
                    class="mt-2 rounded-xl border border-dashed border-slate-800 p-4 text-center text-xs text-slate-400"
                >
                    {{ t('keys.slots_empty') }}
                </div>
                <ul v-else class="mt-2 space-y-2">
                    <li
                        v-for="item in keys"
                        :key="item.id"
                        class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-slate-800 bg-slate-950/60 px-3 py-2.5 text-xs"
                    >
                        <div>
                            <div class="flex items-center gap-2">
                                <span class="font-semibold text-slate-200">Slot #{{ item.slot }}</span>
                                <span class="font-mono text-slate-400">{{ item.secret_hint }}</span>
                                <span
                                    class="rounded-full px-2 py-0.5 text-[11px] font-medium"
                                    :class="{
                                        'bg-emerald-500/15 text-emerald-300': item.status === 'valid',
                                        'bg-amber-500/15 text-amber-300': item.status === 'cooldown',
                                        'bg-rose-500/15 text-rose-300': item.status === 'invalid',
                                        'bg-slate-700 text-slate-300': item.status === 'disabled',
                                    }"
                                >
                                    {{ t(`keys.status_${item.status}`) }}
                                </span>
                            </div>
                            <p v-if="item.last_error" class="mt-1 text-[11px] text-rose-300">{{ item.last_error }}</p>
                        </div>
                        <div class="flex gap-2">
                            <button
                                type="button"
                                class="rounded-md border border-slate-700 px-2.5 py-1 text-slate-200 hover:bg-slate-800"
                                @click="handleRetest(item)"
                            >
                                {{ t('keys.retest_btn') }}
                            </button>
                            <button
                                type="button"
                                class="rounded-md border border-rose-500/30 px-2.5 py-1 text-rose-300 hover:bg-rose-500/10"
                                @click="handleDelete(item)"
                            >
                                {{ t('keys.delete_btn') }}
                            </button>
                        </div>
                    </li>
                </ul>
            </div>

            <div v-if="guideRows.length > 0" class="mt-6 rounded-xl border border-slate-800 bg-slate-950/50 p-4">
                <h3 class="text-xs font-semibold text-slate-300">{{ t('keys.quota_guide_title') }}</h3>
                <table class="mt-2 w-full text-left text-xs">
                    <thead>
                        <tr class="border-b border-slate-800 text-slate-400">
                            <th class="py-1.5 pr-3">{{ t('keys.quota_col_tier') }}</th>
                            <th class="py-1.5 pr-3">{{ t('keys.quota_col_estimate') }}</th>
                            <th class="py-1.5">{{ t('keys.quota_col_note') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(row, idx) in guideRows" :key="idx" class="border-b border-slate-900 text-slate-300">
                            <td class="py-1.5 pr-3 font-medium">{{ row.tier }}</td>
                            <td class="py-1.5 pr-3 text-amber-300">{{ row.estimate }}</td>
                            <td class="py-1.5 text-slate-400">{{ row.recommendation }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</template>
