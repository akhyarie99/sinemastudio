<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import MotionStyleThumbnail from '@/Components/Motion/MotionStyleThumbnail.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import { api, extractApiError } from '@/lib/api';
import { downloadFileFromUrl, safeFilename } from '@/lib/download';
import { useAuthStore } from '@/stores/auth';
import { useCatalogStore } from '@/stores/catalog';

interface QaCheckItem {
    key: string;
    label: string;
    ok: boolean;
    detail: string;
}

interface QaReport {
    passed: boolean;
    score: number;
    summary: string;
    needs_manual_browser_render: boolean;
    checks: QaCheckItem[];
}

interface ScheduleItemDto {
    uuid: string;
    position: number;
    scheduled_for: string;
    scheduled_for_iso: string;
    project_type: 'video' | 'voice' | 'motion' | 'visualizer';
    topic: string;
    duration_minutes: number;
    aspect_ratio: string;
    auto_render: boolean;
    use_credit_if_quota_empty: boolean;
    status: string;
    current_step: string | null;
    qa_report: QaReport | null;
    error_message: string | null;
    project_uuid: string | null;
    project_title: string | null;
    project_seo: { title?: string; description?: string; tags?: string[] } | null;
    studio_url: string | null;
    output_url: string | null;
    output_asset_uuid?: string | null;
    output_mime: string | null;
    output_ext: string | null;
    output_is_archived?: boolean;
    output_drive_url?: string | null;
    youtube_job?: {
        uuid: string;
        status: string;
        youtube_url: string | null;
        channel_title: string | null;
        publish_at: string | null;
        error_message: string | null;
    } | null;
    completed_at: string | null;
}

interface YoutubeChannelOption {
    uuid: string;
    channel_title: string;
    channel_handle: string | null;
    category_tag: string;
    default_privacy: 'private' | 'unlisted' | 'public';
    default_category_id: string;
    thumbnail_url: string | null;
}

interface ScheduleDto {
    uuid: string;
    title: string;
    status: string;
    window_days: number;
    auto_render: boolean;
    use_credit_if_quota_empty: boolean;
    aspect_ratio: string;
    language_code: string;
    youtube_channel_uuid?: string | null;
    youtube_channel_title?: string | null;
    youtube_auto_publish?: boolean;
    items: ScheduleItemDto[];
}

interface DraftRow {
    topic: string;
    project_type: 'video' | 'voice' | 'motion' | 'visualizer';
    auto_render: boolean;
}

const props = defineProps<{
    schedules: ScheduleDto[];
    youtube_channels?: YoutubeChannelOption[];
    free_renders_left: number;
    ffmpeg_available: boolean;
}>();

const authStore = useAuthStore();
const catalogStore = useCatalogStore();

const schedules = ref<ScheduleDto[]>(props.schedules);
const ytChannels = ref<YoutubeChannelOption[]>(props.youtube_channels ?? []);
const freeLeft = ref<number>(props.free_renders_left);
const busy = ref<string | null>(null);
const bannerMsg = ref<{ type: 'ok' | 'err'; text: string } | null>(null);

// Form states
const todayLocal = new Date();
const localYmd = `${todayLocal.getFullYear()}-${String(todayLocal.getMonth() + 1).padStart(2, '0')}-${String(todayLocal.getDate()).padStart(2, '0')}`;
const title = ref('Jadwal Konten Mingguan');
const windowDays = ref<number>(7);
const startDate = ref(localYmd);
const dailyTime = ref('08:00');
const projectType = ref<'video' | 'voice' | 'motion' | 'visualizer'>('video');
const durationMinutes = ref<number>(1);
const aspectRatio = ref<'16:9' | '9:16' | '1:1' | '4:5'>('9:16');
const languageCode = ref('id');
const nicheId = ref<number | null>(null);
const visualStyleId = ref<number | null>(null);
const motionStyleId = ref<number | null>(null);
const voiceId = ref<number | null>(null);
const tone = ref('');
const autoRender = ref(false);
const useCreditIfQuotaEmpty = ref(false);
const startNow = ref(true);

const youtubeAutoPublish = ref(false);
const youtubeChannelUuid = ref<string>(props.youtube_channels?.[0]?.uuid ?? '');
const youtubePrivacy = ref<'private' | 'unlisted' | 'public'>('private');
const youtubeJitterMinutes = ref<number>(25);
const quickYtChannelUuid = ref<string>(props.youtube_channels?.[0]?.uuid ?? '');

const baseTheme = ref('');
const draftRows = ref<DraftRow[]>(
    Array.from({ length: 7 }, (_, i) => ({
        topic: `Konten Harian Hari ke-${i + 1}`,
        project_type: 'video',
        auto_render: false,
    })),
);

const expandedQaUuid = ref<string | null>(null);
const copiedItemUuid = ref<string | null>(null);

const niches = computed(() => catalogStore.catalog?.niches ?? []);
const visualStyles = computed(() => catalogStore.catalog?.visual_styles ?? []);
const motionStyles = computed(() => catalogStore.catalog?.motion_styles ?? []);
const selectedMotionStyle = computed(() => motionStyles.value.find((m) => m.id === motionStyleId.value) ?? null);
const voices = computed(() => catalogStore.catalog?.voices ?? []);
const languages = computed(() => catalogStore.catalog?.languages ?? []);

const hasActiveProcessing = computed(() =>
    schedules.value.some((s) =>
        s.items.some((i) => ['generating', 'qa_checking', 'rendering'].includes(i.status)),
    ),
);

