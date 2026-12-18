<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppLayout from '@/Layouts/AppLayout.vue';
import { api, extractApiError } from '@/lib/api';
import { downloadFileFromUrl, safeFilename } from '@/lib/download';
import { downloadFlowPacketFile, sendPacketToFlowExtension } from '@/lib/flowExtension';
import { useCatalogStore } from '@/stores/catalog';
import type { BatchItem, SceneItem, ShotItem } from '@/types/studio';

interface StoryboardAngle {
    title: string;
    perspective: string;
    hook: string;
}

interface StoryboardProjectProp {
    uuid: string;
    title: string;
    topic?: string | null;
    language_code?: string;
    duration_minutes: number;
    aspect_ratio: string;
    visual_style_id: number | null;
    voice_id: number | null;
    angles?: StoryboardAngle[] | null;
    render_settings?: {
        secondary_visual_style_id?: number | null;
    } | null;
    voice_style_note: string | null;
    character_dna: Record<string, string> | null;
    seo: {
        titles?: string[];
        description?: string;
        hashtags?: string[];
        thumbnail_prompt?: string;
    } | null;
    niche: { name: string } | null;
    series_part_number?: number | null;
    series?: { uuid: string; title: string } | null;
}

const props = defineProps<{
    project: StoryboardProjectProp;
    scenes: SceneItem[];
    active_batch: BatchItem | null;
}>();

const { t } = useI18n();
const catalogStore = useCatalogStore();

const scenes = ref<SceneItem[]>(props.scenes);
const flowNotice = ref<string | null>(null);
const uploadingFlowBatch = ref(false);
const collapsedIds = ref<number[]>([]);
const selectedVoiceIds = ref<number[]>(props.scenes.filter((s) => s.voice_status !== 'ready').map((s) => s.id));
const selectedShotIds = ref<number[]>(
    props.scenes.flatMap((s) => s.shots.filter((sh) => sh.image_status !== 'ready').map((sh) => sh.id)),
);
const gapSeconds = ref<number>(10);
const batchAspect = ref<string>(props.project.aspect_ratio || '16:9');
const batch = ref<BatchItem | null>(props.active_batch);
const errorMessage = ref<string | null>(null);
const copiedKey = ref<string | null>(null);
const downloadingVoiceSceneId = ref<number | null>(null);

const draftTopic = ref<string>(props.project.topic || props.project.title || '');
const draftDuration = ref<number>(props.project.duration_minutes || 5);
const draftAngles = ref<StoryboardAngle[]>(Array.isArray(props.project.angles) ? props.project.angles : []);
const busyDraftAngles = ref(false);
const busyDraftScriptIdx = ref<number | null>(null);

async function pollDraftJob(uuid: string): Promise<Record<string, unknown> | null> {
    for (let i = 0; i < 90; i++) {
        const job = await api.getJob(uuid);
        if (job.status === 'succeeded') {
            return job.result;
        }
        if (job.status === 'failed') {
            throw new Error(job.error_message || 'Proses AI gagal.');
        }
        await new Promise((r) => setTimeout(r, 1500));
    }
    throw new Error('Waktu tunggu job AI melebihi batas.');
}

async function handleStoryboardGenerateAngles(): Promise<void> {
    if (!draftTopic.value.trim() || busyDraftAngles.value) {
        return;
    }
    busyDraftAngles.value = true;
    errorMessage.value = null;
    flowNotice.value = 'Menyusun 3 pilihan sudut pandang cerita...';
    try {
        const { job } = await api.generateAngles(
            props.project.uuid,
            draftTopic.value.trim(),
            props.project.language_code || 'id',
        );
        const result = await pollDraftJob(job.uuid);
        draftAngles.value = Array.isArray(result?.angles) ? (result.angles as StoryboardAngle[]) : [];
        flowNotice.value = '3 pilihan sudut pandang berhasil disusun! Pilih salah satu di bawah untuk membuat adegan.';
    } catch (err) {
        flowNotice.value = null;
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        busyDraftAngles.value = false;
    }
}

async function handleStoryboardGenerateScript(angleIdx: number): Promise<void> {
    if (busyDraftScriptIdx.value !== null) {
        return;
    }
    busyDraftScriptIdx.value = angleIdx;
    errorMessage.value = null;
    flowNotice.value = 'Sedang menulis naskah lengkap & membagi menjadi beberapa adegan + 4 shot...';
    try {
        const { job } = await api.generateScript(props.project.uuid, angleIdx, draftDuration.value);
        await pollDraftJob(job.uuid);
        flowNotice.value = 'Naskah & adegan berhasil dibuat! Memuat storyboard...';
        router.reload();
    } catch (err) {
        flowNotice.value = null;
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        busyDraftScriptIdx.value = null;
    }
}

