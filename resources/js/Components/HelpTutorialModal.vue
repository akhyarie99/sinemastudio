<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useCatalogStore } from '@/stores/catalog';

const props = defineProps<{
    open: boolean;
    tutorialVideoUrl?: string;
}>();

const emit = defineEmits<{
    close: [];
}>();

const { t } = useI18n();
const catalogStore = useCatalogStore();

const activeTopic = ref('all');
const openIds = ref<number[]>([]);

const topics = ['all', 'fitur', 'apikey', 'kredit', 'akun', 'teknis'];

const filteredFaqs = computed(() => {
    const all = catalogStore.catalog?.faqs ?? [];
    if (activeTopic.value === 'all') {
        return all;
    }
    return all.filter((f) => f.topic === activeTopic.value);
});

function toggle(id: number): void {
    if (openIds.value.includes(id)) {
        openIds.value = openIds.value.filter((x) => x !== id);
    } else {
        openIds.value = [...openIds.value, id];
    }
}

function expandAll(): void {
    openIds.value = filteredFaqs.value.map((f) => f.id);
}

function collapseAll(): void {
    openIds.value = [];
}

watch(
    () => props.open,
    (isOpen) => {
        if (isOpen) {
            catalogStore.ensureLoaded();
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
        @keydown.esc="emit('close')"
    >
        <div class="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-2xl border border-slate-800 bg-slate-900 p-6 shadow-2xl">
            <div class="flex items-center justify-between border-b border-slate-800 pb-3">
                <h2 class="text-lg font-bold text-amber-400">{{ t('help.title') }}</h2>
                <button
                    type="button"
                    class="rounded-lg border border-slate-700 px-3 py-1 text-xs text-slate-300 hover:bg-slate-800"
                    @click="emit('close')"
                >
                    {{ t('app.close') }}
                </button>
            </div>

            <div class="mt-4 flex flex-wrap items-center justify-between gap-2">
                <div class="flex flex-wrap gap-1.5">
                    <button
                        v-for="topic in topics"
                        :key="topic"
                        type="button"
                        class="rounded-full px-3 py-1 text-xs font-medium"
                        :class="activeTopic === topic ? 'bg-amber-400 text-slate-950' : 'border border-slate-700 text-slate-300 hover:bg-slate-800'"
                        @click="activeTopic = topic"
                    >
                        {{ t(`help.topic_${topic}`) }}
                    </button>
                </div>
                <div class="flex gap-2">
                    <button type="button" class="text-xs text-amber-300 hover:underline" @click="expandAll">
                        {{ t('help.expand_all') }}
                    </button>
                    <button type="button" class="text-xs text-slate-400 hover:underline" @click="collapseAll">
                        {{ t('help.collapse_all') }}
                    </button>
                </div>
            </div>

            <div v-if="tutorialVideoUrl" class="mt-3">
                <a
                    :href="tutorialVideoUrl"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="inline-flex rounded-lg bg-amber-400/15 px-3 py-1.5 text-xs font-medium text-amber-300 hover:bg-amber-400/25"
                >
                    {{ t('help.open_video') }}
                </a>
            </div>

            <div v-if="catalogStore.loading" class="mt-4 text-xs text-slate-400">{{ t('app.loading') }}</div>
            <div v-else class="mt-4 space-y-2">
                <div
                    v-for="faq in filteredFaqs"
                    :key="faq.id"
                    class="rounded-xl border border-slate-800 bg-slate-950/60"
                >
                    <button
                        type="button"
                        class="flex w-full items-center justify-between px-4 py-3 text-left text-xs font-semibold text-slate-100"
                        @click="toggle(faq.id)"
                    >
                        <span>{{ faq.question }}</span>
                        <span class="ml-2 text-slate-400">{{ openIds.includes(faq.id) ? '−' : '+' }}</span>
                    </button>
                    <div v-if="openIds.includes(faq.id)" class="border-t border-slate-800 px-4 py-3 text-xs leading-relaxed text-slate-300">
                        {{ faq.answer_md }}
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
