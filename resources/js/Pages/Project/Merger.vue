<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import AppLayout from '@/Layouts/AppLayout.vue';
import { api, extractApiError } from '@/lib/api';
import { downloadFileFromUrl, safeFilename } from '@/lib/download';
import { sendPacketToFlowExtension } from '@/lib/flowExtension';
import { DEFAULT_SUBTITLE_STYLE, splitIntoSubtitleChunks } from '@/render/subtitles';
import { buildTimeline, type MergerSceneInput } from '@/render/timeline';
import {
    drawTimelineFrame,
    type LoadedMediaMap,
    type MergerRenderSettings,
} from '@/render/timelineCompositor';
import { useAuthStore } from '@/stores/auth';
import { useCatalogStore } from '@/stores/catalog';

interface MergerProjectProp {
    uuid: string;
    title: string;
    aspect_ratio: string;
    niche: { slug: string; name: string } | null;
}

const props = defineProps<{
    project: MergerProjectProp;
    scenes: MergerSceneInput[];
    free_renders_left: number;
    has_guarantee: boolean;
    custom_bgm_url: string | null;
    watermark_logo_url: string | null;
}>();

const { t } = useI18n();
const authStore = useAuthStore();
const catalogStore = useCatalogStore();

const scenes = ref<MergerSceneInput[]>(props.scenes);
const flowNotice = ref<string | null>(null);
const uploadingFlowBatch = ref(false);
const freeLeft = ref(props.free_renders_left);
const hasGuarantee = ref(props.has_guarantee);
const bgmUrl = ref<string | null>(props.custom_bgm_url);
const bgmVolume = ref<number>(0.35);
const logoUrl = ref<string | null>(props.watermark_logo_url);

const selectedSubtitleSlug = ref('minimal-putih');
const subtitlePlainNoBox = ref(true);
const subtitleTextColor = ref('#FFFFFF');
const subtitleHighlightColor = ref('#FACC15');
const globalCameraEffect = ref('zoom_in');
const hidePlayer = ref(false);
const muted = ref(false);
const rendering = ref(false);
const renderPercent = ref(0);
const errorMessage = ref<string | null>(null);

const settings = reactive<MergerRenderSettings>({
    aspect: props.project.aspect_ratio || '16:9',
    fitMode: 'cover',
    colorFilter: 'natural',
    vignette: false,
    subtitleEnabled: true,
    subtitleStyle: DEFAULT_SUBTITLE_STYLE,
    subtitleSize: 'medium',
    subtitlePosition: 'bottom',
    watermarkType: 'none',
    watermarkText: 'Studio Produksi',
    watermarkPosition: 'top_right',
    watermarkOpacity: 0.75,
});

const subtitleStyles = computed(() => catalogStore.catalog?.subtitle_styles ?? []);
const cameraEffects = computed(() => catalogStore.catalog?.camera_effects ?? []);
const overlayEffects = computed(() => catalogStore.catalog?.overlay_effects ?? []);
const colorFilters = computed(() => catalogStore.catalog?.color_filters ?? []);
const bgmTracks = computed(() => catalogStore.catalog?.bgm_tracks ?? []);

function applyResolvedSubtitleStyle(): void {
    const found = subtitleStyles.value.find((s) => s.slug === selectedSubtitleSlug.value);
    const base = found ? found.canvas : DEFAULT_SUBTITLE_STYLE;
    const plain = subtitlePlainNoBox.value;
    settings.subtitleStyle = {
        ...base,
        fill: subtitleTextColor.value || base.fill,
        highlightWord: subtitleHighlightColor.value || base.highlightWord,
        stroke: plain ? base.stroke || '#0F172A' : base.stroke,
        shadow: plain ? base.shadow || 'rgba(0,0,0,0.92)' : base.shadow,
        box: plain ? null : base.box ?? null,
    };
}

function applyQuickSubtitleColors(fill: string, highlight: string): void {
    subtitleTextColor.value = fill;
    subtitleHighlightColor.value = highlight;
}

watch(selectedSubtitleSlug, () => {
    const found = subtitleStyles.value.find((s) => s.slug === selectedSubtitleSlug.value);
    if (found) {
        subtitleTextColor.value = found.canvas.fill || '#FFFFFF';
        subtitleHighlightColor.value = found.canvas.highlightWord || '#FACC15';
    }
    applyResolvedSubtitleStyle();
});

