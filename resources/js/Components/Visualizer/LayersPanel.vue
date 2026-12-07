<script setup lang="ts">
import { computed, ref } from 'vue';
import { clamp, formatClockTime, parseTimeInput } from '@/render/visualizer/lyrics';
import { trimImageTransparentMargins } from '@/render/visualizer/renderer';
import { LOGO_ANIMATIONS, type DragTarget, type ImageLayer } from '@/render/visualizer/types';

const props = defineProps<{
    layers: ImageLayer[];
    selectedIdx: number;
    currentTimeSec: number;
    durationSec: number;
    canvasWidth: number;
    canvasHeight: number;
    dragTarget: DragTarget;
}>();

const emit = defineEmits<{
    (e: 'update:layers', val: ImageLayer[]): void;
    (e: 'update:selectedIdx', val: number): void;
    (e: 'update:dragTarget', val: DragTarget): void;
    (e: 'seek', timeSec: number): void;
    (e: 'status', msg: string): void;
}>();

const timelineTrackRefs = ref<HTMLElement[]>([]);

const safeDur = computed(() => (Number.isFinite(props.durationSec) && props.durationSec > 0 ? props.durationSec : 180));
const playheadPct = computed(() => `${clamp((props.currentTimeSec / safeDur.value) * 100, 0, 100)}%`);
const isDragActive = computed({
    get: () => props.dragTarget === 'image_layer',
    set: (val: boolean) => emit('update:dragTarget', val ? 'image_layer' : 'none'),
});

async function handleFileSelect(event: Event): Promise<void> {
    const input = event.target as HTMLInputElement;
    const files = [...(input.files ?? [])];
    input.value = '';
    if (!files.length) return;

    const next = [...props.layers];
    for (const file of files) {
        try {
            const src = await new Promise<string>((resolve, reject) => {
                const reader = new FileReader();
                reader.onload = () => resolve(String(reader.result));
                reader.onerror = () => reject(reader.error);
                reader.readAsDataURL(file);
            });
            const img = new Image();
            img.src = src;
            next.push({
                id: `${Date.now()}_${Math.random().toString(36).slice(2, 7)}`,
                n: file.name,
                src,
                img,
                x: 50,
                y: 50,
                w: 30,
                op: 100,
                rot: 0,
                fd: 0.5,
                t0: 0,
                t1: null,
                z: 'mid',
                on: true,
                cl: 0,
                cr: 0,
                ct: 0,
                cb: 0,
                an: 'off',
                as: 100,
                ak: 50,
            });
        } catch {
            emit('status', `Gagal membaca file ${file.name}`);
        }
    }

    emit('update:layers', next);
    emit('update:selectedIdx', next.length - 1);
    emit('update:dragTarget', 'image_layer');
    emit('status', `Layer gambar: ${next.length} track. Geser atau ubah ukuran langsung di kanvas pratinjau.`);
}

function moveLayer(from: number, to: number): void {
    const clampedTo = clamp(to, 0, props.layers.length - 1);
    if (from === clampedTo) return;
    const next = [...props.layers];
    const [item] = next.splice(from, 1);
    next.splice(clampedTo, 0, item);
    emit('update:layers', next);
    emit('update:selectedIdx', clampedTo);
}

function removeLayer(idx: number): void {
    const removed = props.layers[idx];
    const next = props.layers.filter((_, i) => i !== idx);
    emit('update:layers', next);
    emit('update:selectedIdx', Math.min(props.selectedIdx, next.length - 1));
    if (removed) emit('status', `Layer dihapus: ${removed.n}`);
}

function duplicateLayer(idx: number): void {
    const srcLayer = props.layers[idx];
    if (!srcLayer) return;
    const img = new Image();
    img.src = srcLayer.src;
    const copy: ImageLayer = {
        ...srcLayer,
        id: `${Date.now()}_${Math.random().toString(36).slice(2, 7)}`,
        img,
    };
    const next = [...props.layers];
    next.splice(idx + 1, 0, copy);
    emit('update:layers', next);
    emit('update:selectedIdx', idx + 1);
}

function handleAutoTrim(l: ImageLayer): void {
    if (!l.img) return;
    const trimmed = trimImageTransparentMargins(l.img);
    if (!trimmed) {
        emit('status', 'Gambar tidak memiliki tepi transparan atau belum selesai dimuat.');
        return;
    }
    l.cl = trimmed.cl;
    l.cr = trimmed.cr;
    l.ct = trimmed.ct;
    l.cb = trimmed.cb;
    emit('status', 'Bagian transparan di sekeliling gambar berhasil dipotong otomatis.');
}

