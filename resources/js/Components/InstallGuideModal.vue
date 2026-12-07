<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { usePwaStore } from '@/stores/pwa';

defineProps<{
    open: boolean;
}>();

const emit = defineEmits<{
    close: [];
}>();

const { t, tm } = useI18n();
const pwaStore = usePwaStore();
const iosSteps = computed(() => tm('pwa.ios_steps') as string[]);
</script>

<template>
    <div
        v-if="open"
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 p-4 backdrop-blur-sm"
        role="dialog"
        aria-modal="true"
        @keydown.esc="emit('close')"
    >
        <div class="w-full max-w-md rounded-2xl border border-slate-800 bg-slate-900 p-6 shadow-2xl">
            <div class="flex items-center justify-between border-b border-slate-800 pb-3">
                <h2 class="text-base font-bold text-amber-400">{{ t('pwa.title') }}</h2>
                <button
                    type="button"
                    class="rounded-lg border border-slate-700 px-2.5 py-1 text-xs text-slate-300 hover:bg-slate-800"
                    @click="emit('close')"
                >
                    {{ t('app.close') }}
                </button>
            </div>

            <div class="mt-4 space-y-3 text-xs text-slate-300">
                <template v-if="pwaStore.isIos">
                    <h3 class="font-semibold text-slate-100">{{ t('pwa.ios_title') }}</h3>
                    <ol class="list-inside list-decimal space-y-1.5 text-slate-300">
                        <li v-for="(step, idx) in iosSteps" :key="idx">{{ step }}</li>
                    </ol>
                </template>
                <template v-else>
                    <p class="leading-relaxed text-slate-300">{{ t('pwa.desktop_desc') }}</p>
                    <button
                        v-if="pwaStore.deferredPrompt"
                        type="button"
                        class="rounded-lg bg-amber-400 px-4 py-2 text-xs font-semibold text-slate-950 hover:bg-amber-300"
                        @click="pwaStore.triggerInstall()"
                    >
                        {{ t('pwa.install_now') }}
                    </button>
                </template>
            </div>
        </div>
    </div>
</template>
