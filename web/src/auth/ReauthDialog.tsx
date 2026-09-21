import { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import type { ReauthState } from './useReauth';
import { useBodyScrollLock } from '../ui/useBodyScrollLock';

interface Props {
  reauth: ReauthState;
}

/**
 * Modal pytający o hasło przed operacją wysokiego ryzyka.
 * Styl jak ConfirmDialog — klasy crm-* (widoczne na jasnym motywie CRM).
 */
export function ReauthDialog({ reauth }: Props) {
  const { dialogState, onSubmit, onCancel } = reauth;
  const [password, setPassword] = useState('');
  const inputRef = useRef<HTMLInputElement>(null);
  const cancelRef = useRef<HTMLButtonElement>(null);
  useBodyScrollLock(!!dialogState);

  useEffect(() => {
    if (dialogState) {
      setPassword('');
      setTimeout(() => inputRef.current?.focus(), 50);
    }
  }, [dialogState]);

  useEffect(() => {
    if (!dialogState) return;
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onCancel();
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [dialogState, onCancel]);

  if (!dialogState) return null;

  const { prompt, loading, error } = dialogState;

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    if (password.trim()) {
      void onSubmit(password);
    }
  };

  return createPortal(
    <div
      className="crm-confirm-overlay fixed inset-0 z-[9999] flex items-center justify-center p-4"
      role="dialog"
      aria-modal="true"
      aria-labelledby="reauth-title"
    >
      <div className="fixed inset-0 bg-slate-900/50 backdrop-blur-sm" aria-hidden="true" onClick={onCancel} />

      <div className="crm-confirm-dialog relative z-10 w-full max-w-md overflow-hidden rounded-2xl border border-slate-200 p-6 shadow-2xl">
        <div className="crm-popup-accent" aria-hidden="true" />
        <div className="mb-4 flex items-start gap-3">
          <div
            className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-amber-100 text-amber-700"
            aria-hidden="true"
          >
            <svg className="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}>
              <path
                strokeLinecap="round"
                strokeLinejoin="round"
                d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"
              />
            </svg>
          </div>
          <div>
            <h2 id="reauth-title" className="text-base font-bold text-hub-ink">
              Potwierdzenie tożsamości
            </h2>
            <p className="mt-0.5 text-xs text-slate-500">Wpisz hasło, którym logujesz się do CRM — to nie jest osobne hasło.</p>
          </div>
        </div>

        <p className="mb-4 text-sm leading-relaxed text-slate-600">{prompt}</p>

        <form onSubmit={handleSubmit} noValidate>
          <label className="mb-1.5 block text-sm font-medium text-slate-700" htmlFor="reauth-password">
            Twoje hasło
          </label>
          <input
            ref={inputRef}
            id="reauth-password"
            type="password"
            value={password}
            onChange={(e) => setPassword(e.target.value)}
            autoComplete="current-password"
            spellCheck={false}
            disabled={loading}
            placeholder="Wpisz hasło"
            className={`crm-input ${error ? 'border-red-400 ring-1 ring-red-200' : ''}`}
          />

          {error ? (
            <p className="mt-2 text-sm text-red-600" role="alert">
              {error}
            </p>
          ) : null}

          <div className="mt-5 flex justify-end gap-2">
            <button
              ref={cancelRef}
              type="button"
              onClick={onCancel}
              disabled={loading}
              className="crm-btn-ghost !min-h-10 !px-4 text-sm"
            >
              Anuluj
            </button>
            <button
              type="submit"
              disabled={loading || !password.trim()}
              className="crm-btn-primary !min-h-10 !px-4 text-sm"
            >
              {loading ? 'Weryfikuję…' : 'Potwierdź'}
            </button>
          </div>
        </form>
      </div>
    </div>,
    document.body,
  );
}
