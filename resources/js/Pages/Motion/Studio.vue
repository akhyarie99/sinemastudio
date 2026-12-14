<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import AppLayout from '@/Layouts/AppLayout.vue';
import { api, extractApiError } from '@/lib/api';
import { downloadFileFromUrl, safeFilename } from '@/lib/download';
import { downloadFlowPacketFile, sendPacketToFlowExtension } from '@/lib/flowExtension';
import { getMotionRenderer } from '@/render/motion/renderers';
import {
    drawKineticKeywordAccentOverlay,
    resolveSceneStyleForFusion,
    resolveStoryPalette,
} from '@/render/motion/renderers/shared';
import {
    DEFAULT_KINETIC_CONFIG,
    DEFAULT_STICKMAN_CONFIG,
    KINETIC_THEME_PRESETS,
    STICKMAN_THEME_PRESETS,
    type KineticStyleConfig,
    type KineticThemeId,
    type MotionFusionMode,
    type MotionPlanData,
    type StickmanStyleConfig,
    type StickmanThemeId,
} from '@/render/motion/renderers/types';
import { validateAndFixMotionPlan } from '@/render/motion/validator';
import type { MotionBgmMood } from '@/render/motion/audioFx';
import { DEFAULT_SUBTITLE_STYLE, drawSubtitle, splitIntoSubtitleChunks, type SubtitleCanvasStyle } from '@/render/subtitles';
import { useAuthStore } from '@/stores/auth';
import { useCatalogStore } from '@/stores/catalog';

interface ProjectProp {
    uuid: string;
    title: string;
    language_code?: string;
    aspect_ratio: '9:16' | '16:9';
    voice_id: number | null;
    voice_style_note: string | null;
    render_settings: {
        motion_script?: string;
        show_subtitle?: boolean;
        subtitle_color?: string;
        subtitle_highlight?: string;
        director_note?: string;
        sync_offset_ms?: number;
        bgm_mood?: MotionBgmMood;
        enable_sfx?: boolean;
        fusion_mode?: MotionFusionMode;
        secondary_style?: string | null;
        kinetic_config?: Partial<KineticStyleConfig>;
        stickman_config?: Partial<StickmanStyleConfig>;
    } | null;
    motion_style: { slug: string; name: string; renderer: string } | null;
    motion_plan: {
        plan: MotionPlanData;
        audio_duration_ms: number | null;
        auto_fix_log: string[] | null;
    } | null;
}

const props = defineProps<{
    project: ProjectProp;
    audio_url: string | null;
    free_renders_left: number;
}>();

const { t } = useI18n();
const authStore = useAuthStore();
const catalogStore = useCatalogStore();

const mode = ref<'idea' | 'own'>('idea');
const idea = ref('');
const durationMinutes = ref<number>(1);
const languageCode = ref<string>(props.project.language_code || 'id');
const scriptText = ref(props.project.render_settings?.motion_script ?? '');
const hasArabicText = computed(() => /[\u0600-\u06FF]/.test(scriptText.value));
const selectedVoiceId = ref<number | null>(props.project.voice_id);
const styleNote = ref(props.project.voice_style_note ?? '');
const orientation = ref<'9:16' | '16:9'>(props.project.aspect_ratio === '16:9' ? '16:9' : '9:16');
const showSubtitle = ref<boolean>(props.project.render_settings?.show_subtitle ?? true);
const subtitleTextColor = ref<string>(props.project.render_settings?.subtitle_color ?? DEFAULT_SUBTITLE_STYLE.fill);
const subtitleHighlightColor = ref<string>(
    props.project.render_settings?.subtitle_highlight ?? DEFAULT_SUBTITLE_STYLE.highlightWord ?? '#FACC15',
);
const activeSubtitleStyle = computed<SubtitleCanvasStyle>(() => ({
    ...DEFAULT_SUBTITLE_STYLE,
    fill: subtitleTextColor.value,
    highlightWord: subtitleHighlightColor.value,
    box: null,
}));
function applySubtitleColors(fill: string, highlight: string): void {
    subtitleTextColor.value = fill;
    subtitleHighlightColor.value = highlight;
}
const directorNote = ref(props.project.render_settings?.director_note ?? '');
const syncOffsetMs = ref<number>(props.project.render_settings?.sync_offset_ms ?? 0);
const bgmMood = ref<MotionBgmMood>(props.project.render_settings?.bgm_mood ?? 'auto');
const enableSfx = ref<boolean>(props.project.render_settings?.enable_sfx ?? true);
const fusionMode = ref<MotionFusionMode>(props.project.render_settings?.fusion_mode ?? 'none');
const secondaryStyle = ref<string>(props.project.render_settings?.secondary_style ?? 'kinetic');
const fusionStyleOptions = [
    { key: 'kinetic', label: 'Kinetic Typography (Teks Viral)' },
    { key: 'roblox_blocky', label: 'Blocky 3D (Gaya Roblox)' },
    { key: 'dark_silhouette', label: 'Siluet Dark Psychology' },
    { key: 'whiteboard', label: 'Whiteboard Sketch' },
    { key: 'stickman', label: 'Stickman Ekspresif' },
    { key: 'map', label: 'Peta Sejarah' },
    { key: 'papercut', label: 'Paper Cut Diorama' },
    { key: 'chibi_2d', label: 'Chibi Kawaii 2D' },
    { key: 'muslim_flat', label: 'Muslim Flat (Tanpa Wajah)' },
    { key: 'flat', label: 'Kartun Flat Pastel' },
];
const customBgmUrl = ref<string | null>(null);
const customBgmName = ref<string>('');

function handleCustomBgmUpload(ev: Event): void {
    const file = (ev.target as HTMLInputElement).files?.[0];
    if (!file) {
        return;
    }
    if (customBgmUrl.value) {
        URL.revokeObjectURL(customBgmUrl.value);
    }
    customBgmUrl.value = URL.createObjectURL(file);
    customBgmName.value = file.name;
}

const audioUrl = ref<string | null>(props.audio_url);
const audioDurationMs = ref<number>(props.project.motion_plan?.audio_duration_ms ?? 0);
const downloadingAudio = ref(false);

async function handleDownloadMotionWav(): Promise<void> {
    if (!audioUrl.value || downloadingAudio.value) {
        return;
    }
    downloadingAudio.value = true;
    errorMessage.value = null;
    try {
        await downloadFileFromUrl(
            audioUrl.value,
            `${safeFilename(props.project.title || 'motion_vo', 'motion_vo')}.wav`,
        );
    } catch (err) {
        errorMessage.value = err instanceof Error ? err.message : t('voice_studio.download_error');
    } finally {
        downloadingAudio.value = false;
    }
}
const autoFixLog = ref<string[]>(props.project.motion_plan?.auto_fix_log ?? []);
const showFixes = ref(false);
const freeLeft = ref(props.free_renders_left);

const rendererKey = computed(() => props.project.motion_style?.renderer ?? 'stickman');
const isStickmanStyle = computed(() => rendererKey.value === 'stickman' || rendererKey.value === 'stickman_prehistoric');
const savedKinetic = props.project.render_settings?.kinetic_config;
const kineticConfig = ref<KineticStyleConfig>({
    ...DEFAULT_KINETIC_CONFIG,
    ...(savedKinetic ?? {}),
    effects: {
        ...DEFAULT_KINETIC_CONFIG.effects,
        ...(savedKinetic?.effects ?? {}),
    },
});
const kineticPanelOpen = ref(true);

const savedStickman = props.project.render_settings?.stickman_config;
const stickmanConfig = ref<StickmanStyleConfig>({
    ...DEFAULT_STICKMAN_CONFIG,
    ...(savedStickman ?? {}),
    effects: {
        ...DEFAULT_STICKMAN_CONFIG.effects,
        ...(savedStickman?.effects ?? {}),
    },
});
const stickmanPanelOpen = ref(true);

function applyStickmanTheme(themeId: Exclude<StickmanThemeId, 'custom'>): void {
    stickmanConfig.value.theme = themeId;
    if (themeId === 'auto') {
        const defPreset =
            rendererKey.value === 'stickman_prehistoric'
                ? STICKMAN_THEME_PRESETS.prehistoric_cave
                : STICKMAN_THEME_PRESETS.warm_comic;
        stickmanConfig.value.bgColor = defPreset.bgColor;
        stickmanConfig.value.inkColor = defPreset.inkColor;
        stickmanConfig.value.accentColor = defPreset.accentColor;
        return;
    }
    const preset = STICKMAN_THEME_PRESETS[themeId];
    stickmanConfig.value.bgColor = preset.bgColor;
    stickmanConfig.value.inkColor = preset.inkColor;
    stickmanConfig.value.accentColor = preset.accentColor;
}