function fixCrop(l: ImageLayer, key: 'cl' | 'cr' | 'ct' | 'cb'): void {
    if (key === 'cl' || key === 'cr') {
        if (l.cl + l.cr > 97) l[key] = 97 - (key === 'cl' ? l.cr : l.cl);
    } else if (l.ct + l.cb > 97) {
        l[key] = 97 - (key === 'ct' ? l.cb : l.ct);
    }
}

function onTimelineBarDown(ev: PointerEvent, idx: number, trackEl: HTMLElement): void {
    ev.preventDefault();
    ev.stopPropagation();
    emit('update:selectedIdx', idx);
    const l = props.layers[idx];
    if (!l) return;

    const bar = ev.currentTarget as HTMLElement;
    const rect = bar.getBoundingClientRect();
    const tw = trackEl.getBoundingClientRect().width || 1;
    const ox = ev.clientX - rect.left;
    const mode = ox < 8 ? 'start' : ox > rect.width - 8 ? 'end' : 'move';
    const x0 = ev.clientX;
    const D = safeDur.value;
    const s0 = l.t0;
    const e0 = Math.min(D, l.t1 ?? D);

    bar.setPointerCapture(ev.pointerId);
    const onMove = (e2: PointerEvent) => {
        const dt = ((e2.clientX - x0) / tw) * D;
        if (mode === 'start') {
            l.t0 = clamp(s0 + dt, 0, Math.max(0, e0 - 0.2));
        } else if (mode === 'end') {
            const val = clamp(e0 + dt, s0 + 0.2, D);
            l.t1 = val >= D - 0.05 ? null : val;
        } else {
            const len = e0 - s0;
            const ns = clamp(s0 + dt, 0, Math.max(0, D - len));
            l.t0 = ns;
            l.t1 = ns + len >= D - 0.05 ? null : ns + len;
        }
    };
    const onUp = () => {
        bar.removeEventListener('pointermove', onMove);
        bar.removeEventListener('pointerup', onUp);
        bar.removeEventListener('pointercancel', onUp);
    };
    bar.addEventListener('pointermove', onMove);
    bar.addEventListener('pointerup', onUp);
    bar.addEventListener('pointercancel', onUp);
}
</script>

