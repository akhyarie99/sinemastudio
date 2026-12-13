<script setup lang="ts">
import { onMounted, ref, watch } from 'vue';

const props = defineProps<{
    open: boolean;
}>();

const emit = defineEmits<{
    (e: 'close'): void;
}>();

const extensionDetected = ref(false);

function detectExtension(): void {
    if (typeof document !== 'undefined' && document.documentElement?.dataset?.sinemaFlowExt) {
        extensionDetected.value = true;
        return;
    }
    if (typeof window !== 'undefined') {
        window.postMessage({ source: 'sinema-studio', type: 'PING_EXTENSION' }, '*');
    }
}

onMounted(() => {
    window.addEventListener('message', (event) => {
        if (event.data?.source === 'sinema-flow-companion' && event.data?.type === 'PONG_EXTENSION') {
            extensionDetected.value = true;
        }
    });
    detectExtension();
});

watch(
    () => props.open,
    (isOpen) => {
        if (isOpen) {
            detectExtension();
        }
    },
);
</script>

<template>
    <div
        v-if="open"
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 p-4 backdrop-blur-sm"
        role="dialog"
        aria-modal="true"
        @click.self="emit('close')"
    >
        <div class="w-full max-w-lg rounded-2xl border border-slate-800 bg-slate-900 p-6 shadow-2xl">
            <div class="flex items-center justify-between border-b border-slate-800 pb-3">
                <div>
                    <h2 class="text-base font-bold text-amber-400">Pasang Chrome Extension — Sinema Flow Companion</h2>
                    <p class="mt-0.5 text-[11px] text-slate-400">
                        v1.2.0 — Otomasi 1-klik antrian JSON, Auto-Generate, Auto-Upscale 1080p/2K/4K &amp; Direct-to-Google-Drive (0 MB VPS).
                    </p>
                </div>
                <button
                    type="button"
                    class="rounded-lg border border-slate-700 px-2.5 py-1 text-xs text-slate-300 hover:bg-slate-800"
                    @click="emit('close')"
                >
                    Tutup
                </button>
            </div>

            <div class="mt-4 space-y-4 text-xs">
                <div
                    class="flex flex-wrap items-center justify-between gap-2 rounded-xl border px-3.5 py-2.5"
                    :class="
                        extensionDetected
                            ? 'border-emerald-500/40 bg-emerald-500/10 text-emerald-300'
                            : 'border-amber-400/30 bg-amber-400/10 text-amber-200'
                    "
                >
                    <span class="font-semibold">
                        {{
                            extensionDetected
                                ? '✓ Extension Sinema Flow Companion sudah aktif di browser ini!'
                                : 'Status: Extension belum terdeteksi di tab ini.'
                        }}
                    </span>
                    <button
                        type="button"
                        class="rounded-md border border-slate-700 bg-slate-950 px-2 py-1 text-[11px] text-slate-300 hover:bg-slate-800"
                        @click="detectExtension"
                    >
                        Cek Ulang
                    </button>
                </div>

                <div class="flex flex-wrap gap-2">
                    <a
                        href="/extensions/sinema-flow-companion.zip"
                        download="sinema-flow-companion.zip"
                        class="inline-flex flex-1 items-center justify-center gap-2 rounded-xl bg-amber-400 px-4 py-2.5 font-bold text-slate-950 hover:bg-amber-300"
                    >
                        ⬇ Download Paket Extension (.ZIP)
                    </a>
                    <a
                        href="https://labs.google/fx/tools/flow"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="inline-flex items-center justify-center rounded-xl border border-slate-700 bg-slate-950 px-4 py-2.5 font-semibold text-slate-200 hover:bg-slate-800"
                    >
                        Buka Google Flow ↗
                    </a>
                </div>

                <div class="rounded-xl border border-slate-800 bg-slate-950/70 p-4">
                    <h3 class="mb-2 font-bold text-slate-200">Cara Pasang di Google Chrome (4 Langkah Mudah):</h3>
                    <ol class="list-inside list-decimal space-y-1.5 text-slate-300">
                        <li>Klik tombol <strong>Download Paket Extension (.ZIP)</strong> di atas lalu <strong>Ekstrak</strong> menjadi folder <code>sinema-flow-companion</code>.</li>
                        <li>Buka tab baru Chrome dan ketik <code>chrome://extensions</code> pada kolom alamat.</li>
                        <li>Aktifkan saklar <strong>Developer mode / Mode Pengembang</strong> di pojok kanan atas.</li>
                        <li>Klik <strong>Load unpacked / Muat yang belum dibuka kemasannya</strong> dan pilih folder <code>sinema-flow-companion</code>. Setelah itu refresh halaman Studio Produksi ini.</li>
                    </ol>
                </div>
            </div>
        </div>
    </div>
</template>
