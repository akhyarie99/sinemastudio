<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import { api, extractApiError } from '@/lib/api';
import { downloadFlowPacketFile, isFlowExtensionDetected, sendPacketToFlowExtension } from '@/lib/flowExtension';
import { useCatalogStore } from '@/stores/catalog';

interface CharacterDnaForm {
    name: string;
    age_gender: string;
    face_hair: string;
    posture: string;
    clothing: string;
    details: string;
}

interface SeriesProp {
    uuid: string;
    title: string;
    topic: string;
    source_angles: Array<{ title?: string; perspective?: string; hook?: string }>;
    language_code: string;
    aspect_ratio: '16:9' | '9:16';
    episode_count: number;
    duration_per_episode: number;
    visual_style_id: number | null;
    voice_id: number | null;
    character_dna: CharacterDnaForm;
    outline: Array<{ part: number; title: string; summary: string; hook: string; cliffhanger: string }>;
    status: string;
    niche: { id: number; slug: string; name: string } | null;
}

interface EpisodeItem {
    part: number;
    project_uuid: string;
    title: string;
    duration_minutes: number;
    aspect_ratio: '16:9' | '9:16';
    scenes_count: number;
    progress_pct: number;
    summary: string;
    hook: string;
    cliffhanger: string;
    script_job: { uuid: string; status: string; error_message: string | null } | null;
}

const props = defineProps<{
    series: SeriesProp;
    episodes: EpisodeItem[];
}>();

const catalogStore = useCatalogStore();

function clonePlain<T>(val: T): T {
    return JSON.parse(JSON.stringify(val)) as T;
}

const seriesState = ref<SeriesProp>(clonePlain(props.series));
const episodesState = ref<EpisodeItem[]>(clonePlain(props.episodes));
const editableOutline = ref(
    props.episodes.map((ep) => ({
        part: ep.part,
        title: (ep.title || '').replace(new RegExp(`^Part\\s+${ep.part}\\s+—\\s+`, 'i'), '') || `Babak ${ep.part}`,
        summary: ep.summary || '',
        hook: ep.hook || '',
        cliffhanger: ep.cliffhanger || '',
    })),
);

const dnaForm = ref<CharacterDnaForm>({
    name: props.series.character_dna?.name ?? '',
    age_gender: props.series.character_dna?.age_gender ?? '',
    face_hair: props.series.character_dna?.face_hair ?? '',
    posture: props.series.character_dna?.posture ?? '',
    clothing: props.series.character_dna?.clothing ?? '',
    details: props.series.character_dna?.details ?? '',
});

const visualStyles = computed(() => catalogStore.catalog?.visual_styles ?? []);
const voices = computed(() => catalogStore.catalog?.voices ?? []);
const pendingPartsCount = computed(() => episodesState.value.filter((ep) => ep.scenes_count === 0).length);
const builtPartsCount = computed(() => episodesState.value.filter((ep) => ep.scenes_count > 0).length);
const hasActiveJobs = computed(() =>
    episodesState.value.some((ep) => ep.script_job && (ep.script_job.status === 'queued' || ep.script_job.status === 'running')),
);

const savingMeta = ref(false);
const savingDna = ref(false);
const regeneratingOutline = ref(false);
const appendingParts = ref(false);
const buildingBulk = ref(false);
const buildingPart = ref<number | null>(null);
const appendCount = ref<number>(3);
const showDnaPanel = ref(true);
const statusNotice = ref<string | null>(null);
const errorMsg = ref<string | null>(null);

let pollHandle: ReturnType<typeof setInterval> | null = null;

function syncOutlineEditor(eps: EpisodeItem[]): void {
    editableOutline.value = eps.map((ep) => ({
        part: ep.part,
        title: (ep.title || '').replace(new RegExp(`^Part\\s+${ep.part}\\s+—\\s+`, 'i'), '') || `Babak ${ep.part}`,
        summary: ep.summary || '',
        hook: ep.hook || '',
        cliffhanger: ep.cliffhanger || '',
    }));
}

