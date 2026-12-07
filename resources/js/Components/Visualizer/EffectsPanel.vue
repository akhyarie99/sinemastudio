<script setup lang="ts">
import { EFFECT_DEFINITIONS, type VisualizerSettings } from '@/render/visualizer/types';

const props = defineProps<{
    settings: VisualizerSettings;
}>();

const basicEffects = EFFECT_DEFINITIONS.filter((d) => d.group === 'basic');
const extraEffects = EFFECT_DEFINITIONS.filter((d) => d.group === 'extra');
const trackerEffects = EFFECT_DEFINITIONS.filter((d) => d.group === 'tracker');

function turnAllOff(): void {
    for (const slot of props.settings.fx) {
        slot.on = false;
    }
}

function randomizeFour(): void {
    const picked = new Set(
        [...Array(EFFECT_DEFINITIONS.length).keys()].sort(() => Math.random() - 0.5).slice(0, 4),
    );
    props.settings.fx.forEach((slot, idx) => {
        slot.on = picked.has(idx);
    });
}
</script>

<template>
    <div class="space-y-4">
        <div class="grid gap-3 rounded-xl border border-slate-800 bg-slate-950/60 p-3">
            <label class="block text-xs text-slate-300">
                <span class="mb-1 flex justify-between">
                    <span>Intensitas semua efek</span>
                    <span class="text-amber-300">{{ settings.fxi }}%</span>
                </span>
                <input v-model.number="settings.fxi" type="range" min="0" max="200" class="w-full accent-amber-400" />
            </label>

            <label class="block text-xs text-slate-300">
                <span class="mb-1 block">Titik pusat efek</span>
                <select
                    v-model="settings.fxctr"
                    class="w-full rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-xs text-slate-100"
                >
                    <option value="objek">Ikuti objek terang di latar (otomatis)</option>
                    <option value="tengah">Tengah layar</option>
                </select>
            </label>

            <div class="flex flex-wrap gap-2">
                <button
                    type="button"
                    class="rounded-lg border border-slate-700 px-3 py-1.5 text-xs font-semibold text-slate-200 hover:border-amber-400"
                    @click="turnAllOff"
                >
                    Matikan semua
                </button>
                <button
                    type="button"
                    class="rounded-lg border border-amber-400/40 bg-amber-400/15 px-3 py-1.5 text-xs font-semibold text-amber-300 hover:bg-amber-400/25"
                    @click="randomizeFour"
                >
                    Acak 4 efek
                </button>
            </div>
        </div>

        <div
            v-for="group in [
                { title: 'Efek Dasar', items: basicEffects },
                { title: 'Efek Tambahan', items: extraEffects },
                { title: '★ Pelacak Objek Terang (Bass/Mid/Treble)', items: trackerEffects },
            ]"
            :key="group.title"
            class="space-y-2"
        >
            <h4 class="text-xs font-bold text-amber-300">{{ group.title }}</h4>
            <div
                v-for="def in group.items"
                :key="def.id"
                class="grid grid-cols-[minmax(0,1fr)_34px_34px] items-center gap-1.5 rounded-xl border p-2.5 transition"
                :class="
                    settings.fx[def.id]?.on
                        ? 'border-amber-400/50 bg-amber-400/10'
                        : 'border-slate-800 bg-slate-950/60'
                "
            >
                <label class="col-span-3 flex cursor-pointer items-center gap-2 text-xs font-semibold text-slate-200">
                    <input v-model="settings.fx[def.id].on" type="checkbox" class="accent-amber-400" />
                    <span>{{ def.label }}</span>
                </label>
                <select
                    v-model="settings.fx[def.id].mode"
                    class="rounded-lg border border-slate-700 bg-slate-900 px-2 py-1 text-[11px] text-slate-200"
                >
                    <option v-if="def.supportsAsli" value="asli">Warna asli video</option>
                    <option value="spektrum">Ikut spektrum</option>
                    <option value="solid">Satu warna</option>
                    <option value="duo">Dua warna</option>
                    <option value="rainbow">Pelangi</option>
                </select>
                <input
                    v-model="settings.fx[def.id].c1"
                    type="color"
                    :disabled="settings.fx[def.id].mode !== 'solid' && settings.fx[def.id].mode !== 'duo'"
                    class="h-7 w-8 cursor-pointer rounded border border-slate-700 bg-slate-900 p-0.5 disabled:opacity-30"
                />
                <input
                    v-model="settings.fx[def.id].c2"
                    type="color"
                    :disabled="settings.fx[def.id].mode !== 'duo'"
                    class="h-7 w-8 cursor-pointer rounded border border-slate-700 bg-slate-900 p-0.5 disabled:opacity-30"
                />
            </div>
        </div>
    </div>
</template>
