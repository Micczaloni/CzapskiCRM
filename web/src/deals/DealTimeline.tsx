import { FormEvent, useEffect, useMemo, useRef, useState } from 'react';
import { ConfirmDialog } from '../ui/ConfirmDialog';
import { formatDateTime } from '../ui/formatDate';

const KIND_ICONS: Record<string, { path: string; color: string }> = {
  call:    { color: '#22c55e', path: 'M2.25 6.338c0-.966.784-1.75 1.75-1.75h2.186c.387 0 .733.227.894.583l1.178 2.619a.983.983 0 01-.218 1.095l-.92.862a10.017 10.017 0 004.163 4.164l.862-.921a.983.983 0 011.095-.218l2.619 1.178c.356.16.583.507.583.894v2.186A1.75 1.75 0 0115.75 18C8.232 18 2.25 12.018 2.25 4.5v-.162z' },
  email:   { color: '#3b82f6', path: 'M21.75 6.75v10.5a2.25 2.25 0 01-2.25 2.25h-15a2.25 2.25 0 01-2.25-2.25V6.75m19.5 0A2.25 2.25 0 0019.5 4.5h-15a2.25 2.25 0 00-2.25 2.25m19.5 0v.243a2.25 2.25 0 01-1.07 1.916l-7.5 4.615a2.25 2.25 0 01-2.36 0L3.32 8.91a2.25 2.25 0 01-1.07-1.916V6.75' },
  meeting: { color: '#f59e0b', path: 'M18 18.72a9.094 9.094 0 003.741-.479 3 3 0 00-4.682-2.72m.94 3.198l.001.031c0 .225-.012.447-.037.666A11.944 11.944 0 0112 21c-2.17 0-4.207-.576-5.963-1.584A6.062 6.062 0 016 18.719m12 0a5.971 5.971 0 00-.941-3.197m0 0A5.995 5.995 0 0012 12.75a5.995 5.995 0 00-5.058 2.772m0 0a3 3 0 00-4.681 2.72 8.986 8.986 0 003.74.477m.94-3.197a5.971 5.971 0 00-.94 3.197M15 6.75a3 3 0 11-6 0 3 3 0 016 0zm6 3a2.25 2.25 0 11-4.5 0 2.25 2.25 0 014.5 0zm-13.5 0a2.25 2.25 0 11-4.5 0 2.25 2.25 0 014.5 0z' },
  note:    { color: '#8b5cf6', path: 'M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L10.582 16.07a4.5 4.5 0 01-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 011.13-1.897l8.932-8.931zm0 0L19.5 7.125M18 14v4.75A2.25 2.25 0 0115.75 21H5.25A2.25 2.25 0 013 18.75V8.25A2.25 2.25 0 015.25 6H10' },
  comment: { color: '#0ea5e9', path: 'M7.5 8.25h9m-9 3H12m-9.75 1.51c0 1.6 1.123 2.994 2.707 3.227 1.129.166 2.27.293 3.423.379.35.026.67.21.865.501L12 21l2.755-4.133a1.14 1.14 0 01.865-.501 48.172 48.172 0 003.423-.379c1.584-.233 2.707-1.626 2.707-3.228V6.741c0-1.602-1.123-2.995-2.707-3.228A48.394 48.394 0 0012 3c-2.392 0-4.744.175-7.043.513C3.373 3.746 2.25 5.14 2.25 6.741v6.018z' },
  task:    { color: '#14b8a6', path: 'M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z' },
  install: { color: '#f97316', path: 'M11.42 15.17L17.25 21A2.652 2.652 0 0021 17.25l-5.877-5.877M11.42 15.17l2.496-3.03c.317-.384.74-.626 1.208-.766M11.42 15.17l-4.655 5.653a2.548 2.548 0 11-3.586-3.586l6.837-5.63m5.108-.233c.55-.164 1.163-.188 1.743-.14a4.5 4.5 0 004.486-6.336l-3.276 3.277a3.004 3.004 0 01-2.25-2.25l3.276-3.276a4.5 4.5 0 00-6.336 4.486c.091 1.076-.071 2.264-.904 2.95l-.102.085m-1.745 1.437L5.909 7.5H4.5L2.25 3.75l1.5-.75L7.5 3v1.5M2.25 7.5l.5.5' },
  stage_change: { color: '#64748b', path: 'M7.5 21L3 16.5m0 0L7.5 12M3 16.5h13.5m0-13.5L21 7.5m0 0L16.5 12M21 7.5H7.5' },
  admin_stage: { color: '#64748b', path: 'M7.5 21L3 16.5m0 0L7.5 12M3 16.5h13.5m0-13.5L21 7.5m0 0L16.5 12M21 7.5H7.5' },
  lead_assign: { color: '#64748b', path: 'M15.75 6a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0zM4.501 20.118a7.5 7.5 0 0114.998 0A17.933 17.933 0 0112 21.75c-2.676 0-5.216-.584-7.499-1.632z' },
};