async function refreshStatus(): Promise<void> {
    try {
        const res = await api.getSeriesStatus(seriesState.value.uuid);
        seriesState.value = res.series as unknown as SeriesProp;
        episodesState.value = res.episodes as unknown as EpisodeItem[];
        if (!hasActiveJobs.value && pollHandle) {
            clearInterval(pollHandle);
            pollHandle = null;
        }
    } catch {
        // Silent background refresh
    }
}

function ensurePolling(): void {
    if (pollHandle) {
        return;
    }
    pollHandle = setInterval(() => {
        void refreshStatus();
    }, 2500);
}

onMounted(async () => {
    await catalogStore.ensureLoaded();
    if (hasActiveJobs.value) {
        ensurePolling();
    }
});

onBeforeUnmount(() => {
    if (pollHandle) {
        clearInterval(pollHandle);
        pollHandle = null;
    }
});

async function handleSaveAll(): Promise<void> {
    savingMeta.value = true;
    errorMsg.value = null;
    statusNotice.value = null;
    try {
        const res = await api.updateSeries(seriesState.value.uuid, {
            title: seriesState.value.title,
            aspect_ratio: seriesState.value.aspect_ratio,
            duration_per_episode: Number(seriesState.value.duration_per_episode) || 3,
            visual_style_id: seriesState.value.visual_style_id,
            voice_id: seriesState.value.voice_id,
            outline: editableOutline.value,
        });
        seriesState.value = res.series as unknown as SeriesProp;
        episodesState.value = res.episodes as unknown as EpisodeItem[];
        syncOutlineEditor(episodesState.value);
        statusNotice.value = 'Pengaturan & outline semua Part berhasil disimpan.';
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        savingMeta.value = false;
    }
}

async function handleSaveDna(): Promise<void> {
    savingDna.value = true;
    errorMsg.value = null;
    statusNotice.value = null;
    try {
        const res = await api.saveSeriesCharacterDna(seriesState.value.uuid, {
            name: dnaForm.value.name,
            age_gender: dnaForm.value.age_gender,
            face_hair: dnaForm.value.face_hair,
            posture: dnaForm.value.posture,
            clothing: dnaForm.value.clothing,
            details: dnaForm.value.details,
        });
        statusNotice.value = `Karakter DNA seri dikunci ke semua Part (${res.updated_shots} shot diperbarui).`;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        savingDna.value = false;
    }
}

async function handleRegenerateOutline(): Promise<void> {
    if (!confirm('Susun ulang outline seluruh Part dengan AI? Ringkasan outline yang Anda edit manual akan diperbarui.')) {
        return;
    }
    regeneratingOutline.value = true;
    errorMsg.value = null;
    statusNotice.value = null;
    try {
        const res = await api.generateSeriesOutline(seriesState.value.uuid);
        seriesState.value = res.series as unknown as SeriesProp;
        episodesState.value = res.episodes as unknown as EpisodeItem[];
        syncOutlineEditor(episodesState.value);
        statusNotice.value = `Outline Part 1 – Part ${seriesState.value.episode_count} berhasil disusun ulang.`;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        regeneratingOutline.value = false;
    }
}

async function handleAppendParts(): Promise<void> {
    const count = Math.max(1, Math.min(20, Math.round(Number(appendCount.value) || 1)));
    appendingParts.value = true;
    errorMsg.value = null;
    statusNotice.value = null;
    try {
        const res = await api.appendSeriesParts(seriesState.value.uuid, count);
        seriesState.value = res.series as unknown as SeriesProp;
        episodesState.value = res.episodes as unknown as EpisodeItem[];
        syncOutlineEditor(episodesState.value);
        statusNotice.value = `Seri berhasil diperpanjang menjadi ${seriesState.value.episode_count} Part!`;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        appendingParts.value = false;
    }
}