let pollTimer: number | null = null;

function setBanner(type: 'ok' | 'err', text: string): void {
    bannerMsg.value = { type, text };
}

function resizeDraftRows(count: number): void {
    const safe = Math.max(1, Math.min(30, Number(count) || 7));
    windowDays.value = safe;
    const next: DraftRow[] = [];
    for (let i = 0; i < safe; i++) {
        const existing = draftRows.value[i];
        next.push(
            existing ?? {
                topic: baseTheme.value.trim()
                    ? `${baseTheme.value.trim()} (Bagian ${i + 1})`
                    : `Konten Harian Hari ke-${i + 1}`,
                project_type: projectType.value,
                auto_render: autoRender.value,
            },
        );
    }
    draftRows.value = next;
}

function applyDefaultTypeToRows(): void {
    draftRows.value = draftRows.value.map((r) => ({ ...r, project_type: projectType.value }));
}

function applyDefaultAutoRenderToRows(): void {
    draftRows.value = draftRows.value.map((r) => ({ ...r, auto_render: autoRender.value }));
}

async function handleGenerateTopics(): Promise<void> {
    if (!baseTheme.value.trim()) {
        setBanner('err', 'Isi Tema Utama dulu sebelum membuat ide topik otomatis.');
        return;
    }
    busy.value = 'topics';
    bannerMsg.value = null;
    try {
        const { topics } = await api.generateAutopilotTopics(
            baseTheme.value.trim(),
            windowDays.value,
            languageCode.value,
        );
        draftRows.value = topics.map((topic, idx) => ({
            topic,
            project_type: draftRows.value[idx]?.project_type ?? projectType.value,
            auto_render: draftRows.value[idx]?.auto_render ?? autoRender.value,
        }));
        setBanner('ok', `${topics.length} ide topik unik berhasil dibuat AI!`);
    } catch (err) {
        setBanner('err', extractApiError(err).message || 'Gagal membuat ide topik.');
    } finally {
        busy.value = null;
    }
}

async function handleCreateSchedule(): Promise<void> {
    const validRows = draftRows.value.filter((r) => r.topic.trim().length >= 3);
    if (validRows.length === 0) {
        setBanner('err', 'Minimal isi 1 topik konten yang valid.');
        return;
    }
    busy.value = 'create';
    bannerMsg.value = null;
    try {
        const res = await api.createAutopilotSchedule({
            title: title.value.trim() || 'Jadwal Autopilot',
            window_days: windowDays.value,
            start_date: startDate.value,
            daily_time: dailyTime.value,
            project_type: projectType.value,
            duration_minutes: durationMinutes.value,
            aspect_ratio: aspectRatio.value,
            language_code: languageCode.value,
            niche_id: nicheId.value,
            visual_style_id: visualStyleId.value,
            motion_style_id: motionStyleId.value,
            voice_id: voiceId.value,
            tone: tone.value.trim() || null,
            auto_render: autoRender.value,
            use_credit_if_quota_empty: useCreditIfQuotaEmpty.value,
            start_now: startNow.value,
            youtube_channel_uuid: youtubeAutoPublish.value && youtubeChannelUuid.value ? youtubeChannelUuid.value : null,
            youtube_auto_publish: youtubeAutoPublish.value && Boolean(youtubeChannelUuid.value),
            youtube_privacy: youtubePrivacy.value,
            youtube_jitter_minutes: youtubeJitterMinutes.value,
            items: validRows.map((r) => ({
                topic: r.topic.trim(),
                project_type: r.project_type,
                auto_render: r.auto_render,
                use_credit_if_quota_empty: useCreditIfQuotaEmpty.value,
            })),
        });
        schedules.value = [res.schedule as unknown as ScheduleDto, ...schedules.value];
        setBanner('ok', res.message);
    } catch (err) {
        setBanner('err', extractApiError(err).message || 'Gagal menyimpan jadwal.');
    } finally {
        busy.value = null;
    }
}

async function refreshSchedules(): Promise<void> {
    try {
        const res = await api.getAutopilotSchedules();
        schedules.value = res.schedules as unknown as ScheduleDto[];
        freeLeft.value = res.free_renders_left;
        if (authStore.user) {
            authStore.user.credit_balance = res.credit_balance;
        }
    } catch {
        // Silent background poll retry
    }
}

async function handleRunNow(scheduleUuid: string): Promise<void> {
    busy.value = scheduleUuid;
    try {
        const res = await api.runAutopilotNow(scheduleUuid);
        schedules.value = res.schedules as unknown as ScheduleDto[];
        setBanner('ok', 'Antrean autopilot dijalankan berurutan dari item berikutnya.');
    } catch (err) {
        setBanner('err', extractApiError(err).message || 'Gagal menjalankan jadwal.');
    } finally {
        busy.value = null;
    }
}

async function handleQueueItemToYoutube(item: ScheduleItemDto): Promise<void> {
    const chUuid = quickYtChannelUuid.value || ytChannels.value[0]?.uuid || '';
    if (!chUuid) {
        setBanner('err', 'Belum ada channel YouTube terhubung. Hubungkan dulu di halaman YouTube.');
        return;
    }
    busy.value = `yt-${item.uuid}`;
    try {
        const res = await api.youtubeQueueAutopilotItem(item.uuid, {
            channel_uuid: chUuid,
            dispatch_now: true,
        });
        await refreshSchedules();
        setBanner('ok', res.message);
    } catch (err) {
        setBanner('err', extractApiError(err).message);
    } finally {
        busy.value = null;
    }
}

