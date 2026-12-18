<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import EffectsPanel from '@/Components/Visualizer/EffectsPanel.vue';
import LayersPanel from '@/Components/Visualizer/LayersPanel.vue';
import LyricsPanel from '@/Components/Visualizer/LyricsPanel.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import { api, extractApiError } from '@/lib/api';
import { downloadFileFromUrl, safeFilename } from '@/lib/download';
import { clamp, formatClockTime, formatLrcTime, parseLyricsForRender, parseRawLyrics } from '@/render/visualizer/lyrics';
import { renderVisualizerOfflineMp4 } from '@/render/visualizer/offlineExport';
import { VisualizerCanvasEngine } from '@/render/visualizer/renderer';
import {
    createDefaultVisualizerSettings,
    LOGO_ANIMATIONS,
    TRANSITION_OPTIONS,
    VISUALIZER_TEMPLATES,
    type BgMediaRuntime,
    type DragTarget,
    type ImageLayer,
    type SpectrumLayer,
    type VisualizerSettings,
    type VisualizerTemplatePreset,
} from '@/render/visualizer/types';
import { useAuthStore } from '@/stores/auth';

interface GeneratedAudioOption {
    asset_uuid: string;
    label: string;
    group: string;
    duration_seconds: number | null;
    archived_to_drive: boolean;
}

interface BgMediaProp {
    asset_uuid: string;
    name: string;
    is_video: boolean;
    url: string;
    tx: string;
    td: number;
}

interface ProjectProp {
    uuid: string;
    title: string;
    aspect_ratio: string;
}

const props = defineProps<{
    project: ProjectProp;
    initial_state: Partial<VisualizerSettings> | null;
    audio_url: string | null;
    audio_name: string | null;
    audio_duration_ms: number;
    logo_url: string | null;
    bg_media: BgMediaProp[];
    generated_audios?: GeneratedAudioOption[];
    free_renders_left: number;
}>();

const { t } = useI18n();
const authStore = useAuthStore();

const settings = ref<VisualizerSettings>(createDefaultVisualizerSettings(props.initial_state ?? undefined));
if (!props.initial_state?.rs && props.project.aspect_ratio === '9:16') {
    settings.value.rs = '1080x1920';
}

const activeTab = ref<'audio' | 'lirik' | 'latar' | 'layer' | 'efek' | 'out'>('audio');
const hidePanel = ref(false);
const statusText = ref('Pilih atau unggah file audio lalu tekan Putar. Render offline menghasilkan MP4.');
const freeLeft = ref(props.free_renders_left);
const savingServer = ref(false);
const syncingUpload = ref(false);
const audioSearchQuery = ref('');
const selectedGeneratedUuid = ref('');
const selectingGeneratedAudio = ref(false);

const filteredGeneratedAudios = computed<GeneratedAudioOption[]>(() => {
    const list = props.generated_audios ?? [];
    const q = audioSearchQuery.value.trim().toLowerCase();
    if (!q) return list;
    return list.filter((item) => item.label.toLowerCase().includes(q) || item.group.toLowerCase().includes(q));
});

const canvasRef = ref<HTMLCanvasElement | null>(null);
const audioElRef = ref<HTMLAudioElement | null>(null);
const stageWrapRef = ref<HTMLDivElement | null>(null);

const audioSrcUrl = ref<string | null>(props.audio_url);
const audioFileName = ref<string>(props.audio_name ?? '');
const currentAudioFile = ref<File | null>(null);
const isPlaying = ref(false);
const currentTimeSec = ref(0);
const durationSec = ref(props.audio_duration_ms > 0 ? props.audio_duration_ms / 1000 : 0);
const playbackSpeed = ref(1);
const loopAudio = ref(true);
const seekingSlider = ref(false);

const bgMedia = ref<BgMediaRuntime[]>([]);
const logoImg = ref<HTMLImageElement | null>(null);
const imgLayers = ref<ImageLayer[]>(
    Array.isArray(props.initial_state?.layers)
        ? props.initial_state.layers.map((l) => {
              const img = new Image();
              img.src = l.src;
              return { ...l, img };
          })
        : [],
);
const dragTarget = ref<DragTarget>('none');
const selectedSpLayerIdx = ref(-1);
const selectedImgLayerIdx = ref(-1);

// Tap-sync state
const tapActive = ref(false);
const tapIdx = ref(0);
const tapTimes = ref<number[]>([]);
const tapPlainLines = ref<string[]>([]);

// Export / Recording state
const offlineBusy = ref(false);
const offlinePercent = ref(0);
const offlineEtaMin = ref(0);
let offlineAbort: AbortController | null = null;
const lastRenderedVideo = ref<Blob | File | null>(null);
const extendLoopMinutes = ref<number>(300);
const extendLoopAutoDrive = ref<boolean>(true);
const extendLoopBusy = ref<boolean>(false);
const extendLoopError = ref<string | null>(null);
const extendLoopJob = ref<{
    uuid: string;
    title: string;
    status: string;
    progress: number;
    stage_message: string | null;
    download_url: string | null;
    drive_web_url: string | null;
    output_size_bytes: number | null;
    error_message: string | null;
} | null>(null);
let extendLoopPollTimer: number | null = null;
const recActive = ref(false);
let mediaRec: MediaRecorder | null = null;
let recPart = 0;
let recSegmentTimer: number | null = null;
let recStream: MediaStream | null = null;
let recWakeLock: WakeLockSentinel | null = null;

// Web Audio runtime
let audioCtx: AudioContext | null = null;
let analyser: AnalyserNode | null = null;
let mediaDest: MediaStreamAudioDestinationNode | null = null;
let freqData = new Uint8Array(1024);
let waveData = new Uint8Array(2048);
let engine: VisualizerCanvasEngine | null = null;
let rafId = 0;
let lastFrameTs = 0;
let dragSession: Record<string, unknown> | null = null;
let replaceBgIdx = -1;
const replaceInputRef = ref<HTMLInputElement | null>(null);

const canvasDimensions = computed(() => {
    const [w, h] = settings.value.rs.split('x').map(Number);
    return { w: w || 1280, h: h || 720 };
});

const parsedLyrics = computed(() => parseLyricsForRender(settings.value.lyr, durationSec.value));

const currentActiveLyric = computed(() => {
    const ct = currentTimeSec.value + settings.value.off;
    let current = '';
    for (const line of parsedLyrics.value) {
        if (line.t <= ct) current = line.x;
        else break;
    }
    return current;
});

const activeBackgroundIdx = computed(() => {
    if (!bgMedia.value.length) return -1;
    const N = bgMedia.value.length;
    const dur = Number.isFinite(durationSec.value) && durationSec.value > 0 ? durationSec.value : N * 10;
    const fit = settings.value.bgm === 'fit';
    const D = Math.max(2, fit ? dur / N : settings.value.bgd);
    const idx = Math.floor(currentTimeSec.value / D);
    return fit ? Math.min(idx, N - 1) : idx % N;
});

function setStatus(msg: string): void {
    statusText.value = msg;
}

function initWebAudio(): void {
    if (audioCtx || !audioElRef.value) return;
    const Ctor = window.AudioContext || (window as unknown as { webkitAudioContext: typeof AudioContext }).webkitAudioContext;
    audioCtx = new Ctor();
    analyser = audioCtx.createAnalyser();
    analyser.fftSize = 2048;
    analyser.smoothingTimeConstant = 0.8;
    const source = audioCtx.createMediaElementSource(audioElRef.value);
    mediaDest = audioCtx.createMediaStreamDestination();
    source.connect(analyser);
    analyser.connect(audioCtx.destination);
    analyser.connect(mediaDest);
    freqData = new Uint8Array(analyser.frequencyBinCount);
    waveData = new Uint8Array(analyser.fftSize);
}

function togglePlay(): void {
    const audioEl = audioElRef.value;
    if (!audioEl || !audioSrcUrl.value) {
        setStatus('Unggah file audio terlebih dahulu di tab Audio & Spektrum.');
        return;
    }
    initWebAudio();
    audioCtx?.resume();
    if (audioEl.paused) {
        audioEl.play().catch((e) => setStatus(`Gagal memutar audio: ${e instanceof Error ? e.message : ''}`));
    } else {
        audioEl.pause();
    }
}

function seekTo(sec: number): void {
    const audioEl = audioElRef.value;
    if (!audioEl || !Number.isFinite(durationSec.value) || durationSec.value <= 0) return;
    const next = clamp(sec, 0, durationSec.value);
    audioEl.currentTime = next;
    currentTimeSec.value = next;
}

function seekBy(delta: number): void {
    seekTo(currentTimeSec.value + delta);
}

async function getDecodedAudioBuffer(): Promise<AudioBuffer> {
    initWebAudio();
    if (!audioCtx) throw new Error('AudioContext tidak tersedia.');
    if (currentAudioFile.value) {
        return audioCtx.decodeAudioData(await currentAudioFile.value.arrayBuffer());
    }
    if (!audioSrcUrl.value) {
        throw new Error('Pilih atau unggah file audio terlebih dahulu.');
    }
    const resp = await fetch(audioSrcUrl.value, { credentials: 'same-origin' });
    if (!resp.ok) throw new Error(`Gagal mengunduh audio (HTTP ${resp.status}).`);
    return audioCtx.decodeAudioData(await resp.arrayBuffer());
}

async function handleAudioUpload(ev: Event): Promise<void> {
    const input = ev.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';
    if (!file) return;

    currentAudioFile.value = file;
    audioFileName.value = file.name;
    const blobUrl = URL.createObjectURL(file);
    audioSrcUrl.value = blobUrl;

    syncingUpload.value = true;
    setStatus(`Mengunggah audio ${file.name} ke server…`);
    try {
        const uploaded = await api.uploadVisualizerAudio(props.project.uuid, file);
        audioSrcUrl.value = uploaded.url;
        if (!settings.value.tt1.trim()) {
            settings.value.tt1 = file.name.replace(/\.[^.]+$/, '');
        }
        setStatus(`Audio siap & tersimpan: ${file.name}`);
    } catch (err) {
        setStatus(`Audio aktif lokal (gagal simpan ke server: ${extractApiError(err).message})`);
    } finally {
        syncingUpload.value = false;
    }
}