async function handleBuildEpisodes(partNumbers?: number[]): Promise<void> {
    errorMsg.value = null;
    statusNotice.value = null;
    if (partNumbers && partNumbers.length === 1) {
        buildingPart.value = partNumbers[0];
    } else {
        buildingBulk.value = true;
    }
    try {
        await api.updateSeries(seriesState.value.uuid, {
            title: seriesState.value.title,
            aspect_ratio: seriesState.value.aspect_ratio,
            duration_per_episode: Number(seriesState.value.duration_per_episode) || 3,
            visual_style_id: seriesState.value.visual_style_id,
            voice_id: seriesState.value.voice_id,
            outline: editableOutline.value,
        });
        const res = await api.buildSeriesEpisodes(seriesState.value.uuid, partNumbers);
        statusNotice.value =
            res.queued_count > 0
                ? `${res.queued_count} Part masuk antrian penulisan naskah AI secara berurutan. Status diperbarui otomatis...`
                : 'Semua Part pada seri ini sudah memiliki naskah.';
        await refreshStatus();
        ensurePolling();
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        buildingPart.value = null;
        buildingBulk.value = false;
    }
}

async function sendPartToFlow(ep: EpisodeItem, openExtensionModal: () => void): Promise<void> {
    errorMsg.value = null;
    try {
        const packet = await api.getVideoFlowPacket(ep.project_uuid);
        const sent = sendPacketToFlowExtension(packet);
        if (sent) {
            statusNotice.value = `Paket Extension Flow untuk Part ${ep.part} dikirim!`;
        } else {
            downloadFlowPacketFile(packet, `part_${ep.part}_${seriesState.value.title}`);
            statusNotice.value = `Extension belum aktif — file JSON Part ${ep.part} diunduh. Klik "Pasang Extension Flow" bila perlu.`;
            if (!isFlowExtensionDetected()) {
                openExtensionModal();
            }
        }
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    }
}
</script>