watch([subtitlePlainNoBox, subtitleTextColor, subtitleHighlightColor], () => {
    applyResolvedSubtitleStyle();
});

const timeline = computed(() => buildTimeline(scenes.value));
const subChunks = computed(() =>
    settings.subtitleEnabled
        ? scenes.value.flatMap((sc) => {
              const firstClip = timeline.value.clips.find((c) => c.sceneId === sc.id);
              const sceneClips = timeline.value.clips.filter((c) => c.sceneId === sc.id);
              const dur = sceneClips.reduce((acc, c) => acc + c.durationMs, 0);
              return firstClip ? splitIntoSubtitleChunks(sc.narration, dur, firstClip.startMs) : [];
          })
        : [],
);

const canvasRef = ref<HTMLCanvasElement | null>(null);
const playheadMs = ref(0);
const isPlaying = ref(false);
let rafId = 0;
let lastTs = 0;

const previewMedia: LoadedMediaMap = {
    images: new Map(),
    videos: new Map(),
    logo: null,
};

const activeClipIndex = computed(() => {
    const idx = timeline.value.clips.findIndex((c) => playheadMs.value >= c.startMs && playheadMs.value < c.endMs);
    return idx >= 0 ? idx : 0;
});

const activeClip = computed(() => timeline.value.clips[activeClipIndex.value] ?? null);
const voReadyCount = computed(() => scenes.value.filter((s) => Boolean(s.voice_url)).length);

const voiceAudioEls = new Map<number, HTMLAudioElement>();
let bgmAudioEl: HTMLAudioElement | null = null;

function preloadPreviewAudio(): void {
    const activeSceneIds = new Set<number>();
    for (const win of timeline.value.voiceWindows) {
        activeSceneIds.add(win.sceneId);
        const existing = voiceAudioEls.get(win.sceneId);
        if (!existing || existing.dataset.srcUrl !== win.url) {
            existing?.pause();
            const audio = new Audio(win.url);
            audio.preload = 'auto';
            audio.dataset.srcUrl = win.url;
            voiceAudioEls.set(win.sceneId, audio);
        }
    }
    for (const [sceneId, el] of voiceAudioEls.entries()) {
        if (!activeSceneIds.has(sceneId)) {
            el.pause();
            voiceAudioEls.delete(sceneId);
        }
    }

    if (bgmUrl.value) {
        if (!bgmAudioEl || bgmAudioEl.dataset.srcUrl !== bgmUrl.value) {
            bgmAudioEl?.pause();
            bgmAudioEl = new Audio(bgmUrl.value);
            bgmAudioEl.loop = true;
            bgmAudioEl.preload = 'auto';
            bgmAudioEl.dataset.srcUrl = bgmUrl.value;
        }
    } else if (bgmAudioEl) {
        bgmAudioEl.pause();
        bgmAudioEl = null;
    }
}

function pauseAllPreviewAudio(): void {
    for (const el of voiceAudioEls.values()) {
        if (!el.paused) {
            el.pause();
        }
    }
    if (bgmAudioEl && !bgmAudioEl.paused) {
        bgmAudioEl.pause();
    }
}

function syncPreviewAudio(forceSeek = false): void {
    if (!isPlaying.value || muted.value) {
        pauseAllPreviewAudio();
        return;
    }

    const activeWin =
        timeline.value.voiceWindows.find(
            (w) => playheadMs.value >= w.startMs && playheadMs.value < w.startMs + w.durationMs,
        ) ?? null;

    for (const [sceneId, el] of voiceAudioEls.entries()) {
        if (!activeWin || activeWin.sceneId !== sceneId) {
            if (!el.paused) {
                el.pause();
            }
            continue;
        }

        const targetSec = Math.max(0, (playheadMs.value - activeWin.startMs) / 1000);
        if (forceSeek || Math.abs(el.currentTime - targetSec) > 0.35) {
            el.currentTime = targetSec;
        }
        el.volume = 1;
        if (el.paused) {
            void el.play().catch(() => {});
        }
    }

    if (bgmAudioEl && bgmUrl.value) {
        bgmAudioEl.volume = Math.max(0, Math.min(1, activeWin ? bgmVolume.value * 0.25 : bgmVolume.value));
        if (bgmAudioEl.paused) {
            void bgmAudioEl.play().catch(() => {});
        }
    }
}