async function handleSelectGeneratedAudio(): Promise<void> {
    const chosen = (props.generated_audios ?? []).find((a) => a.asset_uuid === selectedGeneratedUuid.value);
    if (!chosen || selectingGeneratedAudio.value) {
        return;
    }
    selectingGeneratedAudio.value = true;
    setStatus(
        chosen.archived_to_drive
            ? `Memulihkan "${chosen.label}" dari Google Drive…`
            : `Memuat audio "${chosen.label}"…`,
    );
    try {
        const res = await api.selectVisualizerAudio(props.project.uuid, chosen.asset_uuid, chosen.label);
        currentAudioFile.value = null;
        audioFileName.value = res.name;
        audioSrcUrl.value = res.url;
        if (res.duration_ms && res.duration_ms > 0) {
            durationSec.value = res.duration_ms / 1000;
        }
        isPlaying.value = false;
        currentTimeSec.value = 0;
        if (audioElRef.value) {
            audioElRef.value.pause();
            audioElRef.value.src = res.url;
            audioElRef.value.load();
        }
        if (!settings.value.tt1.trim()) {
            settings.value.tt1 = chosen.label.replace(/^\[[^\]]+\]\s*/, '').replace(/\s*\(V\d+\)$/, '');
        }
        setStatus(`Audio siap dipakai: ${res.name} (tanpa upload ulang!)`);
    } catch (err) {
        setStatus(`Gagal memuat audio: ${extractApiError(err).message}`);
    } finally {
        selectingGeneratedAudio.value = false;
    }
}

function makeBgItem(name: string, url: string, isVideo: boolean, assetUuid?: string, tx = 'global', td = 0): BgMediaRuntime {
    let el: HTMLImageElement | HTMLVideoElement;
    if (isVideo) {
        const vid = document.createElement('video');
        vid.muted = true;
        vid.loop = true;
        vid.playsInline = true;
        vid.preload = 'auto';
        vid.crossOrigin = 'anonymous';
        vid.src = url;
        el = vid;
    } else {
        const img = new Image();
        img.crossOrigin = 'anonymous';
        img.src = url;
        el = img;
    }
    return {
        id: `${Date.now()}_${Math.random().toString(36).slice(2, 7)}`,
        asset_uuid: assetUuid,
        n: name,
        v: isVideo,
        u: url,
        el,
        act: false,
        tx,
        td,
    };
}

function sortBgMedia(): void {
    const mode = settings.value.bgsq;
    const list = [...bgMedia.value];
    if (mode === 'acak') {
        for (let i = list.length - 1; i > 0; i--) {
            const j = Math.floor(Math.random() * (i + 1));
            [list[i], list[j]] = [list[j], list[i]];
        }
    } else if (mode === 'nama') {
        list.sort((a, b) => a.n.localeCompare(b.n, undefined, { numeric: true }));
    }
    bgMedia.value = list;
}

async function handleBgUpload(ev: Event): Promise<void> {
    const input = ev.target as HTMLInputElement;
    const files = [...(input.files ?? [])];
    input.value = '';
    if (!files.length) return;

    syncingUpload.value = true;
    try {
        for (const f of files) {
            try {
                const uploaded = await api.uploadVisualizerMedia(props.project.uuid, f);
                bgMedia.value.push(makeBgItem(uploaded.name, uploaded.url, uploaded.is_video, uploaded.asset_uuid));
            } catch {
                bgMedia.value.push(makeBgItem(f.name, URL.createObjectURL(f), f.type.startsWith('video/')));
            }
        }
        if (settings.value.bgsq !== 'manual') sortBgMedia();
        setStatus(`Latar: ${bgMedia.value.length} file siap.`);
    } finally {
        syncingUpload.value = false;
    }
}

async function handleReplaceBg(ev: Event): Promise<void> {
    const input = ev.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';
    if (!file || replaceBgIdx < 0 || !bgMedia.value[replaceBgIdx]) return;

    const old = bgMedia.value[replaceBgIdx];
    try {
        const uploaded = await api.uploadVisualizerMedia(props.project.uuid, file);
        bgMedia.value[replaceBgIdx] = makeBgItem(uploaded.name, uploaded.url, uploaded.is_video, uploaded.asset_uuid, old.tx, old.td);
    } catch {
        bgMedia.value[replaceBgIdx] = makeBgItem(file.name, URL.createObjectURL(file), file.type.startsWith('video/'), undefined, old.tx, old.td);
    }
    replaceBgIdx = -1;
}

function moveBg(from: number, to: number): void {
    const clamped = clamp(to, 0, bgMedia.value.length - 1);
    if (from === clamped) return;
    const list = [...bgMedia.value];
    const [item] = list.splice(from, 1);
    list.splice(clamped, 0, item);
    settings.value.bgsq = 'manual';
    bgMedia.value = list;
}

function removeBg(idx: number): void {
    const target = bgMedia.value[idx];
    if (target?.v && target.el) {
        (target.el as HTMLVideoElement).pause();
    }
    bgMedia.value.splice(idx, 1);
}

function randomizeBgTransitions(): void {
    bgMedia.value.forEach((b, i) => {
        let tx = TRANSITION_OPTIONS[0][0];
        let guard = 0;
        do {
            tx = TRANSITION_OPTIONS[Math.floor(Math.random() * TRANSITION_OPTIONS.length)][0];
            guard++;
        } while (guard < 8 && i > 0 && tx === bgMedia.value[i - 1].tx);
        b.tx = tx;
    });
}

async function handleLogoUpload(ev: Event): Promise<void> {
    const input = ev.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';
    if (!file) return;
    const img = new Image();
    img.crossOrigin = 'anonymous';
    try {
        const res = await api.uploadVisualizerLogo(props.project.uuid, file);
        img.src = res.url;
        setStatus('Logo diunggah ke server.');
    } catch {
        img.src = URL.createObjectURL(file);
    }
    logoImg.value = img;
}

