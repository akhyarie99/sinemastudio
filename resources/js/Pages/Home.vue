<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const page = usePage();
const flashError = computed(() => (page.props.flash as { error?: string | null } | undefined)?.error ?? null);
</script>

<template>
    <Head title="Masuk" />
    <main class="flex min-h-screen items-center justify-center bg-slate-950 p-6 text-slate-100">
        <div class="w-full max-w-md rounded-2xl border border-slate-800 bg-slate-900/90 p-8 shadow-2xl">
            <h1 class="text-center text-3xl font-bold tracking-tight text-amber-400">Sinema Studio</h1>
            <p class="mt-2 text-center text-sm text-slate-400">
                Studio produksi video YouTube sinematik & animasi Motion berbasis AI di browser.
            </p>

            <div v-if="flashError" class="mt-4 rounded-lg border border-rose-500/30 bg-rose-500/10 p-3 text-sm text-rose-300">
                {{ flashError }}
            </div>

            <a
                href="/auth/google/redirect"
                class="mt-6 flex w-full items-center justify-center gap-3 rounded-xl bg-amber-400 px-5 py-3 text-sm font-semibold text-slate-950 transition hover:bg-amber-300"
            >
                Masuk dengan Google
            </a>

            <p class="mt-4 text-center text-xs text-slate-500">
                Pengguna baru otomatis mendapatkan 4 kredit gratis dan 2× render MP4 gratis setiap hari.
            </p>
        </div>
    </main>
</template>
