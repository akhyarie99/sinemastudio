import { defineStore } from 'pinia';
import { ref } from 'vue';
import { api, extractApiError } from '@/lib/api';
import { useAuthStore } from '@/stores/auth';
import type { CreditLedgerItem } from '@/types/studio';

export const useCreditsStore = defineStore('credits', () => {
    const ledger = ref<CreditLedgerItem[]>([]);
    const loading = ref(false);
    const error = ref<string | null>(null);

    async function fetchCredits(): Promise<void> {
        loading.value = true;
        error.value = null;
        try {
            const data = await api.getCredits();
            ledger.value = data.ledger;
            useAuthStore().updateBalance(data.credit_balance);
        } catch (err) {
            error.value = extractApiError(err).message;
        } finally {
            loading.value = false;
        }
    }

    return {
        ledger,
        loading,
        error,
        fetchCredits,
    };
});
