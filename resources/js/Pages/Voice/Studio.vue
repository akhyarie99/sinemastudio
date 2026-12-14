<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppLayout from '@/Layouts/AppLayout.vue';
import { api, extractApiError } from '@/lib/api';
import { downloadFileFromUrl, safeFilename } from '@/lib/download';
import { useCatalogStore } from '@/stores/catalog';

interface ProjectProp {
    uuid: string;
    title: string;
    topic: string | null;
    language_code: string;
    duration_minutes: number;
    voice_id: number | null;
    voice_style_note: string | null;
    render_settings: {
        voice_script?: string;
        voice_tone?: string;
    } | null;
}

const props = defineProps<{
    project: ProjectProp;
    audio_url: string | null;
    audio_duration_ms: number;
}>();

const { t } = useI18n();
const catalogStore = useCatalogStore();

const durationPresets = [1, 2, 3, 5, 7, 10];
const tonePresets = ['Dongeng Anak', 'Kisah Islami', 'Dokumenter', 'Misteri / Dark', 'Motivasi'];

const title = ref(props.project.title ?? '');
const idea = ref(props.project.topic ?? '');
const durationMinutes = ref<number>(Number(props.project.duration_minutes) || 3);
const languageCode = ref(props.project.language_code || 'id');
const tone = ref(props.project.render_settings?.voice_tone ?? '');
const scriptText = ref(props.project.render_settings?.voice_script ?? '');
const selectedVoiceId = ref<number>(props.project.voice_id ?? 0);
const styleNote = ref(props.project.voice_style_note ?? '');

const audioUrl = ref<string | null>(props.audio_url);
const audioDurationMs = ref<number>(props.audio_duration_ms ?? 0);
const busy = ref<'script' | 'audio' | 'harakat' | 'download' | 'visualizer' | null>(null);
const audioProgressText = ref<string | null>(null);
const hasArabicText = computed(() => /[\u0600-\u06FF]/.test(scriptText.value));
const errorMessage = ref<string | null>(null);

const languages = computed(() => catalogStore.catalog?.languages ?? []);
const voices = computed(() => catalogStore.catalog?.voices ?? []);
const motionVoicePresets = new Set(['Kore', 'Aoede', 'Leda', 'Zephyr', 'Charon', 'Orus', 'Puck', 'Fenrir']);
const arabicVoices = computed(() => voices.value.filter((v) => v.category === 'Bahasa Arab & Murottal'));
const javaneseVoices = computed(() => voices.value.filter((v) => v.category === 'Bahasa Jawa (Dewasa & Anak)'));
const kidsVoices = computed(() => voices.value.filter((v) => v.category === 'Cerita Anak'));
const recommendedVoices = computed(() =>
    voices.value.filter(
        (v) =>
            v.category !== 'Cerita Anak' &&
            v.category !== 'Bahasa Arab & Murottal' &&
            v.category !== 'Bahasa Jawa (Dewasa & Anak)' &&
            motionVoicePresets.has(v.provider_voice),
    ),
);
const otherVoices = computed(() =>
    voices.value.filter(
        (v) =>
            v.category !== 'Cerita Anak' &&
            v.category !== 'Bahasa Arab & Murottal' &&
            v.category !== 'Bahasa Jawa (Dewasa & Anak)' &&
            !motionVoicePresets.has(v.provider_voice),
    ),
);

const wordCount = computed(() => {
    const trimmed = scriptText.value.trim();
    return trimmed ? trimmed.split(/\s+/).length : 0;
});
const estimatedMinutes = computed(() => (wordCount.value / 130).toFixed(1));
const charCount = computed(() => scriptText.value.length);

