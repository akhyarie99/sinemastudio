<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import { api, extractApiError } from '@/lib/api';
import { downloadFileFromUrl, safeFilename } from '@/lib/download';
import { sendPacketToFlowExtension } from '@/lib/flowExtension';
import { useAuthStore } from '@/stores/auth';

interface TrackShot {
    position: number;
    visual_prompt: string;
    camera_motion: string;
    lyric_cue?: string;
    duration_seconds?: number;
    image_asset_id?: number | null;
    image_url?: string | null;
    video_asset_id?: number | null;
    video_url?: string | null;
}

interface TrackMusicFile {
    id: number;
    uuid: string;
    variant: number;
    duration_seconds: number | null;
    url: string | null;
}

interface TrackItem {
    id: number;
    uuid: string;
    position: number;
    title: string;
    lyrics: string | null;
    mugen_prompt: string | null;
    styles: string | null;
    is_instrumental: boolean;
    status: string;
    selected_music_file_id: number | null;
    selected_audio_url: string | null;
    selected_audio_asset_uuid?: string | null;
    first_visual_asset_uuid?: string | null;
    rendered_mv_url: string | null;
    video_clips: TrackShot[];
    seo_package?: SeoPackage | null;
    thumbnail_url?: string | null;
    generations: Array<{
        uuid: string;
        status: string;
        progress: number;
        error_message: string | null;
        files: TrackMusicFile[];
    }>;
}

interface SeoPackage {
    titles: string[];
    description: string;
    tags: string[];
    hashtags: string[];
    thumbnail_prompt: string;
}

interface ChapterItem {
    position: number;
    title: string;
    timestamp: string;
    duration_seconds: number;
}

interface AlbumData {
    uuid: string;
    title: string;
    theme_idea: string;
    genre: string;
    language_code: string;
    aspect_ratio: string;
    track_count: number;
    shots_per_track?: number;
    character_lock_summary: string | null;
    status: string;
    error_message: string | null;
    compiled_url: string | null;
    compiled_chapters: ChapterItem[];
    seo_package?: SeoPackage | null;
    thumbnail_url?: string | null;
    tracks: TrackItem[];
}

const props = defineProps<{
    album: AlbumData;
    music_config: { enabled: boolean; paused: boolean; has_api_key: boolean; credit_cost: number };
    presets: Array<{ id: number; name: string; styles: string; is_instrumental_default: boolean }>;
    youtube_channels?: Array<{
        uuid: string;
        channel_title: string;
        channel_handle: string | null;
        category_tag: string;
        default_privacy: string;
        thumbnail_url: string | null;
    }>;
}>();

const authStore = useAuthStore();
const album = ref<AlbumData>(props.album);
const ytChannels = ref(props.youtube_channels ?? []);
const selectedYtChannels = ref<string[]>(props.youtube_channels?.[0]?.uuid ? [props.youtube_channels[0].uuid] : []);
const ytIntervalHours = ref(24);
const ytJitterMinutes = ref(30);
const ytPerChannelChunk = ref(1);
const ytCreatePlaylist = ref(true);
const ytIncludeFull = ref(true);
const ytIncludeTracks = ref(true);
const ytPrivacy = ref<'private' | 'unlisted' | 'public'>('private');
const ytStartAt = ref('');
const ytSingleChannelUuid = ref<string>(props.youtube_channels?.[0]?.uuid ?? '');
const noticeMsg = ref<string | null>(null);
const errorMsg = ref<string | null>(null);
const busyAction = ref<string | null>(null);
const copiedChapters = ref(false);
const copiedKey = ref<string | null>(null);
const selectedShotsPerTrack = ref<number>(props.album.shots_per_track ?? 4);

const hasActiveTasks = computed(() =>
    album.value.tracks.some((t) =>
        ['music_queued', 'music_generating'].includes(t.status) ||
        t.generations.some((g) => ['queued', 'submitting', 'pending', 'processing', 'downloading'].includes(g.status)),
    ),
);

const readyAudioCount = computed(() => album.value.tracks.filter((t) => Boolean(t.selected_audio_url)).length);
const activeAudioCount = computed(() =>
    album.value.tracks.filter((t) =>
        ['music_queued', 'music_generating'].includes(t.status) ||
        t.generations.some((g) => ['queued', 'submitting', 'pending', 'processing', 'downloading'].includes(g.status)),
    ).length,
);
const incompleteAudioCount = computed(() =>
    album.value.tracks.filter(
        (t) =>
            !t.selected_audio_url &&
            !['music_queued', 'music_generating'].includes(t.status) &&
            !t.generations.some((g) => ['queued', 'submitting', 'pending', 'processing', 'downloading'].includes(g.status)),
    ).length,
);
const failedAudioCount = computed(() =>
    album.value.tracks.filter(
        (t) =>
            !t.selected_audio_url &&
            !['music_queued', 'music_generating'].includes(t.status) &&
            t.generations.some((g) => g.status === 'failed'),
    ).length,
);

const youtubeChaptersText = computed(() =>
    (album.value.compiled_chapters ?? []).map((c) => `${c.timestamp} ${c.title}`).join('\n'),
);

let pollTimer: number | null = null;

async function refreshAlbum(): Promise<void> {
    try {
        const res = await api.getMusicAlbumStatus(album.value.uuid);
        album.value = res.album as unknown as AlbumData;
    } catch {
        // silent poll
    }
}

function ensurePolling(): void {
    if (pollTimer !== null) return;
    pollTimer = window.setInterval(async () => {
        if (!hasActiveTasks.value) {
            if (pollTimer !== null) {
                clearInterval(pollTimer);
                pollTimer = null;
            }
            return;
        }
        await refreshAlbum();
    }, 5000);
}

async function handleRegeneratePlan(): Promise<void> {
    busyAction.value = 'plan';
    errorMsg.value = null;
    noticeMsg.value = null;
    try {
        const res = await api.generateAlbumPlan(album.value.uuid, selectedShotsPerTrack.value);
        album.value = res.album as unknown as AlbumData;
        noticeMsg.value = res.message;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        busyAction.value = null;
    }
}

function trackLoopUrl(track: TrackItem): string {
    const params = new URLSearchParams({ tab: 'loop', title: `${track.title} — Loop Relaksasi` });
    if (track.selected_audio_asset_uuid) {
        params.set('audio_asset_uuid', track.selected_audio_asset_uuid);
    }
    if (track.first_visual_asset_uuid) {
        params.set('visual_asset_uuid', track.first_visual_asset_uuid);
    }
    return `/music?${params.toString()}`;
}

