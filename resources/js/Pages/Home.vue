<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

interface DemoAccount {
    name: string;
    email: string;
    role: string;
    credits: number;
}

interface VisualStyleCard {
    slug: string;
    name: string;
    icon: string;
    description: string;
}

interface MotionStyleCard {
    slug: string;
    name: string;
    tagline: string;
    description: string;
    renderer: string;
}

interface CreditPackageCard {
    slug: string;
    name: string;
    credits: number;
    price_idr: number;
    badge: string | null;
    perks: string[] | null;
}

interface FaqItem {
    id: number;
    topic: string;
    question: string;
    answer_md: string;
}

const props = defineProps<{
    demoAccounts?: DemoAccount[];
    visualStyles?: VisualStyleCard[];
    motionStyles?: MotionStyleCard[];
    creditPackages?: CreditPackageCard[];
    faqs?: FaqItem[];
    languagesCount?: number;
    nichesCount?: number;
}>();

const page = usePage();
const { t, locale } = useI18n();
const loadingEmail = ref<string | null>(null);
const previewMode = ref<'video' | 'motion' | 'ad' | 'voice' | 'music' | 'loop' | 'autopilot'>('video');
const catalogTab = ref<'visual' | 'motion'>('visual');

const flashError = computed(() => (page.props.flash as { error?: string | null } | undefined)?.error ?? null);
const studioConfig = computed(
    () => (page.props.studio as { free_renders_per_day?: number } | undefined) ?? { free_renders_per_day: 2 },
);

const langCount = computed(() => (props.languagesCount && props.languagesCount > 0 ? props.languagesCount : 15));
const freeRenders = computed(() => studioConfig.value.free_renders_per_day ?? 2);

const visualList = computed<VisualStyleCard[]>(() =>
    props.visualStyles && props.visualStyles.length > 0
        ? props.visualStyles
        : [
              { slug: 'sinematik-realistis', name: 'Sinematik Realistis', icon: 'film', description: 'Tampilan film dokumenter 35mm dramatis.' },
              { slug: 'stickman-putih', name: 'Stickman Putih (2D)', icon: 'user', description: 'Ilustrasi 2D minimal kepala putih ekspresif.' },
              { slug: 'stickman-purba', name: 'Stickman Manusia Purba', icon: 'flame', description: 'Nuansa zaman batu, gua purba, dan api unggun.' },
              { slug: 'anime-2d', name: 'Anime Jepang 2D', icon: 'sparkles', description: 'Cel shading anime 2D bersih & latar lukisan.' },
          ],
);

const motionList = computed<MotionStyleCard[]>(() =>
    props.motionStyles && props.motionStyles.length > 0
        ? props.motionStyles
        : [
              { slug: 'kartun-flat', name: 'Kartun Flat', tagline: 'Ilustrasi pastel bergaris tepi', description: 'Tokoh kartun ekspresif untuk segala topik.', renderer: 'flat' },
              { slug: 'whiteboard-sketch', name: 'Whiteboard Sketch', tagline: 'Papan tulis digambar tangan', description: 'Sketsa spidol edukatif dengan sorotan warna.', renderer: 'whiteboard' },
              { slug: 'stickman', name: 'Stickman', tagline: 'Komik harian, judul besar', description: 'Tokoh lidi jenaka penuh aksi & variasi.', renderer: 'stickman' },
              { slug: 'kinetic-typography', name: 'Kinetic Typography', tagline: 'Tipografi 3D ikuti irama suara', description: 'Kata demi kata dinamis & tema kustom.', renderer: 'kinetic' },
          ],
);

const packageList = computed<CreditPackageCard[]>(() =>
    props.creditPackages && props.creditPackages.length > 0
        ? props.creditPackages
        : [
              { slug: 'starter', name: 'Paket Starter', credits: 250, price_idr: 44000, badge: null, perks: ['Cocok untuk uji coba Gambar Pro & Render ekstra', 'Kredit berlaku selamanya'] },
              { slug: 'kreator', name: 'Paket Kreator', credits: 500, price_idr: 88000, badge: 'Populer', perks: ['Ideal untuk channel rutin 3–5 video/minggu', 'Mendukung Image-to-Video & Gambar Pro', 'Kredit berlaku selamanya'] },
              { slug: 'studio-pro', name: 'Paket Studio Pro', credits: 1000, price_idr: 176000, badge: 'Channel Aktif', perks: ['Produksi harian tanpa khawatir kuota render', 'Kombinasi fleksibel Gambar Pro & Video AI', 'Kredit berlaku selamanya'] },
          ],
);

const faqList = computed<FaqItem[]>(() =>
    props.faqs && props.faqs.length > 0
        ? props.faqs
        : [
              {
                  id: 1,
                  topic: 'fitur',
                  question: 'Bagaimana alur membuat video & musik di Studio Produksi?',
                  answer_md: 'Pilih **Niche**, masukkan topik untuk membuat **3 Angle**, pilih durasi 1–30 menit, hasilkan **Naskah & Storyboard**, generate gambar & Voice Over massal, lalu render MP4 langsung di **Studio Penggabungan**.',
              },
              {
                  id: 2,
                  topic: 'kredit',
                  question: 'Apakah ada biaya langganan bulanan?',
                  answer_md: 'Tidak ada langganan bulanan. Anda langsung mendapat **4 kredit gratis** dan **2× render MP4 gratis setiap hari**. Pembuatan naskah, suara Gemini, dan gambar Cloudflare gratis **0 kredit** memakai API key Anda sendiri.',
              },
              {
                  id: 3,
                  topic: 'fitur',
                  question: 'Apakah Studio Iklan Produk hanya untuk aplikasi HP saja?',
                  answer_md: 'Tidak. Tersedia preset **Unboxing**, **Fashion (Baju, Jas, Sepatu)**, **Kuliner**, **Katalog Multi-Produk**, hingga **Aplikasi HP**. Anda bebas upload foto produk, screenshot, atau video I2V sendiri, maupun generate gambar AI langsung di setiap detik adegan.',
              },
              {
                  id: 4,
                  topic: 'fitur',
                  question: 'Bagaimana video Looping 5–10 Jam tidak membuat server/HP berat?',
                  answer_md: 'Sistem merender **1 siklus dasar** saja (visual Image-to-Video boomerang + overlay hujan/asap/awan/bintang + logo + visualizer), lalu menggandakannya ke **1–10 jam** dengan **FFmpeg Stream-Copy** tanpa render ulang piksel, serta mendukung auto-upload langsung ke **Google Drive**.',
              },
          ],
);

