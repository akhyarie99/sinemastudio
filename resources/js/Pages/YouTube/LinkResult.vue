<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';

defineProps<{
    ok: boolean;
    title: string;
    message: string;
    target_email?: string;
    channels?: string[];
}>();
</script>

<template>
    <Head :title="title" />
    <main class="flex min-h-screen items-center justify-center bg-slate-950 px-6 py-12 text-slate-100">
        <div class="w-full max-w-lg rounded-2xl border border-slate-800 bg-slate-900/90 p-7 text-center shadow-2xl">
            <div class="mx-auto mb-4 flex h-14 w-14 items-center justify-center rounded-full text-2xl" :class="ok ? 'bg-emerald-500/20 text-emerald-300' : 'bg-rose-500/20 text-rose-300'">
                {{ ok ? '✅' : '⚠️' }}
            </div>
            <h1 class="text-lg font-bold" :class="ok ? 'text-emerald-300' : 'text-rose-300'">
                {{ title }}
            </h1>
            <p class="mt-2 text-xs leading-relaxed text-slate-300">
                {{ message }}
            </p>

            <div v-if="ok && channels && channels.length > 0" class="mt-4 rounded-xl border border-slate-800 bg-slate-950 p-3 text-left text-xs">
                <p class="font-semibold text-amber-300">Channel yang berhasil ditautkan:</p>
                <ul class="mt-1 list-inside list-disc text-slate-200">
                    <li v-for="(c, idx) in channels" :key="idx">{{ c }}</li>
                </ul>
                <p v-if="target_email" class="mt-2 text-[11px] text-slate-400">
                    Akun Studio Produksi tujuan: <strong>{{ target_email }}</strong>
                </p>
            </div>

            <div class="mt-6 flex flex-wrap justify-center gap-3 text-xs">
                <span v-if="ok" class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-2 text-emerald-200">
                    Tab ini aman untuk ditutup — refresh halaman <strong>📺 YouTube</strong> di browser utama Anda.
                </span>
                <Link href="/youtube" class="rounded-xl bg-amber-400 px-4 py-2 font-bold text-slate-950 hover:bg-amber-300">
                    Buka Hub YouTube →
                </Link>
            </div>
        </div>
    </main>
</template>