const stickmanEffectKeys = [
    { key: 'reactions', labelKey: 'motion.stickman_fx_reactions' },
    { key: 'particles', labelKey: 'motion.stickman_fx_particles' },
    { key: 'shadows', labelKey: 'motion.stickman_fx_shadows' },
    { key: 'autoPopulate', labelKey: 'motion.stickman_fx_autopopulate' },
] as const;

const stickmanThemeList: Array<{ id: Exclude<StickmanThemeId, 'custom'>; labelKey: string; swatch: string }> = [
    { id: 'auto', labelKey: 'motion.stickman_theme_auto', swatch: 'bg-amber-200 border-amber-600' },
    { id: 'warm_comic', labelKey: 'motion.stickman_theme_warm', swatch: 'bg-[#FFF1D6] border-amber-500' },
    { id: 'prehistoric_cave', labelKey: 'motion.stickman_theme_cave', swatch: 'bg-[#E7D3B0] border-orange-700' },
    { id: 'chalk_dark', labelKey: 'motion.stickman_theme_dark', swatch: 'bg-[#0F172A] border-sky-400' },
    { id: 'notebook_blue', labelKey: 'motion.stickman_theme_notebook', swatch: 'bg-[#F8FAFC] border-blue-800' },
];
let saveKineticTimer: ReturnType<typeof setTimeout> | null = null;

function applyKineticTheme(themeId: Exclude<KineticThemeId, 'custom'>): void {
    const preset = KINETIC_THEME_PRESETS[themeId];
    kineticConfig.value.theme = themeId;
    kineticConfig.value.bgColor = preset.bgColor;
    kineticConfig.value.textColor = preset.textColor;
    kineticConfig.value.accentColor = preset.accentColor;
    kineticConfig.value.highlightColor = preset.highlightColor;
}

const kineticEffectKeys = [
    { key: 'spotlight', labelKey: 'motion.kinetic_fx_spotlight' },
    { key: 'particles', labelKey: 'motion.kinetic_fx_particles' },
    { key: 'grid', labelKey: 'motion.kinetic_fx_grid' },
    { key: 'watermark', labelKey: 'motion.kinetic_fx_watermark' },
    { key: 'letterbox', labelKey: 'motion.kinetic_fx_letterbox' },
    { key: 'glow', labelKey: 'motion.kinetic_fx_glow' },
    { key: 'shake', labelKey: 'motion.kinetic_fx_shake' },
] as const;

const kineticThemeList: Array<{ id: Exclude<KineticThemeId, 'custom'>; labelKey: string; swatch: string }> = [
    { id: 'teal_lime', labelKey: 'motion.kinetic_theme_teal_lime', swatch: 'bg-[#05384B] border-[#D9F93B]' },
    { id: 'cinema_amber', labelKey: 'motion.kinetic_theme_cinema_amber', swatch: 'bg-[#060A14] border-amber-400' },
    { id: 'neon_cyber', labelKey: 'motion.kinetic_theme_neon_cyber', swatch: 'bg-[#090617] border-cyan-400' },
    { id: 'ivory_editorial', labelKey: 'motion.kinetic_theme_ivory_editorial', swatch: 'bg-[#F5F0E6] border-red-600' },
    { id: 'crimson_dark', labelKey: 'motion.kinetic_theme_crimson_dark', swatch: 'bg-[#120508] border-rose-400' },
];
const plan = ref<MotionPlanData>(
    props.project.motion_plan?.plan ?? {
        version: 1,
        style: rendererKey.value,
        orientation: orientation.value,
        fps: 30,
        palette: { bg: '#FFF1D6', accent: '#F59E0B', ink: '#1B1B1B' },
        scenes: [
            {
                id: 's1',
                start_ms: 0,
                duration_ms: 5000,
                title_big: 'PRATINJAU MOTION',
                title_small: '',
                narration: 'Tulis naskah dan klik Buat Adegan untuk memulai.',
                subtitle: 'Tulis naskah dan klik Buat Adegan untuk memulai.',
                background: { preset: 'studio_minimal', variant: 1 },
                actors: [
                    {
                        id: 'a1',
                        type: rendererKey.value,
                        variant: 'dewasa',
                        pos: [0.5, 0.78],
                        scale: 1.1,
                        expression: 'senang',
                        action: 'melambai',
                        props: [],
                    },
                ],
                objects: [],
                camera: { move: 'zoom_in_pelan' },
                transition_in: 'fade',
            },
        ],
    },
);

const busy = ref<'script' | 'voice' | 'harakat' | 'plan' | 'render' | null>(null);
const renderPercent = ref(0);
const errorMessage = ref<string | null>(null);
const jsonEditorOpen = ref(false);
const jsonDraft = ref(JSON.stringify(plan.value, null, 2));

const wordCount = computed(() => {
    const trimmed = scriptText.value.trim();
    return trimmed ? trimmed.split(/\s+/).length : 0;
});
const estimatedMinutes = computed(() => (wordCount.value / 127).toFixed(1));

const motionVoicePresets = new Set(['Kore', 'Aoede', 'Leda', 'Zephyr', 'Charon', 'Orus', 'Puck', 'Fenrir']);
const languages = computed(() => catalogStore.catalog?.languages ?? []);
const voices = computed(() => catalogStore.catalog?.voices ?? []);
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

// Canvas Preview State
const canvasRef = ref<HTMLCanvasElement | null>(null);
const audioElRef = ref<HTMLAudioElement | null>(null);
const isPlaying = ref(false);
const playheadMs = ref(0);
let rafId = 0;
let lastFrameTs = 0;

const totalDurationMs = computed(() => {
    const planMs = plan.value.scenes.reduce((sum, s) => sum + s.duration_ms, 0) || 5000;
    return Math.max(planMs, audioDurationMs.value);
});