function formatMs(ms: number): string {
    const sec = Math.floor(ms / 1000);
    return `${String(Math.floor(sec / 60)).padStart(2, '0')}:${String(sec % 60).padStart(2, '0')}`;
}

function preloadPreviewImages(): void {
    for (const clip of timeline.value.clips) {
        if (clip.videoUrl && !previewMedia.videos.has(clip.shotId)) {
            const vid = document.createElement('video');
            vid.src = clip.videoUrl;
            vid.crossOrigin = 'anonymous';
            vid.muted = true;
            vid.playsInline = true;
            vid.preload = 'auto';
            vid.addEventListener('loadeddata', () => drawFrame());
            previewMedia.videos.set(clip.shotId, vid);
        }
        if (clip.imageUrl && !previewMedia.images.has(clip.shotId)) {
            const img = new Image();
            img.crossOrigin = 'anonymous';
            img.onload = () => drawFrame();
            img.src = clip.imageUrl;
            previewMedia.images.set(clip.shotId, img);
        }
    }
    if (logoUrl.value) {
        const logoImg = new Image();
        logoImg.crossOrigin = 'anonymous';
        logoImg.onload = () => {
            previewMedia.logo = logoImg;
            drawFrame();
        };
        logoImg.src = logoUrl.value;
    }
}

function drawFrame(): void {
    if (hidePlayer.value || !canvasRef.value) {
        return;
    }
    const ctx = canvasRef.value.getContext('2d');
    if (!ctx) {
        return;
    }

    const activeClip = timeline.value.clips.find((c) => playheadMs.value >= c.startMs && playheadMs.value < c.endMs);
    if (activeClip) {
        const vid = previewMedia.videos.get(activeClip.shotId);
        if (vid && vid.readyState >= 2) {
            const dur = Number.isFinite(vid.duration) && vid.duration > 0 ? vid.duration : 5;
            const desired = (Math.max(0, playheadMs.value - activeClip.startMs) / 1000) % dur;
            if (Math.abs(vid.currentTime - desired) > 0.14) {
                vid.currentTime = desired;
            }
        }
    }

    const w = settings.aspect === '9:16' ? 360 : 640;
    const h = settings.aspect === '9:16' ? 640 : settings.aspect === '1:1' ? 640 : 360;
    if (canvasRef.value.width !== w || canvasRef.value.height !== h) {
        canvasRef.value.width = w;
        canvasRef.value.height = h;
    }

    drawTimelineFrame(ctx, playheadMs.value, timeline.value.clips, subChunks.value, previewMedia, settings, w, h);
}

function tick(ts: number): void {
    if (!isPlaying.value) {
        return;
    }
    if (lastTs === 0) {
        lastTs = ts;
    }
    playheadMs.value += ts - lastTs;
    lastTs = ts;
    if (playheadMs.value >= timeline.value.totalDurationMs) {
        playheadMs.value = 0;
        isPlaying.value = false;
        pauseAllPreviewAudio();
    } else {
        syncPreviewAudio(false);
    }
    drawFrame();
    if (isPlaying.value) {
        rafId = requestAnimationFrame(tick);
    }
}

function togglePlay(): void {
    if (isPlaying.value) {
        isPlaying.value = false;
        cancelAnimationFrame(rafId);
        pauseAllPreviewAudio();
        return;
    }
    isPlaying.value = true;
    lastTs = 0;
    preloadPreviewAudio();
    syncPreviewAudio(true);
    rafId = requestAnimationFrame(tick);
}

function jumpClip(delta: number): void {
    const nextIdx = Math.max(0, Math.min(timeline.value.clips.length - 1, activeClipIndex.value + delta));
    const target = timeline.value.clips[nextIdx];
    if (target) {
        playheadMs.value = target.startMs;
        syncPreviewAudio(true);
        drawFrame();
    }
}

async function updateClipEffects(shotId: number, cameraEffect: string, overlayEffect: string): Promise<void> {
    await api.updateShot(shotId, { camera_effect: cameraEffect, overlay_effect: overlayEffect });
    drawFrame();
}

async function handleApplyCameraAll(): Promise<void> {
    const res = await api.applyCameraAll(props.project.uuid, globalCameraEffect.value);
    for (const sc of scenes.value) {
        for (const sh of sc.shots) {
            sh.camera_effect = res.shot_effects?.[String(sh.id)] ?? globalCameraEffect.value;
        }
    }
    drawFrame();
}

