import { FormEvent, useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { Link } from 'react-router-dom';
import { api, getCsrf, isReauthRequired } from '../api/client';
import { useAuth } from '../auth/AuthProvider';
import { useReauthConfirm } from '../auth/ReauthProvider';
import { DealChecklist } from './DealChecklist';
import { DealTimelinePanel, isOverdue, toDatetimeLocal, type ActivityFeedItem } from './DealTimeline';
import type { DealComment, DealDetailResponse, DealFile, EditableField } from '../types';
import { Alert, Loading, OkMsg } from '../ui/status';
import { ConfirmDialog } from '../ui/ConfirmDialog';
import { Select } from '../ui/Select';
import { useBodyScrollLock } from '../ui/useBodyScrollLock';
import { formatDateTime } from '../ui/formatDate';

type Tab = 'info' | 'edit' | 'check' | 'comments' | 'files' | 'more';

type Props = {
  dealId: number;
  pipeline: string;
  initialTab?: Tab;
  onClose: () => void;
  onChanged: () => void;
};

export function DealDrawer({ dealId, pipeline, initialTab = 'info', onClose, onChanged }: Props) {
  const [tab, setTab] = useState<Tab>(initialTab);
  const [detail, setDetail] = useState<DealDetailResponse | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [savedMsg, setSavedMsg] = useState<string | null>(null);
  // DRW-05: dirty-check — czy formularz edycji ma niezapisane zmiany
  const [editDirty, setEditDirty] = useState(false);
  const [pendingTab, setPendingTab] = useState<Tab | null>(null);
  const [historyTick, setHistoryTick] = useState(0);
  const bumpHistory = () => setHistoryTick((t) => t + 1);
  const loadRef = useRef(0);

  async function load() {
    const seq = ++loadRef.current;
    setError(null);
    const data = await api<DealDetailResponse>(
      `/api/deals/${dealId}?pipeline=${encodeURIComponent(pipeline)}`
    );
    if (seq !== loadRef.current) return;
    setDetail(data);
  }

  useEffect(() => {
    setTab(initialTab);
    setSavedMsg(null);
    setDetail(null);
    void load().catch((e: Error) => setError(e.message));
  }, [dealId, pipeline, initialTab]);

  useEffect(() => {
    if (tab === 'check' && pipeline !== 'czyste-powietrze') {
      setTab('info');
    }
  }, [tab, pipeline]);

  const dialogRef = useRef<HTMLDivElement>(null);

  useBodyScrollLock(true);

  useEffect(() => {
    // AC01: focus trap — Tab/Shift+Tab cycling within dialog
    const FOCUSABLE = 'a[href],button:not([disabled]),input:not([disabled]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])';
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') { onClose(); return; }
      if (e.key !== 'Tab') return;
      const dialog = dialogRef.current;
      if (!dialog) return;
      const focusable = Array.from(dialog.querySelectorAll<HTMLElement>(FOCUSABLE)).filter((el) => !el.closest('[hidden]'));
      if (focusable.length === 0) return;
      const first = focusable[0]!;
      const last = focusable[focusable.length - 1]!;
      if (e.shiftKey) {
        if (document.activeElement === first) { e.preventDefault(); last.focus(); }
      } else {
        if (document.activeElement === last) { e.preventDefault(); first.focus(); }
      }
    };
    window.addEventListener('keydown', onKey);
    return () => {
      window.removeEventListener('keydown', onKey);
    };
  }, [onClose]);

  const title =
    tab === 'edit'
      ? `Edycja leada #${dealId}`
      : detail?.contact?.name
        ? `${detail.contact.name} · #${dealId}`
        : `Lead #${dealId}`;

  function switchTab(next: Tab) {
    if (next === tab) return;
    if (tab === 'edit' && editDirty && next !== 'edit') {
      setPendingTab(next);
    } else {
      if (next !== 'edit') setEditDirty(false);
      setSavedMsg(null);
      setTab(next);
    }
  }

  useEffect(() => {
    if (!savedMsg) return;
    const t = window.setTimeout(() => setSavedMsg(null), 4000);
    return () => window.clearTimeout(t);
  }, [savedMsg]);

  return createPortal(
    <div
      className="deal-modal-overlay is-open"
      role="presentation"
      onClick={(e) => {
        if (e.target === e.currentTarget) onClose();
      }}
    >
      <div
        ref={dialogRef}
        className="deal-modal-dialog"
        role="dialog"
        aria-modal="true"
        aria-labelledby="spa-deal-modal-title"
        onClick={(e) => e.stopPropagation()}
      >
        <div className="deal-modal-header">
          <div className="deal-sheet-handle" aria-hidden="true" />
          <div className="flex min-w-0 flex-1 items-center gap-2">
            <h3 id="spa-deal-modal-title" className="deal-modal-title min-w-0 truncate">
              {title}
            </h3>
            {/* DRW-08: stage pill klikalny — skrót do zakładki Edytuj */}
            {detail?.deal?.stage_label ? (
              <button
                type="button"
                className="deal-stage-pill shrink-0 cursor-pointer hover:opacity-80 transition-opacity"
                title="Kliknij żeby zmienić etap (zakładka Edytuj)"
                onClick={() => switchTab('edit')}
              >
                {detail.deal.stage_label}
              </button>
            ) : null}
          </div>
          <button
            type="button"
            className="deal-modal-close"
            onClick={onClose}
            autoFocus
            aria-label="Zamknij kartę leada"
            title="Zamknij (Esc)"
          >
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" aria-hidden="true">
              <path strokeLinecap="round" d="M6 6l12 12M18 6L6 18" />
            </svg>
          </button>
        </div>

        {/* DR02: role=tablist/tab/aria-selected */}
        <nav
          className="deal-modal-tabs flex gap-1 border-b border-slate-100 px-3 py-2 sm:px-5 sm:py-2.5"
          role="tablist"
          aria-label="Sekcje karty leada"
        >
          {(
            [
              ['info', 'Info'],
              ['edit', 'Edytuj'],
              ...(pipeline === 'czyste-powietrze'
                ? ([['check', 'Checklista']] as const)
                : []),
              ['comments', 'Komentarze'],
              ['files', 'Pliki'],
              ['more', 'Narzędzia'],
            ] as const
          ).map(([id, label]) => (
            <button
              key={id}
              type="button"
              role="tab"
              aria-selected={tab === id}
              aria-controls={`tab-panel-${id}`}
              className={tab === id ? 'deal-tab is-active' : 'deal-tab'}
              onClick={() => switchTab(id)}
            >
              {label}
            </button>
          ))}
        </nav>
        <ConfirmDialog
          open={pendingTab !== null}
          title="Niezapisane zmiany"
          description="Masz niezapisane zmiany w formularzu edycji. Jeśli przejdziesz dalej, zostaną utracone."
          confirmLabel="Odrzuć zmiany"
          cancelLabel="Wróć do edycji"
          danger
          onConfirm={() => {
            setEditDirty(false);
            const next = pendingTab!;
            setPendingTab(null);
            setSavedMsg(null);
            setTab(next);
          }}
          onCancel={() => setPendingTab(null)}
        />

        <div className="deal-modal-body">
          {error || (savedMsg && tab === 'info') ? (
            <div className="deal-modal-alerts">
              {error ? <Alert>{error}</Alert> : null}
              {savedMsg && tab === 'info' ? <OkMsg>{savedMsg}</OkMsg> : null}
            </div>
          ) : null}
          {!detail ? <Loading text="Ładowanie…" /> : null}

          {detail && tab === 'info' ? (
            <InfoTab
              detail={detail}
              onEdit={() => switchTab('edit')}
              onUploaded={async () => {
                await load();
                onChanged();
              }}
              onHistoryBump={bumpHistory}
            />
          ) : null}

          {detail && tab === 'edit' ? (
            <EditTab
              detail={detail}
              busy={busy}
              onDirtyChange={setEditDirty}
              onCancel={() => {
                setEditDirty(false);
                setSavedMsg(null);
                setTab('info');
              }}
              onSave={async (contact, fields) => {
                setBusy(true);
                setSavedMsg(null);
                try {
                  await api(`/api/deals/${dealId}/details`, {
                    method: 'POST',
                    body: JSON.stringify({ contact, fields }),
                  });
                  setEditDirty(false);
                  await load();
                  onChanged();
                  bumpHistory();
                  setSavedMsg('Zapisano zmiany');
                  setTab('info');
                } catch (e) {
                  setError(e instanceof Error ? e.message : 'Błąd zapisu');
                } finally {
                  setBusy(false);
                }
              }}
            />
          ) : null}

          {tab === 'check' ? (
            <DealChecklist
              dealId={dealId}
              onChanged={() => {
                void load();
                onChanged();
              }}
            />
          ) : null}

          {tab === 'comments' ? <CommentsTab dealId={dealId} /> : null}

          {tab === 'files' && detail ? (
            <FilesTab dealId={dealId} files={detail.files ?? []} onUploaded={load} />
          ) : null}

          {detail && tab === 'more' ? (
            <MoreTab
              detail={detail}
              pipeline={pipeline}
              historyTick={historyTick}
              onHistoryBump={bumpHistory}
              onReload={async () => {
                await load();
                onChanged();
              }}
              onDeleted={() => {
                onClose();
                onChanged();
              }}
            />
          ) : null}
        </div>
      </div>
    </div>,
    document.body
  );
}

