<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppLayout from '@/Layouts/AppLayout.vue';
import { api, extractApiError } from '@/lib/api';

interface ProjectRow {
    uuid: string;
    type: 'video' | 'motion' | 'voice' | 'visualizer';
    title: string;
    duration_minutes: number;
    progress_pct: number;
    scenes_count: number;
    updated_at: string;
    niche: { name: string } | null;
    motion_style: { name: string } | null;
}

const props = defineProps<{
    projects: ProjectRow[];
    storage_used_bytes: number;
    storage_limit_bytes: number;
}>();

const { t } = useI18n();
const errorMsg = ref<string | null>(null);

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
                    <div class="mt-3 h-1.5 w-full overflow-hidden rounded-full bg-slate-800">
                        <div class="h-full bg-emerald-400" :style="{ width: `${p.progress_pct}%` }" />
                    </div>
                    <p class="mt-1 text-[11px] text-slate-500">Progres aset: {{ p.progress_pct }}%</p>
                </div>

                <div class="mt-4 flex flex-wrap gap-1.5 text-xs">
                    <Link
                        :href="projectUrl(p)"
                        class="rounded-lg bg-amber-400 px-3 py-1.5 font-semibold text-slate-950 hover:bg-amber-300"
                    >
                        {{ t('projects.open') }}
                    </Link>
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
