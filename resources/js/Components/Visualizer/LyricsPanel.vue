<script setup lang="ts">
import { computed, ref } from 'vue';
import { api, extractApiError } from '@/lib/api';
import {
    analyzeAudioEnvelopeSync,
    audioBufferToCompactWavBase64,
    buildLyricTag,
    detectVocalOnsets,
    exportLrcText,
    exportSrtText,
    formatClockTime,
    formatLrcTime,
    importSubtitleFileText,
    parseGeminiTimestamp,
    parseRawLyrics,
    parseTimeInput,
    shiftLyricsTimestamps,
    snapTimestampsToOnsets,
    stripLyricsTimestamps,
    writeLrcLines,
} from '@/render/visualizer/lyrics';
import type { DragTarget, LyricLine, VisualizerSettings } from '@/render/visualizer/types';

const props = defineProps<{
    projectUuid: string;
    settings: VisualizerSettings;
    parsedLyrics: LyricLine[];
    currentTimeSec: number;
    durationSec: number;
    dragTarget: DragTarget;
    tapActive: boolean;
    tapIndex: number;
    tapTotal: number;
    getAudioBuffer: () => Promise<AudioBuffer>;
}>();

const emit = defineEmits<{
    (e: 'update:dragTarget', val: DragTarget): void;
    (e: 'seek', timeSec: number): void;
    (e: 'toggleTap'): void;
    (e: 'status', msg: string): void;
    (e: 'lyricsChanged'): void;
}>();

const textareaRef = ref<HTMLTextAreaElement | null>(null);
const cascadeShift = ref(false);
const geminiMode = ref<'align' | 'tr'>('align');
const geminiLang = ref('');
const snapToOnsets = ref(true);
const syncingGemini = ref(false);

// Quran auto-importer state
const showQuranBox = ref(false);
const loadingSurahs = ref(false);
const fetchingAyahs = ref(false);
const quranSurahs = ref<Array<{ number: number; name_ar: string; name_en: string; ayahs_count: number }>>([]);
const selectedSurah = ref(2);
const ayahFrom = ref(1);
const ayahTo = ref(7);
const quranLang = ref<'id' | 'en'>('id');
const fillSurahTitle = ref(true);

async function toggleQuranBox(): Promise<void> {
    showQuranBox.value = !showQuranBox.value;
    if (!showQuranBox.value || quranSurahs.value.length > 0 || loadingSurahs.value) return;
    loadingSurahs.value = true;
    try {
        const res = await api.listQuranSurahs();
        quranSurahs.value = res.surahs;
    } catch (err) {
        emit('status', extractApiError(err).message);
    } finally {
        loadingSurahs.value = false;
    }
}

async function handleImportQuranAyahs(): Promise<void> {
    if (fetchingAyahs.value) return;
    fetchingAyahs.value = true;
    try {
        const from = Math.max(1, Number(ayahFrom.value) || 1);
        const to = Math.max(from, Math.min(from + 39, Number(ayahTo.value) || from));
        ayahFrom.value = from;
        ayahTo.value = to;
        const res = await api.fetchQuranAyahs({
            surah: Number(selectedSurah.value) || 1,
            from,
            to,
            lang: quranLang.value,
        });
        props.settings.lyr = res.lines_text;
        props.settings.ft = 'naskh';
        props.settings.dr = 'auto';
        props.settings.tron = true;
        if (fillSurahTitle.value) {
            props.settings.tt1 = res.surah_arabic;
            props.settings.tt2 = res.surah_english;
            props.settings.tp = 'tr';
            props.settings.tm = 'all';
        }
        emit('lyricsChanged');
        emit('status', `${res.count} ayat ${res.surah_english} + terjemahan dimuat! Tandai **kata** di terjemahan untuk warna emas.`);
    } catch (err) {
        emit('status', extractApiError(err).message);
    } finally {
        fetchingAyahs.value = false;
    }
}

const rawItems = computed(() => parseRawLyrics(props.settings.lyr));
const currentLineIdx = computed(() => {
    const ct = props.currentTimeSec + props.settings.off;
    let idx = -1;
    for (let k = 0; k < props.parsedLyrics.length; k++) {
        if (props.parsedLyrics[k].t <= ct) idx = k;
        else break;
    }
    return idx;
});