const downloadingSceneVoId = ref<number | null>(null);
async function handleDownloadSceneVoice(sc: MergerSceneInput): Promise<void> {
    if (!sc.voice_url || downloadingSceneVoId.value !== null) {
        return;
    }
    downloadingSceneVoId.value = sc.id;
    errorMessage.value = null;
    try {
        const label = safeFilename(`${props.project.title}_Adegan_${sc.position}_${sc.title}`, `adegan_${sc.position}_vo`);
        await downloadFileFromUrl(sc.voice_url, `${label}.wav`);
    } catch (err) {
        errorMessage.value = err instanceof Error ? err.message : t('voice_studio.download_error');
    } finally {
        downloadingSceneVoId.value = null;
    }
}

async function handleBgmUpload(event: Event): Promise<void> {
    const file = (event.target as HTMLInputElement).files?.[0];
    if (!file) {
        return;
    }
    const res = await api.uploadProjectBgm(props.project.uuid, file);
    bgmUrl.value = res.url;
}

async function handleLogoUpload(event: Event): Promise<void> {
    const file = (event.target as HTMLInputElement).files?.[0];
    if (!file) {
        return;
    }
    const res = await api.uploadWatermarkLogo(props.project.uuid, file);
    logoUrl.value = res.url;
    settings.watermarkType = 'logo';
    preloadPreviewImages();
}

function autoMatchBgm(): void {
    const nicheSlug = props.project.niche?.slug;
    const match = bgmTracks.value.find((tr) => nicheSlug && tr.niche_slugs.includes(nicheSlug)) ?? bgmTracks.value[0];
    if (match) {
        bgmUrl.value = `/${match.file_path}`;
    }
}

async function handleShotVisualUpload(shotId: number, event: Event): Promise<void> {
    const file = (event.target as HTMLInputElement).files?.[0];
    if (!file) {
        return;
    }
    await api.uploadShotMedia(shotId, file);
    router.reload({ only: ['scenes'] });
}

async function sendMergerToFlow(openExtensionModal: () => void): Promise<void> {
    errorMessage.value = null;
    flowNotice.value = null;
    try {
        const packet = await api.getVideoFlowPacket(props.project.uuid);
        const sent = sendPacketToFlowExtension(packet);
        if (sent) {
            flowNotice.value = 'Antrian Shot berhasil dikirim ke Extension Sinema Flow Companion!';
        } else {
            openExtensionModal();
            flowNotice.value = 'Extension belum terdeteksi — silakan install dari jendela panduan.';
        }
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
        flowNotice.value = `${limit} klip video hasil Flow berhasil dipasang ke timeline!`;
        router.reload({ only: ['scenes'] });
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        uploadingFlowBatch.value = false;
        input.value = '';
    }
}

async function handleSceneVoiceUpload(sceneId: number, event: Event): Promise<void> {
    const file = (event.target as HTMLInputElement).files?.[0];
    if (!file) {
        return;
    }
    const url = URL.createObjectURL(file);
    const audio = new Audio(url);
    const dur = await new Promise<number>((resolve) => {
        audio.addEventListener('loadedmetadata', () => resolve(Math.round((audio.duration || 4) * 1000)));
        audio.addEventListener('error', () => resolve(4000));
    });
    URL.revokeObjectURL(url);

    await api.uploadSceneVoice(sceneId, file, dur);
    router.reload({ only: ['scenes'] });
}

async function handleBuyGuarantee(): Promise<void> {
    errorMessage.value = null;
    try {
        const res = await api.purchaseRenderGuarantee(props.project.uuid);
        hasGuarantee.value = res.has_guarantee;
        authStore.updateBalance(res.credit_balance);
    } catch (err) {
        errorMessage.value = extractApiError(err).message;
    }
}

async function handleRender(): Promise<void> {
    rendering.value = true;
    renderPercent.value = 0;
    errorMessage.value = null;
    try {
        const authRes = await api.authorizeRender(props.project.uuid);
        if (!authRes.allowed || !authRes.authorize_token) {
            throw new Error('Saldo kredit tidak mencukupi untuk render tambahan.');
        }

        const { renderTimelineToMp4 } = await import('@/render/engine');
        const blob = await renderTimelineToMp4({
            scenes: scenes.value,
            settings: { ...settings },
            bgmUrl: muted.value ? null : bgmUrl.value,
            bgmVolume: bgmVolume.value,
            logoUrl: logoUrl.value,
            onProgress: (p) => {
                renderPercent.value = p.percent;
            },
        });

        const comp = await api.completeRender({
            authorize_token: authRes.authorize_token,
            output_aspect: settings.aspect,
            duration_ms: timeline.value.totalDurationMs,
        });
        freeLeft.value = comp.free_left;
        authStore.updateBalance(comp.credit_balance);

        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = `${props.project.title.replace(/[^a-z0-9-_]/gi, '_')}.mp4`;
        a.click();
        URL.revokeObjectURL(url);
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        rendering.value = false;
    }
}

