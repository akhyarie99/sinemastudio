<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MotionStyleThumbnail from '@/Components/Motion/MotionStyleThumbnail.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import { api, extractApiError } from '@/lib/api';
import { useAuthStore } from '@/stores/auth';
import { useCatalogStore } from '@/stores/catalog';
import type { AngleItem, NicheItem } from '@/types/studio';

const page = usePage();
const { t } = useI18n();
const authStore = useAuthStore();
const catalogStore = useCatalogStore();

const activeTab = ref<'video' | 'motion' | 'voice' | 'visualizer' | 'podcast' | 'music' | 'ad'>('video');
const nicheQuery = ref('');
const selectedNiche = ref<NicheItem | null>(null);
const topic = ref('');
const languageCode = ref('id');
const projectUuid = ref<string | null>(null);
const angles = ref<AngleItem[]>([]);
const busyAngles = ref(false);
const busyScript = ref(false);
const errorMsg = ref<string | null>(null);

const showDurationModal = ref(false);
const chosenAngleIndex = ref<number>(0);
const durations = [1, 3, 5, 8, 10, 15, 20, 30];

const seriesAngleMode = ref<'all' | 0 | 1 | 2>('all');
const seriesEpisodeCount = ref<number>(10);
const seriesDurationPerPart = ref<number>(3);
const seriesAspect = ref<'16:9' | '9:16'>('16:9');
const seriesTitle = ref('');
const busySeries = ref(false);
const seriesPresets = [3, 5, 10, 15, 20];
const seriesDurations = [1, 3, 5, 8, 10, 15];
const seriesPanelEl = ref<HTMLElement | null>(null);

const creatingMotion = ref(false);
const creatingVoice = ref(false);
const creatingVisualizer = ref(false);
const visualizerTitle = ref('');
const visualizerAspect = ref<'16:9' | '9:16'>('16:9');
const voiceTopic = ref('');
const voiceDuration = ref<number>(3);
const voiceLanguage = ref('id');
const creatingPodcast = ref(false);
const podcastTopic = ref('');
const podcastDuration = ref<number>(3);
const podcastLanguage = ref('id');
const podcastAspect = ref<'16:9' | '9:16'>('16:9');
const podcastStyle = ref('ngobrol_santai');
const creatingAd = ref(false);
const adCategory = ref<'unboxing' | 'fashion' | 'food' | 'app' | 'catalog'>('unboxing');
const adBrand = ref('');
const adBrief = ref('');
const adAspect = ref<'16:9' | '9:16'>('16:9');
const projectCategory = ref('');
const categoryPresets = [
    'Islami',
    'Edukasi',
    'Horor',
    'Iklan',
    'Musik Relaksasi',
    'Podcast',
    'Cerita & Dongeng',
    'Berita & Opini',
    'Umum',
];

function toggleCategoryPreset(preset: string): void {
    projectCategory.value = projectCategory.value === preset ? '' : preset;
}

const phoneWaInput = ref('');
const savingPhoneWa = ref(false);
const phoneWaSaved = ref(false);

async function handleSavePhoneWa(): Promise<void> {
    if (!phoneWaInput.value.trim()) {
        return;
    }
    savingPhoneWa.value = true;
    errorMsg.value = null;
    try {
        const res = await api.updatePhoneWa(phoneWaInput.value.trim());
        authStore.updatePhoneWa(res.phone_wa);
        phoneWaSaved.value = true;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        savingPhoneWa.value = false;
    }
}

const studioConfig = computed(
    () => (page.props.studio as { free_renders_per_day?: number } | undefined) ?? { free_renders_per_day: 2 },
);

const filteredNiches = computed(() => {
    const list = catalogStore.catalog?.niches ?? [];
    const q = nicheQuery.value.trim().toLowerCase();
    if (!q) {
        return list;
    }
    return list.filter((n) => n.name.toLowerCase().includes(q) || n.description.toLowerCase().includes(q));
});

const languages = computed(() => catalogStore.catalog?.languages ?? []);
const motionStyles = computed(() => catalogStore.catalog?.motion_styles ?? []);
const hasGeminiKey = computed(() => (authStore.user?.key_counts.gemini ?? 0) > 0);