async function handleGenerateAllMusic(): Promise<void> {
    busyAction.value = 'all_music';
    errorMsg.value = null;
    noticeMsg.value = null;
    try {
        const res = await api.generateAllAlbumMusic(album.value.uuid);
        album.value = res.album as unknown as AlbumData;
        if (authStore.user && typeof res.credit_balance === 'number') {
            authStore.user.credit_balance = res.credit_balance;
        }
        noticeMsg.value = res.message;
        ensurePolling();
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        busyAction.value = null;
    }
}

async function handleGenerateTrackMusic(track: TrackItem): Promise<void> {
    busyAction.value = `music_${track.uuid}`;
    errorMsg.value = null;
    noticeMsg.value = null;
    try {
        const res = await api.generateTrackMusic(track.uuid);
        album.value = res.album as unknown as AlbumData;
        if (authStore.user && typeof res.credit_balance === 'number') {
            authStore.user.credit_balance = res.credit_balance;
        }
        noticeMsg.value = res.message;
        ensurePolling();
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        busyAction.value = null;
    }
}

async function handleSaveTrack(track: TrackItem): Promise<void> {
    busyAction.value = `save_${track.uuid}`;
    errorMsg.value = null;
    try {
        const res = await api.updateAlbumTrack(track.uuid, {
            title: track.title,
            styles: track.styles,
            mugen_prompt: track.mugen_prompt,
            lyrics: track.lyrics,
            is_instrumental: track.is_instrumental,
        });
        album.value = res.album as unknown as AlbumData;
        noticeMsg.value = res.message;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        busyAction.value = null;
    }
}

async function handleSelectVariant(track: TrackItem, fileId: number): Promise<void> {
    errorMsg.value = null;
    try {
        const res = await api.updateAlbumTrack(track.uuid, { selected_music_file_id: fileId });
        album.value = res.album as unknown as AlbumData;
        noticeMsg.value = `Varian audio untuk Track #${track.position} dipilih.`;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    }
}

async function handleRetryMusicDownload(generationUuid: string): Promise<void> {
    busyAction.value = `retry_${generationUuid}`;
    errorMsg.value = null;
    noticeMsg.value = null;
    try {
        const res = await api.retryMusicDownload(generationUuid);
        noticeMsg.value = res.message;
        await refreshAlbum();
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
        await refreshAlbum();
    } finally {
        busyAction.value = null;
    }
}

async function handleGenerateCloudflareImages(track: TrackItem): Promise<void> {
    busyAction.value = `cf_${track.uuid}`;
    errorMsg.value = null;
    noticeMsg.value = null;
    try {
        const res = await api.generateTrackClipImages(track.uuid);
        album.value = res.album as unknown as AlbumData;
        noticeMsg.value = res.message;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        busyAction.value = null;
    }
}

async function handleUploadTrackAudio(track: TrackItem, ev: Event): Promise<void> {
    const file = (ev.target as HTMLInputElement).files?.[0];
    if (!file) return;
    busyAction.value = `up_audio_${track.uuid}`;
    errorMsg.value = null;
    try {
        const res = await api.uploadTrackAudio(track.uuid, file);
        album.value = res.album as unknown as AlbumData;
        noticeMsg.value = res.message;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        busyAction.value = null;
    }
}

async function handleUploadShotMedia(track: TrackItem, shotIdx: number, ev: Event): Promise<void> {
    const file = (ev.target as HTMLInputElement).files?.[0];
    if (!file) return;
    busyAction.value = `up_shot_${track.uuid}_${shotIdx}`;
    errorMsg.value = null;
    try {
        const res = await api.uploadTrackShotMedia(track.uuid, shotIdx, file);
        album.value = res.album as unknown as AlbumData;
        noticeMsg.value = res.message;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        busyAction.value = null;
    }
}

async function handleSendToFlow(
    openExtensionModal: () => void,
    track?: TrackItem,
): Promise<void> {
    errorMsg.value = null;
    try {
        const packet = await api.getAlbumFlowPacket(album.value.uuid, track?.uuid);
        const result = await sendPacketToFlowExtension(packet);
        if (!result.installed) {
            noticeMsg.value = `Paket JSON ${track ? `Track #${track.position}` : 'Album'} diunduh! Pasang Sinema Flow Companion atau muat JSON-nya.`;
            openExtensionModal();
            return;
        }
        noticeMsg.value = track
            ? `Track #${track.position} (${track.title}) dikirim ke Sinema Flow Companion!`
            : `Seluruh shot Album (${album.value.tracks.length} track) dikirim ke Sinema Flow Companion!`;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    }
}

async function handleRenderTrackMv(track: TrackItem): Promise<void> {
    busyAction.value = `mv_${track.uuid}`;
    errorMsg.value = null;
    noticeMsg.value = null;
    try {
        const res = await api.renderTrackMv(track.uuid);
        album.value = res.album as unknown as AlbumData;
        noticeMsg.value = res.message;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        busyAction.value = null;
    }
}

async function handleCompileAlbum(): Promise<void> {
    busyAction.value = 'compile';
    errorMsg.value = null;
    noticeMsg.value = null;
    try {
        const res = await api.compileMusicAlbum(album.value.uuid);
        album.value = res.album as unknown as AlbumData;
        noticeMsg.value = res.message;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        busyAction.value = null;
    }
}

async function copyChapters(): Promise<void> {
    if (!youtubeChaptersText.value) return;
    await navigator.clipboard.writeText(youtubeChaptersText.value);
    copiedChapters.value = true;
    setTimeout(() => (copiedChapters.value = false), 2000);
}

async function copySeoText(key: string, text: string): Promise<void> {
    if (!text) return;
    await navigator.clipboard.writeText(text);
    copiedKey.value = key;
    setTimeout(() => {
        if (copiedKey.value === key) copiedKey.value = null;
    }, 2000);
}

function buildAlbumYoutubeDescription(seo: SeoPackage): string {
    const parts = [seo.description.trim()];
    if (youtubeChaptersText.value) {
        parts.push(`⏱️ TRACKLIST / CHAPTERS:\n${youtubeChaptersText.value}`);
    }
    if (seo.hashtags?.length) {
        parts.push(seo.hashtags.join(' '));
    }
    return parts.filter(Boolean).join('\n\n');
}

function buildTrackYoutubeDescription(seo: SeoPackage): string {
    const parts = [seo.description.trim()];
    if (seo.hashtags?.length) {
        parts.push(seo.hashtags.join(' '));
    }
    return parts.filter(Boolean).join('\n\n');
}