const isLyricDrag = computed({
    get: () => props.dragTarget === 'lyric',
    set: (val: boolean) => emit('update:dragTarget', val ? 'lyric' : 'none'),
});

const LINE_POS_OPTIONS: Array<[string, string]> = [
    ['', 'Posisi: umum'],
    ['c', 'Tengah'],
    ['t', 'Atas'],
    ['b', 'Bawah'],
    ['tl', 'Kiri atas'],
    ['tr', 'Kanan atas'],
    ['bl', 'Kiri bawah'],
    ['br', 'Kanan bawah'],
];
const LINE_SIZE_OPTIONS: Array<[string, string]> = [
    ['100', 'Ukuran: 100%'],
    ['70', '70%'],
    ['85', '85%'],
    ['115', '115%'],
    ['130', '130%'],
    ['150', '150%'],
];

function stampAtCursor(): void {
    const ta = textareaRef.value;
    if (!ta) return;
    const v = props.settings.lyr;
    const pos = ta.selectionStart ?? 0;
    const s0 = v.lastIndexOf('\n', pos - 1) + 1;
    let e = v.indexOf('\n', pos);
    if (e < 0) e = v.length;
    const line = v.slice(s0, e);
    const txt = line.replace(/^\[\d+:\d+(?:[.,]\d+)?\]\s*/, '');
    if (!txt.trim()) {
        emit('status', 'Klik dulu baris lirik yang ingin diberi waktu.');
        return;
    }
    const tag = formatLrcTime(props.currentTimeSec);
    const nl = `${tag} ${txt}`;
    props.settings.lyr = v.slice(0, s0) + nl + v.slice(e);
    emit('lyricsChanged');
    const nextCursor = Math.min(props.settings.lyr.length, s0 + nl.length + 1);
    requestAnimationFrame(() => ta.setSelectionRange(nextCursor, nextCursor));
    emit('status', `Waktu ${tag} dipasang di: ${txt}`);
}

function jumpToCursorLine(): void {
    const ta = textareaRef.value;
    if (!ta) return;
    const v = props.settings.lyr;
    const pos = ta.selectionStart ?? 0;
    const s0 = v.lastIndexOf('\n', pos - 1) + 1;
    let e = v.indexOf('\n', pos);
    if (e < 0) e = v.length;
    const m = v.slice(s0, e).match(/^\[(\d+):(\d+(?:[.,]\d+)?)\]/);
    if (!m) {
        emit('status', 'Baris ini belum punya stempel waktu.');
        return;
    }
    emit('seek', Math.max(0, Number(m[1]) * 60 + parseFloat(m[2].replace(',', '.'))));
}

async function handleLocalAutoSync(): Promise<void> {
    const plain = rawItems.value.map((r) => r.raw);
    if (!plain.length) {
        emit('status', 'Isi lirik dulu sebelum auto-sync.');
        return;
    }
    emit('status', 'Menganalisis energi audio lokal…');
    try {
        const buf = await props.getAudioBuffer();
        const timestamps = analyzeAudioEnvelopeSync(buf.getChannelData(0), buf.sampleRate, plain);
        props.settings.lyr = writeLrcLines(plain, timestamps);
        emit('lyricsChanged');
        emit('status', 'Auto-sync lokal selesai. Koreksi detail per baris jika perlu.');
    } catch (err) {
        emit('status', `Gagal auto-sync lokal: ${err instanceof Error ? err.message : ''}`);
    }
}

