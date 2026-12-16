<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import MusicLoopPanel from '@/Components/Music/MusicLoopPanel.vue';
import { api, extractApiError } from '@/lib/api';
import { downloadFileFromUrl, safeFilename } from '@/lib/download';
import { useAuthStore } from '@/stores/auth';

interface MusicFileItem {
    id: number;
    uuid: string;
    variant: number;
    duration_seconds: number | null;
    size_bytes: number | null;
    url: string | null;
    drive_backed_up?: boolean;
    drive_web_url?: string | null;
    archived_to_drive?: boolean;
}

interface MusicGenerationItem {
    uuid: string;
    mode: 'prompt' | 'lyrics';
    title: string | null;
    prompt: string | null;
    lyrics: string | null;
    styles: string | null;
    is_instrumental: boolean;
    source: string;
    status: string;
    progress: number;
    credit_cost: number;
    refunded_at: string | null;
    error_message: string | null;
    created_at: string | null;
    completed_at: string | null;
    project?: { uuid: string; title: string } | null;
    files: MusicFileItem[];
}

interface AlbumSummary {
    uuid: string;
    title: string;
    theme_idea: string;
    genre: string;
    aspect_ratio: string;
    track_count: number;
    tracks_count: number;
    audio_ready_count?: number;
    mv_ready_count?: number;
    status: string;
    compiled_url: string | null;
    created_at: string | null;
    created_label?: string | null;
}

interface PresetItem {
    id: number;
    name: string;
    styles: string;
    description: string | null;
    is_instrumental_default: boolean;
}

const props = defineProps<{
    music_config: {
        enabled: boolean;
        paused: boolean;
        pause_reason: string | null;
        has_api_key: boolean;
        credit_cost: number;
        free_trial: boolean;
    };
    drive_status?: {
        oauth_configured: boolean;
        connected: boolean;
        google_email: string | null;
        auto_backup: boolean;
        retention_days: number;
        backed_up_count: number;
        pending_backup_count: number;
    };
    presets: PresetItem[];
    generations: MusicGenerationItem[];
    albums: AlbumSummary[];
    languages: Array<{ code: string; name: string }>;
    visual_styles: Array<{ slug: string; name: string; icon: string | null; description: string | null }>;
    linked_project: { uuid: string; title: string; type: string } | null;
}>();

const authStore = useAuthStore();
const initialTabParam = typeof window !== 'undefined' ? new URLSearchParams(window.location.search).get('tab') : null;
const activeTab = ref<'song' | 'album' | 'loop'>(
    initialTabParam === 'loop'
        ? 'loop'
        : props.linked_project || (props.albums.length === 0 && props.generations.length > 0)
            ? 'song'
            : 'album',
);

// Song Generator Form
const mode = ref<'prompt' | 'lyrics'>('prompt');
const title = ref('');
const promptText = ref('');
const lyricsText = ref('');
const stylesText = ref('');
const isInstrumental = ref(Boolean(props.linked_project));
const busyGenerate = ref(false);
const busyLyrics = ref(false);
const busySuggest = ref(false);
const noticeMsg = ref<string | null>(null);
const errorMsg = ref<string | null>(null);
const generations = ref<MusicGenerationItem[]>(props.generations);
const albums = ref<AlbumSummary[]>(props.albums);
const busyDriveBackup = ref(false);
const driveInfo = ref(
    props.drive_status ?? {
        oauth_configured: false,
        connected: false,
        google_email: null,
        auto_backup: false,
        retention_days: 7,
        backed_up_count: 0,
        pending_backup_count: 0,
    },
);

async function handleBackupDriveNow(): Promise<void> {
    if (busyDriveBackup.value) return;
    busyDriveBackup.value = true;
    errorMsg.value = null;
    noticeMsg.value = null;
    try {
        const res = await api.backupDriveNow();
        noticeMsg.value = res.message || `Backup Google Drive selesai (${res.result.uploaded} diunggah).`;
        await refreshGenerations();
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        busyDriveBackup.value = false;
    }
}

// Album Planner Form
const albumTitle = ref('');
const albumIdea = ref('');
const albumGenre = ref('Pop Balada Indonesia');
const albumLanguage = ref('id');
const albumAspect = ref<'16:9' | '9:16' | '1:1'>('16:9');
const albumTrackCount = ref<number>(5);
const albumShotsPerTrack = ref<number>(4);
const albumVisualStyle = ref<string>(props.visual_styles[0]?.slug ?? '');
const albumCharacterLock = ref('');
const busyCreateAlbum = ref(false);

const hasActiveGenerations = computed(() =>
    generations.value.some((g) => ['queued', 'submitting', 'pending', 'processing', 'downloading'].includes(g.status)),
);

interface AlbumTemplate {
    badge: string;
    title: string;
    idea: string;
    genre: string;
    language: string;
    trackCount: number;
    shotsPerTrack?: number;
    aspect: '16:9' | '9:16' | '1:1';
    characterLock: string;
}