function formatMs(ms: number): string {
    const sec = Math.floor(ms / 1000);
    const m = Math.floor(sec / 60);
    const s = sec % 60;
    return `${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
}

function drawPreviewFrame(): void {
    const canvas = canvasRef.value;
    if (!canvas) {
        return;
    }
    const ctx = canvas.getContext('2d');
    if (!ctx) {
        return;
    }

    const w = orientation.value === '9:16' ? 360 : 640;
    const h = orientation.value === '9:16' ? 640 : 360;
    if (canvas.width !== w || canvas.height !== h) {
        canvas.width = w;
        canvas.height = h;
    }

    const effectiveMs = Math.max(0, Math.min(totalDurationMs.value, playheadMs.value + syncOffsetMs.value));
    const foundIdx = plan.value.scenes.findIndex((s) => effectiveMs >= s.start_ms && effectiveMs < s.start_ms + s.duration_ms);
    const sceneIdx = foundIdx >= 0 ? foundIdx : 0;
    const scene = plan.value.scenes[sceneIdx];

    if (!scene) {
        return;
    }

    const localSec = Math.max(0, (effectiveMs - scene.start_ms) / 1000);
    const drawPlan: MotionPlanData = {
        ...plan.value,
        fusion_mode: fusionMode.value,
        secondary_style: fusionMode.value === 'alternate' ? secondaryStyle.value : null,
        ...(rendererKey.value === 'kinetic' || secondaryStyle.value === 'kinetic' ? { kinetic: kineticConfig.value } : {}),
        ...(isStickmanStyle.value ? { stickman: stickmanConfig.value } : {}),
    };
    const activeStyle = resolveSceneStyleForFusion(drawPlan, scene, sceneIdx);
    const vid = scene.video_url ? motionPreviewVideos.get(sceneIdx) : undefined;
    if (vid && vid.readyState >= 2) {
        const dur = Number.isFinite(vid.duration) && vid.duration > 0 ? vid.duration : 5;
        const desired = localSec % dur;
        if (Math.abs(vid.currentTime - desired) > 0.14) {
            vid.currentTime = desired;
        }
        const vw = vid.videoWidth || w;
        const vh = vid.videoHeight || h;
        const sc = Math.max(w / vw, h / vh);
        ctx.fillStyle = '#020617';
        ctx.fillRect(0, 0, w, h);
        ctx.drawImage(vid, (w - vw * sc) / 2, (h - vh * sc) / 2, vw * sc, vh * sc);
    } else {
        const drawFn = getMotionRenderer(activeStyle || rendererKey.value);
        drawFn(ctx, localSec, scene, drawPlan, w, h);
    }

    if (fusionMode.value === 'kinetic_overlay' && activeStyle !== 'kinetic') {
        drawKineticKeywordAccentOverlay(ctx, localSec, scene, resolveStoryPalette(drawPlan), w, h);
    }

    if (showSubtitle.value) {
        const maxChars = orientation.value === '9:16' ? 28 : 42;
        const chunks = splitIntoSubtitleChunks(
            scene.narration || scene.subtitle || '',
            scene.duration_ms,
            scene.start_ms,
            maxChars,
            2,
        );
        const chunk = chunks.find((c) => effectiveMs >= c.startMs && effectiveMs < c.endMs) ?? null;
        if (chunk) {
            const ratio = (effectiveMs - chunk.startMs) / Math.max(1, chunk.endMs - chunk.startMs);
            drawSubtitle(ctx, w, h, chunk, activeSubtitleStyle.value, 'bottom', 'medium', ratio);
        }
    }
}

function tickPreview(ts: number): void {
    if (!isPlaying.value) {
        return;
    }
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

async function pollJob(jobUuid: string): Promise<Record<string, unknown> | null> {
    for (let i = 0; i < 60; i++) {
        const job = await api.getJob(jobUuid);
        if (job.status === 'succeeded') {
            return job.result;
        }
        if (job.status === 'failed') {
            throw new Error(job.error_message || 'Proses AI gagal.');
        }
        await new Promise((r) => setTimeout(r, 1500));
    }
    throw new Error('Waktu tunggu job melebihi batas.');
}

async function handleGenerateScript(): Promise<void> {
    busy.value = 'script';
    errorMessage.value = null;
    try {
        const { job } = await api.generateMotionScript(
            props.project.uuid,
            idea.value,
            durationMinutes.value,
            languageCode.value,
        );
        const res = await pollJob(job.uuid);
        if (res && typeof res.narration === 'string') {
            scriptText.value = res.narration;
        }
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        busy.value = null;
    }
}

async function handleAddHarakat(): Promise<void> {
    if (!scriptText.value.trim() || busy.value !== null) {
        return;
    }
    busy.value = 'harakat';
    errorMessage.value = null;
    try {
        const res = await api.vocalizeArabicText(scriptText.value);
        if (res.vocalized_text) {
            scriptText.value = res.vocalized_text;
        }
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        busy.value = null;
    }
}

async function handleGenerateVoice(): Promise<void> {
    if (!selectedVoiceId.value) {
        return;
    }
    busy.value = 'voice';
    errorMessage.value = null;
    try {
        const { job } = await api.generateMotionVoice(
            props.project.uuid,
            scriptText.value,
            selectedVoiceId.value,
            styleNote.value,
        );
        const res = await pollJob(job.uuid);
        if (res) {
            audioUrl.value = typeof res.audio_url === 'string' ? res.audio_url : null;
            audioDurationMs.value = typeof res.duration_ms === 'number' ? res.duration_ms : 0;
            if (res.plan && typeof res.plan === 'object') {
                plan.value = res.plan as MotionPlanData;
                jsonDraft.value = JSON.stringify(plan.value, null, 2);
                resetPreview();
            }
        }
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        busy.value = null;
    }
}

async function handleAudioUpload(event: Event): Promise<void> {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    if (!file) {
        return;
    }
    errorMessage.value = null;
    try {
        const objectUrl = URL.createObjectURL(file);
        const audio = new Audio(objectUrl);
        const durationMs = await new Promise<number>((resolve) => {
            audio.addEventListener('loadedmetadata', () => resolve(Math.round((audio.duration || 5) * 1000)));
            audio.addEventListener('error', () => resolve(5000));
        });
        URL.revokeObjectURL(objectUrl);

        const res = await api.uploadMotionAudio(props.project.uuid, file, durationMs, scriptText.value);
        audioUrl.value = res.audio_url;
        audioDurationMs.value = res.duration_ms;
        if (res.plan && typeof res.plan === 'object') {
            plan.value = res.plan as unknown as MotionPlanData;
            jsonDraft.value = JSON.stringify(plan.value, null, 2);
            resetPreview();
        }
    } catch (err) {
        errorMessage.value = extractApiError(err).message;
    }
}

async function handleGeneratePlan(): Promise<void> {
    busy.value = 'plan';
    errorMessage.value = null;
    try {
        const { job } = await api.generateMotionPlan(props.project.uuid, {
            script_text: scriptText.value,
            orientation: orientation.value,
            show_subtitle: showSubtitle.value,
            director_note: directorNote.value,
        });
        const res = await pollJob(job.uuid);
        if (res && res.plan) {
            plan.value = res.plan as MotionPlanData;
            autoFixLog.value = Array.isArray(res.auto_fix_log) ? (res.auto_fix_log as string[]) : [];
            jsonDraft.value = JSON.stringify(plan.value, null, 2);
            resetPreview();
        }
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        busy.value = null;
    }
}

async function handleSaveManualJson(): Promise<void> {
    errorMessage.value = null;
    try {
        const parsed = JSON.parse(jsonDraft.value) as Record<string, unknown>;
        const checked = validateAndFixMotionPlan(parsed, rendererKey.value, orientation.value);
        const res = await api.saveMotionPlan(props.project.uuid, checked.plan as unknown as Record<string, unknown>);
        plan.value = res.motion_plan.plan as unknown as MotionPlanData;
        autoFixLog.value = res.motion_plan.auto_fix_log ?? checked.fixes;
        jsonDraft.value = JSON.stringify(plan.value, null, 2);
        jsonEditorOpen.value = false;
        resetPreview();
    } catch (err) {
        errorMessage.value = err instanceof Error ? err.message : extractApiError(err).message;
    }
}

async function handleRenderMp4(): Promise<void> {
    busy.value = 'render';
    renderPercent.value = 0;
    errorMessage.value = null;
    try {
        const authRes = await api.authorizeRender(props.project.uuid);
        if (!authRes.allowed || !authRes.authorize_token) {
            throw new Error('Saldo kredit tidak mencukupi untuk render tambahan.');
        }

        const { renderMotionToMp4 } = await import('@/render/engine');
        const blob = await renderMotionToMp4({
            plan: plan.value,
            audioUrl: audioUrl.value,
            audioDurationMs: audioDurationMs.value,
            syncOffsetMs: syncOffsetMs.value,
            showSubtitle: showSubtitle.value,
            subtitleStyle: activeSubtitleStyle.value,
            kineticConfig: rendererKey.value === 'kinetic' || secondaryStyle.value === 'kinetic' ? kineticConfig.value : undefined,
            stickmanConfig: isStickmanStyle.value ? stickmanConfig.value : undefined,
            fusionMode: fusionMode.value,
            secondaryStyle: fusionMode.value === 'alternate' ? secondaryStyle.value : null,
            bgmMood: bgmMood.value,
            bgmUrl: customBgmUrl.value,
            enableSfx: enableSfx.value,
            onProgress: (p) => {
                renderPercent.value = p.percent;
            },
        });

        const completeRes = await api.completeRender({
            authorize_token: authRes.authorize_token,
            output_aspect: orientation.value,
            duration_ms: totalDurationMs.value,
        });
        freeLeft.value = completeRes.free_left;
        authStore.updateBalance(completeRes.credit_balance);

        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = `${props.project.title.replace(/[^a-z0-9-_]/gi, '_')}.mp4`;
        a.click();
        URL.revokeObjectURL(url);
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        busy.value = null;
    }
}

const motionFlowNotice = ref<string | null>(null);
const motionPreviewVideos = new Map<number, HTMLVideoElement>();

function syncMotionPreviewVideos(): void {
    plan.value.scenes.forEach((sc, idx) => {
        if (!sc.video_url) return;
        const existing = motionPreviewVideos.get(idx);
        if (existing && existing.src === sc.video_url) return;
        const vid = document.createElement('video');
        vid.src = sc.video_url;
        vid.crossOrigin = 'anonymous';
        vid.muted = true;
        vid.playsInline = true;
        vid.preload = 'auto';
        vid.addEventListener('loadeddata', () => drawPreviewFrame());
        motionPreviewVideos.set(idx, vid);
    });
}

async function sendMotionToFlow(openExtensionModal: () => void): Promise<void> {
    errorMessage.value = null;
    motionFlowNotice.value = null;
    try {
        const packet = await api.getMotionFlowPacket(props.project.uuid);
        const sent = sendPacketToFlowExtension(packet);
        if (sent) {
            motionFlowNotice.value = 'Paket JSON adegan Motion berhasil dikirim ke Chrome Extension Sinema Flow Companion!';
        } else {
            openExtensionModal();
            motionFlowNotice.value = 'Extension belum terdeteksi — silakan Download & Pasang dari panduan (atau klik Unduh Paket JSON).';
        }
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    }
}

async function downloadMotionFlowJson(): Promise<void> {
    errorMessage.value = null;
    try {
        const packet = await api.getMotionFlowPacket(props.project.uuid);
        downloadFlowPacketFile(packet, props.project.title || 'motion_flow');
        motionFlowNotice.value = 'File JSON adegan Motion untuk Google Flow berhasil diunduh!';
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    }
}

async function handleUploadMotionSceneVideo(idx: number, event: Event): Promise<void> {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    if (!file) return;
    errorMessage.value = null;
    try {
        const res = await api.uploadMotionSceneVideo(props.project.uuid, idx, file);
        if (plan.value.scenes[idx]) {
            plan.value.scenes[idx].video_asset_uuid = res.asset_uuid;
            plan.value.scenes[idx].video_url = res.video_url;
            syncMotionPreviewVideos();
            motionFlowNotice.value = `Klip Flow dipasang pada Adegan #${idx + 1}!`;
        }
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        input.value = '';
    }
}