async function handleDownloadSceneVo(scene: SceneItem): Promise<void> {
    if (!scene.voice_url || downloadingVoiceSceneId.value !== null) {
        return;
    }
    downloadingVoiceSceneId.value = scene.id;
    errorMessage.value = null;
    try {
        const label = safeFilename(`${props.project.title}_Adegan_${scene.position}_${scene.title}`, `adegan_${scene.position}_vo`);
        await downloadFileFromUrl(scene.voice_url, `${label}.wav`);
    } catch (err) {
        errorMessage.value = err instanceof Error ? err.message : t('voice_studio.download_error');
    } finally {
        downloadingVoiceSceneId.value = null;
    }
}

// Character DNA state
const dnaOpen = ref(false);
const dna = ref({
    name: props.project.character_dna?.name ?? '',
    age_gender: props.project.character_dna?.age_gender ?? '',
    face_hair: props.project.character_dna?.face_hair ?? '',
    posture: props.project.character_dna?.posture ?? '',
    clothing: props.project.character_dna?.clothing ?? '',
    details: props.project.character_dna?.details ?? '',
});
const dnaFile = ref<File | null>(null);
const savingDna = ref(false);

const selectedStyleId = ref<number | null>(props.project.visual_style_id);
const selectedSecondaryStyleId = ref<number | null>(props.project.render_settings?.secondary_visual_style_id ?? null);
const selectedVoiceId = ref<number | null>(props.project.voice_id);

// Image-to-Video modal state
const videoModalShot = ref<ShotItem | null>(null);
const videoPromptDraft = ref('');
const videoModelSlug = ref('bytedance-v1-pro-fast');
const videoAspect = ref<'16:9' | '9:16'>('16:9');
const videoModels = computed(() => (catalogStore.catalog?.ai_models ?? []).filter((m) => m.kind === 'video'));
const selectedVideoModel = computed(() => videoModels.value.find((m) => m.slug === videoModelSlug.value) ?? videoModels.value[0]);

const externalVideoTools = [
    { name: 'Kling AI', url: 'https://klingai.com/' },
    { name: 'Luma Dream Machine', url: 'https://lumalabs.ai/dream-machine' },
    { name: 'Runway Gen', url: 'https://app.runwayml.com/' },
    { name: 'Hailuo AI', url: 'https://hailuoai.video/' },
];

function openVideoModal(shot: ShotItem): void {
    videoModalShot.value = shot;
    videoPromptDraft.value = shot.video_prompt || shot.image_prompt;
    videoAspect.value = batchAspect.value === '9:16' ? '9:16' : '16:9';
}

async function handleGenerateVideo(): Promise<void> {
    if (!videoModalShot.value) {
        return;
    }
    errorMessage.value = null;
    try {
        await api.generateShotVideo(videoModalShot.value.id, {
            model_slug: videoModelSlug.value,
            video_prompt: videoPromptDraft.value,
            aspect: videoAspect.value,
            duration: 5,
        });
        videoModalShot.value = null;
        router.reload({ only: ['scenes'] });
    } catch (err) {
        errorMessage.value = extractApiError(err).message;
    }
}

async function openExternalTool(url: string, prompt: string): Promise<void> {
    await copyText('ext-video', prompt);
    window.open(url, '_blank', 'noopener,noreferrer');
}

const visualStyles = computed(() => catalogStore.catalog?.visual_styles ?? []);
const javaneseVoices = computed(() => (catalogStore.catalog?.voices ?? []).filter((v) => v.category === 'Bahasa Jawa (Dewasa & Anak)'));
const kidsVoices = computed(() => (catalogStore.catalog?.voices ?? []).filter((v) => v.category === 'Cerita Anak'));
const femaleVoices = computed(() =>
    (catalogStore.catalog?.voices ?? []).filter(
        (v) => v.gender === 'female' && v.category !== 'Cerita Anak' && v.category !== 'Bahasa Jawa (Dewasa & Anak)',
    ),
);
const maleVoices = computed(() =>
    (catalogStore.catalog?.voices ?? []).filter(
        (v) => v.gender === 'male' && v.category !== 'Cerita Anak' && v.category !== 'Bahasa Jawa (Dewasa & Anak)',
    ),
);

let eventSource: EventSource | null = null;

function subscribeBatchStream(batchUuid: string): void {
    eventSource?.close();
    eventSource = new EventSource(`/api/batches/${batchUuid}/stream`);
    eventSource.addEventListener('progress', (ev: MessageEvent) => {
        const data = JSON.parse(ev.data) as BatchItem;
        batch.value = data;
        if (data.status === 'done' || data.status === 'cancelled') {
            eventSource?.close();
            router.reload({ only: ['scenes', 'active_batch'] });
        }
    });
}

async function copyText(key: string, text: string): Promise<void> {
    await navigator.clipboard.writeText(text);
    copiedKey.value = key;
    setTimeout(() => {
        if (copiedKey.value === key) {
            copiedKey.value = null;
        }
    }, 1500);
}

async function handleSaveDna(): Promise<void> {
    savingDna.value = true;
    errorMessage.value = null;
    try {
        const form = new FormData();
        Object.entries(dna.value).forEach(([k, v]) => form.append(k, v));
        if (dnaFile.value) {
            form.append('ref_image', dnaFile.value);
        }
        await api.saveCharacterDna(props.project.uuid, form);
        router.reload({ only: ['scenes', 'project'] });
    } catch (err) {
        errorMessage.value = extractApiError(err).message;
    } finally {
        savingDna.value = false;
    }
}

