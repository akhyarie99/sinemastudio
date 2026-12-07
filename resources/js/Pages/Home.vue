<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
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
const previewTab = ref<'video' | 'motion' | 'merger'>('video');
const showFloatingCta = ref(false);

function handleScroll(): void {
    showFloatingCta.value = window.scrollY > 360;
}

onMounted(() => {
    window.addEventListener('scroll', handleScroll, { passive: true });
    handleScroll();
});

onBeforeUnmount(() => {
    window.removeEventListener('scroll', handleScroll);
});

const flashError = computed(() => (page.props.flash as { error?: string | null } | undefined)?.error ?? null);
const studioConfig = computed(
    () => (page.props.studio as { free_renders_per_day?: number } | undefined) ?? { free_renders_per_day: 2 },
);

const langCount = computed(() => (props.languagesCount && props.languagesCount > 0 ? props.languagesCount : 14));
const freeRenders = computed(() => studioConfig.value.free_renders_per_day ?? 2);

const visualList = computed<VisualStyleCard[]>(() =>
    props.visualStyles && props.visualStyles.length > 0
        ? props.visualStyles
        : [
              { slug: 'sinematik-realistis', name: 'Sinematik Realistis', icon: 'film', description: 'Tampilan film dokumenter 35mm dramatis.' },
              { slug: 'stickman-putih', name: 'Stickman Putih (2D)', icon: 'user', description: 'Ilustrasi 2D minimal kepala putih ekspresif.' },
              { slug: 'stickman-purba', name: 'Stickman Manusia Purba', icon: 'flame', description: 'Nuansa zaman batu, gua purba, dan api unggun.' },
              { slug: 'anime-2d', name: 'Anime Jepang 2D', icon: 'sparkles', description: 'Cel shading anime 2D bersih & latar lukisan.' },
              { slug: 'animasi-3d', name: 'Animasi 3D Stylized', icon: 'box', description: 'Gaya CGI 3D modern berkarakter ekspresif.' },
              { slug: 'clay-3d', name: 'Clay 3D / Plastisin', icon: 'layers', description: 'Diorama tanah liat bergaya stop-motion.' },
              { slug: 'komik-webtoon', name: 'Komik / Webtoon', icon: 'book', description: 'Garis tinta tegas dengan warna cerah.' },
              { slug: 'futuristik-neon', name: 'Futuristik Sci-Fi Neon', icon: 'zap', description: 'Estetika sci-fi cahaya cyan & magenta.' },
          ],
);

const motionList = computed<MotionStyleCard[]>(() =>
    props.motionStyles && props.motionStyles.length > 0
        ? props.motionStyles
        : [
              { slug: 'kartun-flat', name: 'Kartun Flat', tagline: 'Ilustrasi pastel bergaris tepi', description: 'Tokoh kartun ekspresif untuk segala topik.', renderer: 'flat' },
              { slug: 'whiteboard-sketch', name: 'Whiteboard Sketch', tagline: 'Papan tulis digambar tangan', description: 'Sketsa spidol edukatif dengan sorotan warna.', renderer: 'whiteboard' },
              { slug: 'stickman', name: 'Stickman', tagline: 'Komik harian, judul besar', description: 'Tokoh lidi jenaka penuh aksi & variasi.', renderer: 'stickman' },
              { slug: 'stickman-purba', name: 'Stickman Manusia Purba', tagline: 'Zaman batu: gua, api, mamut', description: 'Petualangan prasejarah unik & lucu.', renderer: 'stickman_prehistoric' },
              { slug: 'paper-cut', name: 'Paper Cut', tagline: 'Kolase potongan kertas berlapis', description: 'Diorama karton 12 fps stop-motion.', renderer: 'papercut' },
              { slug: 'peta-sejarah', name: 'Peta Sejarah', tagline: 'Peta kuno, rute, wilayah menyala', description: 'Kamera terbang di atas perkamen sejarah.', renderer: 'map' },
              { slug: 'kinetic-typography', name: 'Kinetic Typography', tagline: 'Tipografi 3D ikuti irama suara', description: 'Kata demi kata dinamis & tema kustom.', renderer: 'kinetic' },
          ],
);

const packageList = computed<CreditPackageCard[]>(() =>
    props.creditPackages && props.creditPackages.length > 0
        ? props.creditPackages
        : [
              { slug: 'starter', name: 'Paket Starter', credits: 250, price_idr: 44000, badge: null, perks: ['Cocok untuk uji coba Gambar Pro & Render ekstra', 'Kredit berlaku selamanya tanpa hangus'] },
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
                  question: 'Bagaimana alur membuat video di Sinema Studio?',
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
                  question: 'Bagaimana cara menjaga wajah karakter tetap konsisten?',
                  answer_md: 'Gunakan fitur **Kunci Karakter (DNA)** di Storyboard agar ciri wajah, usia, dan pakaian karakter otomatis terkunci di seluruh adegan.',
              },
          ],
);

