<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { api, extractApiError } from '@/lib/api';
import { useAuthStore } from '@/stores/auth';
import { useCatalogStore } from '@/stores/catalog';
import { useCreditsStore } from '@/stores/credits';
import type { TopupOrderItem } from '@/types/studio';

const props = defineProps<{
    open: boolean;
}>();

const emit = defineEmits<{
    close: [];
}>();

const { t } = useI18n();
const authStore = useAuthStore();
const creditsStore = useCreditsStore();
const catalogStore = useCatalogStore();

const orders = ref<TopupOrderItem[]>([]);
const creatingSlug = ref<string | null>(null);
const errorMessage = ref<string | null>(null);

const balance = computed(() => authStore.user?.credit_balance ?? 0);
const packages = computed(() => catalogStore.catalog?.credit_packages ?? []);

function formatIdr(amount: number): string {
    return new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(amount);
}

async function loadOrders(): Promise<void> {
    try {
        const res = await api.getTopups();
        orders.value = res.orders as unknown as TopupOrderItem[];
    } catch {
        // ignore
    }
}

async function handleSelectPackage(slug: string): Promise<void> {
    creatingSlug.value = slug;
    errorMessage.value = null;
    try {
        const res = await api.createTopup(slug);
        await loadOrders();
        if (res.payment_url) {
            window.open(res.payment_url, '_blank', 'noopener,noreferrer');
        }
    } catch (err) {
        errorMessage.value = extractApiError(err).message;
    } finally {
        creatingSlug.value = null;
    }
}

watch(
    () => props.open,
    (isOpen) => {
        if (isOpen) {
            creditsStore.fetchCredits();
            catalogStore.ensureLoaded();
            loadOrders();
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
            <div class="flex items-center justify-between border-b border-slate-800 pb-3">
                <h2 class="text-lg font-bold text-amber-400">{{ t('credits.modal_title') }}</h2>
                <button
                    type="button"
                    class="rounded-lg border border-slate-700 px-3 py-1 text-xs text-slate-300 hover:bg-slate-800"
                    @click="emit('close')"
                >
                    {{ t('app.close') }}
                </button>
            </div>

            <div class="mt-4 flex items-center justify-between rounded-xl border border-amber-400/20 bg-amber-400/10 px-4 py-3">
                <span class="text-xs font-medium text-amber-200">{{ t('credits.current_balance') }}</span>
                <span class="text-2xl font-bold text-amber-300">{{ balance }} {{ t('credits.unit') }}</span>
            </div>

            <div v-if="errorMessage" class="mt-3 rounded-lg border border-rose-500/30 bg-rose-500/10 p-3 text-xs text-rose-300">
                {{ errorMessage }}
            </div>

            <div class="mt-5">
                <h3 class="text-xs font-semibold tracking-wider text-slate-300 uppercase">
                    {{ t('credits.packages_title') }}
                </h3>
                <div class="mt-3 grid gap-3 sm:grid-cols-2">
                    <div
                        v-for="pkg in packages"
                        :key="pkg.id"
                        class="flex flex-col justify-between rounded-xl border border-slate-800 bg-slate-950/60 p-4"
                    >
                        <div>
                            <div class="flex items-center justify-between">
                                <span class="font-semibold text-slate-100">{{ pkg.name }}</span>
                                <span v-if="pkg.badge" class="rounded-full bg-amber-400/20 px-2 py-0.5 text-[10px] font-semibold text-amber-300">
                                    {{ pkg.badge }}
                                </span>
                            </div>
                            <p class="mt-1 text-xl font-bold text-amber-400">{{ pkg.credits }} {{ t('credits.unit') }}</p>
                            <p class="text-xs text-slate-400">{{ formatIdr(pkg.price_idr) }}</p>
                        </div>
                        <button
                            type="button"
                            :disabled="creatingSlug === pkg.slug"
                            class="mt-3 rounded-lg bg-amber-400 px-3 py-1.5 text-xs font-bold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                            @click="handleSelectPackage(pkg.slug)"
                        >
                            {{ creatingSlug === pkg.slug ? t('app.loading') : t('credits.select_package') }}
                        </button>
                    </div>
                </div>
            </div>

            <div v-if="orders.length > 0" class="mt-6">
                <h3 class="text-xs font-semibold tracking-wider text-slate-300 uppercase">Order Top Up</h3>
                <ul class="mt-2 divide-y divide-slate-800 rounded-xl border border-slate-800 bg-slate-950/50 text-xs">
                    <li v-for="ord in orders" :key="ord.uuid" class="flex items-center justify-between px-3 py-2">
                        <div>
                            <span class="font-semibold text-slate-200">{{ ord.credits }} {{ t('credits.unit') }}</span>
                            <span class="ml-2 text-slate-400">{{ formatIdr(ord.amount_idr) }}</span>
                        </div>
                        <div class="flex items-center gap-2">
                            <span class="rounded-full bg-slate-800 px-2 py-0.5 text-[10px] text-slate-300 uppercase">
                                {{ ord.status }}
                            </span>
                            <a
                                v-if="ord.status === 'pending' && ord.payment_url"
                                :href="ord.payment_url"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="text-amber-300 hover:underline"
                            >
                                Bayar
                            </a>
                        </div>
                    </li>
                </ul>
            </div>

            <div class="mt-6">
                <h3 class="text-xs font-semibold tracking-wider text-slate-300 uppercase">
                    {{ t('credits.ledger_title') }}
                </h3>
                <div v-if="creditsStore.loading" class="mt-2 text-xs text-slate-400">{{ t('app.loading') }}</div>
                <div
                    v-else-if="creditsStore.ledger.length === 0"
                    class="mt-2 rounded-xl border border-dashed border-slate-800 p-4 text-center text-xs text-slate-400"
                >
                    {{ t('credits.ledger_empty') }}
                </div>
                <ul v-else class="mt-2 divide-y divide-slate-800 rounded-xl border border-slate-800 bg-slate-950/50">
                    <li
                        v-for="row in creditsStore.ledger"
                        :key="row.id"
                        class="flex items-center justify-between px-3 py-2 text-xs"
                    >
                        <div>
                            <p class="font-medium text-slate-200">{{ t(`credits.reason_${row.reason}`) }}</p>
                            <p v-if="row.note" class="text-[11px] text-slate-400">{{ row.note }}</p>
                        </div>
                        <div class="text-right">
                            <span
                                class="font-semibold"
                                :class="row.delta >= 0 ? 'text-emerald-400' : 'text-rose-400'"
                            >
                                {{ row.delta >= 0 ? `+${row.delta}` : row.delta }}
                            </span>
                            <p class="text-[11px] text-slate-500">→ {{ row.balance_after }}</p>
                        </div>
                    </li>
                </ul>
            </div>
        </div>
    </div>
</template>
