import axios, { AxiosError } from 'axios';
import type {
    ApiKeyItem,
    ApiKeyProviderName,
    CatalogResponse,
    CreditLedgerItem,
} from '@/types/studio';

const http = axios.create({
    headers: {
        'X-Requested-With': 'XMLHttpRequest',
        Accept: 'application/json',
    },
    withCredentials: true,
});

export interface ApiErrorPayload {
    message: string;
    code?: string;
    retryable?: boolean;
}

export function extractApiError(error: unknown): ApiErrorPayload {
    if (error instanceof AxiosError && error.response?.data) {
        const data = error.response.data as Partial<ApiErrorPayload>;
        if (typeof data.message === 'string' && data.message.length > 0) {
            return {
                message: data.message,
                code: data.code,
                retryable: data.retryable,
            };
        }
    }

    return {
        message: 'Terjadi gangguan koneksi. Silakan coba lagi.',
        retryable: true,
    };
}

export const api = {
    async getCatalog(): Promise<CatalogResponse> {
        const { data } = await http.get<CatalogResponse>('/api/catalog');
        return data;
    },

    async getCredits(): Promise<{ credit_balance: number; ledger: CreditLedgerItem[] }> {
        const { data } = await http.get<{ credit_balance: number; ledger: CreditLedgerItem[] }>('/api/credits');
        return data;
    },

    async getKeys(provider: ApiKeyProviderName): Promise<{
        keys: ApiKeyItem[];
        counts: { gemini: number; cloudflare: number; max: number };
    }> {
        const { data } = await http.get(`/api/keys/${provider}`);
        return data;
    },

    async testKey(provider: ApiKeyProviderName, payload: Record<string, unknown>): Promise<{
        message: string;
        key?: ApiKeyItem;
    }> {
        const { data } = await http.post(`/api/keys/${provider}/test`, payload);
        return data;
    },

    async saveKey(provider: ApiKeyProviderName, payload: Record<string, unknown>): Promise<{
        message: string;
        key: ApiKeyItem;
        counts: { gemini: number; cloudflare: number; max: number };
    }> {
        const { data } = await http.post(`/api/keys/${provider}`, payload);
        return data;
    },

    async deleteKey(provider: ApiKeyProviderName, keyId: number): Promise<{
        message: string;
        counts: { gemini: number; cloudflare: number; max: number };
    }> {
        const { data } = await http.delete(`/api/keys/${provider}/${keyId}`);
        return data;
    },

    async dismissAnnouncement(version: number): Promise<{ dismissed_announcement_version: number }> {
        const { data } = await http.post('/api/preferences/dismiss-announcement', { version });
        return data;
    },

    async updateLocale(locale: 'id' | 'en'): Promise<{ locale: 'id' | 'en' }> {
        const { data } = await http.patch('/api/preferences/locale', { locale });
        return data;
    },
};
