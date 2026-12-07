<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { getMotionRenderer } from '@/render/motion/renderers';
import {
    DEFAULT_KINETIC_CONFIG,
    DEFAULT_STICKMAN_CONFIG,
    type MotionPlanData,
    type MotionScene,
} from '@/render/motion/renderers/types';

const props = withDefaults(
    defineProps<{
        renderer: string;
        animateOnHover?: boolean;
    }>(),
    {
        animateOnHover: true,
    },
);

const canvasRef = ref<HTMLCanvasElement | null>(null);
const hovering = ref(false);
let rafId: number | null = null;
let startMs = 0;

function buildSampleData(renderer: string): { scene: MotionScene; plan: MotionPlanData } {
    const presets: Record<
        string,
        {
            preset: string;
            title: string;
            subtitle: string;
            palette: { bg: string; accent: string; ink: string };
            actors: MotionScene['actors'];
            objects: MotionScene['objects'];
        }
    > = {
        stickman: {
            preset: 'kantor',
            title: 'IDE CERDAS',
            subtitle: 'Tips Fokus & Finansial Harian',
            palette: { bg: '#FFF7E8', accent: '#F59E0B', ink: '#1B1B1B' },
            actors: [
                { id: 'a1', type: 'stickman', variant: 'dewasa', pos: [0.34, 0.78], scale: 1.0, expression: 'senang', action: 'menunjuk', props: ['laptop'] },
                { id: 'a2', type: 'stickman', variant: 'wanita', pos: [0.68, 0.78], scale: 0.96, expression: 'kaget', action: 'berpikir', props: ['kopi'] },
            ],
            objects: [
                { type: 'lampu_ide', pos: [0.5, 0.34] },
                { type: 'grafik', pos: [0.78, 0.44] },
            ],
        },
        stickman_prehistoric: {
            preset: 'gua_purba',
            title: 'ZAMAN BATU',
            subtitle: 'Kisah Manusia Purba & Mamut',
            palette: { bg: '#E7D3B0', accent: '#C2410C', ink: '#291D12' },
            actors: [
                { id: 'a1', type: 'stickman', variant: 'purba', pos: [0.34, 0.78], scale: 1.0, expression: 'serius', action: 'berjalan', props: ['tombak'] },
                { id: 'a2', type: 'stickman', variant: 'anak_purba', pos: [0.66, 0.78], scale: 0.9, expression: 'senang', action: 'melambai', props: ['obor'] },
            ],
            objects: [
                { type: 'api_unggun', pos: [0.5, 0.78] },
                { type: 'mamut', pos: [0.8, 0.68] },
            ],
        },
        flat: {
            preset: 'taman',
            title: 'CERITA HARIAN',
            subtitle: 'Ilustrasi Pastel Rapi & Hangat',
            palette: { bg: '#EFF6FF', accent: '#3B82F6', ink: '#1E293B' },
            actors: [
                { id: 'a1', type: 'cartoon', variant: 'dewasa', pos: [0.36, 0.78], scale: 1.0, expression: 'senang', action: 'melambai', props: ['tas'] },
                { id: 'a2', type: 'cartoon', variant: 'wanita', pos: [0.65, 0.78], scale: 0.96, expression: 'senang', action: 'berjalan', props: ['buku'] },
            ],
            objects: [
                { type: 'pohon', pos: [0.16, 0.76] },
                { type: 'awan', pos: [0.72, 0.2] },
            ],
        },
        whiteboard: {
            preset: 'papan_tulis',
            title: '3 LANGKAH MUDAH',
            subtitle: 'Sketsa Papan Edukasi Visual',
            palette: { bg: '#F8FAFC', accent: '#EF4444', ink: '#1E3A8A' },
            actors: [
                { id: 'a1', type: 'sketch', variant: 'dewasa', pos: [0.3, 0.78], scale: 1.0, expression: 'serius', action: 'menunjuk', props: ['mikrofon'] },
            ],
            objects: [
                { type: 'grafik', pos: [0.66, 0.56] },
                { type: 'lampu_ide', pos: [0.74, 0.28] },
            ],
        },
        papercut: {
            preset: 'hutan',
            title: 'DIORAMA KERTAS',
            subtitle: 'Potongan Karton Stop-Motion',
            palette: { bg: '#FEF3C7', accent: '#D97706', ink: '#451A03' },
            actors: [
                { id: 'a1', type: 'papercut', variant: 'anak', pos: [0.38, 0.78], scale: 1.0, expression: 'senang', action: 'berjalan', props: ['topi_biru'] },
                { id: 'a2', type: 'papercut', variant: 'dewasa', pos: [0.66, 0.78], scale: 1.0, expression: 'serius', action: 'melambai', props: [] },
            ],
            objects: [
                { type: 'pohon', pos: [0.18, 0.75] },
                { type: 'awan', pos: [0.78, 0.22] },
            ],
        },
        map: {
            preset: 'peta_perkamen',
            title: 'EKSPEDISI SEJARAH',
            subtitle: 'Rute Kerajaan Nusantara 1350 M',
            palette: { bg: '#F5E6C8', accent: '#B45309', ink: '#451A03' },
            actors: [],
            objects: [],
        },
        kinetic: {
            preset: 'studio_minimal',
            title: 'WAKTU ADALAH KUNCI',
            subtitle: 'Fokus Menulis Konten Terbaik',
            palette: { bg: '#060A14', accent: '#F59E0B', ink: '#F8FAFC' },
            actors: [],
            objects: [],
        },
        roblox_blocky: {
            preset: 'jalan_kota',
            title: 'PETUALANGAN BALOK',
            subtitle: 'Kisah Seru Avatar Kubus 3D',
            palette: { bg: '#DBEAFE', accent: '#2563EB', ink: '#0F172A' },
            actors: [
                { id: 'a1', type: 'roblox', variant: 'dewasa', pos: [0.36, 0.78], scale: 1.0, expression: 'senang', action: 'berlari', props: ['topi_biru'] },
                { id: 'a2', type: 'roblox', variant: 'anak', pos: [0.66, 0.78], scale: 0.92, expression: 'kaget', action: 'melambai', props: ['laptop'] },
            ],
            objects: [{ type: 'gedung', pos: [0.82, 0.65] }],
        },
        muslim_flat: {
            preset: 'taman',
            title: 'NASEHAT PENYEJUK HATI',
            subtitle: 'Hikmah Sabar & Syukur Setiap Hari',
            palette: { bg: '#ECFDF5', accent: '#059669', ink: '#064E3B' },
            actors: [
                { id: 'a1', type: 'muslim', variant: 'dewasa', pos: [0.36, 0.78], scale: 1.0, expression: 'datar', action: 'berdiri', props: ['buku'] },
                { id: 'a2', type: 'muslim', variant: 'wanita', pos: [0.65, 0.78], scale: 0.96, expression: 'datar', action: 'berdiri', props: [] },
            ],
            objects: [
                { type: 'pohon', pos: [0.16, 0.76] },
                { type: 'lampu_ide', pos: [0.5, 0.34] },
            ],
        },
        dark_silhouette: {
            preset: 'langit_malam',
            title: 'KENDALIKAN PIKIRAN',
            subtitle: 'Rahasia Stoikisme & Psikologi Tenang',
            palette: { bg: '#090D16', accent: '#F59E0B', ink: '#F8FAFC' },
            actors: [
                { id: 'a1', type: 'silhouette', variant: 'dewasa', pos: [0.46, 0.78], scale: 1.05, expression: 'serius', action: 'berpikir', props: ['jam'] },
            ],
            objects: [{ type: 'lampu_ide', pos: [0.68, 0.42] }],
        },
        chibi_2d: {
            preset: 'kelas',
            title: 'FAKTA UNIK DUNIA!',
            subtitle: 'Kenapa Langit Berwarna Biru?',
            palette: { bg: '#FDF2F8', accent: '#EC4899', ink: '#3B0764' },
            actors: [
                { id: 'a1', type: 'chibi', variant: 'anak', pos: [0.38, 0.78], scale: 1.05, expression: 'senang', action: 'melambai', props: ['buku'] },
                { id: 'a2', type: 'chibi', variant: 'wanita', pos: [0.66, 0.78], scale: 1.0, expression: 'kaget', action: 'menunjuk', props: ['kacamata'] },
            ],
            objects: [{ type: 'lampu_ide', pos: [0.52, 0.3] }],
        },
    };

    const chosen = presets[renderer] ?? presets.stickman;

    const scene: MotionScene = {
        id: `preview-${renderer}`,
        start_ms: 0,
        duration_ms: 5000,
        title_big: chosen.title,
        title_small: '',
        narration: chosen.subtitle,
        subtitle: chosen.subtitle,
        background: { preset: chosen.preset, variant: 1 },
        actors: chosen.actors,
        objects: chosen.objects,
        camera: { move: 'zoom_in_pelan' },
        transition_in: 'none',
    };

    const plan: MotionPlanData = {
        version: 1,
        style: renderer,
        orientation: '16:9',
        fps: 24,
        palette: chosen.palette,
        scenes: [scene],
        kinetic: { ...DEFAULT_KINETIC_CONFIG, theme: 'cinema_amber' },
        stickman: { ...DEFAULT_STICKMAN_CONFIG, theme: renderer === 'stickman_prehistoric' ? 'prehistoric_cave' : 'warm_comic' },
    };

    return { scene, plan };
}