const albumTemplates: AlbumTemplate[] = [
    {
        badge: '🌙 Ramadhan Syahdu',
        title: 'Ramadhan yang Ku Rindu',
        idea: 'Perjalanan spiritual menyambut bulan suci Ramadhan dari awal kedatangan hilal, hangatnya sahur keluarga dan shalat subuh berjamaah, teduhnya tadarus sore, heningnya malam Lailatul Qadar, hingga haru malam takbir Idul Fitri.',
        genre: 'Religi Akustik Syahdu & Oud',
        language: 'id',
        trackCount: 5,
        aspect: '16:9',
        characterLock: 'Pemuda Muslim Indonesia berusia 26 tahun mengenakan baju koko putih bersih, sarung tenun gelap, dan peci hitam di masjid klasik bermandikan cahaya lentera hangat',
    },
    {
        badge: '🌊 Soft Sleep (Global)',
        title: 'Whispering Horizon — Deep Calm & Sleep',
        idea: 'An international wordless & soothing relaxation album flowing smoothly from gentle ocean dusk, warm felt piano rain, misty pine forest breeze, starry midnight stillness, to soft golden dawn awakening.',
        genre: 'Soft Ambient Piano & Meditation',
        language: 'en',
        trackCount: 5,
        aspect: '16:9',
        characterLock: 'Peaceful misty lakeside wooden cabin illuminated by warm golden lantern light surrounded by tranquil twilight pine trees, serene minimal cinema look',
    },
    {
        badge: '☕ Lo-Fi Fokus (Global)',
        title: 'Midnight Rainy Study Sessions',
        idea: 'Cozy lo-fi chillhop beats guiding a late-night creative session: warm espresso aroma, gentle rain tapping the cafe window, late midnight focus flow, quiet 3 AM daydream, and peaceful morning finish.',
        genre: 'Lo-Fi Chillhop & Rhodes Jazz',
        language: 'en',
        trackCount: 8,
        aspect: '16:9',
        characterLock: 'Young creative illustrator wearing oversized beige sweater and headphones sitting beside a rain-streaked glass window inside a warm glowing wooden coffee shop at night',
    },
    {
        badge: '💔 Pop Balada → Bangkit',
        title: 'Setelah Hujan Reda',
        idea: 'Kisah cinta dan proses berdamai dengan perpisahan: dimulai dari kenangan pertemuan pertama, malam sunyi penyesalan, belajar merelakan di bawah hujan kota, hingga menemukan ketenangan dan harapan baru di pagi cerah.',
        genre: 'Pop Balada Indonesia',
        language: 'id',
        trackCount: 5,
        aspect: '16:9',
        characterLock: 'Wanita Indonesia 25 tahun berambut sebahu mengenakan trench coat cokelat muda membawa payung transparan di jalanan kota senja yang memantulkan lampu jalan hangat',
    },
    {
        badge: '🎷 Luxury Jazz & Saxophone',
        title: 'Velvet Midnight Lounge — Saxophone & Piano',
        idea: 'Sophisticated smooth jazz saxophone and velvet grand piano playlist crafted for a luxury five-star hotel lobby at twilight: warm acoustic upright bass, brushed jazz drums, golden twilight cocktails, fireplace calm, and effortless late-night elegance.',
        genre: 'Smooth Jazz Saxophone, Warm Grand Piano & Luxury Hotel Lounge Instrumental',
        language: 'en',
        trackCount: 15,
        shotsPerTrack: 0,
        aspect: '16:9',
        characterLock: '',
    },
    {
        badge: '☕ Cafe Bossa Nova',
        title: 'Golden Hour Coffee Shop — Bossa Nova Jazz',
        idea: 'Warm sunlit European coffee shop ambience with smooth nylon-string bossa nova guitar, gentle brushed percussion, melodic muted trumpet and warm flute harmonies for morning focus, cozy reading, and good mood.',
        genre: 'Acoustic Bossa Nova Jazz, Warm Nylon Guitar & Cozy Cafe Lounge',
        language: 'en',
        trackCount: 15,
        shotsPerTrack: 0,
        aspect: '16:9',
        characterLock: '',
    },
    {
        badge: '📱 Shorts Hikmah (9:16)',
        title: 'Ketenangan Doa Penyejuk Hati',
        idea: 'Tiga lagu doa dan muhasabah singkat berdurasi padat untuk konten vertikal Shorts/Reels: ketenangan pagi sebelum beraktivitas, penguat hati saat diuji kesulitan, dan rasa syukur menutup malam.',
        genre: 'Nasheed Akustik Modern',
        language: 'id',
        trackCount: 3,
        aspect: '9:16',
        characterLock: 'Wanita berhijab pastel lembut membaca doa di teras taman bernuansa matahari terbit keemasan dengan cahaya lembut menenangkan',
    },
];

interface SongTemplate {
    badge: string;
    mode: 'prompt' | 'lyrics';
    title: string;
    prompt: string;
    lyrics: string;
    styles: string;
    isInstrumental: boolean;
}

const songTemplates: SongTemplate[] = [
    {
        badge: '🌊 Soft Relaxation (Luar Negeri)',
        mode: 'prompt',
        title: 'Serene Horizon — Soft Relaxation',
        prompt: 'Ultra-gentle soft ambient relaxation and sleep meditation music for an international YouTube audience. Warm felt piano notes, soothing etheric strings pad, calm unhurried pacing.',
        lyrics: '',
        styles: 'soft ambient piano, warm etheric pad, serene meditation chillout, gentle acoustic harp, 62 bpm, peaceful sleep calm, clean lush studio mix',
        isInstrumental: true,
    },
    {
        badge: '🌙 Ramadhan Rindu (Dengan Lirik)',
        mode: 'lyrics',
        title: 'Ramadhan yang Ku Rindu',
        prompt: 'Lagu religi akustik hangat penuh kerinduan kepada suasana Ramadhan.',
        lyrics: "[Verse 1]\nAngin malam berembus tenang\nMenyapa hati yang lama menanti\nLantunan ayat di sudut masjid\nMenyejukkan jiwa yang letih ini\n\n[Chorus]\nYa Allah sampaikan langkah kami\nPada Ramadhan yang selalu ku rindu\nBeri cahaya di setiap sujud sepi\nAmpuni salah dan tenangkan kalbu\n\n[Verse 2]\nDi sepertiga malam bersimpuh\nMengadu lembut penuh harap dan syukur\nSemoga berkah mengalir teduh\nMenuntun hidup hingga akhir umur",
        styles: 'serene oud and nylon acoustic guitar, warm frame drum percussion, heartfelt Indonesian spiritual ballad, gentle male vocal, 78 bpm, peaceful mix',
        isInstrumental: false,
    },
    {
        badge: '☕ Lo-Fi Santai (Instrumental)',
        mode: 'prompt',
        title: 'Rainy Cafe Window — Lo-Fi',
        prompt: 'Cozy instrumental lo-fi chillhop beat for deep focus, reading, or background vlog.',
        lyrics: '',
        styles: 'lofi hip hop beat, dusty vinyl crackle, warm rhodes electric piano, mellow upright bass, soft chillhop drums, 78 bpm',
        isInstrumental: true,
    },
    {
        badge: '🎬 Cinematic Trailer Epic',
        mode: 'prompt',
        title: 'Rise of the Dawn — Cinematic',
        prompt: 'Inspirational cinematic orchestral background music with emotional buildup for storytelling videos and documentaries.',
        lyrics: '',
        styles: 'epic orchestral strings, deep warm cello, uplifting cinematic piano, soft brass swells, dramatic emotional buildup, 96 bpm',
        isInstrumental: true,
    },
];

const albumVariationIdx = ref(0);
const albumAtmosphereTwists = [
    {
        suffix: 'Kyoto Rainy Bookshop',
        ideaAdd: 'Atmosphere shift: quiet Kyoto wooden antique bookshop at night, smell of old paper & warm green tea, gentle rain on lantern-lit alleyways.',
        charOverride: 'Young traveler reading and sketching by a lantern-lit Kyoto wooden bookshop window overlooking misty rain droplets at midnight',
    },
    {
        suffix: 'Tokyo Midnight Rooftop',
        ideaAdd: 'Atmosphere shift: tranquil Tokyo apartment balcony above distant neon bokeh glow, cool breeze, warm table lamp, and late-night vinyl rhythm.',
        charOverride: 'Young nocturnal producer in olive hoodie wearing headphones beside a rooftop balcony desk with Tokyo skyline bokeh glowing softly in distance',
    },
    {
        suffix: 'Alpine Cabin Fireplace',
        ideaAdd: 'Atmosphere shift: secluded pine forest wooden cabin with warm crackling hearth, snow-dusted pines outside, hot cocoa, and serene acoustic calm.',
        charOverride: 'Relaxed musician sitting near a warm stone fireplace inside a cozy wooden pine cabin looking out at misty dusk evergreens',
    },
    {
        suffix: 'Moonlit Conservatory',
        ideaAdd: 'Atmosphere shift: botanical glass conservatory bathed in soft moonlight, gentle indoor mist on lush ferns, crystal piano notes, and peaceful solitude.',
        charOverride: 'Serene artist sketching beside indoor hanging lanterns and botanical ferns inside a glowing glass greenhouse under gentle night rain',
    },
];