async function updateProjectSettings(): Promise<void> {
    await api.updateProject(props.project.uuid, {
        visual_style_id: selectedStyleId.value,
        voice_id: selectedVoiceId.value,
        aspect_ratio: batchAspect.value,
        render_settings: {
            ...(props.project.render_settings ?? {}),
            secondary_visual_style_id: selectedSecondaryStyleId.value,
        },
    });
}

function selectAllBatch(): void {
    selectedVoiceIds.value = scenes.value.map((s) => s.id);
    selectedShotIds.value = scenes.value.flatMap((s) => s.shots.map((sh) => sh.id));
}

function clearAllBatch(): void {
    selectedVoiceIds.value = [];
    selectedShotIds.value = [];
}

function selectPendingBatch(): void {
    selectedVoiceIds.value = scenes.value.filter((s) => s.voice_status !== 'ready').map((s) => s.id);
    selectedShotIds.value = scenes.value.flatMap((s) =>
        s.shots.filter((sh) => sh.image_status !== 'ready').map((sh) => sh.id),
    );
}

async function handleStartBatch(): Promise<void> {
    errorMessage.value = null;
    try {
        const res = await api.startBatch(props.project.uuid, {
            scene_voice_ids: selectedVoiceIds.value,
            shot_image_ids: selectedShotIds.value,
            gap_seconds: gapSeconds.value,
            aspect: batchAspect.value,
            route: 'cloudflare',
        });
        batch.value = res.batch as BatchItem;
        subscribeBatchStream(res.batch.uuid);
    } catch (err) {
        errorMessage.value = extractApiError(err).message;
    }
}

async function handleCancelBatch(): Promise<void> {
    if (!batch.value) {
        return;
    }
    await api.cancelBatch(batch.value.uuid);
    eventSource?.close();
    router.reload({ only: ['scenes', 'active_batch'] });
}

async function handleRetryFailed(): Promise<void> {
    if (!batch.value) {
        return;
    }
    const res = await api.retryFailedBatch(batch.value.uuid);
    batch.value = res.batch as BatchItem;
    subscribeBatchStream(res.batch.uuid);
}

async function saveScene(scene: SceneItem): Promise<void> {
    await api.updateScene(scene.id, {
        title: scene.title,
        narration: scene.narration,
        emotion_note: scene.emotion_note,
    });
}

async function generateSingleVoice(scene: SceneItem): Promise<void> {
    errorMessage.value = null;
    try {
        await api.generateSceneVoice(scene.id);
        router.reload({ only: ['scenes'] });
    } catch (err) {
        errorMessage.value = extractApiError(err).message;
    }
}

async function saveShot(shot: ShotItem): Promise<void> {
    await api.updateShot(shot.id, {
        title: shot.title,
        image_prompt: shot.image_prompt,
    });
}

async function generateSingleImage(shot: ShotItem, route: 'cloudflare' | 'pro'): Promise<void> {
    errorMessage.value = null;
    try {
        await api.generateShotImage(shot.id, route, batchAspect.value);
        router.reload({ only: ['scenes'] });
    } catch (err) {
        errorMessage.value = extractApiError(err).message;
    }
}

async function handleShotUpload(shot: ShotItem, event: Event): Promise<void> {
    const file = (event.target as HTMLInputElement).files?.[0];
    if (!file) {
        return;
    }
    try {
        await api.uploadShotMedia(shot.id, file);
        router.reload({ only: ['scenes'] });
    } catch (err) {
        errorMessage.value = extractApiError(err).message;
    }
}

function toggleFoldAll(fold: boolean): void {
    collapsedIds.value = fold ? scenes.value.map((s) => s.id) : [];
}

async function sendStoryboardToFlow(openExtensionModal: () => void): Promise<void> {
    errorMessage.value = null;
    flowNotice.value = null;
    try {
        const packet = await api.getVideoFlowPacket(props.project.uuid);
        const sent = sendPacketToFlowExtension(packet);
        if (sent) {
            flowNotice.value = 'Paket JSON Storyboard berhasil dikirim ke Chrome Extension Sinema Flow Companion!';
        } else {
            openExtensionModal();
            flowNotice.value = 'Extension belum terpasang di Chrome — silakan Download & Pasang dari panduan (atau klik Unduh Paket JSON).';
        }
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    }
}

async function downloadStoryboardJson(): Promise<void> {
    errorMessage.value = null;
    try {
        const packet = await api.getVideoFlowPacket(props.project.uuid);
        downloadFlowPacketFile(packet, props.project.title || 'video_ai_flow');
        flowNotice.value = 'File JSON antrian Shot untuk Google Flow berhasil diunduh!';
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    }
}

