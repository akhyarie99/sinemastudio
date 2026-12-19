<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { api, extractApiError } from '@/lib/api';
import { downloadFileFromUrl, safeFilename } from '@/lib/download';

interface LoopJobItem {
    uuid: string;
    title: string;
    source_mode: string;
    status: string;
    progress: number;
    stage_message: string | null;
    target_duration_minutes: number;
    render_profile: string;
    output_size_bytes: number | null;
    output_duration_seconds: number | null;
    download_url: string | null;
    drive_web_url: string | null;
    auto_purged_from_vps: boolean;
    error_message: string | null;
    created_at: string | null;
}

interface VisualOption {
    uuid: string;
    kind: string;
    mime: string;
    name: string;
    category?: string;
    duration_ms: number | null;
    url: string;
}

interface AtmospherePresetOption {
    id: string;
    label: string;
    description: string;
}

interface AudioOption {
    asset_uuid: string;
    title: string;
    styles: string | null;
    duration_seconds: number | null;
    source: string;
    url: string;
}

interface AlbumPresetOption {
    uuid: string;
    title: string;
    track_count: number;
    audio_asset_uuids: string[];
    suggested_visual_uuid: string | null;
}

interface OverlayOption {
    uuid: string;
    kind: string;
    mime: string;
    name: string;
    url: string;
}

interface ElementPresetOption {
    id: string;
    label: string;
    description: string;
    default_scale_pct: number;
}

interface ElementLayerItem {
    id: string;
    kind: 'preset' | 'custom';
    preset: string | null;
    asset_uuid: string | null;
    label: string;
    x_pct: number;
    y_pct: number;
    scale_pct: number;
    opacity: number;
    blend: 'normal' | 'screen';
    speed: number;
}

const props = defineProps<{
    driveConnected: boolean;
    googleEmail: string | null;
}>();

const loading = ref(true);
const submitting = ref(false);
const uploadingRole = ref<string | null>(null);
const noticeMsg = ref<string | null>(null);
const errorMsg = ref<string | null>(null);

const jobs = ref<LoopJobItem[]>([]);
const visuals = ref<VisualOption[]>([]);
const audios = ref<AudioOption[]>([]);
const albumPresets = ref<AlbumPresetOption[]>([]);
const overlays = ref<OverlayOption[]>([]);
const atmospherePresets = ref<AtmospherePresetOption[]>([
    { id: 'sunset_lake', label: '🌅 Gradien Senja & Danau', description: 'Langit senja hangat keemasan dengan pantulan air danau tenang' },
    { id: 'aurora_night', label: '🌌 Aurora Malam Tenang', description: 'Langit malam indigo dengan pendar aurora hijau-ungu dan pegunungan' },
    { id: 'ocean_moon', label: '🌊 Laut Malam & Bulan', description: 'Ombak laut malam biru dalam dengan cahaya bulan yang lembut' },
    { id: 'retro_synth', label: '🌆 Retro Sunset / Lo-Fi', description: 'Atmosfer matahari retro ungu-amber bergaya animasi lo-fi senja' },
    { id: 'misty_forest', label: '🌲 Kabut Hutan Pagi', description: 'Siluet pegunungan berkabut dengan nuansa hijau pagi yang sejuk' },
    { id: 'warm_amber', label: '🕯️ Bokeh Hangat Lo-Fi', description: 'Gradien ruang malam hangat dengan bokeh cahaya keemasan lembut' },
]);
const visualCategoryFilter = ref<'music' | 'all'>('music');
const generatingPresetId = ref<string | null>(null);
const aiVisualStyle = ref<'auto' | 'nature' | 'gradient' | 'retro_lofi' | 'luxury_lounge' | 'cozy_cafe'>('auto');
const generatingAiVisual = ref<boolean>(false);

const elementPresets = ref<ElementPresetOption[]>([
    { id: 'butterfly', label: '🦋 Kupu-kupu Terbang', description: 'Kupu-kupu mengepak lembut & melayang di sekitar tanaman/bunga', default_scale_pct: 11 },
    { id: 'coffee_steam', label: '☕ Uap Kopi Hangat', description: 'Kepulan uap tipis lembut naik perlahan dari cangkir kopi', default_scale_pct: 12 },
    { id: 'fireplace_sparks', label: '🔥 Api Perapian & Bara', description: 'Nyala api perapian & percikan bara hangat', default_scale_pct: 16 },
    { id: 'candle_flame', label: '🕯️ Cahaya Lilin / Lampu', description: 'Sinar api lilin hangat bergoyang halus untuk meja kafe/kamar', default_scale_pct: 9 },
    { id: 'gold_dust', label: '🪄 Debu Emas Melayang', description: 'Partikel emas halus berkilau melayang tenang', default_scale_pct: 28 },
    { id: 'bokeh_lights', label: '✨ Bokeh Cahaya Hangat', description: 'Pendar cahaya bokeh keemasan berkedip pelan', default_scale_pct: 22 },
    { id: 'falling_leaves', label: '🍂 Daun Berguguran', description: 'Daun musim gugur jatuh perlahan & bergoyang ditiup angin', default_scale_pct: 24 },
    { id: 'snow_petals', label: '🌸 Kelopak / Salju Lembut', description: 'Kelopak bunga sakura atau butiran salju halus melayang pelan', default_scale_pct: 26 },
    { id: 'water_shimmer', label: '🌊 Kilau Riak Air', description: 'Pantulan cahaya matahari/bulan berkilau pelan di permukaan air', default_scale_pct: 28 },
]);
const elementLayers = ref<ElementLayerItem[]>([]);
const selectedElementId = ref<string | null>(null);
const uploadingCustomElement = ref<boolean>(false);
const ytChannels = ref<Array<{ uuid: string; channel_title: string; category_tag: string }>>([]);
const selectedYtChannelUuid = ref<string>('');
const uploadingYtUuid = ref<string | null>(null);

// Form state
const title = ref('Musik Relaksasi Tidur Dalam — 5 Jam');
const selectedVisualUuid = ref<string>('');
const selectedAudioUuids = ref<string[]>([]);
const targetMinutes = ref<number>(300);
const aspectRatio = ref<'16:9' | '9:16' | '1:1'>('16:9');
const renderProfile = ref<'compact_720p' | 'sharp_1080p' | 'stream_copy_raw'>('compact_720p');
type VisualLoopModeType = 'static' | 'boomerang' | 'forward' | 'zoom_out' | 'pan_lr' | 'pan_ud' | 'cinematic_float' | 'pulse_glow' | 'random';
const visualLoopMode = ref<VisualLoopModeType>('boomerang');
const visualLoopModes: Array<{ value: VisualLoopModeType; label: string; short: string }> = [
    { value: 'static', label: '🖼️ Statis Tanpa Efek (Diam 100%)', short: '🖼️ Statis' },
    { value: 'boomerang', label: '🔄 Boomerang Mulus (Zoom In-Out)', short: '🔄 Boomerang' },
    { value: 'forward', label: '⏩ Zoom Masuk Pelan (Push In)', short: '⏩ Zoom In' },
    { value: 'zoom_out', label: '⏪ Zoom Mundur Pelan (Pull Out)', short: '⏪ Zoom Out' },
    { value: 'pan_lr', label: '↔️ Geser Kiri ↔ Kanan Mulus', short: '↔️ Pan L-R' },
    { value: 'pan_ud', label: '↕️ Gerak Atas ↔ Bawah Mulus', short: '↕️ Pan U-D' },
    { value: 'cinematic_float', label: '🌊 Melayang Sinematik (Float)', short: '🌊 Float' },
    { value: 'pulse_glow', label: '💫 Napas Cahaya Lembut (Pulse)', short: '💫 Pulse Glow' },
    { value: 'random', label: '🎲 Acak Variasi Otomatis', short: '🎲 Acak Gerak' },
];
const ambience = ref<'none' | 'rain' | 'ocean' | 'fireplace' | 'night'>('rain');
const ambienceVolume = ref<number>(18);
const antiClaim = ref<boolean>(false);
const seamlessAudioLoop = ref<boolean>(true);

const builtInOverlays = ref<string[]>(['rain']);
const builtinOpacity = ref<number>(75);

const customOverlayUuid = ref<string>('');
const customOverlayBlend = ref<'screen' | 'normal'>('screen');
const customOverlayPos = ref<'full' | 'c' | 'tr' | 'tl' | 'br' | 'bl' | 'tc' | 'bc'>('full');
const customOverlayScalePct = ref<number>(100);
const customOverlayOpacity = ref<number>(65);

const logoAssetUuid = ref<string>('');
const logoPosition = ref<'tr' | 'tl' | 'br' | 'bl' | 'tc' | 'c'>('tr');
const logoScalePct = ref<number>(12);
const logoOpacity = ref<number>(90);

const visualizerStyle = ref<'none' | 'bars' | 'wave' | 'cline'>('none');
const visualizerColor = ref<string>('#fbbf24');
const visualizerPosition = ref<'bc' | 'c' | 'tc'>('bc');
const visualizerOpacity = ref<number>(85);

const autoDriveCleanup = ref<boolean>(props.driveConnected);

const builtInPresetList = [
    { id: 'rain', label: '🌧️ Hujan Rintik' },
    { id: 'smoke', label: '💨 Asap / Kabut Halus' },
    { id: 'clouds', label: '☁️ Awan Bergerak' },
    { id: 'stars', label: '✨ Bintang Berkelip' },
    { id: 'fireflies', label: '🪲 Kunang-kunang' },
];

const durationPresets = [
    { minutes: 30, label: '30 Menit' },
    { minutes: 60, label: '1 Jam' },
    { minutes: 180, label: '3 Jam' },
    { minutes: 300, label: '5 Jam' },
    { minutes: 600, label: '10 Jam' },
];

const selectedVisual = computed(() => visuals.value.find((v) => v.uuid === selectedVisualUuid.value) || null);
const musicVisualCount = computed(() => visuals.value.filter((v) => (v.category ?? 'music') !== 'story').length);
const filteredVisuals = computed(() => {
    if (visualCategoryFilter.value === 'all') return visuals.value;
    return visuals.value.filter((v) => (v.category ?? 'music') !== 'story');
});
const selectedCustomOverlay = computed(() => overlays.value.find((o) => o.uuid === customOverlayUuid.value) || null);
const selectedLogo = computed(() => overlays.value.find((o) => o.uuid === logoAssetUuid.value) || null);
const selectedAudios = computed(() =>
    selectedAudioUuids.value
        .map((uuid) => audios.value.find((a) => a.asset_uuid === uuid))
        .filter((a): a is AudioOption => Boolean(a)),
);
const audioSearchQuery = ref<string>('');
const filteredAudios = computed(() => {
    const q = audioSearchQuery.value.trim().toLowerCase();
    const list = q
        ? audios.value.filter(
              (a) => a.title.toLowerCase().includes(q) || (a.styles ?? '').toLowerCase().includes(q),
          )
        : audios.value;
    // Always float currently selected tracks to the top so linked/picked tracks are visible immediately
    return [...list].sort((a, b) => {
        const aSel = selectedAudioUuids.value.includes(a.asset_uuid) ? 0 : 1;
        const bSel = selectedAudioUuids.value.includes(b.asset_uuid) ? 0 : 1;
        return aSel - bSel;
    });
});

const hasModifiers = computed(() =>
    builtInOverlays.value.length > 0
    || Boolean(customOverlayUuid.value)
    || Boolean(logoAssetUuid.value)
    || elementLayers.value.length > 0
    || visualizerStyle.value !== 'none'
    || visualLoopMode.value === 'boomerang'
    || selectedVisual.value?.kind === 'image',
);

const estimatedSizeMb = computed(() => {
    const hours = targetMinutes.value / 60;
    const perHour = renderProfile.value === 'sharp_1080p' ? 320 : 185;
    return Math.round(hours * perHour);
});

// ---------------- Live Composite Preview State ----------------
const previewStageEl = ref<HTMLElement | null>(null);
const previewParticleCanvas = ref<HTMLCanvasElement | null>(null);
const previewElementsCanvas = ref<HTMLCanvasElement | null>(null);
const previewVisualizerCanvas = ref<HTMLCanvasElement | null>(null);
const previewAudioEl = ref<HTMLAudioElement | null>(null);
const previewTrackIndex = ref<number>(0);
const previewPlaying = ref<boolean>(false);
const previewCurrentSec = ref<number>(0);
const previewDurationSec = ref<number>(0);
const previewAmbienceEnabled = ref<boolean>(true);
const expandedJobPreviewUuid = ref<string | null>(null);

const currentPreviewAudio = computed<AudioOption | null>(() => {
    if (selectedAudios.value.length === 0) return null;
    const idx = Math.min(previewTrackIndex.value, selectedAudios.value.length - 1);
    return selectedAudios.value[Math.max(0, idx)] || null;
});

const previewStageClass = computed(() => {
    if (aspectRatio.value === '9:16') return 'mx-auto w-full max-w-[230px] aspect-[9/16]';
    if (aspectRatio.value === '1:1') return 'mx-auto w-full max-w-[340px] aspect-square';
    return 'w-full aspect-video';
});

function positionClassFor(pos: string, isFullAllowed = false): string {
    if (isFullAllowed && pos === 'full') return 'inset-0 h-full w-full';
    switch (pos) {
        case 'tl': return 'top-[3.5%] left-[3.5%]';
        case 'tr': return 'top-[3.5%] right-[3.5%]';
        case 'bl': return 'bottom-[3.5%] left-[3.5%]';
        case 'br': return 'bottom-[3.5%] right-[3.5%]';
        case 'tc': return 'top-[3.5%] left-1/2 -translate-x-1/2';
        case 'bc': return 'bottom-[3.5%] left-1/2 -translate-x-1/2';
        case 'c':
        default:
            return 'top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2';
    }
}