watch(
    () => settings,
    () => drawFrame(),
    { deep: true },
);

watch([muted, bgmVolume, bgmUrl], () => {
    preloadPreviewAudio();
    syncPreviewAudio(false);
});

watch(
    () => props.scenes,
    (next) => {
        scenes.value = next;
        preloadPreviewImages();
        preloadPreviewAudio();
        drawFrame();
    },
);

onMounted(async () => {
    await catalogStore.ensureLoaded();
    applyResolvedSubtitleStyle();
    preloadPreviewImages();
    preloadPreviewAudio();
    drawFrame();
});

onBeforeUnmount(() => {
    cancelAnimationFrame(rafId);
    pauseAllPreviewAudio();
});
</script>

<template>
    <Head :title="t('merger.title')" />
    <AppLayout v-slot="{ openExtensionModal }">
        <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
            <div>
                <Link :href="`/projects/${project.uuid}/storyboard`" class="text-xs text-amber-300 hover:underline">
                    {{ t('merger.back_storyboard') }}
                </Link>
                <h1 class="mt-1 text-xl font-bold text-slate-100">{{ t('merger.title') }}</h1>
            </div>
            <div class="flex flex-wrap items-center gap-2 text-xs">
                <button
                    type="button"
                    class="rounded-xl bg-amber-400 px-3 py-1.5 font-bold text-slate-950 hover:bg-amber-300"
                    @click="sendMergerToFlow(openExtensionModal)"
                >
                    🧩 Kirim ke Flow
                </button>
                <label class="cursor-pointer rounded-xl border border-emerald-500/40 bg-emerald-500/10 px-3 py-1.5 font-semibold text-emerald-300 hover:bg-emerald-500/20">
                    {{ uploadingFlowBatch ? 'Mengunggah...' : '📤 Batch Video Flow' }}
                    <input type="file" multiple accept="video/mp4,video/webm,image/*" class="hidden" @change="handleBatchUploadFlowVideos" />
                </label>
                <span class="rounded-full bg-slate-900 px-3 py-1 text-slate-300">
                    {{ t('motion.free_quota_left', { count: freeLeft }) }}
                </span>
                <button
                    v-if="!hasGuarantee"
                    type="button"
                    class="rounded-xl border border-amber-400/40 bg-amber-400/15 px-3 py-1.5 font-semibold text-amber-300"
                    @click="handleBuyGuarantee"
                >
                    {{ t('merger.buy_guarantee') }}
                </button>
                <span v-else class="rounded-full bg-emerald-500/20 px-3 py-1 font-semibold text-emerald-300">
                    {{ t('merger.guarantee_active') }}
                </span>
            </div>
        </div>

        <div v-if="flowNotice" class="mb-4 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-xs text-emerald-300">
            {{ flowNotice }}
        </div>
        <div v-if="errorMessage" class="mb-4 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-xs text-rose-300">
            {{ errorMessage }}
        </div>

        <div class="grid gap-6 lg:grid-cols-12">
            <!-- Pengaturan Merger -->
            <section class="space-y-4 rounded-2xl border border-slate-800 bg-slate-900/70 p-5 text-xs lg:col-span-5">
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="mb-1 block text-slate-400">{{ t('merger.output_aspect') }}</label>
                        <select v-model="settings.aspect" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-2 text-slate-100">
                            <option value="16:9">16:9 (1280×720)</option>
                            <option value="9:16">9:16 (720×1280)</option>
                            <option value="1:1">1:1 (1080×1080)</option>
                            <option value="4:5">4:5 (864×1080)</option>
                            <option value="4:3">4:3 (960×720)</option>
                        </select>
                    </div>
                    <div>
                        <label class="mb-1 block text-slate-400">{{ t('merger.fit_mode') }}</label>
                        <select v-model="settings.fitMode" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-2 text-slate-100">
                            <option value="cover">{{ t('merger.fit_cover') }}</option>
                            <option value="fit_blur">{{ t('merger.fit_blur') }}</option>
                        </select>
                    </div>
                </div>

                <div class="space-y-2.5 rounded-xl border border-slate-800 bg-slate-950/50 p-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <label class="flex items-center gap-2 font-semibold text-slate-200">
                            <input v-model="settings.subtitleEnabled" type="checkbox" class="accent-amber-400" />
                            <span>{{ t('merger.subtitle_on') }}</span>
                        </label>
                        <label class="flex items-center gap-1.5 text-slate-300">
                            <input v-model="subtitlePlainNoBox" type="checkbox" class="accent-amber-400" />
                            <span>Polos tanpa kotak</span>
                        </label>
                    </div>
                    <div class="grid grid-cols-3 gap-2">
                        <select v-model="selectedSubtitleSlug" class="col-span-3 rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-slate-100">
                            <option v-for="st in subtitleStyles" :key="st.slug" :value="st.slug">{{ st.name }}</option>
                        </select>
                        <select v-model="settings.subtitleSize" class="rounded-lg border border-slate-700 bg-slate-900 px-2 py-1.5 text-slate-100">
                            <option value="small">Kecil</option>
                            <option value="medium">Sedang</option>
                            <option value="large">Besar</option>
                        </select>
                        <select v-model="settings.subtitlePosition" class="col-span-2 rounded-lg border border-slate-700 bg-slate-900 px-2 py-1.5 text-slate-100">
                            <option value="bottom">Bawah</option>
                            <option value="center">Tengah</option>
                            <option value="top">Atas</option>
                        </select>
                    </div>
                    <div v-if="settings.subtitleEnabled" class="flex flex-wrap items-center justify-between gap-2 border-t border-slate-800/80 pt-2">
                        <div class="flex items-center gap-3">
                            <label class="flex items-center gap-1.5 text-slate-300">
                                <span>Warna Teks</span>
                                <input v-model="subtitleTextColor" type="color" class="h-6 w-8 cursor-pointer rounded border border-slate-700 bg-transparent" />
                            </label>
                            <label class="flex items-center gap-1.5 text-slate-300">
                                <span>Sorotan</span>
                                <input v-model="subtitleHighlightColor" type="color" class="h-6 w-8 cursor-pointer rounded border border-slate-700 bg-transparent" />
                            </label>
                        </div>
                        <div class="flex items-center gap-1">
                            <button
                                v-for="preset in [
                                    { label: 'Putih', fill: '#FFFFFF', hl: '#FACC15' },
                                    { label: 'Kuning', fill: '#FDE047', hl: '#FFFFFF' },
                                    { label: 'Cyan', fill: '#67E8F9', hl: '#FACC15' },
                                    { label: 'Hijau', fill: '#86EFAC', hl: '#FFFFFF' },
                                ]"
                                :key="preset.label"
                                type="button"
                                class="rounded border border-slate-700 bg-slate-900 px-1.5 py-0.5 text-[11px] text-slate-200 hover:border-amber-400"
                                @click="applyQuickSubtitleColors(preset.fill, preset.hl)"
                            >
                                {{ preset.label }}
                            </button>
                        </div>
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="mb-1 block text-slate-400">{{ t('merger.color_filter') }}</label>
                        <select v-model="settings.colorFilter" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-2 text-slate-100">
                            <option v-for="f in colorFilters" :key="f.slug" :value="f.slug">{{ f.name }}</option>
                        </select>
                    </div>
                    <label class="flex items-center gap-2 self-end rounded-lg border border-slate-800 px-3 py-2 text-slate-200">
                        <input v-model="settings.vignette" type="checkbox" class="accent-amber-400" />
                        <span>{{ t('merger.vignette') }}</span>
                    </label>
                </div>

                <div class="space-y-2 rounded-xl border border-slate-800 bg-slate-950/50 p-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="font-semibold text-slate-200">{{ t('merger.bgm_title') }}</span>
                        <div class="flex items-center gap-2">
                            <Link :href="`/music?project=${project.uuid}`" class="text-sky-300 hover:underline">
                                🎵 Buat BGM AI (MuGen)
                            </Link>
                            <button type="button" class="text-amber-300 hover:underline" @click="autoMatchBgm">
                                {{ t('merger.bgm_auto') }}
                            </button>
                        </div>
                    </div>
                    <div class="flex items-center gap-2">
                        <label class="cursor-pointer rounded-lg border border-slate-700 px-3 py-1.5 text-slate-300 hover:bg-slate-800">
                            {{ t('merger.bgm_upload') }}
                            <input type="file" accept="audio/mpeg,audio/wav" class="hidden" @change="handleBgmUpload" />
                        </label>
                        <input v-model.number="bgmVolume" type="range" min="0" max="1" step="0.05" class="flex-1 accent-amber-400" />
                        <span class="w-10 text-right font-mono">{{ Math.round(bgmVolume * 100) }}%</span>
                    </div>
                </div>

                <div class="space-y-2 rounded-xl border border-slate-800 bg-slate-950/50 p-3">
                    <span class="block font-semibold text-slate-200">{{ t('merger.watermark_title') }}</span>
                    <div class="flex gap-2">
                        <select v-model="settings.watermarkType" class="rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-slate-100">
                            <option value="none">{{ t('merger.watermark_none') }}</option>
                            <option value="text">{{ t('merger.watermark_text') }}</option>
                            <option value="logo">{{ t('merger.watermark_logo') }}</option>
                        </select>
                        <input
                            v-if="settings.watermarkType === 'text'"
                            v-model="settings.watermarkText"
                            type="text"
                            class="flex-1 rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-slate-100"
                        />
                        <label
                            v-if="settings.watermarkType === 'logo'"
                            class="cursor-pointer rounded-lg border border-slate-700 px-3 py-1.5 text-slate-300"
                        >
                            Upload PNG
                            <input type="file" accept="image/png,image/webp" class="hidden" @change="handleLogoUpload" />
                        </label>
                    </div>
                </div>
            </section>

            <!-- Pratinjau & Render -->
            <section class="space-y-4 rounded-2xl border border-slate-800 bg-slate-900/70 p-5 lg:col-span-7">
                <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
                    <div class="flex flex-wrap items-center gap-2">
                        <span v-if="activeClip" class="font-semibold text-amber-300">
                            {{ t('merger.clip_label', { scene: activeClip.scenePosition, clip: activeClipIndex + 1, total: timeline.clips.length }) }}
                        </span>
                        <span
                            class="rounded-full px-2 py-0.5 text-[10px] font-semibold"
                            :class="
                                voReadyCount > 0
                                    ? 'bg-emerald-500/15 text-emerald-300'
                                    : 'bg-slate-800 text-slate-400'
                            "
                        >
                            {{ t('merger.vo_ready_badge', { ready: voReadyCount, total: scenes.length }) }}
                        </span>
                    </div>
                    <div class="flex items-center gap-3">
                        <span class="font-mono text-slate-400">
                            {{ formatMs(playheadMs) }} / {{ formatMs(timeline.totalDurationMs) }}
                        </span>
                        <button
                            type="button"
                            class="rounded-lg border border-slate-700 px-2.5 py-1 text-slate-300"
                            @click="hidePlayer = !hidePlayer"
                        >
                            {{ hidePlayer ? t('merger.show_player') : t('merger.hide_player') }}
                        </button>
                    </div>
                </div>

                <div v-if="!hidePlayer" class="flex justify-center rounded-xl border border-slate-800 bg-slate-950 p-3">
                    <canvas ref="canvasRef" class="max-h-[360px] max-w-full rounded-lg border border-slate-800" />
                </div>

                <input
                    type="range"
                    min="0"
                    :max="Math.max(1000, timeline.totalDurationMs)"
                    :value="playheadMs"
                    class="w-full accent-amber-400"
                    @input="
                        playheadMs = Number(($event.target as HTMLInputElement).value);
                        syncPreviewAudio(true);
                        drawFrame();
                    "
                />

                <div class="flex flex-wrap items-center gap-2 text-xs">
                    <button type="button" class="rounded-lg border border-slate-700 px-3 py-1.5 text-slate-200" @click="togglePlay">
                        {{ isPlaying ? t('motion.pause') : t('motion.play') }}
                    </button>
                    <button type="button" class="rounded-lg border border-slate-700 px-3 py-1.5 text-slate-200" @click="jumpClip(-1)">
                        {{ t('merger.prev') }}
                    </button>
                    <button type="button" class="rounded-lg border border-slate-700 px-3 py-1.5 text-slate-200" @click="jumpClip(1)">
                        {{ t('merger.next') }}
                    </button>
                    <button type="button" class="rounded-lg border border-slate-700 px-3 py-1.5 text-slate-200" @click="muted = !muted">
                        {{ muted ? t('merger.unmute') : t('merger.mute') }}
                    </button>
                    <button
                        type="button"
                        :disabled="rendering"
                        class="ml-auto rounded-xl bg-emerald-500 px-5 py-2 font-bold text-slate-950 hover:bg-emerald-400 disabled:opacity-50"
                        @click="handleRender"
                    >
                        {{ rendering ? t('motion.rendering', { percent: renderPercent }) : t('merger.render_download') }}
                    </button>
                </div>
            </section>
        </div>

        <!-- Urutan Klip -->
        <section class="mt-6 rounded-2xl border border-slate-800 bg-slate-900/70 p-5">
            <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                <h2 class="text-sm font-bold text-slate-100">
                    {{ t('merger.clips_title', { count: timeline.clips.length }) }}
                </h2>
                <div class="flex items-center gap-2 text-xs">
                    <select v-model="globalCameraEffect" class="rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100">
                        <option value="random">Acak (Random Bervariasi)</option>
                        <option v-for="eff in cameraEffects" :key="eff.slug" :value="eff.slug">{{ eff.name }}</option>
                    </select>
                    <button
                        type="button"
                        class="rounded-lg bg-amber-400 px-3 py-1.5 font-semibold text-slate-950"
                        @click="handleApplyCameraAll"
                    >
                        {{ t('merger.apply_camera_all') }}
                    </button>
                </div>
            </div>

            <div class="space-y-3">
                <div v-for="sc in scenes" :key="sc.id" class="rounded-xl border border-slate-800 bg-slate-950/60 p-3 text-xs">
                    <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                        <span class="font-semibold text-amber-300">Adegan #{{ sc.position }} — {{ sc.title }}</span>
                        <div class="flex flex-wrap items-center gap-2">
                            <button
                                v-if="sc.voice_url"
                                type="button"
                                :disabled="downloadingSceneVoId === sc.id"
                                class="rounded-md border border-emerald-500/40 bg-emerald-500/15 px-2.5 py-1 text-[11px] font-semibold text-emerald-300 hover:bg-emerald-500/25 disabled:opacity-50"
                                @click="handleDownloadSceneVoice(sc)"
                            >
                                {{ downloadingSceneVoId === sc.id ? 'Mengunduh...' : 'Download VO (.wav)' }}
                            </button>
                            <label class="cursor-pointer rounded-md border border-slate-700 px-2.5 py-1 text-[11px] text-slate-300 hover:bg-slate-800">
                                {{ t('merger.upload_voice') }}
                                <input type="file" accept="audio/*" class="hidden" @change="handleSceneVoiceUpload(sc.id, $event)" />
                            </label>
                        </div>
                    </div>
                    <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
                        <div v-for="sh in sc.shots" :key="sh.id" class="space-y-1.5 rounded-lg border border-slate-800 bg-slate-900 p-2.5">
                            <div class="flex items-center justify-between">
                                <span class="font-semibold text-slate-200">Shot {{ sh.position }}</span>
                                <span class="text-[10px] text-slate-400">
                                    {{ sh.video_url ? 'Video' : sh.image_url ? 'Gambar' : 'Kosong' }}
                                </span>
                            </div>
                            <select
                                v-model="sh.camera_effect"
                                class="w-full rounded border border-slate-700 bg-slate-950 px-2 py-1 text-[11px] text-slate-100"
                                @change="updateClipEffects(sh.id, sh.camera_effect, sh.overlay_effect)"
                            >
                                <option v-for="eff in cameraEffects" :key="eff.slug" :value="eff.slug">{{ eff.name }}</option>
                            </select>
                            <select
                                v-model="sh.overlay_effect"
                                class="w-full rounded border border-slate-700 bg-slate-950 px-2 py-1 text-[11px] text-slate-100"
                                @change="updateClipEffects(sh.id, sh.camera_effect, sh.overlay_effect)"
                            >
                                <option v-for="ov in overlayEffects" :key="ov.slug" :value="ov.slug">{{ ov.name }}</option>
                            </select>
                            <label class="block cursor-pointer rounded border border-slate-700 py-1 text-center text-[11px] text-slate-300">
                                {{ t('merger.upload_visual') }}
                                <input type="file" accept="image/*,video/*" class="hidden" @change="handleShotVisualUpload(sh.id, $event)" />
                            </label>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </AppLayout>
</template>
