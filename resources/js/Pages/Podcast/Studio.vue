<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import AppLayout from '@/Layouts/AppLayout.vue';
import { api, extractApiError } from '@/lib/api';
import { downloadFileFromUrl, safeFilename } from '@/lib/download';
import { drawPodcastFrame, resolveActiveTurnIndex, type PodcastTurnMedia } from '@/render/podcast/renderer';
import {
    PODCAST_AVATARS,
    PODCAST_CAMERA_ANGLES,
    PODCAST_THEMES,
    type PodcastAvatarId,
    type PodcastBackdropTheme,
    type PodcastCameraAngle,
    type PodcastState,
    type PodcastStyleId,
    type PodcastTurn,
    type PodcastVisualMode,
} from '@/render/podcast/types';
import { useCatalogStore } from '@/stores/catalog';

interface ProjectProp {
    uuid: string;
    title: string;
    topic: string | null;
    language_code: string;
    duration_minutes: number;
    aspect_ratio: '16:9' | '9:16';
}

const props = defineProps<{
    project: ProjectProp;
    podcast_state: PodcastState;
    audio_url: string | null;
    audio_duration_ms: number;
    free_renders_left: number;
}>();

const { t } = useI18n();
const catalogStore = useCatalogStore();

const durationPresets = [1, 2, 3, 5, 7, 10];
const emotionOptions = ['santai', 'antusias', 'serius', 'senyum', 'kaget', 'tenang'];
const colorSwatches = ['#FACC15', '#38BDF8', '#34D399', '#F472B6', '#FB923C', '#A78BFA'];

const title = ref(props.project.title ?? '');
const idea = ref(props.project.topic ?? '');
const durationMinutes = ref<number>(Number(props.project.duration_minutes) || 3);
const languageCode = ref(props.project.language_code || 'id');
const aspectRatio = ref<'16:9' | '9:16'>(props.project.aspect_ratio === '9:16' ? '9:16' : '16:9');
const freeRendersLeft = ref<number>(props.free_renders_left ?? 0);

const state = ref<PodcastState>({
    visual_mode: (props.podcast_state?.visual_mode as PodcastVisualMode) || '2d_avatar',
    podcast_style: (props.podcast_state?.podcast_style as PodcastStyleId) || 'ngobrol_santai',
    backdrop_theme: (props.podcast_state?.backdrop_theme as PodcastBackdropTheme) || 'warm_studio',
    host_name: props.podcast_state?.host_name || 'Dimas',
    guest_name: props.podcast_state?.guest_name || 'Nadia',
    host_dna: props.podcast_state?.host_dna || '',
    guest_dna: props.podcast_state?.guest_dna || '',
    studio_dna: props.podcast_state?.studio_dna || '',
    host_ref_asset_uuid: props.podcast_state?.host_ref_asset_uuid ?? null,
    guest_ref_asset_uuid: props.podcast_state?.guest_ref_asset_uuid ?? null,
    studio_ref_asset_uuid: props.podcast_state?.studio_ref_asset_uuid ?? null,
    host_ref_url: props.podcast_state?.host_ref_url ?? null,
    guest_ref_url: props.podcast_state?.guest_ref_url ?? null,
    studio_ref_url: props.podcast_state?.studio_ref_url ?? null,
    host_voice_id: props.podcast_state?.host_voice_id || 0,
    guest_voice_id: props.podcast_state?.guest_voice_id || 0,
    host_avatar: (props.podcast_state?.host_avatar as PodcastAvatarId) || 'pria_kasual',
    guest_avatar: (props.podcast_state?.guest_avatar as PodcastAvatarId) || 'wanita_hijab',
    host_color: props.podcast_state?.host_color || '#FACC15',
    guest_color: props.podcast_state?.guest_color || '#38BDF8',
    show_subtitle: props.podcast_state?.show_subtitle ?? true,
    subtitle_box: props.podcast_state?.subtitle_box ?? false,
    show_speaker_badge: props.podcast_state?.show_speaker_badge ?? true,
    tone: props.podcast_state?.tone || '',
    turns: Array.isArray(props.podcast_state?.turns)
        ? props.podcast_state.turns.map((turn) => ({ ...turn }))
        : [],
});

const audioUrl = ref<string | null>(props.audio_url);
const audioDurationMs = ref<number>(props.audio_duration_ms ?? 0);
const audioElRef = ref<HTMLAudioElement | null>(null);
const canvasRef = ref<HTMLCanvasElement | null>(null);

const busy = ref<'script' | 'audio' | 'harakat' | 'save' | 'render' | 'download' | 'storyboard' | null>(null);
const activeTurnBusy = ref<number | null>(null);
const expandedPromptTurn = ref<number | null>(null);
const progressText = ref<string | null>(null);
const renderPercent = ref(0);
const statusNotice = ref<string | null>(null);
const errorMessage = ref<string | null>(null);
const extensionDetected = ref(false);

const isPlaying = ref(false);
const playheadMs = ref(0);
let rafId = 0;
let lastFrameTs = 0;

// Preview media cache (images & videos uploaded from Flow / Cloudflare FLUX)
const previewMediaCache = new Map<number, PodcastTurnMedia>();
const previewVideoEls = new Map<number, HTMLVideoElement>();
const loadedMediaUrls = new Map<number, string>();

const languages = computed(() => catalogStore.catalog?.languages ?? []);
const voices = computed(() => catalogStore.catalog?.voices ?? []);
const motionVoicePresets = new Set(['Kore', 'Aoede', 'Leda', 'Zephyr', 'Charon', 'Orus', 'Puck', 'Fenrir']);
const arabicVoices = computed(() => voices.value.filter((v) => v.category === 'Bahasa Arab & Murottal'));
const javaneseVoices = computed(() => voices.value.filter((v) => v.category === 'Bahasa Jawa (Dewasa & Anak)'));
const kidsVoices = computed(() => voices.value.filter((v) => v.category === 'Cerita Anak'));
const recommendedVoices = computed(() =>
    voices.value.filter(
        (v) =>
            v.category !== 'Cerita Anak' &&
            v.category !== 'Bahasa Arab & Murottal' &&
            v.category !== 'Bahasa Jawa (Dewasa & Anak)' &&
            motionVoicePresets.has(v.provider_voice),
    ),
);
const otherVoices = computed(() =>
    voices.value.filter(
        (v) =>
            v.category !== 'Cerita Anak' &&
            v.category !== 'Bahasa Arab & Murottal' &&
            v.category !== 'Bahasa Jawa (Dewasa & Anak)' &&
            !motionVoicePresets.has(v.provider_voice),
    ),
);

const hasArabicAnyTurn = computed(() =>
    state.value.turns.some((turn) => /[\u0600-\u06FF]/.test(turn.text)),
);

const totalWords = computed(() =>
    state.value.turns.reduce((sum, turn) => {
        const trimmed = turn.text.trim();
        return sum + (trimmed ? trimmed.split(/\s+/).length : 0);
    }, 0),
);

const totalDurationMs = computed(() => {
    const lastEnd = state.value.turns.reduce((max, t) => Math.max(max, Number(t.end_ms) || 0), 0);
    return Math.max(3000, audioDurationMs.value || 0, lastEnd);
});

const previewDims = computed(() =>
    aspectRatio.value === '9:16' ? { w: 360, h: 640 } : { w: 640, h: 360 },
);

const storyboardStats = computed(() => {
    const total = state.value.turns.length;
    const withImage = state.value.turns.filter((t) => Boolean(t.image_url)).length;
    const withVideo = state.value.turns.filter((t) => Boolean(t.video_url)).length;
    return { total, withImage, withVideo };
});