function formatDurationMs(ms: number): string {
    const sec = Math.max(0, Math.round(ms / 1000));
    const m = Math.floor(sec / 60);
    const s = sec % 60;
    return `${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
}

async function pollJob(uuid: string): Promise<Record<string, unknown> | null> {
    // Allow up to 15 minutes (600 x 1.5s) for multi-chunk 10-minute TTS audio synthesis.
    for (let i = 0; i < 600; i++) {
        const job = await api.getJob(uuid);
        if (job.status === 'running' && job.result && typeof job.result.progress_text === 'string') {
            audioProgressText.value = job.result.progress_text;
        }
        if (job.status === 'succeeded') {
            return job.result;
        }
        if (job.status === 'failed') {
            throw new Error(job.error_message || 'Proses gagal.');
        }
        await new Promise((r) => setTimeout(r, 1500));
    }
    throw new Error('Waktu tunggu melebihi batas.');
}

async function handleGenerateScript(): Promise<void> {
    if (!idea.value.trim()) {
        return;
    }
    busy.value = 'script';
    errorMessage.value = null;
    try {
        const parsedMinutes = Math.max(0.5, Math.min(15, Number(durationMinutes.value) || 3));
        durationMinutes.value = parsedMinutes;

        const { job } = await api.generateVoiceScript(props.project.uuid, {
            idea: idea.value.trim(),
            duration_minutes: parsedMinutes,
            language_code: languageCode.value,
            tone: tone.value.trim() || undefined,
        });
        const res = await pollJob(job.uuid);
        if (res && typeof res.narration === 'string') {
            scriptText.value = res.narration;
        }
        if (res && typeof res.title === 'string' && res.title.trim()) {
            title.value = res.title.trim();
        }
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        busy.value = null;
    }
}

async function handleAddHarakat(): Promise<void> {
    if (!scriptText.value.trim() || busy.value !== null) {
        return;
    }
    busy.value = 'harakat';
    errorMessage.value = null;
    try {
        const res = await api.vocalizeArabicText(scriptText.value);
        if (res.vocalized_text) {
            scriptText.value = res.vocalized_text;
        }
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        busy.value = null;
    }
}

async function handleGenerateAudio(): Promise<void> {
    if (!scriptText.value.trim() || !selectedVoiceId.value) {
        return;
    }
    busy.value = 'audio';
    audioProgressText.value = null;
    errorMessage.value = null;
    try {
        const { job } = await api.generateVoiceAudio(
            props.project.uuid,
            scriptText.value,
            selectedVoiceId.value,
            styleNote.value,
        );
        const res = await pollJob(job.uuid);
        if (res && typeof res.audio_url === 'string') {
            audioUrl.value = res.audio_url;
        }
        if (res && typeof res.duration_ms === 'number') {
            audioDurationMs.value = res.duration_ms;
        }
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        busy.value = null;
        audioProgressText.value = null;
    }
}

async function handleDownloadWav(): Promise<void> {
    if (!audioUrl.value) {
        return;
    }
    busy.value = 'download';
    errorMessage.value = null;
    try {
        await downloadFileFromUrl(audioUrl.value, `${safeFilename(title.value || 'voice_over', 'voice_over')}.wav`);
    } catch (err) {
        errorMessage.value = err instanceof Error ? err.message : t('voice_studio.download_error');
    } finally {
        busy.value = null;
    }
}

async function handleSendToVisualizer(): Promise<void> {
    if (!audioUrl.value || busy.value !== null) {
        return;
    }
    busy.value = 'visualizer';
    errorMessage.value = null;
    try {
        const res = await api.createProject({
            type: 'visualizer',
            title: `${title.value || props.project.title} (Visualizer)`,
            source_project_uuid: props.project.uuid,
        });
        router.visit(`/visualizer/${res.project.uuid}`);
    } catch (err) {
        errorMessage.value = extractApiError(err).message || (err instanceof Error ? err.message : '');
    } finally {
        busy.value = null;
    }
}

onMounted(async () => {
    await catalogStore.ensureLoaded();
    if (!selectedVoiceId.value && voices.value.length > 0) {
        const fallback =
            voices.value.find((v) => v.slug === 'nadia') ??
            voices.value.find((v) => v.slug === 'dimas') ??
            voices.value[0];
        selectedVoiceId.value = fallback.id;
    }
});
</script>

<template>
    <Head :title="t('voice_studio.title')" />
    <AppLayout>
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
            <div>
                <Link href="/dashboard" class="text-xs text-amber-400 hover:underline">
                    {{ t('voice_studio.back_dashboard') }}
                </Link>
                <h1 class="mt-1 text-lg font-bold text-slate-100">
                    {{ t('voice_studio.title') }} — {{ title || project.title }}
                </h1>
                <p class="mt-0.5 text-xs text-slate-400">
                    {{ t('voice_studio.subtitle') }}
                </p>
            </div>
            <span class="rounded-full border border-emerald-500/30 bg-emerald-500/10 px-3 py-1 text-xs font-semibold text-emerald-300">
                {{ t('voice_studio.free_badge') }}
            </span>
        </div>

        <div v-if="errorMessage" class="mb-4 space-y-1 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-xs text-rose-300">
            <p>{{ errorMessage }}</p>
            <p v-if="errorMessage.toLowerCase().includes('kuota')" class="text-[11px] text-amber-200/90">
                Tip: Tambahkan API key Gemini cadangan (hingga 10 key di tombol <strong>APIKey Google</strong>) agar rotasi otomatis berjalan lancar untuk naskah 5–10 menit, atau coba durasi lebih singkat (1–3 menit) bila limit harian/menit Google key tunggal sedang penuh.
            </p>
        </div>

        <div class="grid gap-6 lg:grid-cols-12">
            <!-- Panel Kiri: Cerita, Durasi & Editor Naskah -->
            <section class="space-y-4 rounded-2xl border border-slate-800 bg-slate-900/70 p-5 lg:col-span-7">
                <div class="space-y-3 rounded-xl border border-slate-800 bg-slate-950/60 p-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <label class="text-xs font-semibold text-amber-300">
                            {{ t('voice_studio.idea_label') }}
                        </label>
                        <select
                            v-model="languageCode"
                            class="rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1 text-xs text-slate-200"
                        >
                            <option v-for="lang in languages" :key="lang.code" :value="lang.code">
                                {{ lang.native_name }} ({{ lang.name }})
                            </option>
                        </select>
                    </div>

                    <textarea
                        v-model="idea"
                        rows="3"
                        :placeholder="t('voice_studio.idea_placeholder')"
                        class="w-full rounded-xl border border-slate-700 bg-slate-900 px-3 py-2 text-xs text-slate-100 placeholder:text-slate-500"
                    />

                    <div>
                        <div class="mb-1.5 flex items-center justify-between text-xs text-slate-400">
                            <span>{{ t('voice_studio.duration_label') }}</span>
                            <span>{{ t('voice_studio.duration_target', { minutes: durationMinutes }) }}</span>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <button
                                v-for="opt in durationPresets"
                                :key="opt"
                                type="button"
                                class="rounded-lg border px-2.5 py-1.5 text-xs font-medium transition"
                                :class="
                                    Number(durationMinutes) === opt
                                        ? 'border-amber-400 bg-amber-400/15 text-amber-300'
                                        : 'border-slate-700 text-slate-300 hover:border-slate-500'
                                "
                                @click="durationMinutes = opt"
                            >
                                {{ t('voice_studio.duration_unit', { min: opt }) }}
                            </button>
                            <div class="flex items-center gap-1.5">
                                <input
                                    v-model.number="durationMinutes"
                                    type="number"
                                    min="0.5"
                                    max="15"
                                    step="0.5"
                                    class="w-20 rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-xs text-slate-100"
                                />
                                <span class="text-[11px] text-slate-400">{{ t('voice_studio.minutes_short') }}</span>
                            </div>
                        </div>
                    </div>

                    <div>
                        <label class="mb-1 block text-xs text-slate-400">{{ t('voice_studio.tone_label') }}</label>
                        <div class="mb-2 flex flex-wrap gap-1.5">
                            <button
                                v-for="preset in tonePresets"
                                :key="preset"
                                type="button"
                                class="rounded-full border border-slate-700 px-2.5 py-0.5 text-[11px] text-slate-300 hover:border-amber-400 hover:text-amber-300"
                                @click="tone = preset"
                            >
                                {{ preset }}
                            </button>
                        </div>
                        <input
                            v-model="tone"
                            type="text"
                            :placeholder="t('voice_studio.tone_placeholder')"
                            class="w-full rounded-lg border border-slate-700 bg-slate-900 px-3 py-1.5 text-xs text-slate-100 placeholder:text-slate-500"
                        />
                    </div>

                    <button
                        type="button"
                        :disabled="busy !== null || !idea.trim()"
                        class="rounded-xl bg-amber-400 px-4 py-2 text-xs font-semibold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                        @click="handleGenerateScript"
                    >
                        {{ busy === 'script' ? t('voice_studio.generating_script') : t('voice_studio.generate_script') }}
                    </button>
                </div>

                <div>
                    <div class="mb-1.5 flex flex-wrap items-center justify-between gap-2 text-xs text-slate-400">
                        <span class="font-semibold text-slate-200">{{ t('voice_studio.script_label') }}</span>
                        <div class="flex flex-wrap items-center gap-2">
                            <button
                                v-if="hasArabicText || languageCode === 'ar'"
                                type="button"
                                :disabled="busy !== null || !scriptText.trim()"
                                class="rounded-lg border border-emerald-500/40 bg-emerald-500/15 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-300 hover:bg-emerald-500/25 disabled:opacity-50"
                                @click="handleAddHarakat"
                            >
                                {{ busy === 'harakat' ? 'Memberi Harakat...' : 'Beri Harakat Arab (Tashkeel)' }}
                            </button>
                            <span>
                                {{
                                    t('voice_studio.word_counter', {
                                        words: wordCount,
                                        minutes: estimatedMinutes,
                                        chars: charCount,
                                    })
                                }}
                            </span>
                        </div>
                    </div>
                    <textarea
                        v-model="scriptText"
                        :dir="hasArabicText || languageCode === 'ar' ? 'auto' : 'ltr'"
                        rows="12"
                        maxlength="15000"
                        :placeholder="t('voice_studio.script_placeholder')"
                        class="w-full rounded-xl border border-slate-700 bg-slate-950 p-3.5 text-xs leading-relaxed text-slate-100 placeholder:text-slate-500"
                    />
                </div>
            </section>

            <!-- Panel Kanan: Pilih Suara & Output Audio WAV -->
            <section class="space-y-4 rounded-2xl border border-slate-800 bg-slate-900/70 p-5 lg:col-span-5">
                <div class="space-y-3 rounded-xl border border-slate-800 bg-slate-950/60 p-4">
                    <h2 class="text-xs font-bold tracking-wider text-amber-300 uppercase">
                        {{ t('voice_studio.voice_section_title') }}
                    </h2>

                    <div>
                        <label class="mb-1 block text-xs text-slate-400">{{ t('motion.voice_label') }}</label>
                        <select
                            v-model="selectedVoiceId"
                            class="w-full rounded-lg border border-slate-700 bg-slate-900 px-3 py-2 text-xs text-slate-100"
                        >
                            <optgroup v-if="javaneseVoices.length" label="Bahasa Jawa (Dewasa &amp; Anak)">
                                <option v-for="v in javaneseVoices" :key="v.id" :value="v.id">
                                    {{ v.display_name }} • {{ v.persona }}
                                </option>
                            </optgroup>
                            <optgroup v-if="arabicVoices.length" label="Bahasa Arab &amp; Murottal">
                                <option v-for="v in arabicVoices" :key="v.id" :value="v.id">
                                    {{ v.display_name }} • {{ v.persona }}
                                </option>
                            </optgroup>
                            <optgroup :label="t('motion.voice_group_kids')">
                                <option v-for="v in kidsVoices" :key="v.id" :value="v.id">
                                    {{ v.display_name }} • {{ v.persona }} ({{ v.category }})
                                </option>
                            </optgroup>
                            <optgroup :label="t('motion.voice_group_recommended')">
                                <option v-for="v in recommendedVoices" :key="v.id" :value="v.id">
                                    {{ v.display_name }} • {{ v.persona }} ({{ v.category }})
                                </option>
                            </optgroup>
                            <optgroup :label="t('motion.voice_group_others')">
                                <option v-for="v in otherVoices" :key="v.id" :value="v.id">
                                    {{ v.display_name }} • {{ v.persona }} ({{ v.category }})
                                </option>
                            </optgroup>
                        </select>
                    </div>

                    <div>
                        <label class="mb-1 block text-xs text-slate-400">{{ t('motion.voice_style_note') }}</label>
                        <input
                            v-model="styleNote"
                            type="text"
                            :placeholder="t('voice_studio.style_note_placeholder')"
                            class="w-full rounded-lg border border-slate-700 bg-slate-900 px-3 py-2 text-xs text-slate-100 placeholder:text-slate-500"
                        />
                    </div>

                    <button
                        type="button"
                        :disabled="busy !== null || !scriptText.trim() || !selectedVoiceId"
                        class="w-full rounded-xl bg-amber-400 px-4 py-2.5 text-xs font-bold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                        @click="handleGenerateAudio"
                    >
                        {{
                            busy === 'audio'
                                ? audioProgressText || t('voice_studio.generating_audio')
                                : audioUrl
                                  ? t('voice_studio.regenerate_audio')
                                  : t('voice_studio.generate_audio')
                        }}
                    </button>
                </div>

                <div class="rounded-xl border border-slate-800 bg-slate-950/60 p-4">
                    <div class="mb-2 flex items-center justify-between text-xs">
                        <span class="font-bold text-slate-200">{{ t('voice_studio.output_title') }}</span>
                        <span v-if="audioDurationMs > 0" class="text-emerald-300">
                            {{ t('voice_studio.actual_duration', { time: formatDurationMs(audioDurationMs) }) }}
                        </span>
                    </div>

                    <div v-if="audioUrl" class="space-y-3">
                        <audio :src="audioUrl" controls class="w-full" />
                        <div class="grid gap-2 sm:grid-cols-2">
                            <button
                                type="button"
                                :disabled="busy === 'download'"
                                class="flex items-center justify-center gap-2 rounded-xl bg-emerald-500 px-4 py-2.5 text-xs font-bold text-slate-950 hover:bg-emerald-400 disabled:opacity-50"
                                @click="handleDownloadWav"
                            >
                                {{ busy === 'download' ? t('voice_studio.downloading') : t('voice_studio.download_wav') }}
                            </button>
                            <button
                                type="button"
                                :disabled="busy !== null"
                                class="flex items-center justify-center gap-2 rounded-xl border border-amber-400/50 bg-amber-400/15 px-4 py-2.5 text-xs font-bold text-amber-300 hover:bg-amber-400/25 disabled:opacity-50"
                                @click="handleSendToVisualizer"
                            >
                                {{ busy === 'visualizer' ? t('app.loading') : t('voice_studio.send_to_visualizer') }}
                            </button>
                        </div>
                    </div>
                    <p v-else class="rounded-lg border border-dashed border-slate-800 p-6 text-center text-xs text-slate-500">
                        {{ t('voice_studio.output_empty') }}
                    </p>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
