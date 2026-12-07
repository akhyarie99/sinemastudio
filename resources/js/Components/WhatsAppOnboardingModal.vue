<script setup lang="ts">
import { ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { api, extractApiError } from '@/lib/api';
import { useAuthStore } from '@/stores/auth';

const props = defineProps<{
    open: boolean;
}>();

const emit = defineEmits<{
    completed: [];
    logout: [];
}>();

const { t } = useI18n();
const authStore = useAuthStore();

const nameInput = ref(authStore.user?.name ?? '');
const phoneWaInput = ref(authStore.user?.phone_wa ?? '');
const busy = ref(false);
const errorMsg = ref<string | null>(null);

watch(
    () => props.open,
    (isOpen) => {
        if (isOpen && authStore.user) {
            nameInput.value = authStore.user.name ?? '';
            phoneWaInput.value = authStore.user.phone_wa ?? '';
            errorMsg.value = null;
        }
    },
    { immediate: true },
);

async function submitOnboarding(): Promise<void> {
    if (!nameInput.value.trim() || !phoneWaInput.value.trim()) {
        return;
    }

    busy.value = true;
    errorMsg.value = null;
    try {
        const res = await api.updatePhoneWa(phoneWaInput.value.trim(), nameInput.value.trim());
        authStore.updatePhoneWa(res.phone_wa, res.name);
        emit('completed');
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div
        v-if="open && authStore.user"
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/90 p-4 backdrop-blur-md"
        role="dialog"
        aria-modal="true"
    >
        <div class="w-full max-w-md rounded-2xl border border-amber-400/40 bg-slate-900 p-6 shadow-2xl">
            <span class="inline-block rounded-full border border-amber-400/35 bg-amber-400/10 px-3 py-1 text-[10px] font-bold uppercase tracking-wider text-amber-300">
                {{ t('onboarding.badge') }}
            </span>

            <h2 class="mt-3 text-lg font-extrabold text-white">
                {{ t('onboarding.title') }}
            </h2>
            <p class="mt-1.5 text-xs leading-relaxed text-slate-300">
                {{ t('onboarding.desc') }}
            </p>

            <div v-if="errorMsg" class="mt-3 rounded-lg border border-rose-500/40 bg-rose-500/10 p-2.5 text-xs text-rose-300">
                {{ errorMsg }}
            </div>

            <form class="mt-4 space-y-3 text-xs" @submit.prevent="submitOnboarding">
                <label class="block">
                    <span class="mb-1 block text-slate-400">{{ t('onboarding.email_label') }}</span>
                    <input
                        :value="authStore.user.email"
                        type="email"
                        readonly
                        class="w-full cursor-not-allowed rounded-lg border border-slate-800 bg-slate-950/70 px-3 py-2 text-slate-400"
                    />
                </label>

                <label class="block">
                    <span class="mb-1 block text-slate-300">{{ t('onboarding.name_label') }}</span>
                    <input
                        v-model="nameInput"
                        type="text"
                        required
                        minlength="2"
                        maxlength="120"
                        class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100 focus:border-amber-400 focus:outline-none"
                    />
                </label>

                <label class="block">
                    <span class="mb-1 block text-slate-300">{{ t('onboarding.wa_label') }}</span>
                    <input
                        v-model="phoneWaInput"
                        type="tel"
                        required
                        minlength="9"
                        maxlength="25"
                        :placeholder="t('onboarding.wa_placeholder')"
                        class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100 focus:border-amber-400 focus:outline-none"
                    />
                    <span class="mt-1 block text-[11px] text-slate-500">{{ t('onboarding.wa_hint') }}</span>
                </label>

                <button
                    type="submit"
                    :disabled="busy || !nameInput.trim() || !phoneWaInput.trim()"
                    class="w-full rounded-xl bg-amber-400 py-2.5 text-xs font-extrabold text-slate-950 transition hover:bg-amber-300 disabled:opacity-50"
                >
                    {{ busy ? t('onboarding.submitting') : t('onboarding.submit') }}
                </button>
            </form>

            <div class="mt-4 border-t border-slate-800 pt-3 text-center">
                <button
                    type="button"
                    class="text-[11px] text-slate-400 underline-offset-2 hover:text-slate-200 hover:underline"
                    @click="emit('logout')"
                >
                    {{ t('onboarding.switch_account') }}
                </button>
            </div>
        </div>
    </div>
</template>
