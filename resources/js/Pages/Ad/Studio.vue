<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import { api, extractApiError } from '@/lib/api';
import { audioBufferToWavBlob, synthesizeAdAudioBuffer } from '@/render/ad/audioEngine';
import { findBeatAtTime, generateContactSheetDataUrl, renderAdFrame } from '@/render/ad/canvasRenderer';
import { exportAdOfflineMp4 } from '@/render/ad/offlineExport';
import type { AdCategory, AdMediaCache, AdState } from '@/render/ad/types';
import { useAuthStore } from '@/stores/auth';

const props = defineProps<{
    project: {
        uuid: string;
        title: string;
        aspect_ratio: '16:9' | '9:16';
    };
    ad_state: AdState;
    presets: Array<{
        category: AdCategory;
        brand_name: string;
        tagline: string;
        stage_bg: string;
        accent_color: string;
        duration_sec: number;
        bpm: number;
        beats_count: number;
    }>;
    free_renders_left: number;
}>();

const authStore = useAuthStore();
const state = ref<AdState>(JSON.parse(JSON.stringify(props.ad_state)) as AdState);
const projectTitle = ref<string>(props.project.title);
const aspectRatio = ref<'16:9' | '9:16'>(props.project.aspect_ratio === '9:16' ? '9:16' : '16:9');
const freeLeft = ref<number>(props.free_renders_left);

const rightTab = ref<'brand' | 'beats'>('beats');
const selectedBeatIdx = ref<number>(0);

const saving = ref(false);
const aiGeneratingBeats = ref(false);
const generatingImageIdx = ref<number | null>(null);
const uploadingTarget = ref<string | null>(null);
const noticeMsg = ref<string | null>(null);
const errorMsg = ref<string | null>(null);

// AI Prompt Helper
const aiAttachedNote = ref('');
const aiLang = ref<'id' | 'en'>('id');

// Playback + Audio Preview
const canvasRef = ref<HTMLCanvasElement | null>(null);
const audioElRef = ref<HTMLAudioElement | null>(null);
const isPlaying = ref(false);
const currentTime = ref(0);
const audioPreviewUrl = ref<string | null>(null);
const audioBusy = ref(false);

// Export MP4 & Contact Sheet
const exportQuality = ref<'720p' | '1080p'>('1080p');
const exporting = ref(false);
const exportPercent = ref(0);
let exportAbort: AbortController | null = null;
const contactSheetUrl = ref<string | null>(null);

const mediaCache: AdMediaCache = {
    logo: null,
    images: new Map(),
    videos: new Map(),
};

const categoryOptions: Array<{ id: AdCategory; icon: string; label: string }> = [
    { id: 'unboxing', icon: '📦', label: 'Unboxing' },
    { id: 'fashion', icon: '👔', label: 'Fashion / Baju / Jas / Sepatu' },
    { id: 'food', icon: '🍔', label: 'Kuliner / Makanan / Minuman' },
    { id: 'catalog', icon: '🛍️', label: 'Katalog Multi-Produk' },
    { id: 'app', icon: '📱', label: 'Aplikasi / Mockup HP' },
];

const layoutOptions = [
    { value: 'logo_intro', label: '✨ Logo Intro (Garis Cahaya)' },
    { value: 'unboxing_reveal', label: '📦 Unboxing Reveal (Buka Kotak)' },
    { value: 'product_hero', label: '🛍️ Hero Produk + Spotlight + Harga' },
    { value: 'detail_callout', label: '🔍 Zoom Detail + Pointer Callout' },
    { value: 'multi_product_showcase', label: '🧩 Katalog Multi-Produk (Grid 2-4)' },
    { value: 'app_phone_mockup', label: '📱 Mockup HP + Ketuk & Zoom' },
    { value: 'testimonial_badge', label: '⭐ Notifikasi & Rating Bintang 5' },
    { value: 'tagline_endcard', label: '🏁 Tagline End Card + CTA' },
];

const sfxOptions = [
    { value: 'none', label: 'Tanpa SFX' },
    { value: 'tap', label: '👆 Ketuk Jari (Tap)' },
    { value: 'type', label: '⌨️ Ketik Keyboard' },
    { value: 'whoosh', label: '💨 Whoosh Transisi' },
    { value: 'radar', label: '📡 Radar / Sonar' },
    { value: 'chime', label: '🔔 Chime / Notif Bintang 5' },
    { value: 'bass_drop', label: '💥 Bass Impact' },
];

const canvasDims = computed(() =>
    aspectRatio.value === '9:16' ? { w: 720, h: 1280 } : { w: 1280, h: 720 },
);

const selectedBeat = computed(() => state.value.beats[selectedBeatIdx.value] || state.value.beats[0] || null);
const activeBeatInfo = computed(() => findBeatAtTime(state.value, currentTime.value));

