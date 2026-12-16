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
const showMobileMenu = ref(false);
const dismissStorageNotice = ref(false);

const currentPath = computed(() => (page.url || '').split('?')[0]);
const storageInfo = computed(() => authStore.user?.storage_info ?? null);
const showStorageWarning = computed(() => {
    const info = storageInfo.value;
    if (!info) return false;
    if (info.pct >= 85) return true;
    if (dismissStorageNotice.value) return false;
    return !info.drive_connected || info.pct >= 70;
});

watch(currentPath, () => {
    showMobileMenu.value = false;
});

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
        <header class="relative z-40 border-b border-slate-800/80 bg-slate-950/90 backdrop-blur-md md:sticky md:top-0">
            <div class="mx-auto flex max-w-7xl items-center justify-between gap-3 px-4 py-2.5 md:flex-wrap md:py-3">
                <Link href="/" class="flex items-center gap-2.5">
                    <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-amber-400 text-xs font-black text-slate-950">
                        SP
                    </span>
                    <span class="text-sm font-bold tracking-tight text-amber-400 sm:text-base">{{ t('app.name') }}</span>
                </Link>

                <!-- MOBILE COMPACT TOP ACTIONS (not sticky so screen stays spacious!) -->
                <div class="flex items-center gap-2 md:hidden">
                    <button
                        type="button"
                        class="flex items-center gap-1 rounded-lg border border-amber-400/35 bg-amber-400/10 px-2.5 py-1.5 text-[11px] font-bold text-amber-300"
                        @click="showTopupModal = true"
                    >
                        <span>💎 {{ authStore.user?.credit_balance ?? 0 }}</span>
                        <span class="rounded bg-amber-400 px-1 py-0.5 text-[9px] font-extrabold text-slate-950">+</span>
                    </button>
                    <button
                        type="button"
                        aria-label="Buka Menu Navigasi"
                        class="relative flex h-9 w-9 items-center justify-center rounded-lg border border-slate-700 bg-slate-900 text-slate-200 hover:border-amber-400"
                        @click="showMobileMenu = !showMobileMenu"
                    >
                        <svg v-if="!showMobileMenu" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16" />
                        </svg>
                        <svg v-else class="h-5 w-5 text-amber-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                        <span
                            v-if="(authStore.user?.key_counts.gemini ?? 0) === 0"
                            class="absolute -right-0.5 -top-0.5 h-2 w-2 rounded-full bg-rose-500"
                        />
                    </button>
                </div>

                <!-- DESKTOP FULL NAVIGATION (unchanged on md+) -->
                <nav class="hidden flex-wrap items-center gap-2 text-xs md:flex">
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

        <main class="mx-auto max-w-7xl px-4 pt-4 pb-24 md:pt-6">
            <!-- VPS Disk & 7-Day Retention Safety Notice -->
            <div
                v-if="showStorageWarning && storageInfo"
                class="mb-4 flex flex-wrap items-center justify-between gap-2.5 rounded-xl border px-3.5 py-2.5 text-xs"
                :class="
                    storageInfo.pct >= 85
                        ? 'border-rose-500/45 bg-rose-950/35 text-rose-200'
                        : 'border-amber-500/40 bg-amber-950/25 text-amber-200'
                "
            >
                <div class="flex-1 space-y-0.5">
                    <p class="font-bold">
                        <template v-if="storageInfo.pct >= 85">
                            🚨 Kapasitas Penyimpanan VPS Hampir Penuh ({{ storageInfo.used_mb }} MB / {{ storageInfo.max_gb }} GB · {{ storageInfo.pct }}%)
                        </template>
                        <template v-else-if="!storageInfo.drive_connected">
                            ⚠️ Wajib Hubungkan Google Drive — Retensi File VPS Hanya 7 Hari!
                        </template>
                        <template v-else>
                            ⏳ Peringatan Disk VPS ({{ storageInfo.pct }}% Terpakai · {{ storageInfo.used_mb }} MB)
                        </template>
                    </p>
                    <p class="text-[11px] opacity-90">
                        <template v-if="!storageInfo.drive_connected">
                            Demi menjaga disk server tetap aman, segera hubungkan <strong>Google Drive</strong> agar semua audio, gambar &amp; video MP4 otomatis di-backup (salinan lokal VPS otomatis dibersihkan tiap <strong>7 hari</strong>).
                        </template>
                        <template v-else>
                            Salinan file lokal yang sudah aman di Google Drive ({{ storageInfo.drive_email }}) otomatis dibersihkan setelah <strong>{{ storageInfo.retention_days }} hari</strong>, atau Anda dapat membersihkan lebih cepat di menu Proyek.
                        </template>
                    </p>
                </div>
                <div class="flex items-center gap-2">
                    <a
                        v-if="!storageInfo.drive_connected && storageInfo.drive_oauth_ready"
                        href="/auth/google-drive/redirect"
                        class="rounded-lg bg-amber-400 px-3 py-1.5 text-[11px] font-bold text-slate-950 hover:bg-amber-300"
                    >
                        ☁️ Hubungkan Drive
                    </a>
                    <Link
                        v-else
                        href="/projects"
                        class="rounded-lg border border-amber-400/50 bg-amber-400/15 px-3 py-1.5 text-[11px] font-bold text-amber-200 hover:bg-amber-400/25"
                    >
                        Kelola Arsip
                    </Link>
                    <button
                        v-if="storageInfo.pct < 85"
                        type="button"
                        class="rounded-lg px-2 py-1 text-[11px] opacity-70 hover:opacity-100"
                        title="Tutup sementara"
                        @click="dismissStorageNotice = true"
                    >
                        ✕
                    </button>
                </div>
            </div>

            <slot
                :open-key-modal="openKeyModal"
                :open-topup="() => (showTopupModal = true)"
                :open-extension-modal="() => (showExtensionModal = true)"
            />
        </main>

        <!-- MOBILE HAMBURGER DRAWER SHEET -->
        <div
            v-if="showMobileMenu"
            class="fixed inset-0 z-50 flex flex-col justify-end bg-black/70 backdrop-blur-sm md:hidden"
            @click.self="showMobileMenu = false"
        >
            <div class="max-h-[85vh] overflow-y-auto rounded-t-3xl border-t border-slate-800 bg-slate-950 px-4 pt-4 pb-8 shadow-2xl">
                <div class="mx-auto mb-3 h-1 w-12 rounded-full bg-slate-700" />
                <div class="mb-4 flex items-center justify-between gap-3">
                    <div class="flex items-center gap-2.5">
                        <img
                            v-if="authStore.user?.avatar_url"
                            :src="authStore.user.avatar_url"
                            :alt="authStore.user.name"
                            class="h-9 w-9 rounded-full object-cover"
                        />
                        <span v-else class="flex h-9 w-9 items-center justify-center rounded-full bg-amber-400 text-xs font-black text-slate-950">SP</span>
                        <div>
                            <p class="text-xs font-bold text-slate-100">{{ authStore.user?.name || t('app.name') }}</p>
                            <p class="text-[11px] text-amber-300">
                                {{ t('header.credits_label') }}: {{ authStore.user?.credit_balance ?? 0 }}
                            </p>
                        </div>
                    </div>
                    <div class="flex items-center gap-1.5">
                        <button
                            type="button"
                            class="rounded-lg bg-amber-400 px-2.5 py-1.5 text-[11px] font-bold text-slate-950"
                            @click="showMobileMenu = false; showTopupModal = true"
                        >
                            {{ t('header.topup') }}
                        </button>
                        <button
                            type="button"
                            class="rounded-lg border border-slate-700 px-2.5 py-1.5 text-[11px] font-semibold text-slate-300"
                            @click="showMobileMenu = false"
                        >
                            ✕
                        </button>
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-2 text-xs">
                    <Link
                        href="/"
                        class="flex items-center gap-2 rounded-xl border border-amber-500/35 bg-amber-500/10 p-3 font-semibold text-amber-200"
                        @click="showMobileMenu = false"
                    >
                        <span>✨ Studio Buat</span>
                    </Link>
                    <Link
                        href="/projects"
                        class="flex items-center justify-between rounded-xl border border-slate-800 bg-slate-900 p-3 font-semibold text-slate-200"
                        @click="showMobileMenu = false"
                    >
                        <span>📁 {{ t('header.my_projects') }}</span>
                        <span class="rounded-full bg-slate-800 px-1.5 py-0.5 text-[10px]">{{ authStore.user?.project_count ?? 0 }}</span>
                    </Link>
                    <Link
                        href="/series"
                        class="flex items-center gap-2 rounded-xl border border-violet-500/35 bg-violet-500/10 p-3 font-semibold text-violet-200"
                        @click="showMobileMenu = false"
                    >
                        <span>📚 Seri Video</span>
                    </Link>
                    <Link
                        href="/music"
                        class="flex items-center gap-2 rounded-xl border border-sky-500/35 bg-sky-500/10 p-3 font-semibold text-sky-200"
                        @click="showMobileMenu = false"
                    >
                        <span>🎵 Musik &amp; Album</span>
                    </Link>
                    <Link
                        href="/autopilot"
                        class="flex items-center gap-2 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 font-semibold text-emerald-300"
                        @click="showMobileMenu = false"
                    >
                        <span>🗓 {{ t('header.autopilot') }}</span>
                    </Link>
                    <Link
                        href="/youtube"
                        class="flex items-center gap-2 rounded-xl border border-rose-500/35 bg-rose-500/10 p-3 font-semibold text-rose-200"
                        @click="showMobileMenu = false"
                    >
                        <span>📺 YouTube</span>
                    </Link>
                    <Link
                        v-if="authStore.user?.role === 'admin'"
                        href="/admin"
                        class="col-span-2 flex items-center justify-center gap-2 rounded-xl border border-amber-400/40 bg-amber-400/15 p-3 font-bold text-amber-300"
                        @click="showMobileMenu = false"
                    >
                        <span>🛡️ {{ t('admin.nav_btn') }}</span>
                    </Link>
                </div>

                <div class="mt-3 grid grid-cols-2 gap-2 border-t border-slate-800 pt-3 text-xs">
                    <button
                        type="button"
                        class="flex items-center justify-between rounded-xl border border-slate-800 bg-slate-900 p-2.5 font-medium text-slate-200"
                        @click="showMobileMenu = false; openKeyModal('gemini')"
                    >
                        <span>{{ t('header.google_keys') }}</span>
                        <span
                            class="rounded-full px-1.5 py-0.5 text-[10px] font-bold"
                            :class="(authStore.user?.key_counts.gemini ?? 0) > 0 ? 'bg-emerald-500/20 text-emerald-300' : 'bg-rose-500/20 text-rose-300'"
                        >
                            {{ authStore.user?.key_counts.gemini ?? 0 }}/{{ authStore.user?.key_counts.max ?? 10 }}
                        </span>
                    </button>
                    <button
                        type="button"
                        class="flex items-center justify-between rounded-xl border border-slate-800 bg-slate-900 p-2.5 font-medium text-slate-200"
                        @click="showMobileMenu = false; openKeyModal('cloudflare')"
                    >
                        <span>{{ t('header.cloudflare_keys') }}</span>
                        <span
                            class="rounded-full px-1.5 py-0.5 text-[10px] font-bold"
                            :class="(authStore.user?.key_counts.cloudflare ?? 0) > 0 ? 'bg-emerald-500/20 text-emerald-300' : 'bg-slate-800 text-slate-300'"
                        >
                            {{ authStore.user?.key_counts.cloudflare ?? 0 }}/{{ authStore.user?.key_counts.max ?? 10 }}
                        </span>
                    </button>
                    <button
                        type="button"
                        class="rounded-xl border border-slate-800 bg-slate-900 p-2.5 text-left font-medium text-slate-200"
                        @click="showMobileMenu = false; showHelpModal = true"
                    >
                        📖 {{ t('header.tutorial') }}
                    </button>
                    <button
                        type="button"
                        class="rounded-xl border border-slate-800 bg-slate-900 p-2.5 text-left font-medium text-slate-200"
                        @click="showMobileMenu = false; showAnnouncementModal = true"
                    >
                        📢 {{ t('header.updates') }}
                    </button>
                    <button
                        type="button"
                        class="rounded-xl border border-slate-800 bg-slate-900 p-2.5 text-left font-medium text-slate-200"
                        @click="showMobileMenu = false; pwaStore.triggerInstall()"
                    >
                        📲 {{ pwaStore.isInstalled ? t('header.app_installed') : t('header.install_app') }}
                    </button>
                    <button
                        type="button"
                        class="rounded-xl border border-amber-400/35 bg-amber-400/10 p-2.5 text-left font-medium text-amber-300"
                        @click="showMobileMenu = false; showExtensionModal = true"
                    >
                        🧩 Extension Flow
                    </button>
                </div>

                <div class="mt-3 flex items-center justify-between gap-2 border-t border-slate-800 pt-3 text-xs">
                    <button
                        type="button"
                        class="rounded-xl border border-slate-800 px-3 py-2 font-semibold text-slate-300 uppercase"
                        @click="toggleLocale"
                    >
                        🌐 Bahasa: {{ authStore.user?.locale ?? 'id' }}
                    </button>
                    <button
                        type="button"
                        class="rounded-xl border border-rose-500/35 bg-rose-500/10 px-4 py-2 font-bold text-rose-300"
                        @click="logout"
                    >
                        {{ t('app.logout') }}
                    </button>
                </div>
            </div>
        </div>

        <!-- MOBILE BOTTOM NAVIGATION BAR (sleek app-like bar, spacious viewport!) -->
        <nav class="fixed inset-x-0 bottom-0 z-40 border-t border-slate-800/90 bg-slate-950/95 px-2 pb-[env(safe-area-inset-bottom)] backdrop-blur-lg md:hidden">
            <div class="mx-auto grid h-16 max-w-md grid-cols-5 items-center text-[10px] font-semibold">
                <Link
                    href="/projects"
                    class="flex flex-col items-center justify-center gap-1 py-1 transition"
                    :class="currentPath.startsWith('/projects') ? 'text-amber-300' : 'text-slate-400 hover:text-slate-200'"
                >
                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 7a2 2 0 012-2h4l2 2h8a2 2 0 012 2v8a2 2 0 01-2 2H5a2 2 0 01-2-2V7z" />
                    </svg>
                    <span>Proyek</span>
                </Link>

                <Link
                    href="/music"
                    class="flex flex-col items-center justify-center gap-1 py-1 transition"
                    :class="currentPath.startsWith('/music') || currentPath.startsWith('/albums') ? 'text-sky-300' : 'text-slate-400 hover:text-slate-200'"
                >
                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 19V6l12-3v13M9 19a2 2 0 11-4 0 2 2 0 014 0zm12-3a2 2 0 11-4 0 2 2 0 014 0z" />
                    </svg>
                    <span>Musik</span>
                </Link>

                <Link
                    href="/"
                    class="flex flex-col items-center justify-center"
                >
                    <span
                        class="-mt-5 flex h-12 w-12 items-center justify-center rounded-full shadow-lg ring-4 ring-slate-950 transition"
                        :class="currentPath === '/' ? 'bg-amber-300 text-slate-950' : 'bg-amber-400 text-slate-950 hover:bg-amber-300'"
                    >
                        <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 5v14m-7-7h14" />
                        </svg>
                    </span>
                    <span class="mt-0.5 text-[10px] font-bold" :class="currentPath === '/' ? 'text-amber-300' : 'text-slate-300'">Buat</span>
                </Link>

                <Link
                    href="/autopilot"
                    class="flex flex-col items-center justify-center gap-1 py-1 transition"
                    :class="currentPath.startsWith('/autopilot') ? 'text-emerald-300' : 'text-slate-400 hover:text-slate-200'"
                >
                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                    </svg>
                    <span>Autopilot</span>
                </Link>

                <button
                    type="button"
                    class="relative flex flex-col items-center justify-center gap-1 py-1 transition"
                    :class="showMobileMenu || currentPath.startsWith('/youtube') || currentPath.startsWith('/series') || currentPath.startsWith('/admin') ? 'text-amber-300' : 'text-slate-400 hover:text-slate-200'"
                    @click="showMobileMenu = !showMobileMenu"
                >
                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16" />
                    </svg>
                    <span>Menu</span>
                </button>
            </div>
        </nav>

        <a
            v-if="siteProps.support_whatsapp_url?.url"
            :href="siteProps.support_whatsapp_url.url"
            target="_blank"
            rel="noopener noreferrer"
            class="fixed right-3 bottom-20 z-30 inline-flex items-center gap-2 rounded-full bg-emerald-500 px-3.5 py-2 text-xs font-bold text-slate-950 shadow-lg transition hover:bg-emerald-400 md:right-5 md:bottom-5 md:px-4 md:py-2.5"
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