async function handleGeminiSync(): Promise<void> {
    if (syncingGemini.value) return;
    const plain = rawItems.value.map((r) => r.raw);
    if (geminiMode.value === 'align' && !plain.length) {
        emit('status', 'Tempel lirik dulu (tanpa waktu), atau ganti mode ke Transkripsi.');
        return;
    }
    syncingGemini.value = true;
    try {
        emit('status', 'Menyiapkan audio 16 kHz mono…');
        const audioBuf = await props.getAudioBuffer();
        const compact = await audioBufferToCompactWavBase64(audioBuf);
        emit('status', 'Menghubungkan ke Gemini (via API Key Pool Studio Produksi)…');
        const res = await api.syncVisualizerLyrics(props.projectUuid, {
            audio_base64: compact.b64,
            mode: geminiMode.value,
            language: geminiLang.value || undefined,
            lines: geminiMode.value === 'align' ? rawItems.value.map((r) => r.x) : undefined,
        });

        const arr = res.items ?? [];
        const peaks = snapToOnsets.value ? detectVocalOnsets(compact.mono, compact.sr) : null;
        let outTexts: string[];
        let tm: number[];
        let fixed = 0;

        if (geminiMode.value === 'align') {
            const m = plain.length;
            tm = new Array<number>(m).fill(Number.NaN);
            outTexts = plain;
            arr.forEach((o, k) => {
                const n = Number.isInteger(Number(o.n)) ? Number(o.n) - 1 : k;
                if (n >= 0 && n < m) {
                    const t = parseGeminiTimestamp(o.start);
                    if (Number.isFinite(t) && !Number.isFinite(tm[n])) {
                        tm[n] = Math.min(t, compact.dur);
                    }
                }
            });
            if (!tm.some(Number.isFinite)) {
                throw new Error('Gemini tidak mengembalikan waktu yang valid.');
            }
            for (let i = 0; i < m; i++) {
                if (!Number.isFinite(tm[i])) {
                    fixed++;
                    let p = -1;
                    let q = -1;
                    for (let k = i - 1; k >= 0; k--) if (Number.isFinite(tm[k])) { p = k; break; }
                    for (let k = i + 1; k < m; k++) if (Number.isFinite(tm[k])) { q = k; break; }
                    tm[i] =
                        p < 0
                            ? Math.max(0, tm[q] - (q - i) * 2)
                            : q < 0
                              ? Math.min(compact.dur - 0.1, tm[p] + (i - p) * 3)
                              : tm[p] + ((tm[q] - tm[p]) * (i - p)) / (q - p);
                }
            }
        } else {
            const items = arr
                .map((o) => ({ t: parseGeminiTimestamp(o.start), x: String(o.text ?? '').trim() }))
                .filter((o) => o.x && Number.isFinite(o.t))
                .sort((a, b) => a.t - b.t);
            if (!items.length) throw new Error('Tidak ada lirik/vokal yang terdeteksi Gemini.');
            outTexts = items.map((o) => o.x);
            tm = items.map((o) => Math.min(o.t, compact.dur));
        }

        for (let k = 1; k < tm.length; k++) {
            if (tm[k] < tm[k - 1] + 0.1) tm[k] = tm[k - 1] + 0.1;
        }
        let snapped = 0;
        if (peaks) {
            const resSnap = snapTimestampsToOnsets(tm, peaks);
            tm = resSnap.out;
            snapped = resSnap.snapped;
        }
        props.settings.lyr = writeLrcLines(outTexts, tm);
        emit('lyricsChanged');
        emit(
            'status',
            `Gemini Auto-Sync selesai: ${outTexts.length} baris.${fixed ? ` ${fixed} baris diestimasi.` : ''}${peaks ? ` ${snapped} baris dihaluskan onset.` : ''}`,
        );
    } catch (err) {
        emit('status', `Auto-sync gagal: ${extractApiError(err).message || (err instanceof Error ? err.message : '')}`);
    } finally {
        syncingGemini.value = false;
    }
}

function updateRawItems(nextItems: typeof rawItems.value): void {
    props.settings.lyr = nextItems
        .map((item) => `${item.t !== null ? `${formatLrcTime(item.t)} ` : ''}${buildLyricTag(item)}`)
        .join('\n');
    emit('lyricsChanged');
}

function setLineTime(idx: number, nextSec: number): void {
    const items = rawItems.value.map((r) => ({ ...r }));
    const target = items[idx];
    if (!target) return;
    const clamped = Math.max(0, nextSec);
    const old = target.t;
    target.t = clamped;
    if (cascadeShift.value && old !== null && clamped !== old) {
        const delta = clamped - old;
        for (let k = idx + 1; k < items.length; k++) {
            if (items[k].t !== null) {
                items[k].t = Math.max(0, (items[k].t ?? 0) + delta);
            }
        }
    }
    updateRawItems(items);
}

function nudgeLine(idx: number, delta: number): void {
    const item = rawItems.value[idx];
    if (!item || item.t === null) {
        emit('status', 'Baris ini belum punya waktu. Klik ⏱ atau ketik waktunya.');
        return;
    }
    const next = Math.max(0, item.t + delta);
    setLineTime(idx, next);
    emit('seek', Math.max(0, next - 0.3));
}