function syncMediaCache(): void {
    if (state.value.logo_url) {
        const img = new Image();
        img.crossOrigin = 'anonymous';
        img.src = state.value.logo_url;
        mediaCache.logo = img;
    } else {
        mediaCache.logo = null;
    }

    state.value.beats.forEach((b) => {
        if (b.media_asset_uuid && b.media_url) {
            if (b.media_is_video) {
                if (!mediaCache.videos.has(b.media_asset_uuid)) {
                    const v = document.createElement('video');
                    v.crossOrigin = 'anonymous';
                    v.muted = true;
                    v.loop = true;
                    v.playsInline = true;
                    v.src = b.media_url;
                    mediaCache.videos.set(b.media_asset_uuid, v);
                }
            } else if (!mediaCache.images.has(b.media_asset_uuid)) {
                const img = new Image();
                img.crossOrigin = 'anonymous';
                img.src = b.media_url;
                mediaCache.images.set(b.media_asset_uuid, img);
            }
        }
        (b.secondary_media_urls || []).forEach((s) => {
            if (s.uuid && s.url && !mediaCache.images.has(s.uuid)) {
                const img = new Image();
                img.crossOrigin = 'anonymous';
                img.src = s.url;
                mediaCache.images.set(s.uuid, img);
            }
        });
    });
}

async function rebuildAudioPreview(): Promise<void> {
    audioBusy.value = true;
    try {
        const buf = await synthesizeAdAudioBuffer(state.value);
        const wavBlob = audioBufferToWavBlob(buf);
        if (audioPreviewUrl.value) URL.revokeObjectURL(audioPreviewUrl.value);
        audioPreviewUrl.value = URL.createObjectURL(wavBlob);
    } catch {
        // Silent fallback if browser audio disabled
    } finally {
        audioBusy.value = false;
    }
}

async function togglePlay(): Promise<void> {
    if (isPlaying.value) {
        isPlaying.value = false;
        audioElRef.value?.pause();
        return;
    }
    if (!audioPreviewUrl.value) {
        await rebuildAudioPreview();
    }
    if (currentTime.value >= state.value.duration_sec - 0.1) {
        currentTime.value = 0;
    }
    if (audioElRef.value) {
        audioElRef.value.currentTime = currentTime.value;
        await audioElRef.value.play().catch(() => {});
    }
    isPlaying.value = true;
}

function jumpToBeat(idx: number): void {
    selectedBeatIdx.value = idx;
    const b = state.value.beats[idx];
    if (!b) return;
    const targetT = Math.min(state.value.duration_sec, b.start_sec + Math.min(0.45, (b.end_sec - b.start_sec) * 0.45));
    currentTime.value = targetT;
    if (audioElRef.value) audioElRef.value.currentTime = targetT;
}

function onCanvasClick(e: MouseEvent): void {
    const canvas = canvasRef.value;
    const beat = selectedBeat.value;
    if (!canvas || !beat) return;
    if (!['app_phone_mockup', 'detail_callout', 'product_hero'].includes(beat.layout)) return;

    const rect = canvas.getBoundingClientRect();
    const nx = ((e.clientX - rect.left) / rect.width) * 100;
    const ny = ((e.clientY - rect.top) / rect.height) * 100;

    // Approximate media box mapping for 16:9 / 9:16
    const isP = aspectRatio.value === '9:16';
    const boxLeft = isP ? 8 : 48;
    const boxRight = isP ? 92 : 94;
    const boxTop = isP ? 11 : 16;
    const boxBottom = isP ? 55 : 84;
    if (nx >= boxLeft && nx <= boxRight && ny >= boxTop && ny <= boxBottom) {
        beat.tap_x = Math.round(((nx - boxLeft) / (boxRight - boxLeft)) * 100);
        beat.tap_y = Math.round(((ny - boxTop) / (boxBottom - boxTop)) * 100);
        noticeMsg.value = `Titik fokus/ketuk ${beat.id} diset ke (${beat.tap_x}%, ${beat.tap_y}%).`;
    }
}

async function handleSave(): Promise<void> {
    saving.value = true;
    errorMsg.value = null;
    try {
        const res = await api.saveAdState(props.project.uuid, {
            title: projectTitle.value,
            aspect_ratio: aspectRatio.value,
            state: state.value as unknown as Record<string, unknown>,
        });
        state.value = res.ad_state as unknown as AdState;
        syncMediaCache();
        await rebuildAudioPreview();
        noticeMsg.value = res.message;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        saving.value = false;
    }
}

async function handleApplyPreset(category: AdCategory): Promise<void> {
    errorMsg.value = null;
    try {
        const res = await api.applyAdPreset(props.project.uuid, category);
        state.value = res.ad_state as unknown as AdState;
        selectedBeatIdx.value = 0;
        currentTime.value = 0;
        syncMediaCache();
        await rebuildAudioPreview();
        noticeMsg.value = res.message;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    }
}

