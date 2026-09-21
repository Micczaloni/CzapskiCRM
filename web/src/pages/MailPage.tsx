import { useEffect, useState } from 'react';
import { api } from '../api/client';
import { Alert, Loading, OkMsg } from '../ui/status';
import { PageHeading } from '../ui/PageHelp';

type MailRow = {
  id: number;
  deal_id?: number | null;
  direction: string;
  from_addr?: string;
  to_addr?: string;
  subject?: string;
  body?: string;
  created_at?: string;
};

type ImapStatus = {
  enabled: boolean;
  host?: string;
  port?: number;
  user?: string;
  mailbox?: string;
};

export function MailPage() {
  const [rows, setRows] = useState<MailRow[]>([]);
  const [imap, setImap] = useState<ImapStatus | null>(null);
  const [smtp, setSmtp] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [openId, setOpenId] = useState<number | null>(null);

  function reload() {
    setLoading(true);
    void api<{ ok: boolean; rows: MailRow[]; imap: ImapStatus; smtp: boolean }>('/api/mail')
      .then((r) => {
        setRows(r.rows ?? []);
        setImap(r.imap);
        setSmtp(!!r.smtp);
      })
      .catch((e: Error) => setError(e.message))
      .finally(() => setLoading(false));
  }

  useEffect(() => {
    reload();
  }, []);

  async function sync() {
    setBusy(true);
    setError(null);
    setMsg(null);
    try {
      const r = await api<{
        ok: boolean;
        rows: MailRow[];
        message?: string;
        imap?: ImapStatus;
      }>('/api/mail', {
        method: 'POST',
        body: JSON.stringify({ action: 'sync', limit: 40 }),
      });
      setRows(r.rows ?? []);
      if (r.imap) setImap(r.imap);
      setMsg(r.message || 'OK');
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Sync nieudany');
    } finally {
      setBusy(false);
    }
  }

  return (
    <section className="space-y-5 sm:space-y-6">
      <PageHeading
        eyebrow="Komunikacja"
        title="Poczta"
        lead="Wiadomości powiązane z leadami — wysłane z CRM i pobrane ze skrzynki."
        help={{
          why: 'Ślad rozmów przy leadzie, bez osobnego Outlooka w oknie.',
          how: 'Biuro konfiguruje skrzynkę na serwerze. Potem „Pobierz maile”. Temat z numerem leada (#123) albo e-mail klienta łączy wiadomość z kartą.',
        }}
        actions={
          <button type="button" className="crm-btn-primary !min-h-11" disabled={busy} onClick={() => void sync()}>
            {busy ? 'Pobieranie…' : 'Pobierz maile'}
          </button>
        }
      />
      {error ? <Alert>{error}</Alert> : null}
      {msg ? <OkMsg>{msg}</OkMsg> : null}

      <div className="grid gap-3 sm:grid-cols-2">
        <div className="crm-card p-4 text-sm">
          <p className="font-semibold text-hub-ink">Wysyłanie z CRM</p>
          <p className="mt-1 text-slate-600">
            {smtp
              ? 'Działa — możesz wysyłać maile z karty leada i skrzynki WWW.'
              : 'Opcjonalne. Bez SMTP_* CRM i tak prowadzi leady; maile wyślesz ze swojej skrzynki, a notatkę zapisz na karcie.'}
          </p>
        </div>
        <div className="crm-card p-4 text-sm">
          <p className="font-semibold text-hub-ink">Odbieranie ze skrzynki</p>
          <p className="mt-1 text-slate-600">
            {imap?.enabled
              ? imap.user && imap.host
                ? `Konto: ${imap.user} (${imap.host})`
                : 'Skrzynka skonfigurowana'
              : 'Opcjonalne. Po ustawieniu IMAP_* biuro może pobierać maile przyciskiem powyżej.'}
          </p>
        </div>
      </div>

      {loading ? <Loading /> : null}
      <div className="crm-card divide-y divide-slate-100">
        {rows.length === 0 && !loading ? (
          <p className="p-4 text-sm text-slate-500">Brak wiadomości w bazie.</p>
        ) : null}
        {rows.map((m) => (
          <article key={m.id} className="p-4">
            <button
              type="button"
              className="flex w-full flex-col gap-1 text-left sm:flex-row sm:items-start sm:justify-between"
              onClick={() => setOpenId((id) => (id === m.id ? null : m.id))}
            >
              <div className="min-w-0">
                <p className="truncate text-sm font-semibold text-hub-ink">
                  <span
                    className={`mr-2 inline-block rounded px-1.5 py-0.5 text-[10px] font-bold uppercase ${
                      m.direction === 'in' ? 'bg-sky-50 text-sky-800' : 'bg-hub-soft text-hub-dark'
                    }`}
                  >
                    {m.direction === 'in' ? 'IN' : 'OUT'}
                  </span>
                  {m.subject || '(bez tematu)'}
                </p>
                <p className="truncate text-xs text-slate-500">
                  {m.from_addr || '—'} → {m.to_addr || '—'}
                  {m.deal_id ? ` · lead #${m.deal_id}` : ''}
                </p>
              </div>
              <time className="shrink-0 text-xs text-slate-400">{m.created_at || ''}</time>
            </button>
            {openId === m.id && m.body ? (
              <pre className="mt-3 max-h-64 overflow-auto whitespace-pre-wrap rounded-lg bg-slate-50 p-3 text-xs text-slate-700">
                {m.body}
              </pre>
            ) : null}
          </article>
        ))}
      </div>
    </section>
  );
}