<template>
    <div class="space-y-4">
        <div class="space-y-2 rounded-xl border border-slate-800 bg-slate-950/60 p-3">
            <label class="block text-xs font-semibold text-slate-200">
                <span class="mb-1.5 block">Tambah layer gambar / PNG transparan (multi-track)</span>
                <input
                    type="file"
                    accept="image/*"
                    multiple
                    class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-xs text-slate-200"
                    @change="handleFileSelect"
                />
            </label>
            <label class="flex cursor-pointer items-center gap-2 text-xs text-slate-300">
                <input v-model="isDragActive" type="checkbox" class="accent-amber-400" />
                <span>Atur posisi, ukuran, &amp; crop di kanvas preview (kotak merah muda)</span>
            </label>
        </div>

        <!-- Visual Track Timeline -->
        <div v-if="layers.length > 0" class="space-y-1.5 rounded-xl border border-slate-800 bg-slate-950/60 p-3">
            <h4 class="text-xs font-bold text-amber-300">Timeline Layer (Tarik balok untuk geser waktu)</h4>
            <div
                v-for="idx in [...layers.keys()].reverse()"
                :key="layers[idx].id"
                class="grid grid-cols-[54px_minmax(0,1fr)] items-center gap-2 text-[11px]"
            >
                <span class="text-slate-400">Track {{ idx + 1 }}</span>
                <div
                    ref="timelineTrackRefs"
                    class="relative h-7 cursor-pointer overflow-hidden rounded border border-slate-700 bg-slate-900"
                    @pointerdown="(ev) => ev.target === ev.currentTarget && emit('seek', clamp((ev.offsetX / Math.max(1, (ev.currentTarget as HTMLElement).clientWidth)) * safeDur, 0, safeDur))"
                >
                    <div
                        class="absolute top-0.5 bottom-0.5 flex cursor-grab items-center gap-1 overflow-hidden rounded border px-1.5 text-[10px] select-none"
                        :class="[
                            idx === selectedIdx
                                ? 'border-pink-400 bg-pink-500/30 text-pink-100'
                                : 'border-amber-400/50 bg-amber-400/20 text-slate-200',
                            !layers[idx].on ? 'opacity-40' : '',
                        ]"
                        :style="{
                            left: `${clamp((layers[idx].t0 / safeDur) * 100, 0, 100)}%`,
                            width: `${Math.max(2, ((Math.min(safeDur, layers[idx].t1 ?? safeDur) - layers[idx].t0) / safeDur) * 100)}%`,
                        }"
                        @pointerdown="(ev) => onTimelineBarDown(ev, idx, (ev.currentTarget as HTMLElement).parentElement!)"
                    >
                        <img :src="layers[idx].src" class="pointer-events-none h-4 w-auto rounded-sm" alt="" />
                        <span class="pointer-events-none truncate">{{ layers[idx].n }}</span>
                    </div>
                    <i class="pointer-events-none absolute top-0 bottom-0 w-0.5 bg-amber-300" :style="{ left: playheadPct }" />
                </div>
            </div>
        </div>

        <p v-if="layers.length === 0" class="rounded-xl border border-dashed border-slate-800 p-6 text-center text-xs text-slate-500">
            Belum ada layer gambar. Pilih file PNG/JPG di atas untuk menambah track overlay.
        </p>

        <!-- Layer Cards -->
        <div
            v-for="(l, idx) in layers"
            :key="l.id"
            class="space-y-2.5 rounded-xl border p-3"
            :class="idx === selectedIdx ? 'border-pink-400/70 bg-pink-500/5' : 'border-slate-800 bg-slate-950/60'"
            @pointerdown="emit('update:selectedIdx', idx)"
        >
            <div class="flex items-center gap-2">
                <span class="text-sm font-extrabold text-pink-300">#{{ idx + 1 }}</span>
                <img :src="l.src" class="h-9 w-14 rounded bg-black object-contain" alt="" />
                <span class="min-w-0 flex-1 truncate text-xs font-medium text-slate-200">{{ l.n }}</span>
                <label class="flex items-center gap-1 text-xs text-slate-300">
                    <input v-model="l.on" type="checkbox" class="accent-amber-400" />
                    <span>Tampil</span>
                </label>
            </div>

            <div class="flex flex-wrap items-center gap-1.5 text-[11px]">
                <span class="text-slate-400">Mulai</span>
                <input
                    :value="formatClockTime(l.t0)"
                    type="text"
                    class="w-20 rounded border border-slate-700 bg-slate-900 px-1.5 py-1 text-center font-mono text-slate-100"
                    @change="(e) => {
                        const v = parseTimeInput((e.target as HTMLInputElement).value);
                        if (v !== null) {
                            l.t0 = Math.max(0, v);
                            if (l.t1 !== null && l.t1 <= l.t0) l.t1 = l.t0 + 1;
                        }
                    }"
                />
                <button
                    type="button"
                    class="rounded border border-slate-700 px-2 py-1 text-slate-200 hover:border-amber-400"
                    title="Mulai di posisi waktu saat ini"
                    @click="l.t0 = currentTimeSec; if (l.t1 !== null && l.t1 <= l.t0) l.t1 = null;"
                >
                    ⏱
                </button>
                <span class="text-slate-400">Selesai</span>
                <input
                    :value="l.t1 === null ? '' : formatClockTime(l.t1)"
                    type="text"
                    placeholder="akhir"
                    class="w-20 rounded border border-slate-700 bg-slate-900 px-1.5 py-1 text-center font-mono text-slate-100"
                    @change="(e) => {
                        const rawVal = (e.target as HTMLInputElement).value.trim();
                        if (!rawVal) l.t1 = null;
                        else {
                            const v = parseTimeInput(rawVal);
                            if (v !== null) l.t1 = Math.max(l.t0 + 0.1, v);
                        }
                    }"
                />
                <button
                    type="button"
                    class="rounded border border-slate-700 px-2 py-1 text-slate-200 hover:border-amber-400"
                    @click="() => { if (currentTimeSec > l.t0 + 0.05) l.t1 = currentTimeSec; }"
                >
                    ⏱
                </button>
                <button
                    type="button"
                    class="rounded border border-slate-700 px-2 py-1 text-slate-200 hover:border-amber-400"
                    @click="l.t0 = 0; l.t1 = null;"
                >
                    Full
                </button>
            </div>

            <div class="grid grid-cols-2 gap-x-3 gap-y-1.5 text-[11px] text-slate-300">
                <label>
                    <span class="flex justify-between"><span>Posisi X</span><span>{{ Math.round(l.x * 10) / 10 }}%</span></span>
                    <input v-model.number="l.x" type="range" min="-20" max="120" step="0.1" class="w-full accent-amber-400" />
                </label>
                <label>
                    <span class="flex justify-between"><span>Posisi Y</span><span>{{ Math.round(l.y * 10) / 10 }}%</span></span>
                    <input v-model.number="l.y" type="range" min="-20" max="120" step="0.1" class="w-full accent-amber-400" />
                </label>
                <label>
                    <span class="flex justify-between"><span>Lebar</span><span>{{ Math.round(l.w * 10) / 10 }}%</span></span>
                    <input v-model.number="l.w" type="range" min="2" max="250" step="0.1" class="w-full accent-amber-400" />
                </label>
                <label>
                    <span class="flex justify-between"><span>Opasitas</span><span>{{ Math.round(l.op) }}%</span></span>
                    <input v-model.number="l.op" type="range" min="0" max="100" class="w-full accent-amber-400" />
                </label>
                <label>
                    <span class="flex justify-between"><span>Putar</span><span>{{ Math.round(l.rot) }}°</span></span>
                    <input v-model.number="l.rot" type="range" min="-180" max="180" class="w-full accent-amber-400" />
                </label>
                <label>
                    <span class="flex justify-between"><span>Fade</span><span>{{ l.fd }} dtk</span></span>
                    <input v-model.number="l.fd" type="range" min="0" max="3" step="0.1" class="w-full accent-amber-400" />
                </label>
                <label>
                    <span class="flex justify-between"><span>Potong Kiri</span><span>{{ Math.round(l.cl * 10) / 10 }}%</span></span>
                    <input v-model.number="l.cl" type="range" min="0" max="97" step="0.1" class="w-full accent-amber-400" @input="fixCrop(l, 'cl')" />
                </label>
                <label>
                    <span class="flex justify-between"><span>Potong Kanan</span><span>{{ Math.round(l.cr * 10) / 10 }}%</span></span>
                    <input v-model.number="l.cr" type="range" min="0" max="97" step="0.1" class="w-full accent-amber-400" @input="fixCrop(l, 'cr')" />
                </label>
                <label>
                    <span class="flex justify-between"><span>Potong Atas</span><span>{{ Math.round(l.ct * 10) / 10 }}%</span></span>
                    <input v-model.number="l.ct" type="range" min="0" max="97" step="0.1" class="w-full accent-amber-400" @input="fixCrop(l, 'ct')" />
                </label>
                <label>
                    <span class="flex justify-between"><span>Potong Bawah</span><span>{{ Math.round(l.cb * 10) / 10 }}%</span></span>
                    <input v-model.number="l.cb" type="range" min="0" max="97" step="0.1" class="w-full accent-amber-400" @input="fixCrop(l, 'cb')" />
                </label>
            </div>

            <div class="flex flex-wrap gap-1.5 text-[11px]">
                <select v-model="l.z" class="rounded border border-slate-700 bg-slate-900 px-2 py-1 text-slate-200">
                    <option value="bg">Di atas latar (bawah efek/spektrum)</option>
                    <option value="mid">Di atas spektrum (bawah lirik)</option>
                    <option value="top">Paling depan (di atas lirik)</option>
                </select>
                <select v-model="l.an" class="rounded border border-slate-700 bg-slate-900 px-2 py-1 text-slate-200">
                    <option v-for="[v, label] in LOGO_ANIMATIONS" :key="v" :value="v">Animasi: {{ label }}</option>
                </select>
                <button type="button" :disabled="idx === layers.length - 1" class="rounded border border-slate-700 px-2 py-1 text-slate-200 disabled:opacity-40" @click="moveLayer(idx, idx + 1)">▲</button>
                <button type="button" :disabled="idx === 0" class="rounded border border-slate-700 px-2 py-1 text-slate-200 disabled:opacity-40" @click="moveLayer(idx, idx - 1)">▼</button>
                <button type="button" class="rounded border border-slate-700 px-2 py-1 text-slate-200" @click="handleAutoTrim(l)">✂ Trim PNG</button>
                <button type="button" class="rounded border border-slate-700 px-2 py-1 text-slate-200" @click="l.cl = l.cr = l.ct = l.cb = 0">Reset Crop</button>
                <button
                    type="button"
                    class="rounded border border-slate-700 px-2 py-1 text-slate-200"
                    @click="l.x = 50; l.y = 50; l.rot = 0; l.w = Math.max(100, (100 * canvasHeight * (l.img?.naturalWidth || 1)) / Math.max(1, canvasWidth * (l.img?.naturalHeight || 1)));"
                >
                    Full Layar
                </button>
                <button type="button" class="rounded border border-slate-700 px-2 py-1 text-slate-200" @click="duplicateLayer(idx)">Duplikat</button>
                <button type="button" class="rounded border border-rose-500/40 px-2 py-1 text-rose-300" @click="removeLayer(idx)">✕ Hapus</button>
            </div>
        </div>
    </div>
</template>
