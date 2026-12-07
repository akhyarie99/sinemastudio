<script setup lang="ts">
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useAuthStore } from '@/stores/auth';
import type { AnnouncementItem } from '@/types/studio';

const props = defineProps<{
    open: boolean;
    announcement: AnnouncementItem | null;
}>();

const emit = defineEmits<{
    close: [];
    cta: [action: string];
}>();

const { t } = useI18n();
const authStore = useAuthStore();
const saving = ref(false);

const bodySegments = computed(() => {
    const text = props.announcement?.body_md ?? '';
    return text.split(/(\*\*[^*]+\*\*)/g).map((part) => {
        if (part.startsWith('**') && part.endsWith('**') && part.length > 4) {
            return { bold: true, text: part.slice(2, -2) };
        }
        return { bold: false, text: part };
    });
});

async function dismissForever(): Promise<void> {
    if (!props.announcement) {
        emit('close');
        return;
    }
    saving.value = true;
    try {
        await authStore.dismissAnnouncement(props.announcement.version);
    } finally {
        saving.value = false;
        emit('close');
    }
}

function triggerCta(): void {
    if (props.announcement?.cta?.action) {
        emit('cta', props.announcement.cta.action);
    }
    emit('close');
}
</script>

<template>
    <div
        v-if="open"
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 p-4 backdrop-blur-sm"
        role="dialog"
        aria-modal="true"
        @keydown.esc="emit('close')"
    >
        <div class="w-full max-w-lg rounded-2xl border border-slate-800 bg-slate-900 p-6 shadow-2xl">
            <div class="flex items-center justify-between border-b border-slate-800 pb-3">
                <h2 class="text-base font-bold text-amber-400">{{ t('announcement.title') }}</h2>
                <button
                    type="button"
                    class="rounded-lg border border-slate-700 px-2.5 py-1 text-xs text-slate-300 hover:bg-slate-800"
                    @click="emit('close')"
                >
                    {{ t('app.close') }}
                </button>
            </div>

            <div v-if="announcement" class="mt-4 space-y-3">
                <h3 class="text-lg font-semibold text-slate-100">{{ announcement.title }}</h3>
                <div class="whitespace-pre-line text-sm leading-relaxed text-slate-300">
                    <template v-for="(seg, idx) in bodySegments" :key="idx">
                        <strong v-if="seg.bold" class="font-semibold text-amber-300">{{ seg.text }}</strong>
                        <span v-else>{{ seg.text }}</span>
                    </template>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-3 pt-4">
                    <button
                        v-if="announcement.cta?.label"
                        type="button"
                        class="rounded-lg bg-amber-400 px-4 py-2 text-xs font-semibold text-slate-950 hover:bg-amber-300"
                        @click="triggerCta"
                    >
                        {{ announcement.cta.label }}
                    </button>
                    <button
                        type="button"
                        :disabled="saving"
                        class="ml-auto rounded-lg border border-slate-700 px-3 py-2 text-xs text-slate-200 hover:bg-slate-800 disabled:opacity-50"
                        @click="dismissForever"
                    >
                        {{ t('announcement.dismiss') }}
                    </button>
                </div>
            </div>
            <p v-else class="mt-4 text-sm text-slate-400">{{ t('announcement.empty') }}</p>
        </div>
    </div>
</template>