function nextUniqueAlbumTitle(baseTitle: string): string {
    const existingLower = new Set(albums.value.map((a) => a.title.trim().toLowerCase()));
    if (!existingLower.has(baseTitle.trim().toLowerCase())) {
        return baseTitle;
    }
    const stripped = baseTitle.replace(/\s*(?:—|-)?\s*Vol\.?\s*\d+$/i, '').trim() || baseTitle;
    let vol = 2;
    while (existingLower.has(`${stripped} — Vol. ${vol}`.toLowerCase()) && vol < 99) {
        vol++;
    }
    return `${stripped} — Vol. ${vol}`;
}

function applyAlbumTemplate(tpl: AlbumTemplate, forceFreshTwist = false): void {
    const alreadyExists = albums.value.some((a) => a.title.trim().toLowerCase() === tpl.title.trim().toLowerCase());
    if (alreadyExists || forceFreshTwist) {
        const twist = albumAtmosphereTwists[albumVariationIdx.value % albumAtmosphereTwists.length];
        albumVariationIdx.value++;
        const baseStripped = tpl.title.replace(/\s*(?:—|-)?\s*Vol\.?\s*\d+$/i, '').trim();
        albumTitle.value = nextUniqueAlbumTitle(`${baseStripped} (${twist.suffix})`);
        albumIdea.value = `${tpl.idea}\n\n${twist.ideaAdd}`;
        albumCharacterLock.value = twist.charOverride;
    } else {
        albumTitle.value = tpl.title;
        albumIdea.value = tpl.idea;
        albumCharacterLock.value = tpl.characterLock;
    }
    albumGenre.value = tpl.genre;
    albumLanguage.value = tpl.language;
    albumTrackCount.value = tpl.trackCount;
    albumShotsPerTrack.value = typeof tpl.shotsPerTrack === 'number' ? tpl.shotsPerTrack : 4;
    albumAspect.value = tpl.aspect;
    noticeMsg.value = alreadyExists || forceFreshTwist
        ? `Variasi baru "${albumTitle.value}" disiapkan! AI juga otomatis menghindari semua judul lagu dari album Anda sebelumnya.`
        : `Template "${tpl.title}" diisi otomatis! Anda bisa langsung klik Buat Album atau ubah bagian mana pun sesuai selera.`;
}

function randomizeCurrentAlbumIdea(): void {
    const twist = albumAtmosphereTwists[albumVariationIdx.value % albumAtmosphereTwists.length];
    albumVariationIdx.value++;
    const currentBase = (albumTitle.value.trim() || 'Midnight Chill Sessions')
        .replace(/\s*\([^)]+\)\s*(?:—\s*Vol\.\s*\d+)?$/i, '')
        .replace(/\s*(?:—|-)?\s*Vol\.?\s*\d+$/i, '')
        .trim();
    albumTitle.value = nextUniqueAlbumTitle(`${currentBase} (${twist.suffix})`);
    albumIdea.value = albumIdea.value.trim()
        ? `${albumIdea.value.replace(/\n\nAtmosphere shift:[\s\S]*$/m, '').trim()}\n\n${twist.ideaAdd}`
        : twist.ideaAdd;
    albumCharacterLock.value = twist.charOverride;
    noticeMsg.value = `Variasi baru "${albumTitle.value}" siap dibuatkan 20 track unik!`;
}

function applySongTemplate(tpl: SongTemplate): void {
    mode.value = tpl.mode;
    title.value = tpl.title;
    promptText.value = tpl.prompt;
    lyricsText.value = tpl.lyrics;
    stylesText.value = tpl.styles;
    isInstrumental.value = tpl.isInstrumental;
    noticeMsg.value = `Contoh "${tpl.title}" diterapkan! Silakan sesuaikan atau langsung klik Generate Lagu AI.`;
}

let pollTimer: number | null = null;

function applyPreset(p: PresetItem): void {
    stylesText.value = p.styles;
    if (mode.value === 'prompt' && !promptText.value.trim()) {
        promptText.value = `${p.name}: ${p.description || p.styles}`;
    }
    if (!title.value.trim()) {
        title.value = p.name;
    }
    isInstrumental.value = p.is_instrumental_default;
}

async function handleSuggestFromProject(): Promise<void> {
    if (!props.linked_project || busySuggest.value) return;
    busySuggest.value = true;
    errorMsg.value = null;
    try {
        const res = await api.suggestMusicFromProject(props.linked_project.uuid);
        mode.value = 'prompt';
        title.value = res.suggestion.title;
        promptText.value = res.suggestion.prompt;
        stylesText.value = res.suggestion.styles;
        isInstrumental.value = true;
        noticeMsg.value = 'Rekomendasi BGM instrumental disiapkan dari naskah proyek Anda!';
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        busySuggest.value = false;
    }
}

async function handleGenerateLyrics(): Promise<void> {
    const idea = promptText.value.trim() || title.value.trim();
    if (!idea) {
        errorMsg.value = 'Isi Judul atau Ide Lagu singkat terlebih dahulu untuk dibuatkan lirik AI.';
        return;
    }
    busyLyrics.value = true;
    errorMsg.value = null;
    try {
        const res = await api.generateMusicLyrics(idea, title.value.trim() || undefined);
        lyricsText.value = res.lyrics;
        if (!title.value.trim() && res.title) {
            title.value = res.title;
        }
        mode.value = 'lyrics';
        isInstrumental.value = false;
        noticeMsg.value = 'Lirik berhasil disusun! Silakan edit lalu klik Generate Lagu AI.';
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        busyLyrics.value = false;
    }
}

async function handleSubmitSong(): Promise<void> {
    if (busyGenerate.value) return;
    busyGenerate.value = true;
    errorMsg.value = null;
    noticeMsg.value = null;
    try {
        const res = await api.createMusicGeneration({
            mode: mode.value,
            title: title.value.trim() || undefined,
            prompt: promptText.value.trim() || undefined,
            lyrics: lyricsText.value.trim() || undefined,
            styles: stylesText.value.trim() || undefined,
            is_instrumental: isInstrumental.value,
            project_uuid: props.linked_project?.uuid,
            source: props.linked_project ? 'from_script' : 'manual',
        });
        generations.value = [res.generation as unknown as MusicGenerationItem, ...generations.value];
        if (authStore.user) {
            authStore.user.credit_balance = res.credit_balance;
        }
        noticeMsg.value = res.message;
        ensurePolling();
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        busyGenerate.value = false;
    }
}