function formatDurationMs(ms: number): string {
    const sec = Math.max(0, Math.round(ms / 1000));
    const m = Math.floor(sec / 60);
    const s = sec % 60;
    return `${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
}

function hasArabic(text: string): boolean {
    return /[\u0600-\u06FF]/.test(text);
}

function syncPreviewMedia(): void {
    state.value.turns.forEach((turn, idx) => {
        const targetUrl = turn.video_url || turn.image_url || '';
        const prevUrl = loadedMediaUrls.get(idx) || '';
        if (targetUrl === prevUrl) return;

        // Clean old entry
        const oldVid = previewVideoEls.get(idx);
        if (oldVid) {
            oldVid.pause();
            oldVid.removeAttribute('src');
            previewVideoEls.delete(idx);
        }
        previewMediaCache.delete(idx);
        loadedMediaUrls.set(idx, targetUrl);

        if (!targetUrl) return;

        if (turn.video_url) {
            const vid = document.createElement('video');
            vid.src = turn.video_url;
            vid.crossOrigin = 'anonymous';
            vid.muted = true;
            vid.playsInline = true;
            vid.preload = 'auto';
            vid.addEventListener('loadeddata', () => {
                if (vid.videoWidth > 0) {
                    previewVideoEls.set(idx, vid);
                    previewMediaCache.set(idx, {
                        kind: 'video',
                        source: vid,
                        width: vid.videoWidth,
                        height: vid.videoHeight,
                    });
                    drawPreviewFrame();
                }
            });
        } else if (turn.image_url) {
            const img = new Image();
            img.crossOrigin = 'anonymous';
            img.src = turn.image_url;
            img.onload = () => {
                previewMediaCache.set(idx, {
                    kind: 'image',
                    source: img,
                    width: img.naturalWidth || 1280,
                    height: img.naturalHeight || 720,
                });
                drawPreviewFrame();
            };
        }
    });
}

function recalculateTurnTimings(): void {
    let cursor = 0;
    state.value.turns = state.value.turns.map((turn) => {
        const words = Math.max(1, turn.text.trim().split(/\s+/).filter(Boolean).length);
        const durMs = Math.max(1600, Math.round((words / 130) * 60000));
        const next: PodcastTurn = {
            ...turn,
            start_ms: cursor,
            end_ms: cursor + durMs,
        };
        cursor += durMs + 180;
        return next;
    });
}

function addTurn(speaker?: 'host' | 'guest'): void {
    const lastSpeaker = state.value.turns[state.value.turns.length - 1]?.speaker;
    const nextSpeaker = speaker ?? (lastSpeaker === 'host' ? 'guest' : 'host');
    state.value.turns.push({
        speaker: nextSpeaker,
        emotion: 'santai',
        camera_angle: nextSpeaker === 'host' ? 'mcu_host' : 'mcu_guest',
        image_prompt: '',
        flow_prompt: '',
        text: '',
        start_ms: 0,
        end_ms: 2000,
    });
    recalculateTurnTimings();
}

function removeTurn(index: number): void {
    state.value.turns.splice(index, 1);
    loadedMediaUrls.clear();
    previewMediaCache.clear();
    recalculateTurnTimings();
    syncPreviewMedia();
}

function toggleTurnSpeaker(index: number): void {
    const turn = state.value.turns[index];
    if (!turn) return;
    turn.speaker = turn.speaker === 'host' ? 'guest' : 'host';
    if (turn.camera_angle === 'mcu_host' && turn.speaker === 'guest') turn.camera_angle = 'mcu_guest';
    if (turn.camera_angle === 'mcu_guest' && turn.speaker === 'host') turn.camera_angle = 'mcu_host';
    drawPreviewFrame();
}

function moveTurn(index: number, delta: -1 | 1): void {
    const target = index + delta;
    if (target < 0 || target >= state.value.turns.length) return;
    const copy = [...state.value.turns];
    const [item] = copy.splice(index, 1);
    copy.splice(target, 0, item);
    state.value.turns = copy;
    loadedMediaUrls.clear();
    previewMediaCache.clear();
    recalculateTurnTimings();
    syncPreviewMedia();
}

function drawPreviewFrame(): void {
    const canvas = canvasRef.value;
    if (!canvas) return;
    const ctx = canvas.getContext('2d');
    if (!ctx) return;

    if (state.value.visual_mode === 'storyboard') {
        const activeIdx = resolveActiveTurnIndex(state.value.turns, playheadMs.value);
        if (activeIdx >= 0) {
            const vid = previewVideoEls.get(activeIdx);
            const turn = state.value.turns[activeIdx];
            if (vid && turn && vid.readyState >= 2) {
                const dur = Number.isFinite(vid.duration) && vid.duration > 0 ? vid.duration : 5;
                const desired = (Math.max(0, playheadMs.value - turn.start_ms) / 1000) % dur;
                if (Math.abs(vid.currentTime - desired) > 0.12) {
                    vid.currentTime = desired;
                }
            }
        }
    }

    drawPodcastFrame(ctx, {
        state: state.value,
        title: title.value || props.project.title,
        timeMs: playheadMs.value,
        width: canvas.width,
        height: canvas.height,
        turnMedia: previewMediaCache,
    });
}

function tickPreview(ts: number): void {
    if (!isPlaying.value) return;
    if (lastFrameTs === 0) {
        lastFrameTs = ts;
    }
    const delta = ts - lastFrameTs;
    lastFrameTs = ts;

    if (audioElRef.value && audioUrl.value && !audioElRef.value.paused && !audioElRef.value.ended) {
        playheadMs.value = Math.round(audioElRef.value.currentTime * 1000);
    } else {
        playheadMs.value += delta;
    }

    if (playheadMs.value >= totalDurationMs.value) {
        playheadMs.value = 0;
        isPlaying.value = false;
        audioElRef.value?.pause();
        if (audioElRef.value) {
            audioElRef.value.currentTime = 0;
        }
        drawPreviewFrame();
        return;
    }

    drawPreviewFrame();
    rafId = requestAnimationFrame(tickPreview);
}

function togglePlay(): void {
    if (isPlaying.value) {
        isPlaying.value = false;
        cancelAnimationFrame(rafId);
        audioElRef.value?.pause();
        return;
    }

    isPlaying.value = true;
    lastFrameTs = 0;
    if (audioElRef.value && audioUrl.value) {
        audioElRef.value.currentTime = playheadMs.value / 1000;
        audioElRef.value.play().catch(() => {});
    }
    rafId = requestAnimationFrame(tickPreview);
}

function resetPreview(): void {
    isPlaying.value = false;
    cancelAnimationFrame(rafId);
    playheadMs.value = 0;
    if (audioElRef.value) {
        audioElRef.value.pause();
        audioElRef.value.currentTime = 0;
    }
    drawPreviewFrame();
}

function handleSeek(event: Event): void {
    const val = Number((event.target as HTMLInputElement).value);
    playheadMs.value = val;
    if (audioElRef.value && audioUrl.value) {
        audioElRef.value.currentTime = val / 1000;
    }
    drawPreviewFrame();
}

async function pollJob(uuid: string): Promise<Record<string, unknown> | null> {
    for (let i = 0; i < 600; i++) {
        const job = await api.getJob(uuid);
        if (job.status === 'running' && job.result && typeof job.result.progress_text === 'string') {
            progressText.value = job.result.progress_text;
        }
        if (job.status === 'succeeded') {
            return job.result;
        }
        if (job.status === 'failed') {
            throw new Error(job.error_message || 'Proses Podcast AI gagal.');
        }
        await new Promise((r) => setTimeout(r, 1500));
    }
    throw new Error('Waktu tunggu melebihi batas.');
}

async function handleGenerateScript(): Promise<void> {
    if (!idea.value.trim() || busy.value !== null) return;
    busy.value = 'script';
    progressText.value = 'Menulis dialog 2 karakter + prompt storyboard & kamera...';
    statusNotice.value = null;
    errorMessage.value = null;
    try {
        const { job } = await api.generatePodcastScript(props.project.uuid, {
            idea: idea.value.trim(),
            duration_minutes: Math.max(0.5, Math.min(15, Number(durationMinutes.value) || 3)),
            language_code: languageCode.value,
            podcast_style: state.value.podcast_style,
            host_name: state.value.host_name.trim() || 'Dimas',
            guest_name: state.value.guest_name.trim() || 'Nadia',
            tone: state.value.tone.trim() || undefined,
        });
        const res = await pollJob(job.uuid);
        if (res && typeof res.title === 'string' && res.title.trim()) {
            title.value = res.title;
        }
        if (res && Array.isArray(res.turns)) {
            state.value.turns = res.turns as PodcastTurn[];
        }
        loadedMediaUrls.clear();
        previewMediaCache.clear();
        syncPreviewMedia();
        resetPreview();
        statusNotice.value = 'Naskah dialog & shot storyboard berurutan berhasil dibuat!';
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        busy.value = null;
        progressText.value = null;
    }
}

async function handleAddHarakatAll(): Promise<void> {
    if (!hasArabicAnyTurn.value || busy.value !== null) return;
    busy.value = 'harakat';
    statusNotice.value = null;
    errorMessage.value = null;
    try {
        for (const turn of state.value.turns) {
            if (hasArabic(turn.text)) {
                const res = await api.vocalizeArabicText(turn.text);
                if (res.vocalized_text) {
                    turn.text = res.vocalized_text;
                }
            }
        }
        recalculateTurnTimings();
        statusNotice.value = 'Harakat Arab (Tashkeel) selesai diterapkan pada dialog.';
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        busy.value = null;
    }
}

async function handleSaveState(silent = false): Promise<void> {
    if (busy.value !== null) return;
    busy.value = 'save';
    errorMessage.value = null;
    if (!silent) statusNotice.value = null;
    try {
        const res = await api.savePodcastState(props.project.uuid, {
            title: title.value.trim() || props.project.title,
            aspect_ratio: aspectRatio.value,
            state: state.value as unknown as Record<string, unknown>,
        });
        if (!silent) {
            statusNotice.value = res.message || 'Pengaturan tersimpan.';
        }
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        busy.value = null;
    }
}

async function handleMasterRefAction(
    role: 'host' | 'guest' | 'studio',
    mode: 'upload' | 'generate' | 'clear',
    event?: Event,
): Promise<void> {
    if (busy.value !== null) return;
    let file: File | undefined;
    if (mode === 'upload') {
        const input = event?.target as HTMLInputElement | undefined;
        file = input?.files?.[0];
        if (!file) return;
    }

    busy.value = 'storyboard';
    progressText.value = mode === 'generate' ? `Membuat gambar referensi master ${role.toUpperCase()}...` : null;
    errorMessage.value = null;
    statusNotice.value = null;

    try {
        await api.savePodcastState(props.project.uuid, {
            title: title.value.trim() || props.project.title,
            aspect_ratio: aspectRatio.value,
            state: state.value as unknown as Record<string, unknown>,
        });
        const dna = role === 'host' ? state.value.host_dna : role === 'guest' ? state.value.guest_dna : state.value.studio_dna;
        const res = await api.handlePodcastMasterRef(props.project.uuid, role, mode, file, dna);

        if (role === 'host') {
            state.value.host_ref_asset_uuid = res.asset_uuid;
            state.value.host_ref_url = res.url;
        } else if (role === 'guest') {
            state.value.guest_ref_asset_uuid = res.asset_uuid;
            state.value.guest_ref_url = res.url;
        } else {
            state.value.studio_ref_asset_uuid = res.asset_uuid;
            state.value.studio_ref_url = res.url;
        }
        statusNotice.value = mode === 'clear' ? `Referensi ${role} dihapus.` : `Referensi master ${role} siap!`;
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        busy.value = null;
        progressText.value = null;
    }
}

async function handleGenerateTurnImage(index: number): Promise<void> {
    if (busy.value !== null) return;
    const turn = state.value.turns[index];
    if (!turn) return;

    busy.value = 'storyboard';
    activeTurnBusy.value = index;
    errorMessage.value = null;
    try {
        await api.savePodcastState(props.project.uuid, {
            title: title.value.trim() || props.project.title,
            aspect_ratio: aspectRatio.value,
            state: state.value as unknown as Record<string, unknown>,
        });
        const res = await api.generatePodcastTurnImage(props.project.uuid, index, turn.image_prompt);
        turn.image_asset_uuid = res.asset_uuid;
        turn.image_url = res.image_url;
        turn.image_prompt = res.image_prompt;
        syncPreviewMedia();
        statusNotice.value = `Gambar keyframe Shot #${index + 1} berhasil dibuat (Cloudflare gratis)!`;
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        busy.value = null;
        activeTurnBusy.value = null;
    }
}

