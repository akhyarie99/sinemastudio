<script setup lang="ts">
import { computed, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useAuthStore } from '@/stores/auth';
import { useCatalogStore } from '@/stores/catalog';
import { useCreditsStore } from '@/stores/credits';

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

const balance = computed(() => authStore.user?.credit_balance ?? 0);
const packages = computed(() => catalogStore.catalog?.credit_packages ?? []);

function formatIdr(amount: number): string {
    return new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(amount);
}

watch(
    () => props.open,
    (isOpen) => {
        if (isOpen) {
            creditsStore.fetchCredits();
            catalogStore.ensureLoaded();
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

            <div class="mt-5">
                <div class="flex items-center justify-between">
                    <h3 class="text-xs font-semibold tracking-wider text-slate-300 uppercase">
                        {{ t('credits.packages_title') }}
                    </h3>
                    <span class="text-[11px] text-slate-400">{{ t('credits.topup_phase_note') }}</span>
                </div>
                <div class="mt-3 grid gap-3 sm:grid-cols-2">
                    <div
                        v-for="pkg in packages"
                        :key="pkg.id"
                        class="rounded-xl border border-slate-800 bg-slate-950/60 p-4"
                    >
                        <div class="flex items-center justify-between">
                            <span class="font-semibold text-slate-100">{{ pkg.name }}</span>
                            <span v-if="pkg.badge" class="rounded-full bg-amber-400/20 px-2 py-0.5 text-[10px] font-semibold text-amber-300">
                                {{ pkg.badge }}
                            </span>
                        </div>
                        <p class="mt-1 text-xl font-bold text-amber-400">{{ pkg.credits }} {{ t('credits.unit') }}</p>
                        <p class="text-xs text-slate-400">{{ formatIdr(pkg.price_idr) }}</p>
                    </div>
                </div>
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