const visualizerBoxClass = computed(() => {
    if (visualizerPosition.value === 'tc') return 'top-[5%] left-[14%] w-[72%] h-[16%]';
    if (visualizerPosition.value === 'c') return 'top-[42%] left-[14%] w-[72%] h-[16%]';
    return 'bottom-[5%] left-[14%] w-[72%] h-[16%]';
});

function formatTimeSec(sec: number): string {
    const s = Math.max(0, Math.floor(sec || 0));
    const m = Math.floor(s / 60);
    const rem = s % 60;
    return `${String(m).padStart(2, '0')}:${String(rem).padStart(2, '0')}`;
}

// Web Audio API (Analyser + Optional Ambience Synthesis)
let audioCtx: AudioContext | null = null;
let analyserNode: AnalyserNode | null = null;
let mediaSourceConnected = false;
let freqData: Uint8Array<ArrayBuffer> | null = null;
let timeData: Uint8Array<ArrayBuffer> | null = null;
let ambienceGainNode: GainNode | null = null;
let ambienceFilterNode: BiquadFilterNode | null = null;
let ambienceNoiseNode: AudioBufferSourceNode | null = null;

function ensureAudioGraph(): void {
    if (typeof window === 'undefined' || !previewAudioEl.value) return;
    if (!audioCtx) {
        const Ctx = window.AudioContext || (window as unknown as { webkitAudioContext: typeof AudioContext }).webkitAudioContext;
        if (!Ctx) return;
        audioCtx = new Ctx();
        analyserNode = audioCtx.createAnalyser();
        analyserNode.fftSize = 256;
        analyserNode.smoothingTimeConstant = 0.78;
        freqData = new Uint8Array(new ArrayBuffer(analyserNode.frequencyBinCount));
        timeData = new Uint8Array(new ArrayBuffer(analyserNode.frequencyBinCount));
    }
    if (audioCtx && analyserNode && !mediaSourceConnected) {
        try {
            const src = audioCtx.createMediaElementSource(previewAudioEl.value);
            src.connect(analyserNode);
            analyserNode.connect(audioCtx.destination);
            mediaSourceConnected = true;
        } catch {
            // Audio element plays directly even if MediaElementSource cannot attach
        }
    }
    syncAmbienceAudio();
}

function stopAmbienceAudio(): void {
    if (ambienceNoiseNode) {
        try {
            ambienceNoiseNode.stop();
            ambienceNoiseNode.disconnect();
        } catch {
            // ignore
        }
        ambienceNoiseNode = null;
    }
    if (ambienceGainNode) {
        ambienceGainNode.disconnect();
        ambienceGainNode = null;
    }
    if (ambienceFilterNode) {
        ambienceFilterNode.disconnect();
        ambienceFilterNode = null;
    }
}

function syncAmbienceAudio(): void {
    if (!audioCtx || !previewPlaying.value || !previewAmbienceEnabled.value || ambience.value === 'none') {
        stopAmbienceAudio();
        return;
    }

    if (!ambienceNoiseNode) {
        const bufferSize = audioCtx.sampleRate * 2;
        const buffer = audioCtx.createBuffer(1, bufferSize, audioCtx.sampleRate);
        const data = buffer.getChannelData(0);
        let b0 = 0, b1 = 0, b2 = 0;
        for (let i = 0; i < bufferSize; i++) {
            const white = Math.random() * 2 - 1;
            b0 = 0.997 * b0 + white * 0.029;
            b1 = 0.985 * b1 + white * 0.032;
            b2 = 0.950 * b2 + white * 0.048;
            data[i] = (b0 + b1 + b2 + white * 0.08) * 0.32;
        }
        ambienceNoiseNode = audioCtx.createBufferSource();
        ambienceNoiseNode.buffer = buffer;
        ambienceNoiseNode.loop = true;

        ambienceFilterNode = audioCtx.createBiquadFilter();
        ambienceGainNode = audioCtx.createGain();
        ambienceNoiseNode.connect(ambienceFilterNode);
        ambienceFilterNode.connect(ambienceGainNode);
        ambienceGainNode.connect(audioCtx.destination);
        ambienceNoiseNode.start();
    }

    if (ambienceFilterNode && ambienceGainNode) {
        const filterCfg = {
            rain: { type: 'bandpass' as BiquadFilterType, freq: 1850, gain: 0.45 },
            ocean: { type: 'lowpass' as BiquadFilterType, freq: 420, gain: 0.7 },
            fireplace: { type: 'lowpass' as BiquadFilterType, freq: 680, gain: 0.5 },
            night: { type: 'bandpass' as BiquadFilterType, freq: 3400, gain: 0.25 },
        }[ambience.value] || { type: 'lowpass' as BiquadFilterType, freq: 1000, gain: 0.4 };

        ambienceFilterNode.type = filterCfg.type;
        ambienceFilterNode.frequency.setValueAtTime(filterCfg.freq, audioCtx.currentTime);
        ambienceGainNode.gain.setValueAtTime((ambienceVolume.value / 100) * filterCfg.gain, audioCtx.currentTime);
    }
}

async function togglePreviewPlayback(): Promise<void> {
    const el = previewAudioEl.value;
    if (!el || !currentPreviewAudio.value) return;

    ensureAudioGraph();
    if (audioCtx && audioCtx.state === 'suspended') {
        await audioCtx.resume().catch(() => {});
    }

    if (previewPlaying.value) {
        el.pause();
        previewPlaying.value = false;
        stopAmbienceAudio();
    } else {
        try {
            el.playbackRate = antiClaim.value ? 1.02 : 1.0;
            await el.play();
            previewPlaying.value = true;
            syncAmbienceAudio();
        } catch {
            previewPlaying.value = false;
        }
    }
}

function stepPreviewTrack(delta: number): void {
    const len = selectedAudios.value.length;
    if (len === 0) return;
    previewTrackIndex.value = (previewTrackIndex.value + delta + len) % len;
}

function onPreviewTimeUpdate(): void {
    if (!previewAudioEl.value) return;
    previewCurrentSec.value = previewAudioEl.value.currentTime || 0;
    previewDurationSec.value = Number.isFinite(previewAudioEl.value.duration) ? previewAudioEl.value.duration : 0;
}

function seekPreviewAudio(e: Event): void {
    const val = Number((e.target as HTMLInputElement).value);
    if (previewAudioEl.value && Number.isFinite(val)) {
        previewAudioEl.value.currentTime = val;
        previewCurrentSec.value = val;
    }
}

watch(selectedAudios, (list) => {
    if (previewTrackIndex.value >= list.length) {
        previewTrackIndex.value = Math.max(0, list.length - 1);
    }
    if (list.length === 0 && previewPlaying.value && previewAudioEl.value) {
        previewAudioEl.value.pause();
        previewPlaying.value = false;
        stopAmbienceAudio();
    }
});

watch(currentPreviewAudio, async (next) => {
    previewCurrentSec.value = 0;
    previewDurationSec.value = next?.duration_seconds || 0;
    if (previewPlaying.value && previewAudioEl.value && next) {
        previewAudioEl.value.load();
        try {
            previewAudioEl.value.playbackRate = antiClaim.value ? 1.02 : 1.0;
            await previewAudioEl.value.play();
        } catch {
            previewPlaying.value = false;
        }
    }
});

watch([ambience, ambienceVolume, previewAmbienceEnabled], () => {
    syncAmbienceAudio();
});

watch(antiClaim, (val) => {
    if (previewAudioEl.value) {
        previewAudioEl.value.playbackRate = val ? 1.02 : 1.0;
    }
});

// Deterministic Particle & Visualizer Animation Loop
let rafId: number | null = null;
const rainDrops = Array.from({ length: 70 }, (_, i) => ({
    x: ((i * 73) % 100) / 100,
    y: ((i * 41) % 100) / 100,
    len: 0.03 + (i % 5) * 0.012,
    speed: 0.9 + (i % 7) * 0.18,
}));
const mistPuffs = Array.from({ length: 18 }, (_, i) => ({
    x: ((i * 59) % 100) / 100,
    y: ((i * 83) % 100) / 100,
    r: 0.1 + (i % 4) * 0.05,
    speed: 0.02 + (i % 3) * 0.012,
}));
const starSeeds = Array.from({ length: 55 }, (_, i) => ({
    x: ((i * 97) % 100) / 100,
    y: ((i * 61) % 100) / 100,
    r: 0.8 + (i % 3) * 0.7,
    phase: i * 0.7,
}));
const fireflySeeds = Array.from({ length: 24 }, (_, i) => ({
    x: ((i * 47) % 100) / 100,
    y: ((i * 89) % 100) / 100,
    phase: i * 1.1,
    speed: 0.04 + (i % 4) * 0.015,
}));