async function handleGenerateAiBeatSheet(): Promise<void> {
    aiGeneratingBeats.value = true;
    errorMsg.value = null;
    noticeMsg.value = null;
    try {
        const res = await api.generateAdBeatSheet(props.project.uuid, {
            category: state.value.category,
            brand_name: state.value.brand_name,
            tagline: state.value.tagline,
            cta_text: state.value.cta_text,
            product_brief: state.value.product_brief || `Iklan ${state.value.category} untuk ${state.value.brand_name}`,
            duration_sec: state.value.duration_sec,
            language_code: aiLang.value,
            attached_media_note: aiAttachedNote.value.trim() || undefined,
        });
        state.value = res.ad_state as unknown as AdState;
        selectedBeatIdx.value = 0;
        currentTime.value = 0;
        syncMediaCache();
        await rebuildAudioPreview();
        noticeMsg.value = res.message;
        rightTab.value = 'beats';
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        aiGeneratingBeats.value = false;
    }
}

async function handleUpload(role: 'logo' | 'beat_media' | 'beat_secondary', e: Event, beatIdx?: number): Promise<void> {
    const input = e.target as HTMLInputElement;
    const file = input.files?.[0];
    if (!file) return;
    input.value = '';

    uploadingTarget.value = `${role}:${beatIdx ?? ''}`;
    errorMsg.value = null;
    try {
        const res = await api.uploadAdMedia(props.project.uuid, role, file, beatIdx);
        state.value = res.ad_state as unknown as AdState;
        syncMediaCache();
        noticeMsg.value = 'Bahan visual berhasil diunggah ke adegan!';
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        uploadingTarget.value = null;
    }
}

async function handleGenerateBeatImage(idx: number): Promise<void> {
    generatingImageIdx.value = idx;
    errorMsg.value = null;
    try {
        const prompt = state.value.beats[idx]?.image_prompt;
        const res = await api.generateAdBeatImage(props.project.uuid, idx, prompt);
        state.value = res.ad_state as unknown as AdState;
        syncMediaCache();
        noticeMsg.value = `Gambar AI untuk ${state.value.beats[idx]?.id || 'adegan'} berhasil dibuat!`;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        generatingImageIdx.value = null;
    }
}

function addBeat(): void {
    const last = state.value.beats[state.value.beats.length - 1];
    const start = last ? Number(last.end_sec) : 0;
    const end = Number((start + 2.5).toFixed(1));
    state.value.beats.push({
        id: `S${state.value.beats.length + 1}`,
        start_sec: start,
        end_sec: end,
        layout: 'product_hero',
        callout_title: 'Keunggulan Produk',
        callout_subtitle: 'Jelaskan poin menarik produk Anda di sini.',
        price_badge: '',
        old_price: '',
        action_label: 'Sorotan',
        tap_x: 50,
        tap_y: 50,
        zoom_scale: 1.15,
        sfx: 'whoosh',
        accent_line_mode: 'spotlight_ring',
        image_prompt: '',
        media_asset_uuid: null,
        media_is_video: false,
        secondary_media_uuids: [],
    });
    state.value.duration_sec = Math.max(state.value.duration_sec, Math.ceil(end));
    selectedBeatIdx.value = state.value.beats.length - 1;
}

function removeBeat(idx: number): void {
    if (state.value.beats.length <= 2) return;
    state.value.beats.splice(idx, 1);
    state.value.beats.forEach((b, i) => {
        b.id = `S${i + 1}`;
    });
    if (selectedBeatIdx.value >= state.value.beats.length) {
        selectedBeatIdx.value = state.value.beats.length - 1;
    }
}

function openContactSheet(): void {
    syncMediaCache();
    contactSheetUrl.value = generateContactSheetDataUrl(state.value, mediaCache, aspectRatio.value);
}

