<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import AnnouncementModal from '@/Components/AnnouncementModal.vue';
import HelpTutorialModal from '@/Components/HelpTutorialModal.vue';
import InstallExtensionModal from '@/Components/InstallExtensionModal.vue';
import InstallGuideModal from '@/Components/InstallGuideModal.vue';
import KeyModal from '@/Components/KeyModal.vue';
import TopupModal from '@/Components/TopupModal.vue';
import WhatsAppOnboardingModal from '@/Components/WhatsAppOnboardingModal.vue';
import { useAuthStore } from '@/stores/auth';
import { usePwaStore } from '@/stores/pwa';
import type { AnnouncementItem, ApiKeyProviderName, AuthUser, QuotaGuideRow } from '@/types/studio';

const page = usePage();
const { t } = useI18n();
const authStore = useAuthStore();
const pwaStore = usePwaStore();

const showKeyModal = ref(false);
const keyProvider = ref<ApiKeyProviderName>('gemini');
const showAnnouncementModal = ref(false);
const showTopupModal = ref(false);
const showHelpModal = ref(false);
const showExtensionModal = ref(false);

const sharedAuthUser = computed(() => (page.props.auth as { user: AuthUser | null } | undefined)?.user ?? null);
const needsWaOnboarding = computed(
    () => Boolean(authStore.user && authStore.user.role !== 'admin' && !authStore.user.phone_wa),
);
const latestAnnouncement = computed(() => (page.props.latest_announcement as AnnouncementItem | null) ?? null);
const siteProps = computed(
    () =>
        (page.props.site as {
            support_whatsapp_url?: { url?: string; label?: string };
            tutorial_url?: { url?: string; video_url?: string };
            api_quota_guide?: { gemini?: QuotaGuideRow[]; cloudflare?: QuotaGuideRow[] };
        }) ?? {},
);

watch(
    sharedAuthUser,
    (val) => {
        authStore.syncFromInertia(val);
    },
    { immediate: true },
);

function checkAndOpenAnnouncement(): void {
    const ann = latestAnnouncement.value;
    const dismissed = authStore.user?.preferences.dismissed_announcement_version ?? 0;
    if (ann && ann.version > dismissed && !needsWaOnboarding.value) {
        showAnnouncementModal.value = true;
    }
}

onMounted(() => {
    checkAndOpenAnnouncement();
});

function openKeyModal(provider: ApiKeyProviderName): void {
    keyProvider.value = provider;
    showKeyModal.value = true;
}

function handleAnnouncementCta(action: string): void {
    if (action === 'open_gemini_keys') {
        openKeyModal('gemini');
    } else if (action === 'open_cloudflare_keys') {
        openKeyModal('cloudflare');
    }
}

function logout(): void {
    router.post('/logout');
}

function toggleLocale(): void {
    const next = authStore.user?.locale === 'en' ? 'id' : 'en';
    authStore.setLocale(next);
}

defineExpose({
    openKeyModal,
    openTopup: () => (showTopupModal.value = true),
    openExtensionModal: () => (showExtensionModal.value = true),
});
</script>