function startPreviewAnimationLoop(): void {
    if (typeof window === 'undefined' || rafId !== null) return;
    let lastTs = performance.now();

    const tick = (now: number): void => {
        const dt = Math.min(0.08, Math.max(0.008, (now - lastTs) / 1000));
        lastTs = now;
        const t = now / 1000;

        // 1) Draw built-in particle overlays
        const pCanvas = previewParticleCanvas.value;
        if (pCanvas) {
            const rect = pCanvas.getBoundingClientRect();
            const targetW = Math.max(320, Math.round(rect.width || 480));
            const targetH = Math.max(180, Math.round(rect.height || 270));
            if (pCanvas.width !== targetW || pCanvas.height !== targetH) {
                pCanvas.width = targetW;
                pCanvas.height = targetH;
            }
            const ctx = pCanvas.getContext('2d');
            if (ctx) {
                ctx.clearRect(0, 0, targetW, targetH);
                const alpha = Math.max(0.2, Math.min(1, builtinOpacity.value / 100));

                if (builtInOverlays.value.includes('rain')) {
                    ctx.save();
                    ctx.strokeStyle = `rgba(205, 228, 255, ${(0.55 * alpha).toFixed(2)})`;
                    ctx.lineWidth = 1.25;
                    ctx.beginPath();
                    for (const d of rainDrops) {
                        d.y = (d.y + dt * d.speed) % 1;
                        d.x = (d.x - dt * d.speed * 0.14 + 1) % 1;
                        const px = d.x * targetW;
                        const py = d.y * targetH;
                        const lenPx = d.len * targetH;
                        ctx.moveTo(px, py);
                        ctx.lineTo(px - lenPx * 0.16, py + lenPx);
                    }
                    ctx.stroke();
                    ctx.restore();
                }

                if (builtInOverlays.value.includes('clouds')) {
                    ctx.save();
                    for (let i = 0; i < 6; i++) {
                        const cx = (((t * (0.025 + i * 0.004) + i * 0.22) % 1.4) - 0.2) * targetW;
                        const cy = (0.14 + (i % 3) * 0.16) * targetH;
                        const rx = targetW * (0.2 + (i % 2) * 0.08);
                        const grad = ctx.createRadialGradient(cx, cy, 4, cx, cy, rx);
                        grad.addColorStop(0, `rgba(235, 242, 255, ${(0.22 * alpha).toFixed(2)})`);
                        grad.addColorStop(1, 'rgba(235, 242, 255, 0)');
                        ctx.fillStyle = grad;
                        ctx.beginPath();
                        ctx.ellipse(cx, cy, rx, rx * 0.42, 0, 0, Math.PI * 2);
                        ctx.fill();
                    }
                    ctx.restore();
                }

                if (builtInOverlays.value.includes('smoke')) {
                    ctx.save();
                    for (const m of mistPuffs) {
                        m.y = (m.y - dt * m.speed + 1) % 1;
                        const mx = (m.x + Math.sin(t * 0.4 + m.r * 20) * 0.03) * targetW;
                        const my = m.y * targetH;
                        const rad = m.r * targetW;
                        const grad = ctx.createRadialGradient(mx, my, 2, mx, my, rad);
                        grad.addColorStop(0, `rgba(226, 232, 240, ${(0.18 * alpha).toFixed(2)})`);
                        grad.addColorStop(1, 'rgba(226, 232, 240, 0)');
                        ctx.fillStyle = grad;
                        ctx.beginPath();
                        ctx.arc(mx, my, rad, 0, Math.PI * 2);
                        ctx.fill();
                    }
                    ctx.restore();
                }

                if (builtInOverlays.value.includes('stars')) {
                    ctx.save();
                    for (const st of starSeeds) {
                        const twinkle = 0.35 + 0.65 * (0.5 + 0.5 * Math.sin(t * 2.2 + st.phase));
                        ctx.fillStyle = `rgba(255, 250, 220, ${(twinkle * alpha).toFixed(2)})`;
                        ctx.beginPath();
                        ctx.arc(st.x * targetW, st.y * targetH, st.r, 0, Math.PI * 2);
                        ctx.fill();
                    }
                    ctx.restore();
                }

                if (builtInOverlays.value.includes('fireflies')) {
                    ctx.save();
                    for (const ff of fireflySeeds) {
                        ff.y = (ff.y - dt * ff.speed + 1) % 1;
                        const fx = ((ff.x + Math.sin(t * 1.1 + ff.phase) * 0.03 + 1) % 1) * targetW;
                        const fy = ff.y * targetH;
                        const pulse = 0.4 + 0.6 * (0.5 + 0.5 * Math.sin(t * 3 + ff.phase));
                        const glow = ctx.createRadialGradient(fx, fy, 1, fx, fy, 10);
                        glow.addColorStop(0, `rgba(253, 224, 71, ${(0.95 * pulse * alpha).toFixed(2)})`);
                        glow.addColorStop(1, 'rgba(251, 191, 36, 0)');
                        ctx.fillStyle = glow;
                        ctx.beginPath();
                        ctx.arc(fx, fy, 10, 0, Math.PI * 2);
                        ctx.fill();
                    }
                    ctx.restore();
                }
            }
        }

        // 1.5) Draw Draggable Animated Element Layers (butterfly, steam, embers, leaves, gold dust, candle, water shimmer)
        const elCanvas = previewElementsCanvas.value;
        if (elCanvas) {
            const rect = elCanvas.getBoundingClientRect();
            const ew = Math.max(320, Math.round(rect.width || 480));
            const eh = Math.max(180, Math.round(rect.height || 270));
            if (elCanvas.width !== ew || elCanvas.height !== eh) {
                elCanvas.width = ew;
                elCanvas.height = eh;
            }
            const ctx = elCanvas.getContext('2d');
            if (ctx) {
                ctx.clearRect(0, 0, ew, eh);
                for (const layer of elementLayers.value) {
                    if (layer.kind !== 'preset' || !layer.preset) continue;
                    const spd = Math.max(0.3, Math.min(2.5, layer.speed || 1));
                    const alpha = Math.max(0.15, Math.min(1, (layer.opacity || 90) / 100));
                    const sizeW = Math.max(24, (ew * (layer.scale_pct || 12)) / 100);
                    let cx = (ew * layer.x_pct) / 100;
                    let cy = (eh * layer.y_pct) / 100;

                    ctx.save();
                    ctx.globalAlpha = alpha;

                    if (layer.preset === 'butterfly') {
                        cx += Math.sin(t * 1.4 * spd) * (ew * 0.035);
                        cy += Math.cos(t * 2.1 * spd) * (eh * 0.022);
                        const flap = 0.22 + 0.78 * (0.5 + 0.5 * Math.cos(t * 9.5 * spd));
                        ctx.translate(cx, cy);
                        ctx.rotate(-0.32 + Math.sin(t * 2.5 * spd) * 0.12);
                        const s = sizeW * 0.45;
                        const halo = ctx.createRadialGradient(0, 0, 2, 0, 0, s * 1.15);
                        halo.addColorStop(0, 'rgba(253, 224, 71, 0.28)');
                        halo.addColorStop(1, 'rgba(253, 224, 71, 0)');
                        ctx.fillStyle = halo;
                        ctx.beginPath();
                        ctx.arc(0, 0, s * 1.15, 0, Math.PI * 2);
                        ctx.fill();

                        for (const side of [-1, 1]) {
                            ctx.fillStyle = '#fb923c';
                            ctx.beginPath();
                            ctx.moveTo(side * 2, -s * 0.14);
                            ctx.bezierCurveTo(side * s * flap, -s * 0.9, side * s * 1.1 * flap, -s * 0.1, side * s * 0.7 * flap, s * 0.16);
                            ctx.closePath();
                            ctx.fill();

                            ctx.fillStyle = '#fde047';
                            ctx.beginPath();
                            ctx.ellipse(side * s * 0.45 * flap, -s * 0.24, Math.max(1.5, s * 0.34 * flap), s * 0.2, 0, 0, Math.PI * 2);
                            ctx.fill();

                            ctx.fillStyle = '#9a3412';
                            ctx.beginPath();
                            ctx.moveTo(side * 2, 2);
                            ctx.quadraticCurveTo(side * s * 0.75 * flap, s * 0.25, side * s * 0.55 * flap, s * 0.65);
                            ctx.lineTo(side * 2, s * 0.3);
                            ctx.closePath();
                            ctx.fill();
                        }
                        ctx.fillStyle = '#2d190c';
                        ctx.fillRect(-1.5, -s * 0.35, 3, s * 0.7);
                    } else if (layer.preset === 'coffee_steam') {
                        const sH = sizeW * 1.35;
                        for (let wIdx = 0; wIdx < 3; wIdx++) {
                            for (let k = 0; k < 10; k++) {
                                const prog = ((k / 10) + t * 0.38 * spd + wIdx / 3) % 1;
                                const px = cx + (wIdx - 1) * (sizeW * 0.2) + Math.sin(prog * Math.PI * 3 + wIdx) * (sizeW * 0.16);
                                const py = cy + sH * 0.45 - prog * sH * 0.9;
                                const env = Math.sin(prog * Math.PI);
                                const rad = sizeW * (0.09 + prog * 0.15);
                                const g = ctx.createRadialGradient(px, py, 1, px, py, rad);
                                g.addColorStop(0, `rgba(255, 250, 245, ${(0.34 * env).toFixed(2)})`);
                                g.addColorStop(1, 'rgba(255, 250, 245, 0)');
                                ctx.fillStyle = g;
                                ctx.beginPath();
                                ctx.arc(px, py, rad, 0, Math.PI * 2);
                                ctx.fill();
                            }
                        }
                    } else if (layer.preset === 'falling_leaves' || layer.preset === 'snow_petals') {
                        const isSnow = layer.preset === 'snow_petals';
                        const count = isSnow ? 12 : 6;
                        for (let i = 0; i < count; i++) {
                            const prog = ((t * 0.22 * spd) + i / count) % 1;
                            const lx = cx + ((i % 4) - 1.5) * (sizeW * 0.24) + Math.sin(prog * Math.PI * 3 + i) * (sizeW * 0.14);
                            const ly = cy - sizeW * 0.48 + prog * sizeW * 0.96;
                            const env = Math.sin(prog * Math.PI);
                            ctx.save();
                            ctx.globalAlpha = alpha * env;
                            ctx.translate(lx, ly);
                            ctx.rotate(prog * Math.PI * 2 + i);
                            ctx.fillStyle = isSnow ? (i % 2 === 0 ? '#fbcfe8' : '#f1f5f9') : (i % 2 === 0 ? '#ea580c' : '#f59e0b');
                            ctx.beginPath();
                            ctx.ellipse(0, 0, isSnow ? 3.5 : 5.5, isSnow ? 2.5 : 3.2, 0, 0, Math.PI * 2);
                            ctx.fill();
                            ctx.restore();
                        }
                    } else if (layer.preset === 'bokeh_lights' || layer.preset === 'gold_dust') {
                        const isGold = layer.preset === 'gold_dust';
                        const count = isGold ? 14 : 6;
                        for (let i = 0; i < count; i++) {
                            const prog = ((t * 0.16 * spd) + i / count) % 1;
                            const bx = cx + Math.sin(i * 2.1 + t * 0.6 * spd) * (sizeW * 0.42);
                            const by = isGold
                                ? (cy + sizeW * 0.45 - prog * sizeW * 0.9)
                                : (cy + Math.cos(i * 1.7 + t * 0.5 * spd) * (sizeW * 0.36));
                            const pulse = 0.35 + 0.65 * (0.5 + 0.5 * Math.sin(t * 2.4 * spd + i * 1.2));
                            const r = isGold ? 2.5 + (i % 3) * 1.5 : sizeW * (0.12 + (i % 3) * 0.05);
                            const g = ctx.createRadialGradient(bx, by, 0.5, bx, by, r * (isGold ? 2.5 : 1));
                            g.addColorStop(0, `rgba(253, 224, 71, ${(0.7 * pulse).toFixed(2)})`);
                            g.addColorStop(1, 'rgba(251, 191, 36, 0)');
                            ctx.fillStyle = g;
                            ctx.beginPath();
                            ctx.arc(bx, by, r * (isGold ? 2.5 : 1), 0, Math.PI * 2);
                            ctx.fill();
                        }
                    } else if (layer.preset === 'candle_flame' || layer.preset === 'fireplace_sparks') {
                        const isFireplace = layer.preset === 'fireplace_sparks';
                        const flames = isFireplace ? 5 : 1;
                        for (let f = 0; f < flames; f++) {
                            const fx = isFireplace ? cx + (f - 2) * (sizeW * 0.18) : cx;
                            const fy = cy + (isFireplace ? sizeW * 0.1 : 0);
                            const pulse = 0.8 + 0.2 * Math.sin(t * 8 * spd + f * 1.4);
                            const glowR = sizeW * (isFireplace ? 0.28 : 0.55) * pulse;
                            const g = ctx.createRadialGradient(fx, fy, 1, fx, fy, glowR);
                            g.addColorStop(0, 'rgba(253, 186, 116, 0.72)');
                            g.addColorStop(1, 'rgba(249, 115, 22, 0)');
                            ctx.fillStyle = g;
                            ctx.beginPath();
                            ctx.arc(fx, fy, glowR, 0, Math.PI * 2);
                            ctx.fill();

                            ctx.fillStyle = '#fef08a';
                            ctx.beginPath();
                            ctx.moveTo(fx + Math.sin(t * 10 * spd + f) * 2, fy - glowR * 0.68);
                            ctx.lineTo(fx + glowR * 0.24, fy + glowR * 0.15);
                            ctx.lineTo(fx - glowR * 0.24, fy + glowR * 0.15);
                            ctx.closePath();
                            ctx.fill();
                        }
                    } else if (layer.preset === 'water_shimmer') {
                        for (let r = 0; r < 8; r++) {
                            const ry = cy + (r - 3.5) * (sizeW * 0.055);
                            const pulse = 0.3 + 0.7 * (0.5 + 0.5 * Math.sin(t * 2.6 * spd + r * 0.9));
                            const rw = sizeW * (0.4 + (r / 8) * 0.5);
                            const rx = cx + Math.sin(t * 1.4 * spd + r) * (sizeW * 0.08);
                            ctx.fillStyle = `rgba(255, 224, 155, ${(0.55 * pulse).toFixed(2)})`;
                            ctx.fillRect(rx - rw / 2, ry - 1.5, rw, 2.5);
                        }
                    }

                    ctx.restore();
                }
            }
        }

        // 2) Draw Audio Spectrum Visualizer
        const vCanvas = previewVisualizerCanvas.value;
        if (vCanvas && visualizerStyle.value !== 'none') {
            const rect = vCanvas.getBoundingClientRect();
            const vw = Math.max(240, Math.round(rect.width || 340));
            const vh = Math.max(48, Math.round(rect.height || 64));
            if (vCanvas.width !== vw || vCanvas.height !== vh) {
                vCanvas.width = vw;
                vCanvas.height = vh;
            }
            const ctx = vCanvas.getContext('2d');
            if (ctx) {
                ctx.clearRect(0, 0, vw, vh);
                ctx.globalAlpha = Math.max(0.25, Math.min(1, visualizerOpacity.value / 100));
                ctx.fillStyle = visualizerColor.value;
                ctx.strokeStyle = visualizerColor.value;

                let hasLiveAudioData = false;
                if (previewPlaying.value && analyserNode && freqData && timeData) {
                    analyserNode.getByteFrequencyData(freqData);
                    analyserNode.getByteTimeDomainData(timeData);
                    for (let i = 0; i < 24; i++) {
                        if (freqData[i] > 2) {
                            hasLiveAudioData = true;
                            break;
                        }
                    }
                }

                if (visualizerStyle.value === 'bars') {
                    const count = 40;
                    const stepW = vw / count;
                    const barW = Math.max(2, stepW * 0.62);
                    for (let i = 0; i < count; i++) {
                        const val = hasLiveAudioData && freqData
                            ? freqData[Math.min(freqData.length - 1, i * 2)] / 255
                            : (0.22 + 0.55 * (0.5 + 0.5 * Math.sin(t * 3.4 + i * 0.42)) * (0.6 + 0.4 * Math.cos(t * 1.9 - i * 0.2)));
                        const barH = Math.max(3, val * (vh * 0.92));
                        ctx.fillRect(i * stepW + (stepW - barW) / 2, vh - barH, barW, barH);
                    }
                } else if (visualizerStyle.value === 'cline') {
                    const count = 48;
                    const stepW = vw / count;
                    const barW = Math.max(2, stepW * 0.55);
                    for (let i = 0; i < count; i++) {
                        const raw = hasLiveAudioData && timeData
                            ? Math.abs((timeData[Math.min(timeData.length - 1, i * 2)] - 128) / 128) * 1.9
                            : (0.18 + 0.65 * Math.abs(Math.sin(t * 3.1 + i * 0.35) * Math.cos(t * 1.6 + i * 0.15)));
                        const amp = Math.min(1, raw);
                        const h = Math.max(3, amp * (vh * 0.9));
                        ctx.fillRect(i * stepW + (stepW - barW) / 2, (vh - h) / 2, barW, h);
                    }
                } else {
                    ctx.lineWidth = 2.2;
                    ctx.beginPath();
                    const pts = 72;
                    for (let i = 0; i < pts; i++) {
                        const x = (i / (pts - 1)) * vw;
                        const yNorm = hasLiveAudioData && timeData
                            ? (timeData[Math.min(timeData.length - 1, Math.floor((i / pts) * timeData.length))] - 128) / 128
                            : Math.sin(t * 4.5 + i * 0.25) * 0.42 * Math.sin((i / pts) * Math.PI);
                        const y = vh / 2 + yNorm * (vh * 0.45);
                        if (i === 0) ctx.moveTo(x, y);
                        else ctx.lineTo(x, y);
                    }
                    ctx.stroke();
                }
                ctx.globalAlpha = 1;
            }
        }

        rafId = window.requestAnimationFrame(tick);
    };

    rafId = window.requestAnimationFrame(tick);
}

let pollTimer: number | null = null;

