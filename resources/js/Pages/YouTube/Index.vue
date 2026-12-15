<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import { api, extractApiError } from '@/lib/api';

interface ChannelDto {
    id: number;
    uuid: string;
    channel_id: string;
    channel_title: string;
    channel_handle: string | null;
    thumbnail_url: string | null;
    google_email: string | null;
    category_tag: string;
    oauth_source?: 'platform' | 'custom';
    default_privacy: 'private' | 'unlisted' | 'public';
    default_category_id: string;
    daily_upload_limit: number;
    min_gap_minutes: number;
    uploaded_last_24h: number;
    queued_count: number;
    last_uploaded_at: string | null;
    last_error: string | null;
}

interface JobDto {
    uuid: string;
    source_type: string;
    title: string;
    privacy_status: string;
    effective_privacy: string | null;
    playlist_title: string | null;
    status: string;
    progress: number;
    publish_at: string | null;
    upload_trigger_at: string;
    youtube_video_id: string | null;
    youtube_url: string | null;
    error_message: string | null;
    uploaded_at: string | null;
    channel: {
        uuid: string;
        title: string;
        handle: string | null;
        category_tag: string;
        thumbnail_url: string | null;
    } | null;
}

interface ReadySources {
    autopilot_items: Array<{
        uuid: string;
        title: string;
        type: string;
        asset_uuid: string | null;
        already_uploaded?: boolean;
        youtube_status?: string | null;
        created_at: string | null;
        suggested_title?: string;
        suggested_description?: string;
        suggested_tags?: string[];
        suggested_playlist?: string | null;
    }>;
    albums: Array<{ uuid: string; title: string; genre: string; has_full_album: boolean; ready_tracks_count: number; already_uploaded?: boolean }>;
    loop_jobs: Array<{
        uuid: string;
        title: string;
        duration_minutes: number;
        asset_uuid: string | null;
        already_uploaded?: boolean;
        youtube_status?: string | null;
        suggested_title?: string;
        suggested_description?: string;
        suggested_tags?: string[];
        suggested_playlist?: string | null;
    }>;
    video_assets: Array<{
        uuid: string;
        title: string;
        project_type: string;
        duration_ms: number | null;
        size_mb: number;
        created_at?: string | null;
        already_uploaded?: boolean;
        youtube_status?: string | null;
        url: string | null;
        suggested_title?: string;
        suggested_description?: string;
        suggested_tags?: string[];
        suggested_playlist?: string | null;
    }>;
}

const props = defineProps<{
    is_admin?: boolean;
    oauth_configured: boolean;
    youtube_redirect_uri: string;
    custom_oauth?: {
        configured: boolean;
        client_id: string;
        client_secret_hint: string;
        label: string;
    };
    channels: ChannelDto[];
    jobs: JobDto[];
    ready_sources: ReadySources;
}>();

const page = usePage();
const flashSuccess = computed(() => (page.props.flash as { success?: string } | undefined)?.success ?? null);
const flashError = computed(() => (page.props.flash as { error?: string } | undefined)?.error ?? null);

const channels = ref<ChannelDto[]>(props.channels);
const jobs = ref<JobDto[]>(props.jobs);
const readySources = ref<ReadySources>(props.ready_sources);
const banner = ref<{ type: 'ok' | 'err'; text: string } | null>(null);
const busy = ref<string | null>(null);
const showSetupGuide = ref(Boolean(props.is_admin) && (channels.value.length === 0 || !props.oauth_configured));
const showCustomOauthPanel = ref(Boolean(props.custom_oauth?.configured));
const customOauth = ref(props.custom_oauth ?? { configured: false, client_id: '', client_secret_hint: '', label: '' });
const customClientId = ref(customOauth.value.client_id || '');
const customClientSecret = ref('');
const customLabel = ref(customOauth.value.label || 'API Pribadi Saya');
const copiedRedirect = ref(false);
const connectLinkUrl = ref<string>('');
const copiedConnectLink = ref(false);
const connectCategory = ref<'cerita' | 'musik' | 'murotal' | 'edukasi' | 'umum'>('cerita');

// Publish form tabs
const sourceTab = ref<'album' | 'autopilot' | 'loop' | 'asset'>('album');

// Album batch publish form
const selectedAlbumUuid = ref<string>(props.ready_sources.albums.find((x) => !x.already_uploaded)?.uuid ?? '');
const selectedAlbumChannels = ref<string[]>(channels.value[0]?.uuid ? [channels.value[0].uuid] : []);
const albumIncludeFull = ref(true);
const albumIncludeTracks = ref(true);
const albumIntervalHours = ref(24);
const albumJitterMinutes = ref(30);
const albumPerChannelChunk = ref(1);
const albumPrivacy = ref<'private' | 'unlisted' | 'public'>('private');
const albumStartAt = ref('');
const albumCreatePlaylist = ref(true);
const albumDispatchNow = ref(false);

// Single item publish form (autopilot / loop / asset)
const singleChannelUuid = ref<string>(channels.value[0]?.uuid ?? '');
const selectedAutopilotUuid = ref<string>(props.ready_sources.autopilot_items.find((x) => !x.already_uploaded)?.uuid ?? '');
const selectedLoopUuid = ref<string>(props.ready_sources.loop_jobs.find((x) => !x.already_uploaded)?.uuid ?? '');
const selectedAssetUuid = ref<string>(props.ready_sources.video_assets.find((x) => !x.already_uploaded)?.uuid ?? '');
const customTitle = ref('');
const customDescription = ref('');
const customTagsText = ref('');
const customPlaylistTitle = ref('');
const singlePrivacy = ref<'private' | 'unlisted' | 'public'>('private');
const singlePublishAt = ref('');
const singleJitter = ref(20);
const singleDispatchNow = ref(true);

const selectedAssetObj = computed(() => readySources.value.video_assets.find((a) => a.uuid === selectedAssetUuid.value) ?? null);
const currentSingleAssetUuid = computed(() => {
    if (sourceTab.value === 'autopilot') {
        return readySources.value.autopilot_items.find((x) => x.uuid === selectedAutopilotUuid.value)?.asset_uuid ?? null;
    }
    if (sourceTab.value === 'loop') {
        return readySources.value.loop_jobs.find((x) => x.uuid === selectedLoopUuid.value)?.asset_uuid ?? null;
    }
    if (sourceTab.value === 'asset') {
        return selectedAssetObj.value?.uuid ?? null;
    }
    return null;
});

