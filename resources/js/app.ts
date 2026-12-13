import '../css/app.css';
import { createApp, h, type DefineComponent } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import { createPinia } from 'pinia';
import { i18n } from '@/lib/i18n';
import { usePwaStore } from '@/stores/pwa';

const appName = import.meta.env.VITE_APP_NAME || 'Studio Produksi';

createInertiaApp({
    title: (title) => (title ? `${title} — ${appName}` : appName),
    resolve: async (name) => {
        const pages = import.meta.glob<DefineComponent>('./Pages/**/*.vue');
        const loader = pages[`./Pages/${name}.vue`];
        if (!loader) {
            throw new Error(`Inertia page not found: ${name}`);
        }
        return (await loader()) as DefineComponent;
    },
    setup({ el, App, props, plugin }) {
        const pinia = createPinia();
        const app = createApp({ render: () => h(App, props) });
        app.use(plugin);
        app.use(pinia);
        app.use(i18n);

        usePwaStore(pinia).initListeners();

        if ('serviceWorker' in navigator) {
            const isLocalHost = ['localhost', '127.0.0.1'].includes(window.location.hostname);
            if (isLocalHost) {
                navigator.serviceWorker.getRegistrations().then((regs) => {
                    for (const reg of regs) {
                        void reg.unregister();
                    }
                });
            } else if (import.meta.env.PROD) {
                window.addEventListener('load', () => {
                    navigator.serviceWorker.register('/sw.js').catch(() => {
                        // Service worker registration is progressive enhancement.
                    });
                });
            }
        }

        app.mount(el);
    },
    progress: {
        color: '#f59e0b',
    },
});
