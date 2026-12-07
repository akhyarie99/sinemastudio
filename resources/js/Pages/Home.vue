<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

interface DemoAccount {
    name: string;
    email: string;
    role: string;
    credits: number;
}

defineProps<{
    demoAccounts?: DemoAccount[];
}>();

const page = usePage();
const { t } = useI18n();
const loadingEmail = ref<string | null>(null);
const flashError = computed(() => (page.props.flash as { error?: string | null } | undefined)?.error ?? null);
const studioConfig = computed(
    () => (page.props.studio as { free_renders_per_day?: number } | undefined) ?? { free_renders_per_day: 2 },
);

function loginAsDemo(email: string): void {
    loadingEmail.value = email;
    router.post('/auth/demo-login', { email }, {
        onFinish: () => {
            loadingEmail.value = null;
        },
    });
}
</script>

<template>
    <Head :title="t('auth.login_title')" />
    <main class="flex min-h-screen items-center justify-center bg-slate-950 p-6 text-slate-100">
        <div class="w-full max-w-md rounded-2xl border border-slate-800 bg-slate-900/90 p-8 shadow-2xl">
            <h1 class="text-center text-3xl font-bold tracking-tight text-amber-400">{{ t('app.name') }}</h1>
            <p class="mt-2 text-center text-sm text-slate-400">
                {{ t('app.tagline') }}
            </p>

            <div v-if="flashError" class="mt-4 rounded-lg border border-rose-500/30 bg-rose-500/10 p-3 text-sm text-rose-300">
                {{ flashError }}
            </div>

            <a
                href="/auth/google/redirect"
                class="mt-6 flex w-full items-center justify-center gap-3 rounded-xl bg-amber-400 px-5 py-3 text-sm font-semibold text-slate-950 transition hover:bg-amber-300"
            >
                {{ t('auth.login_google') }}
            </a>

            <p class="mt-4 text-center text-xs text-slate-500">
                {{ t('auth.signup_perk', { credits: 4, renders: studioConfig.free_renders_per_day ?? 2 }) }}
            </p>

            <div v-if="demoAccounts && demoAccounts.length > 0" class="mt-5 rounded-xl border border-slate-800 bg-slate-950/60 p-3.5">
                <p class="text-[11px] font-semibold uppercase tracking-wider text-amber-300">{{ t('auth.demo_title') }}</p>
                <p class="mt-0.5 text-[11px] text-slate-400">{{ t('auth.demo_hint') }}</p>
                <div class="mt-2.5 flex flex-col gap-2">
                    <button
                        v-for="acc in demoAccounts"
                        :key="acc.email"
                        type="button"
                        :disabled="loadingEmail !== null"
                        class="flex w-full items-center justify-between rounded-lg border border-slate-800 bg-slate-900 px-3 py-2 text-left text-xs transition hover:border-amber-400/50 hover:bg-slate-800 disabled:opacity-60"
                        @click="loginAsDemo(acc.email)"
                    >
                        <span class="font-semibold text-slate-100">{{ acc.name }} ({{ acc.role }})</span>
                        <span class="rounded bg-amber-400/15 px-2 py-0.5 font-mono text-[11px] text-amber-300">
                            {{ acc.credits }} {{ t('credits.unit') }}
                        </span>
                    </button>
                </div>
            </div>

            <div class="mt-5 flex items-center justify-center gap-4 border-t border-slate-800 pt-4 text-xs text-slate-400">
                <Link href="/legal/terms" class="transition hover:text-amber-300">{{ t('auth.terms') }}</Link>
                <span aria-hidden="true" class="text-slate-700">•</span>
                <Link href="/legal/privacy" class="transition hover:text-amber-300">{{ t('auth.privacy') }}</Link>
            </div>
        </div>
    </main>
</template>