async function fetchLoopData(): Promise<void> {
    try {
        const params = typeof window !== 'undefined' ? new URLSearchParams(window.location.search) : null;
        const paramAudio = params?.get('audio_asset_uuid') || '';
        const paramAlbum = params?.get('album_uuid') || '';
        const paramVisual = params?.get('visual_asset_uuid') || '';
        const paramTitle = params?.get('title') || '';

        const res = await api.listMusicLoops(false, paramAudio || undefined);
        jobs.value = res.jobs as unknown as LoopJobItem[];
        visuals.value = res.library.visuals;
        audios.value = res.library.audios;
        albumPresets.value = res.library.album_presets;
        overlays.value = res.library.overlays;
        if (res.library.atmosphere_presets && res.library.atmosphere_presets.length > 0) {
            atmospherePresets.value = res.library.atmosphere_presets;
        }
        if (res.library.element_presets && res.library.element_presets.length > 0) {
            elementPresets.value = res.library.element_presets;
        }

        const matchedAlbum = paramAlbum ? albumPresets.value.find((ap) => ap.uuid === paramAlbum) : null;
        if (matchedAlbum) {
            applyAlbumPreset(matchedAlbum);
        } else if (paramAudio && audios.value.some((a) => a.asset_uuid === paramAudio)) {
            selectedAudioUuids.value = [paramAudio];
            const picked = audios.value.find((a) => a.asset_uuid === paramAudio);
            if (picked) {
                noticeMsg.value = `🎯 Lagu terpilih otomatis: ${picked.title}`;
            }
        } else if (selectedAudioUuids.value.length === 0 && audios.value.length > 0) {
            selectedAudioUuids.value = [audios.value[0].asset_uuid];
        }

        const firstMusicVisual = visuals.value.find((v) => (v.category ?? 'music') !== 'story');
        if (paramVisual && visuals.value.some((v) => v.uuid === paramVisual)) {
            selectedVisualUuid.value = paramVisual;
            const picked = visuals.value.find((v) => v.uuid === paramVisual);
            if (picked?.category === 'story') {
                visualCategoryFilter.value = 'all';
            }
        } else if (!selectedVisualUuid.value && firstMusicVisual) {
            selectedVisualUuid.value = firstMusicVisual.uuid;
        } else if (!selectedVisualUuid.value && visuals.value.length > 0 && firstMusicVisual === undefined) {
            visualCategoryFilter.value = 'music';
        }

        if (paramTitle) {
            title.value = paramTitle;
        }
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        loading.value = false;
    }
}

async function fetchLoopJobsOnly(): Promise<void> {
    try {
        const res = await api.listMusicLoops(true);
        jobs.value = res.jobs as unknown as LoopJobItem[];
        if (errorMsg.value === 'Too Many Attempts.') {
            errorMsg.value = null;
        }
    } catch {
        // Ignore transient poll errors so active render progress isn't disrupted by an alert banner.
    }
}

function startPollingIfNeeded(): void {
    if (pollTimer !== null) return;
    pollTimer = window.setInterval(async () => {
        const active = jobs.value.some((j) => ['queued', 'processing'].includes(j.status));
        if (!active) return;
        await fetchLoopJobsOnly();
    }, 4000);
}

function toggleBuiltInOverlay(id: string): void {
    if (builtInOverlays.value.includes(id)) {
        builtInOverlays.value = builtInOverlays.value.filter((x) => x !== id);
    } else {
        builtInOverlays.value = [...builtInOverlays.value, id];
    }
}

function toggleAudioUuid(uuid: string): void {
    if (selectedAudioUuids.value.includes(uuid)) {
        selectedAudioUuids.value = selectedAudioUuids.value.filter((x) => x !== uuid);
    } else {
        selectedAudioUuids.value = [...selectedAudioUuids.value, uuid];
    }
}

function applyAlbumPreset(preset: AlbumPresetOption): void {
    selectedAudioUuids.value = [...preset.audio_asset_uuids];
    if (preset.suggested_visual_uuid) {
        selectedVisualUuid.value = preset.suggested_visual_uuid;
    }
    title.value = `${preset.title} — Loop ${Math.round(targetMinutes.value / 60)} Jam`;
    noticeMsg.value = `Memilih ${preset.track_count} lagu dari album "${preset.title}".`;
}

async function handleFileUpload(role: 'visual' | 'audio' | 'overlay' | 'logo', e: Event): Promise<void> {
    const input = e.target as HTMLInputElement;
    const file = input.files?.[0];
    if (!file) return;
    input.value = '';

    uploadingRole.value = role;
    errorMsg.value = null;
    noticeMsg.value = null;

    try {
        const res = await api.uploadMusicLoopAsset(role, file);
        const asset = res.asset;
        if (role === 'visual') {
            visuals.value = [asset, ...visuals.value];
            selectedVisualUuid.value = asset.uuid;
        } else if (role === 'audio') {
            audios.value = [
                {
                    asset_uuid: asset.uuid,
                    title: asset.name,
                    styles: 'Upload Mandiri',
                    duration_seconds: asset.duration_ms ? Math.round(asset.duration_ms / 1000) : null,
                    source: 'upload',
                    url: asset.url,
                },
                ...audios.value,
            ];
            selectedAudioUuids.value = [...selectedAudioUuids.value, asset.uuid];
        } else if (role === 'overlay') {
            overlays.value = [asset, ...overlays.value];
            customOverlayUuid.value = asset.uuid;
        } else if (role === 'logo') {
            overlays.value = [asset, ...overlays.value];
            logoAssetUuid.value = asset.uuid;
        }
        noticeMsg.value = `Berkas "${asset.name}" berhasil diunggah dan dipilih!`;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        uploadingRole.value = null;
    }
}

async function handleCreatePresetVisual(presetId: string): Promise<void> {
    generatingPresetId.value = presetId;
    errorMsg.value = null;
    noticeMsg.value = null;
    try {
        const res = await api.createMusicLoopPresetVisual(presetId, aspectRatio.value);
        visuals.value = [res.asset, ...visuals.value];
        visualCategoryFilter.value = 'music';
        selectedVisualUuid.value = res.asset.uuid;
        noticeMsg.value = res.message;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        generatingPresetId.value = null;
    }
}

async function handleGenerateAiVisual(): Promise<void> {
    generatingAiVisual.value = true;
    errorMsg.value = null;
    noticeMsg.value = null;
    try {
        const songTitle = currentPreviewAudio.value?.title || title.value.trim();
        const songStyles = currentPreviewAudio.value?.styles || '';
        const res = await api.generateMusicLoopAiVisual({
            style: aiVisualStyle.value,
            aspect_ratio: aspectRatio.value,
            music_title: songTitle,
            music_styles: songStyles,
            ambience: ambience.value,
        });
        visuals.value = [res.asset, ...visuals.value];
        visualCategoryFilter.value = 'music';
        selectedVisualUuid.value = res.asset.uuid;
        noticeMsg.value = res.message;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        generatingAiVisual.value = false;
    }
}

function addPresetElementLayer(preset: ElementPresetOption): void {
    const offset = (elementLayers.value.length % 5) * 6;
    const id = `el_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`;
    const layer: ElementLayerItem = {
        id,
        kind: 'preset',
        preset: preset.id,
        asset_uuid: null,
        label: preset.label,
        x_pct: Math.min(82, 42 + offset),
        y_pct: Math.min(80, 40 + offset),
        scale_pct: preset.default_scale_pct || 14,
        opacity: 92,
        blend: 'normal',
        speed: 1.0,
    };
    elementLayers.value = [...elementLayers.value, layer];
    selectedElementId.value = id;
    noticeMsg.value = `Elemen "${preset.label}" ditambahkan — geser (drag & drop) langsung di Preview ke posisi yang diinginkan!`;
}

async function handleUploadCustomElement(e: Event): Promise<void> {
    const input = e.target as HTMLInputElement;
    const file = input.files?.[0];
    if (!file) return;
    input.value = '';
    uploadingCustomElement.value = true;
    errorMsg.value = null;
    try {
        const res = await api.uploadMusicLoopAsset('overlay', file);
        const asset = res.asset;
        overlays.value = [asset, ...overlays.value];
        const id = `el_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`;
        elementLayers.value = [
            ...elementLayers.value,
            {
                id,
                kind: 'custom',
                preset: null,
                asset_uuid: asset.uuid,
                label: asset.name,
                x_pct: 50,
                y_pct: 48,
                scale_pct: 20,
                opacity: 92,
                blend: asset.kind === 'video' ? 'screen' : 'normal',
                speed: 1.0,
            },
        ];
        selectedElementId.value = id;
        noticeMsg.value = `Elemen "${asset.name}" diunggah! Geser posisinya langsung di layar Preview.`;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        uploadingCustomElement.value = false;
    }
}

function removeElementLayer(id: string): void {
    elementLayers.value = elementLayers.value.filter((x) => x.id !== id);
    if (selectedElementId.value === id) {
        selectedElementId.value = elementLayers.value[0]?.id ?? null;
    }
}

function findOverlayAsset(uuid: string | null): OverlayOption | null {
    if (!uuid) return null;
    return overlays.value.find((o) => o.uuid === uuid) || null;
}

const currentLoopModeShort = computed(() => visualLoopModes.find((m) => m.value === visualLoopMode.value)?.short || '🔄 Boomerang');

const previewImageAnimationClass = computed(() => {
    switch (visualLoopMode.value) {
        case 'static':
            return '';
        case 'forward':
            return 'loop-preview-kenburns';
        case 'zoom_out':
            return 'loop-preview-zoom-out';
        case 'pan_lr':
            return 'loop-preview-pan-lr';
        case 'pan_ud':
            return 'loop-preview-pan-ud';
        case 'cinematic_float':
            return 'loop-preview-float';
        case 'pulse_glow':
            return 'loop-preview-pulse-glow';
        case 'random':
            return 'loop-preview-float';
        case 'boomerang':
        default:
            return 'loop-preview-kenburns-boomerang';
    }
});

function randomizeVisualAndEffects(): void {
    const motions: VisualLoopModeType[] = ['boomerang', 'forward', 'zoom_out', 'pan_lr', 'pan_ud', 'cinematic_float', 'pulse_glow'];
    const otherMotions = motions.filter((m) => m !== visualLoopMode.value);
    visualLoopMode.value = otherMotions[Math.floor(Math.random() * otherMotions.length)];

    const musicPool = visuals.value.filter((v) => (v.category ?? 'music') !== 'story');
    if (musicPool.length > 1) {
        const candidates = musicPool.filter((v) => v.uuid !== selectedVisualUuid.value);
        selectedVisualUuid.value = candidates[Math.floor(Math.random() * candidates.length)].uuid;
    }

    const particlePool = ['rain', 'smoke', 'clouds', 'stars', 'fireflies'];
    const useParticle = Math.random() > 0.25;
    if (useParticle) {
        const p1 = particlePool[Math.floor(Math.random() * particlePool.length)];
        builtInOverlays.value = [p1];
    } else {
        builtInOverlays.value = [];
    }

    const visPool: Array<'none' | 'bars' | 'wave' | 'cline'> = ['none', 'bars', 'cline', 'wave'];
    visualizerStyle.value = visPool[Math.floor(Math.random() * visPool.length)];

    noticeMsg.value = `🎲 Kombinasi acak disiapkan: Gerak "${currentLoopModeShort.value}"${builtInOverlays.value.length ? ` + Overlay ${builtInOverlays.value.join(', ')}` : ' (tanpa partikel)'}.`;
}

function applyPureStaticMode(): void {
    visualLoopMode.value = 'static';
    builtInOverlays.value = [];
    visualizerStyle.value = 'none';
    ambience.value = 'none';
    customOverlayUuid.value = '';
    noticeMsg.value = '🖼️ Mode Statis Tanpa Efek aktif: gambar terkunci diam sempurna (tanpa zoom, partikel, atau visualizer).';
}

// Drag & drop state for Element Layers directly on Live Preview
let draggingElementId: string | null = null;

function handleElementPointerDown(layer: ElementLayerItem, e: PointerEvent): void {
    e.preventDefault();
    e.stopPropagation();
    selectedElementId.value = layer.id;
    draggingElementId = layer.id;
    updateDraggingPosition(e);
    window.addEventListener('pointermove', updateDraggingPosition);
    window.addEventListener('pointerup', stopDraggingElement);
}

function updateDraggingPosition(e: PointerEvent): void {
    if (!draggingElementId || !previewStageEl.value) return;
    const rect = previewStageEl.value.getBoundingClientRect();
    if (rect.width <= 0 || rect.height <= 0) return;
    const xPct = Math.max(3, Math.min(97, ((e.clientX - rect.left) / rect.width) * 100));
    const yPct = Math.max(3, Math.min(97, ((e.clientY - rect.top) / rect.height) * 100));
    const target = elementLayers.value.find((l) => l.id === draggingElementId);
    if (target) {
        target.x_pct = Math.round(xPct * 10) / 10;
        target.y_pct = Math.round(yPct * 10) / 10;
    }
}

function stopDraggingElement(): void {
    draggingElementId = null;
    if (typeof window !== 'undefined') {
        window.removeEventListener('pointermove', updateDraggingPosition);
        window.removeEventListener('pointerup', stopDraggingElement);
    }
}