async function handleGenerateAllKeyframes(): Promise<void> {
    if (busy.value !== null || state.value.turns.length === 0) return;
    busy.value = 'storyboard';
    errorMessage.value = null;
    statusNotice.value = null;
    try {
        await api.savePodcastState(props.project.uuid, {
            title: title.value.trim() || props.project.title,
            aspect_ratio: aspectRatio.value,
            state: state.value as unknown as Record<string, unknown>,
        });

        let generated = 0;
        for (let i = 0; i < state.value.turns.length; i++) {
            if (state.value.turns[i].image_url) continue;
            activeTurnBusy.value = i;
            progressText.value = `Membuat keyframe Shot #${i + 1} dari ${state.value.turns.length} via Cloudflare...`;
            const res = await api.generatePodcastTurnImage(props.project.uuid, i, state.value.turns[i].image_prompt);
            state.value.turns[i].image_asset_uuid = res.asset_uuid;
            state.value.turns[i].image_url = res.image_url;
            state.value.turns[i].image_prompt = res.image_prompt;
            generated++;
        }
        syncPreviewMedia();
        statusNotice.value = generated > 0 ? `${generated} gambar keyframe berhasil dibuat!` : 'Semua shot sudah memiliki gambar.';
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        busy.value = null;
        activeTurnBusy.value = null;
        progressText.value = null;
    }
}

async function handleUploadTurnMedia(index: number, event: Event): Promise<void> {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    if (!file || busy.value !== null) return;

    busy.value = 'storyboard';
    activeTurnBusy.value = index;
    errorMessage.value = null;
    try {
        const res = await api.uploadPodcastTurnMedia(props.project.uuid, index, file);
        const turn = state.value.turns[index];
        if (turn) {
            if (res.is_video) {
                turn.video_asset_uuid = res.asset_uuid;
                turn.video_url = res.url;
            } else {
                turn.image_asset_uuid = res.asset_uuid;
                turn.image_url = res.url;
            }
            syncPreviewMedia();
            statusNotice.value = `${res.is_video ? 'Video Flow' : 'Gambar'} terpasang pada Shot #${index + 1}.`;
        }
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        busy.value = null;
        activeTurnBusy.value = null;
        input.value = '';
    }
}

async function handleBatchUploadVideos(event: Event): Promise<void> {
    const input = event.target as HTMLInputElement;
    const files = Array.from(input.files || []).sort((a, b) =>
        a.name.localeCompare(b.name, undefined, { numeric: true, sensitivity: 'base' }),
    );
    if (files.length === 0 || busy.value !== null) return;

    busy.value = 'storyboard';
    errorMessage.value = null;
    try {
        const limit = Math.min(files.length, state.value.turns.length);
        for (let i = 0; i < limit; i++) {
            activeTurnBusy.value = i;
            progressText.value = `Mengunggah klip ${i + 1} dari ${limit} (${files[i].name})...`;
            const res = await api.uploadPodcastTurnMedia(props.project.uuid, i, files[i]);
            if (res.is_video) {
                state.value.turns[i].video_asset_uuid = res.asset_uuid;
                state.value.turns[i].video_url = res.url;
            } else {
                state.value.turns[i].image_asset_uuid = res.asset_uuid;
                state.value.turns[i].image_url = res.url;
            }
        }
        syncPreviewMedia();
        statusNotice.value = `${limit} klip hasil Google Flow berhasil dipasang berurutan ke Shot #1–#${limit}!`;
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        busy.value = null;
        activeTurnBusy.value = null;
        progressText.value = null;
        input.value = '';
    }
}

async function copyPrompt(prompt?: string): Promise<void> {
    if (!prompt) return;
    await navigator.clipboard.writeText(prompt);
    statusNotice.value = 'Prompt Veo/Flow disalin ke clipboard!';
}

async function handleSendToExtension(openExtModalIfMissing: () => void): Promise<void> {
    errorMessage.value = null;
    try {
        await api.savePodcastState(props.project.uuid, {
            title: title.value.trim() || props.project.title,
            aspect_ratio: aspectRatio.value,
            state: state.value as unknown as Record<string, unknown>,
        });
        const packet = await api.getPodcastFlowPacket(props.project.uuid);
        const hasExt = extensionDetected.value || Boolean(document.documentElement?.dataset?.sinemaFlowExt);

        window.postMessage({ source: 'sinema-studio', type: 'FLOW_QUEUE_PACKET', packet }, '*');

        if (hasExt) {
            statusNotice.value = 'Paket JSON antrian Shot berhasil dikirim ke Chrome Extension Sinema Flow Companion!';
        } else {
            openExtModalIfMissing();
            statusNotice.value = 'Extension belum terpasang di Chrome — silakan Download & Pasang dari jendela panduan (atau Unduh Paket JSON).';
        }
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    }
}