function populateMetaFromSelectedSource(): void {
    let item: { suggested_title?: string; suggested_description?: string; suggested_tags?: string[]; suggested_playlist?: string | null } | undefined;
    if (sourceTab.value === 'autopilot') {
        item = readySources.value.autopilot_items.find((x) => x.uuid === selectedAutopilotUuid.value);
    } else if (sourceTab.value === 'loop') {
        item = readySources.value.loop_jobs.find((x) => x.uuid === selectedLoopUuid.value);
    } else if (sourceTab.value === 'asset') {
        item = selectedAssetObj.value ?? undefined;
    }

    if (!item) {
        customTitle.value = '';
        customDescription.value = '';
        customTagsText.value = '';
        customPlaylistTitle.value = '';
        return;
    }
    customTitle.value = item.suggested_title || '';
    customDescription.value = item.suggested_description || '';
    customTagsText.value = (item.suggested_tags ?? []).join(', ');
    customPlaylistTitle.value = item.suggested_playlist || '';
}

watch(
    [sourceTab, selectedAutopilotUuid, selectedLoopUuid, selectedAssetUuid],
    () => {
        populateMetaFromSelectedSource();
    },
    { immediate: true },
);
const selectedSingleIsBlocked = computed(() => {
    if (sourceTab.value === 'autopilot') {
        const it = readySources.value.autopilot_items.find((x) => x.uuid === selectedAutopilotUuid.value);
        return !it || Boolean(it.already_uploaded);
    }
    if (sourceTab.value === 'loop') {
        const lp = readySources.value.loop_jobs.find((x) => x.uuid === selectedLoopUuid.value);
        return !lp || Boolean(lp.already_uploaded);
    }
    if (sourceTab.value === 'asset') {
        return !selectedAssetObj.value || Boolean(selectedAssetObj.value.already_uploaded);
    }
    return false;
});

const hasUploading = computed(() => jobs.value.some((j) => j.status === 'uploading'));
let pollTimer: number | null = null;

function setBanner(type: 'ok' | 'err', text: string): void {
    banner.value = { type, text };
}

function copyRedirect(): void {
    navigator.clipboard.writeText(props.youtube_redirect_uri);
    copiedRedirect.value = true;
    setTimeout(() => (copiedRedirect.value = false), 2000);
}

async function handleCreateConnectLink(mode: 'platform' | 'custom' = 'platform'): Promise<void> {
    busy.value = 'connect-link';
    try {
        const res = await api.youtubeCreateConnectLink({
            category: connectCategory.value,
            mode,
        });
        connectLinkUrl.value = res.url;
        await navigator.clipboard.writeText(res.url).catch(() => {});
        copiedConnectLink.value = true;
        setTimeout(() => (copiedConnectLink.value = false), 2500);
        setBanner('ok', res.message);
    } catch (err) {
        setBanner('err', extractApiError(err).message);
    } finally {
        busy.value = null;
    }
}

async function handleSaveCustomOauth(): Promise<void> {
    if (!customClientId.value.trim()) {
        setBanner('err', 'Client ID Google Cloud pribadi wajib diisi.');
        return;
    }
    busy.value = 'save-custom-oauth';
    try {
        const res = await api.youtubeSaveCustomOauth({
            client_id: customClientId.value.trim(),
            client_secret: customClientSecret.value.trim() || undefined,
            label: customLabel.value.trim() || undefined,
        });
        customOauth.value = res.custom_oauth as typeof customOauth.value;
        customClientSecret.value = '';
        setBanner('ok', res.message);
    } catch (err) {
        setBanner('err', extractApiError(err).message);
    } finally {
        busy.value = null;
    }
}

async function handleClearCustomOauth(): Promise<void> {
    busy.value = 'clear-custom-oauth';
    try {
        const res = await api.youtubeClearCustomOauth();
        customOauth.value = res.custom_oauth as typeof customOauth.value;
        customClientId.value = '';
        customClientSecret.value = '';
        setBanner('ok', res.message);
    } catch (err) {
        setBanner('err', extractApiError(err).message);
    } finally {
        busy.value = null;
    }
}

function toggleAlbumChannel(uuid: string): void {
    const idx = selectedAlbumChannels.value.indexOf(uuid);
    if (idx >= 0) {
        selectedAlbumChannels.value.splice(idx, 1);
    } else {
        selectedAlbumChannels.value.push(uuid);
    }
}

function syncSourcesState(res: { jobs: Record<string, unknown>[]; ready_sources?: Record<string, unknown> }): void {
    jobs.value = res.jobs as unknown as JobDto[];
    if (res.ready_sources) {
        readySources.value = res.ready_sources as unknown as ReadySources;
        if (!readySources.value.albums.some((x) => x.uuid === selectedAlbumUuid.value && !x.already_uploaded)) {
            selectedAlbumUuid.value = readySources.value.albums.find((x) => !x.already_uploaded)?.uuid ?? '';
        }
        if (!readySources.value.autopilot_items.some((x) => x.uuid === selectedAutopilotUuid.value && !x.already_uploaded)) {
            selectedAutopilotUuid.value = readySources.value.autopilot_items.find((x) => !x.already_uploaded)?.uuid ?? '';
        }
        if (!readySources.value.loop_jobs.some((x) => x.uuid === selectedLoopUuid.value && !x.already_uploaded)) {
            selectedLoopUuid.value = readySources.value.loop_jobs.find((x) => !x.already_uploaded)?.uuid ?? '';
        }
        if (!readySources.value.video_assets.some((x) => x.uuid === selectedAssetUuid.value && !x.already_uploaded)) {
            selectedAssetUuid.value = readySources.value.video_assets.find((x) => !x.already_uploaded)?.uuid ?? '';
        }
    }
}

async function refreshJobs(): Promise<void> {
    try {
        const res = await api.youtubeJobs();
        syncSourcesState(res);
    } catch {
        // silent background refresh
    }
}

async function handleSaveChannel(ch: ChannelDto): Promise<void> {
    busy.value = `ch-${ch.uuid}`;
    try {
        const res = await api.youtubeUpdateChannel(ch.uuid, {
            category_tag: ch.category_tag,
            default_privacy: ch.default_privacy,
            default_category_id: ch.default_category_id,
            daily_upload_limit: ch.daily_upload_limit,
            min_gap_minutes: ch.min_gap_minutes,
        });
        channels.value = res.channels as unknown as ChannelDto[];
        setBanner('ok', res.message);
    } catch (err) {
        setBanner('err', extractApiError(err).message);
    } finally {
        busy.value = null;
    }
}

async function handleDisconnectChannel(ch: ChannelDto): Promise<void> {
    if (!window.confirm(`Putuskan koneksi channel "${ch.channel_title}"? Antrean yang belum terkirim untuk channel ini akan ikut terhapus.`)) {
        return;
    }
    busy.value = `del-${ch.uuid}`;
    try {
        const res = await api.youtubeDisconnectChannel(ch.uuid);
        channels.value = res.channels as unknown as ChannelDto[];
        syncSourcesState(res);
        setBanner('ok', res.message);
    } catch (err) {
        setBanner('err', extractApiError(err).message);
    } finally {
        busy.value = null;
    }
}