function InfoTab({
  detail,
  onEdit,
  onUploaded,
  onHistoryBump,
}: {
  detail: DealDetailResponse;
  onEdit: () => void;
  onUploaded: () => Promise<void>;
  onHistoryBump?: () => void;
}) {
  const d = detail.deal;
  const c = detail.contact;
  const files = detail.files ?? [];
  const cap = d.capture;
  const [uploadMsg, setUploadMsg] = useState('');
  const [fileName, setFileName] = useState('Nie wybrano pliku');
  const [uploading, setUploading] = useState(false);
  const [logMsg, setLogMsg] = useState('');
  const [logging, setLogging] = useState(false);
  const [activity, setActivity] = useState<ActivityFeedItem[]>([]);
  const [nextAt, setNextAt] = useState(toDatetimeLocal(d.next_contact_at));
  const [nextMsg, setNextMsg] = useState('');
  const [nextBusy, setNextBusy] = useState(false);

  useEffect(() => {
    setNextAt(toDatetimeLocal(d.next_contact_at));
  }, [d.id, d.next_contact_at]);

  async function reloadActivity() {
    try {
      const r = await api<{ ok: boolean; items?: ActivityFeedItem[] }>(`/api/deals/${d.id}/activity`);
      setActivity(r.items ?? []);
    } catch {
      setActivity([]);
    }
  }

  useEffect(() => {
    void reloadActivity();
  }, [d.id]);
  const utmEntries = Object.entries(cap?.utm || {}).filter(([, v]) => v);
  const phone = c?.phone || '';
  const wa = phone
    ? (() => {
        let digits = phone.replace(/\D+/g, '');
        if (digits.length < 9) return null;
        if (digits.startsWith('00')) digits = digits.slice(2);
        if (digits.length === 9) digits = '48' + digits;
        return `https://wa.me/${digits}`;
      })()
    : null;

  async function logQuick(text: string, kind: 'call' | 'meeting' | 'note' = 'note') {
    setLogging(true);
    setLogMsg('');
    try {
      await api(`/api/deals/${d.id}/comments`, { method: 'POST', body: JSON.stringify({ text }) });
      await api(`/api/deals/${d.id}/timeline`, {
        method: 'POST',
        body: JSON.stringify({ kind, note: text }),
      });
      await reloadActivity();
      setLogMsg(text);
      onHistoryBump?.();
    } catch (err) {
      setLogMsg(err instanceof Error ? err.message : 'Nie zapisano');
    } finally {
      setLogging(false);
    }
  }

  async function saveNextContact(at: string) {
    setNextBusy(true);
    setNextMsg('');
    try {
      const r = await api<{ ok: boolean; next_contact_at?: string | null; message?: string }>(
        `/api/deals/${d.id}/next-contact`,
        { method: 'POST', body: JSON.stringify({ next_contact_at: at }) }
      );
      setNextAt(toDatetimeLocal(r.next_contact_at));
      setNextMsg(r.message || 'Zapisano');
    } catch (err) {
      setNextMsg(err instanceof Error ? err.message : 'Nie zapisano');
    } finally {
      setNextBusy(false);
    }
  }

  async function addTimeline(kind: string, note: string, happenedAt: string) {
    try {
      await api(`/api/deals/${d.id}/timeline`, {
        method: 'POST',
        body: JSON.stringify({ kind, note, happened_at: happenedAt }),
      });
      await reloadActivity();
      onHistoryBump?.();
    } catch (err) {
      setLogMsg(err instanceof Error ? err.message : 'Nie zapisano aktywności');
    }
  }

  async function deleteTimeline(id: number) {
    try {
      await api(`/api/deals/${d.id}/timeline`, {
        method: 'POST',
        body: JSON.stringify({ action: 'delete', id }),
      });
      await reloadActivity();
      onHistoryBump?.();
    } catch (err) {
      setLogMsg(err instanceof Error ? err.message : 'Nie usunięto');
    }
  }

  async function onUpload(e: FormEvent<HTMLFormElement>) {
    e.preventDefault();
    const form = e.currentTarget;
    const fd = new FormData(form);
    fd.set('_csrf', getCsrf());
    setUploading(true);
    setUploadMsg('Wysyłanie…');
    try {
      await api(`/api/deals/${d.id}/files`, { method: 'POST', body: fd });
      setUploadMsg('Dodano załącznik');
      form.reset();
      setFileName('Nie wybrano pliku');
      await onUploaded();
    } catch (err) {
      setUploadMsg(err instanceof Error ? err.message : 'Upload nieudany');
    } finally {
      setUploading(false);
    }
  }

  return (
    <div className="deal-info-view">
      {cap?.www_converted_to ? (
        <div className="mb-3 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-950">
          <p className="font-medium">Lead przekwalifikowany z WWW → {cap.www_converted_to}</p>
          {cap.www_origin_title ? (
            <p className="text-xs text-amber-800/80">Było: {cap.www_origin_title}</p>
          ) : null}
        </div>
      ) : null}
      <div className="deal-info-meta">
        <div className="deal-info-meta-item">
          <span className="deal-info-label">Etap</span>
          <span className="deal-info-value">{d.stage_label}</span>
        </div>
        <div className="deal-info-meta-item">
          <span className="deal-info-label">E-mail partnera</span>
          <span className="deal-info-value deal-info-value--mono">{d.partner_email || '—'}</span>
        </div>
        <div className="deal-info-meta-item">
          <span className="deal-info-label">Utworzono</span>
          <span className="deal-info-value">{formatDateTime(d.date_create)}</span>
        </div>
        <div className="deal-info-meta-item">
          <span className="deal-info-label">Ostatnia zmiana</span>
          <span className="deal-info-value">{formatDateTime(d.date_modify || d.date_create)}</span>
        </div>
      </div>

      <section className="deal-info-section">
        <h4 className="deal-info-section-title">Kontakt</h4>
        {c ? (
          <div className="deal-info-contact">
            <p className="deal-info-contact-name">
              <Link to={`/contacts/${c.id}`}>{c.name}</Link>
            </p>
            <div className="deal-info-contact-meta">
              {c.phone ? <a href={`tel:${c.phone.replace(/[^\d+]/g, '')}`}>{c.phone}</a> : null}
              {c.email ? <a href={`mailto:${c.email}`}>{c.email}</a> : null}
            </div>
            <div className="mt-3 flex flex-wrap gap-2">
              {c.phone ? (
                <a className="crm-btn-primary !min-h-9 !px-3 text-sm" href={`tel:${c.phone.replace(/[^\d+]/g, '')}`}>
                  Zadzwoń
                </a>
              ) : null}
              {wa ? (
                <a className="crm-btn-ghost !min-h-9 !px-3 text-sm" href={wa} target="_blank" rel="noreferrer">
                  WhatsApp
                </a>
              ) : null}
              {c.email ? (
                <a className="crm-btn-ghost !min-h-9 !px-3 text-sm" href={`mailto:${c.email}`}>
                  E-mail
                </a>
              ) : null}
            </div>
            <div className="mt-2 flex flex-wrap gap-2">
              {(
                [
                  ['Telefon — kontakt nawiązany', 'Zadzwoniłem', 'call'],
                  ['Spotkanie umówione / odbyło się', 'Spotkanie', 'meeting'],
                  ['Oferta wysłana', 'Oferta', 'note'],
                ] as const
              ).map(([text, label, kind]) => (
                <button
                  key={label}
                  type="button"
                  className="crm-btn-ghost !min-h-9 !px-3 text-sm inline-flex items-center gap-1.5"
                  disabled={logging}
                  onClick={() => void logQuick(text, kind)}
                >
                  {logging ? (
                    <svg className="animate-spin shrink-0" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" aria-hidden="true">
                      <path strokeLinecap="round" d="M12 3a9 9 0 0 1 9 9" />
                    </svg>
                  ) : null}
                  {label}
                </button>
              ))}
            </div>
            {logMsg ? <p className="mt-2 text-xs font-medium text-green-700">{logMsg}</p> : null}
          </div>
        ) : (
          <p className="deal-info-empty">Brak powiązanego kontaktu</p>
        )}
      </section>

      <section className="deal-info-section">
        <h4 className="deal-info-section-title">Kolejny kontakt</h4>
        <form
          className="flex flex-col gap-2 sm:flex-row sm:items-end"
          onSubmit={(e) => {
            e.preventDefault();
            void saveNextContact(nextAt);
          }}
        >
          <div className="flex flex-1 flex-col gap-0.5">
            <label htmlFor="next-contact-at" className="text-xs font-medium text-slate-500">
              Data i godzina kontaktu
            </label>
            <input
              id="next-contact-at"
              type="datetime-local"
              className={`crm-input !min-h-10 text-sm${isOverdue(d.next_contact_at) || isOverdue(nextAt) ? ' ring-1 ring-red-300' : ''}`}
              value={nextAt}
              onChange={(e) => setNextAt(e.target.value)}
            />
          </div>
          <button className="crm-btn-primary !min-h-10 text-sm" type="submit" disabled={nextBusy}>
            {nextBusy ? 'Zapisuję…' : 'Zapisz'}
          </button>
          {nextAt ? (
            <button
              type="button"
              className="crm-btn-ghost !min-h-10 text-sm"
              disabled={nextBusy}
              onClick={() => void saveNextContact('')}
            >
              Wyczyść
            </button>
          ) : null}
        </form>
        {nextMsg ? <p className="mt-2 text-xs text-slate-500">{nextMsg}</p> : null}
      </section>

      <section className="deal-info-section">
        <DealTimelinePanel
          items={activity}
          busy={logging}
          onAdd={(kind, note, happenedAt) => void addTimeline(kind, note, happenedAt)}
          onDelete={(id) => void deleteTimeline(id)}
        />
      </section>

      {d.adminNote ? <section className="deal-info-note">{d.adminNote}</section> : null}

      {cap?.kind || cap?.source_url || cap?.duplicate || cap?.company_name || cap?.company_nip || cap?.referrer_name ? (
        <section className="deal-info-section">
          <h4 className="deal-info-section-title">Źródło formularza</h4>
          <div className="flex flex-wrap items-center gap-2">
            {cap?.duplicate ? (
              <span className="rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-semibold text-amber-800">
                Możliwy duplikat
                {cap.duplicate_ids && cap.duplicate_ids.length > 0
                  ? ` #${cap.duplicate_ids.slice(0, 4).join(', #')}`
                  : ''}
              </span>
            ) : null}
            {cap?.kind === 'www' ? (
              <span className="rounded-full bg-sky-50 px-2.5 py-0.5 text-xs font-semibold text-sky-800">WWW</span>
            ) : null}
          </div>
          {cap?.source_url ? (
            <p className="mt-2 text-sm">
              <a className="text-hub underline-offset-2 hover:underline" href={cap.source_url} target="_blank" rel="noreferrer">
                {cap.host ? `${cap.host}${cap.path || ''}` : cap.source_url}
              </a>
            </p>
          ) : cap?.host ? (
            <p className="mt-2 text-sm text-slate-600">
              {cap.host}
              {cap.path || ''}
            </p>
          ) : null}
          {(cap?.company_name || cap?.company_nip || cap?.company_industry) ? (
            <dl className="mt-3 space-y-1 text-sm text-slate-700">
              {cap.company_name ? (
                <div className="flex gap-2">
                  <dt className="shrink-0 text-slate-500">Firma</dt>
                  <dd>{cap.company_name}</dd>
                </div>
              ) : null}
              {cap.company_nip ? (
                <div className="flex gap-2">
                  <dt className="shrink-0 text-slate-500">NIP</dt>
                  <dd className="font-mono">{cap.company_nip}</dd>
                </div>
              ) : null}
              {cap.company_industry ? (
                <div className="flex gap-2">
                  <dt className="shrink-0 text-slate-500">Branża</dt>
                  <dd>{cap.company_industry}</dd>
                </div>
              ) : null}
            </dl>
          ) : null}
          {(cap?.referrer_name || cap?.referrer_email) ? (
            <p className="mt-2 text-sm text-slate-700">
              <span className="text-slate-500">Polecił: </span>
              {cap.referrer_name || '—'}
              {cap.referrer_email ? (
                <>
                  {' · '}
                  <a className="text-hub underline-offset-2 hover:underline" href={`mailto:${cap.referrer_email}`}>
                    {cap.referrer_email}
                  </a>
                </>
              ) : null}
            </p>
          ) : null}
          {utmEntries.length > 0 ? (
            <p className="mt-2 flex flex-wrap gap-1.5">
              {utmEntries.map(([k, v]) => (
                <span key={k} className="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-600">
                  {k.replace('utm_', '')}: {v}
                </span>
              ))}
            </p>
          ) : null}
        </section>
      ) : null}

      {d.comments ? (
        <section className="deal-info-section">
          <h4 className="deal-info-section-title">Uwagi</h4>
          <pre className="deal-info-pre">{d.comments}</pre>
        </section>
      ) : null}

      <section className="deal-info-section">
        <h4 className="deal-info-section-title">Pola formularza</h4>
        {d.uf.length > 0 ? (
          <ul className="deal-field-list">
            {d.uf.map((u) => (
              <li
                key={u.label}
                className="deal-field-row flex flex-col gap-1 px-2 py-2.5 sm:flex-row sm:items-start sm:justify-between sm:gap-3"
              >
                <span className="shrink-0 text-sm text-slate-500 sm:max-w-[40%]">{u.label}</span>
                <strong className="min-w-0 break-words font-semibold text-slate-900 sm:max-w-[58%] sm:text-right">
                  {u.value || '—'}
                </strong>
              </li>
            ))}
          </ul>
        ) : (
          <p className="deal-info-empty">Brak wypełnionych pól formularza</p>
        )}
      </section>

      <section className="deal-info-section">
        <h4 className="deal-info-section-title">Załączniki</h4>
        {files.length > 0 ? (
          <ul className="deal-file-grid">
            {files.map((f) => {
              const href = f.downloadUrl || `/api/deals/${d.id}/files/${f.id}`;
              const fname = f.label || f.name || f.original_name || `Plik #${f.id}`;
              const isImage = f.mime_type
                ? f.mime_type.startsWith('image/')
                : /\.(jpe?g|png|gif|webp|heic|heif|avif)$/i.test(fname);
              return (
                <li key={f.id} className="deal-file-item">
                  <a href={href} target="_blank" rel="noreferrer" className="deal-file-link" title={fname}>
                    {isImage ? (
                      <img
                        src={f.thumb_url || href}
                        alt={fname}
                        className="deal-file-thumb"
                        loading="lazy"
                        onError={(e) => {
                          (e.currentTarget as HTMLImageElement).style.display = 'none';
                          const ic = e.currentTarget.nextElementSibling as HTMLElement | null;
                          if (ic) ic.style.display = 'flex';
                        }}
                      />
                    ) : null}
                    <span className="deal-file-icon" style={{ display: isImage ? 'none' : 'flex' }}>
                      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                        <path d="M19.5 14.25v-2.625a3.375 3.375 0 00-3.375-3.375h-1.5A1.125 1.125 0 0113.5 7.125v-1.5a3.375 3.375 0 00-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 00-9-9z" />
                      </svg>
                    </span>
                    <span className="deal-file-name">{fname}</span>
                  </a>
                </li>
              );
            })}
          </ul>
        ) : (
          <p className="deal-info-empty">Brak plików</p>
        )}
        <p className="mt-3">
          <a
            className="crm-btn-ghost !min-h-10 inline-flex items-center text-sm"
            href={`/api/deals/${d.id}/offer.pdf`}
            target="_blank"
            rel="noreferrer"
          >
            Oferta PDF
          </a>
          <Link className="ml-2 text-sm text-hub underline" to={`/deals/${d.pipeline || 'czyste-powietrze'}?deal=${d.id}`}>
            Link do leada
          </Link>
        </p>
      </section>

      <div className="deal-info-upload">
        <p className="deal-info-upload-title">Dodaj zdjęcie z telefonu</p>
        <p className="deal-info-upload-hint">Zrób zdjęcie aparatem albo wybierz plik (JPG, PNG, PDF).</p>
        <form className="deal-file-upload" onSubmit={(e) => void onUpload(e)}>
          <label className="deal-file-field">
            <span className="deal-file-label">Typ zdjęcia</span>
            <Select name="kind" className="crm-input deal-file-select" defaultValue="dach">
              <option value="dach">Dach</option>
              <option value="licznik">Licznik</option>
              <option value="otoczenie">Otoczenie</option>
              <option value="dokument">Dokument</option>
              <option value="inne">Inne</option>
            </Select>
          </label>
          <label className="deal-file-drop">
            <input
              type="file"
              name="file"
              accept="image/*,.heic,.heif,.pdf"
              capture="environment"
              required
              className="deal-file-input"
              onChange={(e) => {
                const n = e.target.files?.[0]?.name || '';
                setFileName(n || 'Nie wybrano pliku');
              }}
            />
            <span className="deal-file-drop-main">Wybierz plik lub zrób zdjęcie</span>
            <span className={`deal-file-drop-name${fileName !== 'Nie wybrano pliku' ? ' has-file' : ''}`}>
              {fileName}
            </span>
          </label>
          <button type="submit" className="crm-btn-primary deal-file-submit" disabled={uploading}>
            {uploading ? 'Wysyłanie…' : 'Wyślij do CRM'}
          </button>
        </form>
        <p className="deal-file-upload-msg" role="status">
          {uploadMsg}
        </p>
      </div>

      <div className="deal-info-actions">
        <button type="button" className="crm-btn-primary !min-h-11" onClick={onEdit}>
          Przejdź do edycji
        </button>
      </div>
    </div>
  );
}

