import { createI18n } from 'vue-i18n';
import id from '@/lang/id.json';
import en from '@/lang/en.json';

export const i18n = createI18n({
    legacy: false,
    locale: 'id',
    fallbackLocale: 'id',
    messages: {
        id,
        en,
    },
});