async function handleQueueAlbum(): Promise<void> {
    if (!selectedAlbumUuid.value || selectedAlbumChannels.value.length === 0) {
        setBanner('err', 'Pilih Album dan minimal 1 Channel YouTube tujuan.');
        return;
    }
    busy.value = 'queue-album';
    try {
        const res = await api.youtubeQueueAlbum(selectedAlbumUuid.value, {
            channel_uuids: selectedAlbumChannels.value,
            include_full_album: albumIncludeFull.value,
            include_tracks: albumIncludeTracks.value,
            start_at: albumStartAt.value || undefined,
            interval_hours: albumIntervalHours.value,
            jitter_minutes: albumJitterMinutes.value,
            per_channel_chunk: albumPerChannelChunk.value,
            privacy_status: albumPrivacy.value,
            create_playlist: albumCreatePlaylist.value,
            dispatch_now: albumDispatchNow.value || !albumStartAt.value,
        });
        syncSourcesState(res);
        setBanner('ok', res.message);
    } catch (err) {
        setBanner('err', extractApiError(err).message);
    } finally {
        busy.value = null;
    }
}

async function handleQueueSingle(): Promise<void> {
    if (!singleChannelUuid.value) {
        setBanner('err', 'Pilih channel YouTube tujuan.');
        return;
    }
    busy.value = 'queue-single';
    try {
        const payload: Record<string, unknown> = {
            channel_uuid: singleChannelUuid.value,
            privacy_status: singlePrivacy.value,
            publish_at: singlePublishAt.value || undefined,
            jitter_minutes: singleJitter.value,
            playlist_title: customPlaylistTitle.value.trim() || undefined,
            dispatch_now: singleDispatchNow.value || !singlePublishAt.value,
        };
        if (customTitle.value.trim()) payload.title = customTitle.value.trim();
        if (customDescription.value.trim()) payload.description = customDescription.value.trim();
        const parsedTags = customTagsText.value
            .split(',')
            .map((t) => t.trim())
            .filter(Boolean)
            .slice(0, 20);
        if (parsedTags.length > 0) payload.tags = parsedTags;

        let res: { jobs: Record<string, unknown>[]; ready_sources?: Record<string, unknown>; message: string };
        if (sourceTab.value === 'autopilot') {
            if (!selectedAutopilotUuid.value) throw new Error('Pilih item Autopilot terlebih dahulu.');
            res = await api.youtubeQueueAutopilotItem(selectedAutopilotUuid.value, payload);
        } else if (sourceTab.value === 'loop') {
            if (!selectedLoopUuid.value) throw new Error('Pilih hasil Looping Relaksasi terlebih dahulu.');
            res = await api.youtubeQueueLoopJob(selectedLoopUuid.value, payload);
        } else {
            if (!selectedAssetUuid.value) throw new Error('Pilih video asset terlebih dahulu.');
            const picked = readySources.value.video_assets.find((a) => a.uuid === selectedAssetUuid.value);
            payload.asset_uuid = selectedAssetUuid.value;
            payload.title = (payload.title as string) || picked?.title || 'Video Studio Produksi';
            res = await api.youtubeQueueAsset(payload);
        }

        syncSourcesState(res);
        populateMetaFromSelectedSource();
        setBanner('ok', res.message);
    } catch (err) {
        setBanner('err', err instanceof Error ? err.message : extractApiError(err).message);
    } finally {
        busy.value = null;
    }
}

async function handleSuggestSeoAi(): Promise<void> {
    if (!currentSingleAssetUuid.value) {
        setBanner('err', 'Pilih video terlebih dahulu.');
        return;
    }
    busy.value = 'suggest-seo';
    try {
        const res = await api.youtubeSuggestSeo(currentSingleAssetUuid.value);
        if (res.ready_sources) {
            readySources.value = res.ready_sources as unknown as ReadySources;
        }
        customTitle.value = res.seo.title || '';
        customDescription.value = res.seo.description || '';
        customTagsText.value = (res.seo.tags ?? []).join(', ');
        if (res.seo.playlist_title) {
            customPlaylistTitle.value = res.seo.playlist_title;
        }
        setBanner('ok', res.message);
    } catch (err) {
        setBanner('err', extractApiError(err).message);
    } finally {
        busy.value = null;
    }
}

async function handleDispatchNow(): Promise<void> {
    busy.value = 'dispatch';
    try {
        const res = await api.youtubeDispatchNow();
        syncSourcesState(res);
        setBanner('ok', res.message);
    } catch (err) {
        setBanner('err', extractApiError(err).message);
    } finally {
        busy.value = null;
    }
}

async function handleRetry(uuid: string): Promise<void> {
    busy.value = uuid;
    try {
        const res = await api.youtubeRetryJob(uuid);
        syncSourcesState(res);
        setBanner('ok', res.message);
    } catch (err) {
        setBanner('err', extractApiError(err).message);
    } finally {
        busy.value = null;
    }
}

async function handleCancel(uuid: string): Promise<void> {
    busy.value = uuid;
    try {
        const res = await api.youtubeCancelJob(uuid);
        syncSourcesState(res);
        setBanner('ok', res.message);
    } catch (err) {
        setBanner('err', extractApiError(err).message);
    } finally {
        busy.value = null;
    }
}

async function handleDelete(uuid: string): Promise<void> {
    busy.value = uuid;
    try {
        const res = await api.youtubeDeleteJob(uuid);
        syncSourcesState(res);
    } catch (err) {
        setBanner('err', extractApiError(err).message);
    } finally {
        busy.value = null;
    }
}

function statusPill(status: string): string {
    switch (status) {
        case 'completed':
            return 'border-emerald-500/40 bg-emerald-500/15 text-emerald-300';
        case 'uploading':
            return 'border-amber-400/40 bg-amber-400/15 text-amber-300';
        case 'failed':
            return 'border-rose-500/40 bg-rose-500/15 text-rose-300';
        case 'cancelled':
            return 'border-slate-700 bg-slate-800 text-slate-400';
        default:
            return 'border-sky-500/40 bg-sky-500/15 text-sky-300';
    }
}

onMounted(() => {
    pollTimer = window.setInterval(() => {
        if (hasUploading.value) {
            void refreshJobs();
        }
    }, 5000);
});

onBeforeUnmount(() => {
    if (pollTimer !== null) clearInterval(pollTimer);
});
</script>