function FieldControl({
  field,
  value,
  onChange,
  disabled,
}: {
  field: EditableField;
  value: string;
  onChange: (v: string) => void;
  disabled?: boolean;
}) {
  if (field.type === 'select' && field.options?.length) {
    return (
      <Select
        className="crm-input !min-h-10 w-full text-sm sm:text-right"
        value={value}
        disabled={disabled}
        onChange={(e) => onChange(e.target.value)}
      >
        {field.options.map((o) => (
          <option key={o.value} value={o.value}>
            {o.label}
          </option>
        ))}
      </Select>
    );
  }
  if (field.type === 'textarea') {
    return (
      <textarea
        className="crm-input w-full text-sm sm:text-right"
        rows={2}
        value={value}
        placeholder={field.placeholder}
        disabled={disabled}
        onChange={(e) => onChange(e.target.value)}
      />
    );
  }
  return (
    <input
      className="crm-input !min-h-10 w-full text-sm sm:text-right"
      type={field.type === 'email' ? 'email' : field.type === 'tel' ? 'tel' : 'text'}
      value={value}
      placeholder={field.placeholder}
      disabled={disabled}
      data-edit-field={field.name}
      onChange={(e) => onChange(e.target.value)}
    />
  );
}

function EditTab({
  detail,
  busy,
  onSave,
  onCancel,
  onDirtyChange,
}: {
  detail: DealDetailResponse;
  busy: boolean;
  onSave: (contact: Record<string, string>, fields: Record<string, string>) => Promise<void>;
  onCancel: () => void;
  onDirtyChange?: (dirty: boolean) => void;
}) {
  const hasContact = !!detail.editable.contact.id;
  const [name, setName] = useState(detail.editable.contact.name);
  const [phone, setPhone] = useState(detail.editable.contact.phone || '');
  const [email, setEmail] = useState(detail.editable.contact.email || '');
  const [fields, setFields] = useState<Record<string, string>>(() => {
    const o: Record<string, string> = {};
    for (const f of detail.editable.fields) o[f.name] = f.value ?? '';
    return o;
  });
  const [nipMsg, setNipMsg] = useState('');
  const [saveMsg, setSaveMsg] = useState('');
  const [saveErr, setSaveErr] = useState('');

  function validateContact(): string | null {
    if (!hasContact) return null;
    const trimmedName = name.trim();
    if (trimmedName.length < 2) return 'Imię i nazwisko musi mieć co najmniej 2 znaki.';
    const trimmedPhone = phone.trim();
    if (!trimmedPhone) return 'Telefon klienta jest wymagany.';
    if (!/^\+?[0-9\s\-]{7,20}$/.test(trimmedPhone) || !/[0-9]{7,}/.test(trimmedPhone)) {
      return 'Podaj prawidłowy numer telefonu (min. 7 cyfr).';
    }
    const trimmedEmail = email.trim();
    if (trimmedEmail && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(trimmedEmail)) {
      return 'Podaj prawidłowy adres e-mail klienta.';
    }
    return null;
  }

  // DRW-05: track dirty state
  function markDirty() { onDirtyChange?.(true); }

  useEffect(() => {
    setName(detail.editable.contact.name);
    setPhone(detail.editable.contact.phone || '');
    setEmail(detail.editable.contact.email || '');
    const o: Record<string, string> = {};
    for (const f of detail.editable.fields) o[f.name] = f.value ?? '';
    setFields(o);
  }, [detail]);

  async function lookupNip() {
    const nip = (fields.COMPANY_NIP || '').replace(/\D+/g, '');
    if (nip.length !== 10) {
      setNipMsg('Podaj 10-cyfrowy NIP');
      return;
    }
    setNipMsg('Szukam…');
    try {
      const u = await api<{
        ok: boolean;
        nip?: string;
        name?: string;
        regon?: string;
        address?: string;
        source?: string;
        error?: string;
      }>(`/api/company/lookup?nip=${encodeURIComponent(nip)}`);
      setFields((prev) => ({
        ...prev,
        COMPANY_NIP: u.nip || nip,
        COMPANY_NAME: u.name || prev.COMPANY_NAME || '',
        COMPANY_REGON: u.regon || prev.COMPANY_REGON || '',
        COMPANY_ADDRESS: u.address || prev.COMPANY_ADDRESS || '',
      }));
      setNipMsg(`Pobrano z ${u.source === 'ceidg' ? 'CEiDG' : 'wykazu VAT MF'}`);
    } catch (e) {
      setNipMsg(e instanceof Error ? e.message : 'Nie znaleziono');
    }
  }

  const jobs = (detail.deal.install_jobs || []) as {
    scheduled_at?: string;
    status?: string;
    title?: string;
    crew?: string;
  }[];

  return (
    <form
      className="space-y-4"
      onSubmit={(e) => {
        e.preventDefault();
        setSaveMsg('');
        setSaveErr('');
        const contactErr = validateContact();
        if (contactErr) {
          setSaveErr(contactErr);
          return;
        }
        void onSave({ name: name.trim(), phone: phone.trim(), email: email.trim() }, fields)
          .then(() => setSaveMsg('Zapisano'))
          .catch((err: unknown) => setSaveErr(err instanceof Error ? err.message : 'Nie zapisano'));
      }}
    >
      <ul className="deal-field-list space-y-0 rounded-lg">
        <li className="deal-field-row flex flex-col gap-1 px-2 py-2.5 sm:flex-row sm:items-start sm:justify-between sm:gap-3">
          <span className="shrink-0 text-sm text-slate-500">Etap</span>
          <span className="font-medium text-slate-900 sm:text-right">{detail.deal.stage_label}</span>
        </li>
        <li className="deal-field-row flex flex-col gap-1 px-2 py-2.5 sm:flex-row sm:items-start sm:justify-between sm:gap-3">
          <span className="shrink-0 text-sm text-slate-500">E-mail partnera</span>
          <span className="break-all font-medium text-slate-900 sm:text-right">
            {detail.deal.partner_email || '—'}
          </span>
        </li>
        <li className="deal-field-row flex flex-col gap-1 px-2 py-2.5 sm:flex-row sm:items-start sm:justify-between sm:gap-3">
          <span className="shrink-0 pt-2 text-sm text-slate-500 sm:max-w-[40%]">Imię i nazwisko klienta</span>
          <div className="min-w-0 flex-1 sm:max-w-[58%]">
            <input
              className="crm-input !min-h-10 w-full text-sm sm:text-right"
              value={name}
              disabled={!hasContact}
              placeholder="Jan Kowalski"
              onChange={(e) => { setName(e.target.value); markDirty(); }}
            />
          </div>
        </li>
        <li className="deal-field-row flex flex-col gap-1 px-2 py-2.5 sm:flex-row sm:items-start sm:justify-between sm:gap-3">
          <span className="shrink-0 pt-2 text-sm text-slate-500 sm:max-w-[40%]">Telefon</span>
          <div className="min-w-0 flex-1 sm:max-w-[58%]">
            <input
              className="crm-input !min-h-10 w-full text-sm sm:text-right"
              type="tel"
              value={phone}
              disabled={!hasContact}
              onChange={(e) => { setPhone(e.target.value); markDirty(); }}
            />
          </div>
        </li>
        <li className="deal-field-row flex flex-col gap-1 px-2 py-2.5 sm:flex-row sm:items-start sm:justify-between sm:gap-3">
          <span className="shrink-0 pt-2 text-sm text-slate-500 sm:max-w-[40%]">E-mail klienta</span>
          <div className="min-w-0 flex-1 sm:max-w-[58%]">
            <input
              className="crm-input !min-h-10 w-full text-sm sm:text-right"
              type="email"
              value={email}
              disabled={!hasContact}
              onChange={(e) => { setEmail(e.target.value); markDirty(); }}
            />
          </div>
        </li>
        {detail.editable.fields.map((f) => (
          <li
            key={f.name}
            className="deal-field-row flex flex-col gap-1 px-2 py-2.5 sm:flex-row sm:items-start sm:justify-between sm:gap-3"
          >
            <span className="shrink-0 pt-2 text-sm text-slate-500 sm:max-w-[40%]">{f.label}</span>
            <div className="min-w-0 flex-1 space-y-1 sm:max-w-[58%] sm:text-right">
              <FieldControl
                field={f}
                value={fields[f.name] ?? ''}
                onChange={(v) => setFields((prev) => ({ ...prev, [f.name]: v }))}
              />
              {f.name === 'COMPANY_NIP' ? (
                <div className="flex flex-wrap items-center justify-end gap-2">
                  <button type="button" className="crm-btn-ghost !min-h-9 !px-3 text-sm nip-lookup-btn" onClick={() => void lookupNip()}>
                    Pobierz z CEIDG / VAT
                  </button>
                  {nipMsg ? <span className="nip-lookup-msg text-xs text-slate-500">{nipMsg}</span> : null}
                </div>
              ) : null}
            </div>
          </li>
        ))}
      </ul>

      {!hasContact ? (
        <p className="text-xs text-amber-700">Brak powiązanego kontaktu — dane klienta niedostępne do edycji.</p>
      ) : null}

      <div className="flex flex-wrap items-center gap-2 border-t border-slate-100 pt-3">
        <button type="submit" className="crm-btn-primary !min-h-10" disabled={busy}>
          {busy ? 'Zapisywanie…' : 'Zapisz zmiany'}
        </button>
        <button type="button" className="crm-btn-ghost !min-h-10" onClick={onCancel}>
          Anuluj
        </button>
        {saveErr ? <span className="text-sm text-red-600" role="alert">{saveErr}</span> : null}
        {saveMsg ? <span className="text-sm text-green-700">{saveMsg}</span> : null}
      </div>

      {jobs.length > 0 ? (
        <section className="deal-info-section mt-3">
          <h4 className="deal-info-section-title">Montaże</h4>
          <ul className="deal-info-files">
            {jobs.map((j, i) => (
              <li key={i}>
                {j.scheduled_at} · {j.status} · {j.title}
                {j.crew ? ` · ${j.crew}` : ''}
              </li>
            ))}
          </ul>
          <Link className="mt-2 inline-block text-sm text-hub underline" to={`/montaze?deal=${detail.deal.id}`}>
            Otwórz harmonogram
          </Link>
        </section>
      ) : (
        <p className="mt-3 text-xs text-slate-500">
          <Link className="text-hub underline" to={`/montaze?deal=${detail.deal.id}`}>
            Zaplanuj montaż
          </Link>
        </p>
      )}
    </form>
  );
}