async function handleBatchUploadMotionVideos(event: Event): Promise<void> {
    const input = event.target as HTMLInputElement;
    const files = Array.from(input.files || []).sort((a, b) =>
        a.name.localeCompare(b.name, undefined, { numeric: true, sensitivity: 'base' }),
    );
    if (files.length === 0 || plan.value.scenes.length === 0) return;
    errorMessage.value = null;
    try {
        const limit = Math.min(files.length, plan.value.scenes.length);
        for (let i = 0; i < limit; i++) {
            motionFlowNotice.value = `Mengunggah klip Motion Flow ${i + 1}/${limit}...`;
            const res = await api.uploadMotionSceneVideo(props.project.uuid, i, files[i]);
            plan.value.scenes[i].video_asset_uuid = res.asset_uuid;
            plan.value.scenes[i].video_url = res.video_url;
        }
        syncMotionPreviewVideos();
        motionFlowNotice.value = `${limit} klip video Flow berhasil dipasang berurutan ke Adegan #1–#${limit}!`;
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        input.value = '';
    }
}

watch([orientation, showSubtitle, syncOffsetMs, subtitleTextColor, subtitleHighlightColor, fusionMode, secondaryStyle], () => {
    plan.value = { ...plan.value, orientation: orientation.value };
    drawPreviewFrame();
});

watch([syncOffsetMs, bgmMood, enableSfx, subtitleTextColor, subtitleHighlightColor, showSubtitle, fusionMode, secondaryStyle], () => {
    if (saveKineticTimer) {
        clearTimeout(saveKineticTimer);
    }
    saveKineticTimer = setTimeout(() => {
        void api
            .updateProject(props.project.uuid, {
                render_settings: {
                    ...(props.project.render_settings ?? {}),
                    motion_script: scriptText.value,
                    show_subtitle: showSubtitle.value,
                    subtitle_color: subtitleTextColor.value,
                    subtitle_highlight: subtitleHighlightColor.value,
                    director_note: directorNote.value,
                    sync_offset_ms: syncOffsetMs.value,
                    bgm_mood: bgmMood.value,
                    enable_sfx: enableSfx.value,
                    fusion_mode: fusionMode.value,
                    secondary_style: secondaryStyle.value,
                    kinetic_config: kineticConfig.value,
                    stickman_config: stickmanConfig.value,
                },
            })
            .catch(() => {});
    }, 600);
});

watch(
    kineticConfig,
    () => {
        if (rendererKey.value !== 'kinetic') {
            return;
        }
        drawPreviewFrame();
        if (saveKineticTimer) {
            clearTimeout(saveKineticTimer);
        }
        saveKineticTimer = setTimeout(() => {
            void api
                .updateProject(props.project.uuid, {
                    render_settings: {
                        ...(props.project.render_settings ?? {}),
                        motion_script: scriptText.value,
                        show_subtitle: showSubtitle.value,
                        director_note: directorNote.value,
                        sync_offset_ms: syncOffsetMs.value,
                        kinetic_config: kineticConfig.value,
                        stickman_config: stickmanConfig.value,
                    },
                })
                .catch(() => {});
        }, 600);
    },
    { deep: true },
);

watch(
    stickmanConfig,
    () => {
        if (!isStickmanStyle.value) {
            return;
        }
        drawPreviewFrame();
        if (saveKineticTimer) {
            clearTimeout(saveKineticTimer);
        }
        saveKineticTimer = setTimeout(() => {
            void api
                .updateProject(props.project.uuid, {
                    render_settings: {
                        ...(props.project.render_settings ?? {}),
                        motion_script: scriptText.value,
                        show_subtitle: showSubtitle.value,
                        director_note: directorNote.value,
                        sync_offset_ms: syncOffsetMs.value,
                        kinetic_config: kineticConfig.value,
                        stickman_config: stickmanConfig.value,
                    },
                })
                .catch(() => {});
        }, 600);
    },
    { deep: true },
);

onMounted(async () => {
    await catalogStore.ensureLoaded();
    if (!selectedVoiceId.value && voices.value.length > 0) {
        const puck =
            voices.value.find((v) => v.slug === 'dimas') ??
            voices.value.find((v) => v.provider_voice === 'Puck');
        selectedVoiceId.value = puck?.id ?? voices.value[0].id;
    }
    syncMotionPreviewVideos();
    drawPreviewFrame();
});

onBeforeUnmount(() => {
    cancelAnimationFrame(rafId);
    motionPreviewVideos.forEach((v) => {
        v.pause();
        v.removeAttribute('src');
    });
    if (customBgmUrl.value) {
        URL.revokeObjectURL(customBgmUrl.value);
    }
});
</script>

