<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppLayout from '@/Layouts/AppLayout.vue';
import { api } from '@/lib/api';
import { useAuthStore } from '@/stores/auth';
import { useCatalogStore } from '@/stores/catalog';

const page = usePage();
const { t } = useI18n();
const authStore = useAuthStore();
const catalogStore = useCatalogStore();

const activeTab = ref<'video' | 'motion'>('video');
const nicheQuery = ref('');
const creatingMotion = ref(false);

async function startMotionProject(styleSlug: string): Promise<void> {
    if (creatingMotion.value) {
        return;
    }
    creatingMotion.value = true;
    try {
        const res = await api.createProject({
            type: 'motion',
            motion_style_slug: styleSlug,
            aspect_ratio: '9:16',
        });
        router.visit(`/motion/${res.project.uuid}`);
    } finally {
        creatingMotion.value = false;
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
    return list.filter(
        (n) => n.name.toLowerCase().includes(q) || n.description.toLowerCase().includes(q),
    );
});

const motionStyles = computed(() => catalogStore.catalog?.motion_styles ?? []);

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
                    <span
                        :class="
                            (authStore.user?.key_counts.gemini ?? 0) > 0 ? 'text-emerald-300' : 'text-rose-300'
                        "
                    >
                        {{
                            (authStore.user?.key_counts.gemini ?? 0) > 0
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
                    <span
                        :class="
                            (authStore.user?.key_counts.cloudflare ?? 0) > 0 ? 'text-emerald-300' : 'text-slate-300'
                        "
                    >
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

        <div class="mb-6 flex gap-2 border-b border-slate-800 pb-3">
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
        </div>

        <section v-if="activeTab === 'video'" class="space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="text-sm text-slate-300">{{ t('dashboard.video_ai_intro') }}</p>
                <input
                    v-model="nicheQuery"
                    type="search"
                    :placeholder="t('dashboard.search_niche')"
                    class="w-full max-w-xs rounded-xl border border-slate-800 bg-slate-900 px-3.5 py-2 text-xs text-slate-100 focus:border-amber-400 focus:outline-none"
                />
            </div>

            <div class="rounded-xl border border-amber-400/20 bg-amber-400/5 px-4 py-2.5 text-xs text-amber-200">
                {{ t('dashboard.phase_notice_video') }}
            </div>

            <div v-if="catalogStore.loading" class="text-xs text-slate-400">{{ t('app.loading') }}</div>
            <div v-else-if="filteredNiches.length === 0" class="rounded-xl border border-dashed border-slate-800 p-6 text-center text-xs text-slate-400">
                {{ t('dashboard.niche_empty') }}
            </div>
            <div v-else class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <article
                    v-for="niche in filteredNiches"
                    :key="niche.id"
                    class="rounded-2xl border border-slate-800 bg-slate-900/70 p-4 transition hover:border-amber-400/40"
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
                </article>
            </div>
        </section>

        <section v-else class="space-y-4">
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
                    <div>
                        <div class="flex items-start justify-between gap-2">
                            <h3 class="text-sm font-semibold text-slate-100">{{ style.name }}</h3>
                            <span
                                class="rounded-full px-2 py-0.5 text-[10px] font-semibold"
                                :class="
                                    style.renderer === 'stickman' || style.renderer === 'flat'
                                        ? 'bg-emerald-500/15 text-emerald-300'
                                        : 'bg-slate-800 text-slate-400'
                                "
                            >
                                {{
                                    style.renderer === 'stickman' || style.renderer === 'flat'
                                        ? t('dashboard.motion_ready_badge')
                                        : t('dashboard.motion_soon_badge')
                                }}
                            </span>
                        </div>
                        <p class="mt-1 text-xs font-medium text-amber-300">{{ style.tagline }}</p>
                        <p class="mt-2 text-xs leading-relaxed text-slate-400">{{ style.description }}</p>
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
    </AppLayout>
</template>