function CommentsTab({ dealId }: { dealId: number }) {
  const { user } = useAuth();
  const [comments, setComments] = useState<DealComment[]>([]);
  const [text, setText] = useState('');
  const [replyTo, setReplyTo] = useState<number | null>(null);
  const [templates, setTemplates] = useState<{ id: number; title: string; body: string }[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [deletingId, setDeletingId] = useState<number | null>(null);

  async function load() {
    const data = await api<{ ok: boolean; comments: DealComment[] }>(`/api/deals/${dealId}/comments`);
    setComments(data.comments ?? []);
  }

  useEffect(() => {
    void load().catch((e: Error) => setError(e.message));
    void api<{ ok: boolean; templates: { id: number; title: string; body: string }[] }>('/api/reply-templates')
      .then((r) => setTemplates(r.templates ?? []))
      .catch(() => setTemplates([]));
  }, [dealId]);

  async function send() {
    if (!text.trim()) return;
    await api(`/api/deals/${dealId}/comments`, {
      method: 'POST',
      body: JSON.stringify({ text, reply_to: replyTo || 0 }),
    });
    setText('');
    setReplyTo(null);
    await load();
  }

  async function deleteComment(id: number) {
    setDeletingId(id);
    try {
      await api(`/api/deals/${dealId}/comments`, {
        method: 'POST',
        body: JSON.stringify({ action: 'comment', sub: 'delete', id }),
      });
      await load();
    } catch (e: unknown) {
      setError(e instanceof Error ? e.message : 'Błąd usuwania');
    } finally {
      setDeletingId(null);
    }
  }

  return (
    <div className="space-y-4">
      {error ? <Alert>{error}</Alert> : null}
      <div className="comments-list mb-1 max-h-72 space-y-2 overflow-y-auto rounded-xl border border-slate-100 bg-slate-50/50 p-3 text-sm">
        {comments.length === 0 ? <p className="text-slate-400">Brak komentarzy.</p> : null}
        {comments.map((c) => (
          <article
            key={c.id}
            className={`rounded-lg border px-3 py-2 ${c.replyTo ? 'ml-3 border-l-2 border-l-hub/40' : ''} ${c.fromSales ? 'border-sky-100 bg-sky-50/60' : 'border-amber-100 bg-amber-50/50'}`}
          >
            <p className="text-xs font-semibold uppercase tracking-wide text-slate-500">
              {c.fromSales ? c.authorName || 'Handlowiec' : c.authorName || 'Admin'} · {c.date}
              {c.replyTo ? <span className="ml-1 normal-case font-medium text-hub">· odpowiedź</span> : null}
            </p>
            {c.reply?.text ? (
              <blockquote className="mt-2 rounded-md border border-slate-200/90 bg-white/90 px-2.5 py-2 text-xs text-slate-600">
                <p className="font-semibold text-slate-500">
                  W odpowiedzi na {c.reply.authorName || `#${c.reply.id ?? c.replyTo}`}
                  {c.reply.date ? ` · ${c.reply.date}` : ''}
                </p>
                <p className="mt-1 whitespace-pre-wrap leading-relaxed">{c.reply.text}</p>
              </blockquote>
            ) : null}
            <p className="mt-1 whitespace-pre-wrap text-slate-800">{c.text.replace(/^HANDLOWIEC:\s*/i, '')}</p>
            <div className="mt-2 flex gap-1">
              <button
                type="button"
                className="crm-btn-ghost !min-h-8 !px-2 text-xs"
                onClick={() => setReplyTo(c.id)}
              >
                Odpowiedz
              </button>
              {(user?.is_admin || c.authorEmail === user?.email) && (
                <button
                  type="button"
                  className="crm-btn-ghost !min-h-8 !px-2 text-xs text-red-500 hover:text-red-700"
                  disabled={deletingId === c.id}
                  onClick={() => void deleteComment(c.id)}
                >
                  {deletingId === c.id ? '…' : 'Usuń'}
                </button>
              )}
            </div>
          </article>
        ))}
      </div>

      {replyTo ? (
        <div className="rounded-lg border border-hub/20 bg-hub-soft/40 px-3 py-2 text-sm text-slate-700">
          <span className="font-medium text-hub-ink">Odpowiedź do #{replyTo}</span>
          {(() => {
            const parent = comments.find((x) => x.id === replyTo);
            if (!parent) return null;
            return (
              <p className="mt-1 line-clamp-3 whitespace-pre-wrap text-xs text-slate-600">
                {parent.text.replace(/^HANDLOWIEC:\s*/i, '')}
              </p>
            );
          })()}
          <button type="button" className="crm-btn-ghost mt-2 !min-h-8 !px-2 text-xs" onClick={() => setReplyTo(null)}>
            Anuluj odpowiedź
          </button>
        </div>
      ) : null}

      {templates.length > 0 ? (
        <Select
          className="crm-input !min-h-10 text-sm"
          onChange={(e) => {
            const t = templates.find((x) => String(x.id) === e.target.value);
            if (t) setText(t.body);
            e.target.value = '';
          }}
          defaultValue=""
        >
          <option value="">Szablon odpowiedzi…</option>
          {templates.map((t) => (
            <option key={t.id} value={t.id}>
              {t.title}
            </option>
          ))}
        </Select>
      ) : null}

      {/* DR03: maxLength + licznik znaków */}
      <div className="flex flex-col gap-2 sm:flex-row">
        <div className="flex flex-1 flex-col gap-0.5">
          <label className="sr-only" htmlFor="comment-text">Treść komentarza</label>
          <textarea
            id="comment-text"
            className="crm-input min-h-[48px] w-full resize-y"
            value={text}
            onChange={(e) => setText(e.target.value)}
            rows={2}
            placeholder="Napisz komentarz do biura/admina…"
            maxLength={2000}
          />
          <span className={`text-right text-xs ${text.length > 1800 ? 'text-amber-700 font-semibold' : 'text-slate-400'}`}>
            {text.length}/2000
          </span>
        </div>
        <button
          type="button"
          className="crm-btn-primary shrink-0 self-end sm:self-stretch"
          onClick={() => void send().catch((e: Error) => setError(e.message))}
        >
          Wyślij
        </button>
      </div>
    </div>
  );
}

function FilesTab({
  dealId,
  files,
  onUploaded,
}: {
  dealId: number;
  files: DealFile[];
  onUploaded: () => Promise<void>;
}) {
  const [error, setError] = useState<string | null>(null);
  const [kind, setKind] = useState('inne');
  const [fileName, setFileName] = useState('Nie wybrano pliku');
  const [msg, setMsg] = useState('');

  async function upload(file: File) {
    const fd = new FormData();
    fd.append('file', file);
    fd.append('kind', kind);
    fd.append('_csrf', getCsrf());
    setMsg('Wysyłanie…');
    await api(`/api/deals/${dealId}/files`, { method: 'POST', body: fd });
    setMsg('Dodano');
    await onUploaded();
  }

  return (
    <div className="deal-info-view">
      {error ? <Alert>{error}</Alert> : null}
      <section className="deal-info-section">
        <h4 className="deal-info-section-title">Załączniki</h4>
        {files.length > 0 ? (
          <ul className="deal-info-files">
            {files.map((f) => (
              <li key={f.id}>
                <a href={f.downloadUrl || `/api/deals/${dealId}/files/${f.id}`} target="_blank" rel="noreferrer">
                  {f.label || f.name || f.original_name || `Plik #${f.id}`}
                </a>
              </li>
            ))}
          </ul>
        ) : (
          <p className="deal-info-empty">Brak plików</p>
        )}
      </section>
      <div className="deal-info-upload">
        <p className="deal-info-upload-title">Dodaj plik</p>
        <div className="deal-file-upload">
          <label className="deal-file-field">
            <span className="deal-file-label">Typ</span>
            <Select className="crm-input deal-file-select" value={kind} onChange={(e) => setKind(e.target.value)}>
              <option value="dach">Dach</option>
              <option value="licznik">Licznik</option>
              <option value="otoczenie">Otoczenie</option>
              <option value="dokument">Dokument</option>
              <option value="umowa">Umowa</option>
              <option value="oferta">Oferta</option>
              <option value="inne">Inne</option>
            </Select>
          </label>
          <label className="deal-file-drop">
            <input
              type="file"
              className="deal-file-input"
              accept="image/*,.heic,.heif,.pdf"
              onChange={(e) => {
                const file = e.target.files?.[0];
                setFileName(file?.name || 'Nie wybrano pliku');
                if (file) void upload(file).catch((err: Error) => setError(err.message));
              }}
            />
            <span className="deal-file-drop-main">Wybierz plik lub zrób zdjęcie</span>
            <span className={`deal-file-drop-name${fileName !== 'Nie wybrano pliku' ? ' has-file' : ''}`}>
              {fileName}
            </span>
          </label>
        </div>
        <p className="deal-file-upload-msg">{msg}</p>
      </div>
    </div>
  );
}

type DealTask = { id: number; title: string; due_at?: string | null; status: string };
type StageCol = { id: string; title: string };

type FieldHistoryRow = {
  field_id: string;
  field_label?: string;
  old_value?: string | null;
  new_value?: string | null;
  old_display?: string;
  new_display?: string;
  changed_by?: string;
  created_at?: string;
};

function MoreTab({
  detail,
  pipeline,
  historyTick,
  onHistoryBump,
  onReload,
  onDeleted,
}: {
  detail: DealDetailResponse;
  pipeline: string;
  historyTick: number;
  onHistoryBump: () => void;
  onReload: () => Promise<void>;
  onDeleted: () => void;
}) {
  const { user } = useAuth();
  const confirmReauth = useReauthConfirm();
  const dealId = detail.deal.id;
  const [error, setError] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  const [stages, setStages] = useState<StageCol[]>([]);
  const [stage, setStage] = useState(detail.deal.stage_id);
  const [price, setPrice] = useState(detail.deal.offer_price || '');
  const [power, setPower] = useState(detail.deal.offer_power || '');
  const [terms, setTerms] = useState(detail.deal.offer_terms || '');
  const [tasks, setTasks] = useState<DealTask[]>([]);
  const [ai, setAi] = useState('');
  const [history, setHistory] = useState<FieldHistoryRow[]>([]);
  const [emails, setEmails] = useState<{ id: number; name: string }[]>([]);
  const [autentiMsg, setAutentiMsg] = useState<string | null>(null);

  async function loadTasks() {
    const r = await api<{ ok: boolean; tasks: DealTask[] }>(`/api/deals/${dealId}/tasks`);
    setTasks(r.tasks ?? []);
  }

  async function loadHistory() {
    const r = await api<{ ok: boolean; history: typeof history }>(`/api/deals/${dealId}/history`);
    setHistory(r.history ?? []);
  }

  useEffect(() => {
    void api<{ ok: boolean; columns: StageCol[] }>(`/api/stages?pipeline=${encodeURIComponent(pipeline)}`)
      .then((r) => setStages(r.columns ?? []))
      .catch(() => setStages([]));
    void loadTasks().catch((e: Error) => setError(e.message));
    void loadHistory().catch(() => setHistory([]));
    if (user?.can_see_all) {
      void api<{ ok: boolean; templates: { id: number; name: string }[] }>('/api/email-templates')
        .then((r) => setEmails(r.templates ?? []))
        .catch(() => setEmails([]));
    }
  }, [dealId, pipeline, user?.can_see_all, detail.deal.date_modify, historyTick]);

  return (
    <div className="deal-info-view">
      {error ? <Alert>{error}</Alert> : null}
      {msg ? <OkMsg>{msg}</OkMsg> : null}

      <section className="deal-info-section">
        <h4 className="deal-info-section-title">Etap</h4>
        <div className="flex flex-wrap gap-2">
          <Select className="crm-input !min-h-10 flex-1 text-sm" value={stage} onChange={(e) => setStage(e.target.value)}>
            {stages.map((s) => (
              <option key={s.id} value={s.id}>
                {s.title}
              </option>
            ))}
          </Select>
          <button
            type="button"
            className="crm-btn-ghost !min-h-10 text-sm"
            onClick={() => {
              const needsPrice =
                /:(PREPARATION|PREPAYMENT_INVOICE|PREPAYMENT_INVOIC|EXECUTING|FINAL_INVOICE)$/.test(stage) ||
                ['PREPARATION', 'PREPAYMENT_INVOICE', 'PREPAYMENT_INVOIC', 'EXECUTING', 'FINAL_INVOICE'].includes(
                  stage
                );
              const hasPrice =
                (price.trim() !== '' && /^\d[\d\s.,]*$/.test(price.trim())) ||
                !!(detail.deal.offer_price && String(detail.deal.offer_price).trim());
              if (needsPrice && !hasPrice && !price.trim()) {
                setError('Uzupełnij cenę oferty przed etapem Oferta / dalszymi — inaczej prognoza pokazuje 0 zł.');
                return;
              }
              const run = async () => {
                if (needsPrice && price.trim() && price.trim() !== (detail.deal.offer_price || '')) {
                  await api(`/api/deals/${dealId}/offer-fields`, {
                    method: 'POST',
                    body: JSON.stringify({ offer_price: price, offer_power: power, offer_terms: terms }),
                  });
                }
                await api(`/api/deals/${dealId}/stage`, { method: 'POST', body: JSON.stringify({ stage_id: stage }) });
                await onReload();
                await loadHistory();
                onHistoryBump();
                setMsg('Zmieniono etap');
              };
              void run().catch((e: Error) => setError(e.message));
            }}
          >
            Zapisz etap
          </button>
        </div>
        {/:(PREPARATION|PREPAYMENT)|^(PREPARATION|PREPAYMENT)/.test(stage) &&
        !(price.trim() || detail.deal.offer_price) ? (
          <p className="mt-2 text-xs text-amber-700">
            Ten etap wymaga ceny oferty — wpisz ją poniżej i zapisz etap (albo najpierw „Zapisz pola oferty”).
          </p>
        ) : null}
      </section>

      <section className="deal-info-section">
        <h4 className="deal-info-section-title">Pola oferty</h4>
        {/* DR04: labele zamiast samego placeholder */}
        <div className="space-y-3">
          <label className="block space-y-0.5">
            <span className="text-xs font-medium text-slate-500">Cena oferty</span>
            <input
              className="crm-input"
              placeholder="np. 45 000 zł"
              value={price}
              onChange={(e) => setPrice(e.target.value)}
              inputMode="decimal"
              aria-invalid={price !== '' && !/^\d[\d\s.,]*(?:\s*(?:zł|zl|PLN))?$/i.test(price.trim()) ? true : undefined}
            />
            {price !== '' && !/^\d[\d\s.,]*(?:\s*(?:zł|zl|PLN))?$/i.test(price.trim()) ? (
              <p className="mt-0.5 text-xs text-red-600">Podaj wartość liczbową (np. 45000 lub 45 000 zł)</p>
            ) : null}
          </label>
          <label className="block space-y-0.5">
            <span className="text-xs font-medium text-slate-500">Moc instalacji (kWp)</span>
            <input className="crm-input" placeholder="np. 6.5" value={power} onChange={(e) => setPower(e.target.value)} />
          </label>
          <label className="block space-y-0.5">
            <span className="text-xs font-medium text-slate-500">Warunki</span>
            <input className="crm-input" placeholder="np. płatność 30/70" value={terms} onChange={(e) => setTerms(e.target.value)} />
          </label>
          <div className="deal-section-actions">
            <button
              type="button"
              className="crm-btn-ghost !min-h-10 text-sm"
              onClick={() =>
                void api(`/api/deals/${dealId}/offer-fields`, {
                  method: 'POST',
                  body: JSON.stringify({ offer_price: price, offer_power: power, offer_terms: terms }),
                })
                  .then(async () => {
                    setMsg('Zapisano pola oferty');
                    await onReload();
                    await loadHistory();
                  })
                  .catch((e: Error) => setError(e.message))
              }
            >
              Zapisz pola oferty
            </button>
            <a className="crm-btn-ghost !min-h-10 inline-flex items-center text-sm" href={`/api/deals/${dealId}/offer.pdf`} target="_blank" rel="noreferrer">
              Pobierz PDF
            </a>
          </div>
        </div>
      </section>

      <section className="deal-info-section">
        <h4 className="deal-info-section-title">Zadania</h4>
        <form
          className="deal-task-form"
          onSubmit={(e) => {
            e.preventDefault();
            const fd = new FormData(e.currentTarget);
            const form = e.currentTarget;
            void api(`/api/deals/${dealId}/tasks`, {
              method: 'POST',
              body: JSON.stringify({ title: fd.get('title'), due_at: fd.get('due_at') || null }),
            })
              .then(async () => {
                form.reset();
                await loadTasks();
                await loadHistory();
                onHistoryBump();
              })
              .catch((err: Error) => setError(err.message));
          }}
        >
          <div className="deal-task-form-title">
            <label htmlFor={`task-title-${dealId}`} className="text-xs font-medium text-slate-500">
              Tytuł zadania
            </label>
            <input
              id={`task-title-${dealId}`}
              className="crm-input w-full !min-h-10"
              name="title"
              required
              placeholder="Np. Oddzwonić"
            />
          </div>
          <div className="deal-task-form-date">
            <label htmlFor={`task-due-${dealId}`} className="text-xs font-medium text-slate-500">
              Termin
            </label>
            <input
              id={`task-due-${dealId}`}
              className="crm-input w-full !min-h-10"
              name="due_at"
              type="date"
            />
          </div>
          <div className="deal-task-form-actions">
            <button className="crm-btn-primary deal-task-form-submit !min-h-10 !px-4 text-sm" type="submit">
              Dodaj
            </button>
          </div>
        </form>
        <ul className="deal-info-files deal-task-list">
          {tasks.map((t) => (
            <li key={t.id} className="flex flex-wrap items-center gap-2">
              <span className={t.status === 'done' ? 'text-slate-400 line-through' : undefined}>
                {t.title}
                {t.due_at ? ` · ${t.due_at}` : ''}
              </span>
              <button
                type="button"
                className="crm-btn-ghost !min-h-8 !px-2 text-xs"
                onClick={() =>
                  void api(`/api/tasks/${t.id}`, {
                    method: 'POST',
                    body: JSON.stringify({ status: t.status === 'done' ? 'open' : 'done' }),
                  }).then(async () => {
                    await loadTasks();
                    await loadHistory();
                    onHistoryBump();
                  })
                }
              >
                {t.status === 'done' ? 'Otwórz' : 'Ukończ'}
              </button>
              <button
                type="button"
                className="crm-btn-ghost !min-h-8 !px-2 text-xs"
                onClick={() =>
                  void api(`/api/tasks/${t.id}`, { method: 'POST', body: JSON.stringify({ action: 'delete' }) }).then(
                    async () => {
                      await loadTasks();
                      await loadHistory();
                      onHistoryBump();
                    }
                  )
                }
              >
                Usuń
              </button>
            </li>
          ))}
        </ul>
      </section>

      <section className="deal-info-section">
        <h4 className="deal-info-section-title">Autenti</h4>
        {autentiMsg ? <p className="mb-2 text-sm text-slate-500">{autentiMsg}</p> : null}
        <form
          className="space-y-2"
          onSubmit={(e) => {
            e.preventDefault();
            const fd = new FormData(e.currentTarget);
            void api<{ ok: boolean; message?: string }>('/api/autenti', {
              method: 'POST',
              body: JSON.stringify({
                deal_id: dealId,
                document_url: fd.get('document_url'),
                recipient_email: fd.get('recipient_email'),
              }),
            })
              .then((r) => setAutentiMsg(r.message || 'Zarejestrowano'))
              .catch((err: Error) => setError(err.message));
          }}
        >
          <input className="crm-input" name="document_url" required placeholder="https://drive.google.com/…" />
          <input
            className="crm-input"
            name="recipient_email"
            type="email"
            required
            placeholder="E-mail odbiorcy"
            defaultValue={detail.contact?.email || ''}
          />
          <button className="crm-btn-ghost !min-h-10 text-sm" type="submit">
            Zarejestruj wysyłkę
          </button>
        </form>
      </section>

      {user?.can_see_all && emails.length > 0 ? (
        <section className="deal-info-section">
          <h4 className="deal-info-section-title">E-mail do klienta</h4>
          <form
            className="flex flex-wrap gap-2"
            onSubmit={(e) => {
              e.preventDefault();
              const fd = new FormData(e.currentTarget);
              void api(`/api/deals/${dealId}/email-client`, {
                method: 'POST',
                body: JSON.stringify({ template_id: Number(fd.get('template_id')) }),
              })
                .then(() => setMsg('Wysłano e-mail'))
                .catch((err: Error) => setError(err.message));
            }}
          >
            <Select className="crm-input !min-h-10 flex-1 text-sm" name="template_id" required>
              {emails.map((t) => (
                <option key={t.id} value={t.id}>
                  {t.name}
                </option>
              ))}
            </Select>
            <button className="crm-btn-ghost !min-h-10 text-sm" type="submit">
              Wyślij
            </button>
          </form>
        </section>
      ) : null}

      <section className="deal-info-section">
        <h4 className="deal-info-section-title">Podsumowanie leada</h4>
        <button
          type="button"
          className="crm-btn-ghost !min-h-10 text-sm"
          onClick={() =>
            void api<{ summary?: string; next_step?: string; draft_reply?: string }>(`/api/deals/${dealId}/ai`)
              .then((r) =>
                setAi(`${r.summary || ''}\n\nNastępny krok: ${r.next_step || ''}\n\nDraft:\n${r.draft_reply || ''}`)
              )
              .catch((e: Error) => setError(e.message))
          }
        >
          Generuj podsumowanie
        </button>
        {ai ? <pre className="deal-info-pre mt-2">{ai}</pre> : null}
      </section>

      <details className="deal-extra-block">
        <summary className="deal-extra-summary">Historia zmian pól</summary>
        <ul className="deal-field-history mt-2 space-y-2">
          {history.length === 0 ? (
            <li className="text-sm text-slate-400">Brak zapisanych zmian pól.</li>
          ) : (
            history.map((h, i) => (
              <li key={i} className="deal-field-history-item rounded-xl border border-slate-100 bg-slate-50/70 px-3 py-2 text-sm">
                <p className="font-semibold text-slate-800">{h.field_label || h.field_id}</p>
                <p className="mt-0.5 text-slate-600">
                  <span className="text-slate-500">{h.old_display ?? h.old_value ?? '—'}</span>
                  <span className="mx-1.5 text-slate-400">→</span>
                  <span className="font-medium text-slate-800">{h.new_display ?? h.new_value ?? '—'}</span>
                </p>
                <p className="mt-1 text-xs text-slate-400">
                  {h.changed_by ? `${h.changed_by} · ` : ''}
                  {formatDateTime(h.created_at)}
                </p>
              </li>
            ))
          )}
        </ul>
      </details>

      {user?.is_admin ? (
        <section className="deal-info-section">
          <h4 className="deal-info-section-title">Admin</h4>
          <div className="flex flex-wrap gap-2">
            <button
              type="button"
              className="crm-btn-ghost !min-h-10 text-sm"
              onClick={() => {
                void (async () => {
                  if (!window.confirm('Zanonimizować lead i kontakt?')) return;
                  const ok = await confirmReauth(
                    'deal_anonymize',
                    'Anonimizacja leada. Podaj hasło, którym logujesz się do CRM.'
                  );
                  if (!ok) return;
                  try {
                    await api(`/api/deals/${dealId}/anonymize`, { method: 'POST', body: '{}' });
                    setMsg('Zanonimizowano');
                    await onReload();
                  } catch (e) {
                    if (!isReauthRequired(e)) setError(e instanceof Error ? e.message : 'Błąd anonimizacji');
                  }
                })();
              }}
            >
              Anonimizuj
            </button>
            <button
              type="button"
              className="crm-btn-ghost !min-h-10 text-sm text-red-700"
              onClick={() => {
                void (async () => {
                  if (!window.confirm(`TRWALE usunąć lead #${dealId}?`)) return;
                  const ok = await confirmReauth(
                    'deal_delete',
                    'Usunięcie leada. Podaj hasło, którym logujesz się do CRM.'
                  );
                  if (!ok) return;
                  try {
                    await api(`/api/deals/${dealId}/delete`, { method: 'POST', body: '{}' });
                    onDeleted();
                  } catch (e) {
                    if (!isReauthRequired(e)) setError(e instanceof Error ? e.message : 'Błąd usuwania');
                  }
                })();
              }}
            >
              Usuń lead
            </button>
          </div>
        </section>
      ) : null}
    </div>
  );
}
