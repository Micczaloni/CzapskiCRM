import { FormEvent, useEffect, useState } from 'react';
import { createPortal } from 'react-dom';
import { api } from '../api/client';
import { fillAnkietaFormFromDeal, formToPayload } from './ankieta-client';
import { Alert } from '../ui/status';
import { useBodyScrollLock } from '../ui/useBodyScrollLock';

type Props = {
  dealId: number;
  onClose: () => void;
  onSaved: () => void;
};

export function AnkietaModal({ dealId, onClose, onSaved }: Props) {
  const [html, setHtml] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  useBodyScrollLock(true);

  useEffect(() => {
    void (async () => {
      const [formRes, fieldsRes] = await Promise.all([
        fetch('/assets/ankieta/form.html', { credentials: 'same-origin' }),
        api<{ ok: boolean; fields: Record<string, unknown> }>(`/api/deals/${dealId}/ankieta`),
      ]);
      if (!formRes.ok) {
        throw new Error('Nie udało się wczytać szablonu ankiety');
      }
      const markup = await formRes.text();
      setHtml(markup);
      requestAnimationFrame(() => {
        const form = document.getElementById('spa-ankieta-form') as HTMLFormElement | null;
        if (form) fillAnkietaFormFromDeal(form, fieldsRes.fields || {});
      });
    })().catch((e: Error) => setError(e.message));
  }, [dealId]);

  async function onSubmit(e: FormEvent) {
    e.preventDefault();
    const form = e.target as HTMLFormElement;
    setBusy(true);
    try {
      await api(`/api/deals/${dealId}/ankieta`, {
        method: 'POST',
        body: JSON.stringify(formToPayload(form)),
      });
      onSaved();
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Błąd zapisu ankiety');
    } finally {
      setBusy(false);
    }
  }

  return createPortal(
    <div
      className="deal-modal-overlay is-open"
      role="presentation"
      onClick={(e) => {
        if (e.target === e.currentTarget) onClose();
      }}
    >
      <div
        className="deal-modal-dialog"
        role="dialog"
        aria-modal="true"
        aria-labelledby="ankieta-modal-title"
        onClick={(e) => e.stopPropagation()}
      >
        <div className="deal-modal-header">
          <h3 id="ankieta-modal-title" className="deal-modal-title">
            Ankieta techniczna cz.2
          </h3>
          <button type="button" className="crm-btn-ghost !min-h-10 !px-3 text-sm" onClick={onClose}>
            Zamknij
          </button>
        </div>
        <div className="deal-modal-body">
          {error ? <Alert>{error}</Alert> : null}
          <form id="spa-ankieta-form" className="space-y-4" onSubmit={(e) => void onSubmit(e)}>
            <div dangerouslySetInnerHTML={{ __html: html }} />
            <div className="deal-info-actions">
              <button className="crm-btn-primary !min-h-11" type="submit" disabled={busy || !html}>
                {busy ? 'Zapis…' : 'Zapisz ankietę'}
              </button>
            </div>
          </form>
        </div>
      </div>
    </div>,
    document.body
  );
}
