<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppLayout from '@/Layouts/AppLayout.vue';
import { api, extractApiError } from '@/lib/api';

interface ProjectRow {
    uuid: string;
    type: 'video' | 'motion' | 'voice' | 'visualizer' | 'podcast' | 'ad';
    title: string;
    duration_minutes: number;
    progress_pct: number;
    scenes_count: number;
    updated_at: string;
    niche: { name: string } | null;
    motion_style: { name: string } | null;
    series_uuid?: string | null;
    series_title?: string | null;
    series_part_number?: number | null;
    backed_up_count?: number;
    archived_asset_uuid?: string | null;
    archived_drive_url?: string | null;
}

interface DriveConnectionInfo {
    drive_email: string | null;
    auto_backup: boolean;
    retention_days: number;
    last_synced_at: string | null;
    last_error: string | null;
}

const props = defineProps<{
    projects: ProjectRow[];
    storage_used_bytes: number;
    storage_limit_bytes: number;
    drive_connection?: DriveConnectionInfo | null;
    drive_stats?: { backed_up_count: number; archived_count: number };
    drive_oauth_ready?: boolean;
}>();

const { t } = useI18n();
const page = usePage();
const isAdmin = computed(() => ((page.props.auth as { user?: { role?: string } } | undefined)?.user?.role ?? '') === 'admin');
const errorMsg = ref<string | null>(null);
const driveMsg = ref<string | null>(null);
const driveBusy = ref(false);
const driveConn = ref<DriveConnectionInfo | null>(props.drive_connection ?? null);

const storageMb = computed(() => (props.storage_used_bytes / (1024 * 1024)).toFixed(1));
const limitGb = computed(() => (props.storage_limit_bytes / (1024 * 1024 * 1024)).toFixed(1));
const storagePct = computed(() => Math.min(100, Math.round((props.storage_used_bytes / Math.max(1, props.storage_limit_bytes)) * 100)));

function projectUrl(p: ProjectRow): string {
    if (p.type === 'motion') {
        return `/motion/${p.uuid}`;
    }
    if (p.type === 'voice') {
        return `/voice/${p.uuid}`;
    }
    if (p.type === 'visualizer') {
        return `/visualizer/${p.uuid}`;
    }
    if (p.type === 'podcast') {
        return `/podcast/${p.uuid}`;
    }
    if (p.type === 'ad') {
        return `/ad/${p.uuid}`;
    }
    return `/projects/${p.uuid}/storyboard`;
}

async function handleDuplicate(uuid: string): Promise<void> {
    await api.duplicateProject(uuid);
    router.reload();
}

async function handleRename(p: ProjectRow): Promise<void> {
    const nextTitle = window.prompt(t('projects.rename'), p.title);
    if (!nextTitle || nextTitle.trim() === p.title) {
        return;
    }
    await api.updateProject(p.uuid, { title: nextTitle.trim() });
    router.reload();
}

async function handleDelete(uuid: string): Promise<void> {
    await api.deleteProject(uuid);
    router.reload();
}

async function handleExport(p: ProjectRow): Promise<void> {
    const data = await api.exportProject(p.uuid);
    const blob = new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `${p.title.replace(/[^a-z0-9-_]/gi, '_')}.json`;
    a.click();
    URL.revokeObjectURL(url);
}

async function handleImport(event: Event): Promise<void> {
    const file = (event.target as HTMLInputElement).files?.[0];
    if (!file) {
        return;
    }
    errorMsg.value = null;
    try {
        const text = await file.text();
        const parsed = JSON.parse(text) as Record<string, unknown>;
        await api.importProject(parsed);
        router.reload();
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    }
}

async function handleDriveSettingsUpdate(): Promise<void> {
    if (!driveConn.value) return;
    driveBusy.value = true;
    errorMsg.value = null;
    driveMsg.value = null;
    try {
        const res = await api.updateDriveSettings({
            auto_backup: driveConn.value.auto_backup,
            retention_days: driveConn.value.retention_days,
        });
        driveMsg.value = res.message;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        driveBusy.value = false;
    }
}

async function handleDriveBackupNow(): Promise<void> {
    driveBusy.value = true;
    errorMsg.value = null;
    driveMsg.value = null;
    try {
        const res = await api.backupDriveNow();
        driveMsg.value = res.message;
        router.reload();
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        driveBusy.value = false;
    }
}

async function handleDrivePurgeNow(): Promise<void> {
    driveBusy.value = true;
    errorMsg.value = null;
    driveMsg.value = null;
    try {
        const res = await api.purgeDriveExpired();
        driveMsg.value = res.message;
        router.reload();
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        driveBusy.value = false;
    }
}

async function handleDriveDisconnect(): Promise<void> {
    driveBusy.value = true;
    try {
        await api.disconnectDrive();
        driveConn.value = null;
        driveMsg.value = 'Koneksi Google Drive diputuskan.';
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        driveBusy.value = false;
    }
}

async function handleRestoreProjectArchive(assetUuid: string): Promise<void> {
    driveBusy.value = true;
    errorMsg.value = null;
    try {
        const res = await api.restoreDriveAsset(assetUuid);
        driveMsg.value = res.message;
        router.reload();
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        driveBusy.value = false;
    }
}
</script>