function KindIcon({ kind }: { kind: string }) {
  const ic = KIND_ICONS[kind] ?? KIND_ICONS['note']!;
  return (
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke={ic.color} strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true" style={{ flexShrink: 0 }}>
      <path d={ic.path} />
    </svg>
  );
}

const KIND_OPTIONS = [
  { value: 'call',    label: 'Telefon'   },
  { value: 'email',   label: 'E-mail'    },
  { value: 'meeting', label: 'Spotkanie' },
  { value: 'note',    label: 'Notatka'   },
];

// Custom dropdown — pełna kontrola ikony + tekstu + strzałki
function KindSelect({ value, onChange }: { value: string; onChange: (v: string) => void }) {
  const [open, setOpen] = useState(false);
  const ref = useRef<HTMLDivElement>(null);
  const selected = KIND_OPTIONS.find(o => o.value === value) ?? KIND_OPTIONS[0]!;

  useEffect(() => {
    if (!open) return;
    const handler = (e: MouseEvent) => {
      if (ref.current && !ref.current.contains(e.target as Node)) setOpen(false);
    };
    document.addEventListener('mousedown', handler);
    return () => document.removeEventListener('mousedown', handler);
  }, [open]);

  return (
    <div ref={ref} style={{ position: 'relative' }}>
      <button
        type="button"
        id="tl-kind"
        aria-haspopup="listbox"
        aria-expanded={open}
        onClick={() => setOpen(v => !v)}
        style={{
          display: 'flex',
          alignItems: 'center',
          gap: '0.5rem',
          width: '100%',
          minHeight: '2.5rem',
          padding: '0 0.625rem',
          background: '#fff',
          border: '1px solid #e2e8f0',
          borderRadius: '0.5rem',
          cursor: 'pointer',
          fontSize: '0.875rem',
          color: '#0f172a',
          boxShadow: '0 1px 2px rgba(0,0,0,.05)',
          transition: 'border-color .12s',
        }}
      >
        <KindIcon kind={value} />
        <span style={{ flex: 1, textAlign: 'left', whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' }}>
          {selected.label}
        </span>
        {/* strzałka z odstępem od prawej */}
        <svg
          width="14" height="14" viewBox="0 0 24 24" fill="none"
          stroke="#94a3b8" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round"
          aria-hidden="true"
          style={{ flexShrink: 0, marginRight: '0.125rem', transition: 'transform .15s', transform: open ? 'rotate(180deg)' : 'rotate(0deg)' }}
        >
          <path d="M6 9l6 6 6-6" />
        </svg>
      </button>

      {open && (
        <ul
          role="listbox"
          aria-label="Rodzaj aktywności"
          style={{
            position: 'absolute',
            top: 'calc(100% + 4px)',
            left: 0,
            right: 0,
            zIndex: 50,
            background: '#fff',
            border: '1px solid #e2e8f0',
            borderRadius: '0.625rem',
            boxShadow: '0 8px 24px rgba(0,0,0,.12)',
            padding: '0.25rem',
            margin: 0,
            listStyle: 'none',
          }}
        >
          {KIND_OPTIONS.map(opt => (
            <li key={opt.value} role="option" aria-selected={opt.value === value}>
              <button
                type="button"
                onClick={() => { onChange(opt.value); setOpen(false); }}
                style={{
                  display: 'flex',
                  alignItems: 'center',
                  gap: '0.5rem',
                  width: '100%',
                  padding: '0.45rem 0.625rem',
                  background: opt.value === value ? '#f0fdf4' : 'none',
                  border: 'none',
                  borderRadius: '0.375rem',
                  cursor: 'pointer',
                  fontSize: '0.875rem',
                  color: '#0f172a',
                  textAlign: 'left',
                }}
              >
                <KindIcon kind={opt.value} />
                <span>{opt.label}</span>
              </button>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}

const TIMELINE_PAGE = 20;

export type TimelineItem = {
  id: number;
  kind: string;
  kind_label?: string;
  happened_at: string;
  note?: string;
  created_by?: string;
};

/** Zunifikowany wpis z GET /api/deals/{id}/activity */
export type ActivityFeedItem = {
  id: string;
  source?: string;
  kind: string;
  kind_label?: string;
  title?: string;
  summary?: string;
  by?: string;
  at?: string;
  deletable_id?: number | null;
};

function fmt(iso?: string): string {
  if (!iso) return '';
  return formatDateTime(iso);
}

function iconKind(kind: string): string {
  if (KIND_ICONS[kind]) return kind;
  if (kind.includes('stage')) return 'stage_change';
  if (kind.includes('assign')) return 'lead_assign';
  if (kind.includes('mail') || kind.includes('email')) return 'email';
  return 'note';
}

export function DealTimelinePanel({
  items,
  busy,
  onAdd,
  onDelete,
}: {
  items: ActivityFeedItem[] | TimelineItem[];
  busy?: boolean;
  onAdd: (kind: string, note: string, happenedAt: string) => void;
  onDelete?: (id: number) => void;
}) {
  const [kind, setKind] = useState('call');
  const [note, setNote] = useState('');
  const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);
  // DRW-09: lazy timeline — pokazuj ostatnie N, rozwiń na żądanie
  const [showAll, setShowAll] = useState(false);
  const visibleItems = useMemo(
    () => (showAll || items.length <= TIMELINE_PAGE ? items : items.slice(0, TIMELINE_PAGE)),
    [items, showAll],
  );

  function submit(e: FormEvent) {
    e.preventDefault();
    onAdd(kind, note.trim(), new Date().toISOString());
    setNote('');
  }

  return (
    <div className="space-y-3">
      <p className="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Oś czasu</p>
      <form className="space-y-2" onSubmit={submit}>
        <div className="flex flex-col gap-2 sm:flex-row sm:items-end">
          <div className="flex flex-col gap-0.5 sm:w-44">
            <label htmlFor="tl-kind" className="text-xs font-medium text-slate-500">Rodzaj</label>
            <KindSelect value={kind} onChange={setKind} />
          </div>
          <div className="flex flex-1 flex-col gap-0.5">
            <label htmlFor="tl-note" className="text-xs font-medium text-slate-500">Krótki opis (opcjonalny)</label>
            <input
              id="tl-note"
              className="crm-input !min-h-10 text-sm"
              value={note}
              onChange={(e) => setNote(e.target.value)}
              placeholder="np. umówione spotkanie na wtorek…"
              maxLength={2000}
            />
          </div>
          <button className="crm-btn-primary !min-h-10 shrink-0 text-sm" type="submit" disabled={busy}>
            Dodaj
          </button>
        </div>
      </form>
      {items.length === 0 ? (
        <p className="text-xs text-slate-400">Brak aktywności — zapisz telefon albo spotkanie z godziną.</p>
      ) : (
        <>
          {!showAll && items.length > TIMELINE_PAGE ? (
            <button
              type="button"
              className="w-full rounded-lg bg-slate-50 py-1.5 text-xs font-semibold text-slate-500 hover:bg-slate-100 hover:text-slate-700 transition-colors"
              onClick={() => setShowAll(true)}
            >
              Pokaż starsze ({items.length - TIMELINE_PAGE} ukrytych)
            </button>
          ) : null}
          <ul className="space-y-1.5">
            {visibleItems.map((raw) => {
              const it = raw as ActivityFeedItem & TimelineItem;
              const at = it.at || it.happened_at;
              const body = it.summary || it.note || '';
              const label = it.kind_label || it.title || it.kind;
              const delId = typeof it.deletable_id === 'number' && it.deletable_id > 0
                ? it.deletable_id
                : typeof it.id === 'number'
                  ? it.id
                  : null;
              return (
                <li key={String(it.id)} className="flex flex-wrap items-start justify-between gap-2 rounded-xl bg-slate-50 px-3 py-2 text-sm">
                  <div className="min-w-0 flex items-start gap-2">
                    <span className="mt-0.5 shrink-0"><KindIcon kind={iconKind(it.kind)} /></span>
                    <div className="min-w-0">
                      <span className="font-semibold text-hub-ink">{label}</span>
                      <span className="ml-2 text-[11px] text-slate-400">{fmt(at)}</span>
                      {body ? <p className="mt-0.5 whitespace-pre-wrap text-slate-700">{body}</p> : null}
                      {it.by ? <p className="mt-0.5 text-[11px] text-slate-400">{it.by}</p> : null}
                    </div>
                  </div>
                  {onDelete && delId != null ? (
                    <button type="button" className="text-xs text-slate-400 hover:text-red-600 shrink-0" onClick={() => setConfirmDeleteId(delId)}>
                      Usuń
                    </button>
                  ) : null}
                </li>
              );
            })}
          </ul>
          {showAll && items.length > TIMELINE_PAGE ? (
            <button
              type="button"
              className="w-full rounded-lg bg-slate-50 py-1.5 text-xs font-semibold text-slate-500 hover:bg-slate-100 transition-colors"
              onClick={() => setShowAll(false)}
            >
              Zwiń starsze
            </button>
          ) : null}
        </>
      )}
      {confirmDeleteId !== null ? (
        <ConfirmDialog
          open
          title="Usuń aktywność"
          description="Tej operacji nie można cofnąć. Wpis zostanie trwale usunięty z historii leada."
          confirmLabel="Usuń"
          danger
          onConfirm={() => {
            if (onDelete) onDelete(confirmDeleteId);
            setConfirmDeleteId(null);
          }}
          onCancel={() => setConfirmDeleteId(null)}
        />
      ) : null}
    </div>
  );
}

export function toDatetimeLocal(iso?: string | null): string {
  if (!iso) return '';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return iso.slice(0, 16);
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

export function isOverdue(iso?: string | null): boolean {
  if (!iso) return false;
  const t = new Date(iso).getTime();
  return !Number.isNaN(t) && t < Date.now();
}