async function handleExportMp4(): Promise<void> {
    if (exporting.value) return;
    exporting.value = true;
    exportPercent.value = 0;
    errorMsg.value = null;
    exportAbort = new AbortController();

    let writable: FileSystemWritableFileStream | null = null;
    try {
        const authRes = await api.authorizeRender(props.project.uuid);
        if (!authRes.allowed || !authRes.authorize_token) {
            throw new Error('Saldo kredit tidak mencukupi untuk render tambahan.');
        }

        const winPicker = (window as unknown as { showSaveFilePicker?: (opts: unknown) => Promise<{ createWritable: () => Promise<FileSystemWritableFileStream> }> }).showSaveFilePicker;
        if (winPicker) {
            try {
                const fh = await winPicker({
                    suggestedName: `${(state.value.brand_name || 'iklan').replace(/[^a-z0-9-_]/gi, '_')}_${exportQuality.value}.mp4`,
                    types: [{ description: 'Video MP4', accept: { 'video/mp4': ['.mp4'] } }],
                });
                writable = await fh.createWritable();
            } catch {
                exporting.value = false;
                return;
            }
        }

        syncMediaCache();
        const res = await exportAdOfflineMp4({
            state: state.value,
            cache: mediaCache,
            aspectRatio: aspectRatio.value,
            quality: exportQuality.value,
            signal: exportAbort.signal,
            writableStream: writable,
            onProgress: (info) => {
                exportPercent.value = info.percent;
            },
        });

        const completeRes = await api.completeRender({
            authorize_token: authRes.authorize_token,
            output_aspect: aspectRatio.value,
            duration_ms: Math.round(state.value.duration_sec * 1000),
        });
        freeLeft.value = completeRes.free_left;
        authStore.updateBalance(completeRes.credit_balance);

        if (res.blob) {
            const url = URL.createObjectURL(res.blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `${(state.value.brand_name || 'iklan').replace(/[^a-z0-9-_]/gi, '_')}_${exportQuality.value}.mp4`;
            a.click();
            setTimeout(() => URL.revokeObjectURL(url), 5000);
        }

        noticeMsg.value = `Video Iklan MP4 (${res.totalFrames} frame · 30 fps) berhasil diekspor!`;
    } catch (err) {
        errorMsg.value = extractApiError(err).message || (err instanceof Error ? err.message : 'Gagal ekspor MP4.');
    } finally {
        exporting.value = false;
        exportAbort = null;
    }
}

let rafId = 0;
let lastTs = 0;

onMounted(() => {
    syncMediaCache();
    void rebuildAudioPreview();

    const tick = (ts: number) => {
        rafId = requestAnimationFrame(tick);
        if (!lastTs) lastTs = ts;
        const dt = Math.min(0.05, (ts - lastTs) / 1000);
        lastTs = ts;

        if (isPlaying.value) {
            if (audioElRef.value && !audioElRef.value.paused) {
                currentTime.value = audioElRef.value.currentTime;
            } else {
                currentTime.value += dt;
            }
            if (currentTime.value >= state.value.duration_sec) {
                currentTime.value = 0;
                isPlaying.value = false;
                audioElRef.value?.pause();
            }
        }

        const canvas = canvasRef.value;
        if (canvas) {
            const ctx = canvas.getContext('2d');
            if (ctx) {
                renderAdFrame(ctx, currentTime.value, canvas.width, canvas.height, state.value, mediaCache, {
                    showGuides: !isPlaying.value && !exporting.value,
                });
            }
        }
    };
    rafId = requestAnimationFrame(tick);
});

watch(
    () => [state.value.duration_sec, state.value.bpm, state.value.music_mood, state.value.sfx_enabled],
    () => {
        if (!isPlaying.value) {
            void rebuildAudioPreview();
        }
    },
);

onBeforeUnmount(() => {
    cancelAnimationFrame(rafId);
    audioElRef.value?.pause();
    if (audioPreviewUrl.value) URL.revokeObjectURL(audioPreviewUrl.value);
});
</script>

<template>
    <Head :title="`Studio Iklan — ${projectTitle}`" />
    <AppLayout>
        <!-- Top Toolbar -->
        <div class="mb-4 flex flex-wrap items-center justify-between gap-2 rounded-2xl border border-slate-800 bg-slate-900/80 px-4 py-2.5">
            <div class="flex flex-wrap items-center gap-3">
                <Link href="/dashboard" class="text-xs font-medium text-amber-400 hover:underline">
                    ← Dashboard
                </Link>
                <input
                    v-model="projectTitle"
                    type="text"
                    class="rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1 text-xs font-bold text-slate-100"
                />
                <span class="rounded-full border border-emerald-500/30 bg-emerald-500/10 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-300">
                    Gratis Render/Hari: {{ freeLeft }}x
                </span>
            </div>

            <div class="flex flex-wrap items-center gap-2 text-xs">
                <select v-model="aspectRatio" class="rounded-lg border border-slate-700 bg-slate-950 px-2 py-1.5 text-slate-100">
                    <option value="16:9">16:9 Landscape</option>
                    <option value="9:16">9:16 Reels / TikTok</option>
                </select>
                <button
                    type="button"
                    class="rounded-lg border border-slate-700 px-3 py-1.5 font-semibold text-slate-200 hover:border-amber-400"
                    @click="openContactSheet"
                >
                    🖼️ Contact Sheet
                </button>
                <button
                    type="button"
                    :disabled="saving"
                    class="rounded-lg border border-sky-500/40 bg-sky-500/10 px-3 py-1.5 font-bold text-sky-300 hover:bg-sky-500/20 disabled:opacity-50"
                    @click="handleSave"
                >
                    {{ saving ? 'Menyimpan...' : '💾 Simpan' }}
                </button>
            </div>
        </div>

        <div v-if="noticeMsg" class="mb-3 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-xs text-emerald-300">
            {{ noticeMsg }}
        </div>
        <div v-if="errorMsg" class="mb-3 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-xs text-rose-300">
            {{ errorMsg }}
        </div>

        <div class="grid gap-5 lg:grid-cols-12">
            <!-- LEFT: LIVE MOTION CANVAS STAGE + TIMELINE + MP4 EXPORT -->
            <section class="space-y-3 lg:col-span-7">
                <div class="rounded-2xl border border-slate-800 bg-slate-900/70 p-4">
                    <div class="flex items-center justify-center overflow-hidden rounded-xl bg-black/80 p-2">
                        <canvas
                            ref="canvasRef"
                            :width="canvasDims.w"
                            :height="canvasDims.h"
                            :class="aspectRatio === '9:16' ? 'h-[450px] w-auto max-w-full' : 'aspect-video w-full max-h-[460px] max-w-full'"
                            class="cursor-crosshair rounded-lg border border-slate-800 object-contain shadow-2xl"
                            @click="onCanvasClick"
                        />
                    </div>
                    <p class="mt-1.5 text-center text-[11px] text-slate-400">
                        Klik pada area gambar/HP di pratinjau untuk mengatur titik zoom/ketukan adegan <strong>{{ selectedBeat?.id }}</strong> · Aktif sekarang: <strong class="text-emerald-300">{{ activeBeatInfo.beat.id }}</strong> ({{ currentTime.toFixed(1) }}s / {{ state.duration_sec }}s)
                    </p>

                    <!-- Playback Scrubber -->
                    <div class="mt-3 flex flex-wrap items-center gap-3">
                        <button
                            type="button"
                            class="rounded-xl bg-emerald-400 px-4 py-2 text-xs font-extrabold text-slate-950 hover:bg-emerald-300"
                            @click="togglePlay"
                        >
                            {{ isPlaying ? '⏸ Pause' : '▶ Putar Iklan + Musik/SFX' }}
                        </button>
                        <input
                            v-model.number="currentTime"
                            type="range"
                            min="0"
                            :max="state.duration_sec"
                            step="0.05"
                            class="flex-1 accent-emerald-400"
                            @input="() => { if (audioElRef) audioElRef.currentTime = currentTime; }"
                        />
                        <span class="font-mono text-xs text-slate-300">{{ currentTime.toFixed(1) }}s / {{ state.duration_sec }}s</span>
                    </div>

                    <!-- Beat Timeline Pills -->
                    <div class="mt-3 flex flex-wrap gap-1.5">
                        <button
                            v-for="(b, idx) in state.beats"
                            :key="b.id + '_' + idx"
                            type="button"
                            class="rounded-lg border px-2.5 py-1 text-[11px] font-bold transition"
                            :class="
                                selectedBeatIdx === idx
                                    ? 'border-amber-400 bg-amber-400 text-slate-950'
                                    : activeBeatInfo.index === idx
                                      ? 'border-emerald-400 bg-emerald-500/20 text-emerald-200'
                                      : 'border-slate-700 bg-slate-950 text-slate-300 hover:border-slate-500'
                            "
                            @click="jumpToBeat(idx)"
                        >
                            {{ b.id }} · {{ b.start_sec }}–{{ b.end_sec }}s
                        </button>
                    </div>
                </div>

                <!-- Offline MP4 Export Card -->
                <div class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-amber-400/30 bg-slate-900/70 p-4 text-xs">
                    <div class="space-y-1">
                        <h3 class="font-bold text-amber-300">🎬 Ekspor Video Iklan Final (.MP4 H.264/AAC)</h3>
                        <p class="text-[11px] text-slate-400">
                            Render presisi 30 fps langsung di browser + soundtrack BPM &amp; SFX sinkron ketukan.
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <select v-model="exportQuality" class="rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100">
                            <option value="720p">720p (Cepat)</option>
                            <option value="1080p">1080p Full HD</option>
                        </select>
                        <button
                            type="button"
                            :disabled="exporting"
                            class="rounded-xl bg-amber-400 px-4 py-2 font-extrabold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                            @click="handleExportMp4"
                        >
                            {{ exporting ? `Merender ${exportPercent}%...` : '⬇️ Export MP4' }}
                        </button>
                        <button
                            v-if="exporting"
                            type="button"
                            class="rounded-xl border border-rose-500/40 px-3 py-2 text-rose-300"
                            @click="exportAbort?.abort()"
                        >
                            Batal
                        </button>
                    </div>
                </div>
            </section>

            <!-- RIGHT: BRAND, AI BEAT SHEET GENERATOR & PER-SECOND SCENE EDITOR -->
            <aside class="space-y-4 rounded-2xl border border-slate-800 bg-slate-900/70 p-4 text-xs lg:col-span-5">
                <div class="flex gap-2 border-b border-slate-800 pb-3">
                    <button
                        type="button"
                        class="flex-1 rounded-xl px-3 py-2 font-bold transition"
                        :class="rightTab === 'beats' ? 'bg-amber-400 text-slate-950' : 'border border-slate-800 bg-slate-950 text-slate-300'"
                        @click="rightTab = 'beats'"
                    >
                        🎞️ Beat Sheet Per-Detik ({{ state.beats.length }})
                    </button>
                    <button
                        type="button"
                        class="flex-1 rounded-xl px-3 py-2 font-bold transition"
                        :class="rightTab === 'brand' ? 'bg-emerald-400 text-slate-950' : 'border border-slate-800 bg-slate-950 text-slate-300'"
                        @click="rightTab = 'brand'"
                    >
                        🎨 Brand, Preset &amp; AI
                    </button>
                </div>

                <!-- TAB 1: BRAND, PRESETS, AUDIO & GEMINI AI DIRECTOR -->
                <div v-if="rightTab === 'brand'" class="max-h-[680px] space-y-4 overflow-y-auto pr-1">
                    <!-- Quick Category Presets -->
                    <div class="space-y-1.5 rounded-xl border border-slate-800 bg-slate-950/60 p-3">
                        <span class="block font-bold text-amber-300">📋 Muat Template Multi-Produk (1 Klik):</span>
                        <div class="flex flex-wrap gap-1.5">
                            <button
                                v-for="c in categoryOptions"
                                :key="c.id"
                                type="button"
                                class="rounded-lg border px-2.5 py-1 text-[11px] font-semibold"
                                :class="state.category === c.id ? 'border-emerald-400 bg-emerald-500/20 text-emerald-200' : 'border-slate-700 bg-slate-900 text-slate-300'"
                                @click="handleApplyPreset(c.id)"
                            >
                                {{ c.icon }} {{ c.label }}
                            </button>
                        </div>
                    </div>

                    <!-- Brand Identity & Colors -->
                    <div class="grid gap-2.5 sm:grid-cols-2">
                        <label class="space-y-1">
                            <span class="font-semibold text-slate-300">Nama Brand</span>
                            <input v-model="state.brand_name" type="text" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100" />
                        </label>
                        <label class="space-y-1">
                            <span class="font-semibold text-slate-300">Tagline Utama</span>
                            <input v-model="state.tagline" type="text" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100" />
                        </label>
                        <label class="space-y-1 sm:col-span-2">
                            <span class="font-semibold text-slate-300">Tombol CTA Akhir</span>
                            <input v-model="state.cta_text" type="text" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100" />
                        </label>
                    </div>

                    <div class="grid grid-cols-3 gap-2">
                        <label class="space-y-1">
                            <span class="text-[11px] text-slate-400">Latar Panggung</span>
                            <input v-model="state.stage_bg" type="color" class="h-8 w-full cursor-pointer rounded border border-slate-700 bg-slate-950" />
                        </label>
                        <label class="space-y-1">
                            <span class="text-[11px] text-slate-400">Aksen Cahaya</span>
                            <input v-model="state.accent_color" type="color" class="h-8 w-full cursor-pointer rounded border border-slate-700 bg-slate-950" />
                        </label>
                        <label class="space-y-1">
                            <span class="text-[11px] text-slate-400">Teks Utama</span>
                            <input v-model="state.text_color" type="color" class="h-8 w-full cursor-pointer rounded border border-slate-700 bg-slate-950" />
                        </label>
                    </div>

                    <!-- Logo Upload -->
                    <div class="flex items-center justify-between gap-2 rounded-xl border border-slate-800 bg-slate-950/60 p-3">
                        <div class="flex items-center gap-2">
                            <img v-if="state.logo_url" :src="state.logo_url" class="h-9 w-9 rounded border border-slate-700 object-contain p-0.5" />
                            <div>
                                <div class="font-semibold text-slate-200">Logo Brand (PNG Transparan)</div>
                                <div class="text-[10px] text-slate-400">Tampil di intro S1, watermark, dan end card</div>
                            </div>
                        </div>
                        <label class="cursor-pointer rounded-lg border border-amber-400/40 bg-amber-400/10 px-2.5 py-1.5 font-bold text-amber-300 hover:bg-amber-400/20">
                            {{ uploadingTarget === 'logo:' ? '...' : '⬆️ Upload Logo' }}
                            <input type="file" class="hidden" accept="image/png,image/webp,image/jpeg" @change="handleUpload('logo', $event)" />
                        </label>
                    </div>

                    <!-- Audio & Motion Settings -->
                    <div class="grid gap-2.5 rounded-xl border border-slate-800 bg-slate-950/60 p-3 sm:grid-cols-2">
                        <label class="space-y-1">
                            <span class="font-semibold text-slate-300">Musik Beat Otomatis</span>
                            <select v-model="state.music_mood" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1.5 text-slate-100">
                                <option value="unboxing_pulse">📦 Unboxing / Launching Pulse</option>
                                <option value="fashion_piano">👔 Fashion Minimalist Piano</option>
                                <option value="food_groove">🍔 Kuliner Warm Groove</option>
                                <option value="tech_pluck">📱 Tech / App Pluck (96 BPM)</option>
                                <option value="none">Tanpa Musik</option>
                            </select>
                        </label>
                        <div class="grid grid-cols-2 gap-2">
                            <label class="space-y-1">
                                <span class="text-[11px] text-slate-400">Tempo (BPM)</span>
                                <input v-model.number="state.bpm" type="number" min="70" max="140" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1.5 text-slate-100" />
                            </label>
                            <label class="space-y-1">
                                <span class="text-[11px] text-slate-400">Durasi (dtk)</span>
                                <input v-model.number="state.duration_sec" type="number" min="10" max="45" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1.5 text-slate-100" />
                            </label>
                        </div>
                        <label class="flex items-center gap-2 text-[11px] text-slate-300">
                            <input v-model="state.sfx_enabled" type="checkbox" class="accent-emerald-400" />
                            <span>Aktifkan SFX ketukan / whoosh / chime</span>
                        </label>
                        <label class="flex items-center gap-2 text-[11px] text-slate-300">
                            <input v-model="state.motion_blur" type="checkbox" class="accent-amber-400" />
                            <span>Motion Blur 3x saat Export MP4</span>
                        </label>
                    </div>

                    <!-- Gemini AI Director -->
                    <div class="space-y-2.5 rounded-xl border border-emerald-500/30 bg-emerald-950/15 p-3">
                        <div class="flex items-center justify-between">
                            <span class="font-bold text-emerald-300">✨ AI Susun Beat Sheet Iklan Per-Detik</span>
                            <select v-model="aiLang" class="rounded border border-slate-700 bg-slate-900 px-2 py-0.5 text-[11px] text-slate-200">
                                <option value="id">Indonesia</option>
                                <option value="en">English</option>
                            </select>
                        </div>
                        <textarea
                            v-model="state.product_brief"
                            rows="3"
                            placeholder="Ceritakan produk, promo harga, keunggulan detail, atau alur unboxing..."
                            class="w-full rounded-lg border border-slate-700 bg-slate-950 p-2 text-slate-100"
                        />
                        <input
                            v-model="aiAttachedNote"
                            type="text"
                            placeholder="Catatan bahan yg Anda lampirkan (opsional, mis. S2 foto box, S3 foto jas depan)"
                            class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100"
                        />
                        <button
                            type="button"
                            :disabled="aiGeneratingBeats"
                            class="w-full rounded-xl bg-emerald-400 px-4 py-2 font-extrabold text-slate-950 hover:bg-emerald-300 disabled:opacity-50"
                            @click="handleGenerateAiBeatSheet"
                        >
                            {{ aiGeneratingBeats ? 'AI Sedang Menyusun Beat Sheet...' : '✨ Generate Beat Sheet & Prompt Iklan Otomatis' }}
                        </button>
                    </div>
                </div>

                <!-- TAB 2: SELECTED BEAT EDITOR -->
                <div v-else-if="selectedBeat" class="max-h-[680px] space-y-3 overflow-y-auto pr-1">
                    <div class="flex items-center justify-between">
                        <span class="font-bold text-amber-300">Edit Adegan {{ selectedBeat.id }}</span>
                        <div class="flex gap-1.5">
                            <button type="button" class="rounded-lg border border-emerald-500/40 px-2.5 py-1 text-[11px] font-bold text-emerald-300 hover:bg-emerald-500/10" @click="addBeat">
                                + Tambah Adegan
                            </button>
                            <button
                                v-if="state.beats.length > 2"
                                type="button"
                                class="rounded-lg border border-rose-500/40 px-2.5 py-1 text-[11px] text-rose-300 hover:bg-rose-500/10"
                                @click="removeBeat(selectedBeatIdx)"
                            >
                                Hapus
                            </button>
                        </div>
                    </div>

                    <div class="grid grid-cols-3 gap-2">
                        <label class="space-y-1">
                            <span class="text-[11px] text-slate-400">Mulai (detik)</span>
                            <input v-model.number="selectedBeat.start_sec" type="number" step="0.1" min="0" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2 py-1 text-slate-100" />
                        </label>
                        <label class="space-y-1">
                            <span class="text-[11px] text-slate-400">Selesai (detik)</span>
                            <input v-model.number="selectedBeat.end_sec" type="number" step="0.1" min="0.5" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2 py-1 text-slate-100" />
                        </label>
                        <label class="space-y-1">
                            <span class="text-[11px] text-slate-400">Zoom ({{ selectedBeat.zoom_scale }}x)</span>
                            <input v-model.number="selectedBeat.zoom_scale" type="range" min="1" max="2.4" step="0.05" class="mt-2 w-full accent-amber-400" />
                        </label>
                    </div>

                    <label class="block space-y-1">
                        <span class="font-semibold text-slate-300">Tata Letak / Jenis Adegan</span>
                        <select v-model="selectedBeat.layout" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100">
                            <option v-for="lo in layoutOptions" :key="lo.value" :value="lo.value">{{ lo.label }}</option>
                        </select>
                    </label>

                    <div class="grid gap-2 sm:grid-cols-2">
                        <label class="space-y-1">
                            <span class="text-[11px] text-slate-400">Teks Utama / Callout Besar</span>
                            <input v-model="selectedBeat.callout_title" type="text" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100" />
                        </label>
                        <label class="space-y-1">
                            <span class="text-[11px] text-slate-400">Label Aksi (Kecil di Atas)</span>
                            <input v-model="selectedBeat.action_label" type="text" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100" />
                        </label>
                    </div>

                    <label class="block space-y-1">
                        <span class="text-[11px] text-slate-400">Sub-teks Keterangan</span>
                        <input v-model="selectedBeat.callout_subtitle" type="text" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100" />
                    </label>

                    <div class="grid grid-cols-3 gap-2">
                        <label class="space-y-1">
                            <span class="text-[11px] text-slate-400">Badge Harga</span>
                            <input v-model="selectedBeat.price_badge" type="text" placeholder="Rp 149rb" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2 py-1 text-slate-100" />
                        </label>
                        <label class="space-y-1">
                            <span class="text-[11px] text-slate-400">Harga Coret</span>
                            <input v-model="selectedBeat.old_price" type="text" placeholder="Rp 249rb" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2 py-1 text-slate-100" />
                        </label>
                        <label class="space-y-1">
                            <span class="text-[11px] text-slate-400">SFX Adegan</span>
                            <select v-model="selectedBeat.sfx" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2 py-1 text-slate-100">
                                <option v-for="sf in sfxOptions" :key="sf.value" :value="sf.value">{{ sf.label }}</option>
                            </select>
                        </label>
                    </div>

                    <!-- Media Upload or AI Image Generate -->
                    <div class="space-y-2.5 rounded-xl border border-sky-500/30 bg-sky-950/15 p-3">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="font-bold text-sky-300">📷 Bahan Visual {{ selectedBeat.id }} (Foto / Screenshot / Video I2V)</span>
                            <label class="cursor-pointer rounded-lg border border-sky-400/50 bg-sky-500/15 px-2.5 py-1 text-[11px] font-bold text-sky-200 hover:bg-sky-500/25">
                                {{ uploadingTarget === `beat_media:${selectedBeatIdx}` ? 'Uploading...' : '⬆️ Lampirkan Foto / Video' }}
                                <input type="file" class="hidden" accept="image/png,image/jpeg,image/webp,video/mp4,video/webm" @change="handleUpload('beat_media', $event, selectedBeatIdx)" />
                            </label>
                        </div>

                        <div v-if="selectedBeat.media_url" class="flex items-center gap-3 rounded-lg border border-slate-800 bg-slate-950 p-2">
                            <video v-if="selectedBeat.media_is_video" :src="selectedBeat.media_url" muted loop autoplay playsinline class="h-14 w-20 rounded object-cover" />
                            <img v-else :src="selectedBeat.media_url" class="h-14 w-20 rounded object-cover" />
                            <div class="text-[11px] text-slate-300">
                                <div class="font-semibold text-emerald-300">✓ Bahan terpasang</div>
                                <div>Titik Zoom/Ketuk: ({{ selectedBeat.tap_x }}%, {{ selectedBeat.tap_y }}%)</div>
                            </div>
                        </div>

                        <label class="block space-y-1">
                            <span class="text-[11px] text-slate-400">Atau Generate Gambar AI untuk Adegan Ini:</span>
                            <textarea v-model="selectedBeat.image_prompt" rows="2" class="w-full rounded-lg border border-slate-700 bg-slate-950 p-2 text-[11px] text-slate-100" placeholder="Prompt gambar produk komersial (Inggris)..." />
                        </label>
                        <button
                            type="button"
                            :disabled="generatingImageIdx === selectedBeatIdx"
                            class="w-full rounded-lg bg-sky-500 px-3 py-1.5 font-bold text-slate-950 hover:bg-sky-400 disabled:opacity-50"
                            @click="handleGenerateBeatImage(selectedBeatIdx)"
                        >
                            {{ generatingImageIdx === selectedBeatIdx ? 'Membuat Gambar AI...' : `✨ Generate Gambar AI untuk ${selectedBeat.id}` }}
                        </button>

                        <!-- Secondary multi-product gallery for multi_product_showcase -->
                        <div v-if="selectedBeat.layout === 'multi_product_showcase'" class="space-y-1.5 border-t border-slate-800 pt-2">
                            <div class="flex items-center justify-between">
                                <span class="text-[11px] font-semibold text-purple-300">Galeri Multi-Produk Tambahan (maks 4 item)</span>
                                <label class="cursor-pointer rounded border border-purple-400/40 px-2 py-0.5 text-[10px] font-bold text-purple-300">
                                    + Tambah Foto Produk
                                    <input type="file" class="hidden" accept="image/png,image/jpeg,image/webp" @change="handleUpload('beat_secondary', $event, selectedBeatIdx)" />
                                </label>
                            </div>
                            <div class="flex flex-wrap gap-1.5">
                                <img
                                    v-for="sm in selectedBeat.secondary_media_urls || []"
                                    :key="sm.uuid"
                                    :src="sm.url"
                                    class="h-12 w-12 rounded border border-slate-700 object-cover"
                                />
                            </div>
                        </div>
                    </div>
                </div>
            </aside>
        </div>

        <!-- Contact Sheet Preview Modal -->
        <div
            v-if="contactSheetUrl"
            class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/85 p-4 backdrop-blur-sm"
            @click.self="contactSheetUrl = null"
        >
            <div class="max-h-[90vh] w-full max-w-4xl overflow-y-auto rounded-2xl border border-slate-700 bg-slate-900 p-4">
                <div class="mb-3 flex items-center justify-between">
                    <h3 class="text-sm font-bold text-amber-300">🖼️ Contact Sheet Semua Adegan ({{ state.beats.length }} Beat)</h3>
                    <button type="button" class="rounded-lg border border-slate-700 px-3 py-1 text-xs text-slate-200" @click="contactSheetUrl = null">Tutup</button>
                </div>
                <img :src="contactSheetUrl" class="w-full rounded-xl border border-slate-800" />
            </div>
        </div>

        <audio
            ref="audioElRef"
            :src="audioPreviewUrl ?? undefined"
            class="hidden"
            @ended="() => { isPlaying = false; currentTime = 0; }"
        />
    </AppLayout>
</template>
