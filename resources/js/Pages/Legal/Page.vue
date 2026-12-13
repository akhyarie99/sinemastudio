<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';

defineProps<{
    kind: string;
    title: string;
    sections: Array<{ heading: string; body: string }>;
}>();
</script>

<template>
    <Head :title="title" />
    <main class="min-h-screen bg-slate-950 px-6 py-12 text-slate-100">
        <div class="mx-auto max-w-3xl rounded-2xl border border-slate-800 bg-slate-900/80 p-8">
            <Link href="/" class="text-xs font-semibold text-amber-300 hover:underline">← Studio Produksi</Link>
            <h1 class="mt-3 text-2xl font-bold text-amber-400">{{ title }}</h1>
            <div class="mt-6 space-y-5">
                <section v-for="(sec, idx) in sections" :key="idx">
                    <h2 class="text-sm font-bold text-slate-100">{{ sec.heading }}</h2>
                    <p class="mt-1 text-xs leading-relaxed text-slate-300">{{ sec.body }}</p>
                </section>
            </div>
        </div>
    </main>
</template>