async function handleToggle(scheduleUuid: string): Promise<void> {
    try {
        await api.toggleAutopilotSchedule(scheduleUuid);
        await refreshSchedules();
    } catch (err) {
        setBanner('err', extractApiError(err).message || 'Gagal mengubah status jadwal.');
    }
}

async function handleDelete(scheduleUuid: string): Promise<void> {
    try {
        await api.deleteAutopilotSchedule(scheduleUuid);
        schedules.value = schedules.value.filter((s) => s.uuid !== scheduleUuid);
    } catch (err) {
        setBanner('err', extractApiError(err).message || 'Gagal menghapus jadwal.');
    }
}

async function handleApproveRender(itemUuid: string, allowCredit: boolean): Promise<void> {
    busy.value = itemUuid;
    try {
        const res = await api.approveAutopilotItem(itemUuid, allowCredit);
        schedules.value = res.schedules as unknown as ScheduleDto[];
        setBanner('ok', 'Disetujui! Proses finalisasi / render MP4 dimulai.');
    } catch (err) {
        setBanner('err', extractApiError(err).message || 'Gagal menyetujui item.');
    } finally {
        busy.value = null;
    }
}

async function handleRetry(itemUuid: string): Promise<void> {
    busy.value = itemUuid;
    try {
        const res = await api.retryAutopilotItem(itemUuid);
        schedules.value = res.schedules as unknown as ScheduleDto[];
        setBanner('ok', res.message || 'Item dilanjutkan dari tahap yang belum lengkap.');
    } catch (err) {
        setBanner('err', extractApiError(err).message || 'Gagal melanjutkan item.');
    } finally {
        busy.value = null;
    }
}

async function handleRetryAllFailed(scheduleUuid: string): Promise<void> {
    busy.value = `retry-failed-${scheduleUuid}`;
    try {
        const res = await api.retryFailedAutopilotSchedule(scheduleUuid);
        schedules.value = res.schedules as unknown as ScheduleDto[];
        setBanner('ok', res.message);
    } catch (err) {
        setBanner('err', extractApiError(err).message || 'Gagal melanjutkan antrean gagal.');
    } finally {
        busy.value = null;
    }
}

async function handleCancelItem(itemUuid: string): Promise<void> {
    busy.value = itemUuid;
    try {
        const res = await api.cancelAutopilotItem(itemUuid);
        schedules.value = res.schedules as unknown as ScheduleDto[];
    } catch (err) {
        setBanner('err', extractApiError(err).message || 'Gagal membatalkan item.');
    } finally {
        busy.value = null;
    }
}

async function handleDownloadOutput(item: ScheduleItemDto): Promise<void> {
    if (item.output_is_archived && item.output_drive_url) {
        window.open(item.output_drive_url, '_blank', 'noopener,noreferrer');
        return;
    }
    if (!item.output_url) return;
    busy.value = `dl-${item.uuid}`;
    try {
        const ext = item.output_ext || (item.project_type === 'voice' ? 'wav' : 'mp4');
        await downloadFileFromUrl(item.output_url, `${safeFilename(item.project_title || item.topic)}.${ext}`);
    } catch (err) {
        setBanner('err', err instanceof Error ? err.message : 'Gagal mengunduh file.');
    } finally {
        busy.value = null;
    }
}

async function handleRestoreArchivedItem(assetUuid: string): Promise<void> {
    busy.value = `restore-${assetUuid}`;
    try {
        const res = await api.restoreDriveAsset(assetUuid);
        setBanner('ok', res.message);
        await refreshSchedules();
    } catch (err) {
        setBanner('err', extractApiError(err).message || 'Gagal memulihkan file dari Google Drive.');
    } finally {
        busy.value = null;
    }
}

async function handleCopySeo(item: ScheduleItemDto): Promise<void> {
    const seoTitle = item.project_seo?.title || item.project_title || item.topic;
    const seoDesc = item.project_seo?.description || item.topic;
    const tags = (item.project_seo?.tags ?? ['StudioProduksi']).map((t) => (t.startsWith('#') ? t : `#${t.replace(/\s+/g, '')}`)).join(' ');
    const pack = `${seoTitle}\n\n${seoDesc}\n\n${tags}`;
    try {
        await navigator.clipboard.writeText(pack);
        copiedItemUuid.value = item.uuid;
        setTimeout(() => {
            if (copiedItemUuid.value === item.uuid) copiedItemUuid.value = null;
        }, 2500);
    } catch {
        setBanner('err', 'Browser memblokir salin otomatis.');
    }
}

function statusBadge(status: string): { label: string; cls: string } {
    switch (status) {
        case 'pending':
            return { label: 'Menunggu Jadwal', cls: 'border-slate-700 bg-slate-800/70 text-slate-300' };
        case 'generating':
            return { label: 'Membuat Naskah & Aset', cls: 'border-amber-400/40 bg-amber-400/15 text-amber-300' };
        case 'qa_checking':
            return { label: 'Pengecekan QA', cls: 'border-cyan-400/40 bg-cyan-400/15 text-cyan-300' };
        case 'awaiting_review':
            return { label: 'QA Lolos • Siap Review', cls: 'border-sky-400/40 bg-sky-400/15 text-sky-300' };
        case 'awaiting_quota':
            return { label: 'Menunggu Kuota Render', cls: 'border-orange-400/40 bg-orange-400/15 text-orange-300' };
        case 'rendering':
            return { label: 'Merender MP4 FFmpeg', cls: 'border-purple-400/40 bg-purple-400/15 text-purple-300' };
        case 'ready':
            return { label: 'Siap Download / Upload', cls: 'border-emerald-400/40 bg-emerald-400/15 text-emerald-300' };
        case 'failed':
            return { label: 'Gagal', cls: 'border-rose-500/40 bg-rose-500/15 text-rose-300' };
        default:
            return { label: 'Dibatalkan', cls: 'border-slate-700 bg-slate-900 text-slate-500' };
    }
}