async function handleBatchUploadFlowVideos(event: Event): Promise<void> {
    const input = event.target as HTMLInputElement;
    const files = Array.from(input.files || []).sort((a, b) =>
        a.name.localeCompare(b.name, undefined, { numeric: true, sensitivity: 'base' }),
    );
    const allShots = scenes.value.flatMap((s) => s.shots);
    if (files.length === 0 || allShots.length === 0) return;

    uploadingFlowBatch.value = true;
    errorMessage.value = null;
    flowNotice.value = null;
    try {
        const limit = Math.min(files.length, allShots.length);
        for (let i = 0; i < limit; i++) {
            flowNotice.value = `Mengunggah klip Flow ${i + 1}/${limit} (${files[i].name})...`;
            await api.uploadShotMedia(allShots[i].id, files[i]);
        }
        flowNotice.value = `${limit} klip video hasil Flow terpasang ke Shot #1–#${limit}. Silakan buka Merger!`;
        router.reload({ only: ['scenes'] });
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        uploadingFlowBatch.value = false;
        input.value = '';
    }
}

onMounted(() => {
    catalogStore.ensureLoaded();
    if (batch.value && batch.value.status === 'running') {
        subscribeBatchStream(batch.value.uuid);
    }
});

onBeforeUnmount(() => {
    eventSource?.close();
});
</script>