<template>
    <Head :title="`Seri: ${seriesState.title}`" />
    <AppLayout v-slot="{ openExtensionModal }">
        <div class="mb-5 flex flex-wrap items-start justify-between gap-3">
            <div>
                <div class="flex flex-wrap items-center gap-3 text-xs">
                    <Link href="/series" class="text-violet-300 hover:underline">← Daftar Seri</Link>
                    <Link href="/dashboard" class="text-slate-400 hover:text-slate-200">Dashboard</Link>
                </div>
                <div class="mt-1.5 flex flex-wrap items-center gap-2.5">
                    <h1 class="text-xl font-bold text-slate-100">📚 {{ seriesState.title }}</h1>
                    <span class="rounded-full bg-violet-500/20 px-2.5 py-0.5 text-[11px] font-bold text-violet-300">
                        {{ seriesState.episode_count }} Part
                    </span>
                    <span class="rounded-full bg-emerald-500/15 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-300">
                        {{ builtPartsCount }}/{{ seriesState.episode_count }} Naskah Siap
                    </span>
                </div>
                <p class="mt-1 text-xs text-slate-400">
                    Topik: {{ seriesState.topic }}
                    <span v-if="seriesState.niche"> · Niche: {{ seriesState.niche.name }}</span>
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <button
                    type="button"
                    :disabled="savingMeta"
                    class="rounded-xl border border-slate-700 bg-slate-900 px-3.5 py-2 text-xs font-semibold text-slate-200 hover:bg-slate-800 disabled:opacity-50"
                    @click="handleSaveAll"
                >
                    {{ savingMeta ? 'Menyimpan...' : '💾 Simpan Outline & Setelan' }}
                </button>
                <button
                    type="button"
                    :disabled="regeneratingOutline"
                    class="rounded-xl border border-violet-500/40 bg-violet-500/10 px-3.5 py-2 text-xs font-semibold text-violet-200 hover:bg-violet-500/20 disabled:opacity-50"
                    @click="handleRegenerateOutline"
                >
                    {{ regeneratingOutline ? 'Menyusun Ulang...' : '🔄 Susun Ulang Outline AI' }}
                </button>
                <button
                    type="button"
                    :disabled="buildingBulk || pendingPartsCount === 0"
                    class="rounded-xl bg-amber-400 px-4 py-2 text-xs font-bold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                    @click="handleBuildEpisodes()"
                >
                    {{
                        buildingBulk
                            ? 'Mengantrekan...'
                            : pendingPartsCount > 0
                              ? `⚡ Generate Semua Naskah Kosong (${pendingPartsCount})`
                              : '✓ Semua Naskah Sudah Dibuat'
                    }}
                </button>
            </div>
        </div>

        <div v-if="errorMsg" class="mb-4 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-xs text-rose-300">
            {{ errorMsg }}
        </div>
        <div v-if="statusNotice" class="mb-4 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-xs text-emerald-300">
            {{ statusNotice }}
        </div>

        <!-- Master Settings & Extend Parts -->
        <div class="mb-5 grid gap-4 lg:grid-cols-3">
            <div class="rounded-2xl border border-slate-800 bg-slate-900/70 p-4 lg:col-span-2">
                <h2 class="text-xs font-bold tracking-wider text-amber-300 uppercase">Pengaturan Master Seluruh Part</h2>
                <div class="mt-3 grid gap-3 sm:grid-cols-2 md:grid-cols-4">
                    <div class="sm:col-span-2">
                        <label class="mb-1 block text-[11px] text-slate-400">Judul Seri</label>
                        <input
                            v-model="seriesState.title"
                            type="text"
                            class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-1.5 text-xs text-slate-100"
                        />
                    </div>
                    <div>
                        <label class="mb-1 block text-[11px] text-slate-400">Durasi / Part (mnt)</label>
                        <input
                            v-model.number="seriesState.duration_per_episode"
                            type="number"
                            min="1"
                            max="30"
                            class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-1.5 text-xs text-slate-100"
                        />
                    </div>
                    <div>
                        <label class="mb-1 block text-[11px] text-slate-400">Rasio Layar</label>
                        <select
                            v-model="seriesState.aspect_ratio"
                            class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-1.5 text-xs text-slate-100"
                        >
                            <option value="16:9">16:9 Landscape</option>
                            <option value="9:16">9:16 Portrait</option>
                        </select>
                    </div>
                    <div class="sm:col-span-2">
                        <label class="mb-1 block text-[11px] text-slate-400">Gaya Visual Default Semua Part</label>
                        <select
                            v-model="seriesState.visual_style_id"
                            class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-1.5 text-xs text-slate-100"
                        >
                            <option :value="null">Otomatis / Pilih per Storyboard</option>
                            <option v-for="vs in visualStyles" :key="vs.id" :value="vs.id">{{ vs.name }}</option>
                        </select>
                    </div>
                    <div class="sm:col-span-2">
                        <label class="mb-1 block text-[11px] text-slate-400">Suara Narator Default Semua Part</label>
                        <select
                            v-model="seriesState.voice_id"
                            class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-1.5 text-xs text-slate-100"
                        >
                            <option :value="null">Otomatis / Pilih per Storyboard</option>
                            <option v-for="v in voices" :key="v.id" :value="v.id">{{ v.display_name }} · {{ v.persona }}</option>
                        </select>
                    </div>
                </div>
            </div>

            <!-- Add More Parts -->
            <div class="flex flex-col justify-between rounded-2xl border border-violet-500/35 bg-violet-950/20 p-4">
                <div>
                    <h2 class="text-xs font-bold tracking-wider text-violet-300 uppercase">+ Perpanjang Seri</h2>
                    <p class="mt-1 text-[11px] leading-relaxed text-slate-400">
                        Ingin menambah episode lanjutan setelah Part {{ seriesState.episode_count }}? AI akan melanjutkan alur cerita dari cliffhanger terakhir.
                    </p>
                </div>
                <div class="mt-3 flex flex-wrap items-center gap-2">
                    <button
                        v-for="n in [1, 3, 5]"
                        :key="n"
                        type="button"
                        class="rounded-lg border px-2.5 py-1 text-xs font-semibold"
                        :class="appendCount === n ? 'border-violet-400 bg-violet-400 text-slate-950' : 'border-slate-700 bg-slate-950 text-slate-300'"
                        @click="appendCount = n"
                    >
                        +{{ n }}
                    </button>
                    <input
                        v-model.number="appendCount"
                        type="number"
                        min="1"
                        max="20"
                        class="w-16 rounded-lg border border-slate-700 bg-slate-950 px-2 py-1 text-center text-xs font-bold text-slate-100"
                    />
                    <button
                        type="button"
                        :disabled="appendingParts || seriesState.episode_count >= 50"
                        class="ml-auto rounded-xl bg-violet-400 px-3.5 py-1.5 text-xs font-bold text-slate-950 hover:bg-violet-300 disabled:opacity-50"
                        @click="handleAppendParts"
                    >
                        {{ appendingParts ? 'Menyusun...' : '+ Tambah Part' }}
                    </button>
                </div>
            </div>
        </div>

        <!-- Shared Character DNA -->
        <div class="mb-6 rounded-2xl border border-slate-800 bg-slate-900/70 p-4">
            <div class="flex items-center justify-between gap-2">
                <div>
                    <h2 class="text-xs font-bold tracking-wider text-amber-300 uppercase">🔒 Kunci Karakter DNA Seri (Konsisten Part 1 – {{ seriesState.episode_count }})</h2>
                    <p class="mt-0.5 text-[11px] text-slate-400">
                        Karakter yang dikunci di sini otomatis disuntikkan ke prompt gambar &amp; video setiap Part.
                    </p>
                </div>
                <button
                    type="button"
                    class="text-xs text-slate-400 hover:text-slate-200"
                    @click="showDnaPanel = !showDnaPanel"
                >
                    {{ showDnaPanel ? 'Sembunyikan' : 'Tampilkan' }}
                </button>
            </div>

            <div v-if="showDnaPanel" class="mt-3 space-y-3">
                <div class="grid gap-3 sm:grid-cols-3">
                    <input
                        v-model="dnaForm.name"
                        type="text"
                        placeholder="Nama tokoh / subjek (mis. Detektif Arka)"
                        class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-1.5 text-xs text-slate-100"
                    />
                    <input
                        v-model="dnaForm.age_gender"
                        type="text"
                        placeholder="Usia & gender (mis. Pria 32 tahun)"
                        class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-1.5 text-xs text-slate-100"
                    />
                    <input
                        v-model="dnaForm.face_hair"
                        type="text"
                        placeholder="Wajah & rambut (mis. kulit sawo matang, rambut pendek)"
                        class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-1.5 text-xs text-slate-100"
                    />
                    <input
                        v-model="dnaForm.posture"
                        type="text"
                        placeholder="Postur tubuh (mis. tegap atletis)"
                        class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-1.5 text-xs text-slate-100"
                    />
                    <input
                        v-model="dnaForm.clothing"
                        type="text"
                        placeholder="Pakaian khas (mis. jaket cokelat gelap, jam kulit)"
                        class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-1.5 text-xs text-slate-100"
                    />
                    <input
                        v-model="dnaForm.details"
                        type="text"
                        placeholder="Ciri unik tambahan (mis. bekas luka alis kanan)"
                        class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-1.5 text-xs text-slate-100"
                    />
                </div>
                <div class="flex justify-end">
                    <button
                        type="button"
                        :disabled="savingDna"
                        class="rounded-xl bg-emerald-500 px-4 py-1.5 text-xs font-bold text-slate-950 hover:bg-emerald-400 disabled:opacity-50"
                        @click="handleSaveDna"
                    >
                        {{ savingDna ? 'Menyinkronkan...' : '🔒 Kunci Karakter ke Semua Part' }}
                    </button>
                </div>
            </div>
        </div>

        <!-- Sequential Episodes List -->
        <div class="space-y-4">
            <article
                v-for="(ep, idx) in episodesState"
                :key="ep.project_uuid"
                class="rounded-2xl border border-slate-800 bg-slate-900/75 p-5 transition hover:border-violet-500/40"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="rounded-lg bg-violet-500/20 px-2.5 py-1 text-xs font-black text-violet-300">
                            PART {{ ep.part }} / {{ seriesState.episode_count }}
                        </span>
                        <span
                            v-if="ep.script_job && (ep.script_job.status === 'queued' || ep.script_job.status === 'running')"
                            class="rounded-full bg-amber-400/20 px-2.5 py-0.5 text-[11px] font-semibold text-amber-300"
                        >
                            ⏳ AI sedang menulis naskah...
                        </span>
                        <span
                            v-else-if="ep.script_job?.status === 'failed' && ep.scenes_count === 0"
                            class="rounded-full bg-rose-500/20 px-2.5 py-0.5 text-[11px] font-semibold text-rose-300"
                        >
                            ✗ Gagal: {{ ep.script_job.error_message || 'Error AI' }}
                        </span>
                        <span
                            v-else-if="ep.scenes_count > 0"
                            class="rounded-full bg-emerald-500/20 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-300"
                        >
                            ✓ Naskah Siap ({{ ep.scenes_count }} adegan · {{ ep.progress_pct }}% aset)
                        </span>
                        <span v-else class="rounded-full bg-slate-800 px-2.5 py-0.5 text-[11px] text-slate-400">
                            Outline Siap — Belum Generate Naskah
                        </span>
                    </div>

                    <div class="flex flex-wrap items-center gap-1.5 text-xs">
                        <button
                            type="button"
                            :disabled="buildingPart === ep.part || (ep.script_job?.status === 'running' || ep.script_job?.status === 'queued')"
                            class="rounded-lg border border-amber-400/40 bg-amber-400/15 px-3 py-1.5 font-semibold text-amber-200 hover:bg-amber-400/25 disabled:opacity-50"
                            @click="handleBuildEpisodes([ep.part])"
                        >
                            {{ ep.scenes_count > 0 ? '🔄 Tulis Ulang Naskah' : `✨ Generate Naskah Part ${ep.part}` }}
                        </button>
                        <Link
                            :href="`/projects/${ep.project_uuid}/storyboard`"
                            class="rounded-lg bg-amber-400 px-3 py-1.5 font-bold text-slate-950 hover:bg-amber-300"
                        >
                            🎬 Storyboard
                        </Link>
                        <Link
                            :href="`/projects/${ep.project_uuid}/merger`"
                            class="rounded-lg bg-emerald-500 px-3 py-1.5 font-bold text-slate-950 hover:bg-emerald-400"
                        >
                            🎞 Merger
                        </Link>
                        <button
                            v-if="ep.scenes_count > 0"
                            type="button"
                            class="rounded-lg border border-sky-400/40 bg-sky-400/10 px-3 py-1.5 font-semibold text-sky-200 hover:bg-sky-400/20"
                            @click="sendPartToFlow(ep, openExtensionModal)"
                        >
                            🧩 Flow JSON
                        </button>
                    </div>
                </div>

                <div v-if="editableOutline[idx]" class="mt-3 grid gap-3 md:grid-cols-2">
                    <div>
                        <label class="mb-1 block text-[11px] text-slate-400">Judul Episode</label>
                        <input
                            v-model="editableOutline[idx].title"
                            type="text"
                            class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-1.5 text-xs font-semibold text-slate-100"
                        />
                        <label class="mt-2 mb-1 block text-[11px] text-slate-400">Ringkasan Alur Cerita Part {{ ep.part }}</label>
                        <textarea
                            v-model="editableOutline[idx].summary"
                            rows="3"
                            class="w-full rounded-lg border border-slate-700 bg-slate-950 p-2.5 text-xs text-slate-200"
                        />
                    </div>
                    <div>
                        <label class="mb-1 block text-[11px] text-slate-400">Hook Pembuka (Menarik Perhatian di Detik Awal)</label>
                        <input
                            v-model="editableOutline[idx].hook"
                            type="text"
                            class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-1.5 text-xs italic text-amber-200"
                        />
                        <label class="mt-2 mb-1 block text-[11px] text-slate-400">
                            {{ ep.part >= seriesState.episode_count ? 'Penutup / Kesimpulan Akhir Seri' : `Jembatan / Cliffhanger ke Part ${ep.part + 1}` }}
                        </label>
                        <textarea
                            v-model="editableOutline[idx].cliffhanger"
                            rows="3"
                            class="w-full rounded-lg border border-slate-700 bg-slate-950 p-2.5 text-xs text-violet-200"
                        />
                    </div>
                </div>
            </article>
        </div>
    </AppLayout>
</template>
