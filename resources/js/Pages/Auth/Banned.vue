<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

defineProps<{
    reason?: string | null;
}>();

const { t } = useI18n();
</script>

<template>
    <Head :title="t('auth.banned_title')" />
    <main class="flex min-h-screen items-center justify-center bg-slate-950 p-6 text-slate-100">
        <div class="w-full max-w-md rounded-2xl border border-rose-500/30 bg-slate-900/90 p-8 text-center shadow-2xl">
            <div class="mx-auto mb-4 flex h-12 w-12 items-center justify-center rounded-full bg-rose-500/20 text-rose-400">
                !
            </div>
            <h1 class="text-xl font-bold text-rose-300">{{ t('auth.banned_title') }}</h1>
            <p class="mt-2 text-sm text-slate-300">
                {{ t('auth.banned_desc') }}
            </p>
            <p v-if="reason" class="mt-4 rounded-lg bg-slate-800/80 p-3 text-xs text-slate-300">
                {{ t('auth.banned_reason', { reason }) }}
            </p>
            <a
                href="/"
                class="mt-6 inline-flex items-center justify-center rounded-lg border border-slate-700 px-4 py-2 text-sm font-medium text-slate-200 hover:bg-slate-800"
            >
                {{ t('auth.back_home') }}
            </a>
        </div>
    </main>
</template>
