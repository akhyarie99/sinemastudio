<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import { api, extractApiError } from '@/lib/api';

interface SeriesSummary {
    uuid: string;
    title: string;
    topic: string;
    episode_count: number;
    duration_per_episode: number;
    aspect_ratio: string;
    language_code: string;
    status: string;
    niche: { id: number; slug: string; name: string } | null;
    projects_count: number;
    built_count: number;
    updated_at: string;
}

defineProps<{
    seriesList: SeriesSummary[];
}>();

const busyUuid = ref<string | null>(null);
const errorMsg = ref<string | null>(null);

async function removeSeries(item: SeriesSummary): Promise<void> {
    if (!confirm(`Hapus folder seri "${item.title}"? Proyek video masing-masing Part tetap aman di Proyek Saya.`)) {
        return;
    }
    busyUuid.value = item.uuid;
    errorMsg.value = null;
    try {
        await api.deleteSeries(item.uuid);
        router.reload();
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        busyUuid.value = null;
    }
}
</script>

<template>
    <Head title="Daftar Seri Video Berkelanjutan" />
    <AppLayout>
        <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
            <div>
                <Link href="/dashboard" class="text-xs text-amber-300 hover:underline">← Kembali ke Dashboard</Link>
                <h1 class="mt-1 text-xl font-bold text-slate-100">📚 Seri Video Berkelanjutan</h1>
                <p class="mt-0.5 text-xs text-slate-400">
                    Kelola rangkaian konten bersambung (Part 1 – Part N) dengan Karakter DNA &amp; gaya visual yang konsisten.
                </p>
            </div>
            <Link
                href="/dashboard"
                class="rounded-xl bg-amber-400 px-4 py-2 text-xs font-bold text-slate-950 hover:bg-amber-300"
            >
                + Buat Seri Baru dari Konten Video AI
            </Link>
        </div>

        <div v-if="errorMsg" class="mb-4 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-xs text-rose-300">
            {{ errorMsg }}
        </div>

        <div
            v-if="seriesList.length === 0"
            class="rounded-2xl border border-dashed border-slate-800 bg-slate-900/40 p-10 text-center"
        >
            <p class="text-sm font-semibold text-slate-200">Belum ada seri video berkelanjutan.</p>
            <p class="mt-1 text-xs text-slate-400">
                Buka tab <strong>Konten Video AI</strong> di Dashboard, pilih niche &amp; generate 3 angle, lalu pilih mode <strong>Seri Berkelanjutan</strong>.
            </p>
            <Link
                href="/dashboard"
                class="mt-4 inline-block rounded-xl bg-violet-400 px-4 py-2 text-xs font-bold text-slate-950 hover:bg-violet-300"
            >
                Mulai Buat Seri Sekarang →
            </Link>
        </div>

        <div v-else class="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
            <article
                v-for="item in seriesList"
                :key="item.uuid"
                class="flex flex-col justify-between rounded-2xl border border-slate-800 bg-slate-900/75 p-5"
            >
                <div>
                    <div class="flex items-start justify-between gap-2">
                        <h2 class="text-sm font-bold text-slate-100">{{ item.title }}</h2>
                        <span class="shrink-0 rounded-full bg-violet-500/20 px-2.5 py-0.5 text-[10px] font-bold text-violet-300">
                            {{ item.episode_count }} Part
                        </span>
                    </div>
                    <p class="mt-1.5 line-clamp-2 text-xs text-slate-400">{{ item.topic }}</p>
                    <div class="mt-3 flex flex-wrap gap-1.5 text-[11px] text-slate-300">
                        <span v-if="item.niche" class="rounded bg-slate-800 px-2 py-0.5">{{ item.niche.name }}</span>
                        <span class="rounded bg-slate-800 px-2 py-0.5">{{ item.duration_per_episode }} mnt/part</span>
                        <span class="rounded bg-slate-800 px-2 py-0.5">{{ item.aspect_ratio }}</span>
                        <span class="rounded bg-emerald-500/15 px-2 py-0.5 text-emerald-300">
                            {{ item.built_count }}/{{ item.episode_count }} naskah siap
                        </span>
                    </div>
                </div>

                <div class="mt-4 flex items-center justify-between gap-2 border-t border-slate-800 pt-3">
                    <Link
                        :href="`/series/${item.uuid}`"
                        class="rounded-xl bg-violet-400 px-3.5 py-2 text-xs font-bold text-slate-950 hover:bg-violet-300"
                    >
                        Buka Studio Seri →
                    </Link>
                    <button
                        type="button"
                        :disabled="busyUuid === item.uuid"
                        class="rounded-lg border border-rose-500/30 bg-rose-500/10 px-2.5 py-1.5 text-[11px] text-rose-300 hover:bg-rose-500/20 disabled:opacity-50"
                        @click="removeSeries(item)"
                    >
                        Hapus Seri
                    </button>
                </div>
            </article>
        </div>
    </AppLayout>
</template>