function typeLabel(t: string): string {
    switch (t) {
        case 'voice':
            return 'Studio VO (.WAV)';
        case 'motion':
            return 'Motion Studio';
        case 'visualizer':
            return 'Visualizer Musik';
        default:
            return 'Video AI (FFmpeg MP4)';
    }
}

onMounted(async () => {
    await catalogStore.ensureLoaded();
    if (!nicheId.value && niches.value.length) nicheId.value = niches.value[0].id;
    if (!visualStyleId.value && visualStyles.value.length) visualStyleId.value = visualStyles.value[0].id;
    if (!motionStyleId.value && motionStyles.value.length) motionStyleId.value = motionStyles.value[0].id;
    if (!voiceId.value && voices.value.length) voiceId.value = voices.value[0].id;

    pollTimer = window.setInterval(() => {
        if (hasActiveProcessing.value) {
            void refreshSchedules();
        }
    }, 4500);
});

onBeforeUnmount(() => {
    if (pollTimer !== null) window.clearInterval(pollTimer);
});
</script>

<template>
    <Head title="Jadwal Konten Autopilot (7 / 30 Hari)" />
    <AppLayout>
        <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
            <div>
                <Link href="/dashboard" class="text-xs font-medium text-amber-400 hover:underline">
                    ← Kembali ke Dashboard
                </Link>
                <h1 class="mt-1 text-xl font-bold text-slate-100">
                    🗓 Jadwal Konten Autopilot (1 Minggu / 1 Bulan)
                </h1>
                <p class="mt-0.5 text-xs text-slate-400">
                    Susun antrean konten 7–30 hari. Sistem generate berurutan, cek kualitas (QA) otomatis, render Video AI di server FFmpeg, kirim notifikasi WA/Email, lalu siap download atau salin SEO untuk upload ke YouTube, FB, IG &amp; TikTok.
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2 text-xs">
                <span class="rounded-full border border-emerald-500/30 bg-emerald-500/10 px-3 py-1 font-semibold text-emerald-300">
                    Kuota Render Gratis Hari Ini: {{ freeLeft }}×
                </span>
                <span
                    class="rounded-full border px-3 py-1 font-semibold"
                    :class="ffmpeg_available ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' : 'border-rose-500/30 bg-rose-500/10 text-rose-300'"
                >
                    FFmpeg Server: {{ ffmpeg_available ? 'Aktif' : 'Tidak Terdeteksi' }}
                </span>
            </div>
        </div>

        <div
            v-if="bannerMsg"
            class="mb-4 rounded-xl border px-4 py-2.5 text-xs"
            :class="bannerMsg.type === 'ok' ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' : 'border-rose-500/30 bg-rose-500/10 text-rose-300'"
        >
            {{ bannerMsg.text }}
        </div>

        <div class="grid gap-6 lg:grid-cols-12">
            <!-- Panel Kiri: Builder Jadwal 7 / 30 Hari -->
            <section class="space-y-4 rounded-2xl border border-slate-800 bg-slate-900/80 p-5 lg:col-span-5">
                <h2 class="text-sm font-bold text-amber-300">Buat Jadwal Konten Baru</h2>

                <div class="space-y-3 text-xs">
                    <label class="block">
                        <span class="mb-1 block text-slate-400">Nama Kampanye / Jadwal</span>
                        <input v-model="title" type="text" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100" />
                    </label>

                    <div>
                        <span class="mb-1 block text-slate-400">Rentang Jadwal</span>
                        <div class="flex flex-wrap gap-2">
                            <button
                                type="button"
                                class="rounded-lg border px-3 py-1.5 font-semibold"
                                :class="windowDays === 7 ? 'border-amber-400 bg-amber-400/15 text-amber-300' : 'border-slate-700 bg-slate-950 text-slate-300'"
                                @click="resizeDraftRows(7)"
                            >
                                1 Minggu (7 Hari)
                            </button>
                            <button
                                type="button"
                                class="rounded-lg border px-3 py-1.5 font-semibold"
                                :class="windowDays === 30 ? 'border-amber-400 bg-amber-400/15 text-amber-300' : 'border-slate-700 bg-slate-950 text-slate-300'"
                                @click="resizeDraftRows(30)"
                            >
                                1 Bulan (30 Hari)
                            </button>
                            <input
                                :value="windowDays"
                                type="number"
                                min="1"
                                max="30"
                                class="w-20 rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-center text-slate-100"
                                @change="(e) => resizeDraftRows(Number((e.target as HTMLInputElement).value))"
                            />
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-2.5">
                        <label>
                            <span class="mb-1 block text-slate-400">Mulai Tanggal</span>
                            <input v-model="startDate" type="date" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100" />
                        </label>
                        <label>
                            <span class="mb-1 block text-slate-400">Jam Tayang (WIB)</span>
                            <input v-model="dailyTime" type="time" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100" />
                        </label>
                        <label>
                            <span class="mb-1 block text-slate-400">Jenis Konten Utama</span>
                            <select v-model="projectType" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100" @change="applyDefaultTypeToRows">
                                <option value="video">Video AI (Render MP4 FFmpeg)</option>
                                <option value="voice">Studio VO (.WAV Gratis)</option>
                                <option value="motion">Motion Studio (Siap Browser)</option>
                                <option value="visualizer">Visualizer Musik (Siap Browser)</option>
                            </select>
                        </label>
                        <label>
                            <span class="mb-1 block text-slate-400">Durasi Target (Menit)</span>
                            <input v-model.number="durationMinutes" type="number" step="0.5" min="0.5" max="15" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100" />
                        </label>
                        <label>
                            <span class="mb-1 block text-slate-400">Rasio Layar</span>
                            <select v-model="aspectRatio" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100">
                                <option value="9:16">9:16 (Reels / Shorts / TikTok)</option>
                                <option value="16:9">16:9 (YouTube / Facebook)</option>
                                <option value="1:1">1:1 (Feed Persegi)</option>
                                <option value="4:5">4:5 (Feed Potret)</option>
                            </select>
                        </label>
                        <label>
                            <span class="mb-1 block text-slate-400">Bahasa</span>
                            <select v-model="languageCode" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100">
                                <option v-for="l in languages" :key="l.code" :value="l.code">{{ l.native_name }}</option>
                            </select>
                        </label>
                    </div>

                    <div class="grid grid-cols-2 gap-2.5">
                        <label>
                            <span class="mb-1 block text-slate-400">Suara Narator</span>
                            <select v-model="voiceId" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100">
                                <option v-for="v in voices" :key="v.id" :value="v.id">{{ v.display_name }} • {{ v.persona }}</option>
                            </select>
                        </label>
                        <label v-if="projectType === 'video'">
                            <span class="mb-1 block text-slate-400">Niche Video</span>
                            <select v-model="nicheId" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100">
                                <option v-for="n in niches" :key="n.id" :value="n.id">{{ n.name }}</option>
                            </select>
                        </label>
                        <label v-if="projectType === 'video'" class="col-span-2">
                            <span class="mb-1 block text-slate-400">Gaya Visual (Cloudflare Image)</span>
                            <select v-model="visualStyleId" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100">
                                <option v-for="s in visualStyles" :key="s.id" :value="s.id">{{ s.name }}</option>
                            </select>
                        </label>
                        <div v-if="projectType === 'motion'" class="col-span-2 space-y-2">
                            <label class="block">
                                <span class="mb-1 block text-slate-400">Gaya Motion</span>
                                <select v-model="motionStyleId" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100">
                                    <option v-for="ms in motionStyles" :key="ms.id" :value="ms.id">{{ ms.name }}</option>
                                </select>
                            </label>
                            <div v-if="selectedMotionStyle" class="space-y-1.5 rounded-xl border border-slate-800 bg-slate-950/70 p-2.5">
                                <MotionStyleThumbnail :renderer="selectedMotionStyle.renderer" />
                                <p class="text-[11px] font-semibold text-amber-300">{{ selectedMotionStyle.tagline }}</p>
                                <p class="text-[11px] text-slate-400">{{ selectedMotionStyle.description }}</p>
                            </div>
                        </div>
                    </div>

                    <!-- Auto Generate Topics with AI -->
                    <div class="space-y-2 rounded-xl border border-slate-800 bg-slate-950/70 p-3">
                        <span class="block font-semibold text-sky-300">✨ Generator Ide Topik {{ windowDays }} Hari (AI)</span>
                        <div class="flex gap-2">
                            <input
                                v-model="baseTheme"
                                type="text"
                                placeholder="Misal: Kisah hikmah sebelum tidur untuk anak / Fakta sejarah unik"
                                class="min-w-0 flex-1 rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-slate-100"
                            />
                            <button
                                type="button"
                                :disabled="busy === 'topics'"
                                class="shrink-0 rounded-lg bg-sky-500 px-3 py-1.5 font-bold text-slate-950 hover:bg-sky-400 disabled:opacity-50"
                                @click="handleGenerateTopics"
                            >
                                {{ busy === 'topics' ? 'Menyusun...' : 'Buat Topik AI' }}
                            </button>
                        </div>
                    </div>

                    <!-- QA & Render Controls -->
                    <div class="space-y-2 rounded-xl border border-slate-800 bg-slate-950/70 p-3">
                        <label class="flex items-start gap-2">
                            <input v-model="autoRender" type="checkbox" class="mt-0.5 accent-amber-400" @change="applyDefaultAutoRenderToRows" />
                            <span>
                                <strong class="text-slate-100">Langsung Render Otomatis jika QA Lolos</strong>
                                <span class="block text-[11px] text-slate-400">Jika dimatikan, sistem berhenti di status <em>Siap Review</em> &amp; kirim notifikasi WA/Email agar Anda cek dulu sebelum render.</span>
                            </span>
                        </label>
                        <label class="flex items-start gap-2">
                            <input v-model="useCreditIfQuotaEmpty" type="checkbox" class="mt-0.5 accent-amber-400" />
                            <span>
                                <strong class="text-slate-100">Pakai 14 Kredit Otomatis bila Kuota Render Gratis (2×/hari) Habis</strong>
                                <span class="block text-[11px] text-slate-400">Jika dimatikan, item menunggu aman sampai kuota gratis reset pukul 00:00 WIB.</span>
                            </span>
                        </label>
                        <label class="flex items-center gap-2">
                            <input v-model="startNow" type="checkbox" class="accent-amber-400" />
                            <span>Langsung jalankan item ke-1 setelah jadwal disimpan</span>
                        </label>
                    </div>

                    <!-- Auto-Upload YouTube Channel -->
                    <div class="space-y-2.5 rounded-xl border border-rose-500/30 bg-rose-950/15 p-3">
                        <div class="flex items-center justify-between gap-2">
                            <label class="flex items-center gap-2">
                                <input
                                    v-model="youtubeAutoPublish"
                                    type="checkbox"
                                    :disabled="ytChannels.length === 0"
                                    class="accent-rose-400"
                                    @change="if (youtubeAutoPublish && !autoRender) { autoRender = true; applyDefaultAutoRenderToRows(); }"
                                />
                                <strong class="text-rose-200">📺 Auto-Upload ke Channel YouTube</strong>
                            </label>
                            <Link href="/youtube" class="text-[11px] font-semibold text-sky-300 hover:underline">
                                Kelola Channel ({{ ytChannels.length }}) →
                            </Link>
                        </div>

                        <p v-if="ytChannels.length === 0" class="text-[11px] text-slate-400">
                            Belum ada channel terhubung. Buka menu <strong>📺 YouTube</strong> untuk menghubungkan Channel Cerita atau Channel Musik Anda.
                        </p>

                        <div v-else-if="youtubeAutoPublish" class="grid grid-cols-2 gap-2">
                            <label class="col-span-2">
                                <span class="mb-0.5 block text-[11px] text-slate-400">Channel Tujuan Jadwal Ini</span>
                                <select v-model="youtubeChannelUuid" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100">
                                    <option v-for="ch in ytChannels" :key="ch.uuid" :value="ch.uuid">
                                        {{ ch.channel_title }} ({{ ch.category_tag }})
                                    </option>
                                </select>
                            </label>
                            <label>
                                <span class="mb-0.5 block text-[11px] text-slate-400">Privasi</span>
                                <select v-model="youtubePrivacy" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2 py-1.5 text-slate-100">
                                    <option value="private">Private / PublishAt</option>
                                    <option value="unlisted">Unlisted</option>
                                    <option value="public">Public</option>
                                </select>
                            </label>
                            <label>
                                <span class="mb-0.5 block text-[11px] text-slate-400">Acak Jam Anti-Robot (±Menit)</span>
                                <input v-model.number="youtubeJitterMinutes" type="number" min="0" max="120" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-2 py-1.5 text-slate-100" />
                            </label>
                        </div>
                    </div>

                    <!-- Per-Day Rows -->
                    <div class="space-y-2">
                        <div class="flex items-center justify-between">
                            <span class="font-semibold text-slate-300">Daftar Konten ({{ draftRows.length }} Jadwal)</span>
                            <span class="text-[11px] text-slate-500">Bisa campur jenis &amp; mode per hari</span>
                        </div>
                        <div class="max-h-72 space-y-2 overflow-y-auto pr-1">
                            <div v-for="(row, idx) in draftRows" :key="idx" class="space-y-1.5 rounded-xl border border-slate-800 bg-slate-950/80 p-2.5">
                                <div class="flex items-center gap-2">
                                    <span class="w-7 shrink-0 text-[11px] font-bold text-amber-300">#{{ idx + 1 }}</span>
                                    <input
                                        v-model="row.topic"
                                        type="text"
                                        placeholder="Tulis topik episode ini..."
                                        class="min-w-0 flex-1 rounded border border-slate-700 bg-slate-900 px-2 py-1 text-xs text-slate-100"
                                    />
                                </div>
                                <div class="flex flex-wrap items-center gap-2 pl-9 text-[11px]">
                                    <select v-model="row.project_type" class="rounded border border-slate-700 bg-slate-900 px-2 py-0.5 text-slate-200">
                                        <option value="video">Video AI</option>
                                        <option value="voice">Studio VO</option>
                                        <option value="motion">Motion</option>
                                        <option value="visualizer">Visualizer</option>
                                    </select>
                                    <label class="flex items-center gap-1 text-slate-400">
                                        <input v-model="row.auto_render" type="checkbox" class="accent-amber-400" />
                                        <span>Auto-Render pasca QA</span>
                                    </label>
                                </div>
                            </div>
                        </div>
                    </div>

                    <button
                        type="button"
                        :disabled="busy === 'create'"
                        class="w-full rounded-xl bg-amber-400 px-4 py-3 text-xs font-bold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                        @click="handleCreateSchedule"
                    >
                        {{ busy === 'create' ? 'Menyimpan Jadwal...' : '🚀 Simpan & Aktifkan Jadwal Autopilot' }}
                    </button>
                </div>
            </section>

            <!-- Panel Kanan: Antrean Jadwal, QA & Paket Download / Upload -->
            <section class="space-y-4 lg:col-span-7">
                <div class="flex items-center justify-between">
                    <h2 class="text-sm font-bold text-slate-100">Antrean &amp; Hasil Autopilot</h2>
                    <button
                        type="button"
                        class="rounded-lg border border-slate-700 px-3 py-1 text-xs text-slate-300 hover:border-amber-400"
                        @click="refreshSchedules"
                    >
                        🔄 Segarkan Status
                    </button>
                </div>

                <div v-if="schedules.length === 0" class="rounded-2xl border border-dashed border-slate-800 bg-slate-900/40 p-10 text-center text-xs text-slate-400">
                    Belum ada jadwal autopilot. Isi formulir di sebelah kiri untuk menjadwalkan konten 1 minggu atau 1 bulan secara otomatis.
                </div>

                <div v-for="sched in schedules" :key="sched.uuid" class="space-y-3 rounded-2xl border border-slate-800 bg-slate-900/80 p-4">
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-800 pb-3">
                        <div>
                            <div class="flex items-center gap-2">
                                <h3 class="text-sm font-bold text-slate-100">{{ sched.title }}</h3>
                                <span
                                    class="rounded-full border px-2 py-0.5 text-[10px] font-semibold uppercase"
                                    :class="
                                        sched.status === 'active'
                                            ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300'
                                            : sched.status === 'completed'
                                              ? 'border-sky-500/30 bg-sky-500/10 text-sky-300'
                                              : 'border-slate-700 bg-slate-800 text-slate-300'
                                    "
                                >
                                    {{ sched.status }}
                                </span>
                            </div>
                            <p class="mt-0.5 text-[11px] text-slate-400">
                                {{ sched.items.length }} jadwal · {{ sched.aspect_ratio }} · {{ sched.auto_render ? 'Mode Auto-Render' : 'Mode Review Dulu' }}
                                <span v-if="sched.youtube_auto_publish && sched.youtube_channel_title" class="ml-1.5 rounded bg-rose-500/15 px-1.5 py-0.5 text-[10px] font-semibold text-rose-200">
                                    📺 Auto-YouTube: {{ sched.youtube_channel_title }}
                                </span>
                            </p>
                        </div>

                        <div class="flex flex-wrap gap-1.5 text-xs">
                            <button
                                v-if="sched.items.some((it) => it.status === 'failed')"
                                type="button"
                                :disabled="busy === `retry-failed-${sched.uuid}`"
                                class="rounded-lg bg-emerald-500 px-3 py-1.5 font-bold text-slate-950 hover:bg-emerald-400 disabled:opacity-50"
                                @click="handleRetryAllFailed(sched.uuid)"
                            >
                                ▶ Lanjutkan {{ sched.items.filter((it) => it.status === 'failed').length }} Item Gagal
                            </button>
                            <button
                                type="button"
                                :disabled="busy === sched.uuid"
                                class="rounded-lg bg-amber-400 px-3 py-1.5 font-bold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                                @click="handleRunNow(sched.uuid)"
                            >
                                ▶ Proses Antrean Berikutnya
                            </button>
                            <button
                                type="button"
                                class="rounded-lg border border-slate-700 px-2.5 py-1.5 text-slate-300 hover:border-slate-500"
                                @click="handleToggle(sched.uuid)"
                            >
                                {{ sched.status === 'paused' ? 'Lanjutkan' : 'Jeda' }}
                            </button>
                            <button
                                type="button"
                                class="rounded-lg border border-rose-500/40 px-2.5 py-1.5 text-rose-300 hover:bg-rose-500/10"
                                @click="handleDelete(sched.uuid)"
                            >
                                Hapus
                            </button>
                        </div>
                    </div>

                    <!-- Daftar Item dalam Jadwal -->
                    <div class="space-y-2.5">
                        <div
                            v-for="item in sched.items"
                            :key="item.uuid"
                            class="space-y-2 rounded-xl border border-slate-800 bg-slate-950/75 p-3 text-xs"
                        >
                            <div class="flex flex-wrap items-start justify-between gap-2">
                                <div class="min-w-0 flex-1">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="font-bold text-amber-300">#{{ item.position }}</span>
                                        <span class="rounded bg-slate-800 px-2 py-0.5 text-[10px] font-semibold text-slate-200">
                                            {{ typeLabel(item.project_type) }}
                                        </span>
                                        <span class="text-[11px] text-slate-400">{{ item.scheduled_for }}</span>
                                    </div>
                                    <p class="mt-1 font-semibold text-slate-100">
                                        {{ item.project_title || item.topic }}
                                    </p>
                                    <p v-if="item.current_step" class="mt-0.5 text-[11px] text-slate-400">
                                        {{ item.current_step }}
                                    </p>
                                    <p v-if="item.error_message" class="mt-1 text-[11px] text-rose-300">
                                        {{ item.error_message }}
                                    </p>
                                </div>

                                <span class="shrink-0 rounded-full border px-2.5 py-0.5 text-[11px] font-semibold" :class="statusBadge(item.status).cls">
                                    {{ statusBadge(item.status).label }}
                                </span>
                            </div>

                            <!-- QA Report Toggle -->
                            <div v-if="item.qa_report" class="rounded-lg border border-slate-800 bg-slate-900/80 p-2">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="text-[11px]" :class="item.qa_report.passed ? 'text-emerald-300' : 'text-rose-300'">
                                        🔍 Skor QA: <strong>{{ item.qa_report.score }}%</strong> — {{ item.qa_report.summary }}
                                    </span>
                                    <button
                                        type="button"
                                        class="text-[11px] text-sky-300 hover:underline"
                                        @click="expandedQaUuid = expandedQaUuid === item.uuid ? null : item.uuid"
                                    >
                                        {{ expandedQaUuid === item.uuid ? 'Tutup Detail' : 'Detail QA' }}
                                    </button>
                                </div>
                                <div v-if="expandedQaUuid === item.uuid" class="mt-2 space-y-1 border-t border-slate-800 pt-2">
                                    <div v-for="chk in item.qa_report.checks" :key="chk.key" class="flex items-start gap-2 text-[11px]">
                                        <span>{{ chk.ok ? '✅' : '❌' }}</span>
                                        <div>
                                            <span class="font-semibold text-slate-200">{{ chk.label }}:</span>
                                            <span class="ml-1 text-slate-400">{{ chk.detail }}</span>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Action Buttons -->
                            <div class="flex flex-wrap items-center gap-2 pt-1 text-[11px]">
                                <a
                                    v-if="item.studio_url"
                                    :href="item.studio_url"
                                    class="rounded-lg border border-slate-700 px-2.5 py-1 font-medium text-slate-200 hover:border-amber-400"
                                >
                                    ✏️ Buka Editor / Preview
                                </a>

                                <button
                                    v-if="item.status === 'awaiting_review'"
                                    type="button"
                                    :disabled="busy === item.uuid"
                                    class="rounded-lg bg-amber-400 px-3 py-1 font-bold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                                    @click="handleApproveRender(item.uuid, false)"
                                >
                                    {{ item.project_type === 'video' ? '✅ Setujui & Render MP4' : '✅ Setujui Selesai' }}
                                </button>

                                <button
                                    v-if="item.status === 'awaiting_quota'"
                                    type="button"
                                    :disabled="busy === item.uuid"
                                    class="rounded-lg bg-orange-400 px-3 py-1 font-bold text-slate-950 hover:bg-orange-300 disabled:opacity-50"
                                    @click="handleApproveRender(item.uuid, true)"
                                >
                                    ⚡ Render Sekarang (14 Kredit)
                                </button>

                                <a
                                    v-if="item.output_is_archived && item.output_drive_url"
                                    :href="item.output_drive_url"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="rounded-lg bg-sky-500 px-3 py-1 font-bold text-slate-950 hover:bg-sky-400"
                                >
                                    ☁️ Buka di Google Drive
                                </a>

                                <button
                                    v-if="item.output_is_archived && item.output_asset_uuid"
                                    type="button"
                                    :disabled="busy === `restore-${item.output_asset_uuid}`"
                                    class="rounded-lg border border-emerald-500/40 px-2.5 py-1 font-semibold text-emerald-300 hover:bg-emerald-500/10 disabled:opacity-50"
                                    @click="handleRestoreArchivedItem(item.output_asset_uuid)"
                                >
                                    ♻️ Pulihkan ke Studio
                                </button>

                                <button
                                    v-if="!item.output_is_archived && item.output_url"
                                    type="button"
                                    :disabled="busy === `dl-${item.uuid}`"
                                    class="rounded-lg bg-emerald-500 px-3 py-1 font-bold text-slate-950 hover:bg-emerald-400 disabled:opacity-50"
                                    @click="handleDownloadOutput(item)"
                                >
                                    ⬇ Unduh {{ item.output_ext ? item.output_ext.toUpperCase() : 'File' }}
                                </button>

                                <button
                                    v-if="item.project_title || item.project_seo"
                                    type="button"
                                    class="rounded-lg border border-sky-500/40 bg-sky-500/10 px-2.5 py-1 font-semibold text-sky-300 hover:bg-sky-500/20"
                                    @click="handleCopySeo(item)"
                                >
                                    {{ copiedItemUuid === item.uuid ? '✓ SEO Tersalin!' : '📋 Salin Judul & Tag Upload Medsos' }}
                                </button>

                                <a
                                    v-if="item.youtube_job?.youtube_url"
                                    :href="item.youtube_job.youtube_url"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="rounded-lg bg-rose-500 px-2.5 py-1 font-bold text-white hover:bg-rose-400"
                                >
                                    ▶ YouTube ({{ item.youtube_job.channel_title }}) ↗
                                </a>
                                <span
                                    v-else-if="item.youtube_job"
                                    class="rounded-lg border border-rose-500/35 bg-rose-500/10 px-2.5 py-1 font-semibold text-rose-200"
                                >
                                    📺 YouTube {{ item.youtube_job.status }} ({{ item.youtube_job.channel_title }})
                                </span>
                                <template v-else-if="item.output_mime?.startsWith('video/') && ytChannels.length > 0">
                                    <select
                                        v-model="quickYtChannelUuid"
                                        class="rounded-lg border border-slate-700 bg-slate-900 px-2 py-1 text-[11px] text-slate-200"
                                    >
                                        <option v-for="ch in ytChannels" :key="ch.uuid" :value="ch.uuid">
                                            {{ ch.channel_title }}
                                        </option>
                                    </select>
                                    <button
                                        type="button"
                                        :disabled="busy === `yt-${item.uuid}`"
                                        class="rounded-lg bg-rose-500 px-2.5 py-1 font-bold text-white hover:bg-rose-400 disabled:opacity-50"
                                        @click="handleQueueItemToYoutube(item)"
                                    >
                                        {{ busy === `yt-${item.uuid}` ? 'Mengirim...' : '📺 Upload ke YouTube' }}
                                    </button>
                                </template>

                                <button
                                    v-if="['failed', 'cancelled'].includes(item.status)"
                                    type="button"
                                    :disabled="busy === item.uuid"
                                    class="rounded-lg border border-amber-400/50 px-2.5 py-1 font-semibold text-amber-300 hover:bg-amber-400/10"
                                    @click="handleRetry(item.uuid)"
                                >
                                    ▶ Lanjutkan Bagian yang Kurang
                                </button>

                                <button
                                    v-if="['pending', 'awaiting_review', 'awaiting_quota'].includes(item.status)"
                                    type="button"
                                    :disabled="busy === item.uuid"
                                    class="rounded-lg border border-slate-700 px-2.5 py-1 text-slate-400 hover:border-rose-400 hover:text-rose-300"
                                    @click="handleCancelItem(item.uuid)"
                                >
                                    Batalkan
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
