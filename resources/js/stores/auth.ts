import { defineStore } from 'pinia';
import { ref } from 'vue';
import { api } from '@/lib/api';
import { i18n } from '@/lib/i18n';
import type { AuthUser } from '@/types/studio';

export const useAuthStore = defineStore('auth', () => {
    const user = ref<AuthUser | null>(null);

    function syncFromInertia(inertiaUser: AuthUser | null): void {
        user.value = inertiaUser;
        if (inertiaUser && (inertiaUser.locale === 'id' || inertiaUser.locale === 'en')) {
            i18n.global.locale.value = inertiaUser.locale;
        }
    }

    function updateKeyCounts(counts: { gemini: number; cloudflare: number; max: number }): void {
        if (user.value) {
            user.value = {
                ...user.value,
                key_counts: counts,
            };
        }
    }

    function updateBalance(balance: number): void {
        if (user.value) {
            user.value = {
                ...user.value,
                credit_balance: balance,
            };
        }
    }

    function updatePhoneWa(phoneWa: string, name?: string): void {
        if (user.value) {
            user.value = {
                ...user.value,
                phone_wa: phoneWa,
                ...(name ? { name } : {}),
            };
        }
    }

    async function setLocale(locale: 'id' | 'en'): Promise<void> {
        i18n.global.locale.value = locale;
        if (user.value) {
            user.value = { ...user.value, locale };
            await api.updateLocale(locale);
        }
    }

    async function dismissAnnouncement(version: number): Promise<void> {
        const res = await api.dismissAnnouncement(version);
        if (user.value) {
            user.value = {
                ...user.value,
                preferences: {
                    ...user.value.preferences,
                    dismissed_announcement_version: res.dismissed_announcement_version,
                },
            };
        }
    }

    return {
        user,
        syncFromInertia,
        updateKeyCounts,
        updateBalance,
        updatePhoneWa,
        setLocale,
        dismissAnnouncement,
    };
});