<template>
    <Head :title="t('motion.studio_title')" />
    <AppLayout v-slot="{ openExtensionModal }">
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
            <div>
                <Link href="/dashboard" class="text-xs text-amber-300 hover:underline">
                    {{ t('motion.back_dashboard') }}
                </Link>
                <h1 class="mt-1 text-xl font-bold text-slate-100">
                    {{ t('motion.studio_title') }} — {{ project.motion_style?.name ?? 'Stickman' }}
                </h1>
            </div>
            <span class="rounded-full bg-slate-900 px-3 py-1 text-xs text-slate-300">
                {{ t('motion.free_quota_left', { count: freeLeft }) }}
            </span>
        </div>

        <div v-if="errorMessage" class="mb-4 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-xs text-rose-300">
            {{ errorMessage }}
        </div>

        <div class="grid gap-6 lg:grid-cols-12">
            <!-- Panel Kiri -->
            <section class="space-y-4 rounded-2xl border border-slate-800 bg-slate-900/70 p-5 lg:col-span-6">
                <div class="flex gap-2">
                    <button
                        type="button"
                        class="rounded-xl px-3.5 py-2 text-xs font-semibold"
                        :class="mode === 'idea' ? 'bg-amber-400 text-slate-950' : 'border border-slate-700 text-slate-300'"
                        @click="mode = 'idea'"
                    >
                        {{ t('motion.mode_idea') }}
                    </button>
                    <button
                        type="button"
                        class="rounded-xl px-3.5 py-2 text-xs font-semibold"
                        :class="mode === 'own' ? 'bg-amber-400 text-slate-950' : 'border border-slate-700 text-slate-300'"
                        @click="mode = 'own'"
                    >
                        {{ t('motion.mode_own') }}
                    </button>
                </div>

                <div v-if="mode === 'idea'" class="space-y-3 rounded-xl border border-slate-800 bg-slate-950/60 p-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <label class="text-xs text-slate-400">{{ t('motion.idea_label') }}</label>
                        <select
                            v-model="languageCode"
                            class="rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1 text-xs text-slate-200"
                        >
                            <option v-for="lang in languages" :key="lang.code" :value="lang.code">
                                {{ lang.native_name }} ({{ lang.name }})
                            </option>
                        </select>
                    </div>
                    <div>
                        <input
                            v-model="idea"
                            type="text"
                            :placeholder="t('motion.idea_placeholder')"
                            class="w-full rounded-lg border border-slate-700 bg-slate-900 px-3 py-2 text-xs text-slate-100"
                        />
                    </div>
                    <div>
                        <span class="mb-1 block text-xs text-slate-400">{{ t('motion.duration_label') }}</span>
                        <div class="flex flex-wrap gap-2">
                            <button
                                v-for="opt in [0.5, 1, 2, 3]"
                                :key="opt"
                                type="button"
                                class="rounded-lg px-3 py-1 text-xs font-medium"
                                :class="
                                    durationMinutes === opt
                                        ? 'bg-amber-400 text-slate-950'
                                        : 'border border-slate-700 text-slate-300'
                                "
                                @click="durationMinutes = opt"
                            >
                                {{ opt === 0.5 ? '±30 dtk' : `±${opt} mnt` }}
                            </button>
                        </div>
                    </div>
                    <button
                        type="button"
                        :disabled="busy !== null || !idea.trim()"
                        class="rounded-lg bg-amber-400 px-4 py-2 text-xs font-semibold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                        @click="handleGenerateScript"
                    >
                        {{ busy === 'script' ? t('motion.generating_script') : t('motion.generate_script') }}
                    </button>
                </div>

                <div>
                    <div class="mb-1 flex flex-wrap items-center justify-between gap-2 text-xs">
                        <label class="text-slate-400">{{ t('motion.script_label') }}</label>
                        <div class="flex flex-wrap items-center gap-2">
                            <button
                                v-if="hasArabicText || languageCode === 'ar'"
                                type="button"
                                :disabled="busy !== null || !scriptText.trim()"
                                class="rounded-lg border border-emerald-500/40 bg-emerald-500/15 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-300 hover:bg-emerald-500/25 disabled:opacity-50"
                                @click="handleAddHarakat"
                            >
                                {{ busy === 'harakat' ? 'Memberi Harakat...' : 'Beri Harakat Arab (Tashkeel)' }}
                            </button>
                            <span class="text-slate-400">
                                {{ t('motion.word_counter', { words: wordCount, minutes: estimatedMinutes }) }}
                            </span>
                        </div>
                    </div>
                    <textarea
                        v-model="scriptText"
                        :dir="hasArabicText || languageCode === 'ar' ? 'auto' : 'ltr'"
                        rows="5"
                        :placeholder="t('motion.script_placeholder')"
                        class="w-full rounded-xl border border-slate-700 bg-slate-950 p-3 text-xs leading-relaxed text-slate-100"
                    />
                </div>

                <div v-if="mode === 'idea'" class="space-y-2 rounded-xl border border-slate-800 bg-slate-950/60 p-4">
                    <label class="block text-xs text-slate-400">{{ t('motion.voice_label') }}</label>
                    <select
                        v-model="selectedVoiceId"
                        class="w-full rounded-lg border border-slate-700 bg-slate-900 px-3 py-2 text-xs text-slate-100"
                    >
                        <optgroup v-if="javaneseVoices.length" label="Bahasa Jawa (Dewasa &amp; Anak)">
                            <option v-for="v in javaneseVoices" :key="v.id" :value="v.id">
                                {{ v.display_name }} • {{ v.persona }}
                            </option>
                        </optgroup>
                        <optgroup v-if="arabicVoices.length" label="Bahasa Arab &amp; Murottal">
                            <option v-for="v in arabicVoices" :key="v.id" :value="v.id">
                                {{ v.display_name }} • {{ v.persona }}
                            </option>
                        </optgroup>
                        <optgroup :label="t('motion.voice_group_kids')">
                            <option v-for="v in kidsVoices" :key="v.id" :value="v.id">
                                {{ v.display_name }} • {{ v.persona }} ({{ v.category }})
                            </option>
                        </optgroup>
                        <optgroup :label="t('motion.voice_group_recommended')">
                            <option v-for="v in recommendedVoices" :key="v.id" :value="v.id">
                                {{ v.display_name }} • {{ v.persona }} ({{ v.category }}){{ v.slug === 'dimas' ? ' ★' : '' }}
                            </option>
                        </optgroup>
                        <optgroup :label="t('motion.voice_group_others')">
                            <option v-for="v in otherVoices" :key="v.id" :value="v.id">
                                {{ v.display_name }} • {{ v.persona }} ({{ v.category }})
                            </option>
                        </optgroup>
                    </select>
                    <input
                        v-model="styleNote"
                        type="text"
                        :placeholder="t('motion.voice_style_note')"
                        class="w-full rounded-lg border border-slate-700 bg-slate-900 px-3 py-2 text-xs text-slate-100"
                    />
                    <button
                        type="button"
                        :disabled="busy !== null || !scriptText.trim()"
                        class="rounded-lg border border-amber-400/40 bg-amber-400/15 px-4 py-2 text-xs font-semibold text-amber-300 hover:bg-amber-400/25 disabled:opacity-50"
                        @click="handleGenerateVoice"
                    >
                        {{
                            busy === 'voice'
                                ? t('motion.generating_voice')
                                : audioUrl
                                  ? t('motion.regenerate_voice')
                                  : t('motion.generate_voice')
                        }}
                    </button>
                </div>

                <div v-else class="rounded-xl border border-slate-800 bg-slate-950/60 p-4">
                    <label class="mb-2 block text-xs text-slate-400">{{ t('motion.upload_audio_label') }}</label>
                    <input
                        type="file"
                        accept="audio/mpeg,audio/wav,audio/mp4,audio/x-m4a,audio/ogg"
                        class="text-xs text-slate-300"
                        @change="handleAudioUpload"
                    />
                </div>

                <div v-if="audioUrl" class="flex flex-wrap items-center gap-2">
                    <audio ref="audioElRef" :src="audioUrl" controls class="min-w-0 flex-1" />
                    <button
                        type="button"
                        :disabled="downloadingAudio"
                        class="rounded-lg border border-emerald-500/40 bg-emerald-500/15 px-3 py-2 text-xs font-semibold text-emerald-300 hover:bg-emerald-500/25 disabled:opacity-50"
                        @click="handleDownloadMotionWav"
                    >
                        {{ downloadingAudio ? t('voice_studio.downloading') : t('motion.download_wav') }}
                    </button>
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label class="mb-1 block text-xs text-slate-400">{{ t('motion.orientation_label') }}</label>
                        <div class="flex gap-2">
                            <button
                                type="button"
                                class="flex-1 rounded-lg py-1.5 text-xs font-semibold"
                                :class="
                                    orientation === '9:16'
                                        ? 'bg-amber-400 text-slate-950'
                                        : 'border border-slate-700 text-slate-300'
                                "
                                @click="orientation = '9:16'"
                            >
                                9:16
                            </button>
                            <button
                                type="button"
                                class="flex-1 rounded-lg py-1.5 text-xs font-semibold"
                                :class="
                                    orientation === '16:9'
                                        ? 'bg-amber-400 text-slate-950'
                                        : 'border border-slate-700 text-slate-300'
                                "
                                @click="orientation = '16:9'"
                            >
                                16:9
                            </button>
                        </div>
                    </div>
                    <label class="flex items-center gap-2 self-end rounded-lg border border-slate-800 px-3 py-2 text-xs text-slate-200">
                        <input v-model="showSubtitle" type="checkbox" class="accent-amber-400" />
                        <span>{{ t('motion.subtitle_label') }} (Polos tanpa kotak)</span>
                    </label>
                </div>

                <div
                    v-if="showSubtitle"
                    class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-800 bg-slate-950/60 px-3 py-2.5 text-xs"
                >
                    <div class="flex flex-wrap items-center gap-3">
                        <label class="flex items-center gap-2 text-slate-300">
                            <span>Warna Teks</span>
                            <input
                                v-model="subtitleTextColor"
                                type="color"
                                class="h-6 w-8 cursor-pointer rounded border border-slate-700 bg-transparent"
                            />
                        </label>
                        <label class="flex items-center gap-2 text-slate-300">
                            <span>Sorotan Kata</span>
                            <input
                                v-model="subtitleHighlightColor"
                                type="color"
                                class="h-6 w-8 cursor-pointer rounded border border-slate-700 bg-transparent"
                            />
                        </label>
                    </div>
                    <div class="flex items-center gap-1.5">
                        <button
                            v-for="preset in [
                                { label: 'Putih', fill: '#FFFFFF', hl: '#FACC15' },
                                { label: 'Kuning', fill: '#FDE047', hl: '#FFFFFF' },
                                { label: 'Cyan', fill: '#67E8F9', hl: '#FACC15' },
                                { label: 'Hijau', fill: '#86EFAC', hl: '#FFFFFF' },
                            ]"
                            :key="preset.label"
                            type="button"
                            class="rounded-md border border-slate-700 bg-slate-900 px-2 py-0.5 text-[11px] text-slate-200 hover:border-amber-400"
                            @click="applySubtitleColors(preset.fill, preset.hl)"
                        >
                            {{ preset.label }}
                        </button>
                    </div>
                </div>

                <div>
                    <label class="mb-1 block text-xs text-slate-400">
                        {{ t('motion.sync_offset_label', { ms: syncOffsetMs > 0 ? `+${syncOffsetMs}` : syncOffsetMs }) }}
                    </label>
                    <input
                        v-model.number="syncOffsetMs"
                        type="range"
                        min="-800"
                        max="800"
                        step="50"
                        class="w-full accent-amber-400"
                    />
                </div>

                <div>
                    <label class="mb-1 block text-xs text-slate-400">{{ t('motion.director_note_label') }}</label>
                    <input
                        v-model="directorNote"
                        type="text"
                        :placeholder="t('motion.director_note_placeholder')"
                        class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-slate-100"
                    />
                </div>

                <div class="rounded-xl border border-indigo-400/25 bg-slate-950/60 p-3.5 space-y-2.5">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-semibold text-indigo-300">Kombinasi Style (Hybrid Fusion)</span>
                        <span class="text-[10px] text-slate-400">Aktif langsung di Pratinjau &amp; Render</span>
                    </div>
                    <div class="grid gap-2.5 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-[11px] text-slate-400">Mode Kombinasi</label>
                            <select
                                v-model="fusionMode"
                                class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-xs text-slate-100"
                            >
                                <option value="none">Satu Gaya Fokus</option>
                                <option value="alternate">Campur Bergantian per Adegan</option>
                                <option value="kinetic_overlay">Tambah Overlay Kata Kunci Kinetic</option>
                            </select>
                        </div>
                        <div v-if="fusionMode === 'alternate'">
                            <label class="mb-1 block text-[11px] text-slate-400">Kombinasi dengan Style ke-2</label>
                            <select
                                v-model="secondaryStyle"
                                class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-xs text-slate-100"
                            >
                                <option
                                    v-for="opt in fusionStyleOptions.filter((o) => o.key !== rendererKey)"
                                    :key="opt.key"
                                    :value="opt.key"
                                >
                                    {{ opt.label }}
                                </option>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="rounded-xl border border-slate-800 bg-slate-950/60 p-3.5 space-y-2.5">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="text-xs font-semibold text-slate-200">Audio Dinamis (BGM & SFX Transisi)</span>
                        <label class="flex items-center gap-1.5 text-xs text-slate-300">
                            <input v-model="enableSfx" type="checkbox" class="accent-amber-400" />
                            <span>SFX Whoosh / Pop Adegan</span>
                        </label>
                    </div>
                    <div class="grid gap-2.5 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-[11px] text-slate-400">Musik Latar (Auto-Ducking saat VO)</label>
                            <select
                                v-model="bgmMood"
                                class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-xs text-slate-100"
                            >
                                <option value="auto">Otomatis sesuai tema cerita</option>
                                <option value="mystery">Misteri / Tegang</option>
                                <option value="warm">Hangat / Inspirasi</option>
                                <option value="upbeat">Ceria / Enerjik</option>
                                <option value="none">Tanpa BGM (VO + SFX saja)</option>
                            </select>
                        </div>
                        <div>
                            <label class="mb-1 block text-[11px] text-slate-400">
                                Ataukah pakai MP3/WAV BGM sendiri (opsional)
                            </label>
                            <input
                                type="file"
                                accept="audio/*"
                                class="w-full text-[11px] text-slate-300"
                                @change="handleCustomBgmUpload"
                            />
                            <p v-if="customBgmName" class="mt-0.5 truncate text-[10px] text-emerald-400">
                                Aktif: {{ customBgmName }}
                            </p>
                        </div>
                    </div>
                </div>

                <div
                    v-if="rendererKey === 'kinetic'"
                    class="rounded-xl border border-amber-400/25 bg-slate-950/70 p-4"
                >
                    <button
                        type="button"
                        class="flex w-full items-center justify-between text-xs font-bold text-amber-300"
                        @click="kineticPanelOpen = !kineticPanelOpen"
                    >
                        <span>{{ t('motion.kinetic_title') }}</span>
                        <span>{{ kineticPanelOpen ? '−' : '+' }}</span>
                    </button>

                    <div v-if="kineticPanelOpen" class="mt-3 space-y-3">
                        <!-- Tema Warna Cepat -->
                        <div>
                            <span class="mb-1.5 block text-[11px] text-slate-400">{{ t('motion.kinetic_themes') }}</span>
                            <div class="flex flex-wrap gap-1.5">
                                <button
                                    v-for="th in kineticThemeList"
                                    :key="th.id"
                                    type="button"
                                    class="flex items-center gap-1.5 rounded-lg border px-2.5 py-1 text-[11px] font-medium transition"
                                    :class="
                                        kineticConfig.theme === th.id
                                            ? 'border-amber-400 bg-amber-400/15 text-amber-200'
                                            : 'border-slate-700 text-slate-300 hover:border-slate-500'
                                    "
                                    @click="applyKineticTheme(th.id)"
                                >
                                    <span class="h-3 w-3 rounded-full border-2" :class="th.swatch" />
                                    <span>{{ t(th.labelKey) }}</span>
                                </button>
                            </div>
                        </div>

                        <!-- 4 Color Pickers Custom -->
                        <div class="grid grid-cols-4 gap-2">
                            <label class="flex flex-col gap-1 text-[11px] text-slate-400">
                                <span>{{ t('motion.kinetic_color_bg') }}</span>
                                <input
                                    v-model="kineticConfig.bgColor"
                                    type="color"
                                    class="h-7 w-full cursor-pointer rounded border border-slate-700 bg-slate-900"
                                    @input="kineticConfig.theme = 'custom'"
                                />
                            </label>
                            <label class="flex flex-col gap-1 text-[11px] text-slate-400">
                                <span>{{ t('motion.kinetic_color_text') }}</span>
                                <input
                                    v-model="kineticConfig.textColor"
                                    type="color"
                                    class="h-7 w-full cursor-pointer rounded border border-slate-700 bg-slate-900"
                                    @input="kineticConfig.theme = 'custom'"
                                />
                            </label>
                            <label class="flex flex-col gap-1 text-[11px] text-slate-400">
                                <span>{{ t('motion.kinetic_color_accent') }}</span>
                                <input
                                    v-model="kineticConfig.accentColor"
                                    type="color"
                                    class="h-7 w-full cursor-pointer rounded border border-slate-700 bg-slate-900"
                                    @input="kineticConfig.theme = 'custom'"
                                />
                            </label>
                            <label class="flex flex-col gap-1 text-[11px] text-slate-400">
                                <span>{{ t('motion.kinetic_color_highlight') }}</span>
                                <input
                                    v-model="kineticConfig.highlightColor"
                                    type="color"
                                    class="h-7 w-full cursor-pointer rounded border border-slate-700 bg-slate-900"
                                    @input="kineticConfig.theme = 'custom'"
                                />
                            </label>
                        </div>

                        <!-- Variasi Layout & Ketebalan -->
                        <div class="grid gap-2.5 sm:grid-cols-2">
                            <label class="block text-[11px] text-slate-400">
                                <span class="mb-1 block">{{ t('motion.kinetic_preset') }}</span>
                                <select
                                    v-model="kineticConfig.preset"
                                    class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-xs text-slate-100"
                                >
                                    <option value="auto">{{ t('motion.kinetic_preset_auto') }}</option>
                                    <option value="corner_3d">{{ t('motion.kinetic_preset_corner_3d') }}</option>
                                    <option value="slam_center">{{ t('motion.kinetic_preset_slam') }}</option>
                                    <option value="editorial_split">{{ t('motion.kinetic_preset_editorial') }}</option>
                                    <option value="diagonal_slash">{{ t('motion.kinetic_preset_diagonal') }}</option>
                                    <option value="orbit_stack">{{ t('motion.kinetic_preset_orbit') }}</option>
                                </select>
                            </label>
                            <label class="block text-[11px] text-slate-400">
                                <span class="mb-1 block">{{ t('motion.kinetic_weight') }}</span>
                                <select
                                    v-model="kineticConfig.weightMode"
                                    class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-xs text-slate-100"
                                >
                                    <option value="mixed">{{ t('motion.kinetic_weight_mixed') }}</option>
                                    <option value="thin">{{ t('motion.kinetic_weight_thin') }}</option>
                                    <option value="bold">{{ t('motion.kinetic_weight_bold') }}</option>
                                    <option value="ultra">{{ t('motion.kinetic_weight_ultra') }}</option>
                                </select>
                            </label>
                        </div>

                        <!-- Arah Dari -> Ke Mana & Posisi -->
                        <div class="grid gap-2.5 sm:grid-cols-3">
                            <label class="block text-[11px] text-slate-400">
                                <span class="mb-1 block">{{ t('motion.kinetic_enter') }}</span>
                                <select
                                    v-model="kineticConfig.enterFrom"
                                    class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1.5 text-xs text-slate-100"
                                >
                                    <option value="auto">{{ t('motion.kinetic_dir_auto') }}</option>
                                    <option value="corner_turn">{{ t('motion.kinetic_dir_corner') }}</option>
                                    <option value="left">{{ t('motion.kinetic_dir_left') }}</option>
                                    <option value="right">{{ t('motion.kinetic_dir_right') }}</option>
                                    <option value="top">{{ t('motion.kinetic_dir_top') }}</option>
                                    <option value="bottom">{{ t('motion.kinetic_dir_bottom') }}</option>
                                    <option value="zoom">{{ t('motion.kinetic_dir_zoom') }}</option>
                                </select>
                            </label>
                            <label class="block text-[11px] text-slate-400">
                                <span class="mb-1 block">{{ t('motion.kinetic_exit') }}</span>
                                <select
                                    v-model="kineticConfig.exitTo"
                                    class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1.5 text-xs text-slate-100"
                                >
                                    <option value="auto">{{ t('motion.kinetic_dir_auto') }}</option>
                                    <option value="orbit_turn">{{ t('motion.kinetic_dir_corner') }}</option>
                                    <option value="none">{{ t('motion.kinetic_dir_none') }}</option>
                                    <option value="left">{{ t('motion.kinetic_dir_left') }}</option>
                                    <option value="right">{{ t('motion.kinetic_dir_right') }}</option>
                                    <option value="top">{{ t('motion.kinetic_dir_top') }}</option>
                                    <option value="bottom">{{ t('motion.kinetic_dir_bottom') }}</option>
                                    <option value="zoom_out">{{ t('motion.kinetic_dir_zoom_out') }}</option>
                                </select>
                            </label>
                            <label class="block text-[11px] text-slate-400">
                                <span class="mb-1 block">{{ t('motion.kinetic_position') }}</span>
                                <select
                                    v-model="kineticConfig.position"
                                    class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1.5 text-xs text-slate-100"
                                >
                                    <option value="center">{{ t('motion.kinetic_pos_center') }}</option>
                                    <option value="upper">{{ t('motion.kinetic_pos_upper') }}</option>
                                    <option value="lower">{{ t('motion.kinetic_pos_lower') }}</option>
                                    <option value="left">{{ t('motion.kinetic_pos_left') }}</option>
                                    <option value="right">{{ t('motion.kinetic_pos_right') }}</option>
                                </select>
                            </label>
                        </div>

                        <!-- Sliders Skala & Sudut 3D -->
                        <div class="grid gap-3 sm:grid-cols-2">
                            <label class="block text-[11px] text-slate-400">
                                <span class="mb-1 block">{{ t('motion.kinetic_scale', { val: kineticConfig.fontScale.toFixed(2) }) }}</span>
                                <input
                                    v-model.number="kineticConfig.fontScale"
                                    type="range"
                                    min="0.7"
                                    max="1.4"
                                    step="0.05"
                                    class="w-full accent-amber-400"
                                />
                            </label>
                            <label class="block text-[11px] text-slate-400">
                                <span class="mb-1 block">{{ t('motion.kinetic_tilt', { val: kineticConfig.tiltDeg }) }}</span>
                                <input
                                    v-model.number="kineticConfig.tiltDeg"
                                    type="range"
                                    min="-24"
                                    max="24"
                                    step="1"
                                    class="w-full accent-amber-400"
                                />
                            </label>
                        </div>

                        <!-- Toggle Efek Visual -->
                        <div>
                            <span class="mb-1.5 block text-[11px] text-slate-400">{{ t('motion.kinetic_effects') }}</span>
                            <div class="flex flex-wrap gap-1.5">
                                <label
                                    v-for="fx in kineticEffectKeys"
                                    :key="fx.key"
                                    class="flex cursor-pointer items-center gap-1.5 rounded-lg border px-2 py-1 text-[11px]"
                                    :class="
                                        kineticConfig.effects[fx.key]
                                            ? 'border-amber-400/50 bg-amber-400/15 text-amber-200'
                                            : 'border-slate-800 text-slate-400'
                                    "
                                >
                                    <input
                                        v-model="kineticConfig.effects[fx.key]"
                                        type="checkbox"
                                        class="accent-amber-400"
                                    />
                                    <span>{{ t(fx.labelKey) }}</span>
                                </label>
                            </div>
                        </div>
                    </div>
                </div>

                <div
                    v-if="isStickmanStyle"
                    class="rounded-xl border border-amber-400/25 bg-slate-950/70 p-4"
                >
                    <button
                        type="button"
                        class="flex w-full items-center justify-between text-xs font-bold text-amber-300"
                        @click="stickmanPanelOpen = !stickmanPanelOpen"
                    >
                        <span>{{ t('motion.stickman_title') }}</span>
                        <span>{{ stickmanPanelOpen ? '−' : '+' }}</span>
                    </button>

                    <div v-if="stickmanPanelOpen" class="mt-3 space-y-3">
                        <div class="grid gap-2.5 sm:grid-cols-2">
                            <label class="block text-[11px] text-slate-400">
                                <span class="mb-1 block">{{ t('motion.stickman_energy') }}</span>
                                <select
                                    v-model="stickmanConfig.energy"
                                    class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-xs text-slate-100"
                                >
                                    <option value="auto">{{ t('motion.stickman_energy_auto') }}</option>
                                    <option value="energetic">{{ t('motion.stickman_energy_energetic') }}</option>
                                    <option value="storyteller">{{ t('motion.stickman_energy_storyteller') }}</option>
                                    <option value="comedy">{{ t('motion.stickman_energy_comedy') }}</option>
                                    <option value="calm">{{ t('motion.stickman_energy_calm') }}</option>
                                </select>
                            </label>
                            <label class="block text-[11px] text-slate-400">
                                <span class="mb-1 block">{{ t('motion.stickman_direction') }}</span>
                                <select
                                    v-model="stickmanConfig.direction"
                                    class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-xs text-slate-100"
                                >
                                    <option value="auto">{{ t('motion.stickman_dir_auto') }}</option>
                                    <option value="left_to_right">{{ t('motion.stickman_dir_ltr') }}</option>
                                    <option value="right_to_left">{{ t('motion.stickman_dir_rtl') }}</option>
                                    <option value="center">{{ t('motion.stickman_dir_center') }}</option>
                                </select>
                            </label>
                        </div>

                        <div>
                            <span class="mb-1.5 block text-[11px] text-slate-400">{{ t('motion.stickman_themes') }}</span>
                            <div class="flex flex-wrap gap-1.5">
                                <button
                                    v-for="th in stickmanThemeList"
                                    :key="th.id"
                                    type="button"
                                    class="flex items-center gap-1.5 rounded-lg border px-2.5 py-1 text-[11px] font-medium transition"
                                    :class="
                                        stickmanConfig.theme === th.id
                                            ? 'border-amber-400 bg-amber-400/15 text-amber-200'
                                            : 'border-slate-700 text-slate-300 hover:border-slate-500'
                                    "
                                    @click="applyStickmanTheme(th.id)"
                                >
                                    <span class="h-3 w-3 rounded-full border-2" :class="th.swatch" />
                                    <span>{{ t(th.labelKey) }}</span>
                                </button>
                            </div>
                        </div>

                        <div class="grid grid-cols-3 gap-2">
                            <label class="flex flex-col gap-1 text-[11px] text-slate-400">
                                <span>{{ t('motion.stickman_color_bg') }}</span>
                                <input
                                    v-model="stickmanConfig.bgColor"
                                    type="color"
                                    class="h-7 w-full cursor-pointer rounded border border-slate-700 bg-slate-900"
                                    @input="stickmanConfig.theme = 'custom'"
                                />
                            </label>
                            <label class="flex flex-col gap-1 text-[11px] text-slate-400">
                                <span>{{ t('motion.stickman_color_ink') }}</span>
                                <input
                                    v-model="stickmanConfig.inkColor"
                                    type="color"
                                    class="h-7 w-full cursor-pointer rounded border border-slate-700 bg-slate-900"
                                    @input="stickmanConfig.theme = 'custom'"
                                />
                            </label>
                            <label class="flex flex-col gap-1 text-[11px] text-slate-400">
                                <span>{{ t('motion.stickman_color_accent') }}</span>
                                <input
                                    v-model="stickmanConfig.accentColor"
                                    type="color"
                                    class="h-7 w-full cursor-pointer rounded border border-slate-700 bg-slate-900"
                                    @input="stickmanConfig.theme = 'custom'"
                                />
                            </label>
                        </div>

                        <div class="grid gap-3 sm:grid-cols-3">
                            <label class="block text-[11px] text-slate-400">
                                <span class="mb-1 block">{{ t('motion.stickman_stroke', { val: stickmanConfig.strokeScale.toFixed(2) }) }}</span>
                                <input
                                    v-model.number="stickmanConfig.strokeScale"
                                    type="range"
                                    min="0.7"
                                    max="1.6"
                                    step="0.05"
                                    class="w-full accent-amber-400"
                                />
                            </label>
                            <label class="block text-[11px] text-slate-400">
                                <span class="mb-1 block">{{ t('motion.stickman_scale', { val: stickmanConfig.actorScale.toFixed(2) }) }}</span>
                                <input
                                    v-model.number="stickmanConfig.actorScale"
                                    type="range"
                                    min="0.6"
                                    max="2.4"
                                    step="0.05"
                                    class="w-full accent-amber-400"
                                />
                            </label>
                            <label class="block text-[11px] text-slate-400">
                                <span class="mb-1 block">{{ t('motion.stickman_cam', { val: stickmanConfig.cameraIntensity.toFixed(2) }) }}</span>
                                <input
                                    v-model.number="stickmanConfig.cameraIntensity"
                                    type="range"
                                    min="0"
                                    max="1.5"
                                    step="0.1"
                                    class="w-full accent-amber-400"
                                />
                            </label>
                        </div>

                        <div>
                            <span class="mb-1.5 block text-[11px] text-slate-400">{{ t('motion.stickman_effects') }}</span>
                            <div class="flex flex-wrap gap-1.5">
                                <label
                                    v-for="fx in stickmanEffectKeys"
                                    :key="fx.key"
                                    class="flex cursor-pointer items-center gap-1.5 rounded-lg border px-2 py-1 text-[11px]"
                                    :class="
                                        stickmanConfig.effects[fx.key]
                                            ? 'border-amber-400/50 bg-amber-400/15 text-amber-200'
                                            : 'border-slate-800 text-slate-400'
                                    "
                                >
                                    <input
                                        v-model="stickmanConfig.effects[fx.key]"
                                        type="checkbox"
                                        class="accent-amber-400"
                                    />
                                    <span>{{ t(fx.labelKey) }}</span>
                                </label>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-3">
                    <button
                        type="button"
                        :disabled="busy !== null || !scriptText.trim()"
                        class="rounded-xl bg-amber-400 px-5 py-2.5 text-xs font-bold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                        @click="handleGeneratePlan"
                    >
                        {{ busy === 'plan' ? t('motion.generating_plan') : t('motion.generate_plan') }}
                    </button>

                    <button
                        v-if="autoFixLog.length > 0"
                        type="button"
                        class="rounded-full bg-emerald-500/15 px-3 py-1 text-[11px] font-medium text-emerald-300"
                        @click="showFixes = !showFixes"
                    >
                        {{ t('motion.autofix_badge', { count: autoFixLog.length }) }}
                    </button>
                </div>

                <ul v-if="showFixes && autoFixLog.length > 0" class="list-inside list-disc rounded-lg bg-slate-950 p-3 text-[11px] text-slate-400">
                    <li v-for="(fix, idx) in autoFixLog" :key="idx">{{ fix }}</li>
                </ul>
            </section>

            <!-- Panel Kanan -->
            <section class="space-y-4 rounded-2xl border border-slate-800 bg-slate-900/70 p-5 lg:col-span-6">
                <div class="flex items-center justify-between">
                    <h2 class="text-sm font-bold text-slate-100">{{ t('motion.preview_title') }}</h2>
                    <span class="font-mono text-xs text-slate-400">
                        {{ formatMs(playheadMs) }} / {{ formatMs(totalDurationMs) }}
                    </span>
                </div>

                <div class="flex justify-center rounded-xl border border-slate-800 bg-slate-950 p-3">
                    <canvas
                        ref="canvasRef"
                        class="max-h-[420px] max-w-full rounded-lg border border-slate-800 shadow-lg"
                    />
                </div>

                <input
                    type="range"
                    min="0"
                    :max="totalDurationMs"
                    :value="playheadMs"
                    class="w-full accent-amber-400"
                    @input="
                        playheadMs = Number(($event.target as HTMLInputElement).value);
                        drawPreviewFrame();
                    "
                />

                <div class="flex flex-wrap gap-2">
                    <button
                        type="button"
                        class="rounded-lg border border-slate-700 px-3.5 py-2 text-xs font-medium text-slate-200 hover:bg-slate-800"
                        @click="togglePlay"
                    >
                        {{ isPlaying ? t('motion.pause') : t('motion.play') }}
                    </button>
                    <button
                        type="button"
                        class="rounded-lg border border-slate-700 px-3.5 py-2 text-xs font-medium text-slate-200 hover:bg-slate-800"
                        @click="resetPreview"
                    >
                        {{ t('motion.reset') }}
                    </button>
                    <button
                        type="button"
                        :disabled="busy === 'render'"
                        class="ml-auto rounded-lg bg-emerald-500 px-4 py-2 text-xs font-bold text-slate-950 hover:bg-emerald-400 disabled:opacity-50"
                        @click="handleRenderMp4"
                    >
                        {{ busy === 'render' ? t('motion.rendering', { percent: renderPercent }) : t('motion.render_mp4') }}
                    </button>
                </div>

                <div class="border-t border-slate-800 pt-4">
                    <div class="mb-3 rounded-xl border border-amber-400/25 bg-slate-950/70 p-3 space-y-2">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="text-[11px] font-bold tracking-wider text-amber-300 uppercase">
                                Google Flow Extension (Opsional Video AI)
                            </span>
                            <div class="flex flex-wrap gap-1.5">
                                <button
                                    type="button"
                                    :disabled="plan.scenes.length === 0"
                                    class="rounded-lg bg-amber-400 px-2.5 py-1 text-[11px] font-bold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                                    @click="sendMotionToFlow(openExtensionModal)"
                                >
                                    🧩 Kirim JSON ke Flow
                                </button>
                                <button
                                    type="button"
                                    :disabled="plan.scenes.length === 0"
                                    class="rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1 text-[11px] font-semibold text-slate-200 hover:bg-slate-800 disabled:opacity-50"
                                    @click="downloadMotionFlowJson"
                                >
                                    ⬇ Paket JSON
                                </button>
                                <label class="cursor-pointer rounded-lg border border-emerald-500/40 bg-emerald-500/10 px-2.5 py-1 text-[11px] font-semibold text-emerald-300 hover:bg-emerald-500/20">
                                    📤 Upload Batch Video Flow
                                    <input type="file" multiple accept="video/mp4,video/webm" class="hidden" @change="handleBatchUploadMotionVideos" />
                                </label>
                            </div>
                        </div>
                        <p v-if="motionFlowNotice" class="text-[11px] text-emerald-300">{{ motionFlowNotice }}</p>
                    </div>

                    <div class="flex items-center justify-between">
                        <h3 class="text-xs font-semibold text-slate-300">
                            {{ t('motion.scenes_count', { count: plan.scenes.length }) }}
                        </h3>
                        <button
                            type="button"
                            class="text-xs text-amber-300 hover:underline"
                            @click="
                                jsonDraft = JSON.stringify(plan, null, 2);
                                jsonEditorOpen = !jsonEditorOpen;
                            "
                        >
                            {{ t('motion.edit_json') }}
                        </button>
                    </div>

                    <div v-if="jsonEditorOpen" class="mt-3 space-y-2">
                        <textarea
                            v-model="jsonDraft"
                            rows="10"
                            class="w-full rounded-xl border border-slate-700 bg-slate-950 p-3 font-mono text-[11px] text-emerald-300"
                        />
                        <button
                            type="button"
                            class="rounded-lg bg-amber-400 px-4 py-1.5 text-xs font-semibold text-slate-950"
                            @click="handleSaveManualJson"
                        >
                            {{ t('motion.save_json') }}
                        </button>
                    </div>

                    <ul v-else class="mt-2 max-h-56 space-y-1.5 overflow-y-auto">
                        <li
                            v-for="(scene, idx) in plan.scenes"
                            :key="scene.id"
                            class="cursor-pointer rounded-lg border border-slate-800 bg-slate-950/70 px-3 py-2 text-xs hover:border-amber-400/40"
                            @click="
                                playheadMs = scene.start_ms;
                                drawPreviewFrame();
                            "
                        >
                            <div class="flex items-center justify-between font-semibold text-slate-200">
                                <span>#{{ idx + 1 }} {{ scene.title_big || scene.id }}</span>
                                <div class="flex items-center gap-2">
                                    <span v-if="scene.video_url" class="rounded bg-emerald-500/20 px-1.5 py-0.5 text-[10px] text-emerald-300">Flow MP4 ✓</span>
                                    <label class="cursor-pointer rounded border border-slate-700 px-1.5 py-0.5 text-[10px] text-slate-300 hover:bg-slate-800" @click.stop>
                                        Upload Video
                                        <input type="file" accept="video/mp4,video/webm" class="hidden" @change="(e) => handleUploadMotionSceneVideo(idx, e)" />
                                    </label>
                                    <span class="font-mono text-[11px] text-slate-400">{{ (scene.duration_ms / 1000).toFixed(1) }}s</span>
                                </div>
                            </div>
                            <div v-if="isStickmanStyle" class="mt-0.5 flex flex-wrap gap-1 text-[10px] text-amber-300/80">
                                <span class="rounded bg-slate-900 px-1.5 py-0.5">{{ scene.background?.preset }}</span>
                                <span class="rounded bg-slate-900 px-1.5 py-0.5">{{ scene.actors?.[0]?.action || 'auto' }}</span>
                                <span class="rounded bg-slate-900 px-1.5 py-0.5">{{ scene.actors?.[0]?.expression || 'auto' }}</span>
                                <span class="rounded bg-slate-900 px-1.5 py-0.5">{{ scene.camera?.move }}</span>
                            </div>
                            <p class="mt-0.5 truncate text-[11px] text-slate-400">{{ scene.narration }}</p>
                        </li>
                    </ul>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