function handleExportLrc(): void {
    if (!props.parsedLyrics.length) return emit('status', 'Belum ada lirik untuk diekspor.');
    const content = exportLrcText(props.parsedLyrics);
    downloadTextFile(`${(props.settings.tt1 || 'lirik').replace(/[^a-z0-9-_]/gi, '_')}.lrc`, content);
}

function handleExportSrt(): void {
    if (!props.parsedLyrics.length) return emit('status', 'Belum ada lirik untuk diekspor.');
    const content = exportSrtText(props.parsedLyrics, props.durationSec);
    downloadTextFile(`${(props.settings.tt1 || 'lirik').replace(/[^a-z0-9-_]/gi, '_')}.srt`, content);
}

function downloadTextFile(filename: string, text: string): void {
    const url = URL.createObjectURL(new Blob([text], { type: 'text/plain' }));
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    a.click();
    setTimeout(() => URL.revokeObjectURL(url), 4000);
}

async function handleImportSubtitle(ev: Event): Promise<void> {
    const input = ev.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';
    if (!file) return;
    const text = await file.text();
    const imported = importSubtitleFileText(text);
    if (!imported.trim()) {
        emit('status', 'Tidak ada baris lirik yang terbaca di file tersebut.');
        return;
    }
    props.settings.lyr = imported;
    emit('lyricsChanged');
    emit('status', `Lirik diimpor dari ${file.name}.`);
}
</script>