async function handleGenerateAlbumSeo(): Promise<void> {
    busyAction.value = 'album_seo';
    errorMsg.value = null;
    noticeMsg.value = null;
    try {
        const res = await api.generateAlbumSeo(album.value.uuid);
        album.value = res.album as unknown as AlbumData;
        noticeMsg.value = res.message;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        busyAction.value = null;
    }
}

async function handleGenerateAlbumThumbnail(): Promise<void> {
    busyAction.value = 'album_thumb';
    errorMsg.value = null;
    noticeMsg.value = null;
    try {
        const res = await api.generateAlbumThumbnail(album.value.uuid);
        album.value = res.album as unknown as AlbumData;
        noticeMsg.value = res.message;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        busyAction.value = null;
    }
}

async function handleGenerateTrackSeo(track: TrackItem): Promise<void> {
    busyAction.value = `tseo_${track.uuid}`;
    errorMsg.value = null;
    noticeMsg.value = null;
    try {
        const res = await api.generateTrackSeo(track.uuid);
        album.value = res.album as unknown as AlbumData;
        noticeMsg.value = res.message;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        busyAction.value = null;
    }
}

async function handleGenerateTrackThumbnail(track: TrackItem): Promise<void> {
    busyAction.value = `tthumb_${track.uuid}`;
    errorMsg.value = null;
    noticeMsg.value = null;
    try {
        const res = await api.generateTrackThumbnail(track.uuid);
        album.value = res.album as unknown as AlbumData;
        noticeMsg.value = res.message;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        busyAction.value = null;
    }
}

function toggleYtChannel(uuid: string): void {
    const idx = selectedYtChannels.value.indexOf(uuid);
    if (idx >= 0) {
        selectedYtChannels.value.splice(idx, 1);
    } else {
        selectedYtChannels.value.push(uuid);
    }
}

async function handleScheduleAlbumYoutube(): Promise<void> {
    if (selectedYtChannels.value.length === 0) {
        errorMsg.value = 'Pilih minimal 1 channel YouTube tujuan.';
        return;
    }
    busyAction.value = 'yt_album';
    errorMsg.value = null;
    noticeMsg.value = null;
    try {
        const res = await api.youtubeQueueAlbum(album.value.uuid, {
            channel_uuids: selectedYtChannels.value,
            include_full_album: ytIncludeFull.value,
            include_tracks: ytIncludeTracks.value,
            start_at: ytStartAt.value || undefined,
            interval_hours: ytIntervalHours.value,
            jitter_minutes: ytJitterMinutes.value,
            per_channel_chunk: ytPerChannelChunk.value,
            privacy_status: ytPrivacy.value,
            create_playlist: ytCreatePlaylist.value,
            dispatch_now: !ytStartAt.value,
        });
        noticeMsg.value = res.message;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        busyAction.value = null;
    }
}

async function handleUploadTrackYoutube(track: TrackItem): Promise<void> {
    const chUuid = ytSingleChannelUuid.value || ytChannels.value[0]?.uuid || '';
    if (!chUuid) {
        errorMsg.value = 'Hubungkan channel YouTube terlebih dahulu di menu 📺 YouTube.';
        return;
    }
    busyAction.value = `yt_track_${track.uuid}`;
    errorMsg.value = null;
    noticeMsg.value = null;
    try {
        const res = await api.youtubeQueueTrack(track.uuid, {
            channel_uuid: chUuid,
            dispatch_now: true,
        });
        noticeMsg.value = res.message;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        busyAction.value = null;
    }
}

onMounted(() => {
    if (hasActiveTasks.value) {
        ensurePolling();
    }
});

onBeforeUnmount(() => {
    if (pollTimer !== null) {
        clearInterval(pollTimer);
    }
});
</script>

