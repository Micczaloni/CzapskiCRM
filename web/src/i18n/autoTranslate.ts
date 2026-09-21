/**
 * Automatic page translation via Google Website Translator (free widget).
 * Source UI stays Polish — EN is machine-translated in the browser, not hand-maintained.
 */

const STORAGE_KEY = 'crm_ui_lang';
const HOST = 'google_translate_element';

export type UiLang = 'pl' | 'en';

declare global {
  interface Window {
    googleTranslateElementInit?: () => void;
    google?: {
      translate: {
        TranslateElement: new (
          opts: {
            pageLanguage: string;
            includedLanguages: string;
            autoDisplay: boolean;
            multilanguagePage?: boolean;
          },
          elementId: string
        ) => void;
      };
    };
  }
}

let loadPromise: Promise<void> | null = null;

export function getUiLang(): UiLang {
  try {
    const v = localStorage.getItem(STORAGE_KEY) || localStorage.getItem('crm_lang');
    if (v === 'en' || (typeof v === 'string' && v.startsWith('en'))) return 'en';
  } catch {
    /* ignore */
  }
  return 'pl';
}

export function rememberUiLang(lang: UiLang): void {
  try {
    localStorage.setItem(STORAGE_KEY, lang);
  } catch {
    /* ignore */
  }
}

function writeGoogTransCookie(value: string): void {
  const host = window.location.hostname;
  const parts = [`googtrans=${value};path=/`];
  document.cookie = parts[0]!;
  if (host && host !== 'localhost') {
    document.cookie = `googtrans=${value};path=/;domain=.${host}`;
  }
}

function clearGoogTransCookie(): void {
  const host = window.location.hostname;
  document.cookie = 'googtrans=;path=/;expires=Thu, 01 Jan 1970 00:00:00 GMT';
  if (host && host !== 'localhost') {
    document.cookie = `googtrans=;path=/;domain=.${host};expires=Thu, 01 Jan 1970 00:00:00 GMT`;
  }
}

function comboSelect(): HTMLSelectElement | null {
  return document.querySelector<HTMLSelectElement>('select.goog-te-combo');
}

function triggerCombo(lang: string): boolean {
  const select = comboSelect();
  if (!select) return false;
  select.value = lang;
  select.dispatchEvent(new Event('change'));
  return true;
}

export function ensureGoogleTranslateHost(): void {
  if (document.getElementById(HOST)) return;
  const el = document.createElement('div');
  el.id = HOST;
  el.setAttribute('aria-hidden', 'true');
  el.style.cssText = 'position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden;';
  document.body.appendChild(el);
}

export function loadGoogleTranslate(): Promise<void> {
  if (typeof window === 'undefined') return Promise.resolve();
  if (window.google?.translate?.TranslateElement && comboSelect()) {
    return Promise.resolve();
  }
  if (loadPromise) return loadPromise;

  ensureGoogleTranslateHost();

  loadPromise = new Promise((resolve) => {
    window.googleTranslateElementInit = () => {
      try {
        if (window.google?.translate?.TranslateElement) {
          new window.google.translate.TranslateElement(
            {
              pageLanguage: 'pl',
              includedLanguages: 'en,pl',
              autoDisplay: false,
              multilanguagePage: true,
            },
            HOST
          );
        }
      } catch {
        /* ignore init errors */
      }
      resolve();
    };

    if (document.getElementById('crm-google-translate-script')) {
      if (window.google?.translate?.TranslateElement) {
        window.googleTranslateElementInit();
      }
      return;
    }

    const script = document.createElement('script');
    script.id = 'crm-google-translate-script';
    script.src = 'https://translate.google.com/translate_a/element.js?cb=googleTranslateElementInit';
    script.async = true;
    script.onerror = () => resolve();
    document.body.appendChild(script);
  });

  return loadPromise;
}

/** Apply machine translation. Polish = original DOM; English = Google Translate. */
export async function applyUiLanguage(lang: UiLang): Promise<void> {
  rememberUiLang(lang);
  document.documentElement.lang = lang === 'en' ? 'en' : 'pl';

  if (lang === 'pl') {
    clearGoogTransCookie();
    writeGoogTransCookie('/pl/pl');
    if (!triggerCombo('pl') && document.querySelector('html.translated-ltr, html.translated-rtl, .goog-te-banner-frame')) {
      window.location.reload();
      return;
    }
    // If still translated frames linger, hard reset is safest
    if (document.documentElement.classList.contains('translated-ltr')) {
      clearGoogTransCookie();
      window.location.reload();
    }
    return;
  }

  writeGoogTransCookie('/pl/en');
  await loadGoogleTranslate();

  // Widget combo may appear a tick later
  const tryEn = () => {
    if (triggerCombo('en')) return true;
    return false;
  };

  if (tryEn()) return;

  await new Promise((r) => setTimeout(r, 400));
  if (tryEn()) return;

  await new Promise((r) => setTimeout(r, 800));
  if (!tryEn()) {
    // Cookie set — reload so Google picks it up
    window.location.reload();
  }
}

/** Call once on app boot (after body exists). */
export function bootAutoTranslate(): void {
  const lang = getUiLang();
  document.documentElement.lang = lang === 'en' ? 'en' : 'pl';
  if (lang === 'en') {
    writeGoogTransCookie('/pl/en');
    void loadGoogleTranslate().then(() => {
      setTimeout(() => {
        if (!triggerCombo('en')) {
          /* cookie + reload already preferred on first visit */
        }
      }, 500);
    });
  } else {
    clearGoogTransCookie();
  }
}
