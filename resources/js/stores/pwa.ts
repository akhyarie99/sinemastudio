import { defineStore } from 'pinia';
import { computed, ref } from 'vue';

export interface BeforeInstallPromptEvent extends Event {
    prompt(): Promise<void>;
    userChoice: Promise<{ outcome: 'accepted' | 'dismissed'; platform: string }>;
}

export const usePwaStore = defineStore('pwa', () => {
    const deferredPrompt = ref<BeforeInstallPromptEvent | null>(null);
    const isInstalled = ref(false);
    const showInstallGuide = ref(false);

    const isIos = computed(() => {
        if (typeof navigator === 'undefined') {
            return false;
        }
        return /iPad|iPhone|iPod/.test(navigator.userAgent);
    });

    function initListeners(): void {
        if (typeof window === 'undefined') {
            return;
        }
        if (window.matchMedia('(display-mode: standalone)').matches) {
            isInstalled.value = true;
        }
        window.addEventListener('beforeinstallprompt', (e: Event) => {
            e.preventDefault();
            deferredPrompt.value = e as BeforeInstallPromptEvent;
        });
        window.addEventListener('appinstalled', () => {
            isInstalled.value = true;
            deferredPrompt.value = null;
        });
    }

    async function triggerInstall(): Promise<void> {
        if (deferredPrompt.value) {
            await deferredPrompt.value.prompt();
            const choice = await deferredPrompt.value.userChoice;
            if (choice.outcome === 'accepted') {
                isInstalled.value = true;
            }
            deferredPrompt.value = null;
            return;
        }
        showInstallGuide.value = true;
    }

    return {
        deferredPrompt,
        isInstalled,
        showInstallGuide,
        isIos,
        initListeners,
        triggerInstall,
    };
});