<template>
    <div class="min-h-screen bg-slate-950 text-slate-100">
        <header class="sticky top-0 z-40 border-b border-slate-800/80 bg-slate-950/90 backdrop-blur-md">
            <div class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-3 px-4 py-3">
                <div class="flex items-center gap-3">
                    <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-amber-400 text-xs font-black text-slate-950">
                        SP
                    </span>
                    <span class="text-base font-bold tracking-tight text-amber-400">{{ t('app.name') }}</span>
                </div>

                <nav class="flex flex-wrap items-center gap-2 text-xs">
                    <button
                        type="button"
                        class="rounded-lg border border-slate-800 bg-slate-900 px-3 py-1.5 font-medium text-slate-200 hover:border-slate-700 hover:bg-slate-800"
                        @click="showHelpModal = true"
                    >
                        {{ t('header.tutorial') }}
                    </button>

                    <button
                        type="button"
                        class="rounded-lg border border-slate-800 bg-slate-900 px-3 py-1.5 font-medium text-slate-200 hover:border-slate-700 hover:bg-slate-800"
                        @click="showAnnouncementModal = true"
                    >
                        {{ t('header.updates') }}
                    </button>

                    <button
                        type="button"
                        class="rounded-lg border border-slate-800 bg-slate-900 px-3 py-1.5 font-medium text-slate-200 hover:border-slate-700 hover:bg-slate-800"
                        @click="pwaStore.triggerInstall()"
                    >
                        {{ pwaStore.isInstalled ? t('header.app_installed') : t('header.install_app') }}
                    </button>

                    <button
                        type="button"
                        class="rounded-lg border border-amber-400/35 bg-amber-400/10 px-3 py-1.5 font-medium text-amber-300 hover:bg-amber-400/20"
                        @click="showExtensionModal = true"
                    >
                        🧩 Pasang Extension Flow
                    </button>

                    <button
                        type="button"
                        class="flex items-center gap-1.5 rounded-lg border border-amber-400/30 bg-amber-400/10 px-3 py-1.5 font-semibold text-amber-300 hover:bg-amber-400/20"
                        @click="showTopupModal = true"
                    >
                        <span>{{ t('header.credits_label') }}: {{ authStore.user?.credit_balance ?? 0 }}</span>
                        <span class="rounded bg-amber-400 px-1.5 py-0.5 text-[10px] font-bold text-slate-950">
                            {{ t('header.topup') }}
                        </span>
                    </button>

                    <Link
                        href="/projects"
                        class="flex items-center gap-1.5 rounded-lg border border-slate-800 bg-slate-900 px-3 py-1.5 font-medium text-slate-200 hover:border-slate-700 hover:bg-slate-800"
                    >
                        <span>{{ t('header.my_projects') }}</span>
                        <span class="rounded-full bg-slate-800 px-1.5 py-0.5 text-[10px] text-slate-300">
                            {{ authStore.user?.project_count ?? 0 }}
                        </span>
                    </Link>

                    <Link
                        href="/series"
                        class="flex items-center gap-1.5 rounded-lg border border-violet-500/35 bg-violet-500/10 px-3 py-1.5 font-medium text-violet-200 hover:bg-violet-500/20"
                    >
                        <span>📚 Seri Video</span>
                    </Link>

                    <Link
                        href="/music"
                        class="flex items-center gap-1.5 rounded-lg border border-sky-500/35 bg-sky-500/10 px-3 py-1.5 font-medium text-sky-200 hover:bg-sky-500/20"
                    >
                        <span>🎵 Musik &amp; Album</span>
                    </Link>

                    <Link
                        href="/autopilot"
                        class="flex items-center gap-1.5 rounded-lg border border-emerald-500/30 bg-emerald-500/10 px-3 py-1.5 font-medium text-emerald-300 hover:bg-emerald-500/20"
                    >
                        <span>🗓 {{ t('header.autopilot') }}</span>
                    </Link>

                    <Link
                        href="/youtube"
                        class="flex items-center gap-1.5 rounded-lg border border-rose-500/35 bg-rose-500/10 px-3 py-1.5 font-medium text-rose-200 hover:bg-rose-500/20"
                    >
                        <span>📺 YouTube</span>
                    </Link>

                    <Link
                        v-if="authStore.user?.role === 'admin'"
                        href="/admin"
                        class="rounded-lg border border-amber-400/40 bg-amber-400/10 px-3 py-1.5 font-semibold text-amber-300 hover:bg-amber-400/20"
                    >
                        {{ t('admin.nav_btn') }}
                    </Link>

                    <button
                        type="button"
                        class="flex items-center gap-1.5 rounded-lg border border-slate-800 bg-slate-900 px-3 py-1.5 font-medium text-slate-200 hover:border-slate-700 hover:bg-slate-800"
                        @click="openKeyModal('gemini')"
                    >
                        <span>{{ t('header.google_keys') }}</span>
                        <span
                            class="rounded-full px-1.5 py-0.5 text-[10px] font-semibold"
                            :class="
                                (authStore.user?.key_counts.gemini ?? 0) > 0
                                    ? 'bg-emerald-500/20 text-emerald-300'
                                    : 'bg-rose-500/20 text-rose-300'
                            "
                        >
                            {{ authStore.user?.key_counts.gemini ?? 0 }}/{{ authStore.user?.key_counts.max ?? 10 }}
                        </span>
                    </button>

                    <button
                        type="button"
                        class="flex items-center gap-1.5 rounded-lg border border-slate-800 bg-slate-900 px-3 py-1.5 font-medium text-slate-200 hover:border-slate-700 hover:bg-slate-800"
                        @click="openKeyModal('cloudflare')"
                    >
                        <span>{{ t('header.cloudflare_keys') }}</span>
                        <span
                            class="rounded-full px-1.5 py-0.5 text-[10px] font-semibold"
                            :class="
                                (authStore.user?.key_counts.cloudflare ?? 0) > 0
                                    ? 'bg-emerald-500/20 text-emerald-300'
                                    : 'bg-slate-800 text-slate-300'
                            "
                        >
                            {{ authStore.user?.key_counts.cloudflare ?? 0 }}/{{ authStore.user?.key_counts.max ?? 10 }}
                        </span>
                    </button>

                    <button
                        type="button"
                        class="rounded-lg border border-slate-800 px-2 py-1.5 text-[11px] font-semibold text-slate-400 uppercase hover:text-slate-200"
                        @click="toggleLocale"
                    >
                        {{ authStore.user?.locale ?? 'id' }}
                    </button>

                    <div v-if="authStore.user" class="flex items-center gap-2 border-l border-slate-800 pl-2">
                        <img
                            v-if="authStore.user.avatar_url"
                            :src="authStore.user.avatar_url"
                            :alt="authStore.user.name"
                            class="h-7 w-7 rounded-full object-cover"
                        />
                        <span class="hidden max-w-[120px] truncate font-medium text-slate-200 sm:inline">
                            {{ authStore.user.name }}
                        </span>
                        <button
                            type="button"
                            class="rounded-lg border border-slate-800 px-2.5 py-1 text-slate-300 hover:bg-slate-800"
                            @click="logout"
                        >
                            {{ t('app.logout') }}
                        </button>
                    </div>
                </nav>
            </div>
        </header>

        <main class="mx-auto max-w-7xl px-4 pt-6 pb-24">
            <slot
                :open-key-modal="openKeyModal"
                :open-topup="() => (showTopupModal = true)"
                :open-extension-modal="() => (showExtensionModal = true)"
            />
        </main>

        <a
            v-if="siteProps.support_whatsapp_url?.url"
            :href="siteProps.support_whatsapp_url.url"
            target="_blank"
            rel="noopener noreferrer"
            class="fixed right-5 bottom-5 z-30 inline-flex items-center gap-2 rounded-full bg-emerald-500 px-4 py-2.5 text-xs font-bold text-slate-950 shadow-lg transition hover:bg-emerald-400"
        >
            {{ t('header.live_support') }}
        </a>

        <KeyModal
            :open="showKeyModal"
            :provider="keyProvider"
            :quota-guide="siteProps.api_quota_guide ?? {}"
            :tutorial-video-url="siteProps.tutorial_url?.video_url"
            @close="showKeyModal = false"
        />

        <AnnouncementModal
            :open="showAnnouncementModal"
            :announcement="latestAnnouncement"
            @close="showAnnouncementModal = false"
            @cta="handleAnnouncementCta"
        />

        <TopupModal :open="showTopupModal" @close="showTopupModal = false" />

        <HelpTutorialModal
            :open="showHelpModal"
            :tutorial-video-url="siteProps.tutorial_url?.video_url"
            @close="showHelpModal = false"
        />

        <InstallGuideModal :open="pwaStore.showInstallGuide" @close="pwaStore.showInstallGuide = false" />

        <InstallExtensionModal :open="showExtensionModal" @close="showExtensionModal = false" />

        <WhatsAppOnboardingModal
            :open="needsWaOnboarding"
            @completed="checkAndOpenAnnouncement"
            @logout="logout"
        />
    </div>
</template>