function parseBoldSegments(md: string): Array<{ text: string; bold: boolean }> {
    const clean = md.replace(/`/g, '');
    return clean
        .split(/(\*\*[^*]+\*\*)/g)
        .filter((p) => p.length > 0)
        .map((p) =>
            p.startsWith('**') && p.endsWith('**')
                ? { text: p.slice(2, -2), bold: true }
                : { text: p, bold: false },
        );
}

function loginAsDemo(email: string): void {
    loadingEmail.value = email;
    router.post('/auth/demo-login', { email }, {
        onFinish: () => {
            loadingEmail.value = null;
        },
    });
}

function toggleLang(): void {
    locale.value = locale.value === 'id' ? 'en' : 'id';
}
</script>

<template>
    <Head :title="t('landing.page_title')" />
    <div class="cinema-surface min-h-screen text-slate-100 antialiased selection:bg-amber-400/30 selection:text-amber-100">
        <!-- STICKY TOP NAVBAR -->
        <header class="sticky top-0 z-40 border-b border-slate-800/80 bg-slate-950/90 backdrop-blur-md">
            <div class="mx-auto flex max-w-6xl items-center justify-between gap-4 px-4 py-3 sm:px-6">
                <a href="#" class="flex items-center gap-2.5">
                    <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-amber-400 text-xs font-black text-slate-950 shadow-[0_0_18px_rgba(251,191,36,0.35)]">
                        SP
                    </span>
                    <span class="text-sm font-extrabold tracking-tight text-white sm:text-base">{{ t('app.name') }}</span>
                </a>

                <nav class="hidden items-center gap-6 text-xs font-medium text-slate-400 md:flex">
                    <a href="#dua-studio" class="transition hover:text-amber-300">{{ t('landing.nav_studio') }}</a>
                    <a href="#gaya-visual" class="transition hover:text-amber-300">{{ t('landing.nav_styles') }}</a>
                    <a href="#alur-kerja" class="transition hover:text-amber-300">{{ t('landing.nav_workflow') }}</a>
                    <a href="#kredit" class="transition hover:text-amber-300">{{ t('landing.nav_pricing') }}</a>
                    <a href="#faq" class="transition hover:text-amber-300">{{ t('landing.nav_faq') }}</a>
                </nav>

                <div class="flex items-center gap-2">
                    <button
                        type="button"
                        class="rounded-lg border border-slate-800 bg-slate-900 px-2.5 py-1.5 text-[11px] font-semibold uppercase text-slate-300 transition hover:border-amber-400/50 hover:text-amber-300"
                        @click="toggleLang"
                    >
                        {{ locale }}
                    </button>
                    <a
                        href="/auth/google/redirect"
                        class="rounded-xl bg-amber-400 px-4 py-2 text-xs font-bold text-slate-950 transition hover:bg-amber-300"
                    >
                        {{ t('landing.nav_cta') }}
                    </a>
                </div>
            </div>
        </header>

        <main>
            <!-- SECTION 1: ASYMMETRIC SPLIT HERO -->
            <section class="px-4 pt-12 pb-16 sm:px-6 lg:pt-16 lg:pb-20">
                <div class="mx-auto grid max-w-6xl items-center gap-10 lg:grid-cols-12">
                    <!-- Left Copy & Auth CTA -->
                    <div class="lg:col-span-6">
                        <span class="inline-flex items-center gap-2 rounded-full border border-amber-400/30 bg-amber-400/10 px-3.5 py-1 text-[11px] font-bold tracking-wide text-amber-300">
                            {{ t('landing.hero_eyebrow') }}
                        </span>

                        <h1 class="mt-5 text-3xl leading-[1.12] font-black tracking-tight text-white sm:text-5xl">
                            {{ t('landing.hero_title_lead') }}
                            <span class="block text-amber-400">{{ t('landing.hero_title_gold') }}</span>
                        </h1>

                        <p class="mt-4 max-w-xl text-sm leading-relaxed text-slate-300 sm:text-base">
                            {{ t('landing.hero_sub') }}
                        </p>

                        <div class="mt-5 flex flex-wrap gap-2 text-xs">
                            <span class="rounded-lg border border-emerald-500/35 bg-emerald-500/10 px-3 py-1 font-semibold text-emerald-300">
                                {{ t('landing.hero_pill_1', { credits: 4 }) }}
                            </span>
                            <span class="rounded-lg border border-amber-400/35 bg-amber-400/10 px-3 py-1 font-semibold text-amber-200">
                                {{ t('landing.hero_pill_2', { renders: freeRenders }) }}
                            </span>
                            <span class="rounded-lg border border-slate-700 bg-slate-900 px-3 py-1 font-semibold text-slate-300">
                                {{ t('landing.hero_pill_3', { languages: langCount }) }}
                            </span>
                        </div>

                        <div class="mt-7 flex flex-wrap items-center gap-3">
                            <a
                                href="/auth/google/redirect"
                                class="inline-flex items-center justify-center rounded-xl bg-amber-400 px-6 py-3.5 text-sm font-extrabold text-slate-950 shadow-[0_8px_24px_rgba(251,191,36,0.28)] transition hover:bg-amber-300"
                            >
                                {{ t('auth.login_google') }} →
                            </a>
                            <a
                                href="#alur-kerja"
                                class="inline-flex items-center justify-center rounded-xl border border-slate-700 bg-slate-900 px-5 py-3.5 text-sm font-semibold text-slate-200 transition hover:border-amber-400/50 hover:text-white"
                            >
                                {{ t('landing.hero_cta_secondary') }}
                            </a>
                        </div>

                        <div
                            v-if="flashError"
                            class="mt-4 rounded-xl border border-rose-500/40 bg-rose-500/10 p-3 text-xs text-rose-300"
                        >
                            {{ flashError }}
                        </div>

                        <!-- Local Quick-Demo (only active in local debug mode) -->
                        <div
                            v-if="demoAccounts && demoAccounts.length > 0"
                            class="mt-6 rounded-2xl border border-slate-800 bg-slate-900/90 p-4"
                        >
                            <p class="text-[11px] font-bold uppercase tracking-wider text-amber-300">
                                {{ t('auth.demo_title') }}
                            </p>
                            <p class="mt-0.5 text-[11px] text-slate-400">{{ t('auth.demo_hint') }}</p>
                            <div class="mt-2.5 flex flex-wrap gap-2">
                                <button
                                    v-for="acc in demoAccounts"
                                    :key="acc.email"
                                    type="button"
                                    :disabled="loadingEmail !== null"
                                    class="flex items-center gap-2 rounded-lg border border-slate-700 bg-slate-950 px-3 py-1.5 text-xs transition hover:border-amber-400/60 hover:bg-slate-800 disabled:opacity-60"
                                    @click="loginAsDemo(acc.email)"
                                >
                                    <span class="font-semibold text-white">{{ acc.name }}</span>
                                    <span class="rounded bg-amber-400/15 px-1.5 py-0.5 font-mono text-[10px] text-amber-300">
                                        {{ acc.credits }} cr
                                    </span>
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Right Interactive Studio Workbench Card -->
                    <div class="lg:col-span-6">
                        <div class="rounded-2xl border border-slate-800 bg-slate-900/95 p-5 shadow-2xl">
                            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-800 pb-3">
                                <span class="text-xs font-bold text-amber-300">{{ t('landing.preview_hint') }}</span>
                                <div class="flex flex-wrap gap-1.5 text-[11px]">
                                    <button
                                        type="button"
                                        class="rounded-lg px-2.5 py-1 font-semibold transition"
                                        :class="previewMode === 'video' ? 'bg-amber-400 text-slate-950' : 'bg-slate-950 text-slate-400 hover:text-white'"
                                        @click="previewMode = 'video'"
                                    >
                                        🎬 Video &amp; Seri
                                    </button>
                                    <button
                                        type="button"
                                        class="rounded-lg px-2.5 py-1 font-semibold transition"
                                        :class="previewMode === 'motion' ? 'bg-amber-400 text-slate-950' : 'bg-slate-950 text-slate-400 hover:text-white'"
                                        @click="previewMode = 'motion'"
                                    >
                                        🎨 Motion
                                    </button>
                                    <button
                                        type="button"
                                        class="rounded-lg px-2.5 py-1 font-semibold transition"
                                        :class="previewMode === 'ad' ? 'bg-emerald-400 text-slate-950' : 'bg-slate-950 text-emerald-300 hover:text-white'"
                                        @click="previewMode = 'ad'"
                                    >
                                        📢 Iklan Produk
                                    </button>
                                    <button
                                        type="button"
                                        class="rounded-lg px-2.5 py-1 font-semibold transition"
                                        :class="previewMode === 'voice' ? 'bg-amber-400 text-slate-950' : 'bg-slate-950 text-slate-400 hover:text-white'"
                                        @click="previewMode = 'voice'"
                                    >
                                        🎙️ VO &amp; Podcast
                                    </button>
                                    <button
                                        type="button"
                                        class="rounded-lg px-2.5 py-1 font-semibold transition"
                                        :class="previewMode === 'music' ? 'bg-amber-400 text-slate-950' : 'bg-slate-950 text-slate-400 hover:text-white'"
                                        @click="previewMode = 'music'"
                                    >
                                        🎵 Musik &amp; Album
                                    </button>
                                    <button
                                        type="button"
                                        class="rounded-lg px-2.5 py-1 font-semibold transition"
                                        :class="previewMode === 'loop' ? 'bg-emerald-400 text-slate-950' : 'bg-slate-950 text-emerald-300 hover:text-white'"
                                        @click="previewMode = 'loop'"
                                    >
                                        🔁 Loop 1–10 Jam
                                    </button>
                                    <button
                                        type="button"
                                        class="rounded-lg px-2.5 py-1 font-semibold transition"
                                        :class="previewMode === 'autopilot' ? 'bg-amber-400 text-slate-950' : 'bg-slate-950 text-slate-400 hover:text-white'"
                                        @click="previewMode = 'autopilot'"
                                    >
                                        🗓️ Autopilot &amp; Drive
                                    </button>
                                </div>
                            </div>

                            <div v-if="previewMode === 'video'" class="mt-4 space-y-3">
                                <div class="rounded-xl border border-slate-800 bg-slate-950 p-3.5">
                                    <div class="flex items-center justify-between text-[11px]">
                                        <span class="font-semibold text-amber-300">Kunci Karakter (DNA)</span>
                                        <span class="rounded bg-emerald-500/15 px-2 py-0.5 text-[10px] text-emerald-300">Terkunci di semua shot</span>
                                    </div>
                                    <p class="mt-1.5 text-xs text-slate-300">
                                        Arsitek muda · kacamata tipis · jaket kanvas cokelat · pencahayaan sinematik hangat
                                    </p>
                                </div>
                                <div class="grid grid-cols-2 gap-2.5">
                                    <div class="rounded-xl border border-slate-800 bg-slate-950 p-3">
                                        <p class="text-[10px] font-bold text-amber-400">Shot 1 · Wide Establish</p>
                                        <p class="mt-1 text-[11px] text-slate-400">Cloudflare FLUX · 0 Kredit</p>
                                    </div>
                                    <div class="rounded-xl border border-slate-800 bg-slate-950 p-3">
                                        <p class="text-[10px] font-bold text-amber-400">Shot 2 · Character Close-Up</p>
                                        <p class="mt-1 text-[11px] text-slate-400">Gambar Pro · 1 Kredit</p>
                                    </div>
                                </div>
                                <div class="rounded-xl border border-slate-800 bg-slate-950 px-3.5 py-2.5 text-xs">
                                    <div class="flex items-center justify-between text-[11px] text-emerald-300">
                                        <span>Batch Voice Over + Visual</span>
                                        <span>Siap digabung</span>
                                    </div>
                                </div>
                            </div>

                            <div v-else-if="previewMode === 'motion'" class="mt-4 space-y-3">
                                <div class="grid gap-2.5 sm:grid-cols-2">
                                    <div class="rounded-xl border border-slate-800 bg-slate-950 p-3.5">
                                        <p class="text-[11px] font-bold text-amber-300">Stickman &amp; Purba Rig</p>
                                        <p class="mt-1 text-[11px] text-slate-400">
                                            Artikulasi lutut/siku, 7 ekspresi wajah, properti tombak/obor, &amp; ukuran tokoh 0.6×–2.4×.
                                        </p>
                                    </div>
                                    <div class="rounded-xl border border-slate-800 bg-slate-950 p-3.5">
                                        <p class="text-[11px] font-bold text-amber-300">Kinetic Typography 3D</p>
                                        <p class="mt-1 text-[11px] text-slate-400">
                                            6 preset layout (termasuk sudut kubus 2 dinding), warna kustom, &amp; kalibrasi timing suara.
                                        </p>
                                    </div>
                                </div>
                                <div class="rounded-xl border border-slate-800 bg-slate-950 p-3 text-[11px] text-slate-300">
                                    Dilengkapi gaya <strong class="text-white">Blocky 3D (Roblox)</strong>, <strong class="text-white">Muslim Flat Tanpa Wajah</strong>, <strong class="text-white">Siluet Dark Psychology</strong>, <strong class="text-white">Chibi 2D</strong>, Kartun Flat, Paper Cut, &amp; Peta Sejarah.
                                </div>
                            </div>

                            <div v-else-if="previewMode === 'ad'" class="mt-4 space-y-3">
                                <div class="rounded-xl border border-emerald-500/30 bg-slate-950 p-3.5">
                                    <p class="text-[11px] font-bold text-emerald-300">📢 Beat Sheet Iklan Presisi Per-Detik (Multi-Produk)</p>
                                    <p class="mt-1 text-[11px] text-slate-400">
                                        Template siap pakai untuk <strong>Unboxing, Fashion (Baju/Jas/Sepatu), Kuliner, Katalog Multi-Produk, &amp; Aplikasi HP</strong>—bisa lampirkan foto/video sendiri atau generate AI.
                                    </p>
                                </div>
                                <div class="grid gap-2.5 sm:grid-cols-2">
                                    <div class="rounded-xl border border-slate-800 bg-slate-950 p-3">
                                        <p class="text-[11px] font-bold text-amber-300">Musik &amp; SFX Sinkron Ketukan</p>
                                        <p class="mt-1 text-[11px] text-slate-400">Synth audio otomatis (tap, whoosh, chime, bass) tepat di pergantian detik + garis cahaya brand.</p>
                                    </div>
                                    <div class="rounded-xl border border-slate-800 bg-slate-950 p-3">
                                        <p class="text-[11px] font-bold text-sky-300">Auto-Zoom &amp; Contact Sheet</p>
                                        <p class="mt-1 text-[11px] text-slate-400">Klik foto untuk zoom detail produk + pratinjau grid semua adegan &amp; ekspor MP4 16:9 / 9:16.</p>
                                    </div>
                                </div>
                            </div>

                            <div v-else-if="previewMode === 'voice'" class="mt-4 space-y-3">
                                <div class="rounded-xl border border-slate-800 bg-slate-950 p-3.5">
                                    <p class="text-[11px] font-bold text-amber-300">🎙️ Voice Over 3 Bahasa + Auto-Harakat Arab</p>
                                    <p class="mt-1 text-[11px] text-slate-400">
                                        Gabungkan narasi Bahasa Indonesia, Inggris, dan kutipan doa/hadits Arab berharakat otomatis dalam 1 file .WAV jernih tanpa glitch.
                                    </p>
                                </div>
                                <div class="rounded-xl border border-slate-800 bg-slate-950 p-3.5">
                                    <p class="text-[11px] font-bold text-emerald-300">💬 Podcast Dialog 2 Karakter + Flow</p>
                                    <p class="mt-1 text-[11px] text-slate-400">
                                        Naskah percakapan Host &amp; Tamu otomatis dengan 2 suara berbeda, plus ekspor JSON ke Google Flow untuk visual dialog konsisten.
                                    </p>
                                </div>
                            </div>

                            <div v-else-if="previewMode === 'music'" class="mt-4 space-y-3">
                                <div class="rounded-xl border border-slate-800 bg-slate-950 p-3.5">
                                    <p class="text-[11px] font-bold text-amber-300">🎵 Generator Musik AI (2 Variasi MP3)</p>
                                    <p class="mt-1 text-[11px] text-slate-400">
                                        Buat lagu vokal atau instrumental dari ide/lirik, preset cepat, BGM proyek Video AI, &amp; unduh massal `.ZIP` langsung.
                                    </p>
                                </div>
                                <div class="rounded-xl border border-slate-800 bg-slate-950 p-3.5">
                                    <p class="text-[11px] font-bold text-sky-300">💿 1 Ide → Album + Video Clip → 1 Album MP4</p>
                                    <p class="mt-1 text-[11px] text-slate-400">
                                        Susun 2–20 track + 4 shot video klip per lagu (Cloudflare 0 Kredit / Flow Extension), kompilasi FFmpeg menjadi Album MP4 + Chapter YouTube!
                                    </p>
                                </div>
                            </div>

                            <div v-else-if="previewMode === 'loop'" class="mt-4 space-y-3">
                                <div class="rounded-xl border border-emerald-500/30 bg-slate-950 p-3.5">
                                    <p class="text-[11px] font-bold text-emerald-300">🔁 Looping Relaksasi 1–10 Jam (FFmpeg Stream-Copy)</p>
                                    <p class="mt-1 text-[11px] text-slate-400">
                                        Gabungkan video Image-to-Video (mode Boomerang mulus) + musik MuGen/Album 1–3 menit, lalu gandakan menjadi video 1, 3, 5, hingga 10 jam tanpa render ulang piksel.
                                    </p>
                                </div>
                                <div class="grid gap-2.5 sm:grid-cols-2">
                                    <div class="rounded-xl border border-slate-800 bg-slate-950 p-3">
                                        <p class="text-[11px] font-bold text-amber-300">Overlay + Logo + Visualizer</p>
                                        <p class="mt-1 text-[11px] text-slate-400">Tinggal tempel efek Hujan, Asap, Awan, Bintang, Kunang-kunang, atau upload PNG/video efek &amp; spektrum bar sendiri.</p>
                                    </div>
                                    <div class="rounded-xl border border-slate-800 bg-slate-950 p-3">
                                        <p class="text-[11px] font-bold text-sky-300">Auto-Upload Google Drive</p>
                                        <p class="mt-1 text-[11px] text-slate-400">File besar 5–10 jam otomatis masuk Drive pribadi Anda &amp; file sementara di VPS langsung dibersihkan.</p>
                                    </div>
                                </div>
                            </div>

                            <div v-else class="mt-4 space-y-3">
                                <div class="rounded-xl border border-slate-800 bg-slate-950 p-3.5">
                                    <p class="text-[11px] font-bold text-amber-300">🗓️ Autopilot Jadwal Konten &amp; Chrome Extension Flow</p>
                                    <p class="mt-1 text-[11px] text-slate-400">
                                        Buat jadwal mingguan/bulanan otomatis dengan QA kualitas, serta kirim paket shot 1-klik ke Google Flow (Auto-Generate, Upscale 2K/4K, Direct Drive).
                                    </p>
                                </div>
                                <div class="rounded-xl border border-slate-800 bg-slate-950 p-3.5">
                                    <p class="text-[11px] font-bold text-emerald-300">☁️ Auto-Backup Google Drive (VPS Tetap Ringan)</p>
                                    <p class="mt-1 text-[11px] text-slate-400">
                                        Setiap hasil render MP4, Voice Over, dan MP3 Musik otomatis dicadangkan ke Google Drive masing-masing user &amp; arsip VPS dibersihkan terjadwal.
                                    </p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <!-- SECTION 2: DUAL STUDIO ARCHITECTURE -->
            <section id="dua-studio" class="border-t border-slate-800/80 px-4 py-14 sm:px-6">
                <div class="mx-auto max-w-6xl">
                    <div class="text-center">
                        <span class="rounded-full border border-slate-700 bg-slate-900 px-3 py-1 text-[11px] font-bold tracking-wider text-amber-300">
                            {{ t('landing.dual_badge') }}
                        </span>
                        <h2 class="mt-3 text-2xl font-extrabold text-white sm:text-3xl">
                            {{ t('landing.dual_title') }}
                        </h2>
                        <p class="mx-auto mt-2 max-w-xl text-xs text-slate-400 sm:text-sm">
                            {{ t('landing.dual_sub') }}
                        </p>
                    </div>

                    <div class="mt-8 grid gap-5 md:grid-cols-2">
                        <article class="rounded-2xl border border-slate-800 bg-slate-900/75 p-6">
                            <span class="text-[11px] font-bold uppercase tracking-wider text-amber-400">
                                {{ t('landing.dual_video_tag') }}
                            </span>
                            <h3 class="mt-2 text-lg font-extrabold text-white">{{ t('landing.dual_video_title') }}</h3>
                            <p class="mt-1.5 text-xs leading-relaxed text-slate-400">{{ t('landing.dual_video_desc') }}</p>
                            <ul class="mt-4 space-y-2 border-t border-slate-800 pt-4 text-xs text-slate-200">
                                <li v-for="i in 4" :key="i" class="flex items-start gap-2">
                                    <span class="text-amber-400">✓</span>
                                    <span>{{ t(`landing.dual_video_p${i}`) }}</span>
                                </li>
                            </ul>
                        </article>

                        <article class="rounded-2xl border border-amber-400/40 bg-slate-900/75 p-6">
                            <span class="text-[11px] font-bold uppercase tracking-wider text-emerald-400">
                                {{ t('landing.dual_motion_tag') }}
                            </span>
                            <h3 class="mt-2 text-lg font-extrabold text-white">{{ t('landing.dual_motion_title') }}</h3>
                            <p class="mt-1.5 text-xs leading-relaxed text-slate-400">{{ t('landing.dual_motion_desc') }}</p>
                            <ul class="mt-4 space-y-2 border-t border-slate-800 pt-4 text-xs text-slate-200">
                                <li v-for="i in 4" :key="i" class="flex items-start gap-2">
                                    <span class="text-emerald-400">✓</span>
                                    <span>{{ t(`landing.dual_motion_p${i}`) }}</span>
                                </li>
                            </ul>
                        </article>

                        <article class="rounded-2xl border border-sky-500/35 bg-slate-900/75 p-6">
                            <span class="text-[11px] font-bold uppercase tracking-wider text-sky-400">
                                VOICE OVER STUDIO · ID / EN / ARAB
                            </span>
                            <h3 class="mt-2 text-lg font-extrabold text-white">Studio Voice Over Multi-Bahasa &amp; Harakat</h3>
                            <p class="mt-1.5 text-xs leading-relaxed text-slate-400">
                                Buat audio narasi panjang jernih dalam format .WAV dengan campuran Indonesia, Inggris, dan kutipan Arab berharakat lengkap.
                            </p>
                            <ul class="mt-4 space-y-2 border-t border-slate-800 pt-4 text-xs text-slate-200">
                                <li class="flex items-start gap-2"><span class="text-sky-400">✓</span><span>Tombol Auto-Tashkeel (beri harakat gundul otomatis sebelum generate)</span></li>
                                <li class="flex items-start gap-2"><span class="text-sky-400">✓</span><span>Pemisahan baris Arab RTL rapi untuk subtitle &amp; Visualizer</span></li>
                                <li class="flex items-start gap-2"><span class="text-sky-400">✓</span><span>Nama file unduhan otomatis mengikuti judul naskah (.wav)</span></li>
                                <li class="flex items-start gap-2"><span class="text-sky-400">✓</span><span>Kirim langsung 1-klik ke Visualizer Studio atau Motion Studio</span></li>
                            </ul>
                        </article>

                        <article class="rounded-2xl border border-violet-500/35 bg-slate-900/75 p-6">
                            <span class="text-[11px] font-bold uppercase tracking-wider text-violet-400">
                                PODCAST DIALOG &amp; VISUALIZER LIRIK
                            </span>
                            <h3 class="mt-2 text-lg font-extrabold text-white">Studio Podcast 2 Karakter &amp; Visualizer Audio</h3>
                            <p class="mt-1.5 text-xs leading-relaxed text-slate-400">
                                Buat konten diskusi dua tokoh interaktif serta video musik/lirik bergaya spektrum modern langsung di browser.
                            </p>
                            <ul class="mt-4 space-y-2 border-t border-slate-800 pt-4 text-xs text-slate-200">
                                <li class="flex items-start gap-2"><span class="text-violet-400">✓</span><span>Naskah dialog Host &amp; Tamu otomatis beserta audio 2 suara terpadu</span></li>
                                <li class="flex items-start gap-2"><span class="text-violet-400">✓</span><span>Visualizer spektrum, sinkronisasi lirik Gemini AI, &amp; bebas atur tampilan judul</span></li>
                                <li class="flex items-start gap-2"><span class="text-violet-400">✓</span><span>Subtitle polos tanpa blok kotak dengan warna &amp; sorotan bebas</span></li>
                                <li class="flex items-start gap-2"><span class="text-violet-400">✓</span><span>Kombinasikan aset Video Flow Google ke dalam episode Podcast Anda</span></li>
                            </ul>
                        </article>

                        <article class="rounded-2xl border border-amber-400/45 bg-slate-900/75 p-6">
                            <span class="text-[11px] font-bold uppercase tracking-wider text-amber-300">
                                MUSIK AI (MUGEN) &amp; ALBUM VIDEO CLIP MP4
                            </span>
                            <h3 class="mt-2 text-lg font-extrabold text-white">Creator Lagu AI &amp; Kompilasi 1 Album Utuh MP4</h3>
                            <p class="mt-1.5 text-xs leading-relaxed text-slate-400">
                                Hasilkan lagu lengkap vokal/instrumental (2 variasi MP3) atau ubah 1 ide menjadi album utuh lengkap dengan video klipnya.
                            </p>
                            <ul class="mt-4 space-y-2 border-t border-slate-800 pt-4 text-xs text-slate-200">
                                <li class="flex items-start gap-2"><span class="text-amber-300">✓</span><span>Template siap tiru: Ramadhan Syahdu, Soft Relaxation Global, Lo-Fi, Pop Balada</span></li>
                                <li class="flex items-start gap-2"><span class="text-amber-300">✓</span><span>AI susun 2–20 Track (lirik + prompt MuGen) &amp; 4 shot video clip karakter konsisten</span></li>
                                <li class="flex items-start gap-2"><span class="text-amber-300">✓</span><span>Render Single MV atau Kompilasi 1 Album Utuh MP4 + Chapter YouTube otomatis</span></li>
                                <li class="flex items-start gap-2"><span class="text-amber-300">✓</span><span>Integrasi "BGM dari Naskah" untuk Proyek Video + unduh batch .ZIP</span></li>
                            </ul>
                        </article>

                        <article class="rounded-2xl border border-emerald-500/35 bg-slate-900/75 p-6">
                            <span class="text-[11px] font-bold uppercase tracking-wider text-emerald-400">
                                SERI VIDEO, FLOW EXTENSION &amp; GOOGLE DRIVE
                            </span>
                            <h3 class="mt-2 text-lg font-extrabold text-white">Produksi Massal, Autopilot &amp; Arsip Drive Pribadi</h3>
                            <p class="mt-1.5 text-xs leading-relaxed text-slate-400">
                                Otomatisasi jadwal konten berkelanjutan serta hubungkan Chrome Extension &amp; Google Drive agar server selalu ringan.
                            </p>
                            <ul class="mt-4 space-y-2 border-t border-slate-800 pt-4 text-xs text-slate-200">
                                <li class="flex items-start gap-2"><span class="text-emerald-400">✓</span><span>Mode Seri Cerita Bersambung Part 1–N tanpa pengulangan topik</span></li>
                                <li class="flex items-start gap-2"><span class="text-emerald-400">✓</span><span>Autopilot Jadwal Mingguan/Bulanan lengkap dengan cek QA kualitas otomatis</span></li>
                                <li class="flex items-start gap-2"><span class="text-emerald-400">✓</span><span>Extension Flow Companion: Auto-Generate, Auto-Upscale 2K/4K, Direct Drive</span></li>
                                <li class="flex items-start gap-2"><span class="text-emerald-400">✓</span><span>Auto-Backup MP4, VO, &amp; MP3 ke Google Drive masing-masing user (retensi fleksibel)</span></li>
                            </ul>
                        </article>

                        <article class="rounded-2xl border border-emerald-400/45 bg-slate-900/75 p-6">
                            <span class="text-[11px] font-bold uppercase tracking-wider text-emerald-300">
                                STUDIO IKLAN PRODUK · BEAT SHEET PER-DETIK
                            </span>
                            <h3 class="mt-2 text-lg font-extrabold text-white">Iklan Promo Multi-Produk &amp; Spec Ad Tajam</h3>
                            <p class="mt-1.5 text-xs leading-relaxed text-slate-400">
                                Buat iklan 15–30 detik berpresisi per detik untuk Unboxing, Fashion (Baju, Jas, Sepatu), Kuliner, Katalog Multi-Produk, hingga Mockup Aplikasi HP.
                            </p>
                            <ul class="mt-4 space-y-2 border-t border-slate-800 pt-4 text-xs text-slate-200">
                                <li class="flex items-start gap-2"><span class="text-emerald-300">✓</span><span>Lampirkan foto produk/screenshot/video I2V sendiri atau generate gambar AI per adegan</span></li>
                                <li class="flex items-start gap-2"><span class="text-emerald-300">✓</span><span>Klik titik fokus foto untuk auto-zoom detail bahan + badge harga promo &amp; harga coret</span></li>
                                <li class="flex items-start gap-2"><span class="text-emerald-300">✓</span><span>Musik prosedural BPM + SFX tap/whoosh/notif sinkron otomatis di setiap beat</span></li>
                                <li class="flex items-start gap-2"><span class="text-emerald-300">✓</span><span>Pratinjau Contact Sheet semua adegan &amp; ekspor MP4 16:9 / 9:16 langsung di browser</span></li>
                            </ul>
                        </article>

                        <article class="rounded-2xl border border-cyan-500/40 bg-slate-900/75 p-6">
                            <span class="text-[11px] font-bold uppercase tracking-wider text-cyan-300">
                                LOOPING RELAKSASI 1–10 JAM · STREAM-COPY
                            </span>
                            <h3 class="mt-2 text-lg font-extrabold text-white">Video Musik Panjang 5–10 Jam Ringan &amp; Otomatis</h3>
                            <p class="mt-1.5 text-xs leading-relaxed text-slate-400">
                                Perpanjang musik relaksasi 1–3 menit + klip Image-to-Video (atau hasil render Visualizer Studio) menjadi video YouTube 1–10 jam dalam hitungan detik.
                            </p>
                            <ul class="mt-4 space-y-2 border-t border-slate-800 pt-4 text-xs text-slate-200">
                                <li class="flex items-start gap-2"><span class="text-cyan-300">✓</span><span>Overlay bawaan siap tempel: Hujan Rintik, Asap/Kabut, Awan, Bintang, &amp; Kunang-kunang</span></li>
                                <li class="flex items-start gap-2"><span class="text-cyan-300">✓</span><span>Upload overlay PNG/video efek sendiri + Logo Channel + Visualizer Spektrum Audio</span></li>
                                <li class="flex items-start gap-2"><span class="text-cyan-300">✓</span><span>Lapisan suara ambience alam (hujan, ombak, api unggun, malam) + crossfade mulus</span></li>
                                <li class="flex items-start gap-2"><span class="text-cyan-300">✓</span><span>Auto-upload chunked ke Google Drive &amp; hapus otomatis file besar sementara di VPS</span></li>
                            </ul>
                        </article>
                    </div>
                </div>
            </section>

            <!-- SECTION 3: INTERACTIVE STYLE CATALOG -->
            <section id="gaya-visual" class="px-4 py-14 sm:px-6">
                <div class="mx-auto max-w-6xl">
                    <div class="flex flex-wrap items-end justify-between gap-4">
                        <div>
                            <span class="text-[11px] font-bold uppercase tracking-wider text-amber-400">
                                {{ t('landing.styles_badge') }}
                            </span>
                            <h2 class="mt-1 text-2xl font-extrabold text-white sm:text-3xl">
                                {{ t('landing.styles_title') }}
                            </h2>
                        </div>

                        <div class="flex gap-2 rounded-xl border border-slate-800 bg-slate-900 p-1 text-xs">
                            <button
                                type="button"
                                class="rounded-lg px-3.5 py-2 font-semibold transition"
                                :class="catalogTab === 'visual' ? 'bg-amber-400 text-slate-950' : 'text-slate-300 hover:text-white'"
                                @click="catalogTab = 'visual'"
                            >
                                {{ t('landing.styles_tab_visual') }}
                            </button>
                            <button
                                type="button"
                                class="rounded-lg px-3.5 py-2 font-semibold transition"
                                :class="catalogTab === 'motion' ? 'bg-amber-400 text-slate-950' : 'text-slate-300 hover:text-white'"
                                @click="catalogTab = 'motion'"
                            >
                                {{ t('landing.styles_tab_motion') }}
                            </button>
                        </div>
                    </div>

                    <div v-if="catalogTab === 'visual'" class="mt-7 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <div
                            v-for="(vs, i) in visualList"
                            :key="vs.slug"
                            class="rounded-xl border border-slate-800 bg-slate-900/70 p-4 transition hover:border-amber-400/50"
                        >
                            <span class="font-mono text-[10px] text-amber-400">#{{ String(i + 1).padStart(2, '0') }}</span>
                            <h3 class="mt-1.5 text-sm font-bold text-white">{{ vs.name }}</h3>
                            <p class="mt-1 text-xs leading-relaxed text-slate-400">{{ vs.description }}</p>
                        </div>
                    </div>

                    <div v-else class="mt-7 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <div
                            v-for="ms in motionList"
                            :key="ms.slug"
                            class="rounded-xl border border-slate-800 bg-slate-900/70 p-4 transition hover:border-amber-400/50"
                        >
                            <span class="font-mono text-[10px] uppercase text-emerald-400">{{ ms.renderer }}</span>
                            <h3 class="mt-1.5 text-sm font-bold text-white">{{ ms.name }}</h3>
                            <p class="mt-0.5 text-xs font-medium text-amber-300">{{ ms.tagline }}</p>
                            <p class="mt-1.5 text-xs leading-relaxed text-slate-400">{{ ms.description }}</p>
                        </div>
                    </div>
                </div>
            </section>

            <!-- SECTION 4: 4-STAGE WORKFLOW -->
            <section id="alur-kerja" class="border-t border-slate-800/80 px-4 py-14 sm:px-6">
                <div class="mx-auto max-w-6xl">
                    <div class="text-center">
                        <span class="text-[11px] font-bold uppercase tracking-wider text-amber-400">
                            {{ t('landing.workflow_badge') }}
                        </span>
                        <h2 class="mt-2 text-2xl font-extrabold text-white sm:text-3xl">
                            {{ t('landing.workflow_title') }}
                        </h2>
                    </div>

                    <div class="mt-8 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <div
                            v-for="step in 4"
                            :key="step"
                            class="rounded-2xl border border-slate-800 bg-slate-900/75 p-5"
                        >
                            <span class="inline-flex h-7 w-7 items-center justify-center rounded-lg bg-amber-400/15 font-mono text-xs font-bold text-amber-300">
                                0{{ step }}
                            </span>
                            <h3 class="mt-3 text-sm font-bold text-white">{{ t(`landing.wf_${step}_title`) }}</h3>
                            <p class="mt-1.5 text-xs leading-relaxed text-slate-400">{{ t(`landing.wf_${step}_desc`) }}</p>
                        </div>
                    </div>
                </div>
            </section>

            <!-- SECTION 5: WORKFLOW COMPARISON TABLE -->
            <section class="px-4 py-14 sm:px-6">
                <div class="mx-auto max-w-5xl">
                    <div class="text-center">
                        <span class="text-[11px] font-bold uppercase tracking-wider text-amber-400">
                            {{ t('landing.table_badge') }}
                        </span>
                        <h2 class="mt-2 text-2xl font-extrabold text-white sm:text-3xl">
                            {{ t('landing.table_title') }}
                        </h2>
                    </div>

                    <div class="mt-8 overflow-x-auto rounded-2xl border border-slate-800 bg-slate-900/80">
                        <table class="w-full text-left text-xs">
                            <thead>
                                <tr class="border-b border-slate-800 bg-slate-950/60 text-slate-300">
                                    <th class="px-5 py-3.5 font-bold">{{ t('landing.table_col_stage') }}</th>
                                    <th class="px-5 py-3.5 font-bold text-rose-300">{{ t('landing.table_col_manual') }}</th>
                                    <th class="px-5 py-3.5 font-bold text-emerald-300">{{ t('landing.table_col_studio') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-800/70">
                                <tr v-for="r in 4" :key="r">
                                    <td class="px-5 py-3.5 font-semibold text-white">{{ t(`landing.table_r${r}_stage`) }}</td>
                                    <td class="px-5 py-3.5 text-slate-400">{{ t(`landing.table_r${r}_manual`) }}</td>
                                    <td class="px-5 py-3.5 text-slate-200">{{ t(`landing.table_r${r}_studio`) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- SECTION 6: ACCESS & CREDIT PACKAGES -->
            <section id="kredit" class="border-t border-slate-800/80 px-4 py-16 sm:px-6">
                <div class="mx-auto max-w-6xl">
                    <div class="text-center">
                        <span class="text-[11px] font-bold uppercase tracking-wider text-amber-400">
                            {{ t('landing.pricing_badge') }}
                        </span>
                        <h2 class="mt-2 text-2xl font-extrabold text-white sm:text-3xl">
                            {{ t('landing.pricing_title') }}
                        </h2>
                        <p class="mx-auto mt-2 max-w-xl text-xs text-slate-400 sm:text-sm">
                            {{ t('landing.pricing_sub') }}
                        </p>
                    </div>

                    <div class="mt-8 rounded-2xl border border-emerald-500/40 bg-slate-900/90 p-6">
                        <div class="flex flex-wrap items-center justify-between gap-4">
                            <div>
                                <span class="text-[11px] font-bold uppercase tracking-wider text-emerald-400">
                                    {{ t('landing.free_card_tag') }}
                                </span>
                                <h3 class="mt-1 text-xl font-extrabold text-white">{{ t('landing.free_card_title') }}</h3>
                                <p class="mt-0.5 text-xs text-slate-400">{{ t('landing.free_card_note') }}</p>
                            </div>
                            <div class="text-right">
                                <p class="text-3xl font-black text-emerald-400">{{ t('landing.free_card_price') }}</p>
                            </div>
                        </div>
                        <div class="mt-4 grid gap-2 border-t border-slate-800 pt-4 text-xs text-slate-200 sm:grid-cols-2">
                            <p v-for="i in 4" :key="i"><span class="mr-1.5 text-emerald-400">✓</span>{{ t(`landing.free_p${i}`) }}</p>
                        </div>
                    </div>

                    <div class="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <div
                            v-for="pkg in packageList"
                            :key="pkg.slug"
                            class="flex flex-col justify-between rounded-2xl p-5"
                            :class="
                                pkg.badge === 'Populer'
                                    ? 'border-2 border-amber-400 bg-slate-900 shadow-[0_0_28px_rgba(251,191,36,0.14)]'
                                    : 'border border-slate-800 bg-slate-900/75'
                            "
                        >
                            <div>
                                <div class="flex items-center justify-between gap-2">
                                    <h4 class="text-sm font-bold text-white">{{ pkg.name }}</h4>
                                    <span
                                        v-if="pkg.badge"
                                        class="rounded-full bg-amber-400/20 px-2 py-0.5 text-[10px] font-bold text-amber-300"
                                    >
                                        {{ pkg.badge }}
                                    </span>
                                </div>
                                <p class="mt-2 font-mono text-2xl font-black text-white">
                                    Rp {{ pkg.price_idr.toLocaleString('id-ID') }}
                                </p>
                                <p class="mt-0.5 font-mono text-xs font-bold text-amber-300">
                                    {{ pkg.credits.toLocaleString('id-ID') }} Kredit
                                </p>
                                <ul class="mt-4 space-y-1.5 border-t border-slate-800 pt-3 text-xs text-slate-300">
                                    <li v-for="(perk, pIdx) in (pkg.perks ?? [])" :key="pIdx" class="flex items-start gap-1.5">
                                        <span class="text-amber-400">✓</span>
                                        <span>{{ perk }}</span>
                                    </li>
                                </ul>
                            </div>

                            <a
                                href="/auth/google/redirect"
                                class="mt-5 block rounded-xl border border-slate-700 bg-slate-950 py-2.5 text-center text-xs font-bold text-amber-300 transition hover:border-amber-400 hover:bg-amber-400 hover:text-slate-950"
                            >
                                {{ t('auth.login_google') }}
                            </a>
                        </div>
                    </div>

                    <div class="mt-6 rounded-2xl border border-slate-800 bg-slate-900/70 p-5 text-xs">
                        <h3 class="font-bold text-emerald-300">{{ t('landing.trust_title') }}</h3>
                        <p class="mt-1 leading-relaxed text-slate-400">{{ t('landing.trust_desc') }}</p>
                    </div>
                </div>
            </section>

            <!-- SECTION 7: FAQ & CLOSING -->
            <section id="faq" class="border-t border-slate-800/80 px-4 py-14 sm:px-6">
                <div class="mx-auto max-w-3xl">
                    <h2 class="text-center text-2xl font-extrabold text-white sm:text-3xl">
                        {{ t('landing.faq_title') }}
                    </h2>

                    <div class="mt-8 space-y-3">
                        <details
                            v-for="item in faqList"
                            :key="item.id"
                            class="group rounded-xl border border-slate-800 bg-slate-900/80 px-5 py-4 text-xs open:border-amber-400/50"
                        >
                            <summary class="flex cursor-pointer list-none items-center justify-between gap-4 font-bold text-white">
                                <span>{{ item.question }}</span>
                                <span class="font-mono text-base text-amber-400 transition group-open:rotate-45">+</span>
                            </summary>
                            <p class="mt-3 border-t border-slate-800 pt-3 leading-relaxed text-slate-300">
                                <template v-for="(seg, sIdx) in parseBoldSegments(item.answer_md)" :key="sIdx">
                                    <strong v-if="seg.bold" class="font-bold text-white">{{ seg.text }}</strong>
                                    <span v-else>{{ seg.text }}</span>
                                </template>
                            </p>
                        </details>
                    </div>

                    <div class="mt-12 rounded-2xl border border-amber-400/35 bg-slate-900 p-8 text-center">
                        <h3 class="text-2xl font-black text-white">{{ t('landing.closing_title') }}</h3>
                        <p class="mt-2 text-xs text-slate-400 sm:text-sm">{{ t('landing.closing_sub') }}</p>
                        <a
                            href="/auth/google/redirect"
                            class="mt-6 inline-flex items-center gap-2 rounded-xl bg-amber-400 px-8 py-3.5 text-sm font-extrabold text-slate-950 transition hover:bg-amber-300"
                        >
                            {{ t('auth.login_google') }} →
                        </a>
                    </div>
                </div>
            </section>
        </main>

        <!-- FOOTER -->
        <footer class="border-t border-slate-800/80 px-4 py-8 text-xs text-slate-400 sm:px-6">
            <div class="mx-auto flex max-w-6xl flex-col items-center justify-between gap-3 sm:flex-row">
                <p>© {{ new Date().getFullYear() }} {{ t('app.name') }}. All rights reserved.</p>
                <div class="flex items-center gap-4">
                    <Link href="/legal/terms" class="transition hover:text-amber-300">{{ t('auth.terms') }}</Link>
                    <span aria-hidden="true" class="text-slate-700">•</span>
                    <Link href="/legal/privacy" class="transition hover:text-amber-300">{{ t('auth.privacy') }}</Link>
                </div>
            </div>
        </footer>
    </div>
</template>

<style scoped>
.cinema-surface {
    background-color: #020617;
    background-image: radial-gradient(ellipse 70% 35% at 25% 0%, rgba(251, 191, 36, 0.14), transparent 70%);
}
</style>