async function handleSubmitLoop(): Promise<void> {
    errorMsg.value = null;
    noticeMsg.value = null;

    if (!selectedVisualUuid.value) {
        errorMsg.value = 'Pilih atau unggah Video Image-to-Video / Gambar visual terlebih dahulu.';
        return;
    }
    if (selectedAudioUuids.value.length === 0) {
        errorMsg.value = 'Pilih minimal 1 lagu MuGen atau unggah file MP3/WAV.';
        return;
    }

    submitting.value = true;
    try {
        const res = await api.createMusicLoop({
            title: title.value.trim(),
            visual_asset_uuid: selectedVisualUuid.value,
            audio_asset_uuids: selectedAudioUuids.value,
            target_duration_minutes: targetMinutes.value,
            aspect_ratio: aspectRatio.value,
            render_profile: renderProfile.value,
            visual_loop_mode: visualLoopMode.value,
            ambience: ambience.value,
            ambience_volume: ambienceVolume.value,
            anti_claim: antiClaim.value,
            seamless_audio_loop: seamlessAudioLoop.value,
            built_in_overlays: builtInOverlays.value,
            builtin_overlay_opacity: builtinOpacity.value,
            custom_overlay_asset_uuid: customOverlayUuid.value || null,
            custom_overlay_opacity: customOverlayOpacity.value,
            custom_overlay_position: customOverlayPos.value,
            custom_overlay_scale_pct: customOverlayScalePct.value,
            custom_overlay_blend: customOverlayBlend.value,
            logo_asset_uuid: logoAssetUuid.value || null,
            logo_position: logoPosition.value,
            logo_scale_pct: logoScalePct.value,
            logo_opacity: logoOpacity.value,
            visualizer_style: visualizerStyle.value,
            visualizer_color: visualizerColor.value,
            visualizer_position: visualizerPosition.value,
            visualizer_opacity: visualizerOpacity.value,
            element_layers: elementLayers.value.map((el) => ({
                kind: el.kind,
                preset: el.preset,
                asset_uuid: el.asset_uuid,
                label: el.label,
                x_pct: el.x_pct,
                y_pct: el.y_pct,
                scale_pct: el.scale_pct,
                opacity: el.opacity,
                blend: el.blend,
                speed: el.speed,
            })),
            auto_drive_cleanup: autoDriveCleanup.value,
        });
        jobs.value = [res.job as unknown as LoopJobItem, ...jobs.value];
        noticeMsg.value = res.message;
        startPollingIfNeeded();
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        submitting.value = false;
    }
}

async function handleDeleteJob(uuid: string): Promise<void> {
    try {
        await api.deleteMusicLoop(uuid);
        jobs.value = jobs.value.filter((j) => j.uuid !== uuid);
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    }
}