<template>
    <Head :title="t('projects.title')" />
    <AppLayout>
        <div class="mb-5 flex flex-wrap items-center justify-between gap-4">
            <div>
                <h1 class="text-xl font-bold text-slate-100">{{ t('projects.title') }}</h1>
                <p class="mt-1 text-xs text-slate-400">
                    {{ t('projects.storage_label') }}: {{ storageMb }} MB / {{ limitGb }} GB ({{ storagePct }}%)
                </p>
            </div>
            <label class="cursor-pointer rounded-xl border border-amber-400/40 bg-amber-400/15 px-4 py-2 text-xs font-semibold text-amber-300 hover:bg-amber-400/25">
                {{ t('projects.import_json') }}
                <input type="file" accept="application/json,.json" class="hidden" @change="handleImport" />
            </label>
        </div>

        <div v-if="errorMsg" class="mb-4 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-xs text-rose-300">
            {{ errorMsg }}
        </div>
        <div v-if="driveMsg" class="mb-4 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-xs text-emerald-300">
            {{ driveMsg }}
        </div>

        <!-- Panel Backup & Arsip Google Drive -->
        <section class="mb-5 rounded-2xl border border-slate-800 bg-slate-900/75 p-4 text-xs">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <div class="flex items-center gap-2">
                        <h2 class="text-sm font-bold text-slate-100">☁️ Backup &amp; Arsip Google Drive Otomatis</h2>
                        <span
                            class="rounded-full border px-2.5 py-0.5 text-[10px] font-semibold"
                            :class="driveConn ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' : 'border-slate-700 bg-slate-800 text-slate-400'"
                        >
                            {{ driveConn ? `Terhubung: ${driveConn.drive_email}` : 'Belum Terhubung' }}
                        </span>
                    </div>
                    <p class="mt-1 text-slate-400">
                        File video/VO baru dicadangkan ke Drive pribadi Anda. Setelah melewati masa retensi yang dipilih (0 hari – 3 bulan) &amp; terverifikasi aman di Drive, berkas lokal VPS dibersihkan otomatis dan tombol unduh diarahkan ke Google Drive.
                    </p>
                    <p v-if="drive_stats" class="mt-1 text-[11px] text-slate-500">
                        Tersimpan di Drive: {{ drive_stats.backed_up_count }} aset · Diarsipkan dari VPS: {{ drive_stats.archived_count }} aset
                        <span v-if="driveConn?.last_synced_at"> · Sinkron terakhir: {{ driveConn.last_synced_at }}</span>
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <a
                        v-if="!driveConn && drive_oauth_ready !== false"
                        href="/auth/google-drive/redirect"
                        class="rounded-xl bg-amber-400 px-4 py-2 font-bold text-slate-950 hover:bg-amber-300"
                    >
                        ☁️ Hubungkan Google Drive
                    </a>
                    <span v-else-if="!driveConn" class="inline-flex flex-wrap items-center gap-2 rounded-lg border border-slate-700 px-3 py-1.5 text-slate-400">
                        <span>Kredensial Google OAuth server belum diatur</span>
                        <Link
                            v-if="isAdmin"
                            href="/admin"
                            class="font-semibold text-amber-300 underline hover:text-amber-200"
                        >
                            ⚙️ Atur Sekarang di Panel Admin →
                        </Link>
                    </span>
                    <template v-else>
                        <button
                            type="button"
                            :disabled="driveBusy"
                            class="rounded-lg bg-emerald-500 px-3 py-1.5 font-bold text-slate-950 hover:bg-emerald-400 disabled:opacity-50"
                            @click="handleDriveBackupNow"
                        >
                            ☁️ Backup Sekarang
                        </button>
                        <button
                            type="button"
                            :disabled="driveBusy"
                            class="rounded-lg border border-sky-500/40 px-3 py-1.5 font-semibold text-sky-300 hover:bg-sky-500/10 disabled:opacity-50"
                            @click="handleDrivePurgeNow"
                        >
                            🧹 Bersihkan File Lama VPS
                        </button>
                        <a
                            v-if="drive_oauth_ready !== false"
                            href="/auth/google-drive/redirect"
                            class="rounded-lg border border-amber-400/50 bg-amber-400/10 px-3 py-1.5 font-semibold text-amber-300 hover:bg-amber-400/20"
                        >
                            🔄 Ganti Akun Drive
                        </a>
                        <button
                            type="button"
                            :disabled="driveBusy"
                            class="rounded-lg border border-rose-500/40 px-3 py-1.5 text-rose-300 hover:bg-rose-500/10 disabled:opacity-50"
                            @click="handleDriveDisconnect"
                        >
                            Putus Koneksi
                        </button>
                    </template>
                </div>
            </div>

            <div v-if="driveConn" class="mt-3 flex flex-wrap items-center gap-4 border-t border-slate-800 pt-3">
                <label class="flex items-center gap-2 text-slate-200">
                    <input v-model="driveConn.auto_backup" type="checkbox" class="accent-amber-400" @change="handleDriveSettingsUpdate" />
                    <span>Auto-Backup tiap file VO / MP4 selesai dibuat</span>
                </label>
                <label class="flex items-center gap-2 text-slate-300">
                    <span>Hapus salinan VPS setelah aman di Drive selama:</span>
                    <select
                        v-model.number="driveConn.retention_days"
                        class="rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1 text-slate-100"
                        @change="handleDriveSettingsUpdate"
                    >
                        <option :value="0">Segera hapus setelah ter-backup (0 hari — Hemat VPS)</option>
                        <option :value="1">1 hari (24 jam)</option>
                        <option :value="7">7 hari (1 minggu)</option>
                        <option :value="30">30 hari (1 bulan)</option>
                        <option :value="60">60 hari (2 bulan)</option>
                        <option :value="90">90 hari (3 bulan)</option>
                    </select>
                </label>
            </div>
        </section>

        <div
            v-if="projects.length === 0"
            class="rounded-2xl border border-dashed border-slate-800 p-8 text-center text-xs text-slate-400"
        >
            {{ t('projects.empty') }}
        </div>

        <div v-else class="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
            <article
                v-for="p in projects"
                :key="p.uuid"
                class="flex flex-col justify-between rounded-2xl border border-slate-800 bg-slate-900/70 p-4"
            >
                <div>
                    <div class="flex items-start justify-between gap-2">
                        <h2 class="text-sm font-bold text-slate-100">{{ p.title }}</h2>
                        <span class="rounded-full bg-slate-800 px-2 py-0.5 text-[10px] font-semibold text-amber-300 uppercase">
                            {{ p.type }}
                        </span>
                    </div>
                    <p class="mt-1 text-xs text-slate-400">
                        {{ p.niche?.name ?? p.motion_style?.name ?? 'Studio' }} · {{ p.duration_minutes }} mnt · {{ p.scenes_count }} adegan
                    </p>
                    <Link
                        v-if="p.series_uuid"
                        :href="`/series/${p.series_uuid}`"
                        class="mt-1.5 inline-block rounded-full border border-violet-500/35 bg-violet-500/15 px-2.5 py-0.5 text-[11px] font-semibold text-violet-200 hover:bg-violet-500/25"
                    >
                        📚 Seri: {{ p.series_title }} · Part {{ p.series_part_number }}
                    </Link>
                    <div class="mt-3 h-1.5 w-full overflow-hidden rounded-full bg-slate-800">
                        <div class="h-full bg-emerald-400" :style="{ width: `${p.progress_pct}%` }" />
                    </div>
                    <p class="mt-1 text-[11px] text-slate-500">Progres aset: {{ p.progress_pct }}%</p>
                    <p v-if="p.archived_drive_url" class="mt-1 text-[11px] font-semibold text-sky-300">
                        ☁️ Arsip di Google Drive (file VPS dibersihkan)
                    </p>
                    <p v-else-if="(p.backed_up_count ?? 0) > 0" class="mt-1 text-[11px] text-emerald-300/80">
                        ☁️ {{ p.backed_up_count }} aset ter-backup ke Google Drive
                    </p>
                </div>

                <div class="mt-4 flex flex-wrap gap-1.5 text-xs">
                    <Link
                        :href="projectUrl(p)"
                        class="rounded-lg bg-amber-400 px-3 py-1.5 font-semibold text-slate-950 hover:bg-amber-300"
                    >
                        {{ t('projects.open') }}
                    </Link>
                    <a
                        v-if="p.archived_drive_url"
                        :href="p.archived_drive_url"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="rounded-lg border border-sky-500/40 bg-sky-500/10 px-2.5 py-1.5 font-semibold text-sky-300 hover:bg-sky-500/20"
                    >
                        ☁️ Buka Drive
                    </a>
                    <button
                        v-if="p.archived_asset_uuid"
                        type="button"
                        :disabled="driveBusy"
                        class="rounded-lg border border-emerald-500/40 px-2.5 py-1.5 text-emerald-300 hover:bg-emerald-500/10"
                        @click="handleRestoreProjectArchive(p.archived_asset_uuid)"
                    >
                        ♻️ Pulihkan
                    </button>
                    <button type="button" class="rounded-lg border border-slate-700 px-2.5 py-1.5 text-slate-300" @click="handleRename(p)">
                        {{ t('projects.rename') }}
                    </button>
                    <button type="button" class="rounded-lg border border-slate-700 px-2.5 py-1.5 text-slate-300" @click="handleDuplicate(p.uuid)">
                        {{ t('projects.duplicate') }}
                    </button>
                    <button type="button" class="rounded-lg border border-slate-700 px-2.5 py-1.5 text-slate-300" @click="handleExport(p)">
                        {{ t('projects.export_json') }}
                    </button>
                    <button type="button" class="rounded-lg border border-rose-500/30 px-2.5 py-1.5 text-rose-300" @click="handleDelete(p.uuid)">
                        {{ t('projects.delete') }}
                    </button>
                </div>
            </article>
        </div>
    </AppLayout>
</template>