<template>
    <Head title="YouTube Multi-Channel Auto-Publisher" />
    <AppLayout>
        <div class="mb-5 flex flex-wrap items-start justify-between gap-4">
            <div>
                <Link href="/autopilot" class="text-xs text-amber-300 hover:underline">← Buka Autopilot</Link>
                <h1 class="mt-1 text-xl font-bold text-slate-100">📺 YouTube Multi-Channel Auto-Publisher</h1>
                <p class="mt-0.5 text-xs text-slate-400">
                    Hubungkan banyak channel YouTube (Channel Cerita, Channel Musik, Murotal, dsb.) lalu jadwalkan upload MP4 + Thumbnail + SEO + Playlist secara otomatis dengan pola waktu acak (anti-robot).
                </p>
            </div>
            <button
                v-if="is_admin"
                type="button"
                class="rounded-xl border border-slate-700 bg-slate-900 px-3 py-2 text-xs font-semibold text-sky-300 hover:bg-slate-800"
                @click="showSetupGuide = !showSetupGuide"
            >
                {{ showSetupGuide ? 'Tutup Panduan Admin API' : '📖 Panduan Google Cloud (Admin)' }}
            </button>
        </div>

        <div v-if="flashSuccess" class="mb-4 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-xs text-emerald-300">
            {{ flashSuccess }}
        </div>
        <div v-if="flashError" class="mb-4 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-xs text-rose-300">
            {{ flashError }}
        </div>
        <div
            v-if="banner"
            class="mb-4 rounded-xl border p-3 text-xs"
            :class="banner.type === 'ok' ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' : 'border-rose-500/30 bg-rose-500/10 text-rose-300'"
        >
            {{ banner.text }}
        </div>

        <!-- Panduan Aktifkan YouTube Data API v3 (Khusus Admin) -->
        <section v-if="is_admin && showSetupGuide" class="mb-6 rounded-2xl border border-sky-500/30 bg-slate-900/90 p-5 text-xs">
            <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-sm font-bold text-sky-300">📖 Cara Mengaktifkan YouTube Data API v3 di Google Cloud Console</h2>
                <span class="rounded-full bg-amber-400/15 px-2.5 py-0.5 text-[11px] font-semibold text-amber-300">
                    Pakai Project Google OAuth yang Sudah Ada
                </span>
            </div>

            <div class="grid gap-4 lg:grid-cols-2">
                <ol class="list-inside list-decimal space-y-2 text-slate-300">
                    <li>
                        Buka
                        <a
                            href="https://console.cloud.google.com/apis/library/youtube.googleapis.com"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="font-semibold text-sky-300 underline"
                        >
                            YouTube Data API v3 Library ↗
                        </a>
                        (pastikan project atas sudah dipilih) → klik tombol biru <strong>Enable / Aktifkan</strong>.
                    </li>
                    <li>
                        Buka
                        <a
                            href="https://console.cloud.google.com/apis/credentials"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="font-semibold text-sky-300 underline"
                        >
                            Google Cloud Credentials ↗
                        </a>
                        → klik Client ID Web Application Anda → di bagian <strong>Authorized redirect URIs</strong>, klik <strong>+ ADD URI</strong> lalu tempel URL Redirect YouTube di samping.
                    </li>
                    <li>
                        Buka
                        <a
                            href="https://console.cloud.google.com/apis/credentials/consent"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="font-semibold text-sky-300 underline"
                        >
                            OAuth Consent Screen → Audience ↗
                        </a>
                        → jika status masih <em>Testing</em>, tambahkan semua email Gmail pemilik Channel YouTube ke daftar <strong>Test users</strong>.
                    </li>
                    <li>
                        Klik <strong>Hubungkan Channel YouTube Baru</strong> di bawah, pilih akun Google &amp; centang semua izin YouTube.
                    </li>
                </ol>

                <div class="space-y-3 rounded-xl border border-slate-800 bg-slate-950/80 p-3.5">
                    <div>
                        <span class="mb-1 block font-semibold text-slate-400">Authorized Redirect URI untuk YouTube:</span>
                        <div class="flex gap-2">
                            <input
                                :value="youtube_redirect_uri"
                                readonly
                                class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 font-mono text-[11px] text-amber-300"
                            />
                            <button
                                type="button"
                                class="shrink-0 rounded-lg border border-slate-700 bg-slate-800 px-3 py-1.5 font-semibold text-slate-200 hover:bg-slate-700"
                                @click="copyRedirect"
                            >
                                {{ copiedRedirect ? 'Disalin ✓' : '📋 Copy' }}
                            </button>
                        </div>
                    </div>
                    <div class="rounded-lg border border-amber-400/20 bg-amber-400/5 p-2.5 text-[11px] leading-relaxed text-slate-300">
                        <strong class="text-amber-300">Catatan Resmi Google:</strong>
                        Kuota bawaan YouTube Data API adalah <strong>10.000 unit/hari</strong> (±6 upload video/hari per GCP project). Sebelum aplikasi lolos verifikasi/audit Google API, video otomatis berstatus <strong>Private Draft</strong> di YouTube Studio dengan Thumbnail, Judul, Deskripsi &amp; Tag sudah terpasang.
                    </div>
                </div>
            </div>
        </section>

        <!-- SECTION 1: Channel Terhubung -->
        <section class="mb-6 rounded-2xl border border-slate-800 bg-slate-900/80 p-5 text-xs">
            <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-sm font-bold text-slate-100">1. Channel YouTube Terhubung ({{ channels.length }})</h2>
                    <p class="text-[11px] text-slate-400">Tidak perlu API key — cukup klik Hubungkan Channel YouTube &amp; izinkan akses Google. Beri label kategori agar Cerita &amp; Musik tidak tertukar.</p>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <select v-model="connectCategory" class="rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-2 text-slate-200">
                        <option value="cerita">Label: Channel Cerita AI</option>
                        <option value="musik">Label: Channel Musik / Album</option>
                        <option value="murotal">Label: Channel Murotal / Islami</option>
                        <option value="edukasi">Label: Channel Edukasi</option>
                        <option value="umum">Label: Umum</option>
                    </select>
                    <a
                        :href="`/auth/youtube/redirect?category=${connectCategory}`"
                        class="rounded-xl bg-rose-500 px-4 py-2 font-bold text-white hover:bg-rose-400"
                    >
                        + Hubungkan Channel YouTube Baru
                    </a>
                    <button
                        type="button"
                        :disabled="busy === 'connect-link'"
                        class="rounded-xl border border-sky-500/40 bg-sky-500/15 px-3 py-2 font-semibold text-sky-200 hover:bg-sky-500/25 disabled:opacity-50"
                        @click="handleCreateConnectLink('platform')"
                    >
                        {{ copiedConnectLink ? '✓ Link Tersalin (Buka di Browser Lain)' : '🔗 Salin Link untuk Profil/Browser Lain' }}
                    </button>
                </div>
            </div>

            <div v-if="connectLinkUrl" class="mb-4 flex flex-wrap items-center gap-2 rounded-xl border border-sky-500/35 bg-sky-950/25 p-3">
                <span class="font-semibold text-sky-200">Link Otorisasi Lintas Browser/Profil (berlaku 20 menit):</span>
                <input :value="connectLinkUrl" readonly class="min-w-0 flex-1 rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1 font-mono text-[11px] text-amber-300" />
                <button
                    type="button"
                    class="rounded-lg bg-sky-400 px-3 py-1 font-bold text-slate-950 hover:bg-sky-300"
                    @click="navigator.clipboard.writeText(connectLinkUrl)"
                >
                    📋 Copy
                </button>
            </div>

            <div v-if="channels.length === 0" class="rounded-xl border border-dashed border-slate-700 p-6 text-center text-slate-400">
                Belum ada channel YouTube terhubung. Pilih label di kanan atas lalu klik <strong>+ Hubungkan Channel YouTube Baru</strong>.
            </div>

            <div v-else class="grid gap-4 md:grid-cols-2">
                <div
                    v-for="ch in channels"
                    :key="ch.uuid"
                    class="space-y-3 rounded-xl border border-slate-800 bg-slate-950/80 p-4"
                >
                    <div class="flex items-start justify-between gap-3">
                        <div class="flex items-center gap-3">
                            <img
                                v-if="ch.thumbnail_url"
                                :src="ch.thumbnail_url"
                                alt=""
                                class="h-11 w-11 rounded-full border border-slate-700 object-cover"
                            />
                            <div>
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <h3 class="text-sm font-bold text-slate-100">{{ ch.channel_title }}</h3>
                                    <span class="rounded-full bg-amber-400/15 px-2 py-0.5 text-[10px] font-bold uppercase text-amber-300">
                                        {{ ch.category_tag }}
                                    </span>
                                    <span
                                        class="rounded-full px-2 py-0.5 text-[10px] font-semibold"
                                        :class="ch.oauth_source === 'custom' ? 'bg-violet-500/20 text-violet-200' : 'bg-slate-800 text-slate-300'"
                                    >
                                        {{ ch.oauth_source === 'custom' ? 'API Pribadi' : 'OAuth Platform' }}
                                    </span>
                                </div>
                                <p class="text-[11px] text-slate-400">
                                    {{ ch.channel_handle || ch.channel_id }} • {{ ch.google_email }}
                                </p>
                                <p class="mt-0.5 text-[10px] text-slate-500">
                                    Upload 24 jam terakhir: <strong>{{ ch.uploaded_last_24h }}/{{ ch.daily_upload_limit }}</strong> • Antrean: {{ ch.queued_count }}
                                </p>
                            </div>
                        </div>

                        <button
                            type="button"
                            :disabled="busy === `del-${ch.uuid}`"
                            class="rounded-lg border border-rose-500/40 px-2.5 py-1 text-[11px] text-rose-300 hover:bg-rose-500/10"
                            @click="handleDisconnectChannel(ch)"
                        >
                            Putus
                        </button>
                    </div>

                    <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                        <label>
                            <span class="mb-0.5 block text-[10px] text-slate-400">Kategori Channel</span>
                            <select v-model="ch.category_tag" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1 text-[11px] text-slate-200">
                                <option value="cerita">Cerita AI</option>
                                <option value="musik">Musik / Album</option>
                                <option value="murotal">Murotal</option>
                                <option value="edukasi">Edukasi</option>
                                <option value="umum">Umum</option>
                            </select>
                        </label>
                        <label>
                            <span class="mb-0.5 block text-[10px] text-slate-400">Privasi Default</span>
                            <select v-model="ch.default_privacy" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1 text-[11px] text-slate-200">
                                <option value="private">Private (Aman)</option>
                                <option value="unlisted">Unlisted</option>
                                <option value="public">Public</option>
                            </select>
                        </label>
                        <label>
                            <span class="mb-0.5 block text-[10px] text-slate-400">Max Upload / Hari</span>
                            <input v-model.number="ch.daily_upload_limit" type="number" min="1" max="20" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1 text-[11px] text-slate-200" />
                        </label>
                        <label>
                            <span class="mb-0.5 block text-[10px] text-slate-400">Jeda Min (Menit)</span>
                            <input v-model.number="ch.min_gap_minutes" type="number" min="15" max="1440" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1 text-[11px] text-slate-200" />
                        </label>
                    </div>

                    <div class="flex items-center justify-between gap-2">
                        <span v-if="ch.last_error" class="truncate text-[10px] text-rose-300">Error terakhir: {{ ch.last_error }}</span>
                        <span v-else class="text-[10px] text-slate-500">Terakhir upload: {{ ch.last_uploaded_at || 'Belum pernah' }}</span>
                        <button
                            type="button"
                            :disabled="busy === `ch-${ch.uuid}`"
                            class="rounded-lg bg-slate-800 px-3 py-1 font-semibold text-amber-300 hover:bg-slate-700"
                            @click="handleSaveChannel(ch)"
                        >
                            Simpan Aturan Channel
                        </button>
                    </div>
                </div>
            </div>

            <!-- Opsional: Mode Lanjutan BYOK (Kuota Google Cloud Pribadi per User) -->
            <div class="mt-4 rounded-xl border border-slate-800 bg-slate-950/70 p-3.5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <button
                        type="button"
                        class="text-left font-semibold text-violet-300 hover:underline"
                        @click="showCustomOauthPanel = !showCustomOauthPanel"
                    >
                        ⚙️ {{ showCustomOauthPanel ? 'Tutup' : 'Buka' }} Mode Lanjutan (Opsional): Pakai Kuota Google Cloud Pribadi
                    </button>
                    <span class="text-[11px] text-slate-400">
                        {{ customOauth.configured ? `Aktif: ${customOauth.label}` : 'Standar memakai OAuth Platform' }}
                    </span>
                </div>

                <div v-if="showCustomOauthPanel" class="mt-3 space-y-3 border-t border-slate-800 pt-3">
                    <p class="text-[11px] leading-relaxed text-slate-400">
                        <strong>Opsional khusus agensi / upload massal:</strong> user biasa cukup pakai tombol <em>+ Hubungkan Channel YouTube Baru</em> di atas tanpa perlu API sendiri. Namun jika Anda ingin kuota upload mandiri <strong>10.000 unit/hari</strong> terpisah dari user lain, masukkan Client ID &amp; Secret project Google Cloud Anda di sini (aktifkan <em>YouTube Data API v3</em> dan tempel Redirect URI: <code class="text-amber-300">{{ youtube_redirect_uri }}</code>).
                    </p>

                    <div class="grid gap-2.5 sm:grid-cols-3">
                        <label>
                            <span class="mb-1 block text-[11px] text-slate-400">Label OAuth Pribadi</span>
                            <input v-model="customLabel" type="text" placeholder="Project Agensi Saya" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-slate-100" />
                        </label>
                        <label>
                            <span class="mb-1 block text-[11px] text-slate-400">Client ID Pribadi</span>
                            <input v-model="customClientId" type="text" placeholder="xxx.apps.googleusercontent.com" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 font-mono text-[11px] text-slate-100" />
                        </label>
                        <label>
                            <span class="mb-1 block text-[11px] text-slate-400">Client Secret {{ customOauth.configured ? `(${customOauth.client_secret_hint})` : '' }}</span>
                            <input v-model="customClientSecret" type="password" placeholder="GOCSPX-..." class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 font-mono text-[11px] text-slate-100" />
                        </label>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            :disabled="busy === 'save-custom-oauth'"
                            class="rounded-lg bg-violet-500 px-3.5 py-1.5 font-bold text-white hover:bg-violet-400 disabled:opacity-50"
                            @click="handleSaveCustomOauth"
                        >
                            💾 Simpan API Pribadi
                        </button>
                        <a
                            v-if="customOauth.configured"
                            :href="`/auth/youtube/redirect?mode=custom&category=${connectCategory}`"
                            class="rounded-lg bg-rose-500 px-3.5 py-1.5 font-bold text-white hover:bg-rose-400"
                        >
                            + Hubungkan Channel via API Pribadi
                        </a>
                        <button
                            type="button"
                            class="rounded-lg border border-slate-700 px-3 py-1.5 text-slate-300 hover:bg-slate-800"
                            @click="copyRedirect"
                        >
                            {{ copiedRedirect ? 'Redirect URI Disalin ✓' : '📋 Copy Redirect URI' }}
                        </button>
                        <button
                            v-if="customOauth.configured"
                            type="button"
                            :disabled="busy === 'clear-custom-oauth'"
                            class="rounded-lg border border-rose-500/40 px-3 py-1.5 text-rose-300 hover:bg-rose-500/10"
                            @click="handleClearCustomOauth"
                        >
                            Hapus API Pribadi
                        </button>
                    </div>
                </div>
            </div>
        </section>

        <!-- SECTION 2 & 3 -->
        <div class="grid gap-6 lg:grid-cols-12">
            <!-- Jadwalkan Upload Baru -->
            <section class="space-y-4 rounded-2xl border border-slate-800 bg-slate-900/80 p-5 text-xs lg:col-span-5">
                <h2 class="text-sm font-bold text-amber-300">2. Jadwalkan / Kirim Video ke YouTube</h2>

                <div class="grid grid-cols-2 gap-1.5 sm:grid-cols-4">
                    <button
                        type="button"
                        class="rounded-lg border px-2 py-1.5 font-semibold"
                        :class="sourceTab === 'album' ? 'border-amber-400 bg-amber-400/15 text-amber-300' : 'border-slate-700 bg-slate-950 text-slate-300'"
                        @click="sourceTab = 'album'"
                    >
                        💿 Album
                    </button>
                    <button
                        type="button"
                        class="rounded-lg border px-2 py-1.5 font-semibold"
                        :class="sourceTab === 'autopilot' ? 'border-amber-400 bg-amber-400/15 text-amber-300' : 'border-slate-700 bg-slate-950 text-slate-300'"
                        @click="sourceTab = 'autopilot'"
                    >
                        🗓 Cerita
                    </button>
                    <button
                        type="button"
                        class="rounded-lg border px-2 py-1.5 font-semibold"
                        :class="sourceTab === 'loop' ? 'border-amber-400 bg-amber-400/15 text-amber-300' : 'border-slate-700 bg-slate-950 text-slate-300'"
                        @click="sourceTab = 'loop'"
                    >
                        🔁 Looping
                    </button>
                    <button
                        type="button"
                        class="rounded-lg border px-2 py-1.5 font-semibold"
                        :class="sourceTab === 'asset' ? 'border-amber-400 bg-amber-400/15 text-amber-300' : 'border-slate-700 bg-slate-950 text-slate-300'"
                        @click="sourceTab = 'asset'"
                    >
                        🎬 MP4 Lain
                    </button>
                </div>

                <div v-if="channels.length === 0" class="rounded-xl border border-slate-800 bg-slate-950 p-4 text-center text-slate-400">
                    Hubungkan minimal 1 channel YouTube dulu di atas.
                </div>

                <!-- Tab Album & Multi-Channel Round Robin -->
                <div v-else-if="sourceTab === 'album'" class="space-y-3">
                    <label class="block">
                        <span class="mb-1 block text-slate-400">Pilih Album Musik (Sudah ada MP4)</span>
                        <select v-model="selectedAlbumUuid" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-2 text-slate-100">
                            <option v-if="readySources.albums.length === 0" value="">Belum ada Album dengan MP4 siap</option>
                            <option
                                v-for="alb in readySources.albums"
                                :key="alb.uuid"
                                :value="alb.uuid"
                                :disabled="alb.already_uploaded"
                            >
                                {{ alb.already_uploaded ? '✓ [Sudah Di-Upload] ' : '' }}{{ alb.title }} ({{ alb.has_full_album ? 'Full Album + ' : '' }}{{ alb.ready_tracks_count }} MV Siap)
                            </option>
                        </select>
                    </label>

                    <div>
                        <span class="mb-1 block text-slate-400">Pilih Channel Tujuan (Pilih &gt;1 untuk Distribusi Bergiliran)</span>
                        <div class="space-y-1.5 rounded-xl border border-slate-800 bg-slate-950 p-2.5">
                            <label v-for="ch in channels" :key="ch.uuid" class="flex items-center gap-2 text-slate-200">
                                <input
                                    type="checkbox"
                                    :checked="selectedAlbumChannels.includes(ch.uuid)"
                                    class="accent-amber-400"
                                    @change="toggleAlbumChannel(ch.uuid)"
                                />
                                <span class="font-semibold">{{ ch.channel_title }}</span>
                                <span class="rounded bg-slate-800 px-1.5 py-0.5 text-[10px] text-amber-300">{{ ch.category_tag }}</span>
                            </label>
                        </div>
                    </div>

                    <div class="flex flex-wrap gap-3">
                        <label class="flex items-center gap-1.5">
                            <input v-model="albumIncludeFull" type="checkbox" class="accent-amber-400" />
                            <span>Sertakan Full Album</span>
                        </label>
                        <label class="flex items-center gap-1.5">
                            <input v-model="albumIncludeTracks" type="checkbox" class="accent-amber-400" />
                            <span>Sertakan Semua Single MV</span>
                        </label>
                        <label class="flex items-center gap-1.5">
                            <input v-model="albumCreatePlaylist" type="checkbox" class="accent-amber-400" />
                            <span>Otomatis Masuk Playlist Album</span>
                        </label>
                    </div>

                    <div class="grid grid-cols-2 gap-2.5">
                        <label>
                            <span class="mb-1 block text-slate-400">Mulai Tayang (WIB)</span>
                            <input v-model="albumStartAt" type="datetime-local" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2 py-1.5 text-slate-100" />
                        </label>
                        <label>
                            <span class="mb-1 block text-slate-400">Jarak Antar Video (Jam)</span>
                            <input v-model.number="albumIntervalHours" type="number" min="1" max="168" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2 py-1.5 text-slate-100" />
                        </label>
                        <label>
                            <span class="mb-1 block text-slate-400">Lagu Berturut / Channel</span>
                            <input v-model.number="albumPerChannelChunk" type="number" min="1" max="10" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2 py-1.5 text-slate-100" />
                        </label>
                        <label>
                            <span class="mb-1 block text-slate-400">Acak Jam Anti-Robot (±Menit)</span>
                            <input v-model.number="albumJitterMinutes" type="number" min="0" max="180" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2 py-1.5 text-slate-100" />
                        </label>
                    </div>

                    <label class="block">
                        <span class="mb-1 block text-slate-400">Privasi Video</span>
                        <select v-model="albumPrivacy" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100">
                            <option value="private">Private / Terjadwal PublishAt</option>
                            <option value="unlisted">Unlisted</option>
                            <option value="public">Public (Butuh OAuth Verified)</option>
                        </select>
                    </label>

                    <button
                        type="button"
                        :disabled="busy === 'queue-album' || !selectedAlbumUuid"
                        class="w-full rounded-xl bg-amber-400 px-4 py-2.5 font-extrabold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                        @click="handleQueueAlbum"
                    >
                        {{ busy === 'queue-album' ? 'Menjadwalkan...' : '📺 Jadwalkan Album & MV ke YouTube' }}
                    </button>
                </div>

                <!-- Tab Single Video (Autopilot / Loop / MP4 Asset) -->
                <div v-else class="space-y-3">
                    <label v-if="sourceTab === 'autopilot'" class="block">
                        <span class="mb-1 block text-slate-400">Pilih Hasil Autopilot (Cerita / Video AI)</span>
                        <select v-model="selectedAutopilotUuid" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-2 text-slate-100">
                            <option v-if="readySources.autopilot_items.length === 0" value="">Belum ada render Autopilot MP4</option>
                            <option
                                v-for="ap in readySources.autopilot_items"
                                :key="ap.uuid"
                                :value="ap.uuid"
                                :disabled="ap.already_uploaded"
                            >
                                {{ ap.already_uploaded ? '✓ [Sudah Masuk YouTube] ' : '' }}[{{ ap.type.toUpperCase() }}] {{ ap.title }}{{ ap.created_at ? ` • ${ap.created_at}` : '' }}
                            </option>
                        </select>
                    </label>

                    <label v-else-if="sourceTab === 'loop'" class="block">
                        <span class="mb-1 block text-slate-400">Pilih Video Looping Relaksasi</span>
                        <select v-model="selectedLoopUuid" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-2 text-slate-100">
                            <option v-if="readySources.loop_jobs.length === 0" value="">Belum ada Looping MP4 selesai</option>
                            <option
                                v-for="lp in readySources.loop_jobs"
                                :key="lp.uuid"
                                :value="lp.uuid"
                                :disabled="lp.already_uploaded"
                            >
                                {{ lp.already_uploaded ? '✓ [Sudah Masuk YouTube] ' : '' }}{{ lp.title }} ({{ Math.round(lp.duration_minutes / 60) }} Jam)
                            </option>
                        </select>
                    </label>

                    <div v-else class="space-y-2">
                        <label class="block">
                            <span class="mb-1 block text-slate-400">Pilih File Render MP4 Studio</span>
                            <select v-model="selectedAssetUuid" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-2 text-slate-100">
                                <option v-if="readySources.video_assets.length === 0" value="">Belum ada berkas MP4</option>
                                <option
                                    v-for="va in readySources.video_assets"
                                    :key="va.uuid"
                                    :value="va.uuid"
                                    :disabled="va.already_uploaded"
                                >
                                    {{ va.already_uploaded ? '✓ [Sudah Masuk YouTube] ' : '' }}{{ va.title }} ({{ va.size_mb }} MB{{ va.created_at ? ` • ${va.created_at}` : '' }})
                                </option>
                            </select>
                        </label>
                        <video
                            v-if="selectedAssetObj?.url && !selectedAssetObj.already_uploaded"
                            :src="selectedAssetObj.url"
                            controls
                            class="max-h-40 w-full rounded-lg border border-slate-800 bg-black"
                        />
                    </div>

                    <p v-if="selectedSingleIsBlocked && (sourceTab === 'autopilot' ? readySources.autopilot_items.length : sourceTab === 'loop' ? readySources.loop_jobs.length : readySources.video_assets.length) > 0" class="rounded-lg border border-emerald-500/30 bg-emerald-500/10 px-2.5 py-1.5 text-[11px] text-emerald-300">
                        ✓ Semua video di tab ini sudah pernah di-upload atau sedang dalam antrean YouTube (terkunci agar tidak ter-upload ganda).
                    </p>

                    <label class="block">
                        <span class="mb-1 block text-slate-400">Target Channel YouTube</span>
                        <select v-model="singleChannelUuid" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-2 text-slate-100">
                            <option v-for="ch in channels" :key="ch.uuid" :value="ch.uuid">
                                {{ ch.channel_title }} ({{ ch.category_tag }})
                            </option>
                        </select>
                    </label>

                    <div class="space-y-2.5 rounded-xl border border-slate-800 bg-slate-950/70 p-3">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="font-semibold text-amber-300">✨ Metadata SEO YouTube (Terisi Otomatis)</span>
                            <button
                                v-if="currentSingleAssetUuid"
                                type="button"
                                :disabled="busy === 'suggest-seo'"
                                class="rounded-lg border border-sky-500/40 bg-sky-500/15 px-2.5 py-1 text-[11px] font-semibold text-sky-200 hover:bg-sky-500/25 disabled:opacity-50"
                                @click="handleSuggestSeoAi"
                            >
                                {{ busy === 'suggest-seo' ? 'Menyusun SEO AI...' : '🤖 Optimalkan SEO dengan AI' }}
                            </button>
                        </div>

                        <label class="block">
                            <span class="mb-1 block text-slate-400">Judul Video YouTube</span>
                            <input
                                v-model="customTitle"
                                type="text"
                                maxlength="100"
                                placeholder="Otomatis dari SEO proyek"
                                class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100"
                            />
                        </label>

                        <label class="block">
                            <span class="mb-1 block text-slate-400">Deskripsi Video (+ Lirik / Chapter / Hashtag)</span>
                            <textarea
                                v-model="customDescription"
                                rows="4"
                                maxlength="5000"
                                placeholder="Deskripsi video otomatis..."
                                class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-[11px] text-slate-100"
                            />
                        </label>

                        <label class="block">
                            <span class="mb-1 block text-slate-400">Tag YouTube (pisahkan dengan koma)</span>
                            <input
                                v-model="customTagsText"
                                type="text"
                                placeholder="musik relaksasi, cerita hikmah, ..."
                                class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-[11px] text-slate-100"
                            />
                        </label>

                        <label class="block">
                            <span class="mb-1 block text-slate-400">Playlist (Opsional)</span>
                            <input v-model="customPlaylistTitle" type="text" maxlength="140" placeholder="Misal: Nama Album / Seri Cerita" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100" />
                        </label>
                    </div>

                    <div class="grid grid-cols-2 gap-2.5">
                        <label>
                            <span class="mb-1 block text-slate-400">Jadwal Tayang (Kosong = Upload Sekarang)</span>
                            <input v-model="singlePublishAt" type="datetime-local" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2 py-1.5 text-slate-100" />
                        </label>
                        <label>
                            <span class="mb-1 block text-slate-400">Privasi Video</span>
                            <select v-model="singlePrivacy" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2 py-1.5 text-slate-100">
                                <option value="private">Private / PublishAt</option>
                                <option value="unlisted">Unlisted</option>
                                <option value="public">Public</option>
                            </select>
                        </label>
                    </div>

                    <button
                        type="button"
                        :disabled="busy === 'queue-single' || selectedSingleIsBlocked"
                        class="w-full rounded-xl bg-emerald-500 px-4 py-2.5 font-extrabold text-slate-950 hover:bg-emerald-400 disabled:opacity-50"
                        @click="handleQueueSingle"
                    >
                        {{ busy === 'queue-single' ? 'Mengantrekan...' : '🚀 Masukkan Antrean Upload YouTube' }}
                    </button>
                </div>
            </section>

            <!-- Antrean & Riwayat Upload -->
            <section class="space-y-4 rounded-2xl border border-slate-800 bg-slate-900/80 p-5 text-xs lg:col-span-7">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-sm font-bold text-slate-100">3. Antrean &amp; Riwayat Upload YouTube ({{ jobs.length }})</h2>
                    <button
                        type="button"
                        :disabled="busy === 'dispatch'"
                        class="rounded-xl border border-emerald-500/40 bg-emerald-500/15 px-3 py-1.5 font-bold text-emerald-300 hover:bg-emerald-500/25 disabled:opacity-50"
                        @click="handleDispatchNow"
                    >
                        {{ busy === 'dispatch' ? 'Memeriksa...' : '⚡ Jalankan Upload Jatuh Tempo' }}
                    </button>
                </div>

                <div v-if="jobs.length === 0" class="rounded-xl border border-dashed border-slate-700 p-8 text-center text-slate-400">
                    Belum ada antrean upload YouTube. Jadwalkan Album, Video Cerita Autopilot, atau Video Looping di panel kiri.
                </div>

                <div v-else class="space-y-3">
                    <div
                        v-for="job in jobs"
                        :key="job.uuid"
                        class="space-y-2 rounded-xl border border-slate-800 bg-slate-950/80 p-3.5"
                    >
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span class="rounded bg-slate-800 px-1.5 py-0.5 text-[10px] font-bold uppercase text-amber-300">
                                        {{ job.source_type.replace('_', ' ') }}
                                    </span>
                                    <span v-if="job.channel" class="rounded bg-rose-500/15 px-2 py-0.5 text-[10px] font-semibold text-rose-200">
                                        📺 {{ job.channel.title }} ({{ job.channel.category_tag }})
                                    </span>
                                    <span v-if="job.playlist_title" class="rounded bg-violet-500/15 px-2 py-0.5 text-[10px] text-violet-200">
                                        📁 Playlist: {{ job.playlist_title }}
                                    </span>
                                </div>
                                <h3 class="mt-1 font-bold text-slate-100">{{ job.title }}</h3>
                                <p class="text-[11px] text-slate-400">
                                    Upload Trigger: <strong>{{ job.upload_trigger_at }}</strong>
                                    <span v-if="job.publish_at"> • Tayang YouTube: <strong class="text-sky-300">{{ job.publish_at }}</strong></span>
                                </p>
                            </div>

                            <span class="rounded-full border px-2.5 py-0.5 text-[11px] font-semibold" :class="statusPill(job.status)">
                                {{ job.status === 'uploading' ? `Uploading ${job.progress}%` : job.status }}
                            </span>
                        </div>

                        <div v-if="job.status === 'uploading'" class="h-1.5 w-full overflow-hidden rounded-full bg-slate-800">
                            <div class="h-full bg-amber-400 transition-all" :style="{ width: `${job.progress}%` }" />
                        </div>

                        <p v-if="job.error_message" class="rounded-lg border border-amber-500/30 bg-amber-500/10 p-2 text-[11px] text-amber-200">
                            {{ job.error_message }}
                        </p>

                        <div class="flex flex-wrap items-center gap-2 pt-0.5 text-[11px]">
                            <a
                                v-if="job.youtube_url"
                                :href="job.youtube_url"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="rounded-lg bg-rose-500 px-3 py-1 font-bold text-white hover:bg-rose-400"
                            >
                                ▶ Buka Video di YouTube ({{ job.effective_privacy || job.privacy_status }}) ↗
                            </a>
                            <button
                                v-if="job.status === 'failed' || job.status === 'queued'"
                                type="button"
                                :disabled="busy === job.uuid"
                                class="rounded-lg bg-amber-400 px-3 py-1 font-bold text-slate-950 hover:bg-amber-300"
                                @click="handleRetry(job.uuid)"
                            >
                                {{ job.status === 'failed' ? '🔁 Upload Ulang' : '🚀 Upload Sekarang' }}
                            </button>
                            <button
                                v-if="job.status === 'queued'"
                                type="button"
                                :disabled="busy === job.uuid"
                                class="rounded-lg border border-slate-700 px-2.5 py-1 text-slate-300 hover:border-rose-400"
                                @click="handleCancel(job.uuid)"
                            >
                                Batalkan
                            </button>
                            <button
                                v-if="job.status !== 'uploading'"
                                type="button"
                                :disabled="busy === job.uuid"
                                class="rounded-lg border border-rose-500/30 px-2.5 py-1 text-rose-300 hover:bg-rose-500/10"
                                @click="handleDelete(job.uuid)"
                            >
                                Hapus
                            </button>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