async function pollJob(uuid: string): Promise<Record<string, unknown> | null> {
    for (let i = 0; i < 90; i++) {
        const job = await api.getJob(uuid);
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

async function handleGenerateAngles(openKeyModal: (provider: 'gemini' | 'cloudflare') => void): Promise<void> {
    if (!hasGeminiKey.value) {
        openKeyModal('gemini');
        return;
    }
    if (!selectedNiche.value || !topic.value.trim()) {
        return;
    }

    busyAngles.value = true;
    errorMsg.value = null;
    try {
        if (!projectUuid.value) {
            const created = await api.createProject({
                type: 'video',
                title: undefined,
                category: projectCategory.value.trim() || undefined,
                niche_slug: selectedNiche.value.slug,
                topic: topic.value.trim(),
                language_code: languageCode.value,
                aspect_ratio: '16:9',
            });
            projectUuid.value = created.project.uuid;
        }

        const { job } = await api.generateAngles(projectUuid.value, topic.value.trim(), languageCode.value);
        const result = await pollJob(job.uuid);
        angles.value = Array.isArray(result?.angles) ? (result.angles as AngleItem[]) : [];
    } catch (err) {
        errorMsg.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        busyAngles.value = false;
    }
}

function openDurationPicker(index: number): void {
    chosenAngleIndex.value = index;
    showDurationModal.value = true;
}

function focusSeriesWithAngle(mode: 'all' | 0 | 1 | 2): void {
    seriesAngleMode.value = mode;
    if (typeof mode === 'number' && angles.value[mode]?.title && !seriesTitle.value.trim()) {
        seriesTitle.value = angles.value[mode].title;
    }
    seriesPanelEl.value?.scrollIntoView({ behavior: 'smooth', block: 'center' });
}

async function handleCreateSeries(openKeyModal: (provider: 'gemini' | 'cloudflare') => void): Promise<void> {
    if (!hasGeminiKey.value) {
        openKeyModal('gemini');
        return;
    }
    if (!topic.value.trim() || angles.value.length === 0 || busySeries.value) {
        return;
    }

    const count = Math.max(2, Math.min(50, Math.round(Number(seriesEpisodeCount.value) || 5)));
    seriesEpisodeCount.value = count;
    const chosenAngles =
        seriesAngleMode.value === 'all'
            ? angles.value
            : angles.value[seriesAngleMode.value]
              ? [angles.value[seriesAngleMode.value]]
              : angles.value;

    busySeries.value = true;
    errorMsg.value = null;
    try {
        const res = await api.createSeries({
            project_uuid: projectUuid.value,
            niche_slug: selectedNiche.value?.slug ?? null,
            title: seriesTitle.value.trim() || undefined,
            topic: topic.value.trim(),
            source_angles: chosenAngles as unknown as Array<Record<string, unknown>>,
            language_code: languageCode.value,
            aspect_ratio: seriesAspect.value,
            episode_count: count,
            duration_per_episode: Number(seriesDurationPerPart.value) || 3,
            auto_generate_outline: true,
        });
        const uuid = String((res.series as { uuid?: string }).uuid ?? '');
        if (uuid) {
            router.visit(`/series/${uuid}`);
        }
    } catch (err) {
        errorMsg.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        busySeries.value = false;
    }
}

async function handleSelectDuration(minutes: number): Promise<void> {
    if (!projectUuid.value) {
        return;
    }
    busyScript.value = true;
    errorMsg.value = null;
    try {
        const { job } = await api.generateScript(projectUuid.value, chosenAngleIndex.value, minutes);
        await pollJob(job.uuid);
        showDurationModal.value = false;
        router.visit(`/projects/${projectUuid.value}/storyboard`);
    } catch (err) {
        errorMsg.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        busyScript.value = false;
    }
}

async function startMotionProject(styleSlug: string): Promise<void> {
    if (creatingMotion.value) {
        return;
    }
    creatingMotion.value = true;
    try {
        const res = await api.createProject({
            type: 'motion',
            category: projectCategory.value.trim() || undefined,
            motion_style_slug: styleSlug,
            aspect_ratio: '9:16',
        });
        router.visit(`/motion/${res.project.uuid}`);
    } finally {
        creatingMotion.value = false;
    }
}

async function startVoiceProject(): Promise<void> {
    if (creatingVoice.value) {
        return;
    }
    creatingVoice.value = true;
    errorMsg.value = null;
    try {
        const parsedMinutes = Math.max(0.5, Math.min(15, Number(voiceDuration.value) || 3));
        const res = await api.createProject({
            type: 'voice',
            category: projectCategory.value.trim() || undefined,
            topic: voiceTopic.value.trim() || undefined,
            language_code: voiceLanguage.value,
            duration_minutes: parsedMinutes,
        });
        router.visit(`/voice/${res.project.uuid}`);
    } catch (err) {
        errorMsg.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        creatingVoice.value = false;
    }
}

async function startVisualizerProject(): Promise<void> {
    if (creatingVisualizer.value) {
        return;
    }
    creatingVisualizer.value = true;
    errorMsg.value = null;
    try {
        const res = await api.createProject({
            type: 'visualizer',
            title: visualizerTitle.value.trim() || undefined,
            category: projectCategory.value.trim() || undefined,
            aspect_ratio: visualizerAspect.value,
        });
        router.visit(`/visualizer/${res.project.uuid}`);
    } catch (err) {
        errorMsg.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        creatingVisualizer.value = false;
    }
}

async function startPodcastProject(): Promise<void> {
    if (creatingPodcast.value) {
        return;
    }
    creatingPodcast.value = true;
    errorMsg.value = null;
    try {
        const parsedMinutes = Math.max(0.5, Math.min(15, Number(podcastDuration.value) || 3));
        const res = await api.createProject({
            type: 'podcast',
            category: projectCategory.value.trim() || undefined,
            topic: podcastTopic.value.trim() || undefined,
            language_code: podcastLanguage.value,
            duration_minutes: parsedMinutes,
            aspect_ratio: podcastAspect.value,
            podcast_style: podcastStyle.value,
        });
        router.visit(`/podcast/${res.project.uuid}`);
    } catch (err) {
        errorMsg.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        creatingPodcast.value = false;
    }
}

async function startAdProject(): Promise<void> {
    if (creatingAd.value) {
        return;
    }
    creatingAd.value = true;
    errorMsg.value = null;
    try {
        const res = await api.createProject({
            type: 'ad',
            title: adBrand.value.trim() || undefined,
            category: projectCategory.value.trim() || undefined,
            topic: adBrief.value.trim() || undefined,
            aspect_ratio: adAspect.value,
            ad_category: adCategory.value,
        });
        router.visit(`/ad/${res.project.uuid}`);
    } catch (err) {
        errorMsg.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        creatingAd.value = false;
    }
}

onMounted(() => {
    catalogStore.ensureLoaded();
});
</script>

<template>
    <Head :title="t('dashboard.title')" />
    <AppLayout v-slot="{ openKeyModal }">
        <section class="mb-6 rounded-2xl border border-slate-800 bg-slate-900/70 p-4">
            <h2 class="text-xs font-semibold tracking-wider text-slate-400 uppercase">
                {{ t('dashboard.readiness_title') }}
            </h2>
            <div class="mt-3 grid gap-3 md:grid-cols-3">
                <div class="flex items-center justify-between gap-2 rounded-xl border border-slate-800 bg-slate-950/70 px-3.5 py-2.5 text-xs">
                    <span :class="hasGeminiKey ? 'text-emerald-300' : 'text-rose-300'">
                        {{
                            hasGeminiKey
                                ? t('dashboard.readiness_gemini_ok', {
                                      count: authStore.user?.key_counts.gemini ?? 0,
                                      max: authStore.user?.key_counts.max ?? 10,
                                  })
                                : t('dashboard.readiness_gemini_missing')
                        }}
                    </span>
                    <button
                        type="button"
                        class="shrink-0 rounded-md bg-amber-400/15 px-2.5 py-1 font-semibold text-amber-300 hover:bg-amber-400/25"
                        @click="openKeyModal('gemini')"
                    >
                        {{ t('dashboard.setup_now') }}
                    </button>
                </div>

                <div class="flex items-center justify-between gap-2 rounded-xl border border-slate-800 bg-slate-950/70 px-3.5 py-2.5 text-xs">
                    <span :class="(authStore.user?.key_counts.cloudflare ?? 0) > 0 ? 'text-emerald-300' : 'text-slate-300'">
                        {{
                            (authStore.user?.key_counts.cloudflare ?? 0) > 0
                                ? t('dashboard.readiness_cf_ok', {
                                      count: authStore.user?.key_counts.cloudflare ?? 0,
                                      max: authStore.user?.key_counts.max ?? 10,
                                  })
                                : t('dashboard.readiness_cf_missing')
                        }}
                    </span>
                    <button
                        type="button"
                        class="shrink-0 rounded-md bg-amber-400/15 px-2.5 py-1 font-semibold text-amber-300 hover:bg-amber-400/25"
                        @click="openKeyModal('cloudflare')"
                    >
                        {{ t('dashboard.setup_now') }}
                    </button>
                </div>

                <div class="flex items-center rounded-xl border border-slate-800 bg-slate-950/70 px-3.5 py-2.5 text-xs text-amber-300">
                    {{
                        t('dashboard.readiness_credits', {
                            credits: authStore.user?.credit_balance ?? 0,
                            renders: studioConfig.free_renders_per_day ?? 2,
                        })
                    }}
                </div>
            </div>
        </section>

        <div
            v-if="authStore.user && authStore.user.role === 'admin' && !authStore.user.phone_wa && !phoneWaSaved"
            class="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-emerald-500/30 bg-emerald-500/10 p-4 text-xs"
        >
            <div>
                <p class="font-bold text-emerald-300">{{ t('dashboard.phone_wa_title') }}</p>
                <p class="mt-0.5 text-slate-300">{{ t('dashboard.phone_wa_desc') }}</p>
            </div>
            <form class="flex items-center gap-2" @submit.prevent="handleSavePhoneWa">
                <input
                    v-model="phoneWaInput"
                    type="tel"
                    :placeholder="t('dashboard.phone_wa_placeholder')"
                    class="w-44 rounded-lg border border-slate-700 bg-slate-950 px-3 py-1.5 text-xs text-slate-100 focus:border-emerald-400 focus:outline-none"
                />
                <button
                    type="submit"
                    :disabled="savingPhoneWa || !phoneWaInput.trim()"
                    class="rounded-lg bg-emerald-400 px-3.5 py-1.5 font-semibold text-slate-950 hover:bg-emerald-300 disabled:opacity-50"
                >
                    {{ savingPhoneWa ? t('dashboard.phone_wa_saving') : t('dashboard.phone_wa_save') }}
                </button>
            </form>
        </div>

        <div
            v-else-if="phoneWaSaved"
            class="mb-5 rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-2.5 text-xs text-emerald-300"
        >
            {{ t('dashboard.phone_wa_saved') }}
        </div>

        <div class="mb-6 flex flex-wrap gap-2 border-b border-slate-800 pb-3">
            <button
                type="button"
                class="rounded-xl px-4 py-2 text-sm font-semibold transition"
                :class="
                    activeTab === 'video'
                        ? 'bg-amber-400 text-slate-950'
                        : 'border border-slate-800 bg-slate-900 text-slate-300 hover:bg-slate-800'
                "
                @click="activeTab = 'video'"
            >
                {{ t('dashboard.tab_video_ai') }}
            </button>
            <button
                type="button"
                class="rounded-xl px-4 py-2 text-sm font-semibold transition"
                :class="
                    activeTab === 'motion'
                        ? 'bg-amber-400 text-slate-950'
                        : 'border border-slate-800 bg-slate-900 text-slate-300 hover:bg-slate-800'
                "
                @click="activeTab = 'motion'"
            >
                {{ t('dashboard.tab_motion') }}
            </button>
            <button
                type="button"
                class="rounded-xl px-4 py-2 text-sm font-semibold transition"
                :class="
                    activeTab === 'voice'
                        ? 'bg-amber-400 text-slate-950'
                        : 'border border-slate-800 bg-slate-900 text-slate-300 hover:bg-slate-800'
                "
                @click="activeTab = 'voice'"
            >
                {{ t('dashboard.tab_voice') }}
            </button>
            <button
                type="button"
                class="rounded-xl px-4 py-2 text-sm font-semibold transition"
                :class="
                    activeTab === 'visualizer'
                        ? 'bg-amber-400 text-slate-950'
                        : 'border border-slate-800 bg-slate-900 text-slate-300 hover:bg-slate-800'
                "
                @click="activeTab = 'visualizer'"
            >
                {{ t('dashboard.tab_visualizer') }}
            </button>
            <button
                type="button"
                class="rounded-xl px-4 py-2 text-sm font-semibold transition"
                :class="
                    activeTab === 'podcast'
                        ? 'bg-amber-400 text-slate-950'
                        : 'border border-slate-800 bg-slate-900 text-slate-300 hover:bg-slate-800'
                "
                @click="activeTab = 'podcast'"
            >
                {{ t('dashboard.tab_podcast') }}
            </button>
            <button
                type="button"
                class="rounded-xl px-4 py-2 text-sm font-semibold transition"
                :class="
                    activeTab === 'music'
                        ? 'bg-amber-400 text-slate-950'
                        : 'border border-slate-800 bg-slate-900 text-slate-300 hover:bg-slate-800'
                "
                @click="activeTab = 'music'"
            >
                🎵 Album &amp; Musik AI
            </button>
            <button
                type="button"
                class="rounded-xl px-4 py-2 text-sm font-semibold transition"
                :class="
                    activeTab === 'ad'
                        ? 'bg-emerald-400 text-slate-950'
                        : 'border border-emerald-500/40 bg-emerald-950/30 text-emerald-300 hover:bg-emerald-900/40'
                "
                @click="activeTab = 'ad'"
            >
                📢 Studio Iklan Produk
            </button>
            <Link
                href="/autopilot"
                class="ml-auto rounded-xl border border-emerald-500/40 bg-emerald-500/10 px-4 py-2 text-sm font-semibold text-emerald-300 transition hover:bg-emerald-500/20"
            >
                🗓 {{ t('dashboard.tab_autopilot') }}
            </Link>
        </div>

        <div
            v-if="activeTab !== 'music'"
            class="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-slate-800 bg-slate-900/60 px-4 py-3 text-xs"
        >
            <div class="flex flex-wrap items-center gap-1.5">
                <span class="mr-1 font-semibold text-slate-300">📁 Kategori / Folder Proyek (Opsional):</span>
                <button
                    v-for="preset in categoryPresets"
                    :key="preset"
                    type="button"
                    class="rounded-full border px-2.5 py-1 text-[11px] font-medium transition"
                    :class="
                        projectCategory === preset
                            ? 'border-amber-400 bg-amber-400/20 text-amber-300'
                            : 'border-slate-700 bg-slate-950/60 text-slate-300 hover:border-slate-500'
                    "
                    @click="toggleCategoryPreset(preset)"
                >
                    {{ preset }}
                </button>
            </div>
            <div class="flex items-center gap-2">
                <input
                    v-model="projectCategory"
                    type="text"
                    maxlength="60"
                    placeholder="Atau ketik kategori/channel..."
                    class="w-52 rounded-lg border border-slate-700 bg-slate-950 px-3 py-1.5 text-xs text-slate-100 placeholder-slate-500 focus:border-amber-400 focus:outline-none"
                />
                <button
                    v-if="projectCategory"
                    type="button"
                    class="rounded-lg border border-slate-700 px-2 py-1 text-[11px] text-slate-400 hover:text-slate-200"
                    @click="projectCategory = ''"
                >
                    Reset
                </button>
            </div>
        </div>

        <div v-if="errorMsg" class="mb-4 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-xs text-rose-300">
            {{ errorMsg }}
        </div>

        <!-- TAB VIDEO AI -->
        <section v-if="activeTab === 'video'" class="space-y-5">
            <template v-if="!selectedNiche">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <p class="text-sm text-slate-300">{{ t('dashboard.video_ai_intro') }}</p>
                    <input
                        v-model="nicheQuery"
                        type="search"
                        :placeholder="t('dashboard.search_niche')"
                        class="w-full max-w-xs rounded-xl border border-slate-800 bg-slate-900 px-3.5 py-2 text-xs text-slate-100 focus:border-amber-400 focus:outline-none"
                    />
                </div>

                <div v-if="catalogStore.loading" class="text-xs text-slate-400">{{ t('app.loading') }}</div>
                <div
                    v-else-if="filteredNiches.length === 0"
                    class="rounded-xl border border-dashed border-slate-800 p-6 text-center text-xs text-slate-400"
                >
                    {{ t('dashboard.niche_empty') }}
                </div>
                <div v-else class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <button
                        v-for="niche in filteredNiches"
                        :key="niche.id"
                        type="button"
                        class="rounded-2xl border border-slate-800 bg-slate-900/70 p-4 text-left transition hover:border-amber-400/50 hover:bg-slate-900"
                        @click="
                            selectedNiche = niche;
                            angles = [];
                            projectUuid = null;
                        "
                    >
                        <div class="flex items-start justify-between gap-2">
                            <h3 class="text-sm font-semibold text-slate-100">{{ niche.name }}</h3>
                            <span
                                v-if="niche.badge"
                                class="shrink-0 rounded-full bg-amber-400/15 px-2 py-0.5 text-[10px] font-semibold text-amber-300"
                            >
                                {{ niche.badge }}
                            </span>
                        </div>
                        <p class="mt-2 text-xs leading-relaxed text-slate-400">{{ niche.description }}</p>
                    </button>
                </div>
            </template>

            <template v-else>
                <div class="rounded-2xl border border-slate-800 bg-slate-900/70 p-6">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <button
                            type="button"
                            class="text-xs font-semibold text-amber-300 hover:underline"
                            @click="
                                selectedNiche = null;
                                angles = [];
                            "
                        >
                            {{ t('video_ai.change_niche') }}
                        </button>
                        <span class="rounded-full bg-amber-400/15 px-3 py-1 text-xs font-semibold text-amber-300">
                            {{ selectedNiche.name }}
                        </span>
                    </div>

                    <div class="mt-4 space-y-4">
                        <div>
                            <div class="mb-1 flex items-center justify-between text-xs">
                                <label class="font-medium text-slate-300">{{ t('video_ai.topic_label') }}</label>
                                <span class="text-slate-500">{{ topic.length }}/300</span>
                            </div>
                            <textarea
                                v-model="topic"
                                maxlength="300"
                                rows="3"
                                :placeholder="t('video_ai.topic_placeholder')"
                                class="w-full rounded-xl border border-slate-700 bg-slate-950 p-3 text-sm text-slate-100 focus:border-amber-400 focus:outline-none"
                            />
                        </div>

                        <div v-if="selectedNiche.example_topics?.length" class="flex flex-wrap items-center gap-2 text-xs">
                            <span class="text-slate-400">{{ t('video_ai.quick_examples') }}</span>
                            <button
                                v-for="(ex, idx) in selectedNiche.example_topics"
                                :key="idx"
                                type="button"
                                class="rounded-full border border-slate-700 bg-slate-950 px-3 py-1 text-slate-300 hover:border-amber-400/50 hover:text-amber-300"
                                @click="topic = ex"
                            >
                                {{ ex }}
                            </button>
                        </div>

                        <div class="grid gap-4 sm:grid-cols-2">
                            <div>
                                <label class="mb-1 block text-xs text-slate-400">{{ t('video_ai.language_label') }}</label>
                                <select
                                    v-model="languageCode"
                                    class="w-full rounded-xl border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-slate-100"
                                >
                                    <option v-for="lang in languages" :key="lang.code" :value="lang.code">
                                        {{ lang.native_name }} ({{ lang.name }})
                                    </option>
                                </select>
                            </div>
                            <div class="flex items-end">
                                <button
                                    type="button"
                                    :disabled="busyAngles || !topic.trim()"
                                    class="w-full rounded-xl bg-amber-400 px-5 py-2.5 text-xs font-bold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                                    @click="handleGenerateAngles(openKeyModal)"
                                >
                                    {{ busyAngles ? t('video_ai.generating_angles') : t('video_ai.generate_angles') }}
                                </button>
                            </div>
                        </div>

                        <p v-if="!hasGeminiKey" class="text-xs text-rose-300">
                            {{ t('video_ai.need_gemini_key') }}
                        </p>
                        <p v-if="busyAngles" class="text-xs text-amber-300">
                            {{ t('video_ai.analyzing_topic') }}
                        </p>
                    </div>
                </div>

                <div v-if="angles.length > 0" class="grid gap-4 md:grid-cols-3">
                    <article
                        v-for="(angle, idx) in angles"
                        :key="idx"
                        class="flex flex-col justify-between rounded-2xl border border-slate-800 bg-slate-900/80 p-5"
                    >
                        <div>
                            <span class="text-[11px] font-bold tracking-wider text-amber-400">ANGLE #{{ idx + 1 }}</span>
                            <h3 class="mt-1 text-base font-bold text-slate-100">{{ angle.title }}</h3>
                            <p class="mt-2 text-xs leading-relaxed text-slate-300">{{ angle.perspective }}</p>
                            <blockquote class="mt-3 rounded-xl border border-slate-800 bg-slate-950/70 p-3 text-xs italic text-amber-200">
                                “{{ angle.hook }}”
                            </blockquote>
                        </div>
                        <div class="mt-4 flex flex-col gap-2">
                            <button
                                type="button"
                                class="rounded-xl bg-amber-400 px-4 py-2 text-xs font-bold text-slate-950 hover:bg-amber-300"
                                @click="openDurationPicker(idx)"
                            >
                                {{ t('video_ai.choose_angle') }}
                            </button>
                            <button
                                type="button"
                                class="rounded-xl border border-violet-500/40 bg-violet-500/10 px-3 py-1.5 text-[11px] font-semibold text-violet-200 hover:bg-violet-500/20"
                                @click="focusSeriesWithAngle(idx as 0 | 1 | 2)"
                            >
                                📚 Kembangkan Jadi Seri
                            </button>
                        </div>
                    </article>
                </div>

                <div
                    v-if="angles.length > 0"
                    ref="seriesPanelEl"
                    class="rounded-2xl border border-violet-500/35 bg-gradient-to-br from-slate-900/95 via-violet-950/20 to-slate-900/95 p-5 shadow-lg"
                >
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <span class="rounded-full bg-violet-500/20 px-2.5 py-0.5 text-[10px] font-bold tracking-wider text-violet-300 uppercase">
                                Mode Seri Berkelanjutan (Part 1 – Part {{ Math.max(2, Math.min(50, Math.round(Number(seriesEpisodeCount) || 5))) }})
                            </span>
                            <h3 class="mt-2 text-base font-bold text-slate-100">
                                📚 Buat Cerita Bersambung Otomatis dari 1 Niche &amp; Topik Ini
                            </h3>
                            <p class="mt-1 text-xs leading-relaxed text-slate-400">
                                Tanpa perlu bolak-balik membuat proyek satu per satu. Tentukan sendiri jumlah episode (2 s/d 50 part), AI akan menyusun alur Part 1–N yang saling menyambung dengan Karakter DNA konsisten.
                            </p>
                        </div>
                        <Link
                            href="/series"
                            class="rounded-lg border border-slate-700 bg-slate-900 px-3 py-1.5 text-[11px] font-medium text-slate-300 hover:bg-slate-800"
                        >
                            Lihat Daftar Seri →
                        </Link>
                    </div>

                    <div class="mt-4 grid gap-4 md:grid-cols-2">
                        <div>
                            <label class="mb-1.5 block text-xs font-medium text-slate-300">Sumber Ide Angle</label>
                            <div class="flex flex-wrap gap-1.5">
                                <button
                                    type="button"
                                    class="rounded-lg px-3 py-1.5 text-xs font-semibold transition"
                                    :class="seriesAngleMode === 'all' ? 'bg-violet-400 text-slate-950' : 'border border-slate-700 bg-slate-950 text-slate-300 hover:bg-slate-800'"
                                    @click="seriesAngleMode = 'all'"
                                >
                                    Gabungan 3 Angle ({{ angles.length }})
                                </button>
                                <button
                                    v-for="(ang, idx) in angles"
                                    :key="idx"
                                    type="button"
                                    class="rounded-lg px-3 py-1.5 text-xs font-semibold transition"
                                    :class="seriesAngleMode === idx ? 'bg-violet-400 text-slate-950' : 'border border-slate-700 bg-slate-950 text-slate-300 hover:bg-slate-800'"
                                    @click="seriesAngleMode = idx as 0 | 1 | 2"
                                >
                                    Angle #{{ idx + 1 }}
                                </button>
                            </div>
                        </div>

                        <div>
                            <label class="mb-1.5 block text-xs font-medium text-slate-300">Judul Seri (opsional)</label>
                            <input
                                v-model="seriesTitle"
                                type="text"
                                maxlength="180"
                                placeholder="Kosongkan untuk otomatis dari topik / angle..."
                                class="w-full rounded-xl border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-slate-100 focus:border-violet-400 focus:outline-none"
                            />
                        </div>

                        <div>
                            <label class="mb-1.5 block text-xs font-medium text-slate-300">Jumlah Part / Seri (Bebas: 2 – 50)</label>
                            <div class="flex flex-wrap items-center gap-1.5">
                                <button
                                    v-for="preset in seriesPresets"
                                    :key="preset"
                                    type="button"
                                    class="rounded-lg px-2.5 py-1.5 text-xs font-semibold transition"
                                    :class="Number(seriesEpisodeCount) === preset ? 'bg-amber-400 text-slate-950' : 'border border-slate-700 bg-slate-950 text-slate-300 hover:bg-slate-800'"
                                    @click="seriesEpisodeCount = preset"
                                >
                                    {{ preset }} Part
                                </button>
                                <input
                                    v-model.number="seriesEpisodeCount"
                                    type="number"
                                    min="2"
                                    max="50"
                                    class="w-20 rounded-lg border border-violet-500/50 bg-slate-950 px-2.5 py-1.5 text-center text-xs font-bold text-amber-300 focus:border-amber-400 focus:outline-none"
                                />
                                <span class="text-[11px] text-slate-400">part</span>
                            </div>
                        </div>

                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label class="mb-1.5 block text-xs font-medium text-slate-300">Durasi per Part</label>
                                <select
                                    v-model.number="seriesDurationPerPart"
                                    class="w-full rounded-xl border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-slate-100"
                                >
                                    <option v-for="m in seriesDurations" :key="m" :value="m">
                                        {{ m }} menit / part
                                    </option>
                                </select>
                            </div>
                            <div>
                                <label class="mb-1.5 block text-xs font-medium text-slate-300">Rasio Layar</label>
                                <select
                                    v-model="seriesAspect"
                                    class="w-full rounded-xl border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-slate-100"
                                >
                                    <option value="16:9">16:9 (YouTube Landscape)</option>
                                    <option value="9:16">9:16 (Shorts / Reels / TikTok)</option>
                                </select>
                            </div>
                        </div>
                    </div>

                    <div class="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-slate-800/80 pt-4">
                        <p class="text-[11px] text-slate-400">
                            Setiap part akan memiliki halaman Storyboard, Merger &amp; paket Extension Flow tersendiri yang tetap terhubung ke seri ini.
                        </p>
                        <button
                            type="button"
                            :disabled="busySeries"
                            class="rounded-xl bg-violet-400 px-5 py-2.5 text-xs font-bold text-slate-950 transition hover:bg-violet-300 disabled:opacity-50"
                            @click="handleCreateSeries(openKeyModal)"
                        >
                            {{
                                busySeries
                                    ? `⏳ Menyusun Outline Part 1 – ${Math.max(2, Math.min(50, Math.round(Number(seriesEpisodeCount) || 5)))}...`
                                    : `🚀 Susun Outline Part 1 – ${Math.max(2, Math.min(50, Math.round(Number(seriesEpisodeCount) || 5)))} & Buka Studio Seri →`
                            }}
                        </button>
                    </div>
                </div>
            </template>
        </section>

        <!-- TAB MOTION -->
        <section v-else-if="activeTab === 'motion'" class="space-y-4">
            <p class="text-sm text-slate-300">{{ t('dashboard.motion_intro') }}</p>
            <div class="rounded-xl border border-amber-400/20 bg-amber-400/5 px-4 py-2.5 text-xs text-amber-200">
                {{ t('dashboard.phase_notice_motion') }}
            </div>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <article
                    v-for="style in motionStyles"
                    :key="style.id"
                    class="flex flex-col justify-between rounded-2xl border border-slate-800 bg-slate-900/70 p-4 transition hover:border-amber-400/40"
                >
                    <div class="space-y-3">
                        <MotionStyleThumbnail :renderer="style.renderer" />
                        <div>
                            <div class="flex items-start justify-between gap-2">
                                <h3 class="text-sm font-semibold text-slate-100">{{ style.name }}</h3>
                                <span class="rounded-full bg-emerald-500/15 px-2 py-0.5 text-[10px] font-semibold text-emerald-300">
                                    {{ t('dashboard.motion_ready_badge') }}
                                </span>
                            </div>
                            <p class="mt-1 text-xs font-medium text-amber-300">{{ style.tagline }}</p>
                            <p class="mt-2 text-xs leading-relaxed text-slate-400">{{ style.description }}</p>
                        </div>
                    </div>
                    <button
                        type="button"
                        :disabled="creatingMotion"
                        class="mt-4 rounded-xl bg-amber-400 px-3 py-2 text-xs font-semibold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                        @click="startMotionProject(style.slug)"
                    >
                        {{ t('dashboard.start_motion_btn') }}
                    </button>
                </article>
            </div>
        </section>

        <!-- TAB STUDIO VO (KHUSUS SUARA) -->
        <section v-else-if="activeTab === 'voice'" class="space-y-5">
            <div class="rounded-2xl border border-slate-800 bg-slate-900/70 p-6">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h2 class="text-base font-bold text-slate-100">{{ t('dashboard.voice_card_title') }}</h2>
                        <p class="mt-1 text-xs leading-relaxed text-slate-400">
                            {{ t('dashboard.voice_intro') }}
                        </p>
                    </div>
                    <span class="rounded-full bg-emerald-500/15 px-3 py-1 text-[11px] font-semibold text-emerald-300">
                        {{ t('dashboard.voice_free_badge') }}
                    </span>
                </div>

                <div class="mt-5 grid gap-4 md:grid-cols-12">
                    <div class="md:col-span-6">
                        <label class="mb-1.5 block text-xs font-semibold text-slate-300">
                            {{ t('dashboard.voice_topic_label') }}
                        </label>
                        <input
                            v-model="voiceTopic"
                            type="text"
                            maxlength="300"
                            :placeholder="t('dashboard.voice_topic_placeholder')"
                            class="w-full rounded-xl border border-slate-700 bg-slate-950 px-3.5 py-2.5 text-xs text-slate-100 placeholder:text-slate-500"
                        />
                    </div>
                    <div class="md:col-span-3">
                        <label class="mb-1.5 block text-xs font-semibold text-slate-300">
                            {{ t('dashboard.voice_duration_label') }}
                        </label>
                        <div class="flex items-center gap-2">
                            <input
                                v-model.number="voiceDuration"
                                type="number"
                                min="0.5"
                                max="15"
                                step="0.5"
                                class="w-full rounded-xl border border-slate-700 bg-slate-950 px-3 py-2.5 text-xs text-slate-100"
                            />
                            <span class="text-xs text-slate-400">{{ t('voice_studio.minutes_short') }}</span>
                        </div>
                    </div>
                    <div class="md:col-span-3">
                        <label class="mb-1.5 block text-xs font-semibold text-slate-300">
                            {{ t('video_ai.language_label') }}
                        </label>
                        <select
                            v-model="voiceLanguage"
                            class="w-full rounded-xl border border-slate-700 bg-slate-950 px-3 py-2.5 text-xs text-slate-100"
                        >
                            <option v-for="lang in languages" :key="lang.code" :value="lang.code">
                                {{ lang.native_name }} ({{ lang.name }})
                            </option>
                        </select>
                    </div>
                </div>

                <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            v-for="m in [1, 2, 3, 5, 7, 10]"
                            :key="m"
                            type="button"
                            class="rounded-lg border px-2.5 py-1 text-xs font-medium transition"
                            :class="
                                Number(voiceDuration) === m
                                    ? 'border-amber-400 bg-amber-400/15 text-amber-300'
                                    : 'border-slate-700 text-slate-300 hover:border-slate-500'
                            "
                            @click="voiceDuration = m"
                        >
                            {{ t('voice_studio.duration_unit', { min: m }) }}
                        </button>
                    </div>
                    <button
                        type="button"
                        :disabled="creatingVoice"
                        class="rounded-xl bg-amber-400 px-5 py-2.5 text-xs font-bold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                        @click="startVoiceProject"
                    >
                        {{ creatingVoice ? t('app.loading') : t('dashboard.start_voice_btn') }}
                    </button>
                </div>
            </div>
        </section>

        <!-- TAB VISUALIZER MUSIK & LIRIK -->
        <section v-else-if="activeTab === 'visualizer'" class="space-y-5">
            <div class="rounded-2xl border border-slate-800 bg-slate-900/70 p-6">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h2 class="text-base font-bold text-slate-100">{{ t('dashboard.visualizer_card_title') }}</h2>
                        <p class="mt-1 text-xs leading-relaxed text-slate-400">
                            {{ t('dashboard.visualizer_intro') }}
                        </p>
                    </div>
                    <span class="rounded-full bg-amber-400/15 px-3 py-1 text-[11px] font-semibold text-amber-300">
                        {{ t('dashboard.visualizer_badge') }}
                    </span>
                </div>

                <div class="mt-5 grid gap-4 md:grid-cols-12">
                    <div class="md:col-span-8">
                        <label class="mb-1.5 block text-xs font-semibold text-slate-300">
                            {{ t('dashboard.visualizer_title_label') }}
                        </label>
                        <input
                            v-model="visualizerTitle"
                            type="text"
                            maxlength="200"
                            :placeholder="t('dashboard.visualizer_title_placeholder')"
                            class="w-full rounded-xl border border-slate-700 bg-slate-950 px-3.5 py-2.5 text-xs text-slate-100 placeholder:text-slate-500"
                        />
                    </div>
                    <div class="md:col-span-4">
                        <label class="mb-1.5 block text-xs font-semibold text-slate-300">
                            {{ t('dashboard.visualizer_aspect_label') }}
                        </label>
                        <div class="flex gap-2">
                            <button
                                type="button"
                                class="flex-1 rounded-xl border px-3 py-2 text-xs font-semibold transition"
                                :class="
                                    visualizerAspect === '16:9'
                                        ? 'border-amber-400 bg-amber-400/15 text-amber-300'
                                        : 'border-slate-700 text-slate-300'
                                "
                                @click="visualizerAspect = '16:9'"
                            >
                                16:9 YouTube
                            </button>
                            <button
                                type="button"
                                class="flex-1 rounded-xl border px-3 py-2 text-xs font-semibold transition"
                                :class="
                                    visualizerAspect === '9:16'
                                        ? 'border-amber-400 bg-amber-400/15 text-amber-300'
                                        : 'border-slate-700 text-slate-300'
                                "
                                @click="visualizerAspect = '9:16'"
                            >
                                9:16 Shorts
                            </button>
                        </div>
                    </div>
                </div>

                <div class="mt-5 flex flex-wrap items-center justify-between gap-3 border-t border-slate-800/80 pt-4">
                    <p class="text-xs text-slate-400">{{ t('dashboard.visualizer_features_hint') }}</p>
                    <button
                        type="button"
                        :disabled="creatingVisualizer"
                        class="rounded-xl bg-amber-400 px-5 py-2.5 text-xs font-bold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                        @click="startVisualizerProject"
                    >
                        {{ creatingVisualizer ? t('app.loading') : t('dashboard.start_visualizer_btn') }}
                    </button>
                </div>
            </div>
        </section>

        <!-- TAB PODCAST AI (2 KARAKTER) -->
        <section v-else-if="activeTab === 'podcast'" class="space-y-5">
            <div class="rounded-2xl border border-slate-800 bg-slate-900/70 p-6">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h2 class="text-base font-bold text-slate-100">{{ t('dashboard.podcast_card_title') }}</h2>
                        <p class="mt-1 text-xs leading-relaxed text-slate-400">
                            {{ t('dashboard.podcast_intro') }}
                        </p>
                    </div>
                    <span class="rounded-full bg-amber-400/15 px-3 py-1 text-[11px] font-semibold text-amber-300">
                        {{ t('dashboard.podcast_badge') }}
                    </span>
                </div>

                <div class="mt-5 grid gap-4 md:grid-cols-12">
                    <div class="md:col-span-6">
                        <label class="mb-1.5 block text-xs font-semibold text-slate-300">
                            {{ t('dashboard.podcast_topic_label') }}
                        </label>
                        <input
                            v-model="podcastTopic"
                            type="text"
                            maxlength="300"
                            :placeholder="t('dashboard.podcast_topic_placeholder')"
                            class="w-full rounded-xl border border-slate-700 bg-slate-950 px-3.5 py-2.5 text-xs text-slate-100 placeholder:text-slate-500"
                        />
                    </div>
                    <div class="md:col-span-3">
                        <label class="mb-1.5 block text-xs font-semibold text-slate-300">
                            {{ t('dashboard.podcast_style_label') }}
                        </label>
                        <select
                            v-model="podcastStyle"
                            class="w-full rounded-xl border border-slate-700 bg-slate-950 px-3 py-2.5 text-xs text-slate-100"
                        >
                            <option value="ngobrol_santai">Obrolan Santai (2 Sahabat)</option>
                            <option value="tanya_jawab">Tanya-Jawab / Wawancara</option>
                            <option value="debat_seru">Diskusi / Debat Sehat</option>
                            <option value="kajian_islami">Kajian Islami &amp; Hikmah</option>
                            <option value="storytelling_duo">Storytelling 2 Karakter</option>
                        </select>
                    </div>
                    <div class="md:col-span-3">
                        <label class="mb-1.5 block text-xs font-semibold text-slate-300">
                            {{ t('video_ai.language_label') }}
                        </label>
                        <select
                            v-model="podcastLanguage"
                            class="w-full rounded-xl border border-slate-700 bg-slate-950 px-3 py-2.5 text-xs text-slate-100"
                        >
                            <option v-for="lang in languages" :key="lang.code" :value="lang.code">
                                {{ lang.native_name }} ({{ lang.name }})
                            </option>
                        </select>
                    </div>
                </div>

                <div class="mt-4 grid gap-4 md:grid-cols-12">
                    <div class="md:col-span-7">
                        <label class="mb-1.5 block text-xs font-semibold text-slate-300">
                            {{ t('dashboard.voice_duration_label') }}
                        </label>
                        <div class="flex flex-wrap items-center gap-1.5">
                            <button
                                v-for="m in [1, 2, 3, 5, 7, 10]"
                                :key="m"
                                type="button"
                                class="rounded-lg border px-2.5 py-1.5 text-xs font-medium transition"
                                :class="
                                    Number(podcastDuration) === m
                                        ? 'border-amber-400 bg-amber-400/15 text-amber-300'
                                        : 'border-slate-700 text-slate-300 hover:border-slate-500'
                                "
                                @click="podcastDuration = m"
                            >
                                {{ t('voice_studio.duration_unit', { min: m }) }}
                            </button>
                            <input
                                v-model.number="podcastDuration"
                                type="number"
                                min="0.5"
                                max="15"
                                step="0.5"
                                class="w-20 rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-xs text-slate-100"
                            />
                            <span class="text-xs text-slate-400">{{ t('voice_studio.minutes_short') }}</span>
                        </div>
                    </div>
                    <div class="md:col-span-5">
                        <label class="mb-1.5 block text-xs font-semibold text-slate-300">
                            {{ t('dashboard.visualizer_aspect_label') }}
                        </label>
                        <div class="flex gap-2">
                            <button
                                type="button"
                                class="flex-1 rounded-xl border px-3 py-2 text-xs font-semibold transition"
                                :class="
                                    podcastAspect === '16:9'
                                        ? 'border-amber-400 bg-amber-400/15 text-amber-300'
                                        : 'border-slate-700 text-slate-300'
                                "
                                @click="podcastAspect = '16:9'"
                            >
                                16:9 YouTube
                            </button>
                            <button
                                type="button"
                                class="flex-1 rounded-xl border px-3 py-2 text-xs font-semibold transition"
                                :class="
                                    podcastAspect === '9:16'
                                        ? 'border-amber-400 bg-amber-400/15 text-amber-300'
                                        : 'border-slate-700 text-slate-300'
                                "
                                @click="podcastAspect = '9:16'"
                            >
                                9:16 Shorts
                            </button>
                        </div>
                    </div>
                </div>

                <div class="mt-5 flex flex-wrap items-center justify-between gap-3 border-t border-slate-800/80 pt-4">
                    <p class="text-xs text-slate-400">{{ t('dashboard.podcast_features_hint') }}</p>
                    <button
                        type="button"
                        :disabled="creatingPodcast"
                        class="rounded-xl bg-amber-400 px-5 py-2.5 text-xs font-bold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                        @click="startPodcastProject"
                    >
                        {{ creatingPodcast ? t('app.loading') : t('dashboard.start_podcast_btn') }}
                    </button>
                </div>
            </div>
        </section>

        <!-- TAB ALBUM & MUSIK AI -->
        <section v-if="activeTab === 'music'" class="rounded-2xl border border-slate-800 bg-slate-900/70 p-6">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div class="max-w-2xl space-y-2">
                    <h2 class="text-lg font-bold text-amber-400">🎵 Studio Musik AI (MuGen) &amp; 1 Ide → Album Video Clip MP4</h2>
                    <p class="text-xs leading-relaxed text-slate-300">
                        Buat lagu AI utuh (2 variasi MP3 vokal atau instrumental), buat soundtrack khusus dari naskah Video AI Anda, atau cukup tulis <strong>1 Ide Album</strong> untuk menghasilkan Tracklist lengkap, lirik, prompt musik MuGen, prompt video klip konsisten (Cloudflare Gratis / Google Flow Extension), dan kompilasi otomatis menjadi <strong>1 Album Utuh MP4 + Chapter YouTube</strong>.
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Link
                        href="/music"
                        class="rounded-xl bg-amber-400 px-5 py-3 text-xs font-extrabold text-slate-950 hover:bg-amber-300"
                    >
                        🚀 Buka Studio Musik &amp; Album →
                    </Link>
                </div>
            </div>
        </section>

        <!-- TAB STUDIO IKLAN PRODUK PER-DETIK -->
        <section v-if="activeTab === 'ad'" class="space-y-4 rounded-2xl border border-emerald-500/30 bg-slate-900/70 p-6">
            <div>
                <h2 class="text-lg font-bold text-emerald-300">📢 Studio Iklan Produk &amp; Spec Ad (Beat Sheet Per-Detik)</h2>
                <p class="mt-1 text-xs leading-relaxed text-slate-300">
                    Buat iklan promo 15–30 detik yang presisi per detik untuk <strong>Unboxing, Fashion (Baju/Jas/Sepatu), Kuliner (Makanan/Minuman), Katalog Multi-Produk, maupun Aplikasi (Mockup HP)</strong> — lengkap dengan garis cahaya brand, auto-zoom detail produk, audio musik + SFX ketukan otomatis, serta bisa upload foto/video I2V sendiri atau generate gambar AI.
                </p>
            </div>

            <div class="grid gap-2.5 sm:grid-cols-2 lg:grid-cols-5">
                <button
                    v-for="cat in [
                        { id: 'unboxing', icon: '📦', name: 'Unboxing & Launching', desc: 'Reveal kemasan, spotlight produk & zoom detail' },
                        { id: 'fashion', icon: '👔', name: 'Fashion & Apparel', desc: 'Baju, jas, sepatu, tas + zoom bahan & combo' },
                        { id: 'food', icon: '🍔', name: 'Kuliner & Minuman', desc: 'Menu segar, paket hemat & badge promo hangat' },
                        { id: 'catalog', icon: '🛍️', name: 'Katalog Multi-Produk', desc: 'Tampilkan beberapa item & bundle harga coret' },
                        { id: 'app', icon: '📱', name: 'Aplikasi / SaaS', desc: 'Mockup layar HP + ketukan jari & rute ala spec ad' },
                    ]"
                    :key="cat.id"
                    type="button"
                    class="rounded-xl border p-3 text-left transition"
                    :class="adCategory === cat.id ? 'border-emerald-400 bg-emerald-500/15' : 'border-slate-800 bg-slate-950/60 hover:border-slate-600'"
                    @click="adCategory = cat.id as typeof adCategory"
                >
                    <div class="text-sm font-bold text-slate-100">{{ cat.icon }} {{ cat.name }}</div>
                    <p class="mt-1 text-[11px] text-slate-400">{{ cat.desc }}</p>
                </button>
            </div>

            <div class="grid gap-4 md:grid-cols-12">
                <label class="space-y-1 md:col-span-4">
                    <span class="block text-xs font-semibold text-slate-300">Nama Brand / Toko (Opsional)</span>
                    <input
                        v-model="adBrand"
                        type="text"
                        placeholder="Mis. Aura Kicks / Kopi Senja"
                        class="w-full rounded-xl border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-slate-100"
                    />
                </label>
                <label class="space-y-1 md:col-span-5">
                    <span class="block text-xs font-semibold text-slate-300">Produk / Konsep Iklan (Opsional)</span>
                    <input
                        v-model="adBrief"
                        type="text"
                        placeholder="Mis. Jas slimfit hitam premium + sepatu kulit promo 40%"
                        class="w-full rounded-xl border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-slate-100"
                    />
                </label>
                <div class="space-y-1 md:col-span-3">
                    <span class="block text-xs font-semibold text-slate-300">Rasio Layar</span>
                    <div class="flex gap-2">
                        <button
                            type="button"
                            class="flex-1 rounded-xl border px-3 py-2 text-xs font-semibold"
                            :class="adAspect === '16:9' ? 'border-emerald-400 bg-emerald-400/15 text-emerald-300' : 'border-slate-700 text-slate-300'"
                            @click="adAspect = '16:9'"
                        >
                            16:9
                        </button>
                        <button
                            type="button"
                            class="flex-1 rounded-xl border px-3 py-2 text-xs font-semibold"
                            :class="adAspect === '9:16' ? 'border-emerald-400 bg-emerald-400/15 text-emerald-300' : 'border-slate-700 text-slate-300'"
                            @click="adAspect = '9:16'"
                        >
                            9:16
                        </button>
                    </div>
                </div>
            </div>

            <div class="flex justify-end border-t border-slate-800/80 pt-3">
                <button
                    type="button"
                    :disabled="creatingAd"
                    class="rounded-xl bg-emerald-400 px-5 py-2.5 text-xs font-extrabold text-slate-950 hover:bg-emerald-300 disabled:opacity-50"
                    @click="startAdProject"
                >
                    {{ creatingAd ? t('app.loading') : '🚀 Buka Studio Iklan Per-Detik →' }}
                </button>
            </div>
        </section>

        <!-- Modal Durasi Video AI -->
        <div
            v-if="showDurationModal"
            class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 p-4 backdrop-blur-sm"
            role="dialog"
            aria-modal="true"
        >
            <div class="w-full max-w-md rounded-2xl border border-slate-800 bg-slate-900 p-6 shadow-2xl">
                <div class="flex items-center justify-between border-b border-slate-800 pb-3">
                    <h2 class="text-base font-bold text-amber-400">{{ t('video_ai.duration_modal_title') }}</h2>
                    <button
                        type="button"
                        :disabled="busyScript"
                        class="rounded-lg border border-slate-700 px-2.5 py-1 text-xs text-slate-300"
                        @click="showDurationModal = false"
                    >
                        {{ t('app.close') }}
                    </button>
                </div>

                <div v-if="busyScript" class="py-8 text-center text-xs text-amber-300">
                    {{ t('video_ai.generating_script') }}
                </div>
                <div v-else class="mt-4 grid grid-cols-2 gap-2.5 sm:grid-cols-4">
                    <button
                        v-for="min in durations"
                        :key="min"
                        type="button"
                        class="rounded-xl border border-slate-700 bg-slate-950 py-3 text-xs font-semibold text-slate-200 hover:border-amber-400 hover:bg-amber-400/10 hover:text-amber-300"
                        @click="handleSelectDuration(min)"
                    >
                        {{ t('video_ai.duration_unit', { min }) }}
                    </button>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