function parseBoldSegments(md: string): Array<{ text: string; bold: boolean }> {
    const clean = md.replace(/`/g, '');
    const parts = clean.split(/(\*\*[^*]+\*\*)/g);
    return parts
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
    <div class="cine-bg min-h-screen pb-24 text-[#e6f0ff] antialiased selection:bg-cyan-400/30 selection:text-cyan-100">
        <!-- STICKY TOP NAVBAR -->
        <header class="sticky top-0 z-40 border-b border-[#13233d] bg-[#030712]/85 backdrop-blur-md">
            <div class="mx-auto flex max-w-6xl items-center justify-between gap-4 px-4 py-3 sm:px-6">
                <a href="#" class="flex items-center gap-2.5">
                    <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-gradient-to-br from-cyan-400 to-blue-600 text-sm font-black text-slate-950 shadow-[0_0_16px_rgba(34,211,238,0.45)]">
                        S
                    </span>
                    <span class="text-sm font-extrabold tracking-tight text-white sm:text-base">{{ t('app.name') }}</span>
                </a>

                <nav class="hidden items-center gap-6 text-xs font-medium text-[#8fa3c4] md:flex">
                    <a href="#cara-kerja" class="transition hover:text-cyan-300">{{ t('landing.nav_how') }}</a>
                    <a href="#gaya-visual" class="transition hover:text-cyan-300">{{ t('landing.nav_styles') }}</a>
                    <a href="#harga" class="transition hover:text-cyan-300">{{ t('landing.nav_pricing') }}</a>
                    <a href="#faq" class="transition hover:text-cyan-300">{{ t('landing.nav_faq') }}</a>
                </nav>

                <div class="flex items-center gap-2">
                    <button
                        type="button"
                        class="rounded-lg border border-[#1e4a7a] bg-[#0c1a30] px-2.5 py-1.5 text-[11px] font-semibold uppercase text-cyan-300 transition hover:border-cyan-400"
                        @click="toggleLang"
                    >
                        {{ locale }}
                    </button>
                    <a
                        href="/auth/google/redirect"
                        class="rounded-xl bg-gradient-to-br from-sky-500 to-blue-600 px-3.5 py-2 text-xs font-bold text-white shadow-[0_0_20px_rgba(14,165,233,0.35)] transition hover:brightness-110"
                    >
                        {{ t('landing.nav_cta') }}
                    </a>
                </div>
            </div>
        </header>

        <main>
            <!-- SECTION 1: HERO -->
            <section class="relative overflow-hidden px-4 pt-12 pb-16 sm:px-6 md:pt-16 md:pb-20">
                <div class="mx-auto max-w-5xl text-center">
                    <div
                        v-if="flashError"
                        class="mx-auto mb-6 max-w-lg rounded-xl border border-rose-500/40 bg-rose-500/10 px-4 py-3 text-xs text-rose-300"
                    >
                        {{ flashError }}
                    </div>

                    <div class="inline-flex flex-wrap items-center justify-center gap-2 rounded-full border border-[#1e4a7a] bg-[#0c1a30]/90 px-3.5 py-1.5 text-xs text-[#cfe3ff]">
                        <span class="rounded-full border border-emerald-400/60 bg-emerald-500/15 px-2 py-0.5 text-[10px] font-bold uppercase tracking-wider text-emerald-300">
                            {{ t('landing.hero_badge_new') }}
                        </span>
                        <span>{{ t('landing.hero_badge_text') }}</span>
                    </div>

                    <h1 class="mt-6 text-4xl leading-[1.1] font-black tracking-tight text-white sm:text-5xl md:text-6xl">
                        {{ t('landing.hero_title_1') }}
                        <span class="block bg-gradient-to-r from-sky-400 via-blue-500 to-violet-400 bg-clip-text text-transparent">
                            {{ t('landing.hero_title_grad') }}
                        </span>
                        <span class="mt-1 block">{{ t('landing.hero_title_2') }}</span>
                    </h1>

                    <p class="mx-auto mt-5 max-w-2xl text-sm leading-relaxed text-[#cfe3ff] sm:text-base">
                        {{ t('landing.hero_sub') }}
                    </p>

                    <div class="mt-6 flex flex-wrap items-center justify-center gap-2.5">
                        <span class="inline-flex items-center gap-2 rounded-full border border-emerald-500/50 bg-emerald-500/10 px-4 py-1.5 text-xs font-semibold text-emerald-300">
                            🌐 {{ t('landing.hero_lang_pill', { count: langCount }) }}
                        </span>
                        <span class="inline-flex items-center gap-2 rounded-full border border-cyan-400/50 bg-cyan-500/10 px-4 py-1.5 text-xs font-semibold text-cyan-300">
                            🎁 {{ t('auth.signup_perk', { credits: 4, renders: freeRenders }) }}
                        </span>
                    </div>

                    <div class="mt-4 flex flex-wrap items-center justify-center gap-2 text-[11px] text-[#8fa3c4]">
                        <span v-for="dev in ['PC / Laptop', 'Android', 'iPhone / iPad', 'Tablet PWA']" :key="dev" class="rounded-lg border border-[#1e4a7a] bg-[#0c1a30]/70 px-3 py-1">
                            {{ dev }}
                        </span>
                    </div>

                    <!-- Primary Login / Start CTAs -->
                    <div class="mt-8 flex flex-wrap items-center justify-center gap-3">
                        <a
                            href="/auth/google/redirect"
                            class="inline-flex items-center justify-center gap-2.5 rounded-xl bg-gradient-to-br from-sky-500 to-blue-600 px-7 py-3.5 text-sm font-extrabold text-white shadow-[0_0_26px_rgba(14,165,233,0.45)] transition hover:brightness-110"
                        >
                            <span>{{ t('auth.login_google') }} — {{ t('landing.hero_cta_free') }}</span>
                        </a>
                        <a
                            href="#cara-kerja"
                            class="inline-flex items-center justify-center rounded-xl border border-[#1e4a7a] bg-[#0c1a30] px-6 py-3.5 text-sm font-semibold text-[#cfe3ff] transition hover:border-cyan-400 hover:text-white"
                        >
                            {{ t('landing.hero_cta_how') }}
                        </a>
                    </div>

                    <!-- Local Demo Quick-Login (Only rendered in local debug mode) -->
                    <div
                        v-if="demoAccounts && demoAccounts.length > 0"
                        class="mx-auto mt-6 max-w-lg rounded-2xl border border-amber-400/35 bg-[#0c1a30]/95 p-4 text-left"
                    >
                        <p class="font-mono text-[11px] font-bold uppercase tracking-wider text-amber-300">
                            // {{ t('auth.demo_title') }}
                        </p>
                        <p class="mt-0.5 text-[11px] text-[#8fa3c4]">{{ t('auth.demo_hint') }}</p>
                        <div class="mt-2.5 grid gap-2 sm:grid-cols-3">
                            <button
                                v-for="acc in demoAccounts"
                                :key="acc.email"
                                type="button"
                                :disabled="loadingEmail !== null"
                                class="flex flex-col rounded-xl border border-[#1e4a7a] bg-[#061024] px-3 py-2 text-left text-xs transition hover:border-amber-400/60 hover:bg-[#0c1a30] disabled:opacity-60"
                                @click="loginAsDemo(acc.email)"
                            >
                                <span class="truncate font-bold text-white">{{ acc.name }}</span>
                                <span class="mt-0.5 flex items-center justify-between text-[10px] text-amber-300">
                                    <span>{{ acc.role }}</span>
                                    <span class="font-mono">{{ acc.credits }} cr</span>
                                </span>
                            </button>
                        </div>
                    </div>

                    <!-- Interactive Live Studio Showcase Mockup -->
                    <div class="mx-auto mt-10 max-w-4xl rounded-2xl border-2 border-cyan-400/70 bg-[#0c1a30] p-3 shadow-[0_0_40px_rgba(34,211,238,0.18)] sm:p-5">
                        <div class="mb-3 flex flex-wrap items-center justify-between gap-2 border-b border-[#13233d] pb-3">
                            <div class="flex items-center gap-1.5">
                                <span class="h-2.5 w-2.5 rounded-full bg-rose-400" />
                                <span class="h-2.5 w-2.5 rounded-full bg-amber-400" />
                                <span class="h-2.5 w-2.5 rounded-full bg-emerald-400" />
                                <span class="ml-2 font-mono text-[11px] text-cyan-300">sinema-studio · workspace</span>
                            </div>
                            <div class="flex flex-wrap gap-1.5 text-[11px]">
                                <button
                                    type="button"
                                    class="rounded-lg px-3 py-1 font-semibold transition"
                                    :class="previewTab === 'video' ? 'bg-cyan-400 text-slate-950' : 'bg-[#061024] text-[#8fa3c4] hover:text-white'"
                                    @click="previewTab = 'video'"
                                >
                                    Video AI Storyboard
                                </button>
                                <button
                                    type="button"
                                    class="rounded-lg px-3 py-1 font-semibold transition"
                                    :class="previewTab === 'motion' ? 'bg-cyan-400 text-slate-950' : 'bg-[#061024] text-[#8fa3c4] hover:text-white'"
                                    @click="previewTab = 'motion'"
                                >
                                    Motion Studio (7 Gaya)
                                </button>
                                <button
                                    type="button"
                                    class="rounded-lg px-3 py-1 font-semibold transition"
                                    :class="previewTab === 'merger' ? 'bg-cyan-400 text-slate-950' : 'bg-[#061024] text-[#8fa3c4] hover:text-white'"
                                    @click="previewTab = 'merger'"
                                >
                                    Merger &amp; Render MP4
                                </button>
                            </div>
                        </div>

                        <div v-if="previewTab === 'video'" class="grid gap-3 text-left sm:grid-cols-3">
                            <div class="rounded-xl border border-[#1e4a7a] bg-[#061024] p-3">
                                <p class="font-mono text-[10px] text-amber-300">// DNA KARAKTER TERKUNCI</p>
                                <p class="mt-1 text-xs font-bold text-white">Detektif Arka · Mantel Gelap</p>
                                <p class="mt-1 text-[11px] text-[#8fa3c4]">Konsistensi wajah &amp; pakaian otomatis diterapkan di semua shot.</p>
                            </div>
                            <div class="rounded-xl border border-[#1e4a7a] bg-[#061024] p-3">
                                <p class="font-mono text-[10px] text-cyan-300">// 4 SHOT OTOMATIS PER ADEGAN</p>
                                <div class="mt-2 grid grid-cols-2 gap-1.5">
                                    <div class="rounded bg-gradient-to-br from-sky-900/80 to-indigo-950 p-2 text-[10px] text-cyan-200">Shot 1 · Wide</div>
                                    <div class="rounded bg-gradient-to-br from-amber-900/60 to-slate-900 p-2 text-[10px] text-amber-200">Shot 2 · Close</div>
                                    <div class="rounded bg-gradient-to-br from-emerald-900/60 to-slate-900 p-2 text-[10px] text-emerald-200">Shot 3 · Tracking</div>
                                    <div class="rounded bg-gradient-to-br from-violet-900/60 to-slate-900 p-2 text-[10px] text-violet-200">Shot 4 · Reveal</div>
                                </div>
                            </div>
                            <div class="rounded-xl border border-[#1e4a7a] bg-[#061024] p-3">
                                <p class="font-mono text-[10px] text-emerald-300">// VOICE OVER &amp; GAMBAR MASSAL</p>
                                <p class="mt-1 text-xs font-bold text-white">Batch 0 Kredit Cloudflare + Gemini</p>
                                <div class="mt-2 h-2 w-full overflow-hidden rounded-full bg-slate-800">
                                    <div class="h-full w-4/5 rounded-full bg-gradient-to-r from-cyan-400 to-emerald-400" />
                                </div>
                                <p class="mt-1.5 font-mono text-[10px] text-emerald-300">100% Sinkron Audio + Subtitle</p>
                            </div>
                        </div>

                        <div v-else-if="previewTab === 'motion'" class="grid gap-3 text-left sm:grid-cols-3">
                            <div class="rounded-xl border border-[#1e4a7a] bg-[#061024] p-3">
                                <p class="font-mono text-[10px] text-cyan-300">// STICKMAN &amp; PURBA</p>
                                <p class="mt-1 text-xs font-bold text-white">Artikulasi Lutut, Siku &amp; Ekspresi</p>
                                <p class="mt-1 text-[11px] text-[#8fa3c4]">Atur ukuran tokoh 0.6×–2.4×, arah gerak, properti tombak/obor, &amp; kamera dinamis.</p>
                            </div>
                            <div class="rounded-xl border border-[#1e4a7a] bg-[#061024] p-3">
                                <p class="font-mono text-[10px] text-amber-300">// KINETIC TYPOGRAPHY 3D</p>
                                <p class="mt-1 text-xs font-bold text-white">Layout Sudut Kubus 3D &amp; Kalibrasi</p>
                                <p class="mt-1 text-[11px] text-[#8fa3c4]">Bebas pilih arah masuk/keluar, ketebalan huruf, spotlight, &amp; warna tema.</p>
                            </div>
                            <div class="rounded-xl border border-[#1e4a7a] bg-[#061024] p-3">
                                <p class="font-mono text-[10px] text-emerald-300">// KARTUN, PAPER CUT, PETA</p>
                                <p class="mt-1 text-xs font-bold text-white">Sinkron Otomatis ke Voice Over</p>
                                <p class="mt-1 text-[11px] text-[#8fa3c4]">Durasi adegan selaras dengan tempo suara narator hingga 3 menit.</p>
                            </div>
                        </div>

                        <div v-else class="grid gap-3 text-left sm:grid-cols-3">
                            <div class="rounded-xl border border-[#1e4a7a] bg-[#061024] p-3">
                                <p class="font-mono text-[10px] text-cyan-300">// WEBCODECS CLIENT RENDER</p>
                                <p class="mt-1 text-xs font-bold text-white">Render MP4 H.264/AAC di Browser</p>
                                <p class="mt-1 text-[11px] text-[#8fa3c4]">Tanpa antre server, mendukung 16:9 YouTube, 9:16 Reels/Shorts, 1:1, &amp; 4:5.</p>
                            </div>
                            <div class="rounded-xl border border-[#1e4a7a] bg-[#061024] p-3">
                                <p class="font-mono text-[10px] text-amber-300">// AUDIO MIXING OTOMATIS</p>
                                <p class="mt-1 text-xs font-bold text-white">Voice Over + BGM Ducking</p>
                                <p class="mt-1 text-[11px] text-[#8fa3c4]">Volume musik latar mengecil otomatis saat narator berbicara.</p>
                            </div>
                            <div class="rounded-xl border border-[#1e4a7a] bg-[#061024] p-3">
                                <p class="font-mono text-[10px] text-emerald-300">// WATERMARK &amp; SUBTITLE</p>
                                <p class="mt-1 text-xs font-bold text-white">Siap Upload Tanpa Edit Lagi</p>
                                <p class="mt-1 text-[11px] text-[#8fa3c4]">Atur gaya subtitle, efek kamera per klip, dan watermark teks/logo PNG.</p>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <!-- SECTION 2: PAIN POINTS -->
            <section class="border-t border-[#13233d] px-4 py-14 sm:px-6">
                <div class="mx-auto max-w-5xl text-center">
                    <p class="font-mono text-xs text-rose-400">// {{ t('landing.pain_kicker') }}</p>
                    <h2 class="mx-auto mt-2 max-w-2xl text-2xl font-extrabold text-white sm:text-3xl">
                        {{ t('landing.pain_title') }}
                    </h2>

                    <div class="mt-8 grid gap-4 text-left md:grid-cols-3">
                        <div class="rounded-2xl border border-[#1e4a7a] bg-[#0c1a30] p-5">
                            <span class="text-2xl">⏳</span>
                            <h3 class="mt-3 text-sm font-bold text-white">{{ t('landing.pain_1_title') }}</h3>
                            <p class="mt-1.5 text-xs leading-relaxed text-[#8fa3c4]">{{ t('landing.pain_1_desc') }}</p>
                        </div>
                        <div class="rounded-2xl border border-[#1e4a7a] bg-[#0c1a30] p-5">
                            <span class="text-2xl">🖼️</span>
                            <h3 class="mt-3 text-sm font-bold text-white">{{ t('landing.pain_2_title') }}</h3>
                            <p class="mt-1.5 text-xs leading-relaxed text-[#8fa3c4]">{{ t('landing.pain_2_desc') }}</p>
                        </div>
                        <div class="rounded-2xl border border-[#1e4a7a] bg-[#0c1a30] p-5">
                            <span class="text-2xl">📂</span>
                            <h3 class="mt-3 text-sm font-bold text-white">{{ t('landing.pain_3_title') }}</h3>
                            <p class="mt-1.5 text-xs leading-relaxed text-[#8fa3c4]">{{ t('landing.pain_3_desc') }}</p>
                        </div>
                    </div>

                    <p class="mt-8 text-base font-extrabold text-sky-400 sm:text-lg">
                        {{ t('landing.pain_closing') }}
                    </p>
                </div>
            </section>

            <!-- SECTION 3: PERKS CHECKLIST -->
            <section class="px-4 py-14 sm:px-6">
                <div class="mx-auto max-w-3xl">
                    <p class="text-center font-mono text-xs text-cyan-400">// {{ t('landing.perks_kicker') }}</p>
                    <h2 class="mt-2 text-center text-2xl font-extrabold text-white sm:text-3xl">
                        {{ t('landing.perks_title') }}
                    </h2>

                    <ul class="mt-8 divide-y divide-[#13233d] rounded-2xl border border-[#1e4a7a] bg-[#0c1a30]/90 px-5 py-2">
                        <li v-for="idx in 8" :key="idx" class="flex items-start gap-3 py-3.5 text-sm text-[#cfe3ff]">
                            <span class="mt-0.5 text-emerald-400">✓</span>
                            <span>{{ idx === 7 ? t('landing.perk_7', { count: langCount }) : t(`landing.perk_${idx}`) }}</span>
                        </li>
                    </ul>
                </div>
            </section>

            <!-- SECTION 4: TANPA SKILL EDITING -->
            <section class="px-4 py-10 text-center sm:px-6">
                <div class="mx-auto max-w-4xl rounded-2xl border border-[#1e4a7a] bg-gradient-to-br from-[#0c1a30] to-[#061024] p-7">
                    <p class="font-mono text-xs text-amber-400">// {{ t('landing.no_edit_kicker') }}</p>
                    <h2 class="mt-2 text-2xl font-black text-white sm:text-3xl">
                        {{ t('landing.no_edit_title') }}
                    </h2>
                    <p class="mx-auto mt-2 max-w-xl text-xs leading-relaxed text-[#8fa3c4] sm:text-sm">
                        {{ t('landing.no_edit_desc') }}
                    </p>
                </div>
            </section>

            <!-- SECTION 5: 16 VISUAL STYLES & 7 MOTION STYLES -->
            <section id="gaya-visual" class="px-4 py-14 sm:px-6">
                <div class="mx-auto max-w-6xl">
                    <p class="text-center font-mono text-xs text-cyan-400">// {{ t('landing.styles_kicker') }}</p>
                    <h2 class="mt-2 text-center text-2xl font-extrabold text-white sm:text-3xl">
                        {{ t('landing.styles_title') }}
                    </h2>

                    <!-- Highlight summary card -->
                    <div class="mx-auto mt-7 max-w-2xl rounded-2xl border-2 border-cyan-400 bg-[#0c1a30] p-5 shadow-[0_0_0_4px_rgba(34,211,238,0.14)]">
                        <h3 class="text-center text-sm font-extrabold text-white">
                            {{ t('landing.styles_box_title') }}
                        </h3>
                        <div class="mt-3 grid gap-2 text-xs text-[#cfe3ff] sm:grid-cols-2">
                            <p><span class="mr-1.5 text-emerald-400">✓</span>{{ t('landing.styles_box_1') }}</p>
                            <p><span class="mr-1.5 text-emerald-400">✓</span>{{ t('landing.styles_box_2') }}</p>
                            <p><span class="mr-1.5 text-emerald-400">✓</span>{{ t('landing.styles_box_3') }}</p>
                            <p><span class="mr-1.5 text-emerald-400">✓</span>{{ t('landing.styles_box_4') }}</p>
                        </div>
                    </div>

                    <!-- 16 Visual Styles Grid -->
                    <div class="mt-8 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <div
                            v-for="(vs, i) in visualList"
                            :key="vs.slug"
                            class="rounded-xl border border-[#1e4a7a] bg-[#0c1a30] p-4 transition hover:border-cyan-400/70"
                        >
                            <div class="flex items-center justify-between">
                                <span class="font-mono text-[10px] text-cyan-400">#{{ String(i + 1).padStart(2, '0') }}</span>
                                <span class="rounded bg-[#061024] px-2 py-0.5 text-[10px] text-[#8fa3c4]">{{ vs.icon }}</span>
                            </div>
                            <h4 class="mt-2 text-xs font-bold text-white">{{ vs.name }}</h4>
                            <p class="mt-1 text-[11px] leading-relaxed text-[#8fa3c4]">{{ vs.description }}</p>
                        </div>
                    </div>

                    <!-- 7 Motion Studio Styles -->
                    <p class="mt-12 text-center font-mono text-xs text-amber-400">// {{ t('landing.motion_kicker') }}</p>
                    <h3 class="mt-1 text-center text-xl font-extrabold text-white">
                        {{ t('landing.motion_title') }}
                    </h3>
                    <div class="mt-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <div
                            v-for="ms in motionList"
                            :key="ms.slug"
                            class="rounded-xl border border-cyan-400/35 bg-[#061024] p-4"
                        >
                            <p class="font-mono text-[10px] uppercase text-cyan-300">{{ ms.renderer }}</p>
                            <h4 class="mt-1 text-sm font-bold text-white">{{ ms.name }}</h4>
                            <p class="mt-0.5 text-[11px] font-medium text-amber-300">{{ ms.tagline }}</p>
                            <p class="mt-1.5 text-[11px] leading-relaxed text-[#8fa3c4]">{{ ms.description }}</p>
                        </div>
                    </div>
                </div>
            </section>

            <!-- SECTION 6: OLD WAY VS SINEMA STUDIO -->
            <section class="px-4 py-14 sm:px-6">
                <div class="mx-auto max-w-5xl">
                    <h2 class="text-center text-2xl font-extrabold text-white sm:text-3xl">
                        {{ t('landing.compare_title') }}
                    </h2>
                    <p class="mt-1.5 text-center text-xs text-[#8fa3c4] sm:text-sm">
                        {{ t('landing.compare_sub') }}
                    </p>

                    <div class="mt-8 grid gap-5 md:grid-cols-2">
                        <div class="rounded-2xl border border-rose-500/40 bg-[#0c1a30] p-6">
                            <h3 class="text-sm font-extrabold text-rose-400">✕ {{ t('landing.compare_old_title') }}</h3>
                            <ul class="mt-4 space-y-3 text-xs text-[#cfe3ff]">
                                <li v-for="i in 5" :key="i" class="flex items-start gap-2.5 border-b border-[#13233d] pb-2.5 last:border-0">
                                    <span class="font-bold text-rose-400">✕</span>
                                    <span>{{ t(`landing.compare_old_${i}`) }}</span>
                                </li>
                            </ul>
                        </div>

                        <div class="rounded-2xl border-2 border-emerald-400 bg-[#0c1a30] p-6 shadow-[0_0_28px_rgba(34,197,94,0.16)]">
                            <h3 class="text-sm font-extrabold text-emerald-400">✓ {{ t('landing.compare_new_title') }}</h3>
                            <ul class="mt-4 space-y-3 text-xs text-[#cfe3ff]">
                                <li v-for="i in 6" :key="i" class="flex items-start gap-2.5 border-b border-[#13233d] pb-2.5 last:border-0">
                                    <span class="font-bold text-emerald-400">✓</span>
                                    <span>{{ t(`landing.compare_new_${i}`) }}</span>
                                </li>
                            </ul>
                        </div>
                    </div>
                </div>
            </section>

            <!-- SECTION 7: HOW IT WORKS (3 STEPS) -->
            <section id="cara-kerja" class="border-t border-[#13233d] px-4 py-14 sm:px-6">
                <div class="mx-auto max-w-5xl">
                    <p class="text-center font-mono text-xs text-cyan-400">// {{ t('landing.how_kicker') }}</p>
                    <h2 class="mt-2 text-center text-2xl font-extrabold text-white sm:text-3xl">
                        {{ t('landing.how_title') }}
                    </h2>

                    <!-- 5-node horizontal pipeline -->
                    <div class="mt-8 flex flex-wrap items-center justify-center gap-2 text-xs">
                        <span class="rounded-xl border border-[#1e4a7a] bg-[#0c1a30] px-3 py-2 font-semibold">✍️ Ketik Ide</span>
                        <span class="text-cyan-400">→</span>
                        <span class="rounded-xl border border-[#1e4a7a] bg-[#0c1a30] px-3 py-2 font-semibold">📜 Naskah &amp; 3 Angle</span>
                        <span class="text-cyan-400">→</span>
                        <span class="rounded-xl border border-[#1e4a7a] bg-[#0c1a30] px-3 py-2 font-semibold">🎨 Visual &amp; Voice AI</span>
                        <span class="text-cyan-400">→</span>
                        <span class="rounded-xl border border-[#1e4a7a] bg-[#0c1a30] px-3 py-2 font-semibold">🎬 Auto Merger</span>
                        <span class="text-cyan-400">→</span>
                        <span class="rounded-xl border border-emerald-400/50 bg-emerald-500/10 px-3 py-2 font-bold text-emerald-300">📤 Download MP4</span>
                    </div>

                    <div class="mt-8 grid gap-4 md:grid-cols-3">
                        <div class="rounded-2xl border border-[#1e4a7a] bg-[#0c1a30] p-5">
                            <p class="font-mono text-[11px] font-bold text-amber-400">LANGKAH 01 · NICHE &amp; ANGLE</p>
                            <h3 class="mt-2 text-sm font-bold text-white">{{ t('landing.step_1_title') }}</h3>
                            <p class="mt-1.5 text-xs leading-relaxed text-[#8fa3c4]">{{ t('landing.step_1_desc') }}</p>
                        </div>
                        <div class="rounded-2xl border border-[#1e4a7a] bg-[#0c1a30] p-5">
                            <p class="font-mono text-[11px] font-bold text-amber-400">LANGKAH 02 · MASSAL &amp; DNA</p>
                            <h3 class="mt-2 text-sm font-bold text-white">{{ t('landing.step_2_title') }}</h3>
                            <p class="mt-1.5 text-xs leading-relaxed text-[#8fa3c4]">{{ t('landing.step_2_desc') }}</p>
                        </div>
                        <div class="rounded-2xl border border-[#1e4a7a] bg-[#0c1a30] p-5">
                            <p class="font-mono text-[11px] font-bold text-amber-400">LANGKAH 03 · 1-KLIK RENDER</p>
                            <h3 class="mt-2 text-sm font-bold text-white">{{ t('landing.step_3_title') }}</h3>
                            <p class="mt-1.5 text-xs leading-relaxed text-[#8fa3c4]">{{ t('landing.step_3_desc') }}</p>
                        </div>
                    </div>

                    <div class="mt-8 text-center">
                        <a
                            href="/auth/google/redirect"
                            class="inline-flex rounded-xl bg-gradient-to-br from-sky-500 to-blue-600 px-6 py-3 text-xs font-extrabold text-white shadow-[0_0_22px_rgba(14,165,233,0.4)] transition hover:brightness-110"
                        >
                            {{ t('landing.try_now_btn') }}
                        </a>
                    </div>
                </div>
            </section>

            <!-- SECTION 8: TARGET PLATFORMS & MULTI-LANGUAGE -->
            <section class="px-4 py-14 sm:px-6">
                <div class="mx-auto max-w-5xl">
                    <p class="text-center font-mono text-xs text-cyan-400">// {{ t('landing.platform_kicker') }}</p>
                    <h2 class="mt-2 text-center text-2xl font-extrabold text-white sm:text-3xl">
                        {{ t('landing.platform_title') }}
                    </h2>

                    <div class="mt-8 grid gap-4 md:grid-cols-3">
                        <div class="rounded-2xl border border-[#1e4a7a] border-t-4 border-t-rose-500 bg-[#0c1a30] p-5">
                            <h3 class="text-sm font-extrabold text-white">YouTube</h3>
                            <p class="mt-1 font-mono text-[11px] text-rose-300">Video Panjang 16:9 · Shorts 9:16</p>
                            <p class="mt-2 text-xs text-[#8fa3c4]">{{ t('landing.plat_yt_desc') }}</p>
                        </div>
                        <div class="rounded-2xl border border-[#1e4a7a] border-t-4 border-t-cyan-400 bg-[#0c1a30] p-5">
                            <h3 class="text-sm font-extrabold text-white">TikTok</h3>
                            <p class="mt-1 font-mono text-[11px] text-cyan-300">Vertikal 9:16 · Stickman &amp; Kinetic</p>
                            <p class="mt-2 text-xs text-[#8fa3c4]">{{ t('landing.plat_tt_desc') }}</p>
                        </div>
                        <div class="rounded-2xl border border-[#1e4a7a] border-t-4 border-t-blue-500 bg-[#0c1a30] p-5">
                            <h3 class="text-sm font-extrabold text-white">Instagram &amp; Facebook</h3>
                            <p class="mt-1 font-mono text-[11px] text-blue-300">Reels 9:16 · Feed 1:1 / 4:5</p>
                            <p class="mt-2 text-xs text-[#8fa3c4]">{{ t('landing.plat_ig_desc') }}</p>
                        </div>
                    </div>
                </div>
            </section>

            <!-- SECTION 9: PRICING & FREE ACCESS (SINEMA STUDIO CREDIT PACKAGES) -->
            <section id="harga" class="border-t border-[#13233d] px-4 py-16 sm:px-6">
                <div class="mx-auto max-w-6xl">
                    <p class="text-center font-mono text-xs text-cyan-400">// {{ t('landing.pricing_kicker') }}</p>
                    <h2 class="mt-2 text-center text-2xl font-extrabold text-white sm:text-3xl">
                        {{ t('landing.pricing_title') }}
                    </h2>
                    <p class="mx-auto mt-2 max-w-xl text-center text-xs text-[#8fa3c4] sm:text-sm">
                        {{ t('landing.pricing_sub') }}
                    </p>

                    <!-- Free Forever Starter Tier -->
                    <div class="mx-auto mt-8 max-w-3xl rounded-2xl border-2 border-cyan-400 bg-[#0c1a30] p-6 shadow-[0_0_0_4px_rgba(34,211,238,0.14)]">
                        <div class="flex flex-wrap items-center justify-between gap-4">
                            <div>
                                <span class="font-mono text-[11px] font-bold uppercase text-emerald-300">AKSES GRATIS OTOMATIS SAAT DAFTAR</span>
                                <h3 class="mt-1 text-xl font-black text-white">Mulai Produksi Tanpa Langganan</h3>
                            </div>
                            <div class="text-right">
                                <span class="bg-gradient-to-r from-cyan-400 via-blue-500 to-pink-400 bg-clip-text text-3xl font-black text-transparent">
                                    Rp0
                                </span>
                                <p class="text-[11px] text-[#8fa3c4]">Berlaku selamanya</p>
                            </div>
                        </div>

                        <div class="mt-4 grid gap-2 rounded-xl border border-dashed border-[#1e4a7a] bg-[#061024] p-4 text-xs text-[#cfe3ff] sm:grid-cols-2">
                            <p><span class="mr-1.5 text-emerald-400">✓</span><strong>4 Kredit Gratis</strong> langsung untuk pengguna baru</p>
                            <p><span class="mr-1.5 text-emerald-400">✓</span><strong>{{ freeRenders }}× Render MP4 Gratis</strong> setiap hari (reset 00:00 WIB)</p>
                            <p><span class="mr-1.5 text-emerald-400">✓</span>Naskah, Voice Gemini &amp; Gambar Cloudflare <strong>0 Kredit</strong></p>
                            <p><span class="mr-1.5 text-emerald-400">✓</span>Simpan hingga 10 API Key rotasi otomatis + anti-rate-limit</p>
                        </div>

                        <a
                            href="/auth/google/redirect"
                            class="mt-5 flex w-full items-center justify-center rounded-xl bg-gradient-to-br from-sky-500 to-blue-600 py-3.5 text-sm font-extrabold text-white shadow-[0_0_22px_rgba(14,165,233,0.4)] transition hover:brightness-110"
                        >
                            {{ t('auth.login_google') }} — Klaim 4 Kredit Gratis Sekarang
                        </a>
                    </div>

                    <!-- Credit Top-Up Packages (Pay-As-You-Go, Never Expire) -->
                    <div class="mt-8 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <div
                            v-for="pkg in packageList"
                            :key="pkg.slug"
                            class="flex flex-col justify-between rounded-2xl p-5"
                            :class="
                                pkg.badge === 'Populer'
                                    ? 'border-2 border-cyan-400 bg-[#0c1a30] shadow-[0_0_28px_rgba(34,211,238,0.2)]'
                                    : 'border border-[#1e4a7a] bg-[#0c1a30]/90'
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
                                <p class="mt-0.5 font-mono text-xs font-bold text-cyan-300">
                                    {{ pkg.credits.toLocaleString('id-ID') }} Kredit
                                </p>

                                <ul class="mt-4 space-y-1.5 border-t border-dashed border-[#1e4a7a] pt-3 text-[11px] text-[#cfe3ff]">
                                    <li v-for="(perk, pIdx) in (pkg.perks ?? [])" :key="pIdx" class="flex items-start gap-1.5">
                                        <span class="text-emerald-400">✓</span>
                                        <span>{{ perk }}</span>
                                    </li>
                                </ul>
                            </div>

                            <a
                                href="/auth/google/redirect"
                                class="mt-5 block rounded-xl border border-[#1e4a7a] bg-[#061024] py-2.5 text-center text-xs font-bold text-cyan-300 transition hover:border-cyan-400 hover:bg-cyan-400 hover:text-slate-950"
                            >
                                Pilih {{ pkg.name }}
                            </a>
                        </div>
                    </div>
                </div>
            </section>

            <!-- SECTION 10: GUARANTEE & SECURITY -->
            <section class="px-4 py-8 sm:px-6">
                <div class="mx-auto flex max-w-4xl flex-col items-center gap-5 rounded-2xl border border-emerald-500/40 bg-[#0c1a30] p-6 sm:flex-row sm:text-left">
                    <div class="flex h-20 w-20 shrink-0 flex-col items-center justify-center rounded-full border-2 border-emerald-400 bg-emerald-500/15 text-center">
                        <span class="font-mono text-xs font-black text-emerald-300">AUTO</span>
                        <span class="font-mono text-[10px] font-bold text-emerald-200">REFUND</span>
                    </div>
                    <div>
                        <h3 class="text-base font-extrabold text-white">{{ t('landing.guarantee_title') }}</h3>
                        <p class="mt-1 text-xs leading-relaxed text-[#cfe3ff]">{{ t('landing.guarantee_desc') }}</p>
                    </div>
                </div>
            </section>

            <!-- SECTION 11: WHAT TO PREPARE -->
            <section class="px-4 py-12 sm:px-6">
                <div class="mx-auto max-w-5xl text-center">
                    <h2 class="text-xl font-extrabold text-white sm:text-2xl">{{ t('landing.prep_title') }}</h2>
                    <div class="mt-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <div class="rounded-xl border border-[#1e4a7a] bg-[#0c1a30] p-4">
                            <span class="text-2xl">💻</span>
                            <p class="mt-2 text-xs font-bold text-white">{{ t('landing.prep_1') }}</p>
                        </div>
                        <div class="rounded-xl border border-[#1e4a7a] bg-[#0c1a30] p-4">
                            <span class="text-2xl">🔑</span>
                            <p class="mt-2 text-xs font-bold text-white">{{ t('landing.prep_2') }}</p>
                        </div>
                        <div class="rounded-xl border border-[#1e4a7a] bg-[#0c1a30] p-4">
                            <span class="text-2xl">🎨</span>
                            <p class="mt-2 text-xs font-bold text-white">{{ t('landing.prep_3') }}</p>
                        </div>
                        <div class="rounded-xl border border-[#1e4a7a] bg-[#0c1a30] p-4">
                            <span class="text-2xl">📶</span>
                            <p class="mt-2 text-xs font-bold text-white">{{ t('landing.prep_4') }}</p>
                        </div>
                    </div>
                </div>
            </section>

            <!-- SECTION 12: FAQ ACCORDION -->
            <section id="faq" class="border-t border-[#13233d] px-4 py-14 sm:px-6">
                <div class="mx-auto max-w-3xl">
                    <p class="text-center font-mono text-xs text-cyan-400">// faq</p>
                    <h2 class="mt-2 text-center text-2xl font-extrabold text-white sm:text-3xl">
                        {{ t('landing.faq_title') }}
                    </h2>

                    <div class="mt-8 space-y-3">
                        <details
                            v-for="item in faqList"
                            :key="item.id"
                            class="group rounded-xl border border-[#1e4a7a] bg-[#0c1a30] px-5 py-4 text-xs open:border-cyan-400/70"
                        >
                            <summary class="flex cursor-pointer list-none items-center justify-between gap-4 font-bold text-white">
                                <span>{{ item.question }}</span>
                                <span class="font-mono text-base text-cyan-400 transition group-open:rotate-45">+</span>
                            </summary>
                            <p class="mt-3 border-t border-[#13233d] pt-3 leading-relaxed text-[#cfe3ff]">
                                <template v-for="(seg, sIdx) in parseBoldSegments(item.answer_md)" :key="sIdx">
                                    <strong v-if="seg.bold" class="font-bold text-white">{{ seg.text }}</strong>
                                    <span v-else>{{ seg.text }}</span>
                                </template>
                            </p>
                        </details>
                    </div>
                </div>
            </section>

            <!-- SECTION 13: FINAL URGENCY CTA -->
            <section class="px-4 py-14 text-center sm:px-6">
                <div class="mx-auto max-w-3xl rounded-2xl border border-cyan-400/50 bg-[#0c1a30] p-8 shadow-[0_0_32px_rgba(14,165,233,0.18)]">
                    <p class="text-xs text-[#8fa3c4]">{{ t('landing.final_agitate') }}</p>
                    <h2 class="mt-2 text-2xl font-black text-white sm:text-3xl">
                        {{ t('landing.final_title') }}
                    </h2>
                    <a
                        href="/auth/google/redirect"
                        class="mt-6 inline-flex items-center gap-2 rounded-xl bg-gradient-to-br from-sky-500 to-blue-600 px-8 py-3.5 text-sm font-extrabold text-white shadow-[0_0_24px_rgba(14,165,233,0.45)] transition hover:brightness-110"
                    >
                        {{ t('auth.login_google') }} →
                    </a>
                </div>
            </section>
        </main>

        <!-- FOOTER -->
        <footer class="border-t border-[#13233d] px-4 py-8 text-center text-xs text-[#8fa3c4]">
            <div class="mx-auto flex max-w-5xl flex-col items-center justify-between gap-3 sm:flex-row">
                <p>© {{ new Date().getFullYear() }} {{ t('app.name') }}. All rights reserved.</p>
                <div class="flex items-center gap-4">
                    <Link href="/legal/terms" class="transition hover:text-cyan-300">{{ t('auth.terms') }}</Link>
                    <span aria-hidden="true" class="text-[#1e4a7a]">•</span>
                    <Link href="/legal/privacy" class="transition hover:text-cyan-300">{{ t('auth.privacy') }}</Link>
                </div>
            </div>
        </footer>

        <!-- FLOATING STICKY BOTTOM CTA PILL (Visible after scrolling past Hero) -->
        <div
            v-if="showFloatingCta"
            class="pointer-events-none fixed inset-x-0 bottom-3 z-30 flex justify-center px-4"
        >
            <div class="pointer-events-auto flex w-full max-w-md items-center justify-between gap-3 rounded-2xl border border-cyan-400/60 bg-[#061024]/95 px-4 py-2.5 shadow-[0_8px_30px_rgba(3,7,18,0.85)] backdrop-blur-md">
                <div>
                    <p class="font-mono text-[10px] font-bold text-emerald-300">BONUS PENGGUNA BARU</p>
                    <p class="text-xs font-extrabold text-white">4 Kredit Gratis + {{ freeRenders }}× Render/Hari</p>
                </div>
                <a
                    href="/auth/google/redirect"
                    class="shrink-0 rounded-xl bg-gradient-to-br from-sky-500 to-blue-600 px-3.5 py-2 text-xs font-bold text-white shadow-[0_0_16px_rgba(14,165,233,0.4)] transition hover:brightness-110"
                >
                    Mulai →
                </a>
            </div>
        </div>
    </div>
</template>

<style scoped>
.cine-bg {
    background-color: #030712;
    background-image:
        radial-gradient(ellipse 80% 40% at 50% 0%, rgba(14, 165, 233, 0.2), transparent 70%),
        linear-gradient(rgba(56, 189, 248, 0.06) 1px, transparent 1px),
        linear-gradient(90deg, rgba(56, 189, 248, 0.06) 1px, transparent 1px);
    background-size: 100% 100%, 40px 40px, 40px 40px;
}
</style>