<template>
    <div class="space-y-4">
        <div class="space-y-2.5 rounded-xl border border-emerald-500/30 bg-emerald-950/20 p-3 text-xs">
            <div class="flex items-center justify-between gap-2">
                <span class="font-bold text-emerald-300">🕌 Impor Ayat Al-Qur'an Otomatis (Murotal)</span>
                <button
                    type="button"
                    class="rounded-lg border border-emerald-500/40 bg-emerald-500/10 px-2.5 py-1 text-[11px] font-semibold text-emerald-200 hover:bg-emerald-500/20"
                    @click="toggleQuranBox"
                >
                    {{ showQuranBox ? 'Tutup' : '📖 Pilih Surat & Ayat' }}
                </button>
            </div>
            <div v-if="showQuranBox" class="grid grid-cols-2 gap-2 border-t border-emerald-500/20 pt-2.5">
                <label class="col-span-2 text-slate-300">
                    <span class="mb-1 block">Surat Al-Qur'an {{ loadingSurahs ? '(Memuat daftar...)' : '' }}</span>
                    <select v-model.number="selectedSurah" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1.5 text-slate-100">
                        <option v-if="quranSurahs.length === 0" :value="2">2. Al-Baqarah (سورة البقرة)</option>
                        <option v-for="s in quranSurahs" :key="s.number" :value="s.number">
                            {{ s.number }}. {{ s.name_en }} ({{ s.name_ar }}) · {{ s.ayahs_count }} ayat
                        </option>
                    </select>
                </label>
                <label class="text-slate-300">
                    <span class="mb-1 block">Dari Ayat</span>
                    <input v-model.number="ayahFrom" type="number" min="1" max="286" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1.5 text-slate-100" />
                </label>
                <label class="text-slate-300">
                    <span class="mb-1 block">Sampai Ayat (maks +40)</span>
                    <input v-model.number="ayahTo" type="number" min="1" max="286" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1.5 text-slate-100" />
                </label>
                <label class="col-span-2 text-slate-300">
                    <span class="mb-1 block">Bahasa Terjemahan</span>
                    <select v-model="quranLang" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1.5 text-slate-100">
                        <option value="id">Bahasa Indonesia</option>
                        <option value="en">English (Sahih International)</option>
                    </select>
                </label>
                <label class="col-span-2 flex items-center gap-2 text-slate-300">
                    <input v-model="fillSurahTitle" type="checkbox" class="accent-emerald-400" />
                    <span>Isi otomatis Judul Surat Arab + Inggris di pojok kanan atas</span>
                </label>
                <button
                    type="button"
                    :disabled="fetchingAyahs"
                    class="col-span-2 rounded-xl bg-emerald-400 px-3 py-2 font-bold text-slate-950 hover:bg-emerald-300 disabled:opacity-50"
                    @click="handleImportQuranAyahs"
                >
                    {{ fetchingAyahs ? 'Mengambil ayat...' : '📥 Muat Ayat + Terjemahan ke Editor' }}
                </button>
            </div>
        </div>

        <div class="space-y-2.5 rounded-xl border border-slate-800 bg-slate-950/60 p-3">
            <label class="block text-xs text-slate-300">
                <span class="mb-1 block font-semibold">Lirik / Teks Narasi (LRC atau teks biasa, pisah terjemahan dengan | )</span>
                <textarea
                    ref="textareaRef"
                    v-model="settings.lyr"
                    rows="6"
                    dir="auto"
                    placeholder="[00:12.00] Ya Rabbi | Wahai Tuhanku"
                    class="w-full rounded-lg border border-slate-700 bg-slate-900 p-2.5 text-xs text-slate-100"
                    @keydown="(e) => { if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') { e.preventDefault(); stampAtCursor(); } }"
                    @dblclick="jumpToCursorLine"
                    @input="emit('lyricsChanged')"
                />
            </label>

            <div class="grid grid-cols-2 gap-2.5 text-xs text-slate-300">
                <label class="col-span-2 flex items-center gap-2">
                    <input v-model="settings.lon" type="checkbox" class="accent-amber-400" />
                    <span>Tampilkan lirik / teks di video</span>
                </label>
                <label>
                    <span class="mb-1 block">Animasi kata</span>
                    <select v-model="settings.ls" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1.5 text-slate-100">
                        <option value="acak">Acak tiap baris</option>
                        <option value="fade">Fade halus (Murotal)</option>
                        <option value="pop">Pop</option>
                        <option value="slide">Slide naik</option>
                        <option value="rotate">Putar masuk</option>
                        <option value="wave">Gelombang</option>
                        <option value="zoom">Zoom jatuh</option>
                        <option value="letters">Huruf per huruf</option>
                        <option value="flip">Flip</option>
                        <option value="stack">Poster bertumpuk</option>
                        <option value="neon">Neon serif+script</option>
                        <option value="tulis">Tulisan tangan</option>
                    </select>
                </label>
                <label>
                    <span class="mb-1 block">Posisi dalam area</span>
                    <select v-model="settings.lp" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1.5 text-slate-100">
                        <option value="acak">Acak tiap baris</option>
                        <option value="c">Tengah</option>
                        <option value="t">Atas</option>
                        <option value="b">Bawah</option>
                        <option value="tl">Kiri atas</option>
                        <option value="tr">Kanan atas</option>
                        <option value="bl">Kiri bawah</option>
                        <option value="br">Kanan bawah</option>
                    </select>
                </label>
                <label>
                    <span class="mb-1 block">Baris tampil</span>
                    <select v-model.number="settings.lrows" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1.5 text-slate-100">
                        <option :value="1">1 baris</option>
                        <option :value="2">2 baris</option>
                        <option :value="3">3 baris</option>
                    </select>
                </label>
                <label>
                    <span class="mb-1 block">Font &amp; Arah</span>
                    <select v-model="settings.ft" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1.5 text-slate-100">
                        <option value="sans">Sans tebal</option>
                        <option value="serif">Serif</option>
                        <option value="script">Script</option>
                        <option value="naskh">Naskh (Arab RTL)</option>
                    </select>
                </label>
                <label>
                    <span class="mb-1 block">Ukuran huruf ({{ settings.fs }})</span>
                    <input v-model.number="settings.fs" type="range" min="30" max="120" class="w-full accent-amber-400" />
                </label>
                <label>
                    <span class="mb-1 block">Offset ({{ settings.off }}s)</span>
                    <input v-model.number="settings.off" type="range" min="-3" max="3" step="0.1" class="w-full accent-amber-400" />
                </label>
                <label>
                    <span class="mb-1 block">Mode warna lirik</span>
                    <select v-model="settings.lcm" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1.5 text-slate-100">
                        <option value="alternate">Selang-seling</option>
                        <option value="solid">Solid</option>
                        <option value="gradient">Gradien</option>
                        <option value="spectrum">Ikut spektrum</option>
                        <option value="rainbow">Pelangi</option>
                        <option value="random">Acak per kata</option>
                    </select>
                </label>
                <div class="flex items-end gap-2">
                    <label class="flex-1"><span class="mb-1 block">Warna 1</span><input v-model="settings.lc" type="color" class="h-8 w-full rounded bg-slate-900" /></label>
                    <label class="flex-1"><span class="mb-1 block">Warna 2</span><input v-model="settings.lc2" type="color" class="h-8 w-full rounded bg-slate-900" /></label>
                </div>
            </div>
        </div>

        <!-- Translation, Background Plate & Countdown -->
        <div class="grid grid-cols-2 gap-2.5 rounded-xl border border-slate-800 bg-slate-950/60 p-3 text-xs text-slate-300">
            <label class="col-span-2 flex items-center gap-2">
                <input v-model="settings.tron" type="checkbox" class="accent-amber-400" />
                <span>Tampilkan terjemahan (setelah tanda | , gunakan **kata** untuk warna emas)</span>
            </label>
            <label>
                <span>Ukuran terjemahan ({{ settings.trs }}%)</span>
                <input v-model.number="settings.trs" type="range" min="25" max="80" class="w-full accent-amber-400" />
            </label>
            <label>
                <span>Warna terjemahan</span>
                <input v-model="settings.trc" type="color" class="h-7 w-full rounded bg-slate-900" />
            </label>
            <label>
                <span>Plat latar lirik</span>
                <select v-model="settings.lbg" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1 text-slate-100">
                    <option value="off">Mati</option>
                    <option value="teks">Selebar teks</option>
                    <option value="area">Seluas area</option>
                </select>
            </label>
            <label>
                <span>Kepekatan plat ({{ settings.lbgo }}%)</span>
                <input v-model.number="settings.lbgo" type="range" min="0" max="100" class="w-full accent-amber-400" />
            </label>
            <label class="flex items-center gap-2">
                <input v-model="settings.lbgb" type="checkbox" class="accent-amber-400" />
                <span>Blur latar plat</span>
            </label>
            <label>
                <span>Hitung mundur</span>
                <select v-model="settings.cds" class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2 py-1 text-slate-100">
                    <option value="off">Mati</option>
                    <option value="titik">Tiga titik</option>
                    <option value="angka">Angka 3-2-1</option>
                </select>
            </label>
        </div>

        <!-- Area Lirik Box -->
        <div class="space-y-2 rounded-xl border border-slate-800 bg-slate-950/60 p-3 text-xs text-slate-300">
            <label class="flex items-center gap-2 font-semibold text-amber-300">
                <input v-model="isLyricDrag" type="checkbox" class="accent-amber-400" />
                <span>Atur area lirik dengan mouse (kotak kuning di preview)</span>
            </label>
            <div class="grid grid-cols-4 gap-1.5 text-[11px]">
                <label>Kiri<input v-model.number="settings.lmL" type="number" class="w-full rounded border border-slate-700 bg-slate-900 px-1.5 py-1 text-slate-100" /></label>
                <label>Kanan<input v-model.number="settings.lmR" type="number" class="w-full rounded border border-slate-700 bg-slate-900 px-1.5 py-1 text-slate-100" /></label>
                <label>Atas<input v-model.number="settings.lmT" type="number" class="w-full rounded border border-slate-700 bg-slate-900 px-1.5 py-1 text-slate-100" /></label>
                <label>Bawah<input v-model.number="settings.lmB" type="number" class="w-full rounded border border-slate-700 bg-slate-900 px-1.5 py-1 text-slate-100" /></label>
            </div>
            <div class="flex flex-wrap gap-1.5 text-[11px]">
                <button type="button" class="rounded border border-slate-700 px-2 py-1" @click="settings.lmL = 77; settings.lmR = 77; settings.lmT = 90; settings.lmB = 104;">Bawaan</button>
                <button type="button" class="rounded border border-slate-700 px-2 py-1" @click="settings.lmL = 77; settings.lmR = 77; settings.lmT = 40; settings.lmB = 470;">Atas</button>
                <button type="button" class="rounded border border-slate-700 px-2 py-1" @click="settings.lmL = 77; settings.lmR = 77; settings.lmT = 240; settings.lmB = 240;">Tengah</button>
                <button type="button" class="rounded border border-slate-700 px-2 py-1" @click="settings.lmL = 77; settings.lmR = 77; settings.lmT = 470; settings.lmB = 40;">Bawah</button>
            </div>
        </div>

        <!-- Sync Tools (Local, Tap, Manual & Gemini KeyPool) -->
        <div class="space-y-2.5 rounded-xl border border-amber-400/25 bg-slate-950/60 p-3 text-xs">
            <h4 class="font-bold text-amber-300">Sinkronisasi Lirik &amp; AI Auto-Sync (Key Pool)</h4>
            <div class="flex flex-wrap gap-1.5">
                <button type="button" class="rounded-lg border border-slate-700 px-2.5 py-1.5 font-semibold text-slate-200 hover:border-amber-400" @click="handleLocalAutoSync">
                    Auto-sync audio lokal
                </button>
                <button type="button" class="rounded-lg border border-amber-400/50 bg-amber-400/15 px-2.5 py-1.5 font-semibold text-amber-200" @click="emit('toggleTap')">
                    {{ tapActive ? `TAP (${tapIndex + 1}/${tapTotal})` : 'Tap-sync manual' }}
                </button>
                <button type="button" class="rounded-lg bg-amber-400 px-2.5 py-1.5 font-semibold text-slate-950" @click="stampAtCursor">
                    ⏱ Stempel kursor
                </button>
                <button type="button" class="rounded-lg border border-slate-700 px-2 py-1 text-slate-300" @click="settings.lyr = shiftLyricsTimestamps(settings.lyr, -0.1); emit('lyricsChanged')">−0.1s</button>
                <button type="button" class="rounded-lg border border-slate-700 px-2 py-1 text-slate-300" @click="settings.lyr = shiftLyricsTimestamps(settings.lyr, 0.1); emit('lyricsChanged')">+0.1s</button>
                <button type="button" class="rounded-lg border border-slate-700 px-2 py-1 text-slate-300" @click="settings.lyr = stripLyricsTimestamps(settings.lyr); emit('lyricsChanged')">Hapus waktu</button>
            </div>

            <div class="grid grid-cols-2 gap-2 border-t border-slate-800 pt-2.5">
                <select v-model="geminiMode" class="rounded-lg border border-slate-700 bg-slate-900 px-2 py-1.5 text-slate-100">
                    <option value="align">Sejajarkan lirik saya</option>
                    <option value="tr">Transkripsi audio otomatis</option>
                </select>
                <select v-model="geminiLang" class="rounded-lg border border-slate-700 bg-slate-900 px-2 py-1.5 text-slate-100">
                    <option value="">Bahasa: Otomatis</option>
                    <option value="Indonesian">Indonesian</option>
                    <option value="Arabic">Arabic</option>
                    <option value="English">English</option>
                    <option value="Malay">Malay</option>
                </select>
                <label class="col-span-2 flex items-center gap-2 text-slate-300">
                    <input v-model="snapToOnsets" type="checkbox" class="accent-amber-400" />
                    <span>Haluskan dengan deteksi onset vokal lokal</span>
                </label>
                <button
                    type="button"
                    :disabled="syncingGemini"
                    class="col-span-2 rounded-xl bg-amber-400 px-3 py-2 font-bold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                    @click="handleGeminiSync"
                >
                    {{ syncingGemini ? 'Menyelaraskan via Gemini Key Pool…' : '✨ Auto-Sync dengan Gemini (0 Kredit)' }}
                </button>
            </div>

            <div class="flex flex-wrap gap-1.5 border-t border-slate-800 pt-2.5 text-[11px]">
                <button type="button" class="rounded border border-slate-700 px-2.5 py-1 text-slate-200 hover:border-amber-400" @click="handleExportLrc">⬇ Ekspor .lrc</button>
                <button type="button" class="rounded border border-slate-700 px-2.5 py-1 text-slate-200 hover:border-amber-400" @click="handleExportSrt">⬇ Ekspor .srt</button>
                <label class="cursor-pointer rounded border border-slate-700 px-2.5 py-1 text-slate-200 hover:border-amber-400">
                    ⬆ Impor .lrc/.srt
                    <input type="file" accept=".lrc,.srt,.txt,text/plain" class="hidden" @change="handleImportSubtitle" />
                </label>
            </div>
        </div>

        <!-- Line-by-line interactive editor -->
        <div class="space-y-2 rounded-xl border border-slate-800 bg-slate-950/60 p-3 text-xs">
            <div class="flex items-center justify-between">
                <h4 class="font-bold text-slate-200">Editor Baris ({{ rawItems.length }})</h4>
                <label class="flex items-center gap-1.5 text-[11px] text-slate-300">
                    <input v-model="cascadeShift" type="checkbox" class="accent-amber-400" />
                    <span>Geser baris sesudahnya</span>
                </label>
            </div>
            <div class="max-h-72 overflow-y-auto rounded-lg border border-slate-800 bg-slate-900">
                <div v-if="!rawItems.length" class="p-4 text-center text-slate-500">Belum ada baris lirik.</div>
                <div
                    v-for="(item, idx) in rawItems"
                    :key="idx"
                    class="cursor-pointer border-b border-slate-800 px-2.5 py-2 hover:bg-slate-800/40"
                    :class="idx === currentLineIdx ? 'border-l-2 border-l-amber-400 bg-amber-400/10' : ''"
                    @click="() => { if (item.t !== null) emit('seek', item.t); }"
                >
                    <div class="flex items-center gap-2">
                        <span class="w-5 text-center text-[11px] text-slate-500">{{ idx + 1 }}</span>
                        <input
                            :value="item.t !== null ? formatClockTime(item.t) : ''"
                            type="text"
                            placeholder="--:--.--"
                            class="w-20 rounded border border-slate-700 bg-slate-950 px-1.5 py-0.5 text-center font-mono text-[11px] text-slate-100"
                            @click.stop
                            @change="(e) => {
                                const val = (e.target as HTMLInputElement).value.trim();
                                const items = rawItems.map((r) => ({ ...r }));
                                if (!val) { items[idx].t = null; updateRawItems(items); return; }
                                const parsed = parseTimeInput(val);
                                if (parsed !== null) setLineTime(idx, parsed);
                            }"
                        />
                        <div class="min-w-0 flex-1 text-xs text-slate-100" dir="auto">
                            <p class="truncate">{{ item.x }}</p>
                            <p v-if="item.tr" class="truncate text-[11px] text-slate-400">{{ item.tr }}</p>
                        </div>
                    </div>
                    <div class="mt-1.5 flex flex-wrap items-center gap-1 pl-7 text-[10px]" @click.stop>
                        <button type="button" class="rounded border border-slate-700 px-1.5 py-0.5 text-slate-300" @click="nudgeLine(idx, -0.5)">−0,5</button>
                        <button type="button" class="rounded border border-slate-700 px-1.5 py-0.5 text-slate-300" @click="nudgeLine(idx, -0.1)">−0,1</button>
                        <button type="button" class="rounded border border-slate-700 px-1.5 py-0.5 text-slate-300" @click="nudgeLine(idx, 0.1)">+0,1</button>
                        <button type="button" class="rounded border border-slate-700 px-1.5 py-0.5 text-slate-300" @click="nudgeLine(idx, 0.5)">+0,5</button>
                        <button type="button" class="rounded border border-amber-400/40 px-1.5 py-0.5 text-amber-300" @click="setLineTime(idx, currentTimeSec)">⏱ skrg</button>
                        <select
                            :value="item.p || ''"
                            class="rounded border border-slate-700 bg-slate-950 px-1 py-0.5 text-slate-200"
                            @change="(e) => {
                                const items = rawItems.map((r) => ({ ...r }));
                                items[idx].p = (e.target as HTMLSelectElement).value || undefined;
                                updateRawItems(items);
                            }"
                        >
                            <option v-for="[v, label] in LINE_POS_OPTIONS" :key="v" :value="v">{{ label }}</option>
                        </select>
                        <select
                            :value="String(item.z || 100)"
                            class="rounded border border-slate-700 bg-slate-950 px-1 py-0.5 text-slate-200"
                            @change="(e) => {
                                const items = rawItems.map((r) => ({ ...r }));
                                items[idx].z = Number((e.target as HTMLSelectElement).value);
                                updateRawItems(items);
                            }"
                        >
                            <option v-for="[v, label] in LINE_SIZE_OPTIONS" :key="v" :value="v">{{ label }}</option>
                        </select>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