function formatBytes(bytes: number | null): string {
    if (!bytes) return '—';
    if (bytes >= 1024 * 1024 * 1024) return `${(bytes / (1024 * 1024 * 1024)).toFixed(2)} GB`;
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

function formatMinutesLabel(mins: number): string {
    if (mins >= 60 && mins % 60 === 0) return `${mins / 60} Jam`;
    if (mins >= 60) return `${Math.floor(mins / 60)}j ${mins % 60}m`;
    return `${mins} Menit`;
}

onMounted(async () => {
    await fetchLoopData();
    try {
        const res = await api.youtubeChannels();
        ytChannels.value = res.channels as unknown as Array<{ uuid: string; channel_title: string; category_tag: string }>;
        selectedYtChannelUuid.value = ytChannels.value[0]?.uuid ?? '';
    } catch {
        // optional
    }
    startPollingIfNeeded();
    startPreviewAnimationLoop();
});

async function handleSendLoopToYoutube(job: LoopJobItem): Promise<void> {
    const chUuid = selectedYtChannelUuid.value || ytChannels.value[0]?.uuid || '';
    if (!chUuid) {
        errorMsg.value = 'Hubungkan channel YouTube dulu di menu 📺 YouTube.';
        return;
    }
    uploadingYtUuid.value = job.uuid;
    errorMsg.value = null;
    try {
        const res = await api.youtubeQueueLoopJob(job.uuid, {
            channel_uuid: chUuid,
            dispatch_now: true,
        });
        noticeMsg.value = res.message;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        uploadingYtUuid.value = null;
    }
}

onBeforeUnmount(() => {
    if (pollTimer !== null) {
        clearInterval(pollTimer);
        pollTimer = null;
    }
    if (rafId !== null) {
        cancelAnimationFrame(rafId);
        rafId = null;
    }
    stopAmbienceAudio();
    stopDraggingElement();
    if (audioCtx) {
        audioCtx.close().catch(() => {});
        audioCtx = null;
    }
});
</script>

<template>
    <div class="grid gap-6 lg:grid-cols-12">
        <!-- LEFT CONFIG PANEL -->
        <section class="space-y-4 rounded-2xl border border-slate-800 bg-slate-900/70 p-5 text-xs lg:col-span-6">
            <div>
                <h2 class="text-sm font-bold text-amber-300">🔁 Studio Looping Relaksasi 1–10 Jam (Ringan Stream-Copy)</h2>
                <p class="mt-1 text-slate-400">
                    Cukup render <strong>1 siklus dasar</strong> (Image-to-Video + Overlay + Visualizer + Logo), lalu sistem menggandakannya ke <strong>1–10 jam</strong> lewat <code>FFmpeg Stream-Copy</code> tanpa render ulang piksel.
                </p>
            </div>

            <div v-if="noticeMsg" class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-emerald-300">
                {{ noticeMsg }}
            </div>
            <div v-if="errorMsg" class="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-rose-300">
                {{ errorMsg }}
            </div>

            <!-- Title -->
            <label class="block space-y-1">
                <span class="font-semibold text-slate-300">Judul Video Looping</span>
                <input
                    v-model="title"
                    type="text"
                    class="w-full rounded-xl border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100"
                    placeholder="Mis. Deep Sleep Rain Jazz 5 Jam"
                />
            </label>

            <!-- 1. Visual I2V Source -->
            <div class="space-y-2.5 rounded-xl border border-slate-800 bg-slate-950/60 p-3.5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="font-bold text-sky-300">1. Sumber Visual (Pemandangan / Atmosfer / Video I2V)</span>
                    <label class="cursor-pointer rounded-lg border border-sky-500/40 bg-sky-500/10 px-2.5 py-1 text-[11px] font-semibold text-sky-300 hover:bg-sky-500/20">
                        {{ uploadingRole === 'visual' ? 'Mengunggah...' : '⬆️ Upload Video/Gambar' }}
                        <input type="file" class="hidden" accept="video/mp4,video/webm,video/quicktime,image/jpeg,image/png,image/webp" @change="handleFileUpload('visual', $event)" />
                    </label>
                </div>

                <!-- Built-in instant Atmosphere / Gradient / Retro presets (Zero API Quota!) -->
                <div class="space-y-1.5 rounded-lg border border-sky-500/20 bg-sky-950/20 p-2.5">
                    <div class="flex flex-wrap items-center justify-between gap-1 text-[11px]">
                        <span class="font-semibold text-sky-200">🎨 Latar Atmosfer &amp; Retro Siap Pakai (Gratis 0 Kuota):</span>
                        <span class="text-[10px] text-slate-400">Klik 1x langsung tampil di Preview</span>
                    </div>
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            v-for="ap in atmospherePresets"
                            :key="ap.id"
                            type="button"
                            :disabled="generatingPresetId !== null"
                            :title="ap.description"
                            class="rounded-lg border border-slate-700 bg-slate-900/90 px-2 py-1 text-[10px] font-semibold text-slate-200 transition hover:border-sky-400 hover:text-sky-200 disabled:opacity-50"
                            @click="handleCreatePresetVisual(ap.id)"
                        >
                            {{ generatingPresetId === ap.id ? '⏳ Membuat...' : ap.label }}
                        </button>
                    </div>
                </div>

                <!-- AI Scenery / Gradient / Retro-LoFi generator matched to the selected music -->
                <div class="flex flex-wrap items-center gap-2 rounded-lg border border-emerald-500/20 bg-emerald-950/15 p-2.5 text-[11px]">
                    <span class="font-semibold text-emerald-300">✨ Buat Visual AI Sesuai Lagu:</span>
                    <select v-model="aiVisualStyle" class="rounded border border-slate-700 bg-slate-900 px-2 py-1 text-[11px] text-slate-200">
                        <option value="auto">🤖 Otomatis Cocok Lagu</option>
                        <option value="nature">🌿 Pemandangan Alam</option>
                        <option value="cozy_cafe">☕ Kafe Bossa Nova / Cozy</option>
                        <option value="luxury_lounge">🏨 Luxury Hotel Lobby / Jazz</option>
                        <option value="gradient">🌌 Atmosfer Gradien</option>
                        <option value="retro_lofi">🌆 Retro Animasi / Lo-Fi</option>
                    </select>
                    <button
                        type="button"
                        :disabled="generatingAiVisual"
                        class="rounded-lg bg-emerald-500 px-2.5 py-1 text-[11px] font-bold text-slate-950 transition hover:bg-emerald-400 disabled:opacity-50"
                        @click="handleGenerateAiVisual"
                    >
                        {{ generatingAiVisual ? '⏳ Melukis AI...' : '🎨 Generate Gambar Cocok Musik' }}
                    </button>
                </div>

                <!-- Category Filter for Existing Library -->
                <div class="flex flex-wrap items-center justify-between gap-2 text-[10px]">
                    <div class="flex gap-1.5">
                        <button
                            type="button"
                            class="rounded-md border px-2 py-0.5 font-semibold transition"
                            :class="visualCategoryFilter === 'music' ? 'border-sky-400 bg-sky-500/20 text-sky-200' : 'border-slate-800 bg-slate-900 text-slate-400'"
                            @click="visualCategoryFilter = 'music'"
                        >
                            🌿 Khusus Musik &amp; Atmosfer ({{ musicVisualCount }})
                        </button>
                        <button
                            type="button"
                            class="rounded-md border px-2 py-0.5 font-semibold transition"
                            :class="visualCategoryFilter === 'all' ? 'border-sky-400 bg-sky-500/20 text-sky-200' : 'border-slate-800 bg-slate-900 text-slate-400'"
                            @click="visualCategoryFilter = 'all'"
                        >
                            🎬 Semua (+ Proyek Cerita: {{ visuals.length }})
                        </button>
                    </div>
                </div>

                <select v-model="selectedVisualUuid" class="w-full rounded-xl border border-slate-700 bg-slate-900 px-3 py-2 text-slate-100">
                    <option value="">-- Pilih Preset di atas / Upload / Library --</option>
                    <option v-for="v in filteredVisuals" :key="v.uuid" :value="v.uuid">
                        {{ v.kind === 'video' ? '🎬 [Video I2V]' : '🖼️ [Gambar]' }} {{ v.name }}
                    </option>
                </select>

                <!-- Quick visual thumbnail strip so user picks visually -->
                <div v-if="filteredVisuals.length > 0" class="flex gap-2 overflow-x-auto pb-1">
                    <button
                        v-for="v in filteredVisuals.slice(0, 14)"
                        :key="v.uuid"
                        type="button"
                        class="group relative w-20 shrink-0 overflow-hidden rounded-lg border text-left transition"
                        :class="selectedVisualUuid === v.uuid ? 'border-sky-400 ring-1 ring-sky-400' : 'border-slate-800 hover:border-slate-600'"
                        :title="v.name"
                        @click="selectedVisualUuid = v.uuid"
                    >
                        <video
                            v-if="v.kind === 'video'"
                            :src="v.url"
                            muted
                            playsinline
                            preload="metadata"
                            class="h-12 w-full object-cover"
                        />
                        <img v-else :src="v.url" :alt="v.name" class="h-12 w-full object-cover" loading="lazy" />
                        <span class="block truncate bg-slate-950/90 px-1 py-0.5 text-[9px] text-slate-300">
                            {{ v.kind === 'video' ? '🎬' : '🖼️' }} {{ v.name }}
                        </span>
                    </button>
                </div>
                <p v-else class="rounded-lg border border-dashed border-slate-800 bg-slate-900/50 p-2 text-[11px] text-slate-400">
                    Belum ada visual khusus musik/atmosfer. Klik salah satu tombol <strong>🎨 Latar Atmosfer</strong> atau <strong>🎨 Generate Gambar Cocok Musik</strong> di atas!
                </p>

                <div v-if="selectedVisual" class="flex items-center gap-3 rounded-lg border border-slate-800 bg-slate-900/70 p-2">
                    <video
                        v-if="selectedVisual.kind === 'video'"
                        :src="selectedVisual.url"
                        muted
                        loop
                        autoplay
                        playsinline
                        class="h-14 w-24 rounded border border-slate-700 object-cover"
                    />
                    <img
                        v-else
                        :src="selectedVisual.url"
                        class="h-14 w-24 rounded border border-slate-700 object-cover"
                    />
                    <div class="flex-1 space-y-1.5 text-[11px]">
                        <p class="font-semibold text-slate-200">{{ selectedVisual.name }}</p>
                        <div class="flex flex-wrap items-center gap-1.5">
                            <select v-model="visualLoopMode" class="rounded border border-slate-700 bg-slate-950 px-2 py-1 text-slate-200">
                                <option v-for="m in visualLoopModes" :key="m.value" :value="m.value">{{ m.label }}</option>
                            </select>
                            <select v-model="aspectRatio" class="rounded border border-slate-700 bg-slate-950 px-2 py-1 text-slate-200">
                                <option value="16:9">16:9 YouTube</option>
                                <option value="9:16">9:16 Reels/Shorts</option>
                                <option value="1:1">1:1 Square</option>
                            </select>
                            <button
                                type="button"
                                title="Acak variasi gerak kamera, gambar & overlay"
                                class="rounded border border-purple-500/40 bg-purple-500/15 px-2 py-1 text-[10px] font-bold text-purple-200 hover:bg-purple-500/25"
                                @click="randomizeVisualAndEffects"
                            >
                                🎲 Acak Variasi
                            </button>
                            <button
                                type="button"
                                title="Diam penuh tanpa zoom & tanpa efek overlay"
                                class="rounded border border-slate-600 bg-slate-800 px-2 py-1 text-[10px] font-bold text-slate-200 hover:border-amber-400"
                                @click="applyPureStaticMode"
                            >
                                🖼️ Statis Tanpa Efek
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- 2. Audio Source + Ambience -->
            <div class="space-y-2.5 rounded-xl border border-slate-800 bg-slate-950/60 p-3.5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="font-bold text-amber-300">2. Musik Lagu / Playlist Album ({{ selectedAudioUuids.length }} dipilih)</span>
                    <label class="cursor-pointer rounded-lg border border-amber-500/40 bg-amber-500/10 px-2.5 py-1 text-[11px] font-semibold text-amber-300 hover:bg-amber-500/20">
                        {{ uploadingRole === 'audio' ? 'Mengunggah...' : '⬆️ Upload MP3/WAV' }}
                        <input type="file" class="hidden" accept="audio/mpeg,audio/mp3,audio/wav,audio/x-wav,audio/mp4,audio/ogg" @change="handleFileUpload('audio', $event)" />
                    </label>
                </div>

                <!-- Quick Album Presets -->
                <div v-if="albumPresets.length > 0" class="flex flex-wrap gap-1.5">
                    <button
                        v-for="ap in albumPresets"
                        :key="ap.uuid"
                        type="button"
                        class="rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1 text-[11px] text-slate-200 hover:border-amber-400 hover:text-amber-300"
                        @click="applyAlbumPreset(ap)"
                    >
                        💿 Paket Album: {{ ap.title }} ({{ ap.track_count }} lagu)
                    </button>
                </div>

                <!-- Search & Clear Audio Filter -->
                <div class="flex flex-wrap items-center gap-2">
                    <input
                        v-model="audioSearchQuery"
                        type="text"
                        placeholder="🔍 Cari judul lagu atau nama album (mis. Eternal Marble)..."
                        class="min-w-[200px] flex-1 rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-[11px] text-slate-100 placeholder:text-slate-500"
                    />
                    <button
                        v-if="selectedAudioUuids.length > 0"
                        type="button"
                        class="rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-[11px] text-slate-300 hover:border-rose-400 hover:text-rose-300"
                        @click="selectedAudioUuids = []"
                    >
                        Kosongkan ({{ selectedAudioUuids.length }})
                    </button>
                </div>

                <div class="max-h-44 space-y-1 overflow-y-auto rounded-lg border border-slate-800 bg-slate-900/70 p-2">
                    <p v-if="filteredAudios.length === 0" class="text-[11px] text-slate-500">
                        {{ audios.length === 0 ? 'Belum ada lagu selesai. Buat lagu di tab Studio / Album atau upload MP3.' : 'Tidak ada lagu yang cocok dengan pencarian.' }}
                    </p>
                    <label
                        v-for="a in filteredAudios"
                        :key="a.asset_uuid"
                        class="flex cursor-pointer items-center justify-between gap-2 rounded px-2 py-1 hover:bg-slate-800/70"
                        :class="selectedAudioUuids.includes(a.asset_uuid) ? 'bg-amber-500/10 ring-1 ring-amber-400/30' : ''"
                    >
                        <span class="flex items-center gap-2 truncate">
                            <input
                                type="checkbox"
                                :checked="selectedAudioUuids.includes(a.asset_uuid)"
                                class="accent-amber-400"
                                @change="toggleAudioUuid(a.asset_uuid)"
                            />
                            <span class="truncate text-slate-200">{{ a.title }}</span>
                        </span>
                        <span class="shrink-0 text-[10px] text-slate-400">
                            {{ a.duration_seconds ? `${a.duration_seconds} dtk` : a.source }}
                        </span>
                    </label>
                </div>

                <div class="grid gap-2 sm:grid-cols-2">
                    <label class="space-y-1">
                        <span class="text-[11px] text-slate-400">Lapisan Ambience Alam</span>
                        <select v-model="ambience" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-slate-100">
                            <option value="none">Tanpa Ambience</option>
                            <option value="rain">🌧️ Hujan Rintik Alami</option>
                            <option value="ocean">🌊 Ombak Laut Tenang</option>
                            <option value="fireplace">🔥 Api Unggun Hangat</option>
                            <option value="night">🌙 Suasana Malam Tenang</option>
                        </select>
                    </label>
                    <label v-if="ambience !== 'none'" class="space-y-1">
                        <span class="text-[11px] text-slate-400">Volume Ambience ({{ ambienceVolume }}%)</span>
                        <input v-model.number="ambienceVolume" type="range" min="5" max="50" class="w-full accent-amber-400" />
                    </label>
                </div>

                <label class="flex items-center gap-2 text-[11px] text-slate-300">
                    <input v-model="seamlessAudioLoop" type="checkbox" class="accent-sky-400" />
                    <span>
                        <strong class="text-sky-300">🔀 Potong Intro/Outro Hening &amp; Crossfade Mulus</strong> (transisi antar lagu &amp; ulang loop tanpa jeda)
                    </span>
                </label>

                <label class="flex items-center gap-2 text-[11px] text-slate-300">
                    <input v-model="antiClaim" type="checkbox" class="accent-emerald-400" />
                    <span>Aktifkan <strong>Micro-Shift Anti-Claim Audio</strong> (+1.5% pitch &amp; +1% tempo halus)</span>
                </label>
            </div>

            <!-- 3. Built-in Overlays + Custom Overlay + Logo + Visualizer -->
            <div class="space-y-3 rounded-xl border border-slate-800 bg-slate-950/60 p-3.5">
                <span class="block font-bold text-purple-300">3. Overlay Efek, Logo Channel &amp; Visualizer Audio</span>

                <!-- Built-in overlays -->
                <div class="space-y-1.5">
                    <div class="flex items-center justify-between text-[11px] text-slate-400">
                        <span>Overlay Sistem Siap Tempel (Bisa Kombinasi):</span>
                        <span>Opacity {{ builtinOpacity }}%</span>
                    </div>
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            v-for="ov in builtInPresetList"
                            :key="ov.id"
                            type="button"
                            class="rounded-lg border px-2.5 py-1 text-[11px] font-semibold transition"
                            :class="builtInOverlays.includes(ov.id)
                                ? 'border-purple-400 bg-purple-500/20 text-purple-200'
                                : 'border-slate-700 bg-slate-900 text-slate-400 hover:border-slate-500'"
                            @click="toggleBuiltInOverlay(ov.id)"
                        >
                            {{ ov.label }}
                        </button>
                    </div>
                    <input v-if="builtInOverlays.length > 0" v-model.number="builtinOpacity" type="range" min="25" max="100" class="w-full accent-purple-400" />
                </div>

                <!-- Draggable Animated Element Layers (butterfly, coffee steam, fireplace, leaves, bokeh, candle, custom GIF/video) -->
                <div class="space-y-2 border-t border-slate-800 pt-2.5">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="text-[11px] font-bold text-amber-300">🦋 Elemen Hidup (Drag &amp; Drop di Preview · Auto-Loop)</span>
                        <label class="cursor-pointer rounded-lg border border-amber-500/40 bg-amber-500/10 px-2 py-0.5 text-[10px] font-semibold text-amber-300 hover:bg-amber-500/20">
                            {{ uploadingCustomElement ? 'Mengunggah...' : '⬆️ Upload Elemen (GIF/PNG/MP4)' }}
                            <input type="file" class="hidden" accept="image/png,image/gif,image/webp,video/mp4,video/webm" @change="handleUploadCustomElement" />
                        </label>
                    </div>
                    <p class="text-[10px] text-slate-400">
                        Klik elemen di bawah untuk ditempel ke foto statis, lalu <strong>seret (drag &amp; drop)</strong> langsung di layar Preview kanan (mis. kupu-kupu di bunga, uap di cangkir kopi, api di perapian).
                    </p>
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            v-for="ep in elementPresets"
                            :key="ep.id"
                            type="button"
                            :title="ep.description"
                            class="rounded-lg border border-slate-700 bg-slate-900 px-2 py-1 text-[10px] font-semibold text-slate-200 transition hover:border-amber-400 hover:text-amber-300"
                            @click="addPresetElementLayer(ep)"
                        >
                            + {{ ep.label }}
                        </button>
                    </div>

                    <div v-if="elementLayers.length > 0" class="space-y-1.5 pt-1">
                        <div
                            v-for="el in elementLayers"
                            :key="el.id"
                            class="space-y-1.5 rounded-lg border p-2 text-[10px] transition"
                            :class="selectedElementId === el.id ? 'border-sky-400 bg-sky-950/25' : 'border-slate-800 bg-slate-900/70'"
                            @click="selectedElementId = el.id"
                        >
                            <div class="flex items-center justify-between gap-2">
                                <span class="font-bold text-slate-200">
                                    {{ el.label }}
                                    <span class="ml-1 font-normal text-sky-300">(X:{{ Math.round(el.x_pct) }}% · Y:{{ Math.round(el.y_pct) }}%)</span>
                                </span>
                                <button
                                    type="button"
                                    class="rounded border border-rose-500/40 px-1.5 py-0.5 text-[10px] text-rose-300 hover:bg-rose-500/10"
                                    @click.stop="removeElementLayer(el.id)"
                                >
                                    Hapus
                                </button>
                            </div>
                            <div class="grid grid-cols-2 gap-2 sm:grid-cols-3">
                                <label class="flex items-center gap-1 text-slate-300">
                                    <span>Size {{ el.scale_pct }}%</span>
                                    <input v-model.number="el.scale_pct" type="range" min="5" max="65" class="w-full accent-sky-400" />
                                </label>
                                <label class="flex items-center gap-1 text-slate-300">
                                    <span>Op {{ el.opacity }}%</span>
                                    <input v-model.number="el.opacity" type="range" min="15" max="100" class="w-full accent-sky-400" />
                                </label>
                                <label v-if="el.kind === 'preset'" class="flex items-center gap-1 text-slate-300">
                                    <span>Gerak {{ el.speed.toFixed(1) }}x</span>
                                    <input v-model.number="el.speed" type="range" min="0.4" max="2.0" step="0.1" class="w-full accent-amber-400" />
                                </label>
                                <select v-else v-model="el.blend" class="rounded border border-slate-700 bg-slate-950 px-1.5 py-0.5 text-slate-200">
                                    <option value="normal">Transparan Normal</option>
                                    <option value="screen">Hapus Background Hitam</option>
                                </select>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Custom overlay upload / pick -->
                <div class="space-y-2 border-t border-slate-800 pt-2.5">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[11px] font-semibold text-slate-300">Overlay Upload Mandiri (PNG Transparan / Video Efek Hitam)</span>
                        <label class="cursor-pointer rounded-lg border border-purple-500/40 bg-purple-500/10 px-2 py-0.5 text-[11px] font-semibold text-purple-300 hover:bg-purple-500/20">
                            {{ uploadingRole === 'overlay' ? 'Uploading...' : '⬆️ Upload Overlay' }}
                            <input type="file" class="hidden" accept="image/png,image/webp,image/jpeg,video/mp4,video/webm" @change="handleFileUpload('overlay', $event)" />
                        </label>
                    </div>
                    <select v-model="customOverlayUuid" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-slate-100">
                        <option value="">-- Tidak Pakai Overlay Tambahan --</option>
                        <option v-for="o in overlays" :key="o.uuid" :value="o.uuid">
                            {{ o.kind === 'video' ? '🎞️ [Video]' : '🖼️ [Gambar]' }} {{ o.name }}
                        </option>
                    </select>
                    <div v-if="customOverlayUuid" class="grid grid-cols-2 gap-2 text-[11px] sm:grid-cols-3">
                        <select v-model="customOverlayBlend" class="rounded border border-slate-700 bg-slate-900 px-2 py-1 text-slate-200">
                            <option value="screen">Blend Screen (Hapus Hitam)</option>
                            <option value="normal">Normal (PNG Transparan)</option>
                        </select>
                        <select v-model="customOverlayPos" class="rounded border border-slate-700 bg-slate-900 px-2 py-1 text-slate-200">
                            <option value="full">Full Layar</option>
                            <option value="c">Tengah</option>
                            <option value="tr">Kanan Atas</option>
                            <option value="tl">Kiri Atas</option>
                            <option value="br">Kanan Bawah</option>
                            <option value="bl">Kiri Bawah</option>
                        </select>
                        <label class="flex items-center gap-1 text-slate-300">
                            Op:{{ customOverlayOpacity }}%
                            <input v-model.number="customOverlayOpacity" type="range" min="15" max="100" class="w-full accent-purple-400" />
                        </label>
                        <label v-if="customOverlayPos !== 'full'" class="col-span-2 flex items-center gap-2 text-slate-300 sm:col-span-3">
                            <span>Ukuran Overlay: {{ customOverlayScalePct }}%</span>
                            <input v-model.number="customOverlayScalePct" type="range" min="15" max="100" class="flex-1 accent-purple-400" />
                        </label>
                    </div>
                </div>

                <!-- Logo + Visualizer -->
                <div class="grid gap-3 border-t border-slate-800 pt-2.5 sm:grid-cols-2">
                    <div class="space-y-1.5">
                        <div class="flex items-center justify-between">
                            <span class="text-[11px] font-semibold text-slate-300">Logo Channel (PNG)</span>
                            <label class="cursor-pointer rounded border border-slate-700 px-2 py-0.5 text-[10px] text-amber-300 hover:border-amber-400">
                                {{ uploadingRole === 'logo' ? '...' : '⬆️ Logo' }}
                                <input type="file" class="hidden" accept="image/png,image/webp" @change="handleFileUpload('logo', $event)" />
                            </label>
                        </div>
                        <select v-model="logoAssetUuid" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1 text-slate-100">
                            <option value="">-- Tanpa Logo --</option>
                            <option v-for="o in overlays" :key="o.uuid" :value="o.uuid">{{ o.name }}</option>
                        </select>
                        <div v-if="logoAssetUuid" class="space-y-1 text-[10px]">
                            <div class="grid grid-cols-2 gap-1">
                                <select v-model="logoPosition" class="rounded border border-slate-700 bg-slate-900 px-1.5 py-1 text-slate-200">
                                    <option value="tr">Kanan Atas</option>
                                    <option value="tl">Kiri Atas</option>
                                    <option value="br">Kanan Bawah</option>
                                    <option value="bl">Kiri Bawah</option>
                                    <option value="tc">Tengah Atas</option>
                                </select>
                                <input v-model.number="logoScalePct" type="number" min="5" max="35" class="rounded border border-slate-700 bg-slate-900 px-1.5 py-1 text-slate-200" title="Ukuran (%)" />
                            </div>
                            <label class="flex items-center gap-1.5 text-slate-400">
                                <span>Opasitas {{ logoOpacity }}%</span>
                                <input v-model.number="logoOpacity" type="range" min="15" max="100" class="w-full accent-amber-400" />
                            </label>
                        </div>
                    </div>

                    <div class="space-y-1.5">
                        <span class="block text-[11px] font-semibold text-slate-300">Visualizer Spektrum Audio</span>
                        <select v-model="visualizerStyle" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1 text-slate-100">
                            <option value="none">Tanpa Visualizer</option>
                            <option value="bars">📊 Spektrum Bar (LoFi)</option>
                            <option value="cline">🌊 Gelombang Simetris</option>
                            <option value="wave">〰️ Gelombang Garis</option>
                        </select>
                        <div v-if="visualizerStyle !== 'none'" class="space-y-1 text-[10px]">
                            <div class="flex items-center gap-2">
                                <input v-model="visualizerColor" type="color" class="h-6 w-9 cursor-pointer rounded border border-slate-700 bg-slate-900" />
                                <select v-model="visualizerPosition" class="flex-1 rounded border border-slate-700 bg-slate-900 px-1.5 py-1 text-slate-200">
                                    <option value="bc">Bawah Tengah</option>
                                    <option value="c">Tengah Layar</option>
                                    <option value="tc">Atas Tengah</option>
                                </select>
                            </div>
                            <label class="flex items-center gap-1.5 text-slate-400">
                                <span>Opasitas {{ visualizerOpacity }}%</span>
                                <input v-model.number="visualizerOpacity" type="range" min="25" max="100" class="w-full accent-amber-400" />
                            </label>
                        </div>
                    </div>
                </div>
            </div>

            <!-- 4. Target Duration & Render Profile & Google Drive Offload -->
            <div class="space-y-3 rounded-xl border border-amber-500/30 bg-amber-950/10 p-3.5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="font-bold text-amber-300">4. Durasi Target &amp; Profil Render Stream-Copy</span>
                    <span class="rounded bg-slate-900 px-2 py-0.5 text-[11px] text-slate-300">
                        Estimasi ukuran: ~{{ estimatedSizeMb >= 1024 ? `${(estimatedSizeMb / 1024).toFixed(1)} GB` : `${estimatedSizeMb} MB` }}
                    </span>
                </div>

                <div class="flex flex-wrap gap-1.5">
                    <button
                        v-for="dp in durationPresets"
                        :key="dp.minutes"
                        type="button"
                        class="rounded-lg border px-2.5 py-1 text-[11px] font-bold transition"
                        :class="targetMinutes === dp.minutes
                            ? 'border-amber-400 bg-amber-400 text-slate-950'
                            : 'border-slate-700 bg-slate-900 text-slate-300 hover:border-amber-400'"
                        @click="targetMinutes = dp.minutes"
                    >
                        {{ dp.label }}
                    </button>
                    <input
                        v-model.number="targetMinutes"
                        type="number"
                        min="10"
                        max="600"
                        class="w-20 rounded-lg border border-slate-700 bg-slate-900 px-2 py-1 text-center text-slate-100"
                    />
                    <span class="self-center text-[11px] text-slate-400">menit (maks 600 = 10 jam)</span>
                </div>

                <div class="grid gap-2 sm:grid-cols-3">
                    <button
                        type="button"
                        class="rounded-xl border p-2.5 text-left transition"
                        :class="renderProfile === 'compact_720p' ? 'border-amber-400 bg-amber-500/15' : 'border-slate-800 bg-slate-900/70'"
                        @click="renderProfile = 'compact_720p'"
                    >
                        <div class="font-bold text-amber-300">💎 Hemat 720p</div>
                        <div class="mt-0.5 text-[10px] text-slate-400">Kompres 1x lalu Stream-Copy (~185 MB/jam)</div>
                    </button>
                    <button
                        type="button"
                        class="rounded-xl border p-2.5 text-left transition"
                        :class="renderProfile === 'sharp_1080p' ? 'border-amber-400 bg-amber-500/15' : 'border-slate-800 bg-slate-900/70'"
                        @click="renderProfile = 'sharp_1080p'"
                    >
                        <div class="font-bold text-sky-300">🎬 Tajam 1080p</div>
                        <div class="mt-0.5 text-[10px] text-slate-400">Full HD Stream-Copy (~320 MB/jam)</div>
                    </button>
                    <button
                        type="button"
                        class="rounded-xl border p-2.5 text-left transition"
                        :class="renderProfile === 'stream_copy_raw' ? 'border-emerald-400 bg-emerald-500/15' : 'border-slate-800 bg-slate-900/70'"
                        @click="renderProfile = 'stream_copy_raw'"
                    >
                        <div class="font-bold text-emerald-300">🚀 Ultra Instan</div>
                        <div class="mt-0.5 text-[10px] text-slate-400">
                            {{ hasModifiers ? 'Otomatis 1x pass krn ada overlay/boomerang' : 'Stream-copy video asli tanpa encode' }}
                        </div>
                    </button>
                </div>

                <label class="flex items-start gap-2 rounded-lg border border-slate-800 bg-slate-900/70 p-2.5 text-[11px]">
                    <input v-model="autoDriveCleanup" type="checkbox" :disabled="!driveConnected" class="mt-0.5 accent-emerald-400" />
                    <span>
                        <strong :class="driveConnected ? 'text-emerald-300' : 'text-slate-400'">
                            ☁️ Auto-Upload ke Google Drive &amp; Hapus File Besar di VPS
                        </strong>
                        <span class="block text-slate-400">
                            {{
                                driveConnected
                                    ? `Aktif (${googleEmail}). File 1-10 jam otomatis masuk Drive Anda & disk VPS langsung dibersihkan.`
                                    : 'Hubungkan Google Drive di atas terlebih dahulu agar hasil 5-10 jam otomatis ter-arsip dan tidak memenuhi VPS.'
                            }}
                        </span>
                    </span>
                </label>
            </div>

            <button
                type="button"
                :disabled="submitting"
                class="w-full rounded-xl bg-amber-400 px-4 py-3 text-xs font-extrabold text-slate-950 transition hover:bg-amber-300 disabled:opacity-50"
                @click="handleSubmitLoop"
            >
                {{ submitting ? 'Mengirim ke Antrean FFmpeg...' : `🚀 Mulai Render Looping (${formatMinutesLabel(targetMinutes)})` }}
            </button>
        </section>

        <!-- RIGHT LIVE PREVIEW + JOB QUEUE & RESULTS -->
        <section class="space-y-4 lg:col-span-6">
            <!-- LIVE INTERACTIVE COMPOSITE PREVIEW -->
            <div class="space-y-3 rounded-2xl border border-sky-500/30 bg-slate-900/80 p-4 text-xs shadow-lg">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 class="text-sm font-bold text-sky-300">👁️ Preview Live Kombinasi Looping (Sebelum Render)</h2>
                        <p class="text-[11px] text-slate-400">
                            Cek visual, rasio layar, overlay efek, posisi logo, visualizer &amp; suara sebelum memproses render 1–10 jam.
                        </p>
                    </div>
                    <span class="rounded-full border border-slate-700 bg-slate-950 px-2.5 py-0.5 text-[10px] font-semibold text-amber-300">
                        {{ aspectRatio }} · {{ formatMinutesLabel(targetMinutes) }}
                    </span>
                </div>

                <!-- Stage Viewport -->
                <div class="rounded-xl border border-slate-800 bg-slate-950 p-3">
                    <div
                        ref="previewStageEl"
                        class="relative select-none overflow-hidden rounded-lg border border-slate-800 bg-black shadow-inner"
                        :class="previewStageClass"
                        @pointerdown="selectedElementId = null"
                    >
                        <!-- 1) Visual Background -->
                        <template v-if="selectedVisual">
                            <video
                                v-if="selectedVisual.kind === 'video'"
                                :key="`vid-${selectedVisual.uuid}`"
                                :src="selectedVisual.url"
                                muted
                                loop
                                autoplay
                                playsinline
                                class="h-full w-full object-cover"
                            />
                            <img
                                v-else
                                :key="`img-${selectedVisual.uuid}`"
                                :src="selectedVisual.url"
                                :alt="selectedVisual.name"
                                class="h-full w-full object-cover"
                                :class="previewImageAnimationClass"
                            />
                        </template>
                        <div v-else class="flex h-full w-full items-center justify-center p-6 text-center text-[11px] text-slate-500">
                            Pilih atau upload Sumber Visual di panel kiri untuk melihat preview live.
                        </div>

                        <!-- 2) Built-in Particle Overlay Canvas -->
                        <canvas
                            v-show="builtInOverlays.length > 0"
                            ref="previewParticleCanvas"
                            class="pointer-events-none absolute inset-0 h-full w-full"
                        />

                        <!-- 2.5) Preset Animated Element Layers Canvas + Interactive Drag & Drop Handles -->
                        <canvas
                            v-show="elementLayers.some((l) => l.kind === 'preset')"
                            ref="previewElementsCanvas"
                            class="pointer-events-none absolute inset-0 h-full w-full"
                        />

                        <div
                            v-for="el in elementLayers"
                            :key="el.id"
                            class="absolute -translate-x-1/2 -translate-y-1/2 touch-none cursor-grab active:cursor-grabbing"
                            :class="selectedElementId === el.id ? 'rounded border border-dashed border-sky-400 bg-sky-400/10 ring-1 ring-sky-400/40' : 'hover:rounded hover:border hover:border-dashed hover:border-sky-300/60'"
                            :style="{
                                left: `${el.x_pct}%`,
                                top: `${el.y_pct}%`,
                                width: `${el.scale_pct}%`,
                                minHeight: '28px',
                                aspectRatio: el.kind === 'preset' ? '1 / 1' : undefined,
                                zIndex: selectedElementId === el.id ? 25 : 20,
                            }"
                            @pointerdown="handleElementPointerDown(el, $event)"
                        >
                            <template v-if="el.kind === 'custom' && findOverlayAsset(el.asset_uuid)">
                                <video
                                    v-if="findOverlayAsset(el.asset_uuid)?.kind === 'video'"
                                    :src="findOverlayAsset(el.asset_uuid)?.url"
                                    muted
                                    loop
                                    autoplay
                                    playsinline
                                    class="pointer-events-none h-auto w-full"
                                    :class="el.blend === 'screen' ? 'mix-blend-screen' : ''"
                                    :style="{ opacity: el.opacity / 100 }"
                                />
                                <img
                                    v-else
                                    :src="findOverlayAsset(el.asset_uuid)?.url"
                                    :alt="el.label"
                                    class="pointer-events-none h-auto w-full"
                                    :class="el.blend === 'screen' ? 'mix-blend-screen' : ''"
                                    :style="{ opacity: el.opacity / 100 }"
                                />
                            </template>
                            <span
                                v-if="selectedElementId === el.id"
                                class="pointer-events-none -top-5 left-1/2 -translate-x-1/2 whitespace-nowrap rounded bg-sky-500 px-1.5 py-0.5 text-[9px] font-bold text-slate-950 shadow absolute"
                            >
                                {{ el.label }} ({{ Math.round(el.x_pct) }}%, {{ Math.round(el.y_pct) }}%)
                            </span>
                        </div>

                        <!-- 3) Custom Uploaded Overlay -->
                        <template v-if="selectedCustomOverlay">
                            <video
                                v-if="selectedCustomOverlay.kind === 'video'"
                                :key="`ovv-${selectedCustomOverlay.uuid}`"
                                :src="selectedCustomOverlay.url"
                                muted
                                loop
                                autoplay
                                playsinline
                                class="pointer-events-none absolute object-cover"
                                :class="[
                                    positionClassFor(customOverlayPos, true),
                                    customOverlayBlend === 'screen' ? 'mix-blend-screen' : '',
                                ]"
                                :style="{
                                    opacity: customOverlayOpacity / 100,
                                    width: customOverlayPos === 'full' ? '100%' : `${customOverlayScalePct}%`,
                                }"
                            />
                            <img
                                v-else
                                :key="`ovi-${selectedCustomOverlay.uuid}`"
                                :src="selectedCustomOverlay.url"
                                alt="Overlay"
                                class="pointer-events-none absolute"
                                :class="[
                                    customOverlayPos === 'full' ? 'inset-0 h-full w-full object-cover' : positionClassFor(customOverlayPos, false),
                                    customOverlayBlend === 'screen' ? 'mix-blend-screen' : '',
                                ]"
                                :style="{
                                    opacity: customOverlayOpacity / 100,
                                    width: customOverlayPos === 'full' ? '100%' : `${customOverlayScalePct}%`,
                                }"
                            />
                        </template>

                        <!-- 4) Logo Channel Overlay -->
                        <img
                            v-if="selectedLogo"
                            :key="`lg-${selectedLogo.uuid}`"
                            :src="selectedLogo.url"
                            alt="Logo Channel"
                            class="pointer-events-none absolute h-auto object-contain"
                            :class="positionClassFor(logoPosition, false)"
                            :style="{
                                width: `${logoScalePct}%`,
                                opacity: logoOpacity / 100,
                            }"
                        />

                        <!-- 5) Audio Spectrum Visualizer Canvas -->
                        <canvas
                            v-if="visualizerStyle !== 'none'"
                            ref="previewVisualizerCanvas"
                            class="pointer-events-none absolute"
                            :class="visualizerBoxClass"
                        />

                        <!-- Top-left preview status badge -->
                        <div class="pointer-events-none absolute left-2 top-2 flex flex-wrap items-center gap-1">
                            <span class="rounded bg-black/70 px-1.5 py-0.5 text-[9px] font-semibold text-slate-200 backdrop-blur-sm">
                                {{ currentLoopModeShort }}
                            </span>
                            <span
                                v-if="visualizerStyle !== 'none'"
                                class="rounded bg-black/70 px-1.5 py-0.5 text-[9px] font-semibold text-amber-300 backdrop-blur-sm"
                            >
                                {{ previewPlaying ? '🔊 Audio Reactive' : '〰️ Simulasi Visualizer' }}
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Audio + Ambience Live Tester Bar -->
                <div class="space-y-2 rounded-xl border border-slate-800 bg-slate-950/70 p-3">
                    <audio
                        ref="previewAudioEl"
                        :src="currentPreviewAudio?.url || ''"
                        preload="metadata"
                        crossorigin="anonymous"
                        @timeupdate="onPreviewTimeUpdate"
                        @loadedmetadata="onPreviewTimeUpdate"
                        @ended="selectedAudios.length > 1 ? stepPreviewTrack(1) : (previewPlaying = false)"
                    />

                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex items-center gap-2">
                            <button
                                type="button"
                                :disabled="!currentPreviewAudio"
                                class="rounded-lg bg-sky-400 px-3 py-1.5 text-[11px] font-bold text-slate-950 transition hover:bg-sky-300 disabled:opacity-40"
                                @click="togglePreviewPlayback"
                            >
                                {{ previewPlaying ? '⏸ Jeda Preview' : '▶ Putar Audio + Efek' }}
                            </button>
                            <template v-if="selectedAudios.length > 1">
                                <button
                                    type="button"
                                    class="rounded border border-slate-700 px-2 py-1 text-[10px] text-slate-300 hover:bg-slate-800"
                                    title="Lagu Sebelumnya"
                                    @click="stepPreviewTrack(-1)"
                                >
                                    ◀
                                </button>
                                <button
                                    type="button"
                                    class="rounded border border-slate-700 px-2 py-1 text-[10px] text-slate-300 hover:bg-slate-800"
                                    title="Lagu Berikutnya"
                                    @click="stepPreviewTrack(1)"
                                >
                                    ▶
                                </button>
                            </template>
                        </div>

                        <label v-if="ambience !== 'none'" class="flex cursor-pointer items-center gap-1.5 text-[10px] text-slate-300">
                            <input v-model="previewAmbienceEnabled" type="checkbox" class="accent-sky-400" />
                            <span>Uji suara ambience ({{ ambience }}, {{ ambienceVolume }}%)</span>
                        </label>
                    </div>

                    <div v-if="currentPreviewAudio" class="space-y-1">
                        <div class="flex items-center justify-between gap-2 text-[10px]">
                            <span class="truncate font-semibold text-slate-200">
                                🎵 Lagu {{ previewTrackIndex + 1 }}/{{ selectedAudios.length }}: {{ currentPreviewAudio.title }}
                            </span>
                            <span class="shrink-0 tabular-nums text-slate-400">
                                {{ formatTimeSec(previewCurrentSec) }} / {{ formatTimeSec(previewDurationSec || currentPreviewAudio.duration_seconds || 0) }}
                            </span>
                        </div>
                        <input
                            type="range"
                            min="0"
                            :max="Math.max(1, Math.floor(previewDurationSec || currentPreviewAudio.duration_seconds || 60))"
                            :value="Math.floor(previewCurrentSec)"
                            class="h-1.5 w-full cursor-pointer accent-sky-400"
                            @input="seekPreviewAudio"
                        />
                    </div>
                    <p v-else class="text-[11px] text-amber-300/80">
                        ⚠️ Pilih minimal 1 lagu di panel kiri (bagian 2) agar preview audio &amp; visualizer bisa diputar.
                    </p>

                    <!-- Checklist Summary Pills -->
                    <div class="flex flex-wrap gap-1.5 pt-1 text-[10px]">
                        <span class="rounded bg-slate-900 px-2 py-0.5 text-slate-300">
                            Visual: <strong :class="selectedVisual ? 'text-sky-300' : 'text-rose-300'">{{ selectedVisual ? (selectedVisual.kind === 'video' ? 'Video I2V' : 'Gambar') : 'Belum dipilih' }}</strong>
                        </span>
                        <span class="rounded bg-slate-900 px-2 py-0.5 text-slate-300">
                            Playlist: <strong :class="selectedAudios.length ? 'text-amber-300' : 'text-rose-300'">{{ selectedAudios.length }} lagu</strong>
                        </span>
                        <span class="rounded bg-slate-900 px-2 py-0.5 text-slate-300">
                            Overlay: <strong class="text-purple-300">{{ builtInOverlays.length > 0 ? builtInOverlays.join(', ') : 'Tidak ada' }}</strong>
                        </span>
                        <span class="rounded bg-slate-900 px-2 py-0.5 text-slate-300">
                            Logo: <strong class="text-slate-200">{{ selectedLogo ? 'Aktif' : 'Tanpa Logo' }}</strong>
                        </span>
                    </div>
                </div>
            </div>

            <div class="flex items-center justify-between">
                <div>
                    <h2 class="text-sm font-bold text-slate-100">📜 Antrean &amp; Hasil Video Looping ({{ jobs.length }})</h2>
                    <p class="text-[11px] text-slate-400">Berjalan otomatis di background worker FFmpeg — tab browser aman ditutup.</p>
                </div>
                <button
                    type="button"
                    class="rounded-xl border border-slate-700 px-3 py-1.5 text-xs text-slate-200 hover:bg-slate-800"
                    @click="fetchLoopData"
                >
                    🔄 Refresh
                </button>
            </div>

            <div v-if="loading" class="rounded-2xl border border-slate-800 bg-slate-900/60 p-8 text-center text-xs text-slate-400">
                Memuat library &amp; riwayat looping...
            </div>

            <div v-else-if="jobs.length === 0" class="rounded-2xl border border-dashed border-slate-800 bg-slate-900/40 p-10 text-center text-xs text-slate-400">
                Belum ada video looping 1–10 jam. Pilih visual Image-to-Video + lagu di sebelah kiri lalu klik <strong>Mulai Render Looping</strong>.
            </div>

            <div
                v-for="job in jobs"
                :key="job.uuid"
                class="space-y-2.5 rounded-2xl border border-slate-800 bg-slate-900/70 p-4 text-xs"
            >
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div>
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-bold text-slate-100">{{ job.title }}</span>
                            <span
                                class="rounded-full px-2 py-0.5 text-[10px] font-bold uppercase"
                                :class="{
                                    'bg-emerald-500/20 text-emerald-300': job.status === 'completed',
                                    'bg-amber-500/20 text-amber-300': ['queued', 'processing'].includes(job.status),
                                    'bg-rose-500/20 text-rose-300': job.status === 'failed',
                                }"
                            >
                                {{ job.status }}
                            </span>
                            <span class="rounded bg-slate-800 px-2 py-0.5 text-[10px] text-slate-300">
                                {{ formatMinutesLabel(job.target_duration_minutes) }}
                            </span>
                            <span v-if="job.source_mode === 'extend_video'" class="rounded bg-purple-500/20 px-2 py-0.5 text-[10px] text-purple-300">
                                Dari Visualizer
                            </span>
                        </div>
                        <p class="mt-1 text-[11px] text-slate-400">
                            {{ job.stage_message || 'Siap' }}
                            <span v-if="job.output_size_bytes"> · {{ formatBytes(job.output_size_bytes) }}</span>
                        </p>
                    </div>

                    <button
                        v-if="!['queued', 'processing'].includes(job.status)"
                        type="button"
                        class="rounded-lg border border-rose-500/40 px-2 py-1 text-[11px] text-rose-300 hover:bg-rose-500/10"
                        @click="handleDeleteJob(job.uuid)"
                    >
                        Hapus
                    </button>
                </div>

                <div v-if="['queued', 'processing'].includes(job.status)" class="space-y-1">
                    <div class="h-2 w-full overflow-hidden rounded-full bg-slate-800">
                        <div class="h-full bg-amber-400 transition-all duration-300" :style="{ width: `${job.progress}%` }" />
                    </div>
                    <p class="text-right text-[10px] text-amber-300">{{ job.progress }}%</p>
                </div>

                <p v-if="job.error_message" class="rounded-lg border border-rose-500/30 bg-rose-500/10 p-2 text-[11px] text-rose-300">
                    {{ job.error_message }}
                </p>

                <div v-if="job.status === 'completed'" class="space-y-2.5">
                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            v-if="job.download_url"
                            type="button"
                            class="rounded-lg border border-sky-500/40 bg-sky-500/10 px-3 py-1.5 text-[11px] font-bold text-sky-300 hover:bg-sky-500/20"
                            @click="expandedJobPreviewUuid = expandedJobPreviewUuid === job.uuid ? null : job.uuid"
                        >
                            {{ expandedJobPreviewUuid === job.uuid ? '🔼 Tutup Video' : '🎬 Putar Hasil MP4' }}
                        </button>
                        <button
                            v-if="job.download_url"
                            type="button"
                            class="rounded-lg bg-amber-400 px-3 py-1.5 text-[11px] font-bold text-slate-950 hover:bg-amber-300"
                            @click="downloadFileFromUrl(job.download_url, safeFilename(job.title, 'mp4'))"
                        >
                            ⬇️ Unduh MP4 ({{ formatBytes(job.output_size_bytes) }})
                        </button>
                    <a
                        v-if="job.drive_web_url"
                        :href="job.drive_web_url"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="rounded-lg bg-emerald-500 px-3 py-1.5 text-[11px] font-bold text-slate-950 hover:bg-emerald-400"
                    >
                        {{ job.auto_purged_from_vps ? '▶️ Putar / Buka di Google Drive' : '☁️ Buka di Google Drive' }}
                    </a>
                    <template v-if="ytChannels.length > 0">
                        <select
                            v-model="selectedYtChannelUuid"
                            class="rounded-lg border border-slate-700 bg-slate-950 px-2 py-1.5 text-[11px] text-slate-200"
                        >
                            <option v-for="ch in ytChannels" :key="ch.uuid" :value="ch.uuid">
                                {{ ch.channel_title }}
                            </option>
                        </select>
                        <button
                            type="button"
                            :disabled="uploadingYtUuid === job.uuid"
                            class="rounded-lg bg-rose-500 px-3 py-1.5 text-[11px] font-bold text-white hover:bg-rose-400 disabled:opacity-50"
                            @click="handleSendLoopToYoutube(job)"
                        >
                            {{ uploadingYtUuid === job.uuid ? 'Mengirim...' : '📺 Upload ke YouTube' }}
                        </button>
                    </template>
                    <span v-if="job.auto_purged_from_vps" class="text-[10px] text-emerald-300">
                        ✓ File sementara di VPS sudah dibersihkan otomatis (tersimpan aman di Drive).
                    </span>
                    </div>
                    <video
                        v-if="expandedJobPreviewUuid === job.uuid && job.download_url"
                        :src="job.download_url"
                        controls
                        playsinline
                        preload="metadata"
                        class="w-full rounded-xl border border-slate-800 bg-black"
                    />
                </div>
            </div>
        </section>
    </div>