<template>
    <Head :title="t('video_ai.storyboard_title', { count: scenes.length })" />
    <AppLayout v-slot="{ openExtensionModal }">
        <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
            <div>
                <div class="flex flex-wrap items-center gap-3 text-xs">
                    <Link
                        v-if="project.series"
                        :href="`/series/${project.series.uuid}`"
                        class="rounded-lg border border-violet-500/40 bg-violet-500/15 px-2.5 py-1 font-semibold text-violet-200 hover:bg-violet-500/25"
                    >
                        ← Kembali ke Seri: {{ project.series.title }} (Part {{ project.series_part_number }})
                    </Link>
                    <Link href="/dashboard" class="text-amber-300 hover:underline">
                        {{ t('video_ai.back_ideas') }}
                    </Link>
                </div>
                <h1 class="mt-1 text-xl font-bold text-slate-100">
                    {{ t('video_ai.storyboard_title', { count: scenes.length }) }}
                </h1>
                <div class="mt-1 flex gap-2 text-xs text-slate-400">
                    <span v-if="project.niche" class="rounded-full bg-slate-800 px-2.5 py-0.5">{{ project.niche.name }}</span>
                    <span class="rounded-full bg-slate-800 px-2.5 py-0.5">{{ project.duration_minutes }} mnt</span>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <button
                    type="button"
                    class="rounded-xl bg-amber-400 px-3.5 py-2 text-xs font-bold text-slate-950 hover:bg-amber-300"
                    @click="sendStoryboardToFlow(openExtensionModal)"
                >
                    🧩 Kirim JSON ke Extension Flow
                </button>
                <button
                    type="button"
                    class="rounded-xl border border-slate-700 bg-slate-900 px-3 py-2 text-xs font-semibold text-slate-200 hover:bg-slate-800"
                    @click="downloadStoryboardJson"
                >
                    ⬇ Paket JSON
                </button>
                <label class="cursor-pointer rounded-xl border border-emerald-500/40 bg-emerald-500/10 px-3 py-2 text-xs font-semibold text-emerald-300 hover:bg-emerald-500/20">
                    {{ uploadingFlowBatch ? 'Mengunggah...' : '📤 Upload Batch Video Flow' }}
                    <input type="file" multiple accept="video/mp4,video/webm,image/*" class="hidden" @change="handleBatchUploadFlowVideos" />
                </label>
                <Link
                    :href="`/music?project=${project.uuid}`"
                    class="rounded-xl border border-sky-500/40 bg-sky-500/10 px-3 py-2 text-xs font-semibold text-sky-300 hover:bg-sky-500/20"
                >
                    🎵 Buat Musik Latar AI
                </Link>
                <Link
                    :href="`/projects/${project.uuid}/merger`"
                    class="rounded-xl bg-emerald-500 px-4 py-2 text-xs font-bold text-slate-950 hover:bg-emerald-400"
                >
                    {{ t('video_ai.open_merger') }}
                </Link>
            </div>
        </div>

        <div v-if="flowNotice" class="mb-4 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-xs text-emerald-300">
            {{ flowNotice }}
        </div>
        <div v-if="errorMessage" class="mb-4 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-xs text-rose-300">
            {{ errorMessage }}
        </div>

        <!-- Draft Recovery: 0 Adegan (Lanjutkan Pilih Angle -> Susun Naskah) -->
        <section
            v-if="scenes.length === 0"
            class="mb-5 space-y-4 rounded-2xl border border-amber-500/40 bg-amber-500/5 p-5"
        >
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="text-sm font-bold text-amber-300">📝 Proyek Masih Draft (0 Adegan) — Lanjutkan Buat Naskah</h2>
                    <p class="mt-1 text-xs text-slate-300">
                        <template v-if="draftAngles.length > 0">
                            3 sudut pandang cerita sudah disusun. Pilih durasi video lalu klik salah satu Angle di bawah ini untuk langsung membuat adegan-adegannya.
                        </template>
                        <template v-else>
                            Belum ada sudut pandang (Angle) untuk proyek ini. Buat 3 pilihan Angle dari topik di bawah terlebih dahulu, lalu pilih salah satunya untuk menyusun adegan.
                        </template>
                    </p>
                </div>
                <label class="flex items-center gap-2 text-xs text-slate-200">
                    <span>Durasi Video:</span>
                    <select v-model.number="draftDuration" class="rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100">
                        <option v-for="m in [1, 3, 5, 8, 10, 15, 20, 30]" :key="m" :value="m">{{ m }} Menit</option>
                    </select>
                </label>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <input
                    v-model="draftTopic"
                    type="text"
                    placeholder="Topik / judul cerita..."
                    class="min-w-[260px] flex-1 rounded-xl border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-slate-100"
                />
                <button
                    type="button"
                    :disabled="busyDraftAngles || !draftTopic.trim()"
                    class="rounded-xl border border-amber-400/50 bg-amber-400/15 px-4 py-2 text-xs font-bold text-amber-200 hover:bg-amber-400/25 disabled:opacity-50"
                    @click="handleStoryboardGenerateAngles"
                >
                    {{ busyDraftAngles ? '⏳ Menyusun Angle...' : (draftAngles.length > 0 ? '↻ Susun Ulang 3 Angle' : '🎯 Generate 3 Angle') }}
                </button>
            </div>

            <div v-if="draftAngles.length > 0" class="grid gap-3 md:grid-cols-3">
                <article
                    v-for="(angle, idx) in draftAngles"
                    :key="idx"
                    class="flex flex-col justify-between rounded-xl border border-slate-800 bg-slate-900/90 p-4 text-xs"
                >
                    <div>
                        <span class="text-[10px] font-bold tracking-wider text-amber-400">ANGLE #{{ idx + 1 }}</span>
                        <h3 class="mt-1 text-sm font-bold text-slate-100">{{ angle.title }}</h3>
                        <p class="mt-1.5 leading-relaxed text-slate-300">{{ angle.perspective }}</p>
                        <blockquote class="mt-2 rounded-lg border border-slate-800 bg-slate-950/70 p-2.5 italic text-amber-200">
                            “{{ angle.hook }}”
                        </blockquote>
                    </div>
                    <button
                        type="button"
                        :disabled="busyDraftScriptIdx !== null"
                        class="mt-3 rounded-xl bg-amber-400 px-3.5 py-2 font-bold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                        @click="handleStoryboardGenerateScript(idx)"
                    >
                        {{ busyDraftScriptIdx === idx ? '⏳ Sedang Menyusun Adegan...' : '✨ Pilih Angle & Buat Adegan' }}
                    </button>
                </article>
            </div>
        </section>

        <!-- Character DNA Panel -->
        <section class="mb-4 rounded-2xl border border-slate-800 bg-slate-900/70 p-4">
            <button
                type="button"
                class="flex w-full items-center justify-between text-left text-sm font-bold text-amber-300"
                @click="dnaOpen = !dnaOpen"
            >
                <span>{{ t('video_ai.dna_title') }}</span>
                <span>{{ dnaOpen ? '−' : '+' }}</span>
            </button>

            <div v-if="dnaOpen" class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <input
                    v-model="dna.name"
                    type="text"
                    :placeholder="t('video_ai.dna_name')"
                    class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-slate-100"
                />
                <input
                    v-model="dna.age_gender"
                    type="text"
                    :placeholder="t('video_ai.dna_age_gender')"
                    class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-slate-100"
                />
                <input
                    v-model="dna.face_hair"
                    type="text"
                    :placeholder="t('video_ai.dna_face_hair')"
                    class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-slate-100"
                />
                <input
                    v-model="dna.posture"
                    type="text"
                    :placeholder="t('video_ai.dna_posture')"
                    class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-slate-100"
                />
                <input
                    v-model="dna.clothing"
                    type="text"
                    :placeholder="t('video_ai.dna_clothing')"
                    class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-slate-100"
                />
                <input
                    v-model="dna.details"
                    type="text"
                    :placeholder="t('video_ai.dna_details')"
                    class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-slate-100"
                />
                <div class="sm:col-span-2">
                    <label class="mb-1 block text-[11px] text-slate-400">{{ t('video_ai.dna_ref_image') }}</label>
                    <input
                        type="file"
                        accept="image/jpeg,image/png,image/webp"
                        class="text-xs text-slate-300"
                        @change="dnaFile = ($event.target as HTMLInputElement).files?.[0] ?? null"
                    />
                </div>
                <div class="flex items-end">
                    <button
                        type="button"
                        :disabled="savingDna"
                        class="w-full rounded-xl bg-amber-400 px-4 py-2 text-xs font-bold text-slate-950"
                        @click="handleSaveDna"
                    >
                        {{ t('video_ai.dna_apply') }}
                    </button>
                </div>
            </div>
        </section>

        <!-- Style + Voice + SEO -->
        <section class="mb-4 grid gap-4 lg:grid-cols-2">
            <div class="space-y-3 rounded-2xl border border-slate-800 bg-slate-900/70 p-4">
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-300">{{ t('video_ai.style_title') }}</label>
                    <select
                        v-model="selectedStyleId"
                        class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-slate-100"
                        @change="updateProjectSettings"
                    >
                        <option v-for="st in visualStyles" :key="st.id" :value="st.id">{{ st.name }}</option>
                    </select>
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold text-indigo-300">Kombinasi Gaya ke-2 (Opsional • Hybrid Fusion)</label>
                    <select
                        v-model="selectedSecondaryStyleId"
                        class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-slate-100"
                        @change="updateProjectSettings"
                    >
                        <option :value="null">Tanpa Kombinasi (1 Gaya Utama)</option>
                        <option
                            v-for="st in visualStyles.filter((v) => v.id !== selectedStyleId)"
                            :key="st.id"
                            :value="st.id"
                        >
                            + {{ st.name }}
                        </option>
                    </select>
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-300">{{ t('video_ai.voice_title') }}</label>
                    <select
                        v-model="selectedVoiceId"
                        class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-slate-100"
                        @change="updateProjectSettings"
                    >
                        <optgroup v-if="javaneseVoices.length" label="Bahasa Jawa (Dewasa &amp; Anak)">
                            <option v-for="v in javaneseVoices" :key="v.id" :value="v.id">
                                {{ v.display_name }} • {{ v.persona }}
                            </option>
                        </optgroup>
                        <optgroup :label="t('video_ai.voice_kids')">
                            <option v-for="v in kidsVoices" :key="v.id" :value="v.id">
                                {{ v.display_name }} • {{ v.persona }} ({{ v.category }})
                            </option>
                        </optgroup>
                        <optgroup :label="t('video_ai.voice_female')">
                            <option v-for="v in femaleVoices" :key="v.id" :value="v.id">
                                {{ v.display_name }} • {{ v.persona }} ({{ v.category }})
                            </option>
                        </optgroup>
                        <optgroup :label="t('video_ai.voice_male')">
                            <option v-for="v in maleVoices" :key="v.id" :value="v.id">
                                {{ v.display_name }} • {{ v.persona }} ({{ v.category }})
                            </option>
                        </optgroup>
                    </select>
                </div>
            </div>

            <div v-if="project.seo" class="space-y-2 rounded-2xl border border-slate-800 bg-slate-900/70 p-4 text-xs">
                <h2 class="font-bold text-amber-300">{{ t('video_ai.seo_title') }}</h2>
                <div v-if="project.seo.titles?.length" class="space-y-1">
                    <div
                        v-for="(ttl, idx) in project.seo.titles"
                        :key="idx"
                        class="flex items-center justify-between gap-2 rounded-lg bg-slate-950 px-2.5 py-1.5"
                    >
                        <span class="truncate text-slate-200">{{ ttl }}</span>
                        <button type="button" class="text-amber-300 hover:underline" @click="copyText(`t${idx}`, ttl)">
                            {{ copiedKey === `t${idx}` ? t('video_ai.seo_copied') : t('video_ai.seo_copy') }}
                        </button>
                    </div>
                </div>
                <div v-if="project.seo.description" class="rounded-lg bg-slate-950 p-2.5 text-slate-300">
                    {{ project.seo.description }}
                </div>
                <div v-if="project.seo.hashtags?.length" class="text-amber-200">
                    {{ project.seo.hashtags.join(' ') }}
                </div>
            </div>
        </section>

        <!-- Batch Generate Panel -->
        <section class="mb-5 rounded-2xl border border-slate-800 bg-slate-900/80 p-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 class="text-sm font-bold text-slate-100">{{ t('video_ai.batch_title') }}</h2>
                <div class="flex flex-wrap gap-2 text-xs">
                    <button type="button" class="rounded-lg border border-slate-700 px-2.5 py-1 text-slate-300" @click="selectAllBatch">
                        {{ t('video_ai.batch_select_all') }}
                    </button>
                    <button type="button" class="rounded-lg border border-slate-700 px-2.5 py-1 text-slate-300" @click="clearAllBatch">
                        {{ t('video_ai.batch_clear_all') }}
                    </button>
                    <button type="button" class="rounded-lg border border-slate-700 px-2.5 py-1 text-slate-300" @click="selectPendingBatch">
                        {{ t('video_ai.batch_select_pending') }}
                    </button>
                    <button type="button" class="rounded-lg border border-slate-700 px-2.5 py-1 text-slate-300" @click="toggleFoldAll(true)">
                        {{ t('video_ai.fold_all') }}
                    </button>
                    <button type="button" class="rounded-lg border border-slate-700 px-2.5 py-1 text-slate-300" @click="toggleFoldAll(false)">
                        {{ t('video_ai.unfold_all') }}
                    </button>
                </div>
            </div>

            <div class="mt-3 flex flex-wrap items-center gap-3 text-xs">
                <label class="flex items-center gap-1.5 text-slate-300">
                    <span>{{ t('video_ai.batch_gap') }}</span>
                    <select v-model="gapSeconds" class="rounded-lg border border-slate-700 bg-slate-950 px-2 py-1 text-slate-100">
                        <option v-for="g in [5, 10, 15, 20]" :key="g" :value="g">{{ g }}s</option>
                    </select>
                </label>

                <label class="flex items-center gap-1.5 text-slate-300">
                    <span>{{ t('video_ai.batch_aspect') }}</span>
                    <select v-model="batchAspect" class="rounded-lg border border-slate-700 bg-slate-950 px-2 py-1 text-slate-100">
                        <option value="16:9">16:9</option>
                        <option value="9:16">9:16</option>
                        <option value="1:1">1:1</option>
                        <option value="4:3">4:3</option>
                    </select>
                </label>

                <button
                    type="button"
                    class="rounded-xl bg-amber-400 px-4 py-2 font-bold text-slate-950 hover:bg-amber-300"
                    @click="handleStartBatch"
                >
                    {{
                        t('video_ai.batch_start', {
                            voices: selectedVoiceIds.length,
                            images: selectedShotIds.length,
                            gap: gapSeconds,
                        })
                    }}
                </button>

                <button
                    v-if="batch && batch.status === 'running'"
                    type="button"
                    class="rounded-xl border border-rose-500/40 px-3 py-2 text-rose-300"
                    @click="handleCancelBatch"
                >
                    {{ t('video_ai.batch_stop') }}
                </button>

                <button
                    v-if="batch && batch.failed > 0"
                    type="button"
                    class="rounded-xl border border-amber-400/40 px-3 py-2 text-amber-300"
                    @click="handleRetryFailed"
                >
                    {{ t('video_ai.batch_retry') }}
                </button>

                <span v-if="batch" class="ml-auto font-mono text-emerald-300">
                    {{ t('video_ai.batch_progress', { done: batch.done, total: batch.total, failed: batch.failed }) }}
                </span>
            </div>
        </section>

        <!-- Scenes & 4 Shots -->
        <div class="space-y-4">
            <article
                v-for="scene in scenes"
                :key="scene.id"
                class="rounded-2xl border border-slate-800 bg-slate-900/70 p-4"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex items-center gap-2">
                        <input
                            v-model="selectedVoiceIds"
                            type="checkbox"
                            :value="scene.id"
                            class="accent-amber-400"
                        />
                        <h3 class="text-sm font-bold text-slate-100">
                            #{{ scene.position }} — {{ scene.title }}
                        </h3>
                        <span
                            v-if="scene.voice_status === 'ready'"
                            class="rounded-full bg-emerald-500/15 px-2 py-0.5 text-[10px] font-semibold text-emerald-300"
                        >
                            {{ t('video_ai.scene_vo_ready') }}
                        </span>
                    </div>
                    <button
                        type="button"
                        class="rounded-lg border border-slate-700 px-2.5 py-1 text-xs text-slate-300"
                        @click="
                            collapsedIds = collapsedIds.includes(scene.id)
                                ? collapsedIds.filter((id) => id !== scene.id)
                                : [...collapsedIds, scene.id]
                        "
                    >
                        {{ collapsedIds.includes(scene.id) ? '+' : '−' }}
                    </button>
                </div>

                <div v-if="!collapsedIds.includes(scene.id)" class="mt-3 space-y-4">
                    <div class="grid gap-3 md:grid-cols-12">
                        <textarea
                            v-model="scene.narration"
                            rows="3"
                            class="rounded-xl border border-slate-700 bg-slate-950 p-3 text-xs text-slate-100 md:col-span-8"
                            @blur="saveScene(scene)"
                        />
                        <div class="space-y-2 md:col-span-4">
                            <button
                                type="button"
                                class="w-full rounded-lg border border-amber-400/40 bg-amber-400/15 px-3 py-2 text-xs font-semibold text-amber-300"
                                @click="generateSingleVoice(scene)"
                            >
                                {{ t('video_ai.scene_vo_gen') }}
                            </button>
                            <audio v-if="scene.voice_url" :src="scene.voice_url" preload="metadata" controls class="w-full" />
                            <button
                                v-if="scene.voice_url"
                                type="button"
                                :disabled="downloadingVoiceSceneId === scene.id"
                                class="w-full rounded-lg border border-emerald-500/40 bg-emerald-500/15 px-3 py-1.5 text-xs font-semibold text-emerald-300 hover:bg-emerald-500/25 disabled:opacity-50"
                                @click="handleDownloadSceneVo(scene)"
                            >
                                {{ downloadingVoiceSceneId === scene.id ? t('voice_studio.downloading') : 'Download VO (.wav)' }}
                            </button>
                            <p v-if="scene.last_error" class="text-[11px] text-rose-300">{{ scene.last_error }}</p>
                        </div>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <div
                            v-for="shot in scene.shots"
                            :key="shot.id"
                            class="flex flex-col justify-between rounded-xl border border-slate-800 bg-slate-950/70 p-3 text-xs"
                        >
                            <div>
                                <div class="mb-2 flex items-center justify-between">
                                    <label class="flex items-center gap-1.5 font-semibold text-slate-200">
                                        <input
                                            v-model="selectedShotIds"
                                            type="checkbox"
                                            :value="shot.id"
                                            class="accent-amber-400"
                                        />
                                        <span>Shot {{ shot.position }}</span>
                                    </label>
                                    <span class="text-[10px] text-slate-400">{{ shot.image_status }}</span>
                                </div>

                                <div
                                    v-if="shot.image_url"
                                    class="mb-2 aspect-video overflow-hidden rounded-lg border border-slate-800 bg-slate-900"
                                >
                                    <img :src="shot.image_url" :alt="shot.title" class="h-full w-full object-cover" />
                                </div>

                                <textarea
                                    v-model="shot.image_prompt"
                                    rows="3"
                                    class="w-full rounded-lg border border-slate-800 bg-slate-900 p-2 text-[11px] text-slate-200"
                                    @blur="saveShot(shot)"
                                />
                                <p v-if="shot.last_error" class="mt-1 text-[11px] text-rose-300">{{ shot.last_error }}</p>
                            </div>

                            <div class="mt-2 space-y-1.5">
                                <button
                                    type="button"
                                    class="w-full rounded-lg bg-amber-400/15 py-1.5 text-[11px] font-semibold text-amber-300 hover:bg-amber-400/25"
                                    @click="generateSingleImage(shot, 'cloudflare')"
                                >
                                    {{ t('video_ai.shot_gen_cf') }}
                                </button>
                                <button
                                    type="button"
                                    class="w-full rounded-lg border border-amber-400/30 py-1.5 text-[11px] font-semibold text-amber-200 hover:bg-amber-400/10"
                                    @click="generateSingleImage(shot, 'pro')"
                                >
                                    {{ t('video_ai.shot_gen_pro') }}
                                </button>
                                <button
                                    type="button"
                                    class="w-full rounded-lg border border-emerald-500/30 py-1.5 text-[11px] font-semibold text-emerald-300 hover:bg-emerald-500/10"
                                    @click="openVideoModal(shot)"
                                >
                                    Image-to-Video
                                </button>
                                <label class="block cursor-pointer rounded-lg border border-slate-700 py-1.5 text-center text-[11px] text-slate-300 hover:bg-slate-800">
                                    {{ t('video_ai.shot_upload') }}
                                    <input
                                        type="file"
                                        accept="image/*,video/*"
                                        class="hidden"
                                        @change="handleShotUpload(shot, $event)"
                                    />
                                </label>
                            </div>
                        </div>
                    </div>
                </div>
            </article>
        </div>

        <!-- Modal Image-to-Video -->
        <div
            v-if="videoModalShot"
            class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 p-4 backdrop-blur-sm"
            role="dialog"
            aria-modal="true"
        >
            <div class="w-full max-w-lg rounded-2xl border border-slate-800 bg-slate-900 p-6 text-xs shadow-2xl">
                <div class="flex items-center justify-between border-b border-slate-800 pb-3">
                    <h2 class="text-base font-bold text-amber-400">{{ t('video_modal.title') }}</h2>
                    <button type="button" class="rounded border border-slate-700 px-2.5 py-1 text-slate-300" @click="videoModalShot = null">
                        {{ t('app.close') }}
                    </button>
                </div>

                <div class="mt-4 space-y-3">
                    <div>
                        <label class="mb-1 block text-slate-400">{{ t('video_modal.prompt_label') }}</label>
                        <textarea v-model="videoPromptDraft" rows="3" class="w-full rounded-lg border border-slate-700 bg-slate-950 p-2.5 text-slate-100" />
                    </div>

                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="mb-1 block text-slate-400">{{ t('video_modal.model_label') }}</label>
                            <select v-model="videoModelSlug" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-2 text-slate-100">
                                <option v-for="m in videoModels" :key="m.slug" :value="m.slug">
                                    {{ m.label }} ({{ m.credit_cost }} cr)
                                </option>
                            </select>
                        </div>
                        <div>
                            <label class="mb-1 block text-slate-400">Rasio</label>
                            <select v-model="videoAspect" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-2 text-slate-100">
                                <option value="16:9">16:9</option>
                                <option value="9:16">9:16</option>
                            </select>
                        </div>
                    </div>

                    <button
                        type="button"
                        class="w-full rounded-xl bg-amber-400 py-2.5 font-bold text-slate-950 hover:bg-amber-300"
                        @click="handleGenerateVideo"
                    >
                        {{ t('video_modal.submit', { cost: selectedVideoModel?.credit_cost ?? 16 }) }}
                    </button>

                    <div class="border-t border-slate-800 pt-3">
                        <p class="mb-2 font-semibold text-slate-300">{{ t('video_modal.external_title') }}</p>
                        <div class="grid grid-cols-2 gap-2">
                            <button
                                v-for="tool in externalVideoTools"
                                :key="tool.name"
                                type="button"
                                class="rounded-lg border border-slate-700 px-3 py-1.5 text-slate-200 hover:bg-slate-800"
                                @click="openExternalTool(tool.url, videoPromptDraft)"
                            >
                                {{ tool.name }} ↗
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
