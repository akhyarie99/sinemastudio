<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';

defineProps<{
    kind: string;
    title: string;
    sections: Array<{
        heading: string;
        body: string;
        links?: Array<{ label: string; url: string }>;
    }>;
}>();
</script>

<template>
    <Head :title="title" />
    <main class="min-h-screen bg-slate-950 px-6 py-12 text-slate-100">
        <div class="mx-auto max-w-3xl rounded-2xl border border-slate-800 bg-slate-900/80 p-8">
            <Link href="/" class="text-xs font-semibold text-amber-300 hover:underline">← Studio Produksi</Link>
            <h1 class="mt-3 text-2xl font-bold text-amber-400">{{ title }}</h1>
            <p class="mt-1 text-xs text-slate-400">Terakhir diperbarui: 15 Desember 2026 • Layanan resmi https://studioproduksi.my.id</p>
            <div class="mt-6 space-y-6">
                <section v-for="(sec, idx) in sections" :key="idx" class="border-b border-slate-800/70 pb-5 last:border-b-0 last:pb-0">
                    <h2 class="text-sm font-bold text-slate-100">{{ sec.heading }}</h2>
                    <p class="mt-1.5 text-xs leading-relaxed text-slate-300">{{ sec.body }}</p>
                    <div v-if="sec.links && sec.links.length > 0" class="mt-2.5 flex flex-wrap gap-2">
                        <a
                            v-for="(lnk, lIdx) in sec.links"
                            :key="lIdx"
                            :href="lnk.url"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="rounded-lg border border-sky-500/35 bg-sky-500/10 px-2.5 py-1 text-[11px] font-semibold text-sky-300 hover:bg-sky-500/20"
                        >
                            {{ lnk.label }} ↗
                        </a>
                    </div>
                </section>
            </div>
        </div>
    </main>
</template>