async function handleDownloadJsonPacket(): Promise<void> {
    errorMessage.value = null;
    try {
        await api.savePodcastState(props.project.uuid, {
            title: title.value.trim() || props.project.title,
            aspect_ratio: aspectRatio.value,
            state: state.value as unknown as Record<string, unknown>,
        });
        const packet = await api.getPodcastFlowPacket(props.project.uuid);
        const blob = new Blob([JSON.stringify(packet, null, 2)], { type: 'application/json' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = `${safeFilename(title.value || 'podcast_flow', 'podcast_flow')}_flow.json`;
        a.click();
        setTimeout(() => URL.revokeObjectURL(url), 5000);
        statusNotice.value = 'File JSON antrian Google Flow berhasil diunduh!';
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    }
}

async function handleGenerateAudio(): Promise<void> {
    const cleanTurns = state.value.turns
        .map((t) => ({
            speaker: t.speaker,
            emotion: t.emotion || 'santai',
            camera_angle: t.camera_angle || (t.speaker === 'host' ? 'mcu_host' : 'mcu_guest'),
            image_prompt: t.image_prompt || '',
            flow_prompt: t.flow_prompt || '',
            image_asset_uuid: t.image_asset_uuid ?? null,
            video_asset_uuid: t.video_asset_uuid ?? null,
            text: t.text.trim(),
        }))
        .filter((t) => t.text.length >= 2);

    if (cleanTurns.length === 0 || !state.value.host_voice_id || !state.value.guest_voice_id || busy.value !== null) {
        errorMessage.value = 'Pastikan dialog dan kedua suara karakter sudah terisi.';
        return;
    }

    busy.value = 'audio';
    progressText.value = 'Menyiapkan sintesis 2 suara...';
    statusNotice.value = null;
    errorMessage.value = null;

    try {
        await api.savePodcastState(props.project.uuid, {
            title: title.value.trim() || props.project.title,
            aspect_ratio: aspectRatio.value,
            state: state.value as unknown as Record<string, unknown>,
        });

        const { job } = await api.generatePodcastAudio(props.project.uuid, {
            turns: cleanTurns,
            host_voice_id: state.value.host_voice_id,
            guest_voice_id: state.value.guest_voice_id,
            host_name: state.value.host_name.trim() || 'Dimas',
            guest_name: state.value.guest_name.trim() || 'Nadia',
        });

        const res = await pollJob(job.uuid);
        if (res && typeof res.audio_url === 'string') {
            audioUrl.value = res.audio_url;
        }
        if (res && typeof res.duration_ms === 'number') {
            audioDurationMs.value = res.duration_ms;
        }
        if (res && Array.isArray(res.turns)) {
            const oldUrls = state.value.turns.map((t) => ({
                image_url: t.image_url,
                video_url: t.video_url,
            }));
            state.value.turns = (res.turns as PodcastTurn[]).map((t, idx) => ({
                ...t,
                image_url: oldUrls[idx]?.image_url ?? null,
                video_url: oldUrls[idx]?.video_url ?? null,
            }));
        }
        resetPreview();
        statusNotice.value = 'Audio podcast 2 suara (.WAV) selesai & sinkronisasi waktu dialog diperbarui!';
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        busy.value = null;
        progressText.value = null;
    }
}

async function handleDownloadWav(): Promise<void> {
    if (!audioUrl.value || busy.value !== null) return;
    busy.value = 'download';
    errorMessage.value = null;
    try {
        await downloadFileFromUrl(audioUrl.value, `${safeFilename(title.value || 'podcast_ai', 'podcast_ai')}.wav`);
    } catch (err) {
        errorMessage.value = err instanceof Error ? err.message : 'Gagal mengunduh file audio .WAV.';
    } finally {
        busy.value = null;
    }
}

async function handleRenderMp4(): Promise<void> {
    if (state.value.turns.length === 0 || busy.value !== null) return;
    busy.value = 'render';
    renderPercent.value = 0;
    statusNotice.value = null;
    errorMessage.value = null;

    try {
        const authRes = await api.authorizeRender(props.project.uuid);
        if (!authRes.allowed || !authRes.authorize_token) {
            throw new Error('Kuota render gratis hari ini habis dan saldo kredit tidak mencukupi.');
        }

        const { renderPodcastToMp4 } = await import('@/render/engine');
        const blob = await renderPodcastToMp4({
            state: state.value,
            title: title.value || props.project.title,
            aspectRatio: aspectRatio.value,
            audioUrl: audioUrl.value,
            audioDurationMs: audioDurationMs.value,
            onProgress: (p) => {
                renderPercent.value = p.percent;
            },
        });

        const completeRes = await api.completeRender({
            authorize_token: authRes.authorize_token,
            output_aspect: aspectRatio.value,
            duration_ms: totalDurationMs.value,
        });
        if (typeof completeRes.free_left === 'number') {
            freeRendersLeft.value = completeRes.free_left;
        }

        const dlUrl = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = dlUrl;
        a.download = `${safeFilename(title.value || 'podcast_ai', 'podcast_ai')}.mp4`;
        a.click();
        setTimeout(() => URL.revokeObjectURL(dlUrl), 10000);

        statusNotice.value = 'Video Podcast (.MP4) selesai dirender dan diunduh!';
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : 'Render MP4 gagal.');
    } finally {
        busy.value = null;
        renderPercent.value = 0;
    }
}

watch(
    [state, title, aspectRatio],
    async () => {
        await nextTick();
        syncPreviewMedia();
        drawPreviewFrame();
    },
    { deep: true },
);

onMounted(async () => {
    window.addEventListener('message', (event) => {
        if (event.data?.source === 'sinema-flow-companion' && event.data?.type === 'PONG_EXTENSION') {
            extensionDetected.value = true;
        }
    });
    if (document.documentElement?.dataset?.sinemaFlowExt) {
        extensionDetected.value = true;
    } else {
        window.postMessage({ source: 'sinema-studio', type: 'PING_EXTENSION' }, '*');
    }

    await catalogStore.ensureLoaded();
    if (!state.value.host_voice_id && voices.value.length > 0) {
        state.value.host_voice_id = (voices.value.find((v) => v.slug === 'dimas') ?? voices.value[0]).id;
    }
    if (!state.value.guest_voice_id && voices.value.length > 0) {
        state.value.guest_voice_id = (voices.value.find((v) => v.slug === 'nadia') ?? voices.value[0]).id;
    }
    await nextTick();
    syncPreviewMedia();
    drawPreviewFrame();
});

onBeforeUnmount(() => {
    cancelAnimationFrame(rafId);
    previewVideoEls.forEach((v) => {
        v.pause();
        v.removeAttribute('src');
    });
});
</script>

<template>
    <Head :title="`Podcast Studio — ${title || project.title}`" />
    <AppLayout v-slot="{ openExtensionModal }">
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
            <div>
                <Link href="/dashboard" class="text-xs text-amber-400 hover:underline">
                    {{ t('motion.back_dashboard') }}
                </Link>
                <div class="mt-1 flex flex-wrap items-center gap-2">
                    <input
                        v-model="title"
                        type="text"
                        maxlength="200"
                        class="rounded-lg border border-transparent bg-transparent px-1.5 py-0.5 text-lg font-bold text-slate-100 hover:border-slate-700 focus:border-amber-400 focus:bg-slate-900 focus:outline-none"
                    />
                </div>
                <p class="mt-0.5 text-xs text-slate-400">
                    Studio Podcast AI 2 Karakter — Animasi 2D atau Storyboard Gambar + Extension Google Flow Gratis.
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <button
                    type="button"
                    class="rounded-full border border-amber-400/40 bg-amber-400/10 px-3 py-1 text-xs font-semibold text-amber-300 hover:bg-amber-400/20"
                    @click="openExtensionModal"
                >
                    {{ extensionDetected ? '🧩 Extension Flow Aktif ✓' : '🧩 Pasang Extension Flow' }}
                </button>
                <span class="rounded-full border border-emerald-500/30 bg-emerald-500/10 px-3 py-1 text-xs font-semibold text-emerald-300">
                    Sisa render gratis hari ini: {{ freeRendersLeft }}×
                </span>
            </div>
        </div>

        <!-- Mode Visual Switcher -->
        <div class="mb-5 flex flex-wrap items-center gap-2 rounded-2xl border border-slate-800 bg-slate-900/70 p-2.5">
            <span class="px-2 text-xs font-semibold text-slate-400">Mode Visual:</span>
            <button
                type="button"
                class="rounded-xl px-3.5 py-1.5 text-xs font-bold transition"
                :class="
                    state.visual_mode === '2d_avatar'
                        ? 'bg-amber-400 text-slate-950'
                        : 'border border-slate-700 bg-slate-950 text-slate-300 hover:bg-slate-800'
                "
                @click="state.visual_mode = '2d_avatar'"
            >
                🎨 Animasi 2D Studio
            </button>
            <button
                type="button"
                class="rounded-xl px-3.5 py-1.5 text-xs font-bold transition"
                :class="
                    state.visual_mode === 'storyboard'
                        ? 'bg-amber-400 text-slate-950'
                        : 'border border-slate-700 bg-slate-950 text-slate-300 hover:bg-slate-800'
                "
                @click="state.visual_mode = 'storyboard'"
            >
                🎬 Sinematik Storyboard &amp; Google Flow (Gambar / Klip Video)
            </button>
        </div>

        <div v-if="errorMessage" class="mb-4 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-xs text-rose-300">
            {{ errorMessage }}
        </div>
        <div v-if="statusNotice" class="mb-4 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-xs text-emerald-300">
            {{ statusNotice }}
        </div>

        <div class="grid gap-6 lg:grid-cols-12">
            <!-- PANEL KIRI -->
            <section class="min-w-0 space-y-4 lg:col-span-7">
                <!-- 1. Generator Naskah Dialog -->
                <div class="space-y-3 rounded-2xl border border-slate-800 bg-slate-900/70 p-5">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 class="text-xs font-bold tracking-wider text-amber-300 uppercase">
                            1. Topik &amp; Generator Dialog AI
                        </h2>
                        <select
                            v-model="languageCode"
                            class="rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1 text-xs text-slate-200"
                        >
                            <option v-for="lang in languages" :key="lang.code" :value="lang.code">
                                {{ lang.native_name }} ({{ lang.name }})
                            </option>
                        </select>
                    </div>

                    <textarea
                        v-model="idea"
                        rows="2"
                        placeholder="Contoh: Cara konsisten sholat tahajud dan subuh berjamaah (otomatis menghasilkan dialog + prompt gambar/Veo tiap shot)"
                        class="w-full rounded-xl border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-slate-100 placeholder:text-slate-500"
                    />

                    <div class="grid gap-3 sm:grid-cols-12">
                        <div class="sm:col-span-6">
                            <label class="mb-1 block text-[11px] text-slate-400">Gaya Format Podcast</label>
                            <select
                                v-model="state.podcast_style"
                                class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-xs text-slate-100"
                            >
                                <option value="ngobrol_santai">Obrolan Santai (2 Sahabat)</option>
                                <option value="tanya_jawab">Tanya-Jawab / Wawancara</option>
                                <option value="debat_seru">Diskusi / Debat Sehat</option>
                                <option value="kajian_islami">Kajian Islami &amp; Hikmah</option>
                                <option value="storytelling_duo">Storytelling 2 Karakter</option>
                            </select>
                        </div>
                        <div class="sm:col-span-6">
                            <label class="mb-1 block text-[11px] text-slate-400">Durasi Target</label>
                            <div class="flex flex-wrap items-center gap-1.5">
                                <button
                                    v-for="m in durationPresets"
                                    :key="m"
                                    type="button"
                                    class="rounded-md border px-2 py-1 text-[11px] font-semibold"
                                    :class="
                                        Number(durationMinutes) === m
                                            ? 'border-amber-400 bg-amber-400/15 text-amber-300'
                                            : 'border-slate-700 text-slate-300'
                                    "
                                    @click="durationMinutes = m"
                                >
                                    {{ m }}m
                                </button>
                                <input
                                    v-model.number="durationMinutes"
                                    type="number"
                                    min="0.5"
                                    max="15"
                                    step="0.5"
                                    class="w-16 rounded-md border border-slate-700 bg-slate-950 px-2 py-1 text-xs text-slate-100"
                                />
                            </div>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <input
                            v-model="state.tone"
                            type="text"
                            placeholder="Catatan gaya opsional (mis. humor ringan, campur ID + EN + hadits Arab berharakat)"
                            class="min-w-[220px] flex-1 rounded-lg border border-slate-700 bg-slate-950 px-3 py-1.5 text-xs text-slate-100 placeholder:text-slate-500"
                        />
                        <button
                            type="button"
                            :disabled="busy !== null || !idea.trim()"
                            class="rounded-xl bg-amber-400 px-4 py-2 text-xs font-bold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                            @click="handleGenerateScript"
                        >
                            {{ busy === 'script' ? 'Menulis Dialog...' : 'Buat Naskah Dialog AI' }}
                        </button>
                    </div>
                </div>

                <!-- 2. Pengaturan 2 Karakter (Suara & Avatar) -->
                <div class="grid gap-4 sm:grid-cols-2">
                    <!-- HOST -->
                    <div class="space-y-2.5 rounded-2xl border border-slate-800 bg-slate-900/70 p-4">
                        <div class="flex items-center justify-between">
                            <span class="text-xs font-bold uppercase" :style="{ color: state.host_color }">
                                Karakter 1 • HOST
                            </span>
                            <div class="flex gap-1">
                                <button
                                    v-for="c in colorSwatches"
                                    :key="c"
                                    type="button"
                                    class="h-4 w-4 rounded-full border"
                                    :class="state.host_color === c ? 'border-white scale-110' : 'border-transparent opacity-60'"
                                    :style="{ backgroundColor: c }"
                                    @click="state.host_color = c"
                                />
                            </div>
                        </div>
                        <div>
                            <label class="mb-1 block text-[11px] text-slate-400">Nama Host</label>
                            <input
                                v-model="state.host_name"
                                type="text"
                                maxlength="40"
                                class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-xs text-slate-100"
                            />
                        </div>
                        <div v-if="state.visual_mode === '2d_avatar'">
                            <label class="mb-1 block text-[11px] text-slate-400">Avatar Visual Host</label>
                            <select
                                v-model="state.host_avatar"
                                class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-xs text-slate-100"
                            >
                                <option v-for="av in PODCAST_AVATARS" :key="av.id" :value="av.id">{{ av.label }}</option>
                            </select>
                        </div>
                        <div>
                            <label class="mb-1 block text-[11px] text-slate-400">Suara TTS Host</label>
                            <select
                                v-model="state.host_voice_id"
                                class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-xs text-slate-100"
                            >
                                <optgroup v-if="javaneseVoices.length" label="Bahasa Jawa (Dewasa &amp; Anak)">
                                    <option v-for="v in javaneseVoices" :key="v.id" :value="v.id">{{ v.display_name }} • {{ v.persona }}</option>
                                </optgroup>
                                <optgroup v-if="arabicVoices.length" label="Bahasa Arab &amp; Murottal">
                                    <option v-for="v in arabicVoices" :key="v.id" :value="v.id">{{ v.display_name }} • {{ v.persona }}</option>
                                </optgroup>
                                <optgroup label="Rekomendasi Utama">
                                    <option v-for="v in recommendedVoices" :key="v.id" :value="v.id">{{ v.display_name }} • {{ v.persona }}</option>
                                </optgroup>
                                <optgroup label="Anak-Anak">
                                    <option v-for="v in kidsVoices" :key="v.id" :value="v.id">{{ v.display_name }} • {{ v.persona }}</option>
                                </optgroup>
                                <optgroup label="Lainnya">
                                    <option v-for="v in otherVoices" :key="v.id" :value="v.id">{{ v.display_name }} • {{ v.persona }}</option>
                                </optgroup>
                            </select>
                        </div>
                    </div>

                    <!-- TAMU -->
                    <div class="space-y-2.5 rounded-2xl border border-slate-800 bg-slate-900/70 p-4">
                        <div class="flex items-center justify-between">
                            <span class="text-xs font-bold uppercase" :style="{ color: state.guest_color }">
                                Karakter 2 • TAMU
                            </span>
                            <div class="flex gap-1">
                                <button
                                    v-for="c in colorSwatches"
                                    :key="c"
                                    type="button"
                                    class="h-4 w-4 rounded-full border"
                                    :class="state.guest_color === c ? 'border-white scale-110' : 'border-transparent opacity-60'"
                                    :style="{ backgroundColor: c }"
                                    @click="state.guest_color = c"
                                />
                            </div>
                        </div>
                        <div>
                            <label class="mb-1 block text-[11px] text-slate-400">Nama Tamu / Co-Host</label>
                            <input
                                v-model="state.guest_name"
                                type="text"
                                maxlength="40"
                                class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-xs text-slate-100"
                            />
                        </div>
                        <div v-if="state.visual_mode === '2d_avatar'">
                            <label class="mb-1 block text-[11px] text-slate-400">Avatar Visual Tamu</label>
                            <select
                                v-model="state.guest_avatar"
                                class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-xs text-slate-100"
                            >
                                <option v-for="av in PODCAST_AVATARS" :key="av.id" :value="av.id">{{ av.label }}</option>
                            </select>
                        </div>
                        <div>
                            <label class="mb-1 block text-[11px] text-slate-400">Suara TTS Tamu</label>
                            <select
                                v-model="state.guest_voice_id"
                                class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-xs text-slate-100"
                            >
                                <optgroup v-if="javaneseVoices.length" label="Bahasa Jawa (Dewasa &amp; Anak)">
                                    <option v-for="v in javaneseVoices" :key="v.id" :value="v.id">{{ v.display_name }} • {{ v.persona }}</option>
                                </optgroup>
                                <optgroup v-if="arabicVoices.length" label="Bahasa Arab &amp; Murottal">
                                    <option v-for="v in arabicVoices" :key="v.id" :value="v.id">{{ v.display_name }} • {{ v.persona }}</option>
                                </optgroup>
                                <optgroup label="Rekomendasi Utama">
                                    <option v-for="v in recommendedVoices" :key="v.id" :value="v.id">{{ v.display_name }} • {{ v.persona }}</option>
                                </optgroup>
                                <optgroup label="Anak-Anak">
                                    <option v-for="v in kidsVoices" :key="v.id" :value="v.id">{{ v.display_name }} • {{ v.persona }}</option>
                                </optgroup>
                                <optgroup label="Lainnya">
                                    <option v-for="v in otherVoices" :key="v.id" :value="v.id">{{ v.display_name }} • {{ v.persona }}</option>
                                </optgroup>
                            </select>
                        </div>
                    </div>
                </div>

                <!-- DUAL CHARACTER LOCK & STUDIO DNA (Mode Storyboard) -->
                <div v-if="state.visual_mode === 'storyboard'" class="space-y-3 rounded-2xl border border-amber-400/25 bg-slate-900/75 p-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 class="text-xs font-bold tracking-wider text-amber-300 uppercase">
                            Kunci Konsistensi Karakter &amp; Ruang Studio (Ingredients Flow)
                        </h2>
                        <span class="text-[11px] text-slate-400">Dikirim otomatis ke semua prompt gambar &amp; Veo Flow</span>
                    </div>

                    <div class="grid gap-3 md:grid-cols-3">
                        <div class="space-y-1.5 rounded-xl border border-slate-800 bg-slate-950/70 p-2.5 text-[11px]">
                            <div class="flex items-center justify-between font-bold text-amber-300">
                                <span>Ref Master Host</span>
                                <button v-if="state.host_ref_url" type="button" class="text-rose-400" @click="handleMasterRefAction('host', 'clear')">Hapus</button>
                            </div>
                            <img v-if="state.host_ref_url" :src="state.host_ref_url" alt="Ref Host" class="h-24 w-full rounded-lg object-cover" />
                            <textarea v-model="state.host_dna" rows="2" placeholder="DNA fisik & baju Host (English)" class="w-full rounded-lg border border-slate-800 bg-slate-900 p-1.5 text-[11px] text-slate-200" />
                            <div class="flex gap-1">
                                <button type="button" :disabled="busy !== null" class="flex-1 rounded-md bg-amber-400/15 py-1 font-semibold text-amber-300 hover:bg-amber-400/25" @click="handleMasterRefAction('host', 'generate')">Generate FLUX</button>
                                <label class="flex-1 cursor-pointer rounded-md border border-slate-700 py-1 text-center font-semibold text-slate-300 hover:bg-slate-800">
                                    Upload
                                    <input type="file" accept="image/*" class="hidden" @change="(e) => handleMasterRefAction('host', 'upload', e)" />
                                </label>
                            </div>
                        </div>

                        <div class="space-y-1.5 rounded-xl border border-slate-800 bg-slate-950/70 p-2.5 text-[11px]">
                            <div class="flex items-center justify-between font-bold text-sky-300">
                                <span>Ref Master Tamu</span>
                                <button v-if="state.guest_ref_url" type="button" class="text-rose-400" @click="handleMasterRefAction('guest', 'clear')">Hapus</button>
                            </div>
                            <img v-if="state.guest_ref_url" :src="state.guest_ref_url" alt="Ref Tamu" class="h-24 w-full rounded-lg object-cover" />
                            <textarea v-model="state.guest_dna" rows="2" placeholder="DNA fisik & baju Tamu (English)" class="w-full rounded-lg border border-slate-800 bg-slate-900 p-1.5 text-[11px] text-slate-200" />
                            <div class="flex gap-1">
                                <button type="button" :disabled="busy !== null" class="flex-1 rounded-md bg-sky-400/15 py-1 font-semibold text-sky-300 hover:bg-sky-400/25" @click="handleMasterRefAction('guest', 'generate')">Generate FLUX</button>
                                <label class="flex-1 cursor-pointer rounded-md border border-slate-700 py-1 text-center font-semibold text-slate-300 hover:bg-slate-800">
                                    Upload
                                    <input type="file" accept="image/*" class="hidden" @change="(e) => handleMasterRefAction('guest', 'upload', e)" />
                                </label>
                            </div>
                        </div>

                        <div class="space-y-1.5 rounded-xl border border-slate-800 bg-slate-950/70 p-2.5 text-[11px]">
                            <div class="flex items-center justify-between font-bold text-emerald-300">
                                <span>Ref Set Studio</span>
                                <button v-if="state.studio_ref_url" type="button" class="text-rose-400" @click="handleMasterRefAction('studio', 'clear')">Hapus</button>
                            </div>
                            <img v-if="state.studio_ref_url" :src="state.studio_ref_url" alt="Ref Studio" class="h-24 w-full rounded-lg object-cover" />
                            <textarea v-model="state.studio_dna" rows="2" placeholder="DNA meja, mic & pencahayaan studio" class="w-full rounded-lg border border-slate-800 bg-slate-900 p-1.5 text-[11px] text-slate-200" />
                            <div class="flex gap-1">
                                <button type="button" :disabled="busy !== null" class="flex-1 rounded-md bg-emerald-400/15 py-1 font-semibold text-emerald-300 hover:bg-emerald-400/25" @click="handleMasterRefAction('studio', 'generate')">Generate FLUX</button>
                                <label class="flex-1 cursor-pointer rounded-md border border-slate-700 py-1 text-center font-semibold text-slate-300 hover:bg-slate-800">
                                    Upload
                                    <input type="file" accept="image/*" class="hidden" @change="(e) => handleMasterRefAction('studio', 'upload', e)" />
                                </label>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- 3. Editor Baris Dialog / Shot Storyboard -->
                <div class="space-y-3 rounded-2xl border border-slate-800 bg-slate-900/70 p-5">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h2 class="text-xs font-bold tracking-wider text-slate-200 uppercase">
                                2. Naskah Dialog &amp; Shot ({{ state.turns.length }} · {{ totalWords }} Kata · ±{{ formatDurationMs(totalDurationMs) }})
                            </h2>
                            <p class="text-[11px] text-slate-400">Klik badge nama untuk menukar Host ↔ Tamu.</p>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <button
                                v-if="hasArabicAnyTurn"
                                type="button"
                                :disabled="busy !== null"
                                class="rounded-lg border border-emerald-500/40 bg-emerald-500/15 px-2.5 py-1 text-[11px] font-semibold text-emerald-300 hover:bg-emerald-500/25 disabled:opacity-50"
                                @click="handleAddHarakatAll"
                            >
                                {{ busy === 'harakat' ? 'Memberi Harakat...' : 'Beri Harakat Arab (Tashkeel)' }}
                            </button>
                            <button
                                type="button"
                                class="rounded-lg border border-amber-400/40 bg-amber-400/15 px-3 py-1 text-xs font-semibold text-amber-300 hover:bg-amber-400/25"
                                @click="addTurn()"
                            >
                                + Tambah Giliran
                            </button>
                        </div>
                    </div>

                    <div v-if="state.turns.length === 0" class="rounded-xl border border-dashed border-slate-700 p-6 text-center text-xs text-slate-400">
                        Belum ada baris dialog. Isi topik di atas lalu klik <strong>Buat Naskah Dialog AI</strong>.
                    </div>

                    <div v-else class="max-h-[560px] space-y-3 overflow-y-auto pr-1">
                        <div
                            v-for="(turn, idx) in state.turns"
                            :key="idx"
                            class="rounded-xl border border-slate-800 bg-slate-950/70 p-3"
                        >
                            <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span class="rounded bg-slate-800 px-1.5 py-0.5 font-mono text-[10px] font-bold text-slate-300">#{{ idx + 1 }}</span>
                                    <button
                                        type="button"
                                        class="rounded-full px-2.5 py-0.5 text-[11px] font-extrabold text-slate-950 transition hover:opacity-90"
                                        :style="{
                                            backgroundColor: turn.speaker === 'guest' ? state.guest_color : state.host_color,
                                        }"
                                        @click="toggleTurnSpeaker(idx)"
                                    >
                                        {{ turn.speaker === 'guest' ? `TAMU: ${state.guest_name}` : `HOST: ${state.host_name}` }}
                                    </button>
                                    <select
                                        v-model="turn.emotion"
                                        class="rounded-md border border-slate-700 bg-slate-900 px-2 py-0.5 text-[11px] text-slate-300"
                                    >
                                        <option v-for="em in emotionOptions" :key="em" :value="em">{{ em }}</option>
                                    </select>
                                    <select
                                        v-if="state.visual_mode === 'storyboard'"
                                        v-model="turn.camera_angle"
                                        class="rounded-md border border-slate-700 bg-slate-900 px-2 py-0.5 text-[11px] text-amber-200"
                                    >
                                        <option v-for="ang in PODCAST_CAMERA_ANGLES" :key="ang.id" :value="ang.id">
                                            {{ ang.label }}
                                        </option>
                                    </select>
                                    <span class="font-mono text-[10px] text-slate-500">
                                        {{ formatDurationMs(turn.start_ms) }}–{{ formatDurationMs(turn.end_ms) }}
                                    </span>
                                </div>
                                <div class="flex items-center gap-1 text-[11px]">
                                    <button type="button" :disabled="idx === 0" class="rounded border border-slate-700 px-1.5 py-0.5 text-slate-300 disabled:opacity-30" @click="moveTurn(idx, -1)">↑</button>
                                    <button type="button" :disabled="idx === state.turns.length - 1" class="rounded border border-slate-700 px-1.5 py-0.5 text-slate-300 disabled:opacity-30" @click="moveTurn(idx, 1)">↓</button>
                                    <button type="button" class="rounded border border-rose-500/40 px-1.5 py-0.5 text-rose-300 hover:bg-rose-500/15" @click="removeTurn(idx)">×</button>
                                </div>
                            </div>

                            <textarea
                                v-model="turn.text"
                                :dir="hasArabic(turn.text) ? 'auto' : 'ltr'"
                                rows="2"
                                placeholder="Tulis kalimat dialog di sini..."
                                class="w-full rounded-lg border border-slate-800 bg-slate-900 px-2.5 py-1.5 text-xs leading-relaxed text-slate-100"
                                @blur="recalculateTurnTimings"
                            />

                            <!-- Visual Keyframe / Flow Video Strip per Shot -->
                            <div v-if="state.visual_mode === 'storyboard'" class="mt-2.5 space-y-2 border-t border-slate-800/80 pt-2">
                                <div class="flex flex-wrap items-center gap-2.5">
                                    <div class="h-14 w-24 shrink-0 overflow-hidden rounded-lg border border-slate-800 bg-slate-900 flex items-center justify-center">
                                        <video v-if="turn.video_url" :src="turn.video_url" muted class="h-full w-full object-cover" />
                                        <img v-else-if="turn.image_url" :src="turn.image_url" :alt="`Shot ${idx + 1}`" class="h-full w-full object-cover" />
                                        <span v-else class="text-[10px] text-slate-500">Belum ada</span>
                                    </div>
                                    <div class="flex flex-wrap items-center gap-1.5 text-[11px]">
                                        <button
                                            type="button"
                                            :disabled="busy !== null"
                                            class="rounded-lg bg-amber-400/15 px-2.5 py-1 font-semibold text-amber-300 hover:bg-amber-400/25 disabled:opacity-50"
                                            @click="handleGenerateTurnImage(idx)"
                                        >
                                            {{ activeTurnBusy === idx ? 'Membuat...' : 'Generate Gambar (FLUX)' }}
                                        </button>
                                        <label class="cursor-pointer rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1 font-semibold text-slate-200 hover:bg-slate-800">
                                            Upload Gambar / Video Flow
                                            <input type="file" accept="image/*,video/mp4,video/webm" class="hidden" @change="(e) => handleUploadTurnMedia(idx, e)" />
                                        </label>
                                        <button
                                            type="button"
                                            class="rounded-lg border border-slate-700 px-2 py-1 text-slate-300 hover:bg-slate-800"
                                            @click="copyPrompt(turn.flow_prompt || turn.image_prompt)"
                                        >
                                            Copy Prompt Veo
                                        </button>
                                        <button
                                            type="button"
                                            class="rounded-lg border border-slate-800 px-2 py-1 text-slate-400 hover:text-slate-200"
                                            @click="expandedPromptTurn = expandedPromptTurn === idx ? null : idx"
                                        >
                                            {{ expandedPromptTurn === idx ? 'Tutup Prompt ▲' : 'Edit Prompt ▼' }}
                                        </button>
                                    </div>
                                </div>

                                <div v-if="expandedPromptTurn === idx" class="grid gap-2 rounded-lg border border-slate-800 bg-slate-900/70 p-2.5 text-[11px]">
                                    <div>
                                        <label class="mb-1 block font-semibold text-slate-400">Prompt Gambar (Keyframe FLUX)</label>
                                        <textarea v-model="turn.image_prompt" rows="2" class="w-full rounded border border-slate-700 bg-slate-950 p-1.5 text-slate-200" />
                                    </div>
                                    <div>
                                        <label class="mb-1 block font-semibold text-amber-300">Prompt Video (Veo / Google Flow)</label>
                                        <textarea v-model="turn.flow_prompt" rows="2" class="w-full rounded border border-slate-700 bg-slate-950 p-1.5 text-slate-200" />
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <!-- PANEL KANAN -->
            <section class="min-w-0 space-y-4 lg:col-span-5">
                <!-- Live Canvas Video Preview -->
                <div class="rounded-2xl border border-slate-800 bg-slate-900/70 p-4">
                    <div class="mb-2 flex items-center justify-between text-xs">
                        <span class="font-bold tracking-wider text-amber-300 uppercase">Pratinjau Video Podcast</span>
                        <span class="font-mono text-slate-400">
                            {{ formatDurationMs(playheadMs) }} / {{ formatDurationMs(totalDurationMs) }}
                        </span>
                    </div>

                    <div class="flex items-center justify-center overflow-hidden rounded-xl border border-slate-800 bg-slate-950 p-2">
                        <canvas
                            ref="canvasRef"
                            :width="previewDims.w"
                            :height="previewDims.h"
                            :class="
                                aspectRatio === '9:16'
                                    ? 'h-[380px] w-auto max-w-full rounded-lg'
                                    : 'w-full h-auto max-w-full rounded-lg'
                            "
                        />
                    </div>

                    <div class="mt-3 space-y-2">
                        <input
                            type="range"
                            min="0"
                            :max="totalDurationMs"
                            step="50"
                            :value="playheadMs"
                            class="w-full accent-amber-400"
                            @input="handleSeek"
                        />
                        <div class="flex flex-wrap items-center gap-2">
                            <button
                                type="button"
                                class="rounded-lg bg-amber-400 px-3.5 py-1.5 text-xs font-bold text-slate-950 hover:bg-amber-300"
                                @click="togglePlay"
                            >
                                {{ isPlaying ? '⏸ Jeda' : '▶ Putar Pratinjau' }}
                            </button>
                            <button
                                type="button"
                                class="rounded-lg border border-slate-700 px-3 py-1.5 text-xs text-slate-300 hover:bg-slate-800"
                                @click="resetPreview"
                            >
                                ↺ Ulang
                            </button>
                            <span v-if="!audioUrl" class="text-[11px] text-slate-400">
                                Pratinjau bisu hingga Audio Podcast digenerate.
                            </span>
                        </div>
                        <audio v-if="audioUrl" ref="audioElRef" :src="audioUrl" class="hidden" />
                    </div>
                </div>

                <!-- Panel Batch Storyboard & Google Flow Extension -->
                <div v-if="state.visual_mode === 'storyboard'" class="space-y-2.5 rounded-2xl border border-amber-400/30 bg-slate-900/75 p-4">
                    <div class="flex items-center justify-between">
                        <h3 class="text-xs font-bold tracking-wider text-amber-300 uppercase">
                            Integrasi Chrome Extension Google Flow
                        </h3>
                        <span class="text-[11px] text-slate-400">
                            {{ storyboardStats.withImage }}/{{ storyboardStats.total }} Gambar · {{ storyboardStats.withVideo }}/{{ storyboardStats.total }} Video
                        </span>
                    </div>

                    <button
                        type="button"
                        :disabled="busy !== null || state.turns.length === 0"
                        class="w-full rounded-xl border border-amber-400/40 bg-amber-400/15 py-2 text-xs font-bold text-amber-200 hover:bg-amber-400/25 disabled:opacity-50"
                        @click="handleGenerateAllKeyframes"
                    >
                        Generate Semua Gambar Keyframe (Cloudflare Gratis)
                    </button>

                    <div class="grid gap-2 sm:grid-cols-2">
                        <button
                            type="button"
                            :disabled="busy !== null || state.turns.length === 0"
                            class="rounded-xl bg-amber-400 px-3 py-2 text-xs font-bold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                            @click="handleSendToExtension(openExtensionModal)"
                        >
                            🧩 Kirim JSON ke Extension
                        </button>
                        <button
                            type="button"
                            :disabled="busy !== null || state.turns.length === 0"
                            class="rounded-xl border border-slate-700 bg-slate-950 px-3 py-2 text-xs font-semibold text-slate-200 hover:bg-slate-800 disabled:opacity-50"
                            @click="handleDownloadJsonPacket"
                        >
                            ⬇ Unduh Paket JSON (.json)
                        </button>
                    </div>

                    <label class="block cursor-pointer rounded-xl border border-dashed border-emerald-500/50 bg-emerald-500/10 px-3 py-2 text-center text-xs font-semibold text-emerald-200 hover:bg-emerald-500/20">
                        📤 Upload Batch Klip Video Hasil Google Flow (.mp4 urut)
                        <input type="file" multiple accept="video/mp4,video/webm,image/*" class="hidden" @change="handleBatchUploadVideos" />
                    </label>
                </div>

                <!-- Pengaturan Studio & Subtitle -->
                <div class="space-y-3 rounded-2xl border border-slate-800 bg-slate-900/70 p-4">
                    <h3 class="text-xs font-bold tracking-wider text-slate-200 uppercase">
                        Tema Studio &amp; Pengaturan Video
                    </h3>

                    <div class="grid gap-3 sm:grid-cols-2">
                        <div v-if="state.visual_mode === '2d_avatar'">
                            <label class="mb-1 block text-[11px] text-slate-400">Tema Latar Studio</label>
                            <select
                                v-model="state.backdrop_theme"
                                class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-xs text-slate-100"
                            >
                                <option v-for="th in PODCAST_THEMES" :key="th.id" :value="th.id">{{ th.label }}</option>
                            </select>
                        </div>
                        <div :class="state.visual_mode === 'storyboard' ? 'sm:col-span-2' : ''">
                            <label class="mb-1 block text-[11px] text-slate-400">Rasio Video</label>
                            <div class="flex gap-2">
                                <button
                                    type="button"
                                    class="flex-1 rounded-lg border px-2 py-1.5 text-xs font-semibold"
                                    :class="
                                        aspectRatio === '16:9'
                                            ? 'border-amber-400 bg-amber-400/15 text-amber-300'
                                            : 'border-slate-700 text-slate-300'
                                    "
                                    @click="aspectRatio = '16:9'"
                                >
                                    16:9
                                </button>
                                <button
                                    type="button"
                                    class="flex-1 rounded-lg border px-2 py-1.5 text-xs font-semibold"
                                    :class="
                                        aspectRatio === '9:16'
                                            ? 'border-amber-400 bg-amber-400/15 text-amber-300'
                                            : 'border-slate-700 text-slate-300'
                                    "
                                    @click="aspectRatio = '9:16'"
                                >
                                    9:16
                                </button>
                            </div>
                        </div>
                    </div>

                    <div class="flex flex-wrap gap-x-4 gap-y-2 text-xs text-slate-300">
                        <label class="flex items-center gap-1.5">
                            <input v-model="state.show_subtitle" type="checkbox" class="accent-amber-400" />
                            <span>Tampilkan Subtitle</span>
                        </label>
                        <label class="flex items-center gap-1.5">
                            <input v-model="state.subtitle_box" type="checkbox" class="accent-amber-400" />
                            <span>Kotak Latar Subtitle</span>
                        </label>
                        <label class="flex items-center gap-1.5">
                            <input v-model="state.show_speaker_badge" type="checkbox" class="accent-amber-400" />
                            <span>Badge Nama Pembicara</span>
                        </label>
                    </div>

                    <button
                        type="button"
                        :disabled="busy !== null"
                        class="w-full rounded-xl border border-slate-700 bg-slate-800 py-2 text-xs font-semibold text-slate-200 hover:bg-slate-700 disabled:opacity-50"
                        @click="handleSaveState(false)"
                    >
                        {{ busy === 'save' ? 'Menyimpan...' : 'Simpan Pengaturan & Dialog' }}
                    </button>
                </div>

                <!-- Produksi Audio 2 Suara & Render Video MP4 -->
                <div class="space-y-2.5 rounded-2xl border border-slate-800 bg-slate-900/70 p-4">
                    <h3 class="text-xs font-bold tracking-wider text-amber-300 uppercase">
                        3. Produksi Audio &amp; Render Video
                    </h3>

                    <p v-if="progressText" class="rounded-lg bg-amber-400/10 px-3 py-2 text-xs text-amber-200">
                        {{ progressText }}
                    </p>

                    <button
                        type="button"
                        :disabled="busy !== null || state.turns.length === 0"
                        class="w-full rounded-xl bg-amber-400 py-2.5 text-xs font-bold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                        @click="handleGenerateAudio"
                    >
                        {{ busy === 'audio' ? 'Menyintesis 2 Suara...' : '1. Generate Audio Podcast (.WAV)' }}
                    </button>

                    <div v-if="audioUrl" class="space-y-2 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3">
                        <audio :src="audioUrl" controls class="w-full" />
                        <button
                            type="button"
                            :disabled="busy !== null"
                            class="w-full rounded-lg border border-emerald-400/50 bg-emerald-500/20 py-1.5 text-xs font-bold text-emerald-200 hover:bg-emerald-500/30 disabled:opacity-50"
                            @click="handleDownloadWav"
                        >
                            {{ busy === 'download' ? 'Menyiapkan Unduhan...' : `Unduh Audio (${safeFilename(title || 'podcast_ai')}.wav)` }}
                        </button>
                    </div>

                    <button
                        type="button"
                        :disabled="busy !== null || state.turns.length === 0"
                        class="w-full rounded-xl bg-emerald-500 py-2.5 text-xs font-bold text-slate-950 hover:bg-emerald-400 disabled:opacity-50"
                        @click="handleRenderMp4"
                    >
                        {{ busy === 'render' ? `Merender Video MP4 (${renderPercent}%)...` : '2. Render & Unduh Video Podcast (.MP4)' }}
                    </button>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