async function handleAttachBgm(fileUuid: string): Promise<void> {
    if (!props.linked_project) return;
    errorMsg.value = null;
    noticeMsg.value = null;
    try {
        const res = await api.attachMusicFileToProjectBgm(props.linked_project.uuid, fileUuid);
        noticeMsg.value = res.warning ? `${res.message} (${res.warning})` : res.message;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    }
}

async function handleDeleteGeneration(uuid: string): Promise<void> {
    errorMsg.value = null;
    try {
        const res = await api.deleteMusicGeneration(uuid);
        generations.value = generations.value.filter((g) => g.uuid !== uuid);
        if (typeof res.credit_balance === 'number' && authStore.user) {
            authStore.user.credit_balance = res.credit_balance;
        }
        noticeMsg.value = res.message;
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    }
}

async function handleCreateAlbum(): Promise<void> {
    if (busyCreateAlbum.value || !albumTitle.value.trim() || !albumIdea.value.trim()) {
        errorMsg.value = 'Judul Album & Ide/Tema Besar Album wajib diisi.';
        return;
    }
    busyCreateAlbum.value = true;
    errorMsg.value = null;
    noticeMsg.value = null;
    try {
        const charDna = albumCharacterLock.value.trim()
            ? {
                  name: 'Tokoh Utama Album',
                  face_hair: albumCharacterLock.value.trim(),
              }
            : null;

        const res = await api.createMusicAlbum({
            title: albumTitle.value.trim(),
            theme_idea: albumIdea.value.trim(),
            genre: albumGenre.value.trim() || 'Pop Balada',
            language_code: albumLanguage.value,
            aspect_ratio: albumAspect.value,
            track_count: Math.max(2, Math.min(30, Number(albumTrackCount.value) || 5)),
            shots_per_track: albumShotsPerTrack.value,
            visual_style_id: albumShotsPerTrack.value === 0 ? null : (albumVisualStyle.value || null),
            character_dna: albumShotsPerTrack.value === 0 ? null : charDna,
            auto_plan: true,
        });
        const created = res.album as { uuid: string };
        router.visit(`/albums/${created.uuid}`);
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    } finally {
        busyCreateAlbum.value = false;
    }
}

async function handleDeleteAlbum(uuid: string): Promise<void> {
    if (!window.confirm('Hapus album ini beserta daftar track-nya?')) return;
    try {
        await api.deleteMusicAlbum(uuid);
        albums.value = albums.value.filter((a) => a.uuid !== uuid);
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
    }
}

async function handleRetryGenerationDownload(uuid: string): Promise<void> {
    errorMsg.value = null;
    noticeMsg.value = null;
    try {
        const res = await api.retryMusicDownload(uuid);
        noticeMsg.value = res.message;
        await refreshGenerations();
    } catch (err) {
        errorMsg.value = extractApiError(err).message;
        await refreshGenerations();
    }
}

async function refreshGenerations(): Promise<void> {
    try {
        const res = await api.listMusicGenerations();
        generations.value = res.generations as unknown as MusicGenerationItem[];
        if (authStore.user && typeof res.credit_balance === 'number') {
            authStore.user.credit_balance = res.credit_balance;
        }
    } catch {
        // ignore transient poll error
    }
}

function ensurePolling(): void {
    if (pollTimer !== null) return;
    pollTimer = window.setInterval(async () => {
        if (!hasActiveGenerations.value) {
            if (pollTimer !== null) {
                clearInterval(pollTimer);
                pollTimer = null;
            }
            return;
        }
        await refreshGenerations();
    }, 5000);
}

function formatDuration(seconds: number | null): string {
    if (!seconds || seconds <= 0) return '';
    const m = Math.floor(seconds / 60);
    const s = seconds % 60;
    return `${m}:${String(s).padStart(2, '0')}`;
}

function statusBadgeClass(status: string): string {
    switch (status) {
        case 'completed':
            return 'bg-emerald-500/20 text-emerald-300';
        case 'failed':
        case 'blocked':
        case 'cancelled':
            return 'bg-rose-500/20 text-rose-300';
        default:
            return 'bg-amber-400/20 text-amber-300';
    }
}

onMounted(() => {
    if (hasActiveGenerations.value) {
        ensurePolling();
    }
    if (props.linked_project) {
        handleSuggestFromProject();
    }
});

onBeforeUnmount(() => {
    if (pollTimer !== null) {
        clearInterval(pollTimer);
    }
});
</script>

