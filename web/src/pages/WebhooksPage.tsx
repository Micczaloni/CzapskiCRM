import { FormEvent, useEffect, useState } from 'react';
import { api } from '../api/client';
import { Alert, Loading, OkMsg } from '../ui/status';
import { PageHeading } from '../ui/PageHelp';

type HookRow = {
  id: number;
  name: string;
  url: string;
  events: string[];
  enabled: boolean;
  last_status?: number | null;
  last_error?: string | null;
  last_sent_at?: string | null;
};

const EVENT_LABELS: Record<string, string> = {
  'lead.created': 'Nowy lead (formularz)',
  'www.converted': 'WWW → program',
  'www.lost': 'WWW odrzucony',
};

export function WebhooksPage() {
  const [rows, setRows] = useState<HookRow[]>([]);
  const [events, setEvents] = useState<string[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  const [secretOnce, setSecretOnce] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [name, setName] = useState('');
  const [url, setUrl] = useState('');
  const [picked, setPicked] = useState<string[]>(['lead.created', 'www.converted', 'www.lost']);

  function reload() {
    setLoading(true);
    void api<{ ok: boolean; rows: HookRow[]; events: string[] }>('/api/webhooks')
      .then((r) => {
        setRows(r.rows ?? []);
        setEvents(r.events ?? Object.keys(EVENT_LABELS));
      })
      .catch((e: Error) => setError(e.message))
      .finally(() => setLoading(false));
  }

  useEffect(() => {
    reload();
  }, []);

  async function onCreate(e: FormEvent) {
    e.preventDefault();
    setError(null);
    setMsg(null);
    setSecretOnce(null);
    try {
      const r = await api<{ ok: boolean; secret?: string; rows: HookRow[]; message?: string }>('/api/webhooks', {
        method: 'POST',
        body: JSON.stringify({ action: 'create', name, url, events: picked }),
      });
      setRows(r.rows ?? []);
      setSecretOnce(r.secret ?? null);
      setMsg(r.message || 'Utworzono');
      setName('');
      setUrl('');
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Błąd');
    }
  }

  async function toggle(id: number, enabled: boolean) {
    try {
      const r = await api<{ rows: HookRow[] }>('/api/webhooks', {
        method: 'POST',
        body: JSON.stringify({ action: 'enable', id, enabled }),
      });
      setRows(r.rows ?? []);
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Błąd');
    }
  }

  async function remove(id: number) {
    if (!window.confirm('Usunąć to powiadomienie zewnętrzne?')) return;
    try {
      const r = await api<{ rows: HookRow[] }>('/api/webhooks', {
        method: 'POST',
        body: JSON.stringify({ action: 'delete', id }),
      });
      setRows(r.rows ?? []);
      setMsg('Usunięto');
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Błąd');
    }
  }

  return (
    <section className="space-y-5 sm:space-y-6">
      <PageHeading
        eyebrow="Admin"
        title="Powiadomienia zewnętrzne"
        lead="Gdy w CRM coś się stanie (nowy lead, kwalifikacja…), wyślemy sygnał pod wskazany adres URL."
        help={{
          why: 'Żeby Slack / Make / własny system dostał info bez ręcznego sprawdzania CRM.',
          how: 'Podaj nazwę i adres HTTPS, zaznacz zdarzenia, zapisz. Skopiuj tajny klucz (pokazuje się raz) — potrzebny do weryfikacji po stronie odbiorcy.',
        }}
      />
      {error ? <Alert>{error}</Alert> : null}
      {msg ? <OkMsg>{msg}</OkMsg> : null}
      {secretOnce ? (
        <div className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-950">
          <strong>Tajny klucz (tylko teraz — skopiuj):</strong>
          <code className="mt-1 block break-all rounded bg-white px-2 py-1 text-xs">{secretOnce}</code>
        </div>
      ) : null}

      <form onSubmit={onCreate} className="crm-card grid gap-3 p-4 sm:grid-cols-2 sm:p-5">
        <label className="block text-sm sm:col-span-1">
          <span className="mb-1 block font-medium text-slate-700">Nazwa</span>
          <input className="crm-input" value={name} onChange={(e) => setName(e.target.value)} required />
        </label>
        <label className="block text-sm sm:col-span-1">
          <span className="mb-1 block font-medium text-slate-700">URL</span>
          <input
            className="crm-input"
            type="url"
            placeholder="https://…"
            value={url}
            onChange={(e) => setUrl(e.target.value)}
            required
          />
        </label>
        <fieldset className="sm:col-span-2">
          <legend className="mb-2 text-sm font-medium text-slate-700">Zdarzenia</legend>
          <div className="flex flex-wrap gap-3">
            {(events.length ? events : Object.keys(EVENT_LABELS)).map((ev) => (
              <label key={ev} className="inline-flex items-center gap-2 text-sm text-slate-700">
                <input
                  type="checkbox"
                  checked={picked.includes(ev)}
                  onChange={(e) =>
                    setPicked((prev) => (e.target.checked ? [...prev, ev] : prev.filter((x) => x !== ev)))
                  }
                />
                {EVENT_LABELS[ev] || ev}
              </label>
            ))}
          </div>
        </fieldset>
        <div className="sm:col-span-2">
          <button type="submit" className="crm-btn-primary !min-h-11">
            Dodaj powiadomienie
          </button>
        </div>
      </form>

      {loading ? <Loading /> : null}
      <div className="crm-card divide-y divide-slate-100">
        {rows.length === 0 && !loading ? (
          <p className="p-4 text-sm text-slate-500">Brak powiadomień zewnętrznych.</p>
        ) : null}
        {rows.map((h) => (
          <div key={h.id} className="flex flex-col gap-2 p-4 sm:flex-row sm:items-center sm:justify-between">
            <div className="min-w-0">
              <p className="font-semibold text-hub-ink">
                {h.name}{' '}
                <span className="text-xs font-normal text-slate-400">#{h.id}</span>
              </p>
              <p className="truncate text-xs text-slate-500">{h.url}</p>
              <p className="mt-1 text-xs text-slate-600">
                {(h.events || []).map((ev) => EVENT_LABELS[ev] || ev).join(' · ')}
              </p>
              {h.last_sent_at ? (
                <p className="mt-1 text-[11px] text-slate-400">
                  Ostatnio: {h.last_status ?? '—'} {h.last_error ? `· ${h.last_error}` : ''} · {h.last_sent_at}
                </p>
              ) : null}
            </div>
            <div className="flex flex-wrap gap-2">
              <button
                type="button"
                className="crm-btn-ghost !min-h-9 !text-xs"
                onClick={() => void toggle(h.id, !h.enabled)}
              >
                {h.enabled ? 'Wyłącz' : 'Włącz'}
              </button>
              <button
                type="button"
                className="crm-btn-ghost !min-h-9 !text-xs text-red-700"
                onClick={() => void remove(h.id)}
              >
                Usuń
              </button>
            </div>
          </div>
        ))}
      </div>
    </section>
  );
}
