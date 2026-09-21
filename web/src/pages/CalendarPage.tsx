import { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { api } from '../api/client';
import { Alert, Loading, OkMsg } from '../ui/status';
import { PageHeading } from '../ui/PageHelp';
import { formatTime, localDateKey, toLocalIso } from '../ui/formatDate';

type CalRow = {
  id: number;
  kind?: 'task' | 'next_contact' | string;
  deal_id: number;
  title: string;
  due_at?: string | null;
  status: string;
  deal_title?: string;
  contact_name?: string;
  client_label?: string;
  href?: string;
};

const DAY_PREVIEW_LIMIT = 3;

function clientLabel(t: CalRow): string {
  const label = (t.client_label || t.contact_name || '').trim();
  if (label) return label;
  return t.deal_id ? `Lead #${t.deal_id}` : '';
}

function monthBounds(d: Date): { from: string; to: string; label: string } {
  const y = d.getFullYear();
  const m = d.getMonth();
  const from = new Date(y, m, 1, 0, 0, 0, 0);
  const to = new Date(y, m + 1, 0, 23, 59, 59, 999);
  return {
    from: toLocalIso(from),
    to: toLocalIso(to),
    label: from.toLocaleDateString('pl-PL', { month: 'long', year: 'numeric' }),
  };
}

function dayKey(iso: string): string {
  return localDateKey(iso);
}

function dealHref(t: CalRow): string {
  if (t.href && t.href.startsWith('/')) return t.href;
  return `/deals/czyste-powietrze?deal=${t.deal_id}`;
}

export function CalendarPage() {
  const [cursor, setCursor] = useState(() => new Date());
  const [rows, setRows] = useState<CalRow[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [expandedDays, setExpandedDays] = useState<Set<string>>(() => new Set());

  const bounds = useMemo(() => monthBounds(cursor), [cursor]);

  useEffect(() => {
    setExpandedDays(new Set());
  }, [bounds.from, bounds.to]);

  useEffect(() => {
    setLoading(true);
    void api<{ ok: boolean; rows: CalRow[] }>(
      `/api/tasks?from=${encodeURIComponent(bounds.from)}&to=${encodeURIComponent(bounds.to)}`
    )
      .then((r) => setRows(r.rows ?? []))
      .catch((e: Error) => setError(e.message))
      .finally(() => setLoading(false));
  }, [bounds.from, bounds.to]);

  const byDay = useMemo(() => {
    const map = new Map<string, CalRow[]>();
    for (const t of rows) {
      if (!t.due_at) continue;
      const k = dayKey(t.due_at);
      if (!k) continue;
      const list = map.get(k) ?? [];
      list.push(t);
      map.set(k, list);
    }
    return map;
  }, [rows]);

  const daysInMonth = useMemo(() => {
    const y = cursor.getFullYear();
    const m = cursor.getMonth();
    const first = new Date(y, m, 1);
    const startPad = (first.getDay() + 6) % 7; // Mon=0
    const count = new Date(y, m + 1, 0).getDate();
    const cells: Array<{ date: Date | null; key: string }> = [];
    for (let i = 0; i < startPad; i++) cells.push({ date: null, key: `p${i}` });
    for (let d = 1; d <= count; d++) {
      const date = new Date(y, m, d);
      cells.push({ date, key: localDateKey(date) });
    }
    return cells;
  }, [cursor]);

  async function toggleDone(t: CalRow) {
    if (t.kind === 'next_contact') return;
    setMsg(null);
    try {
      await api('/api/tasks', {
        method: 'POST',
        body: JSON.stringify({ action: 'status', id: t.id, status: t.status === 'done' ? 'open' : 'done' }),
      });
      setRows((prev) =>
        prev.map((x) => (x.id === t.id ? { ...x, status: t.status === 'done' ? 'open' : 'done' } : x))
      );
      setMsg(t.status === 'done' ? 'Przywrócono zadanie' : 'Oznaczono jako zrobione');
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Błąd');
    }
  }

  return (
    <section className="space-y-5 sm:space-y-6">
      <PageHeading
        eyebrow="Praca"
        title="Kalendarz"
        lead="Zadania i terminy kolejnego kontaktu w jednym widoku miesiąca."
        help={{
          why: 'Żeby nie gubić oddzwonień ze skrzynki WWW i zadań z karty leada.',
          how: 'Niebieskie = zadania (klik = zrobione). Zielone = kontakt (link do leada). Terminy ustawiasz w skrzynce WWW albo na karcie.',
        }}
        actions={
          <div className="flex w-full flex-col gap-2 sm:w-auto sm:flex-row sm:items-center">
            <button
              type="button"
              className="crm-btn-ghost !min-h-11"
              onClick={() => setCursor((c) => new Date(c.getFullYear(), c.getMonth() - 1, 1))}
            >
              ← Poprzedni
            </button>
            <button type="button" className="crm-btn-ghost !min-h-11" onClick={() => setCursor(new Date())}>
              Dziś
            </button>
            <button
              type="button"
              className="crm-btn-ghost !min-h-11"
              onClick={() => setCursor((c) => new Date(c.getFullYear(), c.getMonth() + 1, 1))}
            >
              Następny →
            </button>
          </div>
        }
      />
      <h2 className="text-lg font-bold capitalize text-hub-ink">{bounds.label}</h2>
      {error ? <Alert>{error}</Alert> : null}
      {msg ? <OkMsg>{msg}</OkMsg> : null}
      {loading ? <Loading /> : null}
      <div className="crm-card overflow-hidden p-2 sm:p-4">
        <div className="mb-2 grid grid-cols-7 gap-1 text-center text-[11px] font-semibold uppercase tracking-wide text-slate-500">
          {['Pn', 'Wt', 'Śr', 'Cz', 'Pt', 'So', 'Nd'].map((d) => (
            <div key={d}>{d}</div>
          ))}
        </div>
        <div className="grid grid-cols-7 gap-1 md:gap-2">
          {daysInMonth.map((cell) => {
            const list = cell.date ? byDay.get(cell.key) ?? [] : [];
            const expanded = expandedDays.has(cell.key);
            const visible = expanded ? list : list.slice(0, DAY_PREVIEW_LIMIT);
            const hiddenCount = Math.max(0, list.length - DAY_PREVIEW_LIMIT);
            return (
              <div
                key={cell.key}
                className={`rounded-lg border border-slate-100 p-1.5 ${
                  cell.date ? 'bg-white' : 'bg-slate-50/50'
                } ${expanded ? 'min-h-[7rem] overflow-y-auto max-h-64' : 'min-h-[5.5rem] sm:min-h-[7rem]'}`}
              >
                {cell.date ? (
                  <>
                    <div className="mb-1 text-xs font-bold text-slate-700">{cell.date.getDate()}</div>
                    <ul className="space-y-1">
                      {visible.map((t) => {
                        const isContact = t.kind === 'next_contact';
                        const name = clientLabel(t);
                        const time = t.due_at ? formatTime(t.due_at) : '';
                        return (
                          <li key={`${t.kind || 'task'}-${t.id}`}>
                            {isContact ? (
                              <Link
                                to={dealHref(t)}
                                className="block w-full rounded bg-emerald-50 px-1 py-0.5 text-left text-[11px] leading-snug text-emerald-900"
                                title={`Kontakt${time ? ` · ${time}` : ''}${name ? ` · ${name}` : ''}`.trim()}
                              >
                                <span className="block truncate font-semibold">
                                  Kontakt{time ? ` · ${time}` : ''}
                                </span>
                                {name ? <span className="block truncate text-[10px] font-normal text-emerald-800/90">{name}</span> : null}
                              </Link>
                            ) : (
                              <button
                                type="button"
                                onClick={() => void toggleDone(t)}
                                className={`block w-full rounded px-1 py-0.5 text-left text-[11px] leading-snug ${
                                  t.status === 'done'
                                    ? 'bg-slate-100 text-slate-400 line-through'
                                    : 'bg-hub-soft text-hub-dark'
                                }`}
                                title={time ? `${t.title} · ${time}${name ? ` · ${name}` : ''}` : `${t.title}${name ? ` · ${name}` : ''}`}
                              >
                                <span className="block truncate">{t.title}{time ? ` · ${time}` : ''}</span>
                                {name ? <span className="block truncate text-[10px] font-normal opacity-80">{name}</span> : null}
                              </button>
                            )}
                          </li>
                        );
                      })}
                      {hiddenCount > 0 ? (
                        <li>
                          <button
                            type="button"
                            className="w-full rounded py-0.5 text-left text-[10px] font-semibold text-slate-500 hover:bg-slate-50 hover:text-slate-700"
                            onClick={() =>
                              setExpandedDays((prev) => {
                                const next = new Set(prev);
                                if (next.has(cell.key)) next.delete(cell.key);
                                else next.add(cell.key);
                                return next;
                              })
                            }
                          >
                            {expanded ? 'Zwiń' : `Rozwiń (+${hiddenCount})`}
                          </button>
                        </li>
                      ) : null}
                    </ul>
                  </>
                ) : null}
              </div>
            );
          })}
        </div>
      </div>
    </section>
  );
}