<template>
    <Head title="Musik AI & Studio Album" />
    <AppLayout>
        <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="text-xl font-bold text-amber-400">🎵 Generator Musik AI (MuGen) &amp; Studio Album MP4</h1>
                <p class="mt-1 text-xs text-slate-400">
                    Buat lagu utuh 2 variasi MP3 (vokal/instrumental) atau susun 1 Ide Album menjadi Tracklist + Lirik + Video Klip Flow → 1 Album Utuh MP4.
                </p>
            </div>
            <div class="flex items-center gap-2 text-xs">
                <span class="rounded-full border border-amber-400/30 bg-amber-400/10 px-3 py-1 font-semibold text-amber-300">
                    Biaya Lagu: {{ music_config.free_trial ? 'Gratis Uji Coba Pertama / ' : '' }}{{ music_config.credit_cost }} Kredit / Generate
                </span>
            </div>
        </div>

        <div
            v-if="!music_config.enabled || music_config.paused || !music_config.has_api_key"
            class="mb-4 rounded-xl border border-amber-500/40 bg-amber-500/10 p-3 text-xs text-amber-200"
        >
            <strong v-if="!music_config.has_api_key">API Key MuGen belum dipasang oleh admin.</strong>
            <strong v-else-if="!music_config.enabled">Fitur Musik AI sedang dinonaktifkan sementara oleh admin.</strong>
            <strong v-else>Antrean MuGen sedang dijeda sementara: {{ music_config.pause_reason || 'Pemeliharaan' }}</strong>
            — Anda tetap bisa menyusun Album &amp; Video Klip, atau menunggu admin melanjutkan antrean.
        </div>

        <!-- Banner Penyimpanan Lokal + Auto-Backup Google Drive -->
        <div
            class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border p-3 text-xs"
            :class="driveInfo.connected ? 'border-emerald-500/35 bg-emerald-950/20' : 'border-sky-500/35 bg-sky-950/20'"
        >
            <div class="space-y-0.5">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-bold" :class="driveInfo.connected ? 'text-emerald-300' : 'text-sky-300'">
                        ☁️ Arsip Otomatis MP3 &amp; Album ke Google Drive
                    </span>
                    <span
                        class="rounded-full px-2 py-0.5 text-[10px] font-bold"
                        :class="driveInfo.connected ? 'bg-emerald-500/20 text-emerald-300' : 'bg-amber-400/20 text-amber-300'"
                    >
                        {{ driveInfo.connected ? `Terhubung (${driveInfo.google_email})` : 'Belum Terhubung' }}
                    </span>
                </div>
                <p class="text-[11px] text-slate-300">
                    Server MuGen menghapus file setelah <strong>48 jam</strong>, namun Studio Produksi <strong>otomatis mengunduh &amp; mengamankan MP3 di lokal</strong>.
                    <template v-if="driveInfo.connected">
                        {{ driveInfo.auto_backup ? 'Auto-backup ke Drive aktif' : 'Backup manual aktif' }} • <strong>retensi lokal VPS {{ driveInfo.retention_days }} hari</strong> setelah masuk Drive (<strong>{{ driveInfo.backed_up_count }}</strong> aman di Drive agar disk server tetap ringan).
                    </template>
                    <template v-else>
                        <strong>⚠️ Peringatan Disk VPS (Retensi 7 Hari):</strong> Hubungkan Google Drive agar semua MP3, gambar &amp; Album MP4 otomatis dibackup ke Drive pribadi Anda sehingga file aman &amp; disk VPS tidak penuh.
                    </template>
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <button
                    v-if="driveInfo.connected"
                    type="button"
                    :disabled="busyDriveBackup"
                    class="rounded-lg bg-emerald-500 px-3 py-1.5 font-bold text-slate-950 hover:bg-emerald-400 disabled:opacity-50"
                    @click="handleBackupDriveNow"
                >
                    {{ busyDriveBackup ? 'Mengunggah ke Drive...' : '☁️ Backup ke Drive Sekarang' }}
                </button>
                <a
                    v-else-if="driveInfo.oauth_configured"
                    href="/auth/google-drive/redirect"
                    class="rounded-lg bg-sky-400 px-3 py-1.5 font-bold text-slate-950 hover:bg-sky-300"
                >
                    🔗 Hubungkan Google Drive
                </a>
                <Link
                    href="/projects"
                    class="rounded-lg border border-slate-700 bg-slate-900 px-3 py-1.5 font-semibold text-slate-200 hover:bg-slate-800"
                >
                    ⚙️ Pengaturan Drive
                </Link>
            </div>
        </div>

        <div
            v-if="linked_project"
            class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-emerald-500/35 bg-emerald-500/10 p-3 text-xs"
        >
            <div>
                <span class="font-bold text-emerald-300">🎬 Mode BGM Proyek: {{ linked_project.title }}</span>
                <p class="text-slate-300">Generate musik instrumental lalu klik <strong>Pasang ke BGM Proyek</strong> untuk langsung dipakai di Video Merger.</p>
            </div>
            <div class="flex gap-2">
                <button
                    type="button"
                    :disabled="busySuggest"
                    class="rounded-lg bg-emerald-500 px-3 py-1.5 font-bold text-slate-950 hover:bg-emerald-400 disabled:opacity-50"
                    @click="handleSuggestFromProject"
                >
                    {{ busySuggest ? 'Menganalisis Naskah...' : '✨ Saran BGM dari Naskah' }}
                </button>
                <Link
                    :href="`/projects/${linked_project.uuid}/merger`"
                    class="rounded-lg border border-slate-700 bg-slate-900 px-3 py-1.5 font-semibold text-slate-200 hover:bg-slate-800"
                >
                    ← Kembali ke Merger
                </Link>
            </div>
        </div>

        <div v-if="noticeMsg" class="mb-4 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-xs text-emerald-300">
            {{ noticeMsg }}
        </div>
        <div v-if="errorMsg" class="mb-4 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-xs text-rose-300">
            {{ errorMsg }}
        </div>

        <div class="mb-6 flex flex-wrap gap-2 border-b border-slate-800 pb-3 text-xs">
            <button
                type="button"
                class="rounded-xl px-4 py-2 font-bold transition"
                :class="activeTab === 'album' ? 'bg-amber-400 text-slate-950' : 'border border-slate-800 bg-slate-900 text-slate-300 hover:bg-slate-800'"
                @click="activeTab = 'album'"
            >
                💿 1 Ide → Album Musik &amp; Video Clip MP4 ({{ albums.length }})
            </button>
            <button
                type="button"
                class="rounded-xl px-4 py-2 font-bold transition"
                :class="activeTab === 'song' ? 'bg-amber-400 text-slate-950' : 'border border-slate-800 bg-slate-900 text-slate-300 hover:bg-slate-800'"
                @click="activeTab = 'song'"
            >
                🎵 Studio Lagu Satuan MuGen ({{ generations.length }})
            </button>
            <button
                type="button"
                class="rounded-xl px-4 py-2 font-bold transition"
                :class="activeTab === 'loop' ? 'bg-emerald-400 text-slate-950' : 'border border-emerald-500/40 bg-emerald-950/30 text-emerald-300 hover:bg-emerald-900/40'"
                @click="activeTab = 'loop'"
            >
                🔁 Looping Relaksasi (1–10 Jam)
            </button>
        </div>

        <!-- TAB LOOPING 1-10 JAM -->
        <MusicLoopPanel
            v-if="activeTab === 'loop'"
            :drive-connected="Boolean(drive_status?.connected)"
            :google-email="drive_status?.google_email ?? null"
        />

        <!-- TAB ALBUM -->
        <div v-else-if="activeTab === 'album'" class="grid gap-6 lg:grid-cols-12">
            <section class="space-y-4 rounded-2xl border border-slate-800 bg-slate-900/70 p-5 text-xs lg:col-span-5">
                <h2 class="text-sm font-bold text-amber-300">💿 Buat Album Musik + Video Clip Baru</h2>
                <p class="text-slate-400">
                    Cukup 1 ide besar: Gemini AI menyusun Tracklist (Lirik + Prompt MuGen) &amp; 4 Shot Video Clip per lagu dengan karakter konsisten (Cloudflare Gratis atau Google Flow Extension), lalu digabung menjadi <strong>1 Album Utuh MP4 + Chapter YouTube</strong>.
                </p>

                <div class="rounded-xl border border-sky-500/30 bg-sky-950/20 p-3">
                    <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                        <span class="text-[11px] font-bold text-sky-300">📋 Template Contoh Siap Pakai (Klik 1x Isi Semua Kolom):</span>
                        <button
                            type="button"
                            class="rounded-lg border border-amber-400/40 bg-amber-400/10 px-2.5 py-1 text-[11px] font-semibold text-amber-300 hover:bg-amber-400/20"
                            @click="randomizeCurrentAlbumIdea"
                        >
                            🎲 Acak Suasana &amp; Vol. Baru
                        </button>
                    </div>
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            v-for="tpl in albumTemplates"
                            :key="tpl.title"
                            type="button"
                            class="rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1 text-[11px] font-medium text-slate-200 transition hover:border-amber-400 hover:text-amber-300"
                            @click="applyAlbumTemplate(tpl)"
                        >
                            {{ tpl.badge }}
                        </button>
                    </div>
                </div>

                <label class="block">
                    <span class="mb-1 block font-semibold text-slate-300">Judul Album (maks 200 karakter)</span>
                    <input
                        v-model="albumTitle"
                        type="text"
                        maxlength="200"
                        placeholder="Contoh: Senja di Ujung Kota / Cahaya Hati Ramadhan"
                        class="w-full rounded-xl border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100 focus:border-amber-400 focus:outline-none"
                    />
                </label>

                <label class="block">
                    <span class="mb-1 block font-semibold text-slate-300">Ide / Konsep Cerita Album (maks 5000 karakter)</span>
                    <textarea
                        v-model="albumIdea"
                        rows="3"
                        maxlength="5000"
                        placeholder="Ceritakan perjalanan rasa, suasana, dan kisah berkesinambungan dari Track 1 sampai akhir..."
                        class="w-full rounded-xl border border-slate-700 bg-slate-950 p-3 text-slate-100 focus:border-amber-400 focus:outline-none"
                    />
                </label>

                <div class="grid grid-cols-2 gap-3">
                    <label class="block">
                        <span class="mb-1 block font-semibold text-slate-300">Genre / Nuansa Musik (maks 255)</span>
                        <input
                            v-model="albumGenre"
                            type="text"
                            maxlength="255"
                            placeholder="Pop Balada / Lo-Fi / Religi"
                            class="w-full rounded-xl border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100"
                        />
                    </label>
                    <label class="block">
                        <span class="mb-1 block font-semibold text-slate-300">Bahasa Lirik</span>
                        <select v-model="albumLanguage" class="w-full rounded-xl border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100">
                            <option v-for="l in languages" :key="l.code" :value="l.code">{{ l.name }}</option>
                        </select>
                    </label>
                </div>

                <div>
                    <span class="mb-1.5 block font-semibold text-slate-300">Jumlah Lagu (Track)</span>
                    <div class="flex flex-wrap items-center gap-1.5">
                        <button
                            v-for="cnt in [3, 5, 8, 10, 12]"
                            :key="cnt"
                            type="button"
                            class="rounded-lg border px-3 py-1.5 font-semibold"
                            :class="albumTrackCount === cnt ? 'border-amber-400 bg-amber-400/20 text-amber-300' : 'border-slate-700 text-slate-300'"
                            @click="albumTrackCount = cnt"
                        >
                            {{ cnt }} Lagu
                        </button>
                        <input
                            v-model.number="albumTrackCount"
                            type="number"
                            min="2"
                            max="30"
                            class="w-20 rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100"
                        />
                        <span class="text-[11px] text-slate-400">(maks 30)</span>
                    </div>
                </div>

                <div>
                    <span class="mb-1.5 block font-semibold text-slate-300">Mode Visual &amp; Jumlah Shot Video Klip per Lagu</span>
                    <div class="flex flex-wrap items-center gap-1.5">
                        <button
                            v-for="sc in [
                                { count: 0, label: '🎵 0 Shot (Audio Playlist / Studio Looping)' },
                                { count: 4, label: '4 Shot (Standar)' },
                                { count: 8, label: '8 Shot (Variatif 3–4 mnt)' },
                                { count: 12, label: '12 Shot (Dinamis)' },
                            ]"
                            :key="sc.count"
                            type="button"
                            class="rounded-lg border px-3 py-1.5 font-semibold"
                            :class="albumShotsPerTrack === sc.count ? 'border-amber-400 bg-amber-400/20 text-amber-300' : 'border-slate-700 text-slate-300'"
                            @click="albumShotsPerTrack = sc.count"
                        >
                            {{ sc.label }}
                        </button>
                    </div>
                    <p
                        v-if="albumShotsPerTrack === 0"
                        class="mt-2 rounded-lg border border-sky-500/30 bg-sky-500/10 p-2.5 text-[11px] text-sky-200"
                    >
                        <strong>Mode Playlist Audio Hemat (Khusus Studio Looping):</strong> AI hanya menyusun tracklist + prompt lagu massal (tanpa shot gambar video klip), sehingga setelah musik selesai di-generate bisa langsung dilempar ke <strong>Studio Looping 1–10 Jam</strong> pakai 1 foto statis + elemen hidup!
                    </p>
                </div>

                <template v-if="albumShotsPerTrack > 0">
                    <div class="grid grid-cols-2 gap-3">
                        <label class="block">
                            <span class="mb-1 block font-semibold text-slate-300">Rasio Video Klip</span>
                            <select v-model="albumAspect" class="w-full rounded-xl border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100">
                                <option value="16:9">16:9 YouTube Album</option>
                                <option value="9:16">9:16 Shorts / Reels</option>
                                <option value="1:1">1:1 Square Visual</option>
                            </select>
                        </label>
                        <label class="block">
                            <span class="mb-1 block font-semibold text-slate-300">Gaya Visual Video Klip</span>
                            <select v-model="albumVisualStyle" class="w-full rounded-xl border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100">
                                <option v-for="vs in visual_styles" :key="vs.slug" :value="vs.slug">
                                    {{ vs.icon }} {{ vs.name }}
                                </option>
                            </select>
                        </label>
                    </div>

                    <label class="block">
                        <span class="mb-1 block font-semibold text-slate-300">Kunci Karakter Visual Video Klip (opsional)</span>
                        <input
                            v-model="albumCharacterLock"
                            type="text"
                            placeholder="Mis. Wanita berhijab pastel di kafe kaca saat hujan, atau biarkan AI menentukan"
                            class="w-full rounded-xl border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100"
                        />
                    </label>
                </template>

                <button
                    type="button"
                    :disabled="busyCreateAlbum || !albumTitle.trim() || !albumIdea.trim()"
                    class="w-full rounded-xl bg-amber-400 px-4 py-3 text-xs font-extrabold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                    @click="handleCreateAlbum"
                >
                    {{
                        busyCreateAlbum
                            ? 'AI sedang menyusun tracklist lagu...'
                            : albumShotsPerTrack === 0
                              ? '🎵 Buat Playlist & Susun Tracklist Lagu Massal (Siap Looping)'
                              : '✨ Buat Album & Susun Tracklist + Video Clip AI'
                    }}
                </button>
            </section>

            <section class="space-y-3 lg:col-span-7">
                <h2 class="text-sm font-bold text-slate-200">📂 Daftar Album Saya</h2>
                <div v-if="albums.length === 0" class="rounded-2xl border border-dashed border-slate-800 p-8 text-center text-xs text-slate-400">
                    Belum ada album musik. Isi form di kiri untuk membuat 1 album lengkap dengan video klip!
                </div>
                <div
                    v-for="a in albums"
                    :key="a.uuid"
                    class="rounded-2xl border border-slate-800 bg-slate-900/70 p-4 text-xs"
                >
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <div class="flex flex-wrap items-center gap-1.5">
                                <Link :href="`/albums/${a.uuid}`" class="text-sm font-bold text-amber-300 hover:underline">
                                    {{ a.title }}
                                </Link>
                                <span class="rounded-full bg-slate-800 px-2 py-0.5 text-[10px] font-semibold uppercase text-slate-300">
                                    {{ a.status }}
                                </span>
                                <span
                                    class="rounded-full px-2 py-0.5 text-[10px] font-semibold"
                                    :class="(a.audio_ready_count ?? 0) > 0 ? 'bg-emerald-500/20 text-emerald-300' : 'bg-slate-800 text-slate-400'"
                                >
                                    🎵 Audio: {{ a.audio_ready_count ?? 0 }}/{{ a.tracks_count || a.track_count }}
                                </span>
                                <span
                                    class="rounded-full px-2 py-0.5 text-[10px] font-semibold"
                                    :class="(a.mv_ready_count ?? 0) > 0 ? 'bg-sky-500/20 text-sky-300' : 'bg-slate-800 text-slate-400'"
                                >
                                    🎬 MV: {{ a.mv_ready_count ?? 0 }}/{{ a.tracks_count || a.track_count }}
                                </span>
                                <span v-if="a.compiled_url" class="rounded-full bg-amber-400/20 px-2 py-0.5 text-[10px] font-semibold text-amber-300">
                                    📀 Album MP4 Siap
                                </span>
                            </div>
                            <p class="mt-1 text-slate-400">
                                {{ a.genre }} • {{ a.tracks_count || a.track_count }} Lagu • {{ a.aspect_ratio }}
                                <span v-if="a.created_label"> • Dibuat {{ a.created_label }}</span>
                            </p>
                            <p class="mt-1 line-clamp-2 text-slate-300">{{ a.theme_idea }}</p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <Link
                                :href="`/albums/${a.uuid}`"
                                class="rounded-xl bg-amber-400 px-3 py-1.5 font-bold text-slate-950 hover:bg-amber-300"
                            >
                                Buka Studio Album →
                            </Link>
                            <button
                                v-if="a.compiled_url"
                                type="button"
                                class="rounded-xl bg-emerald-500 px-3 py-1.5 font-bold text-slate-950 hover:bg-emerald-400"
                                @click="downloadFileFromUrl(a.compiled_url, safeFilename(a.title, 'mp4'))"
                            >
                                ⬇️ Album MP4
                            </button>
                            <button
                                type="button"
                                class="rounded-xl border border-rose-500/40 px-2.5 py-1.5 text-rose-300 hover:bg-rose-500/10"
                                @click="handleDeleteAlbum(a.uuid)"
                            >
                                Hapus
                            </button>
                        </div>
                    </div>
                </div>
            </section>
        </div>

        <!-- TAB LAGU SATUAN -->
        <div v-else-if="activeTab === 'song'" class="grid gap-6 lg:grid-cols-12">
            <section class="space-y-4 rounded-2xl border border-slate-800 bg-slate-900/70 p-5 text-xs lg:col-span-5">
                <div class="flex gap-2">
                    <button
                        type="button"
                        class="flex-1 rounded-xl border py-2 font-bold"
                        :class="mode === 'prompt' ? 'border-amber-400 bg-amber-400/15 text-amber-300' : 'border-slate-700 text-slate-300'"
                        @click="mode = 'prompt'"
                    >
                        ✨ Mode Prompt (Cepat)
                    </button>
                    <button
                        type="button"
                        class="flex-1 rounded-xl border py-2 font-bold"
                        :class="mode === 'lyrics' ? 'border-amber-400 bg-amber-400/15 text-amber-300' : 'border-slate-700 text-slate-300'"
                        @click="mode = 'lyrics'"
                    >
                        🎤 Mode Lirik Kustom
                    </button>
                </div>

                <div class="rounded-xl border border-sky-500/30 bg-sky-950/20 p-3">
                    <span class="mb-1.5 block text-[11px] font-bold text-sky-300">📋 Contoh Siap Tiru (Klik 1x Isi Judul, Lirik/Prompt &amp; Gaya):</span>
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            v-for="tpl in songTemplates"
                            :key="tpl.title"
                            type="button"
                            class="rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1 text-[11px] font-medium text-slate-200 hover:border-amber-400 hover:text-amber-300"
                            @click="applySongTemplate(tpl)"
                        >
                            {{ tpl.badge }}
                        </button>
                    </div>
                </div>

                <div>
                    <span class="mb-1.5 block font-semibold text-slate-300">Preset Gaya Cepat</span>
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            v-for="p in presets"
                            :key="p.id"
                            type="button"
                            class="rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1 text-[11px] text-slate-200 hover:border-amber-400"
                            @click="applyPreset(p)"
                        >
                            {{ p.name }}
                        </button>
                    </div>
                </div>

                <label class="block">
                    <span class="mb-1 block font-semibold text-slate-300">Judul Lagu (maks 100 karakter)</span>
                    <input
                        v-model="title"
                        type="text"
                        maxlength="100"
                        placeholder="Judul lagu Anda..."
                        class="w-full rounded-xl border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100"
                    />
                </label>

                <label v-if="mode === 'prompt'" class="block">
                    <span class="mb-1 block font-semibold text-slate-300">Ide / Deskripsi Lagu (maks 2000 karakter)</span>
                    <textarea
                        v-model="promptText"
                        rows="4"
                        maxlength="2000"
                        placeholder="Ceritakan suasana, instrumen, tempo, emosi lagu tanpa menyebut nama artis berhak cipta..."
                        class="w-full rounded-xl border border-slate-700 bg-slate-950 p-3 text-slate-100"
                    />
                </label>

                <template v-else>
                    <div>
                        <div class="mb-1 flex items-center justify-between">
                            <span class="font-semibold text-slate-300">Lirik Lagu (maks 5000 karakter)</span>
                            <button
                                type="button"
                                :disabled="busyLyrics"
                                class="rounded-lg border border-sky-500/40 bg-sky-500/10 px-2.5 py-1 text-[11px] font-semibold text-sky-300 hover:bg-sky-500/20 disabled:opacity-50"
                                @click="handleGenerateLyrics"
                            >
                                {{ busyLyrics ? 'Menulis...' : '🪄 Buat Lirik AI dari Ide' }}
                            </button>
                        </div>
                        <textarea
                            v-model="lyricsText"
                            rows="6"
                            maxlength="5000"
                            :disabled="isInstrumental"
                            placeholder="[Verse 1]&#10;Di balik hujan senja...&#10;[Chorus]&#10;..."
                            class="w-full rounded-xl border border-slate-700 bg-slate-950 p-3 text-slate-100 disabled:opacity-50"
                        />
                    </div>
                </template>

                <label class="block">
                    <span class="mb-1 block font-semibold text-slate-300">Tag Gaya / Instrumen (Bahasa Inggris disarankan, maks 1900)</span>
                    <input
                        v-model="stylesText"
                        type="text"
                        maxlength="1900"
                        placeholder="warm acoustic piano, gentle strings, heartfelt pop, 80 bpm"
                        class="w-full rounded-xl border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100"
                    />
                </label>

                <label class="flex items-center gap-2 rounded-xl border border-slate-800 bg-slate-950/60 px-3 py-2">
                    <input v-model="isInstrumental" type="checkbox" class="rounded border-slate-600 text-amber-400" />
                    <span>Instrumental Saja (tanpa vokal — paling aman untuk BGM Video VO)</span>
                </label>

                <div class="flex gap-2">
                    <button
                        v-if="mode === 'prompt'"
                        type="button"
                        :disabled="busyLyrics"
                        class="rounded-xl border border-sky-500/40 bg-sky-500/10 px-3 py-2.5 font-semibold text-sky-300 hover:bg-sky-500/20 disabled:opacity-50"
                        @click="handleGenerateLyrics"
                    >
                        {{ busyLyrics ? 'Menyusun...' : '🪄 Susun Lirik AI' }}
                    </button>
                    <button
                        type="button"
                        :disabled="busyGenerate"
                        class="flex-1 rounded-xl bg-amber-400 px-4 py-2.5 font-extrabold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                        @click="handleSubmitSong"
                    >
                        {{ busyGenerate ? 'Mengirim ke Antrean...' : '🎵 Generate Lagu AI (2 Variasi MP3)' }}
                    </button>
                </div>
            </section>

            <section class="space-y-3 lg:col-span-7">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-sm font-bold text-slate-200">🎧 Pustaka Lagu AI Saya</h2>
                    <div class="flex flex-wrap items-center gap-1.5">
                        <a
                            v-if="generations.some((g) => g.status === 'completed')"
                            href="/api/music/download-all-zip?scope=today"
                            class="rounded-lg bg-amber-400 px-2.5 py-1 text-xs font-bold text-slate-950 hover:bg-amber-300"
                        >
                            ⬇️ Unduh Hari Ini (.ZIP)
                        </a>
                        <a
                            v-if="generations.some((g) => g.status === 'completed')"
                            href="/api/music/download-all-zip?scope=all"
                            class="rounded-lg border border-amber-400/40 bg-amber-400/10 px-2.5 py-1 text-xs font-semibold text-amber-300 hover:bg-amber-400/20"
                        >
                            📦 Unduh Semua (.ZIP)
                        </a>
                        <button
                            type="button"
                            class="rounded-lg border border-slate-700 px-2.5 py-1 text-xs text-slate-300 hover:bg-slate-800"
                            @click="refreshGenerations"
                        >
                            🔄 Segarkan
                        </button>
                    </div>
                </div>

                <div v-if="generations.length === 0" class="rounded-2xl border border-dashed border-slate-800 p-8 text-center text-xs text-slate-400">
                    Belum ada lagu. Mulai buat lagu pertama Anda di panel kiri!
                </div>

                <div
                    v-for="g in generations"
                    :key="g.uuid"
                    class="rounded-2xl border border-slate-800 bg-slate-900/70 p-4 text-xs"
                >
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <div class="flex items-center gap-2">
                                <h3 class="text-sm font-bold text-slate-100">{{ g.title || 'Tanpa Judul' }}</h3>
                                <span class="rounded-full px-2 py-0.5 text-[10px] font-bold uppercase" :class="statusBadgeClass(g.status)">
                                    {{ g.status }} ({{ g.progress }}%)
                                </span>
                                <span v-if="g.is_instrumental" class="rounded bg-slate-800 px-2 py-0.5 text-[10px] text-sky-300">
                                    Instrumental
                                </span>
                            </div>
                            <p v-if="g.styles" class="mt-1 text-[11px] text-slate-400">{{ g.styles }}</p>
                            <p v-if="g.error_message" class="mt-1 break-words text-rose-300">{{ g.error_message }}</p>
                            <p v-if="g.refunded_at" class="mt-1 text-emerald-300">✓ Kredit ({{ g.credit_cost }}) sudah dikembalikan otomatis.</p>
                        </div>
                        <div class="flex flex-wrap items-center gap-1.5">
                            <button
                                v-if="g.status === 'downloading' || g.error_message"
                                type="button"
                                class="rounded-lg border border-sky-500/40 bg-sky-500/10 px-2.5 py-1 text-[11px] font-semibold text-sky-300 hover:bg-sky-500/20"
                                @click="handleRetryGenerationDownload(g.uuid)"
                            >
                                ↻ Unduh Ulang
                            </button>
                            <button
                                v-if="!['submitting', 'pending', 'processing'].includes(g.status)"
                                type="button"
                                class="rounded-lg border border-rose-500/40 px-2.5 py-1 text-[11px] text-rose-300 hover:bg-rose-500/10"
                                @click="handleDeleteGeneration(g.uuid)"
                            >
                                {{ g.status === 'queued' ? 'Batalkan & Refund' : 'Hapus' }}
                            </button>
                        </div>
                    </div>

                    <div v-if="g.files.length > 0" class="mt-3 grid gap-2 sm:grid-cols-2">
                        <div
                            v-for="f in g.files"
                            :key="f.uuid"
                            class="space-y-2 rounded-xl border border-slate-800 bg-slate-950/80 p-3"
                        >
                            <div class="flex items-center justify-between">
                                <span class="font-bold text-amber-300">Variasi #{{ f.variant }}</span>
                                <div class="flex items-center gap-1.5">
                                    <a
                                        v-if="f.drive_backed_up && f.drive_web_url"
                                        :href="f.drive_web_url"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="rounded bg-emerald-500/20 px-1.5 py-0.5 text-[10px] font-semibold text-emerald-300 hover:underline"
                                    >
                                        ☁️ Drive ✓
                                    </a>
                                    <span v-if="f.duration_seconds" class="text-[11px] text-slate-400">{{ formatDuration(f.duration_seconds) }}</span>
                                </div>
                            </div>
                            <audio v-if="f.url" :src="f.url" controls class="h-8 w-full" />
                            <div class="flex flex-wrap gap-1.5">
                                <button
                                    v-if="f.url"
                                    type="button"
                                    class="rounded-lg bg-slate-800 px-2.5 py-1 text-[11px] font-semibold text-slate-100 hover:bg-slate-700"
                                    @click="downloadFileFromUrl(f.url, safeFilename((g.title || 'lagu') + '_v' + f.variant, 'mp3'))"
                                >
                                    ⬇️ Unduh MP3
                                </button>
                                <button
                                    v-if="linked_project && f.url"
                                    type="button"
                                    class="rounded-lg bg-emerald-500 px-2.5 py-1 text-[11px] font-bold text-slate-950 hover:bg-emerald-400"
                                    @click="handleAttachBgm(f.uuid)"
                                >
                                    🎬 Pasang ke BGM Proyek
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
