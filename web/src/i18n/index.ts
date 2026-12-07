import i18n from 'i18next';
import { initReactI18next } from 'react-i18next';
import pl from './locales/pl.json';

/**
 * UI copy stays Polish in source (pl.json / Polish strings).
 * English: słownik PL→EN (i18n/en.ts) stosowany w przeglądarce przez autoTranslate.ts.
 */
void i18n.use(initReactI18next).init({
  resources: {
    pl: { translation: pl },
  },
  lng: 'pl',
  fallbackLng: 'pl',
  supportedLngs: ['pl'],
  interpolation: { escapeValue: false },
});

document.documentElement.lang = 'pl';

export default i18n;