function drawAt(tSec: number): void {
    const canvas = canvasRef.value;
    if (!canvas) return;
    const ctx = canvas.getContext('2d');
    if (!ctx) return;

    const { scene, plan } = buildSampleData(props.renderer);
    const drawFn = getMotionRenderer(props.renderer);
    ctx.clearRect(0, 0, canvas.width, canvas.height);
    drawFn(ctx, tSec, scene, plan, canvas.width, canvas.height);
}

function startHoverLoop(): void {
    if (!props.animateOnHover || hovering.value) return;
    hovering.value = true;
    startMs = performance.now();
    const tick = (now: number) => {
        if (!hovering.value) return;
        const elapsed = ((now - startMs) / 1000) % 4.5;
        drawAt(0.8 + elapsed);
        rafId = window.requestAnimationFrame(tick);
    };
    rafId = window.requestAnimationFrame(tick);
}

function stopHoverLoop(): void {
    hovering.value = false;
    if (rafId !== null) {
        window.cancelAnimationFrame(rafId);
        rafId = null;
    }
    drawAt(1.85);
}

onMounted(() => {
    drawAt(1.85);
});

watch(
    () => props.renderer,
    () => {
        drawAt(1.85);
    },
);

onBeforeUnmount(() => {
    if (rafId !== null) {
        window.cancelAnimationFrame(rafId);
    }
});
</script>

<template>
    <div
        class="relative aspect-video w-full overflow-hidden rounded-xl border border-slate-800 bg-slate-950"
        @mouseenter="startHoverLoop"
        @mouseleave="stopHoverLoop"
    >
        <canvas ref="canvasRef" width="640" height="360" class="block h-full w-full object-cover" />
        <span
            v-if="animateOnHover"
            class="pointer-events-none absolute right-2 bottom-2 rounded-md border border-slate-700/80 bg-slate-950/75 px-1.5 py-0.5 text-[10px] font-medium text-slate-200 backdrop-blur"
        >
            {{ hovering ? '▶ Animasi Aktif' : '▶ Arahkan kursor' }}
        </span>
    </div>
</template>