</template>

<style scoped>
@keyframes kenBurnsLinear {
    0% {
        transform: scale(1) translate3d(0, 0, 0);
    }
    100% {
        transform: scale(1.06) translate3d(-0.8%, -0.5%, 0);
    }
}
@keyframes kenBurnsBoomerang {
    0%, 100% {
        transform: scale(1) translate3d(0, 0, 0);
    }
    50% {
        transform: scale(1.06) translate3d(-0.8%, -0.4%, 0);
    }
}
@keyframes zoomOutSmooth {
    0% {
        transform: scale(1.08) translate3d(0, 0, 0);
    }
    100% {
        transform: scale(1) translate3d(0, 0, 0);
    }
}
@keyframes panLeftRight {
    0%, 100% {
        transform: scale(1.08) translate3d(-2%, 0, 0);
    }
    50% {
        transform: scale(1.08) translate3d(2%, 0, 0);
    }
}
@keyframes panUpDown {
    0%, 100% {
        transform: scale(1.08) translate3d(0, -2%, 0);
    }
    50% {
        transform: scale(1.08) translate3d(0, 2%, 0);
    }
}
@keyframes cinematicFloat {
    0%, 100% {
        transform: scale(1.05) translate3d(-1.4%, -1%, 0);
    }
    50% {
        transform: scale(1.08) translate3d(1.4%, 1%, 0);
    }
}
@keyframes pulseGlowSoft {
    0%, 100% {
        transform: scale(1);
        filter: brightness(0.96);
    }
    50% {
        transform: scale(1.04);
        filter: brightness(1.07);
    }
}
.loop-preview-kenburns {
    animation: kenBurnsLinear 12s ease-in-out infinite;
}
.loop-preview-kenburns-boomerang {
    animation: kenBurnsBoomerang 12s ease-in-out infinite;
}
.loop-preview-zoom-out {
    animation: zoomOutSmooth 12s ease-in-out infinite;
}
.loop-preview-pan-lr {
    animation: panLeftRight 14s ease-in-out infinite;
}
.loop-preview-pan-ud {
    animation: panUpDown 14s ease-in-out infinite;
}
.loop-preview-float {
    animation: cinematicFloat 14s ease-in-out infinite;
}
.loop-preview-pulse-glow {
    animation: pulseGlowSoft 10s ease-in-out infinite;
}
</style>