<template>
    <Head :title="`Album: ${album.title}`" />
    <AppLayout v-slot="{ openExtensionModal }">
        <div class="mb-5 flex flex-wrap items-start justify-between gap-3">
            <div>
                <Link href="/music" class="text-xs text-amber-300 hover:underline">← Kembali ke Musik AI &amp; Album</Link>
                <h1 class="mt-1 text-xl font-bold text-slate-100">💿 {{ album.title }}</h1>
                <p class="mt-0.5 text-xs text-slate-400">
                    {{ album.genre }} • {{ album.tracks.length }} Track • Rasio {{ album.aspect_ratio }} • Audio Siap:
                    <strong class="text-emerald-300">{{ readyAudioCount }}/{{ album.tracks.length }}</strong>
                </p>
                <p v-if="album.character_lock_summary" class="mt-1 text-[11px] text-violet-300">
                    🔒 {{ album.character_lock_summary }}
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-2 text-xs">
                <select
                    v-model.number="selectedShotsPerTrack"
                    title="Jumlah adegan video per lagu saat Susun Ulang"
                    class="rounded-xl border border-slate-700 bg-slate-900 px-2.5 py-2 text-slate-200 focus:border-amber-400 focus:outline-none"
                >
                    <option :value="0">0 Shot (Playlist Audio / Looping)</option>
                    <option :value="4">4 Shot / Lagu</option>
                    <option :value="8">8 Shot / Lagu</option>
                    <option :value="12">12 Shot / Lagu</option>
                </select>
                <button
                    type="button"
                    :disabled="busyAction === 'plan'"
                    class="rounded-xl border border-slate-700 bg-slate-900 px-3 py-2 font-semibold text-slate-200 hover:bg-slate-800 disabled:opacity-50"
                    @click="handleRegeneratePlan"
                >
                    {{ busyAction === 'plan' ? 'Menyusun...' : '🤖 Susun Ulang Tracklist AI' }}
                </button>
                <button
                    type="button"
                    :disabled="busyAction === 'all_music' || incompleteAudioCount === 0"
                    class="rounded-xl bg-sky-400 px-3.5 py-2 font-bold text-slate-950 hover:bg-sky-300 disabled:opacity-50"
                    @click="handleGenerateAllMusic"
                >
                    {{
                        busyAction === 'all_music'
                            ? 'Mengantrekan...'
                            : incompleteAudioCount > 0 && readyAudioCount > 0
                              ? `▶ Lanjutkan Sisa Lagu (${incompleteAudioCount} Belum Jadi)`
                              : incompleteAudioCount > 0
                                ? `🎵 Generate Semua Lagu (${incompleteAudioCount} Track)`
                                : activeAudioCount > 0
                                  ? `⏳ Memproses Antrean (${activeAudioCount} Track)...`
                                  : '✓ Semua Lagu Siap'
                    }}
                </button>
                <Link
                    v-if="readyAudioCount > 0"
                    :href="`/music?tab=loop&album_uuid=${encodeURIComponent(album.uuid)}`"
                    class="rounded-xl border border-emerald-400/50 bg-emerald-500/15 px-3.5 py-2 font-bold text-emerald-300 hover:bg-emerald-500/25"
                >
                    🔁 Lempar Semua Lagu ({{ readyAudioCount }}) ke Studio Looping
                </Link>
                <button
                    v-if="(album.shots_per_track ?? 4) > 0"
                    type="button"
                    class="rounded-xl bg-amber-400 px-3.5 py-2 font-bold text-slate-950 hover:bg-amber-300"
                    @click="handleSendToFlow(openExtensionModal)"
                >
                    🧩 Kirim Semua Shot ke Google Flow
                </button>
                <button
                    type="button"
                    :disabled="busyAction === 'compile' || readyAudioCount === 0"
                    class="rounded-xl bg-emerald-500 px-4 py-2 font-extrabold text-slate-950 hover:bg-emerald-400 disabled:opacity-50"
                    @click="handleCompileAlbum"
                >
                    {{ busyAction === 'compile' ? 'Merender Album MP4...' : '🎬 Kompilasi 1 Album Utuh MP4' }}
                </button>
            </div>
        </div>

        <div v-if="noticeMsg" class="mb-4 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-xs text-emerald-300">
            {{ noticeMsg }}
        </div>
        <div v-if="errorMsg || album.error_message" class="mb-4 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-xs text-rose-300">
            {{ errorMsg || album.error_message }}
        </div>

        <div
            v-if="failedAudioCount > 0 || (readyAudioCount > 0 && incompleteAudioCount > 0)"
            class="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-amber-400/35 bg-amber-950/25 p-4 text-xs"
        >
            <div class="space-y-0.5">
                <p class="font-bold text-amber-300">
                    🔄 Progres Lagu Album: {{ readyAudioCount }}/{{ album.tracks.length }} Selesai
                    <span v-if="activeAudioCount > 0" class="text-sky-300"> · {{ activeAudioCount }} Sedang Diproses</span>
                    <span v-if="failedAudioCount > 0" class="text-rose-300"> · {{ failedAudioCount }} Gagal/Timeout (Kredit Dikembalikan)</span>
                </p>
                <p class="text-[11px] text-slate-300">
                    Lagu yang sudah berhasil tidak akan diulang. Klik tombol di kanan untuk melanjutkan khusus {{ incompleteAudioCount }} track yang belum selesai.
                </p>
            </div>
            <button
                type="button"
                :disabled="busyAction === 'all_music' || incompleteAudioCount === 0"
                class="rounded-xl bg-amber-400 px-4 py-2 font-extrabold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                @click="handleGenerateAllMusic"
            >
                ▶ Lanjutkan {{ incompleteAudioCount }} Track Belum Jadi
            </button>
        </div>

        <!-- HASIL KOMPILASI ALBUM UTUH MP4 -->
        <section
            v-if="album.compiled_url"
            class="mb-6 grid gap-4 rounded-2xl border border-emerald-500/35 bg-emerald-950/20 p-5 text-xs lg:grid-cols-12"
        >
            <div class="lg:col-span-7">
                <h2 class="mb-2 text-sm font-bold text-emerald-300">🎉 Hasil Kompilasi Album Utuh (MP4 Siap Upload YouTube)</h2>
                <video :src="album.compiled_url" controls class="max-h-[340px] w-full rounded-xl border border-slate-800 bg-black" />
                <div class="mt-3 flex flex-wrap gap-2">
                    <button
                        type="button"
                        class="rounded-xl bg-emerald-500 px-4 py-2 font-bold text-slate-950 hover:bg-emerald-400"
                        @click="downloadFileFromUrl(album.compiled_url!, safeFilename(album.title + '_full_album', 'mp4'))"
                    >
                        ⬇️ Unduh Album Utuh (.MP4)
                    </button>
                </div>
            </div>
            <div class="space-y-2 lg:col-span-5">
                <div class="flex items-center justify-between">
                    <h3 class="font-bold text-slate-200">⏱️ Chapter YouTube Otomatis</h3>
                    <button
                        type="button"
                        class="rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1 text-[11px] text-amber-300 hover:bg-slate-800"
                        @click="copyChapters"
                    >
                        {{ copiedChapters ? 'Tersalin ✓' : '📋 Copy Chapter' }}
                    </button>
                </div>
                <pre class="max-h-60 overflow-auto rounded-xl border border-slate-800 bg-slate-950 p-3 font-mono text-[11px] text-slate-300">{{ youtubeChaptersText }}</pre>
            </div>
        </section>

        <!-- PAKET UPLOAD YOUTUBE ALBUM (THUMBNAIL + JUDUL + DESKRIPSI + TAG) -->
        <section class="mb-6 rounded-2xl border border-amber-400/25 bg-slate-900/75 p-5 text-xs">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-sm font-bold text-amber-300">📦 Paket Upload YouTube Album (Thumbnail + Judul + Deskripsi + Tag)</h2>
                    <p class="mt-0.5 text-[11px] text-slate-400">
                        Siapkan cover thumbnail dan teks SEO siap tempel untuk video 1 Album Utuh di YouTube Studio.
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <button
                        type="button"
                        :disabled="busyAction === 'album_seo'"
                        class="rounded-xl border border-amber-400/40 bg-amber-400/15 px-3 py-1.5 font-semibold text-amber-200 hover:bg-amber-400/25 disabled:opacity-50"
                        @click="handleGenerateAlbumSeo"
                    >
                        {{ busyAction === 'album_seo' ? 'Menyusun SEO...' : '✨ Buat Judul, Deskripsi & Tag SEO' }}
                    </button>
                    <button
                        type="button"
                        :disabled="busyAction === 'album_thumb'"
                        class="rounded-xl border border-sky-500/40 bg-sky-500/15 px-3 py-1.5 font-semibold text-sky-200 hover:bg-sky-500/25 disabled:opacity-50"
                        @click="handleGenerateAlbumThumbnail"
                    >
                        {{ busyAction === 'album_thumb' ? 'Membuat Thumbnail...' : '🖼️ Buat Thumbnail Album (Cloudflare)' }}
                    </button>
                </div>
            </div>

            <div v-if="album.thumbnail_url || album.seo_package" class="mt-4 grid gap-4 lg:grid-cols-12">
                <div class="space-y-2 lg:col-span-4">
                    <div class="overflow-hidden rounded-xl border border-slate-800 bg-slate-950">
                        <img
                            v-if="album.thumbnail_url"
                            :src="album.thumbnail_url"
                            :alt="album.title"
                            class="aspect-video w-full object-cover"
                        />
                        <div v-else class="flex aspect-video items-center justify-center px-4 text-center text-[11px] text-slate-500">
                            Klik "Buat Thumbnail Album" untuk membuat cover via Cloudflare AI (0 kredit).
                        </div>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <button
                            v-if="album.thumbnail_url"
                            type="button"
                            class="flex-1 rounded-lg bg-sky-400 px-3 py-1.5 font-bold text-slate-950 hover:bg-sky-300"
                            @click="downloadFileFromUrl(album.thumbnail_url!, safeFilename(album.title + '_thumbnail', 'png'))"
                        >
                            ⬇️ Unduh Thumbnail (.PNG)
                        </button>
                    </div>
                    <div v-if="album.seo_package?.thumbnail_prompt" class="rounded-lg border border-slate-800 bg-slate-950/70 p-2.5">
                        <div class="mb-1 flex items-center justify-between text-[10px] font-semibold text-slate-400">
                            <span>Prompt Thumbnail</span>
                            <button
                                type="button"
                                class="text-amber-300 hover:underline"
                                @click="copySeoText('alb_tp', album.seo_package!.thumbnail_prompt)"
                            >
                                {{ copiedKey === 'alb_tp' ? 'Tersalin ✓' : '📋 Copy' }}
                            </button>
                        </div>
                        <p class="text-[11px] text-slate-300">{{ album.seo_package.thumbnail_prompt }}</p>
                    </div>
                </div>

                <div v-if="album.seo_package" class="space-y-3 lg:col-span-8">
                    <div class="space-y-1.5">
                        <span class="block text-[11px] font-semibold text-slate-300">Pilihan Judul YouTube (Klik Copy):</span>
                        <div
                            v-for="(ttl, idx) in album.seo_package.titles"
                            :key="idx"
                            class="flex items-center justify-between gap-2 rounded-lg border border-slate-800 bg-slate-950 px-3 py-1.5"
                        >
                            <span class="text-slate-100">{{ ttl }}</span>
                            <button
                                type="button"
                                class="shrink-0 rounded border border-slate-700 px-2 py-0.5 text-[10px] text-amber-300 hover:border-amber-400"
                                @click="copySeoText(`alb_t_${idx}`, ttl)"
                            >
                                {{ copiedKey === `alb_t_${idx}` ? 'Tersalin ✓' : '📋 Copy' }}
                            </button>
                        </div>
                    </div>

                    <div class="rounded-xl border border-slate-800 bg-slate-950 p-3">
                        <div class="mb-1.5 flex items-center justify-between">
                            <span class="text-[11px] font-semibold text-slate-300">Deskripsi Siap Tempel {{ youtubeChaptersText ? '(+ Chapter Otomatis)' : '' }}</span>
                            <button
                                type="button"
                                class="rounded border border-slate-700 px-2 py-0.5 text-[10px] text-amber-300 hover:border-amber-400"
                                @click="copySeoText('alb_desc', buildAlbumYoutubeDescription(album.seo_package!))"
                            >
                                {{ copiedKey === 'alb_desc' ? 'Tersalin ✓' : '📋 Copy Deskripsi' }}
                            </button>
                        </div>
                        <pre class="max-h-36 overflow-auto whitespace-pre-wrap font-sans text-[11px] text-slate-300">{{ buildAlbumYoutubeDescription(album.seo_package) }}</pre>
                    </div>

                    <div class="rounded-xl border border-slate-800 bg-slate-950 p-3">
                        <div class="mb-1.5 flex items-center justify-between">
                            <span class="text-[11px] font-semibold text-slate-300">Tag YouTube (Paste ke kotak Tag)</span>
                            <button
                                type="button"
                                class="rounded border border-slate-700 px-2 py-0.5 text-[10px] text-amber-300 hover:border-amber-400"
                                @click="copySeoText('alb_tags', album.seo_package!.tags.join(', '))"
                            >
                                {{ copiedKey === 'alb_tags' ? 'Tersalin ✓' : '📋 Copy Semua Tag' }}
                            </button>
                        </div>
                        <p class="text-[11px] text-slate-300">{{ album.seo_package.tags.join(', ') }}</p>
                    </div>
                </div>
            </div>
        </section>

        <!-- JADWALKAN OTOMATIS KE YOUTUBE MULTI-CHANNEL -->
        <section class="mb-6 rounded-2xl border border-rose-500/30 bg-rose-950/10 p-5 text-xs">
            <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 class="text-sm font-bold text-rose-200">📺 Jadwalkan &amp; Upload Otomatis ke YouTube (1 Channel / Multi-Channel)</h2>
                    <p class="text-[11px] text-slate-400">
                        Upload Album Utuh dan/atau semua Single MV yang sudah dirender ke 1 Channel (+ Playlist otomatis) atau bagi bergiliran ke beberapa Channel dengan jeda acak anti-robot.
                    </p>
                </div>
                <Link href="/youtube" class="rounded-lg border border-rose-500/40 px-3 py-1.5 font-semibold text-rose-200 hover:bg-rose-500/15">
                    Buka Hub YouTube ({{ ytChannels.length }} Channel) →
                </Link>
            </div>

            <div v-if="ytChannels.length === 0" class="rounded-xl border border-dashed border-slate-700 p-4 text-center text-slate-400">
                Belum ada channel YouTube terhubung. Klik <strong>Buka Hub YouTube</strong> di kanan atas untuk menghubungkan Channel Musik Anda.
            </div>

            <div v-else class="grid gap-4 lg:grid-cols-12">
                <div class="space-y-2 lg:col-span-5">
                    <span class="block font-semibold text-slate-300">Pilih Channel Tujuan (Bisa &gt;1 untuk Round-Robin):</span>
                    <div class="max-h-32 space-y-1.5 overflow-y-auto rounded-xl border border-slate-800 bg-slate-950 p-2.5">
                        <label v-for="ch in ytChannels" :key="ch.uuid" class="flex items-center gap-2 text-slate-200">
                            <input
                                type="checkbox"
                                :checked="selectedYtChannels.includes(ch.uuid)"
                                class="accent-rose-400"
                                @change="toggleYtChannel(ch.uuid)"
                            />
                            <span class="font-semibold">{{ ch.channel_title }}</span>
                            <span class="rounded bg-slate-800 px-1.5 py-0.5 text-[10px] text-amber-300">{{ ch.category_tag }}</span>
                        </label>
                    </div>
                    <div class="flex flex-wrap gap-3 pt-1">
                        <label class="flex items-center gap-1.5">
                            <input v-model="ytIncludeFull" type="checkbox" class="accent-rose-400" />
                            <span>Album Full MP4</span>
                        </label>
                        <label class="flex items-center gap-1.5">
                            <input v-model="ytIncludeTracks" type="checkbox" class="accent-rose-400" />
                            <span>Single MV Siap</span>
                        </label>
                        <label class="flex items-center gap-1.5">
                            <input v-model="ytCreatePlaylist" type="checkbox" class="accent-rose-400" />
                            <span>Auto Playlist Album</span>
                        </label>
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-2.5 sm:grid-cols-4 lg:col-span-7">
                    <label>
                        <span class="mb-1 block text-slate-400">Mulai (WIB)</span>
                        <input v-model="ytStartAt" type="datetime-local" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2 py-1.5 text-slate-100" />
                    </label>
                    <label>
                        <span class="mb-1 block text-slate-400">Jarak Video (Jam)</span>
                        <input v-model.number="ytIntervalHours" type="number" min="1" max="168" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2 py-1.5 text-slate-100" />
                    </label>
                    <label>
                        <span class="mb-1 block text-slate-400">Lagu/Channel/Giliran</span>
                        <input v-model.number="ytPerChannelChunk" type="number" min="1" max="10" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2 py-1.5 text-slate-100" />
                    </label>
                    <label>
                        <span class="mb-1 block text-slate-400">Acak Anti-Robot (±m)</span>
                        <input v-model.number="ytJitterMinutes" type="number" min="0" max="180" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2 py-1.5 text-slate-100" />
                    </label>
                    <label class="col-span-2">
                        <span class="mb-1 block text-slate-400">Privasi</span>
                        <select v-model="ytPrivacy" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2 py-1.5 text-slate-100">
                            <option value="private">Private / PublishAt Terjadwal</option>
                            <option value="unlisted">Unlisted</option>
                            <option value="public">Public (Butuh OAuth Verified)</option>
                        </select>
                    </label>
                    <div class="col-span-2 flex items-end">
                        <button
                            type="button"
                            :disabled="busyAction === 'yt_album'"
                            class="w-full rounded-xl bg-rose-500 px-4 py-2 font-bold text-white hover:bg-rose-400 disabled:opacity-50"
                            @click="handleScheduleAlbumYoutube"
                        >
                            {{ busyAction === 'yt_album' ? 'Menjadwalkan...' : '🚀 Jadwalkan ke YouTube' }}
                        </button>
                    </div>
                </div>
            </div>
        </section>

        <!-- DAFTAR TRACK + VIDEO KLIP -->
        <div class="space-y-5">
            <section
                v-for="track in album.tracks"
                :key="track.uuid"
                class="rounded-2xl border border-slate-800 bg-slate-900/70 p-5 text-xs"
            >
                <div class="mb-4 flex flex-wrap items-center justify-between gap-3 border-b border-slate-800 pb-3">
                    <div class="flex items-center gap-2">
                        <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-amber-400 font-black text-slate-950">
                            {{ track.position }}
                        </span>
                        <input
                            v-model="track.title"
                            type="text"
                            class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-1.5 text-sm font-bold text-slate-100"
                        />
                        <span class="rounded-full bg-slate-800 px-2.5 py-0.5 text-[10px] font-semibold uppercase text-slate-300">
                            {{ track.status }}
                        </span>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            :disabled="busyAction === `save_${track.uuid}`"
                            class="rounded-lg border border-slate-700 px-3 py-1.5 text-slate-200 hover:bg-slate-800"
                            @click="handleSaveTrack(track)"
                        >
                            💾 Simpan Edit
                        </button>
                        <button
                            type="button"
                            :disabled="busyAction === `music_${track.uuid}`"
                            class="rounded-lg bg-sky-400 px-3 py-1.5 font-bold text-slate-950 hover:bg-sky-300 disabled:opacity-50"
                            @click="handleGenerateTrackMusic(track)"
                        >
                            🎵 Generate Lagu Track #{{ track.position }}
                        </button>
                        <label class="cursor-pointer rounded-lg border border-slate-700 px-3 py-1.5 text-slate-200 hover:bg-slate-800">
                            📤 Upload MP3
                            <input type="file" accept="audio/*" class="hidden" @change="handleUploadTrackAudio(track, $event)" />
                        </label>
                        <template v-if="track.rendered_mv_url && ytChannels.length > 0">
                            <select
                                v-model="ytSingleChannelUuid"
                                class="rounded-lg border border-slate-700 bg-slate-950 px-2 py-1.5 text-[11px] text-slate-200"
                            >
                                <option v-for="ch in ytChannels" :key="ch.uuid" :value="ch.uuid">{{ ch.channel_title }}</option>
                            </select>
                            <button
                                type="button"
                                :disabled="busyAction === `yt_track_${track.uuid}`"
                                class="rounded-lg bg-rose-500 px-3 py-1.5 font-bold text-white hover:bg-rose-400 disabled:opacity-50"
                                @click="handleUploadTrackYoutube(track)"
                            >
                                {{ busyAction === `yt_track_${track.uuid}` ? 'Mengirim...' : '📺 Upload Single MV ke YouTube' }}
                            </button>
                        </template>
                    </div>
                </div>

                <div class="grid gap-5 lg:grid-cols-12">
                    <!-- Kolom Kiri: Lirik & Audio Lagu -->
                    <div class="space-y-3 lg:col-span-5">
                        <label class="block">
                            <span class="mb-1 block font-semibold text-slate-400">Tag Gaya Musik (MuGen)</span>
                            <input
                                v-model="track.styles"
                                type="text"
                                class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-1.5 text-slate-100"
                            />
                        </label>
                        <label class="flex items-center gap-2 text-slate-300">
                            <input v-model="track.is_instrumental" type="checkbox" class="rounded border-slate-600 text-amber-400" />
                            <span>Instrumental Saja</span>
                        </label>
                        <label class="block">
                            <span class="mb-1 block font-semibold text-slate-400">Lirik Lagu</span>
                            <textarea
                                v-model="track.lyrics"
                                rows="6"
                                class="w-full rounded-lg border border-slate-700 bg-slate-950 p-2.5 text-slate-100"
                            />
                        </label>

                        <!-- Audio Variasi dari MuGen -->
                        <div class="space-y-2 rounded-xl border border-slate-800 bg-slate-950/70 p-3">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="font-bold text-amber-300">🎧 Audio Track Terpilih</span>
                                <div class="flex items-center gap-2">
                                    <button
                                        v-if="track.selected_audio_url"
                                        type="button"
                                        class="rounded-md border border-slate-700 bg-slate-800 px-2 py-0.5 text-[10px] font-semibold text-slate-100 hover:bg-slate-700"
                                        @click="downloadFileFromUrl(track.selected_audio_url!, safeFilename(String(track.position).padStart(2, '0') + '_' + (track.title || 'Track'), 'mp3'))"
                                    >
                                        ⬇️ Unduh MP3
                                    </button>
                                    <span v-if="track.selected_audio_url" class="text-[11px] text-emerald-400">Siap Kompilasi ✓</span>
                                </div>
                            </div>
                            <audio v-if="track.selected_audio_url" :src="track.selected_audio_url" controls class="h-8 w-full" />

                            <div v-for="g in track.generations" :key="g.uuid" class="space-y-1.5 border-t border-slate-800 pt-2">
                                <div class="flex flex-wrap items-center justify-between gap-2 text-[11px]">
                                    <span class="text-slate-400">
                                        Status MuGen: <strong class="text-amber-300">{{ g.status }} ({{ g.progress }}%)</strong>
                                    </span>
                                    <button
                                        v-if="['downloading', 'failed'].includes(g.status) || g.error_message"
                                        type="button"
                                        :disabled="busyAction === `retry_${g.uuid}`"
                                        class="rounded-md border border-sky-500/40 bg-sky-500/10 px-2 py-0.5 text-[10px] font-semibold text-sky-300 hover:bg-sky-500/20 disabled:opacity-50"
                                        @click="handleRetryMusicDownload(g.uuid)"
                                    >
                                        {{ busyAction === `retry_${g.uuid}` ? 'Mengunduh ulang...' : '↻ Coba Unduh Ulang' }}
                                    </button>
                                </div>
                                <p
                                    v-if="g.error_message"
                                    class="break-words rounded-lg border border-rose-500/30 bg-rose-500/10 px-2.5 py-1.5 text-[11px] leading-relaxed text-rose-300"
                                >
                                    {{ g.error_message }}
                                </p>
                                <div v-for="f in g.files" :key="f.uuid" class="flex flex-wrap items-center gap-2 rounded-lg bg-slate-900 p-2">
                                    <button
                                        type="button"
                                        class="rounded-md px-2 py-1 text-[11px] font-bold"
                                        :class="track.selected_music_file_id === f.id ? 'bg-emerald-500 text-slate-950' : 'border border-slate-700 text-slate-300'"
                                        @click="handleSelectVariant(track, f.id)"
                                    >
                                        {{ track.selected_music_file_id === f.id ? `✓ Varian #${f.variant} Dipakai` : `Pakai Varian #${f.variant}` }}
                                    </button>
                                    <audio v-if="f.url" :src="f.url" controls class="h-7 flex-1" />
                                    <button
                                        v-if="f.url"
                                        type="button"
                                        class="rounded-md border border-slate-700 bg-slate-800 px-2 py-1 text-[10px] font-semibold text-slate-200 hover:bg-slate-700"
                                        @click="downloadFileFromUrl(f.url!, safeFilename(String(track.position).padStart(2, '0') + '_' + (track.title || 'Track') + '_V' + f.variant, 'mp3'))"
                                    >
                                        ⬇️ MP3
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Kolom Kanan: Video Klip (4+ Shot) atau Info Audio Playlist untuk Studio Looping -->
                    <div class="space-y-3 lg:col-span-7">
                        <template v-if="(album.shots_per_track ?? 4) === 0 && track.video_clips.length === 0">
                            <div class="space-y-3 rounded-xl border border-sky-500/30 bg-sky-950/20 p-4">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <h3 class="font-bold text-sky-300">🔁 Track Siap untuk Studio Looping (Mode Audio Playlist)</h3>
                                    <Link
                                        v-if="track.selected_audio_asset_uuid"
                                        :href="trackLoopUrl(track)"
                                        class="rounded-lg bg-emerald-500 px-3 py-1.5 text-[11px] font-bold text-slate-950 hover:bg-emerald-400"
                                    >
                                        🔁 Buka Track Ini di Looping
                                    </Link>
                                </div>
                                <p class="text-[11px] text-slate-300">
                                    Mode <strong>0 Shot</strong> tidak memerlukan pembuatan gambar per track. Setelah semua lagu di-generate, klik tombol <strong>🔁 Lempar Semua Lagu ke Studio Looping</strong> di kanan atas untuk memasang 1 gambar statis (Luxury Lounge / Sunset / Cafe) + elemen animasi hidup &amp; render 1–10 jam!
                                </p>
                            </div>
                        </template>
                        <template v-else>
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 class="font-bold text-slate-200">🎬 Adegan Video Klip Track #{{ track.position }} ({{ track.video_clips.length }} Shot)</h3>
                            <div class="flex flex-wrap gap-1.5">
                                <button
                                    type="button"
                                    :disabled="busyAction === `cf_${track.uuid}`"
                                    class="rounded-lg border border-sky-500/40 bg-sky-500/10 px-2.5 py-1 text-[11px] font-semibold text-sky-300 hover:bg-sky-500/20 disabled:opacity-50"
                                    @click="handleGenerateCloudflareImages(track)"
                                >
                                    {{ busyAction === `cf_${track.uuid}` ? 'Membuat Gambar...' : '🖼️ Buat Gambar Gratis (Cloudflare)' }}
                                </button>
                                <button
                                    type="button"
                                    class="rounded-lg bg-amber-400/20 px-2.5 py-1 text-[11px] font-bold text-amber-300 hover:bg-amber-400/30"
                                    @click="handleSendToFlow(openExtensionModal, track)"
                                >
                                    🧩 Kirim Track ke Flow
                                </button>
                                <button
                                    type="button"
                                    :disabled="busyAction === `mv_${track.uuid}` || !track.selected_audio_url"
                                    class="rounded-lg bg-emerald-500 px-2.5 py-1 text-[11px] font-bold text-slate-950 hover:bg-emerald-400 disabled:opacity-50"
                                    @click="handleRenderTrackMv(track)"
                                >
                                    {{ busyAction === `mv_${track.uuid}` ? 'Merender...' : '🎬 Render MV Single' }}
                                </button>
                                <Link
                                    v-if="track.selected_audio_asset_uuid"
                                    :href="trackLoopUrl(track)"
                                    class="rounded-lg border border-emerald-500/40 bg-emerald-950/40 px-2.5 py-1 text-[11px] font-semibold text-emerald-300 hover:bg-emerald-900/40"
                                >
                                    🔁 Kirim ke Looping
                                </Link>
                            </div>
                        </div>

                        <div v-if="track.rendered_mv_url" class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-2.5">
                            <span class="font-semibold text-emerald-300">✓ Single Video Klip MP4 Siap!</span>
                            <button
                                type="button"
                                class="rounded-lg bg-emerald-500 px-3 py-1 font-bold text-slate-950"
                                @click="downloadFileFromUrl(track.rendered_mv_url!, safeFilename(track.title + '_mv', 'mp4'))"
                            >
                                ⬇️ Unduh Single MV (.MP4)
                            </button>
                        </div>

                        <div class="grid gap-3 sm:grid-cols-2">
                            <div
                                v-for="(shot, idx) in track.video_clips"
                                :key="idx"
                                class="space-y-2 rounded-xl border border-slate-800 bg-slate-950/70 p-3"
                            >
                                <div class="flex items-center justify-between text-[11px]">
                                    <span class="font-bold text-amber-300">Shot #{{ shot.position || idx + 1 }} • {{ shot.camera_motion }}</span>
                                    <label class="cursor-pointer rounded border border-slate-700 px-2 py-0.5 text-[10px] text-slate-300 hover:bg-slate-800">
                                        📤 Upload Video/Gambar
                                        <input type="file" accept="video/mp4,video/webm,image/*" class="hidden" @change="handleUploadShotMedia(track, idx, $event)" />
                                    </label>
                                </div>
                                <video v-if="shot.video_url" :src="shot.video_url" controls class="h-28 w-full rounded-lg bg-black object-cover" />
                                <img v-else-if="shot.image_url" :src="shot.image_url" alt="" class="h-28 w-full rounded-lg object-cover" />
                                <p v-if="shot.lyric_cue" class="text-[11px] italic text-sky-300">“{{ shot.lyric_cue }}”</p>
                                <p class="line-clamp-3 text-[11px] text-slate-400">{{ shot.visual_prompt }}</p>
                            </div>
                        </div>
                        </template>

                        <!-- SEO & Thumbnail Single MV Track -->
                        <div class="space-y-2.5 rounded-xl border border-slate-800 bg-slate-950/60 p-3">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="font-bold text-slate-200">📺 SEO &amp; Thumbnail Single MV #{{ track.position }}</span>
                                <div class="flex flex-wrap gap-1.5">
                                    <button
                                        type="button"
                                        :disabled="busyAction === `tseo_${track.uuid}`"
                                        class="rounded-lg border border-amber-400/40 bg-amber-400/10 px-2.5 py-1 text-[11px] font-semibold text-amber-200 hover:bg-amber-400/20 disabled:opacity-50"
                                        @click="handleGenerateTrackSeo(track)"
                                    >
                                        {{ busyAction === `tseo_${track.uuid}` ? 'Menyusun SEO...' : '✨ Buat SEO Single MV' }}
                                    </button>
                                    <button
                                        type="button"
                                        :disabled="busyAction === `tthumb_${track.uuid}`"
                                        class="rounded-lg border border-sky-500/40 bg-sky-500/10 px-2.5 py-1 text-[11px] font-semibold text-sky-200 hover:bg-sky-500/20 disabled:opacity-50"
                                        @click="handleGenerateTrackThumbnail(track)"
                                    >
                                        {{ busyAction === `tthumb_${track.uuid}` ? 'Membuat Cover...' : '🖼️ Buat Thumbnail Single' }}
                                    </button>
                                </div>
                            </div>

                            <div v-if="track.thumbnail_url || track.seo_package" class="grid gap-3 pt-1 sm:grid-cols-12">
                                <div v-if="track.thumbnail_url" class="space-y-1.5 sm:col-span-4">
                                    <img :src="track.thumbnail_url" :alt="track.title" class="aspect-video w-full rounded-lg border border-slate-800 object-cover" />
                                    <button
                                        type="button"
                                        class="w-full rounded-lg bg-sky-400 px-2.5 py-1 text-[11px] font-bold text-slate-950 hover:bg-sky-300"
                                        @click="downloadFileFromUrl(track.thumbnail_url!, safeFilename(track.title + '_thumbnail', 'png'))"
                                    >
                                        ⬇️ Unduh Cover (.PNG)
                                    </button>
                                </div>
                                <div v-if="track.seo_package" class="space-y-2" :class="track.thumbnail_url ? 'sm:col-span-8' : 'sm:col-span-12'">
                                    <div
                                        v-for="(ttl, tidx) in track.seo_package.titles"
                                        :key="tidx"
                                        class="flex items-center justify-between gap-2 rounded border border-slate-800 bg-slate-900 px-2.5 py-1 text-[11px]"
                                    >
                                        <span class="truncate text-slate-100">{{ ttl }}</span>
                                        <button
                                            type="button"
                                            class="shrink-0 text-[10px] text-amber-300 hover:underline"
                                            @click="copySeoText(`tr_${track.uuid}_t_${tidx}`, ttl)"
                                        >
                                            {{ copiedKey === `tr_${track.uuid}_t_${tidx}` ? 'Tersalin ✓' : '📋 Copy' }}
                                        </button>
                                    </div>
                                    <div class="flex flex-wrap items-center gap-2 text-[10px]">
                                        <button
                                            type="button"
                                            class="rounded border border-slate-700 px-2 py-0.5 text-amber-300 hover:border-amber-400"
                                            @click="copySeoText(`tr_${track.uuid}_desc`, buildTrackYoutubeDescription(track.seo_package!))"
                                        >
                                            {{ copiedKey === `tr_${track.uuid}_desc` ? 'Deskripsi Tersalin ✓' : '📋 Copy Deskripsi' }}
                                        </button>
                                        <button
                                            type="button"
                                            class="rounded border border-slate-700 px-2 py-0.5 text-amber-300 hover:border-amber-400"
                                            @click="copySeoText(`tr_${track.uuid}_tags`, track.seo_package!.tags.join(', '))"
                                        >
                                            {{ copiedKey === `tr_${track.uuid}_tags` ? 'Tag Tersalin ✓' : '📋 Copy Tag YouTube' }}
                                        </button>
                                    </div>
                                    <p class="line-clamp-2 text-[11px] text-slate-400">{{ track.seo_package.description }}</p>
                                    <p class="text-[10px] text-slate-500">Tags: {{ track.seo_package.tags.join(', ') }}</p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
