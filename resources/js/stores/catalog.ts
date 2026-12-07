import { defineStore } from 'pinia';
import { ref } from 'vue';
import { api } from '@/lib/api';
import type { CatalogResponse } from '@/types/studio';

export const useCatalogStore = defineStore('catalog', () => {
    const catalog = ref<CatalogResponse | null>(null);
    const loading = ref(false);

    async function ensureLoaded(): Promise<void> {
        if (catalog.value !== null || loading.value) {
            return;
        }
        loading.value = true;
        try {
            catalog.value = await api.getCatalog();
        } finally {
            loading.value = false;
        }
    }

    return {
        catalog,
        loading,
        ensureLoaded,
    };
});
