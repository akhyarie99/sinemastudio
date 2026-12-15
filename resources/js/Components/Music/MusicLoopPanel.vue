<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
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
    duration_ms: number | null;
    url: string;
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
const visualLoopMode = ref<'boomerang' | 'forward'>('boomerang');
const ambience = ref<'none' | 'rain' | 'ocean' | 'fireplace' | 'night'>('rain');
const ambienceVolume = ref<number>(18);
const antiClaim = ref<boolean>(false);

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
const hasModifiers = computed(() =>
    builtInOverlays.value.length > 0
    || Boolean(customOverlayUuid.value)
    || Boolean(logoAssetUuid.value)
    || visualizerStyle.value !== 'none'
    || visualLoopMode.value === 'boomerang'
    || selectedVisual.value?.kind === 'image',
);

const estimatedSizeMb = computed(() => {
    const hours = targetMinutes.value / 60;
    const perHour = renderProfile.value === 'sharp_1080p' ? 320 : 185;
    return Math.round(hours * perHour);
});

let pollTimer: number | null = null;

async function fetchLoopData(): Promise<void> {
    try {
        const res = await api.listMusicLoops();
        jobs.value = res.jobs as unknown as LoopJobItem[];
        visuals.value = res.library.visuals;
        audios.value = res.library.audios;
        albumPresets.value = res.library.album_presets;
        overlays.value = res.library.overlays;

        const params = typeof window !== 'undefined' ? new URLSearchParams(window.location.search) : null;
        const paramAudio = params?.get('audio_asset_uuid') || '';
        const paramVisual = params?.get('visual_asset_uuid') || '';
        const paramTitle = params?.get('title') || '';

        if (paramAudio && audios.value.some((a) => a.asset_uuid === paramAudio)) {
            selectedAudioUuids.value = [paramAudio];
        } else if (selectedAudioUuids.value.length === 0 && audios.value.length > 0) {
            selectedAudioUuids.value = [audios.value[0].asset_uuid];
        }

        if (paramVisual && visuals.value.some((v) => v.uuid === paramVisual)) {
            selectedVisualUuid.value = paramVisual;
        } else if (!selectedVisualUuid.value && visuals.value.length > 0) {
            selectedVisualUuid.value = visuals.value[0].uuid;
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

function startPollingIfNeeded(): void {
    if (pollTimer !== null) return;
    pollTimer = window.setInterval(async () => {
        const active = jobs.value.some((j) => ['queued', 'processing'].includes(j.status));
        if (!active) return;
        await fetchLoopData();
    }, 3500);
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
            <div class="space-y-2 rounded-xl border border-slate-800 bg-slate-950/60 p-3.5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="font-bold text-sky-300">1. Sumber Visual (Video Image-to-Video / Gambar)</span>
                    <label class="cursor-pointer rounded-lg border border-sky-500/40 bg-sky-500/10 px-2.5 py-1 text-[11px] font-semibold text-sky-300 hover:bg-sky-500/20">
                        {{ uploadingRole === 'visual' ? 'Mengunggah...' : '⬆️ Upload Video/Gambar' }}
                        <input type="file" class="hidden" accept="video/mp4,video/webm,video/quicktime,image/jpeg,image/png,image/webp" @change="handleFileUpload('visual', $event)" />
                    </label>
                </div>

                <select v-model="selectedVisualUuid" class="w-full rounded-xl border border-slate-700 bg-slate-900 px-3 py-2 text-slate-100">
                    <option value="">-- Pilih dari Library Studio / Upload --</option>
                    <option v-for="v in visuals" :key="v.uuid" :value="v.uuid">
                        {{ v.kind === 'video' ? '🎬 [Video I2V]' : '🖼️ [Gambar]' }} {{ v.name }}
                    </option>
                </select>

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
                    <div class="flex-1 space-y-1 text-[11px]">
                        <p class="font-semibold text-slate-200">{{ selectedVisual.name }}</p>
                        <div class="flex flex-wrap gap-2">
                            <select v-model="visualLoopMode" class="rounded border border-slate-700 bg-slate-950 px-2 py-1 text-slate-200">
                                <option value="boomerang">🔄 Boomerang Mulus (Maju-Mundur)</option>
                                <option value="forward">⏩ Loop Lurus</option>
                            </select>
                            <select v-model="aspectRatio" class="rounded border border-slate-700 bg-slate-950 px-2 py-1 text-slate-200">
                                <option value="16:9">16:9 YouTube</option>
                                <option value="9:16">9:16 Reels/Shorts</option>
                                <option value="1:1">1:1 Square</option>
                            </select>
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

                <div class="max-h-36 space-y-1 overflow-y-auto rounded-lg border border-slate-800 bg-slate-900/70 p-2">
                    <p v-if="audios.length === 0" class="text-[11px] text-slate-500">Belum ada lagu selesai. Buat lagu di tab Studio / Album atau upload MP3.</p>
                    <label
                        v-for="a in audios"
                        :key="a.asset_uuid"
                        class="flex cursor-pointer items-center justify-between gap-2 rounded px-2 py-1 hover:bg-slate-800/70"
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
                    <div v-if="customOverlayUuid" class="grid grid-cols-3 gap-2 text-[11px]">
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
                        <div v-if="logoAssetUuid" class="grid grid-cols-2 gap-1 text-[10px]">
                            <select v-model="logoPosition" class="rounded border border-slate-700 bg-slate-900 px-1.5 py-1 text-slate-200">
                                <option value="tr">Kanan Atas</option>
                                <option value="tl">Kiri Atas</option>
                                <option value="br">Kanan Bawah</option>
                                <option value="bl">Kiri Bawah</option>
                                <option value="tc">Tengah Atas</option>
                            </select>
                            <input v-model.number="logoScalePct" type="number" min="5" max="35" class="rounded border border-slate-700 bg-slate-900 px-1.5 py-1 text-slate-200" title="Ukuran (%)" />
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
                        <div v-if="visualizerStyle !== 'none'" class="flex items-center gap-2 text-[10px]">
                            <input v-model="visualizerColor" type="color" class="h-6 w-9 cursor-pointer rounded border border-slate-700 bg-slate-900" />
                            <select v-model="visualizerPosition" class="flex-1 rounded border border-slate-700 bg-slate-900 px-1.5 py-1 text-slate-200">
                                <option value="bc">Bawah Tengah</option>
                                <option value="c">Tengah Layar</option>
                                <option value="tc">Atas Tengah</option>
                            </select>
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

        <!-- RIGHT JOB QUEUE & RESULTS -->
        <section class="space-y-4 lg:col-span-6">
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

                <div v-if="job.status === 'completed'" class="flex flex-wrap items-center gap-2">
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
                        ☁️ Buka di Google Drive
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
            </div>
        </section>
    </div>
</template>