function addSpectrumLayer(): void {
    const cur = settings.value.style;
    const layer: SpectrumLayer = {
        id: `${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
        style: cur === 'bars' ? 'mirror' : cur === 'mirror' ? 'circle' : 'bars',
        mode: settings.value.mode,
        c1: settings.value.c1,
        c2: settings.value.c2,
        n: settings.value.n,
        bh: settings.value.bh,
        bw: settings.value.bw,
        sens: settings.value.sens,
        sL: 0,
        sR: 0,
        sT: 20,
        sB: 420,
        op: 100,
        on: true,
    };
    settings.value.spl.push(layer);
    setStatus(`Layer spektrum #${settings.value.spl.length + 1} ditambahkan.`);
}

function applyTemplate(tpl: VisualizerTemplatePreset): void {
    Object.assign(settings.value, tpl.patch);
    const enabled = new Set(tpl.enableEffects);
    settings.value.fx.forEach((slot, idx) => {
        slot.on = enabled.has(idx);
    });
    engine?.clearLayoutCache();
    setStatus(`Template "${t(tpl.nameKey)}" diterapkan.`);
}

function fitLyricsToSafeZone(): void {
    if (!engine) return;
    const R = engine.getSafeZoneRect();
    settings.value.lmL = Math.round((R.x / engine.W) * 1280 + (R.v ? 10 : 0));
    settings.value.lmR = Math.round(((engine.W - R.x - R.w) / engine.W) * 1280 + (R.v ? 10 : 0));
    if (R.v) {
        settings.value.lmT = Math.round((R.y / engine.H) * 720 + 8);
        settings.value.lmB = Math.round(((engine.H - R.y - R.h) / engine.H) * 720 + 8);
    }
    setStatus(R.v ? 'Area lirik dipaskan ke zona aman 9:16.' : 'Area lirik dipaskan ke bingkai potong 9:16.');
}

async function saveToServer(): Promise<void> {
    if (savingServer.value) return;
    savingServer.value = true;
    try {
        const cleanState: Partial<VisualizerSettings> = { ...settings.value };
        delete cleanState.layers;
        await api.saveVisualizerState(props.project.uuid, {
            title: settings.value.tt1.trim() || props.project.title,
            aspect_ratio: settings.value.rs === '1080x1920' ? '9:16' : '16:9',
            state: cleanState as Record<string, unknown>,
            bg_media: bgMedia.value
                .filter((b) => Boolean(b.asset_uuid))
                .map((b) => ({ asset_uuid: b.asset_uuid, name: b.n, tx: b.tx, td: b.td })),
        });
        setStatus(t('visualizer.saved_server'));
    } catch (err) {
        setStatus(`Gagal menyimpan: ${extractApiError(err).message}`);
    } finally {
        savingServer.value = false;
    }
}

function exportProjectJson(): void {
    const cleanLayers = imgLayers.value.map(({ img: _img, ...rest }) => rest);
    const payload = {
        app: 'visualizer-musik',
        v: 2,
        set: { ...settings.value, layers: cleanLayers },
        spl: settings.value.spl,
    };
    const url = URL.createObjectURL(new Blob([JSON.stringify(payload, null, 2)], { type: 'application/json' }));
    const a = document.createElement('a');
    a.href = url;
    a.download = `${(settings.value.tt1 || 'visualizer').replace(/[^a-z0-9-_]/gi, '_')}.proyek.json`;
    a.click();
    setTimeout(() => URL.revokeObjectURL(url), 4000);
}

async function importProjectJson(ev: Event): Promise<void> {
    const input = ev.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';
    if (!file) return;
    try {
        const raw = JSON.parse(await file.text()) as { set?: Partial<VisualizerSettings>; spl?: SpectrumLayer[]; layers?: ImageLayer[] };
        const patch = raw.set ?? (raw as Partial<VisualizerSettings>);
        settings.value = createDefaultVisualizerSettings({ ...settings.value, ...patch });
        if (Array.isArray(raw.spl)) settings.value.spl = raw.spl;
        const importedLayers = raw.layers ?? patch.layers;
        if (Array.isArray(importedLayers)) {
            imgLayers.value = importedLayers.map((l) => {
                const img = new Image();
                img.src = l.src;
                return { ...l, img };
            });
        }
        setStatus(`Proyek ${file.name} berhasil dibuka.`);
    } catch (err) {
        setStatus(`Gagal membuka proyek: ${err instanceof Error ? err.message : ''}`);
    }
}

function resetAll(): void {
    if (!window.confirm('Kembalikan semua pengaturan visualizer ke bawaan?')) return;
    settings.value = createDefaultVisualizerSettings();
    imgLayers.value = [];
    setStatus('Semua pengaturan dikembalikan ke bawaan.');
}

// Tap-sync handlers
function toggleTapSync(): void {
    if (tapActive.value) {
        recordTapStep();
        return;
    }
    const items = parseRawLyrics(settings.value.lyr).map((r) => r.raw);
    if (!audioSrcUrl.value || !items.length) {
        setStatus('Unggah audio & isi baris lirik dulu untuk Tap-sync.');
        return;
    }
    initWebAudio();
    audioCtx?.resume();
    tapPlainLines.value = items;
    tapTimes.value = [];
    tapIdx.value = 0;
    tapActive.value = true;
    if (audioElRef.value) {
        audioElRef.value.currentTime = 0;
        audioElRef.value.play().catch(() => {});
    }
    setStatus(`Tekan Spasi atau klik kanvas saat baris 1 dimulai: ${items[0]}`);
}

function recordTapStep(): void {
    if (!tapActive.value) return;
    tapTimes.value.push(currentTimeSec.value);
    tapIdx.value++;
    if (tapIdx.value >= tapPlainLines.value.length) {
        settings.value.lyr = tapPlainLines.value.map((line, i) => `${formatLrcTime(tapTimes.value[i] ?? 0)} ${line}`).join('\n');
        tapActive.value = false;
        setStatus('Tap-sync selesai! Waktu tersimpan di editor lirik.');
    } else {
        setStatus(`Berikut (${tapIdx.value + 1}/${tapPlainLines.value.length}): ${tapPlainLines.value[tapIdx.value]}`);
    }
}

// Canvas mouse dragging
function canvasCoords(e: PointerEvent) {
    const cv = canvasRef.value!;
    const rect = cv.getBoundingClientRect();
    const s = Math.min(rect.width / engine!.W, rect.height / engine!.H);
    return {
        s,
        x: (e.clientX - rect.left - (rect.width - engine!.W * s) / 2) / s,
        y: (e.clientY - rect.top - (rect.height - engine!.H * s) / 2) / s,
    };
}

function hitEdges(rect: { x: number; y: number; w: number; h: number }, x: number, y: number, tol: number) {
    const iy = y > rect.y - tol && y < rect.y + rect.h + tol;
    const ix = x > rect.x - tol && x < rect.x + rect.w + tol;
    return {
        l: iy && Math.abs(x - rect.x) < tol,
        r: iy && Math.abs(x - rect.x - rect.w) < tol,
        t: ix && Math.abs(y - rect.y) < tol,
        b: ix && Math.abs(y - rect.y - rect.h) < tol,
    };
}

function hitTestImageLayer(x: number, y: number, tol: number): { layer: ImageLayer; rs?: boolean; ed?: 'l' | 'r' | 't' | 'b' } | null {
    if (!engine) return null;
    const d = Number.isFinite(durationSec.value) && durationSec.value > 0 ? durationSec.value : 1e9;
    const order: ImageLayer[] = [];
    const sel = imgLayers.value[selectedImgLayerIdx.value];
    if (sel) order.push(sel);
    for (const z of ['top', 'mid', 'bg'] as const) {
        for (let i = imgLayers.value.length - 1; i >= 0; i--) {
            const l = imgLayers.value[i];
            if (l.z === z && l !== sel && l.on && currentTimeSec.value >= l.t0 && currentTimeSec.value <= (l.t1 ?? d)) {
                order.push(l);
            }
        }
    }
    for (const l of order) {
        if (!l.img?.naturalWidth) continue;
        const B = engine.imageLayerBoxRect(l);
        const nx = Math.min(Math.abs(x - B.x), Math.abs(x - B.x - B.w)) < tol;
        const ny = Math.min(Math.abs(y - B.y), Math.abs(y - B.y - B.h)) < tol;
        const inx = x >= B.x - tol && x <= B.x + B.w + tol;
        const iny = y >= B.y - tol && y <= B.y + B.h + tol;
        const big = B.w > 4 * tol && B.h > 4 * tol;
        if (nx && ny) return { layer: l, rs: true };
        if (big && nx && iny) return { layer: l, ed: Math.abs(x - B.x) < tol ? 'l' : 'r' };
        if (big && ny && inx) return { layer: l, ed: Math.abs(y - B.y) < tol ? 't' : 'b' };
        if (x >= B.x && x <= B.x + B.w && y >= B.y && y <= B.y + B.h) return { layer: l };
    }
    return null;
}

function onCanvasPointerDown(e: PointerEvent): void {
    if (tapActive.value) {
        recordTapStep();
        return;
    }
    if (!engine || dragTarget.value === 'none') return;
    const p = dragTarget.value;
    const q = canvasCoords(e);
    const tol = 14 / q.s;

    if (p === 'player_card') {
        if (settings.value.pb !== 'card') settings.value.pb = 'card';
        const B = engine.playerBox;
        if (!B) return;
        const ex = Math.abs(q.x - B.x) < tol || Math.abs(q.x - B.x - B.w) < tol;
        const ey = Math.abs(q.y - B.y) < tol || Math.abs(q.y - B.y - B.h) < tol;
        const iy = q.y > B.y - tol && q.y < B.y + B.h + tol;
        const ix = q.x > B.x - tol && q.x < B.x + B.w + tol;
        dragSession = {
            p,
            md: ex && iy ? 'w' : ey && ix ? 'h' : 'm',
            x: e.clientX,
            y: e.clientY,
            s: q.s,
            X: settings.value.pbx,
            Y: settings.value.pby,
        };
    } else if (p === 'image_layer') {
        const h = hitTestImageLayer(q.x, q.y, tol);
        if (!h) return;
        selectedImgLayerIdx.value = imgLayers.value.indexOf(h.layer);
        dragSession = {
            p,
            layer: h.layer,
            rs: h.rs,
            ed: h.ed,
            x: e.clientX,
            y: e.clientY,
            s: q.s,
            X: h.layer.x,
            Y: h.layer.y,
            Wd: h.layer.w,
            d0: Math.hypot(q.x - (engine.W * h.layer.x) / 100, q.y - (engine.H * h.layer.y) / 100) || 1,
        };
    } else if (p === 'title_logo') {
        const inside = (B: { x: number; y: number; w: number; h: number } | null) =>
            B && q.x >= B.x && q.x <= B.x + B.w && q.y >= B.y && q.y <= B.y + B.h;
        const which = inside(engine.logoBox) ? 'l' : engine.titleBox ? 't' : engine.logoBox ? 'l' : null;
        if (!which) {
            setStatus('Isi judul lagu atau unggah logo dulu (tab Latar & Judul).');
            return;
        }
        if (which === 'l' && engine.logoBox) {
            if (settings.value.lgp !== 'custom') {
                settings.value.lgx = ((engine.logoBox.x + engine.logoBox.w / 2) / engine.W) * 100;
                settings.value.lgy = ((engine.logoBox.y + engine.logoBox.h / 2) / engine.H) * 100;
                settings.value.lgp = 'custom';
            }
            dragSession = { p, which, x: e.clientX, y: e.clientY, s: q.s, X: settings.value.lgx, Y: settings.value.lgy };
        } else if (engine.titleBox) {
            if (settings.value.tp !== 'custom') {
                settings.value.tpx = ((engine.titleBox.cx ?? engine.W / 2) / engine.W) * 100;
                settings.value.tpy = ((engine.titleBox.cy ?? engine.H * 0.09) / engine.H) * 100;
                settings.value.tp = 'custom';
            }
            dragSession = { p, which, x: e.clientX, y: e.clientY, s: q.s, X: settings.value.tpx, Y: settings.value.tpy };
        }
    } else {
        const rect = p === 'lyric' ? engine.getLyricArea(settings.value) : engine.getSpectrumArea(settings.value, selectedSpLayerIdx.value);
        const h = hitEdges(rect, q.x, q.y, tol);
        const mv = !(h.l || h.r || h.t || h.b);
        const km = Math.max(engine.W, engine.H) / 1280;
        const spLayer = p === 'spectrum' && selectedSpLayerIdx.value >= 0 ? settings.value.spl[selectedSpLayerIdx.value] : null;
        dragSession = {
            p,
            x: e.clientX,
            y: e.clientY,
            s: q.s,
            kx: p === 'lyric' ? engine.W / 1280 : km,
            ky: p === 'lyric' ? engine.H / 720 : km,
            mL: mv || h.l,
            mR: mv || h.r,
            mT: mv || h.t,
            mB: mv || h.b,
            L: p === 'lyric' ? settings.value.lmL : spLayer ? spLayer.sL : settings.value.sL,
            R: p === 'lyric' ? settings.value.lmR : spLayer ? spLayer.sR : settings.value.sR,
            T: p === 'lyric' ? settings.value.lmT : spLayer ? spLayer.sT : settings.value.sT,
            B: p === 'lyric' ? settings.value.lmB : spLayer ? spLayer.sB : settings.value.sB,
        };
    }

    canvasRef.value?.setPointerCapture(e.pointerId);
    e.preventDefault();
}

function onCanvasPointerMove(e: PointerEvent): void {
    if (!engine || !dragSession) return;
    const ds = dragSession;
    const p = ds.p as DragTarget;

    if (p === 'player_card') {
        const q = canvasCoords(e);
        if (ds.md === 'w') settings.value.pbw = clamp((Math.abs(q.x - (engine.W * Number(ds.X)) / 100) * 2 * 100) / engine.W, 10, 100);
        else if (ds.md === 'h') settings.value.pbk = clamp((Math.abs(q.y - (engine.H * Number(ds.Y)) / 100) * 2) / (Math.max(engine.W, engine.H) / 1280), 24, 160);
        else {
            settings.value.pbx = clamp(Number(ds.X) + ((e.clientX - Number(ds.x)) / Number(ds.s) / engine.W) * 100, 0, 100);
            settings.value.pby = clamp(Number(ds.Y) + ((e.clientY - Number(ds.y)) / Number(ds.s) / engine.H) * 100, 0, 100);
        }
    } else if (p === 'image_layer') {
        const l = ds.layer as ImageLayer;
        const q = canvasCoords(e);
        if (ds.ed) {
            const F = engine.imageLayerFullRect(l);
            if (ds.ed === 'l') l.cl = clamp(((q.x - F.x) / F.w) * 100, 0, 97 - l.cr);
            else if (ds.ed === 'r') l.cr = clamp(((F.x + F.w - q.x) / F.w) * 100, 0, 97 - l.cl);
            else if (ds.ed === 't') l.ct = clamp(((q.y - F.y) / F.h) * 100, 0, 97 - l.cb);
            else l.cb = clamp(((F.y + F.h - q.y) / F.h) * 100, 0, 97 - l.ct);
        } else if (ds.rs) {
            l.w = clamp((Number(ds.Wd) * Math.hypot(q.x - (engine.W * l.x) / 100, q.y - (engine.H * l.y) / 100)) / Number(ds.d0), 2, 250);
        } else {
            l.x = clamp(Number(ds.X) + ((e.clientX - Number(ds.x)) / Number(ds.s) / engine.W) * 100, -20, 120);
            l.y = clamp(Number(ds.Y) + ((e.clientY - Number(ds.y)) / Number(ds.s) / engine.H) * 100, -20, 120);
        }
    } else if (p === 'title_logo') {
        const nx = clamp(Number(ds.X) + ((e.clientX - Number(ds.x)) / Number(ds.s) / engine.W) * 100, 0, 100);
        const ny = clamp(Number(ds.Y) + ((e.clientY - Number(ds.y)) / Number(ds.s) / engine.H) * 100, 0, 100);
        if (ds.which === 'l') {
            settings.value.lgx = nx;
            settings.value.lgy = ny;
        } else {
            settings.value.tpx = nx;
            settings.value.tpy = ny;
        }
    } else {
        const dx = (e.clientX - Number(ds.x)) / Number(ds.s) / Number(ds.kx);
        const dy = (e.clientY - Number(ds.y)) / Number(ds.s) / Number(ds.ky);
        const assignVal = (k: 'L' | 'R' | 'T' | 'B', val: number) => {
            const rounded = Math.round(val);
            if (p === 'lyric') {
                settings.value[`lm${k}`] = rounded;
            } else {
                const spLayer = selectedSpLayerIdx.value >= 0 ? settings.value.spl[selectedSpLayerIdx.value] : null;
                if (spLayer) spLayer[`s${k}`] = rounded;
                else settings.value[`s${k}`] = rounded;
            }
        };
        if (ds.mL) assignVal('L', Number(ds.L) + dx);
        if (ds.mR) assignVal('R', Number(ds.R) - dx);
        if (ds.mT) assignVal('T', Number(ds.T) + dy);
        if (ds.mB) assignVal('B', Number(ds.B) - dy);
    }
}

async function handleOfflineRender(): Promise<void> {
    if (offlineBusy.value) return;
    offlineBusy.value = true;
    offlinePercent.value = 0;
    offlineEtaMin.value = 0;
    offlineAbort = new AbortController();
    let writable: FileSystemWritableFileStream | null = null;
    let fileHandle: { getFile?: () => Promise<File>; createWritable: () => Promise<FileSystemWritableFileStream> } | null = null;

    try {
        const authRes = await api.authorizeRender(props.project.uuid);
        if (!authRes.allowed || !authRes.authorize_token) {
            throw new Error('Saldo kredit tidak mencukupi untuk render tambahan.');
        }

        const winPicker = (window as unknown as { showSaveFilePicker?: (opts: unknown) => Promise<{ getFile?: () => Promise<File>; createWritable: () => Promise<FileSystemWritableFileStream> }> }).showSaveFilePicker;
        if (winPicker) {
            try {
                fileHandle = await winPicker({
                    suggestedName: `${(settings.value.tt1 || 'visualizer').replace(/[^a-z0-9-_]/gi, '_')}.mp4`,
                    types: [{ description: 'Video MP4', accept: { 'video/mp4': ['.mp4'] } }],
                });
                writable = await fileHandle.createWritable();
            } catch {
                offlineBusy.value = false;
                setStatus('Penyimpanan file dibatalkan.');
                return;
            }
        }

        setStatus('Membaca dan mendekode audio untuk render MP4…');
        const audioBuf = await getDecodedAudioBuffer();
        if (audioElRef.value) audioElRef.value.pause();

        const res = await renderVisualizerOfflineMp4({
            audioBuffer: audioBuf,
            settings: settings.value,
            bgMedia: bgMedia.value,
            logoImg: logoImg.value,
            imgLayers: imgLayers.value,
            lyrics: parsedLyrics.value,
            signal: offlineAbort.signal,
            writableStream: writable,
            onProgress: (info) => {
                offlinePercent.value = info.percent;
                offlineEtaMin.value = info.etaMinutes;
                setStatus(`Render offline MP4: ${info.frame}/${info.total} frame (${info.percent}%), perkiraan sisa ~${info.etaMinutes} mnt.`);
            },
        });

        const completeRes = await api.completeRender({
            authorize_token: authRes.authorize_token,
            output_aspect: settings.value.rs === '1080x1920' ? '9:16' : '16:9',
            duration_ms: Math.round(audioBuf.duration * 1000),
        });
        freeLeft.value = completeRes.free_left;
        authStore.updateBalance(completeRes.credit_balance);

        if (res.blob) {
            lastRenderedVideo.value = res.blob;
            const url = URL.createObjectURL(res.blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `${(settings.value.tt1 || 'visualizer').replace(/[^a-z0-9-_]/gi, '_')}.mp4`;
            a.click();
            setTimeout(() => URL.revokeObjectURL(url), 5000);
        } else if (fileHandle?.getFile) {
            try {
                lastRenderedVideo.value = await fileHandle.getFile();
            } catch {
                // Ignore permission edge cases when handle wasn't readable
            }
        }
        setStatus(`Selesai! Video MP4 ${res.totalFrames} frame (${res.fps} fps) berhasil disimpan.`);
    } catch (err) {
        const msg = extractApiError(err).message || (err instanceof Error ? err.message : 'Render offline gagal.');
        setStatus(msg);
    } finally {
        offlineBusy.value = false;
        offlineAbort = null;
    }
}

async function submitExtendVideoLoop(videoSource: Blob | File): Promise<void> {
    extendLoopError.value = null;
    extendLoopBusy.value = true;
    try {
        const hrs = Math.round(extendLoopMinutes.value / 60);
        const loopTitle = `${settings.value.tt1 || project.title} (${hrs} Jam Loop)`;
        const res = await api.extendVideoToLoop({
            title: loopTitle,
            target_duration_minutes: extendLoopMinutes.value,
            auto_drive_cleanup: extendLoopAutoDrive.value,
            video: videoSource,
        });
        extendLoopJob.value = res.job as typeof extendLoopJob.value;
        setStatus(res.message);

        if (extendLoopPollTimer !== null) clearInterval(extendLoopPollTimer);
        extendLoopPollTimer = window.setInterval(async () => {
            if (!extendLoopJob.value) return;
            try {
                const updated = await api.getMusicLoop(extendLoopJob.value.uuid);
                extendLoopJob.value = updated.job as typeof extendLoopJob.value;
                if (['completed', 'failed'].includes(extendLoopJob.value?.status || '')) {
                    if (extendLoopPollTimer !== null) {
                        clearInterval(extendLoopPollTimer);
                        extendLoopPollTimer = null;
                    }
                }
            } catch {
                // Keep polling silently
            }
        }, 3500);
    } catch (err) {
        extendLoopError.value = extractApiError(err).message;
    } finally {
        extendLoopBusy.value = false;
    }
}

function onPickExtendMp4File(e: Event): void {
    const input = e.target as HTMLInputElement;
    const f = input.files?.[0];
    input.value = '';
    if (f) {
        void submitExtendVideoLoop(f);
    }
}

function startSegmentRecorder(): void {
    if (!recStream) return;
    const mt = [
        'video/mp4;codecs=avc1.640028,mp4a.40.2',
        'video/mp4;codecs=avc1,mp4a.40.2',
        'video/webm;codecs=vp8,opus',
        'video/webm;codecs=vp9,opus',
        'video/webm',
    ].find((x) => MediaRecorder.isTypeSupported(x)) || 'video/webm';
    const ext = mt.startsWith('video/mp4') ? 'mp4' : 'webm';
    const rec = new MediaRecorder(recStream, { mimeType: mt, videoBitsPerSecond: (settings.value.rb || 10) * 1_000_000 });
    const chunks: Blob[] = [];
    const partNo = ++recPart;
    rec.ondataavailable = (e) => e.data.size && chunks.push(e.data);
    rec.onstop = () => {
        const a = document.createElement('a');
        const url = URL.createObjectURL(new Blob(chunks, { type: mt.split(';')[0] }));
        a.href = url;
        a.download = `visualizer_bagian${partNo}.${ext}`;
        a.click();
        setTimeout(() => URL.revokeObjectURL(url), 5000);
        if (recActive.value) startSegmentRecorder();
    };
    rec.start(1000);
    mediaRec = rec;
    if (settings.value.sg > 0) {
        recSegmentTimer = window.setTimeout(() => rec.state === 'recording' && rec.stop(), settings.value.sg * 60_000);
    }
}

function toggleRealtimeRecord(): void {
    if (recActive.value) {
        recActive.value = false;
        if (recSegmentTimer !== null) clearTimeout(recSegmentTimer);
        if (mediaRec && mediaRec.state !== 'inactive') mediaRec.stop();
        audioElRef.value?.pause();
        recWakeLock?.release().catch(() => {});
        recWakeLock = null;
        setStatus('Rekaman real-time selesai dan diunduh.');
        return;
    }

    if (!canvasRef.value || !audioElRef.value || !audioSrcUrl.value) {
        setStatus('Unggah file audio dulu sebelum merekam.');
        return;
    }
    initWebAudio();
    audioCtx?.resume();
    recStream = canvasRef.value.captureStream(30);
    mediaDest?.stream.getAudioTracks().forEach((track) => recStream?.addTrack(track));
    playbackSpeed.value = 1;
    audioElRef.value.playbackRate = 1;
    loopAudio.value = false;
    audioElRef.value.loop = false;
    audioElRef.value.currentTime = 0;
    recPart = 0;
    recActive.value = true;
    audioElRef.value.play().catch(() => {});
    startSegmentRecorder();
    navigator.wakeLock?.request('screen').then((w) => { recWakeLock = w; }).catch(() => {});
    setStatus('Sedang merekam real-time — jangan tutup tab browser.');
}

function onKeyDown(e: KeyboardEvent): void {
    if (tapActive.value) {
        if (e.code === 'Escape') {
            tapActive.value = false;
            setStatus('Tap-sync dibatalkan.');
        } else if (e.code === 'Space' && (e.target as HTMLElement)?.tagName !== 'TEXTAREA') {
            e.preventDefault();
            recordTapStep();
        }
        return;
    }
    const tag = (e.target as HTMLElement)?.tagName;
    if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return;
    const step = e.altKey ? 0.1 : e.shiftKey ? 1 : 5;
    if (e.code === 'Space') {
        e.preventDefault();
        togglePlay();
    } else if (e.code === 'ArrowLeft') {
        e.preventDefault();
        seekBy(-step);
    } else if (e.code === 'ArrowRight') {
        e.preventDefault();
        seekBy(step);
    }
}

watch(canvasDimensions, ({ w, h }) => engine?.resize(w, h));
watch(playbackSpeed, (v) => {
    if (audioElRef.value) audioElRef.value.playbackRate = v;
});
watch(loopAudio, (v) => {
    if (audioElRef.value) audioElRef.value.loop = v;
});

onMounted(() => {
    if (props.bg_media?.length) {
        bgMedia.value = props.bg_media.map((m) => makeBgItem(m.name, m.url, m.is_video, m.asset_uuid, m.tx, m.td));
    }
    if (props.logo_url) {
        const img = new Image();
        img.crossOrigin = 'anonymous';
        img.src = props.logo_url;
        logoImg.value = img;
    }

    if (canvasRef.value) {
        engine = new VisualizerCanvasEngine(canvasRef.value);
        engine.resize(canvasDimensions.value.w, canvasDimensions.value.h);
    }

    try {
        document.fonts?.ready.then(() => engine?.clearLayoutCache());
    } catch {
        // ignore font ready failures
    }

    window.addEventListener('keydown', onKeyDown);

    const loop = (ts: number) => {
        rafId = requestAnimationFrame(loop);
        if (!engine || offlineBusy.value) return;
        const dt = Math.min(100, ts - (lastFrameTs || ts));
        lastFrameTs = ts;

        const audioEl = audioElRef.value;
        if (audioEl && !seekingSlider.value) {
            currentTimeSec.value = audioEl.currentTime || 0;
        }

        if (analyser) {
            analyser.getByteFrequencyData(freqData);
            analyser.getByteTimeDomainData(waveData);
        }

        engine.renderFrame(
            currentTimeSec.value,
            durationSec.value,
            dt,
            { active: Boolean(analyser), freq: freqData, wave: waveData },
            settings.value,
            bgMedia.value,
            logoImg.value,
            imgLayers.value,
            parsedLyrics.value,
            {
                isPlaying: isPlaying.value,
                isOffline: false,
                showGuides: !recActive.value,
                dragTarget: dragTarget.value,
                selectedSpLayerIdx: selectedSpLayerIdx.value,
                selectedImgLayerIdx: selectedImgLayerIdx.value,
            },
        );
    };
    rafId = requestAnimationFrame(loop);
});

onBeforeUnmount(() => {
    cancelAnimationFrame(rafId);
    window.removeEventListener('keydown', onKeyDown);
    if (recSegmentTimer !== null) clearTimeout(recSegmentTimer);
    if (extendLoopPollTimer !== null) clearInterval(extendLoopPollTimer);
    if (mediaRec && mediaRec.state !== 'inactive') mediaRec.stop();
    recWakeLock?.release().catch(() => {});
    audioElRef.value?.pause();
    audioCtx?.close().catch(() => {});
});
</script>

<template>
    <Head :title="t('visualizer.title')" />
    <AppLayout>
        <!-- Top Toolbar -->
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2 rounded-2xl border border-slate-800 bg-slate-900/80 px-4 py-2.5">
            <div class="flex flex-wrap items-center gap-3">
                <Link href="/dashboard" class="text-xs font-medium text-amber-400 hover:underline">
                    {{ t('visualizer.back_dashboard') }}
                </Link>
                <h1 class="text-sm font-bold text-slate-100">
                    🎚 {{ t('visualizer.title') }} — {{ settings.tt1 || project.title }}
                </h1>
                <span class="rounded-full border border-emerald-500/30 bg-emerald-500/10 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-300">
                    {{ t('motion.free_quota_left', { count: freeLeft }) }}
                </span>
            </div>

            <div class="flex flex-wrap items-center gap-1.5 text-xs">
                <button
                    type="button"
                    :disabled="savingServer"
                    class="rounded-lg bg-amber-400 px-3 py-1.5 font-bold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                    @click="saveToServer"
                >
                    {{ savingServer ? t('visualizer.saving_server') : t('visualizer.save_server') }}
                </button>
                <button type="button" class="rounded-lg border border-slate-700 px-2.5 py-1.5 text-slate-200 hover:border-amber-400" @click="exportProjectJson">
                    💾 {{ t('visualizer.export_json') }}
                </button>
                <label class="cursor-pointer rounded-lg border border-slate-700 px-2.5 py-1.5 text-slate-200 hover:border-amber-400">
                    📂 {{ t('visualizer.import_json') }}
                    <input type="file" accept=".json,application/json" class="hidden" @change="importProjectJson" />
                </label>
                <button type="button" class="rounded-lg border border-slate-700 px-2.5 py-1.5 text-slate-300 hover:border-rose-400" @click="resetAll">
                    ↺ {{ t('visualizer.reset_all') }}
                </button>
                <button type="button" class="rounded-lg border border-slate-700 px-2.5 py-1.5 text-slate-200" @click="hidePanel = !hidePanel">
                    {{ hidePanel ? 'Tampilkan panel' : 'Sembunyikan panel' }}
                </button>
                <button
                    type="button"
                    class="rounded-lg border border-slate-700 px-2.5 py-1.5 text-slate-200"
                    @click="stageWrapRef?.requestFullscreen?.().catch(() => {})"
                >
                    ⛶ Layar penuh
                </button>
            </div>
        </div>

        <!-- Quick 1-click presets bar -->
        <div class="mb-3 flex flex-wrap items-center gap-2 text-xs">
            <span class="font-semibold text-slate-400">Template Cepat:</span>
            <button
                v-for="tpl in VISUALIZER_TEMPLATES"
                :key="tpl.id"
                type="button"
                class="rounded-full border border-slate-700 bg-slate-900 px-3 py-1 font-medium text-slate-200 hover:border-amber-400 hover:text-amber-300"
                @click="applyTemplate(tpl)"
            >
                {{ t(tpl.nameKey) }}
            </button>
        </div>

        <!-- Main Workspace Grid -->
        <div ref="stageWrapRef" class="grid gap-4" :class="hidePanel ? 'grid-cols-1' : 'lg:grid-cols-12'">
            <!-- Left: Canvas Stage + Transport -->
            <div class="flex flex-col overflow-hidden rounded-2xl border border-slate-800 bg-slate-950" :class="hidePanel ? 'col-span-1' : 'lg:col-span-7 xl:col-span-8'">
                <div class="relative flex min-h-[320px] flex-1 items-center justify-center bg-[#07070a] p-2 sm:min-h-[460px]">
                    <canvas
                        ref="canvasRef"
                        :width="canvasDimensions.w"
                        :height="canvasDimensions.h"
                        class="max-h-[62vh] max-w-full object-contain select-none"
                        @pointerdown="onCanvasPointerDown"
                        @pointermove="onCanvasPointerMove"
                        @pointerup="dragSession = null"
                        @pointercancel="dragSession = null"
                    />
                </div>

                <!-- Transport & Seek Bar -->
                <div class="space-y-2 border-t border-slate-800 bg-slate-900/90 px-4 py-3">
                    <div class="flex items-center gap-3">
                        <span class="min-w-[70px] font-mono text-xs text-slate-200">{{ formatClockTime(currentTimeSec) }}</span>
                        <div class="relative flex-1">
                            <input
                                :value="Math.round(currentTimeSec * 100)"
                                type="range"
                                min="0"
                                :max="Math.max(100, Math.round((durationSec || 180) * 100))"
                                step="1"
                                class="w-full cursor-pointer accent-amber-400"
                                @pointerdown="seekingSlider = true"
                                @pointerup="seekingSlider = false"
                                @input="(e) => seekTo(Number((e.target as HTMLInputElement).value) / 100)"
                            />
                            <div class="relative h-2">
                                <i
                                    v-for="(line, idx) in parsedLyrics"
                                    :key="idx"
                                    class="absolute top-0 h-2 w-0.5 -ml-px bg-amber-300/80"
                                    :style="{ left: `${Math.min(100, (line.t / Math.max(1, durationSec || 180)) * 100)}%` }"
                                />
                            </div>
                        </div>
                        <span class="min-w-[70px] text-right font-mono text-xs text-slate-200">{{ formatClockTime(durationSec) }}</span>
                    </div>

                    <p class="min-h-[18px] truncate text-xs text-amber-300/90">
                        {{ currentActiveLyric ? `♪ ${currentActiveLyric}` : '' }}
                    </p>

                    <div class="flex flex-wrap items-center gap-1.5 text-xs">
                        <button type="button" class="rounded-lg border border-slate-700 px-2.5 py-1.5 text-slate-200" @click="seekBy(-5)">⏪ 5 dtk</button>
                        <button type="button" class="rounded-lg border border-slate-700 px-2 py-1.5 text-slate-200" @click="seekBy(-1)">‹ 1 dtk</button>
                        <button type="button" class="rounded-lg border border-slate-700 px-2 py-1.5 text-slate-200" @click="seekBy(-0.1)">‹ 0,1</button>
                        <button type="button" class="rounded-lg bg-amber-400 px-4 py-1.5 font-bold text-slate-950 hover:bg-amber-300" @click="togglePlay">
                            {{ isPlaying ? '⏸ Jeda' : '▶ Putar' }}
                        </button>
                        <button type="button" class="rounded-lg border border-slate-700 px-2 py-1.5 text-slate-200" @click="seekBy(0.1)">0,1 ›</button>
                        <button type="button" class="rounded-lg border border-slate-700 px-2 py-1.5 text-slate-200" @click="seekBy(1)">1 dtk ›</button>
                        <button type="button" class="rounded-lg border border-slate-700 px-2.5 py-1.5 text-slate-200" @click="seekBy(5)">5 dtk ⏩</button>

                        <label class="ml-auto flex items-center gap-1.5 text-slate-300">
                            <span>Kecepatan</span>
                            <select v-model.number="playbackSpeed" class="rounded border border-slate-700 bg-slate-950 px-2 py-1 text-slate-100">
                                <option :value="0.5">0,5×</option>
                                <option :value="0.75">0,75×</option>
                                <option :value="1">1×</option>
                                <option :value="1.25">1,25×</option>
                                <option :value="1.5">1,5×</option>
                            </select>
                        </label>
                        <label class="flex items-center gap-1 text-slate-300">
                            <input v-model="loopAudio" type="checkbox" class="accent-amber-400" />
                            <span>Ulang</span>
                        </label>
                    </div>
                </div>

                <!-- Status bar -->
                <div class="border-t border-slate-800 bg-slate-950 px-4 py-2 text-xs text-slate-300">
                    {{ statusText }}
                </div>
            </div>

            <!-- Right: 6 Tab Controls -->
            <aside v-if="!hidePanel" class="flex flex-col overflow-hidden rounded-2xl border border-slate-800 bg-slate-900/70 lg:col-span-5 xl:col-span-4">
                <nav class="flex flex-wrap gap-1 border-b border-slate-800 p-2">
                    <button
                        v-for="tab in [
                            { id: 'audio', label: 'Audio & Spektrum' },
                            { id: 'lirik', label: 'Lirik' },
                            { id: 'latar', label: 'Latar & Judul' },
                            { id: 'layer', label: 'Layer gambar' },
                            { id: 'efek', label: 'Efek (25)' },
                            { id: 'out', label: 'Output MP4' },
                        ]"
                        :key="tab.id"
                        type="button"
                        class="rounded-lg px-2.5 py-1.5 text-xs font-semibold transition"
                        :class="activeTab === tab.id ? 'bg-amber-400 text-slate-950' : 'text-slate-300 hover:bg-slate-800'"
                        @click="activeTab = tab.id as typeof activeTab"
                    >
                        {{ tab.label }}
                    </button>
                </nav>

                <div class="max-h-[72vh] flex-1 overflow-y-auto p-3.5">
                    <!-- TAB 1: AUDIO & SPEKTRUM -->
                    <div v-if="activeTab === 'audio'" class="space-y-4">
                        <div class="space-y-3 rounded-xl border border-slate-800 bg-slate-950/60 p-3 text-xs">
                            <div class="space-y-1.5">
                                <span class="block font-semibold text-emerald-300">🎵 Pilih dari Musik / VO Hasil Generate</span>
                                <template v-if="(props.generated_audios ?? []).length > 0">
                                    <input
                                        v-model="audioSearchQuery"
                                        type="text"
                                        placeholder="Cari judul lagu, album, atau VO…"
                                        class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-[11px] text-slate-200 placeholder:text-slate-500"
                                    />
                                    <div class="flex gap-1.5">
                                        <select
                                            v-model="selectedGeneratedUuid"
                                            class="min-w-0 flex-1 rounded-lg border border-slate-700 bg-slate-900 px-2 py-1.5 text-[11px] text-slate-100"
                                        >
                                            <option value="">-- Pilih lagu / VO ({{ filteredGeneratedAudios.length }}) --</option>
                                            <option
                                                v-for="item in filteredGeneratedAudios"
                                                :key="item.asset_uuid"
                                                :value="item.asset_uuid"
                                            >
                                                {{ item.group }} · {{ item.label }}{{ item.duration_seconds ? ` (${Math.floor(item.duration_seconds / 60)}:${String(item.duration_seconds % 60).padStart(2, '0')})` : '' }}{{ item.archived_to_drive ? ' [☁️ Drive]' : '' }}
                                            </option>
                                        </select>
                                        <button
                                            type="button"
                                            :disabled="!selectedGeneratedUuid || selectingGeneratedAudio"
                                            class="shrink-0 rounded-lg bg-emerald-500 px-3 py-1.5 text-[11px] font-bold text-slate-950 hover:bg-emerald-400 disabled:opacity-50"
                                            @click="handleSelectGeneratedAudio"
                                        >
                                            {{ selectingGeneratedAudio ? 'Memuat…' : 'Pakai' }}
                                        </button>
                                    </div>
                                </template>
                                <p v-else class="text-[11px] text-slate-500">
                                    Belum ada lagu/VO tersimpan — generate di Studio Musik atau Voice Studio terlebih dahulu.
                                </p>
                            </div>

                            <div class="border-t border-slate-800/80 pt-2.5">
                                <label class="block font-semibold text-amber-300">
                                    <span class="mb-1 block">Atau Upload File dari Perangkat (MP3 / WAV / M4A)</span>
                                    <input
                                        type="file"
                                        accept="audio/*"
                                        class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-slate-200"
                                        @change="handleAudioUpload"
                                    />
                                </label>
                            </div>
                            <p v-if="audioFileName" class="text-[11px] text-emerald-300">
                                Audio aktif: {{ audioFileName }} {{ syncingUpload ? '(mengunggah…)' : '' }}
                            </p>
                        </div>

                        <div class="grid grid-cols-2 gap-2.5 rounded-xl border border-slate-800 bg-slate-950/60 p-3 text-xs text-slate-300">
                            <label>
                                <span class="mb-1 block">Gaya spektrum</span>
                                <select v-model="settings.style" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1.5 text-slate-100">
                                    <option value="bars">Bar klasik</option>
                                    <option value="mirror">Bar mirror</option>
                                    <option value="circle">Melingkar</option>
                                    <option value="wave">Gelombang</option>
                                </select>
                            </label>
                            <label>
                                <span class="mb-1 block">Mode warna</span>
                                <select v-model="settings.mode" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1.5 text-slate-100">
                                    <option value="gradient">Gradien</option>
                                    <option value="solid">Solid</option>
                                    <option value="random">Random</option>
                                    <option value="rainbow">Pelangi</option>
                                </select>
                            </label>
                            <label><span class="mb-1 block">Warna 1</span><input v-model="settings.c1" type="color" class="h-8 w-full rounded bg-slate-900" /></label>
                            <label><span class="mb-1 block">Warna 2</span><input v-model="settings.c2" type="color" class="h-8 w-full rounded bg-slate-900" /></label>
                            <label><span class="mb-1 block">Glare / flare ({{ settings.fl }})</span><input v-model.number="settings.fl" type="range" min="0" max="100" class="w-full accent-amber-400" /></label>
                            <label><span class="mb-1 block">Sensitivitas ({{ settings.sens }})</span><input v-model.number="settings.sens" type="range" min="50" max="200" class="w-full accent-amber-400" /></label>
                            <label>
                                <span class="mb-1 block">Jumlah bar</span>
                                <select v-model.number="settings.n" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1.5 text-slate-100">
                                    <option :value="32">32</option>
                                    <option :value="64">64</option>
                                    <option :value="96">96</option>
                                </select>
                            </label>
                            <label><span class="mb-1 block">Tinggi bar ({{ settings.bh }}%)</span><input v-model.number="settings.bh" type="range" min="20" max="150" class="w-full accent-amber-400" /></label>
                            <label class="col-span-2"><span class="mb-1 block">Lebar bar ({{ settings.bw }}%)</span><input v-model.number="settings.bw" type="range" min="10" max="100" class="w-full accent-amber-400" /></label>
                        </div>

                        <div class="space-y-2 rounded-xl border border-slate-800 bg-slate-950/60 p-3 text-xs text-slate-300">
                            <div class="grid grid-cols-4 gap-1.5 text-[11px]">
                                <label>Kiri<input v-model.number="settings.sL" type="number" class="w-full rounded border border-slate-700 bg-slate-900 px-1.5 py-1 text-slate-100" /></label>
                                <label>Kanan<input v-model.number="settings.sR" type="number" class="w-full rounded border border-slate-700 bg-slate-900 px-1.5 py-1 text-slate-100" /></label>
                                <label>Atas<input v-model.number="settings.sT" type="number" class="w-full rounded border border-slate-700 bg-slate-900 px-1.5 py-1 text-slate-100" /></label>
                                <label>Bawah<input v-model.number="settings.sB" type="number" class="w-full rounded border border-slate-700 bg-slate-900 px-1.5 py-1 text-slate-100" /></label>
                            </div>
                            <div class="flex flex-wrap gap-1.5 text-[11px]">
                                <button type="button" class="rounded border border-slate-700 px-2 py-1" @click="settings.sL = 0; settings.sR = 0; settings.sT = 420; settings.sB = 20;">Bawah</button>
                                <button type="button" class="rounded border border-slate-700 px-2 py-1" @click="settings.sL = 0; settings.sR = 0; settings.sT = 20; settings.sB = 420;">Atas</button>
                                <button type="button" class="rounded border border-slate-700 px-2 py-1" @click="settings.sL = 0; settings.sR = 0; settings.sT = 180; settings.sB = 180;">Tengah</button>
                                <button type="button" class="rounded border border-slate-700 px-2 py-1" @click="settings.sL = 0; settings.sR = 0; settings.sT = 0; settings.sB = 20;">Penuh</button>
                            </div>
                            <label class="flex items-center gap-2 font-semibold text-cyan-300">
                                <input
                                    type="checkbox"
                                    :checked="dragTarget === 'spectrum'"
                                    class="accent-amber-400"
                                    @change="(e) => { selectedSpLayerIdx = -1; dragTarget = (e.target as HTMLInputElement).checked ? 'spectrum' : 'none'; }"
                                />
                                <span>Atur area spektrum dengan mouse (kotak biru)</span>
                            </label>
                            <label class="flex items-center gap-2">
                                <input v-model="settings.spon" type="checkbox" class="accent-amber-400" />
                                <span>Tampilkan spektrum utama</span>
                            </label>
                        </div>

                        <!-- Multi-Layer Spectrum -->
                        <div class="space-y-2 rounded-xl border border-slate-800 bg-slate-950/60 p-3 text-xs">
                            <div class="flex items-center justify-between">
                                <h4 class="font-bold text-amber-300">Layer Spektrum Tambahan ({{ settings.spl.length }})</h4>
                                <button type="button" class="rounded-lg bg-amber-400 px-2.5 py-1 text-[11px] font-bold text-slate-950" @click="addSpectrumLayer">
                                    ＋ Tambah Layer
                                </button>
                            </div>
                            <div
                                v-for="(q, i) in settings.spl"
                                :key="q.id"
                                class="space-y-2 rounded-lg border p-2.5"
                                :class="dragTarget === 'spectrum' && selectedSpLayerIdx === i ? 'border-cyan-400 bg-cyan-500/10' : 'border-slate-800 bg-slate-900'"
                            >
                                <div class="flex items-center justify-between">
                                    <span class="font-bold text-cyan-300">S{{ i + 2 }}</span>
                                    <label class="flex items-center gap-1 text-[11px] text-slate-300">
                                        <input v-model="q.on" type="checkbox" class="accent-amber-400" />
                                        <span>Tampil</span>
                                    </label>
                                </div>
                                <div class="grid grid-cols-2 gap-1.5 text-[11px]">
                                    <select v-model="q.style" class="rounded border border-slate-700 bg-slate-950 px-2 py-1 text-slate-100">
                                        <option value="bars">Bar klasik</option>
                                        <option value="mirror">Bar mirror</option>
                                        <option value="circle">Melingkar</option>
                                        <option value="wave">Gelombang</option>
                                    </select>
                                    <select v-model="q.mode" class="rounded border border-slate-700 bg-slate-950 px-2 py-1 text-slate-100">
                                        <option value="gradient">Gradien</option>
                                        <option value="solid">Solid</option>
                                        <option value="random">Random</option>
                                        <option value="rainbow">Pelangi</option>
                                    </select>
                                    <input v-model="q.c1" type="color" class="h-7 w-full rounded bg-slate-950" />
                                    <input v-model="q.c2" type="color" class="h-7 w-full rounded bg-slate-950" />
                                </div>
                                <div class="grid grid-cols-4 gap-1 text-[10px]">
                                    <input v-model.number="q.sL" type="number" class="rounded border border-slate-700 bg-slate-950 px-1 py-0.5 text-slate-100" />
                                    <input v-model.number="q.sR" type="number" class="rounded border border-slate-700 bg-slate-950 px-1 py-0.5 text-slate-100" />
                                    <input v-model.number="q.sT" type="number" class="rounded border border-slate-700 bg-slate-950 px-1 py-0.5 text-slate-100" />
                                    <input v-model.number="q.sB" type="number" class="rounded border border-slate-700 bg-slate-950 px-1 py-0.5 text-slate-100" />
                                </div>
                                <div class="flex flex-wrap gap-1 text-[11px]">
                                    <button type="button" class="rounded border border-cyan-500/40 px-2 py-0.5 text-cyan-300" @click="selectedSpLayerIdx = i; dragTarget = 'spectrum';">🖱 Atur mouse</button>
                                    <button type="button" class="rounded border border-slate-700 px-2 py-0.5 text-slate-300" @click="settings.spl.splice(i + 1, 0, { ...q, id: `${Date.now()}_${Math.random()}` })">Duplikat</button>
                                    <button type="button" class="rounded border border-rose-500/40 px-2 py-0.5 text-rose-300" @click="settings.spl.splice(i, 1); selectedSpLayerIdx = -1;">✕</button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- TAB 2: LIRIK -->
                    <LyricsPanel
                        v-else-if="activeTab === 'lirik'"
                        :project-uuid="project.uuid"
                        :settings="settings"
                        :parsed-lyrics="parsedLyrics"
                        :current-time-sec="currentTimeSec"
                        :duration-sec="durationSec"
                        :drag-target="dragTarget"
                        :tap-active="tapActive"
                        :tap-index="tapIdx"
                        :tap-total="tapPlainLines.length"
                        :get-audio-buffer="getDecodedAudioBuffer"
                        @update:drag-target="(v) => (dragTarget = v)"
                        @seek="seekTo"
                        @toggle-tap="toggleTapSync"
                        @status="setStatus"
                        @lyrics-changed="engine?.clearLayoutCache()"
                    />

                    <!-- TAB 3: LATAR, JUDUL & PLAYER CARD -->
                    <div v-else-if="activeTab === 'latar'" class="space-y-4 text-xs text-slate-300">
                        <div class="space-y-2 rounded-xl border border-slate-800 bg-slate-950/60 p-3">
                            <label class="block font-semibold text-amber-300">
                                <span class="mb-1 block">Tambah latar (Gambar / Video boleh campur)</span>
                                <input type="file" accept="image/*,video/*" multiple class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1.5 text-slate-200" @change="handleBgUpload" />
                            </label>
                            <div class="flex flex-wrap gap-1.5">
                                <select v-model="settings.bgsq" class="rounded border border-slate-700 bg-slate-900 px-2 py-1 text-slate-100" @change="sortBgMedia">
                                    <option value="nama">Urut nama</option>
                                    <option value="acak">Acak</option>
                                    <option value="manual">Manual</option>
                                </select>
                                <button type="button" class="rounded border border-slate-700 px-2 py-1" @click="settings.bgsq = 'acak'; sortBgMedia();">Acak urutan</button>
                                <button type="button" class="rounded border border-slate-700 px-2 py-1" @click="randomizeBgTransitions">Acak transisi</button>
                                <button type="button" class="rounded border border-rose-500/40 px-2 py-1 text-rose-300" @click="bgMedia = []">Hapus semua</button>
                            </div>
                            <input ref="replaceInputRef" type="file" accept="image/*,video/*" class="hidden" @change="handleReplaceBg" />
                            <div
                                v-for="(b, idx) in bgMedia"
                                :key="b.id"
                                class="space-y-1.5 rounded-lg border p-2"
                                :class="idx === activeBackgroundIdx ? 'border-amber-400 bg-amber-400/10' : 'border-slate-800 bg-slate-900'"
                            >
                                <div class="flex items-center gap-2">
                                    <span class="font-bold text-amber-300">#{{ idx + 1 }}</span>
                                    <span class="min-w-0 flex-1 truncate">{{ b.n }} ({{ b.v ? 'Video' : 'Gambar' }})</span>
                                    <button type="button" :disabled="idx === 0" class="rounded border border-slate-700 px-1.5 py-0.5 disabled:opacity-40" @click="moveBg(idx, idx - 1)">▲</button>
                                    <button type="button" :disabled="idx === bgMedia.length - 1" class="rounded border border-slate-700 px-1.5 py-0.5 disabled:opacity-40" @click="moveBg(idx, idx + 1)">▼</button>
                                    <button type="button" class="rounded border border-slate-700 px-1.5 py-0.5" @click="replaceBgIdx = idx; replaceInputRef?.click();">Ganti</button>
                                    <button type="button" class="rounded border border-rose-500/40 px-1.5 py-0.5 text-rose-300" @click="removeBg(idx)">✕</button>
                                </div>
                                <select v-model="b.tx" class="w-full rounded border border-slate-700 bg-slate-950 px-2 py-1 text-[11px]">
                                    <option value="global">Transisi: Ikut pengaturan umum</option>
                                    <option v-for="[v, label] in TRANSITION_OPTIONS" :key="v" :value="v">Transisi: {{ label }}</option>
                                    <option value="acak">Transisi: Acak</option>
                                </select>
                            </div>
                        </div>

                        <div class="grid grid-cols-2 gap-2.5 rounded-xl border border-slate-800 bg-slate-950/60 p-3">
                            <label>
                                <span>Susunan latar</span>
                                <select v-model="settings.bgm" class="w-full rounded border border-slate-700 bg-slate-900 px-2 py-1 text-slate-100">
                                    <option value="fit">Bagi rata sepanjang audio</option>
                                    <option value="fix">Durasi tetap per file</option>
                                </select>
                            </label>
                            <label>
                                <span>Durasi tetap (dtk)</span>
                                <input v-model.number="settings.bgd" type="number" min="3" class="w-full rounded border border-slate-700 bg-slate-900 px-2 py-1 text-slate-100" />
                            </label>
                            <label>
                                <span>Efek transisi umum</span>
                                <select v-model="settings.bgx" class="w-full rounded border border-slate-700 bg-slate-900 px-2 py-1 text-slate-100">
                                    <option value="acak">Acak tiap ganti</option>
                                    <option v-for="[v, label] in TRANSITION_OPTIONS" :key="v" :value="v">{{ label }}</option>
                                </select>
                            </label>
                            <label>
                                <span>Ken Burns gambar diam</span>
                                <select v-model="settings.kbm" class="w-full rounded border border-slate-700 bg-slate-900 px-2 py-1 text-slate-100">
                                    <option value="acak">Acak</option>
                                    <option value="zi">Zoom masuk</option>
                                    <option value="zo">Zoom keluar</option>
                                    <option value="pl">Geser kiri</option>
                                    <option value="pr">Geser kanan</option>
                                    <option value="off">Mati</option>
                                </select>
                            </label>
                            <label><span>Transisi ({{ settings.bgt }}s)</span><input v-model.number="settings.bgt" type="range" min="0.3" max="4" step="0.1" class="w-full accent-amber-400" /></label>
                            <label><span>Gelapkan latar ({{ settings.bgo }}%)</span><input v-model.number="settings.bgo" type="range" min="0" max="90" class="w-full accent-amber-400" /></label>
                        </div>

                        <div class="grid grid-cols-2 gap-2.5 rounded-xl border border-slate-800 bg-slate-950/60 p-3">
                            <div class="col-span-2 flex items-center justify-between gap-2">
                                <span class="font-semibold text-amber-300">Judul &amp; Subjudul Overlay</span>
                                <button
                                    type="button"
                                    class="rounded border border-rose-500/40 px-2 py-0.5 text-[11px] text-rose-300 hover:bg-rose-500/10"
                                    @click="() => { settings.tt1 = ''; settings.tt2 = ''; settings.tm = 'off'; }"
                                >
                                    ✕ Hapus Judul
                                </button>
                            </div>
                            <label class="col-span-2">Judul Lagu / Cerita<input v-model="settings.tt1" dir="auto" placeholder="Kosongkan jika tidak ingin tampil" class="w-full rounded border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-slate-100" /></label>
                            <label class="col-span-2">Artis / Subjudul<input v-model="settings.tt2" dir="auto" placeholder="Kosongkan jika tidak perlu subjudul" class="w-full rounded border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-slate-100" /></label>
                            <label class="col-span-2">
                                Waktu Tampil Judul
                                <select v-model="settings.tm" class="w-full rounded border border-slate-700 bg-slate-900 px-2 py-1.5 text-slate-100">
                                    <option value="all">Tampil terus sepanjang video</option>
                                    <option value="intro">Hanya 10 detik awal (intro lalu hilang)</option>
                                    <option value="off">Sembunyikan judul (mati)</option>
                                </select>
                            </label>
                            <label>
                                Posisi Judul
                                <select v-model="settings.tp" class="w-full rounded border border-slate-700 bg-slate-900 px-2 py-1 text-slate-100">
                                    <option value="tc">Atas tengah</option>
                                    <option value="tl">Kiri atas</option>
                                    <option value="tr">Kanan atas</option>
                                    <option value="c">Tengah</option>
                                    <option value="bc">Bawah tengah</option>
                                    <option value="bl">Kiri bawah</option>
                                    <option value="custom">Bebas (drag mouse)</option>
                                </select>
                            </label>
                            <label>Ukuran Judul ({{ settings.ts }})<input v-model.number="settings.ts" type="range" min="20" max="120" class="w-full accent-amber-400" /></label>
                            <label class="col-span-2">Logo Channel (PNG)<input type="file" accept="image/*" class="w-full rounded border border-slate-700 bg-slate-900 px-2 py-1 text-slate-200" @change="handleLogoUpload" /></label>
                            <label>
                                Animasi Logo
                                <select v-model="settings.lga" class="w-full rounded border border-slate-700 bg-slate-900 px-2 py-1 text-slate-100">
                                    <option v-for="[v, label] in LOGO_ANIMATIONS" :key="v" :value="v">{{ label }}</option>
                                </select>
                            </label>
                            <label>Ukuran Logo ({{ settings.lgs }}%)<input v-model.number="settings.lgs" type="range" min="5" max="40" class="w-full accent-amber-400" /></label>
                            <label class="col-span-2 flex items-center gap-2 text-emerald-300">
                                <input type="checkbox" :checked="dragTarget === 'title_logo'" class="accent-amber-400" @change="(e) => dragTarget = (e.target as HTMLInputElement).checked ? 'title_logo' : 'none'" />
                                <span>Geser judul &amp; logo dengan mouse (kotak hijau)</span>
                            </label>
                        </div>

                        <div class="grid grid-cols-2 gap-2.5 rounded-xl border border-slate-800 bg-slate-950/60 p-3">
                            <h4 class="col-span-2 font-bold text-amber-300">Bar Progres &amp; Kartu Pemutar</h4>
                            <label>
                                Model Bar
                                <select v-model="settings.pb" class="w-full rounded border border-slate-700 bg-slate-900 px-2 py-1 text-slate-100">
                                    <option value="off">Mati</option>
                                    <option value="card">Kartu pemutar (bebas)</option>
                                    <option value="b">Garis tepi bawah</option>
                                    <option value="t">Garis tepi atas</option>
                                </select>
                            </label>
                            <label>
                                Tema Kartu
                                <select v-model="settings.pbm" class="w-full rounded border border-slate-700 bg-slate-900 px-2 py-1 text-slate-100">
                                    <option value="dark">Gelap</option>
                                    <option value="light">Terang</option>
                                </select>
                            </label>
                            <label class="flex items-center gap-2"><input v-model="settings.pbt" type="checkbox" class="accent-amber-400" /><span>Tampilkan waktu</span></label>
                            <label class="flex items-center gap-2"><input v-model="settings.pbi" type="checkbox" class="accent-amber-400" /><span>Ikon &amp; tombol</span></label>
                            <label class="col-span-2 flex items-center gap-2 text-sky-300">
                                <input type="checkbox" :checked="dragTarget === 'player_card'" class="accent-amber-400" @change="(e) => { if ((e.target as HTMLInputElement).checked && settings.pb !== 'card') settings.pb = 'card'; dragTarget = (e.target as HTMLInputElement).checked ? 'player_card' : 'none'; }" />
                                <span>Atur kartu pemutar dengan mouse (kotak biru muda)</span>
                            </label>
                        </div>
                    </div>

                    <!-- TAB 4: LAYER GAMBAR -->
                    <LayersPanel
                        v-else-if="activeTab === 'layer'"
                        v-model:layers="imgLayers"
                        v-model:selected-idx="selectedImgLayerIdx"
                        v-model:drag-target="dragTarget"
                        :current-time-sec="currentTimeSec"
                        :duration-sec="durationSec"
                        :canvas-width="canvasDimensions.w"
                        :canvas-height="canvasDimensions.h"
                        @seek="seekTo"
                        @status="setStatus"
                    />

                    <!-- TAB 5: EFEK (25) -->
                    <EffectsPanel v-else-if="activeTab === 'efek'" :settings="settings" />

                    <!-- TAB 6: OUTPUT MP4 -->
                    <div v-else class="space-y-4 text-xs text-slate-300">
                        <div class="grid grid-cols-2 gap-2.5 rounded-xl border border-slate-800 bg-slate-950/60 p-3">
                            <label>
                                Resolusi Video
                                <select v-model="settings.rs" class="w-full rounded border border-slate-700 bg-slate-900 px-2 py-1.5 text-slate-100">
                                    <option value="1280x720">720p (1280×720)</option>
                                    <option value="1920x1080">1080p (1920×1080)</option>
                                    <option value="2560x1440">1440p (2560×1440)</option>
                                    <option value="3840x2160">4K (3840×2160)</option>
                                    <option value="1080x1920">Vertikal 1080×1920</option>
                                </select>
                            </label>
                            <label>
                                FPS Offline
                                <select v-model.number="settings.ofps" class="w-full rounded border border-slate-700 bg-slate-900 px-2 py-1.5 text-slate-100">
                                    <option :value="30">30 fps</option>
                                    <option :value="60">60 fps</option>
                                </select>
                            </label>
                            <label>
                                Kualitas Efek
                                <select v-model="settings.ql" class="w-full rounded border border-slate-700 bg-slate-900 px-2 py-1.5 text-slate-100">
                                    <option value="auto">Auto</option>
                                    <option value="full">Penuh</option>
                                    <option value="lite">Ringan</option>
                                </select>
                            </label>
                            <label>
                                Bitrate (Mbps)
                                <select v-model.number="settings.rb" class="w-full rounded border border-slate-700 bg-slate-900 px-2 py-1.5 text-slate-100">
                                    <option :value="6">6</option>
                                    <option :value="10">10</option>
                                    <option :value="16">16</option>
                                    <option :value="28">28</option>
                                    <option :value="40">40</option>
                                </select>
                            </label>
                        </div>

                        <div class="space-y-2 rounded-xl border border-amber-400/30 bg-slate-950/60 p-3">
                            <h4 class="font-bold text-amber-300">Render Offline H.264/AAC (.MP4)</h4>
                            <div v-if="offlineBusy" class="space-y-1.5">
                                <div class="h-2 w-full overflow-hidden rounded-full bg-slate-800">
                                    <div class="h-full bg-amber-400 transition-all" :style="{ width: `${offlinePercent}%` }" />
                                </div>
                                <p class="text-[11px] text-amber-200">{{ offlinePercent }}% · perkiraan sisa ~{{ offlineEtaMin }} menit</p>
                            </div>
                            <div class="flex gap-2">
                                <button
                                    type="button"
                                    :disabled="offlineBusy || recActive"
                                    class="flex-1 rounded-xl bg-amber-400 px-3 py-2.5 font-bold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                                    @click="handleOfflineRender"
                                >
                                    {{ offlineBusy ? `Merender ${offlinePercent}%…` : 'Render MP4 Offline' }}
                                </button>
                                <button
                                    type="button"
                                    :disabled="!offlineBusy"
                                    class="rounded-xl border border-rose-500/40 px-3 py-2.5 text-rose-300 disabled:opacity-40"
                                    @click="offlineAbort?.abort()"
                                >
                                    Batal
                                </button>
                            </div>
                        </div>

                        <div class="space-y-2 rounded-xl border border-slate-800 bg-slate-950/60 p-3">
                            <h4 class="font-bold text-slate-200">Rekam Real-time &amp; Zona Aman 9:16</h4>
                            <label class="flex items-center gap-2">
                                <input v-model="settings.sz9" type="checkbox" class="accent-amber-400" />
                                <span>Tampilkan panduan zona aman Shorts / Reels / TikTok</span>
                            </label>
                            <div class="flex flex-wrap gap-2">
                                <button type="button" class="rounded-lg border border-slate-700 px-3 py-1.5 text-slate-200 hover:border-amber-400" @click="fitLyricsToSafeZone">
                                    Paskan area lirik ke zona aman
                                </button>
                                <button
                                    type="button"
                                    :disabled="offlineBusy"
                                    class="rounded-lg px-3 py-1.5 font-bold"
                                    :class="recActive ? 'bg-rose-500 text-white' : 'border border-slate-700 text-slate-200'"
                                    @click="toggleRealtimeRecord"
                                >
                                    {{ recActive ? 'Stop & Unduh Rekaman' : 'Rekam Real-time' }}
                                </button>
                            </div>
                        </div>

                        <!-- Jalur 2: Perpanjang 1 lagu MP4 ke 1-10 Jam dengan Stream-Copy -->
                        <div class="space-y-2.5 rounded-xl border border-emerald-500/30 bg-emerald-950/15 p-3">
                            <div class="flex items-center justify-between gap-2">
                                <h4 class="font-bold text-emerald-300">🔁 Perpanjang ke Loop 1–10 Jam (Stream-Copy)</h4>
                                <Link href="/music?tab=loop" class="text-[11px] text-amber-300 hover:underline">
                                    Studio Loop →
                                </Link>
                            </div>
                            <p class="text-[11px] text-slate-400">
                                Render <strong>1 lagu penuh</strong> saja di atas (beserta efek partikel, logo &amp; spektrum), lalu gandakan menjadi video relaksasi 1–10 jam tanpa render ulang canvas.
                            </p>

                            <div class="flex flex-wrap gap-1.5">
                                <button
                                    v-for="m in [60, 180, 300, 600]"
                                    :key="m"
                                    type="button"
                                    class="rounded-lg border px-2 py-1 text-[11px] font-bold"
                                    :class="extendLoopMinutes === m ? 'border-emerald-400 bg-emerald-400 text-slate-950' : 'border-slate-700 bg-slate-900 text-slate-300'"
                                    @click="extendLoopMinutes = m"
                                >
                                    {{ m / 60 }} Jam
                                </button>
                            </div>

                            <label class="flex items-center gap-2 text-[11px] text-slate-300">
                                <input v-model="extendLoopAutoDrive" type="checkbox" class="accent-emerald-400" />
                                <span>Auto-simpan hasil ke Google Drive &amp; bersihkan VPS</span>
                            </label>

                            <div class="flex flex-wrap gap-2">
                                <button
                                    type="button"
                                    :disabled="!lastRenderedVideo || extendLoopBusy"
                                    class="flex-1 rounded-lg bg-emerald-500 px-3 py-2 text-[11px] font-bold text-slate-950 hover:bg-emerald-400 disabled:opacity-40"
                                    @click="lastRenderedVideo && submitExtendVideoLoop(lastRenderedVideo)"
                                >
                                    {{ extendLoopBusy ? 'Mengunggah ke Worker...' : `🚀 Loop Hasil Render Terakhir (${extendLoopMinutes / 60} Jam)` }}
                                </button>
                                <label class="cursor-pointer rounded-lg border border-slate-700 bg-slate-900 px-3 py-2 text-[11px] font-semibold text-slate-200 hover:border-emerald-400">
                                    ⬆️ Pilih File MP4
                                    <input type="file" class="hidden" accept="video/mp4,video/webm" @change="onPickExtendMp4File" />
                                </label>
                            </div>

                            <p v-if="extendLoopError" class="text-[11px] text-rose-300">{{ extendLoopError }}</p>

                            <div v-if="extendLoopJob" class="space-y-1.5 rounded-lg border border-slate-800 bg-slate-900/80 p-2.5 text-[11px]">
                                <div class="flex items-center justify-between">
                                    <span class="font-bold text-slate-100">{{ extendLoopJob.title }}</span>
                                    <span class="uppercase text-emerald-300">{{ extendLoopJob.status }} ({{ extendLoopJob.progress }}%)</span>
                                </div>
                                <p class="text-slate-400">{{ extendLoopJob.stage_message }}</p>
                                <div v-if="extendLoopJob.status === 'completed'" class="flex flex-wrap gap-2 pt-1">
                                    <button
                                        v-if="extendLoopJob.download_url"
                                        type="button"
                                        class="rounded bg-amber-400 px-2.5 py-1 font-bold text-slate-950"
                                        @click="downloadFileFromUrl(extendLoopJob.download_url, safeFilename(extendLoopJob.title, 'mp4'))"
                                    >
                                        ⬇️ Unduh MP4
                                    </button>
                                    <a
                                        v-if="extendLoopJob.drive_web_url"
                                        :href="extendLoopJob.drive_web_url"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="rounded bg-emerald-500 px-2.5 py-1 font-bold text-slate-950"
                                    >
                                        ☁️ Buka di Google Drive
                                    </a>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </aside>
        </div>

        <audio
            ref="audioElRef"
            :src="audioSrcUrl ?? undefined"
            crossorigin="anonymous"
            :loop="loopAudio"
            class="hidden"
            @loadedmetadata="(e) => { durationSec = (e.target as HTMLAudioElement).duration || 0; }"
            @play="isPlaying = true"
            @pause="isPlaying = false"
            @ended="() => { isPlaying = false; if (recActive) toggleRealtimeRecord(); }"
        />
    </AppLayout>
</template>
