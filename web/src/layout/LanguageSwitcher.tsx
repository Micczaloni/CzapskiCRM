import { useEffect, useState } from 'react';
import { applyUiLanguage, bootAutoTranslate, getUiLang, type UiLang } from '../i18n/autoTranslate';

export function LanguageSwitcher({ className = '' }: { className?: string }) {
  const [lng, setLng] = useState<UiLang>(() => getUiLang());
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    bootAutoTranslate();
  }, []);

  async function setLang(next: UiLang) {
    if (next === lng || busy) return;
    setBusy(true);
    setLng(next);
    try {
      await applyUiLanguage(next);
    } finally {
      setBusy(false);
    }
  }

  return (
    <div
      className={`crm-lang-switch notranslate inline-flex items-center rounded-lg border border-slate-200/80 bg-white/70 p-0.5 text-xs font-semibold shadow-sm backdrop-blur-md ${className}`}
      role="group"
      aria-label="Language / Język"
      translate="no"
    >
      <button
        type="button"
        className={`rounded-md px-2.5 py-1 transition ${lng === 'pl' ? 'bg-hub text-white shadow-sm' : 'text-slate-600 hover:text-hub-ink'}`}
        aria-pressed={lng === 'pl'}
        disabled={busy}
        onClick={() => void setLang('pl')}
      >
        PL
      </button>
      <button
        type="button"
        className={`rounded-md px-2.5 py-1 transition ${lng === 'en' ? 'bg-hub text-white shadow-sm' : 'text-slate-600 hover:text-hub-ink'}`}
        aria-pressed={lng === 'en'}
        disabled={busy}
        onClick={() => void setLang('en')}
      >
        EN
      </button>
    </div>
  );
}
