import { useEffect, useState } from 'react';
import { Link, useParams, useSearchParams } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { api, isReauthRequired, secureDownload } from '../api/client';
import { useAuth } from '../auth/AuthProvider';
import { useReauthConfirm } from '../auth/ReauthProvider';
import { Alert, Loading } from '../ui/status';
import { Select } from '../ui/Select';
import { PageHeading } from '../ui/PageHelp';
import { formatDateTimeCompact } from '../ui/formatDate';

export { ProgramFormPage } from './ProgramFormPage';

type ContactRow = { id: number; name: string; phone?: string; email?: string; deals_count?: number };

export function ContactsPage() {
  const { t } = useTranslation();
  const [q, setQ] = useState('');
  const [rows, setRows] = useState<ContactRow[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [sort, setSort] = useState<'name' | 'deals'>('name');

  useEffect(() => {
    const timer = setTimeout(() => {
      setLoading(true);
      void api<{ ok: boolean; contacts: ContactRow[] }>(`/api/contacts?q=${encodeURIComponent(q)}`)
        .then((r) => setRows(r.contacts ?? []))
        .catch((e: Error) => setError(e.message))
        .finally(() => setLoading(false));
    }, 200);
    return () => clearTimeout(timer);
  }, [q]);

  const sorted = [...rows].sort((a, b) => {
    if (sort === 'deals') return (b.deals_count ?? 0) - (a.deals_count ?? 0);
    return (a.name || '').localeCompare(b.name || '', undefined, { sensitivity: 'base' });
  });

  return (
    <section className="contacts-page space-y-6">
      <PageHeading
        eyebrow={t('contacts.eyebrow')}
        title={t('contacts.title')}
        lead={t('contacts.lead', { count: rows.length })}
        help={{
          why: t('contacts.helpWhy'),
          how: t('contacts.helpHow'),
        }}
        actions={
          <div className="flex w-full flex-col gap-2 sm:w-auto sm:flex-row">
            <Link to="/programy" className="crm-btn-primary !min-h-11 !px-4 text-center text-sm">
              {t('contacts.newLead')}
            </Link>
            <Link to="/deals/consulting" className="crm-btn-ghost !min-h-11 !px-4 text-center text-sm">
              {t('contacts.openLeads')}
            </Link>
          </div>
        }
      />

      <div className="contacts-toolbar crm-card flex flex-col gap-3 p-4 sm:flex-row sm:items-center">
        <label className="min-w-0 flex-1">
          <span className="sr-only">{t('contacts.search')}</span>
          <input
            type="search"
            className="crm-input !min-h-11 text-base"
            placeholder={t('contacts.searchPlaceholder')}
            autoComplete="off"
            value={q}
            onChange={(e) => setQ(e.target.value)}
          />
        </label>
        <div className="flex flex-wrap gap-2">
          <button type="button" className={`contacts-chip ${sort === 'name' ? 'is-active' : ''}`} onClick={() => setSort('name')}>
            A–Z
          </button>
          <button type="button" className={`contacts-chip ${sort === 'deals' ? 'is-active' : ''}`} onClick={() => setSort('deals')}>
            Liczba leadów
          </button>
        </div>
      </div>

      {error ? <Alert>{error}</Alert> : null}
      {loading ? <Loading /> : null}

      {!loading && sorted.length === 0 ? (
        <div className="crm-card px-5 py-12 text-center">
          <p className="text-sm text-slate-500">
            {q !== '' ? (
              t('contacts.emptySearch')
            ) : (
              <>
                {t('contacts.empty')}{' '}
                <Link to="/programy" className="font-semibold text-hub underline">
                  {t('contacts.createLead')}
                </Link>
              </>
            )}
          </p>
        </div>
      ) : null}

      {!loading && sorted.length > 0 ? (
        <ul className="contacts-grid">
          {sorted.map((c) => (
            <li key={c.id} className="contacts-card">
              <div className="contacts-card__top">
                <span className="contacts-card__id">#{c.id}</span>
                <span className="contacts-card__badge">
                  {t('contacts.deals', {
                    count: c.deals_count ?? 0,
                  })}
                </span>
              </div>
              <h2 className="contacts-card__name">{c.name || `Kontakt #${c.id}`}</h2>
              <dl className="contacts-card__meta">
                <div>
                  <dt>E-mail</dt>
                  <dd>{c.email || t('contacts.noEmail')}</dd>
                </div>
                <div>
                  <dt>Telefon</dt>
                  <dd>{c.phone || t('contacts.noPhone')}</dd>
                </div>
              </dl>
              <Link to={`/contacts/${c.id}`} className="contacts-card__cta">
                {t('contacts.details')}
              </Link>
            </li>
          ))}
        </ul>
      ) : null}
    </section>
  );
}

type ContactDeal = { id: number; title: string; stage_label: string; pipeline: string | null };

export function ContactDetailPage() {
  const { t } = useTranslation();
  const { id } = useParams();
  const { user } = useAuth();
  const confirmReauth = useReauthConfirm();
  const [data, setData] = useState<{
    contact: ContactRow;
    deals: ContactDeal[];
    installs?: {
      id: number;
      title?: string;
      scheduled_at?: string;
      address?: string;
      status?: string;
      deal_id?: number;
      pipeline?: string;
    }[];
    recentAudit?: { created_at?: string; display?: { actionLabel?: string; summary?: string }; dealTitle?: string }[];
  } | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    void api<{
      ok: boolean;
      contact: ContactRow;
      deals: ContactDeal[];
      installs?: {
        id: number;
        title?: string;
        scheduled_at?: string;
        address?: string;
        status?: string;
        deal_id?: number;
        pipeline?: string;
      }[];
      recentAudit?: { created_at?: string; display?: { actionLabel?: string; summary?: string }; dealTitle?: string }[];
    }>(`/api/contacts/${id}`)
      .then((r) =>
        setData({
          contact: r.contact,
          deals: r.deals ?? [],
          installs: r.installs ?? [],
          recentAudit: r.recentAudit ?? [],
        })
      )
      .catch((e: Error) => setError(e.message));
  }, [id]);

  if (error) return <Alert>{error}</Alert>;
  if (!data) return <Loading />;
  return (
    <section className="space-y-5">
      <PageHeading
        eyebrow={t('contacts.detailEyebrow')}
        title={data.contact.name || `Contact #${data.contact.id}`}
        lead={`${data.contact.email || t('contacts.noEmail')} · ${data.contact.phone || t('contacts.noPhone')}`}
        help={{
          why: t('contacts.detailHelpWhy'),
          how: t('contacts.detailHelpHow'),
        }}
        actions={
          <Link to="/contacts" className="crm-btn-ghost !min-h-10 !px-3 text-sm">
            {t('contacts.back')}
          </Link>
        }
      />
      <div className="crm-card overflow-hidden p-0">
        <div className="border-b border-slate-100 px-5 py-3.5">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <div className="crm-section-title">{t('contacts.dealsSection')}</div>
            {user?.is_admin ? (
              <button
                type="button"
                className="crm-btn-ghost !min-h-9 !px-3 text-sm"
                onClick={() => {
                  void (async () => {
                    const ok = await confirmReauth(
                      'rodo_erase',
                      'Eksport danych osobowych (RODO). Podaj hasło, którym logujesz się do CRM.'
                    );
                    if (!ok) return;
                    try {
                      await secureDownload(`/api/contacts/${data.contact.id}/rodo-export`);
                    } catch (e) {
                      if (!isReauthRequired(e)) setError(e instanceof Error ? e.message : 'Błąd eksportu');
                    }
                  })();
                }}
              >
                {t('contacts.rodoExport')}
              </button>
            ) : null}
          </div>
        </div>
        {data.deals.length === 0 ? (
          <p className="px-5 py-8 text-sm text-slate-500">{t('contacts.noDeals')}</p>
        ) : (
          <ul className="divide-y divide-slate-50">
            {data.deals.map((d) => (
              <li key={d.id} className="px-5 py-3.5">
                <Link className="font-semibold text-hub hover:underline" to={`/deals/${d.pipeline || 'consulting'}?deal=${d.id}`}>
                  #{d.id} {d.title} · {d.stage_label}
                </Link>
              </li>
            ))}
          </ul>
        )}
      </div>
      {data.installs && data.installs.length > 0 ? (
        <div className="crm-card overflow-hidden p-0">
          <div className="border-b border-slate-100 px-5 py-3.5">
            <div className="crm-section-title">Montaże</div>
          </div>
          <ul className="divide-y divide-slate-50">
            {data.installs.slice(0, 10).map((job) => (
              <li key={job.id} className="px-5 py-3.5 text-sm">
                <div className="flex flex-wrap items-baseline justify-between gap-2">
                  <p className="font-semibold text-hub-ink">{job.title || `Montaż #${job.id}`}</p>
                  {job.deal_id ? (
                    <Link
                      className="text-xs font-semibold text-hub hover:underline"
                      to={`/deals/${job.pipeline || 'consulting'}?deal=${job.deal_id}`}
                    >
                      Lead #{job.deal_id}
                    </Link>
                  ) : null}
                </div>
                <p className="mt-0.5 text-slate-600">
                  {[job.scheduled_at, job.address, job.status].filter(Boolean).join(' · ')}
                </p>
              </li>
            ))}
          </ul>
        </div>
      ) : null}

      {data.recentAudit && data.recentAudit.length > 0 ? (
        <div className="crm-card overflow-hidden p-0">
          <div className="border-b border-slate-100 px-5 py-3.5">
            <div className="crm-section-title">Ostatnia aktywność</div>
          </div>
          <ul className="divide-y divide-slate-50">
            {data.recentAudit.slice(0, 8).map((item, idx) => (
              <li key={`${item.created_at || idx}-${idx}`} className="px-5 py-3.5 text-sm">
                <p className="font-semibold text-hub-ink">{item.display?.actionLabel || 'Zmiana'}</p>
                <p className="mt-0.5 text-slate-600">{item.display?.summary || item.dealTitle || 'Bez opisu'}</p>
                {item.created_at ? <p className="mt-1 text-xs text-slate-400">{item.created_at}</p> : null}
              </li>
            ))}
          </ul>
        </div>
      ) : null}

      {user?.is_admin ? (
        <div className="crm-card overflow-hidden border border-red-200 p-0">
          <div className="border-b border-red-100 bg-red-50 px-5 py-3.5">
            <div className="crm-section-title text-red-700">Operacje RODO</div>
            <p className="mt-0.5 text-xs text-red-600">Operacje nieodwracalne. Wykonuj tylko na pisemny wniosek osoby lub decyzję DPO.</p>
          </div>
          <div className="px-5 py-4">
            <button
              type="button"
              className="crm-btn-ghost !min-h-10 !px-3 text-sm text-red-700 hover:bg-red-50"
              onClick={() => {
                void (async () => {
                  if (!window.confirm('Zanonimizować ten kontakt i wszystkie powiązane leady? Operacja jest NIEODWRACALNA.')) return;
                  const ok = await confirmReauth(
                    'rodo_erase',
                    'Anonimizacja kontaktu jest nieodwracalna. Podaj hasło, którym logujesz się do CRM.'
                  );
                  if (!ok) return;
                  try {
                    const r = await api<{ ok: boolean; message?: string }>('/api/rodo', {
                      method: 'POST',
                      body: JSON.stringify({ action: 'erase', contact_id: data.contact.id }),
                    });
                    window.alert(r.message || 'Zanonimizowano.');
                    window.location.reload();
                  } catch (e) {
                    if (!isReauthRequired(e)) setError(e instanceof Error ? e.message : 'Błąd anonimizacji');
                  }
                })();
              }}
            >
              Anonimizuj kontakt (art. 17 RODO)
            </button>
          </div>
        </div>
      ) : null}
    </section>
  );
}

type Notif = { id: string; title: string; preview?: string; href?: string; dealId?: number; pipelineSlug?: string; read?: boolean; date?: string };

const NOTIF_PAGE_SIZE = 50;

export function NotificationsPage() {
  const { t, i18n } = useTranslation();
  const { refresh } = useAuth();
  const [items, setItems] = useState<Notif[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [showAll, setShowAll] = useState(false);

  async function load() {
    const data = await api<{ ok: boolean; items: Notif[] }>('/api/notifications/history');
    setItems(data.items ?? []);
  }

  useEffect(() => {
    void load().catch((e: Error) => setError(e.message));
  }, []);

  function markRead(id: string) {
    setItems((prev) => prev.map((n) => (n.id === id ? { ...n, read: true } : n)));
    void api('/api/notifications/mark', { method: 'POST', body: JSON.stringify({ id }) })
      .then(() => void refresh())
      .catch(() => null);
  }

  const visible = showAll ? items : items.slice(0, NOTIF_PAGE_SIZE);
  const dateLocale = i18n.language?.startsWith('en') ? 'en-GB' : 'pl-PL';

  return (
    <section>
      <PageHeading
        eyebrow={t('notifications.eyebrow')}
        title={t('notifications.title')}
        lead={t('notifications.lead')}
        help={{
          why: t('notifications.helpWhy'),
          how: t('notifications.helpHow'),
        }}
        actions={
          <div className="flex flex-wrap gap-2">
            <button
              type="button"
              className="crm-btn-ghost !min-h-11 !px-4 text-sm"
              onClick={() =>
                void api('/api/notifications/mark', { method: 'POST', body: JSON.stringify({ all: true }) })
                  .then(() => load())
                  .then(() => refresh())
              }
            >
              {t('notifications.markAll')}
            </button>
          </div>
        }
      />
      {error ? <Alert>{error}</Alert> : null}
      <div className="crm-card overflow-hidden">
        <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 px-4 py-3">
          <p className="text-sm text-slate-600">{t('notifications.count', { count: items.length })}</p>
        </div>
        <ul className="divide-y divide-slate-50">
          {visible.map((n) => (
            <li key={n.id} className={`px-4 py-3.5 ${n.read ? '' : 'log-unread'}`}>
              <div className="flex flex-wrap items-start justify-between gap-1">
                <p className="text-sm font-semibold text-hub-ink">{n.title}</p>
                <div className="flex shrink-0 items-center gap-2">
                  {n.dealId ? (
                    <span className="text-xs font-medium text-slate-400">Lead #{n.dealId}</span>
                  ) : null}
                  {n.date ? (
                    <span className="text-xs text-slate-400">
                      {new Date(n.date).toLocaleString(dateLocale, { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' })}
                    </span>
                  ) : null}
                </div>
              </div>
              {n.preview ? <p className="mt-0.5 text-sm text-slate-500">{n.preview}</p> : null}
              {n.dealId ? (
                <Link
                  className="mt-1 inline-block text-sm font-semibold text-hub hover:underline"
                  to={
                    n.href && n.href.startsWith('/')
                      ? n.href
                      : `/deals/${n.pipelineSlug || 'consulting'}?deal=${n.dealId}`
                  }
                  onClick={() => { if (!n.read) markRead(n.id); }}
                >
                  {t('notifications.openLead')}
                </Link>
              ) : null}
            </li>
          ))}
        </ul>
        {items.length > NOTIF_PAGE_SIZE && !showAll ? (
          <div className="border-t border-slate-100 px-4 py-3 text-center">
            <button
              type="button"
              className="text-sm font-semibold text-hub hover:underline"
              onClick={() => setShowAll(true)}
            >
              {t('notifications.showAll', { count: items.length - NOTIF_PAGE_SIZE })}
            </button>
          </div>
        ) : null}
      </div>
    </section>
  );
}

export function ProgramyPage() {
  const { t } = useTranslation();
  const [rows, setRows] = useState<{ slug: string; label: string }[]>([]);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => {
    void api<{ ok: boolean; programs: typeof rows }>('/api/programy')
      .then((r) => setRows(r.programs ?? []))
      .catch((e: Error) => setError(e.message));
  }, []);
  return (
    <section>
      <PageHeading
        eyebrow={t('programs.eyebrow')}
        title={t('programs.title')}
        lead={t('programs.lead')}
        help={{
          why: t('programs.helpWhy'),
          how: t('programs.helpHow'),
        }}
      />
      {error ? <Alert>{error}</Alert> : null}
      <div className="mt-8 grid gap-3 sm:grid-cols-2">
        {rows.map((p) => (
          <Link
            key={p.slug}
            to={`/programy/${p.slug}`}
            className="crm-card group flex flex-col gap-1 p-5 no-underline transition hover:border-slate-300 hover:shadow-md"
          >
            <span className="text-base font-semibold text-hub-ink group-hover:text-hub">{p.label}</span>
            <span className="text-xs text-slate-500">{t('programs.fullForm')}</span>
          </Link>
        ))}
      </div>
    </section>
  );
}


// Kolory kolumn Kanban
const COL_COLORS: { bg: string; dot: string; text: string }[] = [
  { bg: 'rgba(59,130,246,.12)',  dot: '#3b82f6', text: '#3b82f6' },
  { bg: 'rgba(234,179,8,.12)',   dot: '#eab308', text: '#ca8a04' },
  { bg: 'rgba(168,85,247,.12)',  dot: '#a855f7', text: '#9333ea' },
  { bg: 'rgba(34,197,94,.12)',   dot: '#22c55e', text: '#16a34a' },
  { bg: 'rgba(239,68,68,.12)',   dot: '#ef4444', text: '#dc2626' },
  { bg: 'rgba(20,184,166,.12)',  dot: '#14b8a6', text: '#0d9488' },
  { bg: 'rgba(249,115,22,.12)',  dot: '#f97316', text: '#ea580c' },
  { bg: 'rgba(99,102,241,.12)',  dot: '#6366f1', text: '#4f46e5' },
];

function fmtKanban(iso?: string | null): string {
  if (!iso) return '';
  return formatDateTimeCompact(iso);
}

export function KanbanPage() {
  const { t } = useTranslation();
  const { pipelines } = useAuth();
  const [params, setParams] = useSearchParams();
  const pipeline = params.get('pipeline') || 'consulting';
  const [cols, setCols] = useState<{ id: string; title: string }[]>([]);
  const [deals, setDeals] = useState<{
    id: number; client_name: string; stage_id: string | null;
    date_create?: string | null; next_contact_at?: string | null; opportunity?: string | null;
  }[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [dragId, setDragId] = useState<number | null>(null);
  const [overCol, setOverCol] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    setLoading(true);
    void api<{ ok: boolean; columns: typeof cols; deals: typeof deals }>(
      `/api/kanban?pipeline=${encodeURIComponent(pipeline)}`
    )
      .then((r) => { setCols(r.columns ?? []); setDeals(r.deals ?? []); })
      .catch((e: Error) => setError(e.message))
      .finally(() => setLoading(false));
  }, [pipeline]);

  function matchesCol(stageId: string | null, colId: string): boolean {
    const a = stageId || '';
    if (a === colId) return true;
    if (a.endsWith(':' + colId)) return true;
    return (a.split(':').pop() || '') === (colId.split(':').pop() || '');
  }

  async function move(id: number, stage_id: string) {
    setError(null);
    const prevStage = deals.find((d) => d.id === id)?.stage_id ?? null;
    setDeals((prev) => prev.map((d) => (d.id === id ? { ...d, stage_id } : d)));
    try {
      await api(`/api/deals/${id}/stage`, { method: 'POST', body: JSON.stringify({ stage_id }) });
    } catch (e) {
      setDeals((prev) => prev.map((d) => (d.id === id ? { ...d, stage_id: prevStage } : d)));
      setError(e instanceof Error ? e.message : t('kanban.moveError'));
    }
  }

  return (
    <section className="space-y-5">
      <PageHeading
        eyebrow={t('kanban.eyebrow')}
        title={t('kanban.title')}
        lead={t('kanban.lead')}
        help={{
          why: t('kanban.helpWhy'),
          how: t('kanban.helpHow'),
        }}
      />
      {error ? <Alert>{error}</Alert> : null}

      <label className="block max-w-xs">
        <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-400">{t('kanban.program')}</span>
        <Select
          className="crm-input"
          value={pipeline}
          onChange={(e) => {
            const next = new URLSearchParams(params);
            next.set('pipeline', e.target.value);
            setParams(next, { replace: true });
          }}
        >
          {pipelines.filter((p) => p.canCreate !== false).map((p) => (
            <option key={p.slug} value={p.slug}>{p.label}</option>
          ))}
        </Select>
      </label>

      {loading ? <Loading /> : null}

      <div className={`kanban${dragId ? ' is-dragging' : ''}`}>
        {cols.map((c, ci) => {
          const color = COL_COLORS[ci % COL_COLORS.length]!;
          const colDeals = deals.filter((d) => matchesCol(d.stage_id, c.id));
          return (
            <div
              key={c.id}
              className={`kanban-col${overCol === c.id ? ' is-drop-target' : ''}`}
              style={{ '--col-dot': color.dot } as Record<string, string>}
              onDragOver={(e) => { e.preventDefault(); setOverCol(c.id); }}
              onDragLeave={() => setOverCol((cur) => (cur === c.id ? null : cur))}
              onDrop={(e) => {
                e.preventDefault();
                const id = Number(e.dataTransfer.getData('text/plain') || dragId || 0);
                if (id > 0) void move(id, c.id);
                setDragId(null); setOverCol(null);
              }}
            >
              {/* Nagłówek kolumny */}
              <div className="kanban-col-header">
                <span className="kanban-col-dot" style={{ background: color.dot }} />
                <span className="kanban-col-title" style={{ color: color.text }}>{c.title}</span>
                <span className="kanban-col-count">{colDeals.length}</span>
              </div>

              <div className="kanban-cards">
                {colDeals.map((d) => {
                  const overdue = !!(d.next_contact_at && new Date(d.next_contact_at) < new Date());
                  return (
                    <div
                      key={d.id}
                      className={`kanban-card${dragId === d.id ? ' is-dragging-card' : ''}${overdue ? ' is-overdue' : ''}`}
                      draggable
                      onDragStart={(e) => {
                        setDragId(d.id);
                        e.dataTransfer.setData('text/plain', String(d.id));
                        e.dataTransfer.effectAllowed = 'move';
                      }}
                      onDragEnd={() => { setDragId(null); setOverCol(null); }}
                    >
                      <div className="kanban-card-meta">
                        <span className="kanban-card-id">#{d.id}</span>
                        {d.date_create ? <span className="kanban-card-date">{fmtKanban(d.date_create)}</span> : null}
                      </div>
                      <Link
                        className="kanban-card-name"
                        to={`/deals/${pipeline}?deal=${d.id}`}
                        onClick={(e) => e.stopPropagation()}
                      >
                        {d.client_name}
                      </Link>
                      {d.next_contact_at ? (
                        <div className={`kanban-card-due${overdue ? ' is-overdue' : ''}`}>
                          <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                            <rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>
                          </svg>
                          {fmtKanban(d.next_contact_at)}
                        </div>
                      ) : null}
                      <div className="kanban-card-bar" style={{ background: color.dot }} />
                    </div>
                  );
                })}
                {colDeals.length === 0 ? (
                  <div className="kanban-empty">Upuść kartę tutaj</div>
                ) : null}
              </div>
            </div>
          );
        })}
      </div>
    </section>
  );
}

export function ExportPage() {
  const { t } = useTranslation();
  const { user } = useAuth();
  const confirmReauth = useReauthConfirm();
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  const rows: { path: string; label: string; adminOnly?: boolean }[] = [
    { path: '/api/export/csv', label: 'Wszystkie leady' },
    { path: '/api/export/csv?incomplete=1', label: 'Nieukończone checklisty' },
    { path: '/api/export/csv?ankieta_pending=1', label: 'Brak ankiety cz.2' },
    { path: '/api/export/csv?pipeline=consulting', label: 'Doradztwo' },
    { path: '/api/export/csv?pipeline=workshops', label: 'Szkolenia' },
    { path: '/api/export/activities', label: 'Aktywności' },
    { path: '/api/export/audit', label: 'Historia zmian', adminOnly: true },
  ];

  function reauthActionForPath(path: string): string {
    if (path.startsWith('/api/export/audit')) return 'export_audit';
    return 'bulk_export';
  }

  async function onDownload(path: string) {
    setError(null);
    const ok = await confirmReauth(reauthActionForPath(path), 'Podaj hasło, aby pobrać eksport danych.');
    if (!ok) return;
    setBusy(path);
    try {
      await secureDownload(path);
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Nie udało się pobrać pliku.');
    } finally {
      setBusy(null);
    }
  }

  return (
    <section className="space-y-5">
      <PageHeading
        eyebrow={t('exportPage.eyebrow')}
        title={t('exportPage.title')}
        lead={t('exportPage.lead')}
        help={{
          why: 'Raport do Excela / księgowości bez grzebania w bazie.',
          how: 'Kliknij wiersz — plik się pobierze. „Braki CP / ankieta” to leady Czystego Powietrza z nieuzupełnionymi polami.',
          who: 'Widzisz tyle, ile pozwala Twoja rola (handlowiec = swoje). Historia zmian tylko dla admina.',
        }}
      />
      {error ? <Alert>{error}</Alert> : null}
      <div className="crm-card divide-y divide-slate-100 p-0">
        {rows
          .filter((r) => !r.adminOnly || user?.is_admin)
          .map(({ path, label }) => (
            <button
              key={path}
              type="button"
              disabled={busy === path}
              className="block w-full px-5 py-3.5 text-left text-sm font-semibold text-hub-ink hover:bg-slate-50 hover:text-hub disabled:opacity-60"
              onClick={() => void onDownload(path)}
            >
              {busy === path ? 'Przygotowanie…' : label}
            </button>
          ))}
      </div>
    </section>
  );
}

export function AnalyticsPage() {
  const { t } = useTranslation();
  const [period, setPeriod] = useState('30');
  const { pipelines } = useAuth();
  const [program, setProgram] = useState('all');
  const [data, setData] = useState<{
    dealCount: number;
    wonTotal: number;
    lostTotal: number;
    openTotal: number;
    conversion: number;
    byProgram: { label: string; count: number; won: number; lost: number }[];
    wwwSpeed?: { sample: number; median_min: number | null; p90_min: number | null; under_15pct: number | null };
    loseReasons?: { reason: string; count: number }[];
  } | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    const qs = new URLSearchParams({ period, program });
    void api<{ ok: boolean } & NonNullable<typeof data>>(`/api/analytics/summary?${qs.toString()}`)
      .then(setData)
      .catch((e: Error) => setError(e.message));
  }, [period, program]);

  return (
    <section className="space-y-5">
      <PageHeading
        eyebrow={t('analyticsPage.eyebrow')}
        title={t('analyticsPage.title')}
        lead={t('analyticsPage.lead')}
        help={{
          why: 'Czy program żyje i czy biuro nie zasypuje zgłoszeń ze stron.',
          how: 'Wybierz okres i program. „Czas do pierwszego kontaktu” to minuty od zgłoszenia WWW do telefonu, maila albo spotkania.',
        }}
      />
      <div className="grid gap-3 sm:max-w-2xl sm:grid-cols-2">
        <label className="block">
          <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-400">Okres</span>
          <Select className="crm-input" value={period} onChange={(e) => setPeriod(e.target.value)}>
            <option value="7">7 dni</option>
            <option value="30">30 dni</option>
            <option value="90">90 dni</option>
            <option value="all">Wszystko</option>
          </Select>
        </label>
        <label className="block">
          <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-400">Program</span>
          <Select className="crm-input" value={program} onChange={(e) => setProgram(e.target.value)}>
            <option value="all">Wszystkie</option>
            {pipelines.map((p) => (
              <option key={p.slug} value={p.slug}>
                {p.label}
              </option>
            ))}
          </Select>
        </label>
      </div>
      {error ? <Alert>{error}</Alert> : null}
      {!data ? (
        <Loading />
      ) : (
        <>
          <div className="crm-kpi-strip">
            <div className="crm-kpi">
              <div className="kpi-label">Leady</div>
              <div className="kpi-value">{data.dealCount}</div>
            </div>
            <div className="crm-kpi">
              <div className="kpi-label">Wygrane</div>
              <div className="kpi-value">{data.wonTotal}</div>
            </div>
            <div className="crm-kpi">
              <div className="kpi-label">Odrzucone</div>
              <div className="kpi-value">{data.lostTotal}</div>
            </div>
            <div className="crm-kpi">
              <div className="kpi-label">Konwersja</div>
              <div className="kpi-value">{data.conversion}%</div>
            </div>
            {data.wwwSpeed && data.wwwSpeed.sample > 0 ? (
              <div className="crm-kpi">
                <div className="kpi-label">WWW — średni czas</div>
                <div className="kpi-value">{data.wwwSpeed.median_min} min</div>
              </div>
            ) : null}
            {data.wwwSpeed && data.wwwSpeed.under_15pct != null ? (
              <div className="crm-kpi">
                <div className="kpi-label">WWW w 15 min</div>
                <div className="kpi-value">{data.wwwSpeed.under_15pct}%</div>
              </div>
            ) : null}
          </div>
          {data.wwwSpeed && data.wwwSpeed.sample > 0 ? (
            <p className="text-xs text-slate-500">
              Czas do pierwszego kontaktu (WWW): {data.wwwSpeed.sample} zgłoszeń
              {data.wwwSpeed.p90_min != null
                ? ` · 9 na 10 oddzwoniło w ≤ ${data.wwwSpeed.p90_min} min`
                : ''}{' '}
              — od zgłoszenia do telefonu, maila albo spotkania.
            </p>
          ) : null}
          <div className="crm-card overflow-hidden p-0">
            <ul className="divide-y divide-slate-50">
              {data.byProgram.map((p) => (
                <li key={p.label} className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 px-5 py-3.5 text-sm">
                  <span className="font-semibold text-hub-ink">{p.label}</span>
                  <span className="text-slate-500">
                    leady: <b className="font-semibold text-slate-700">{p.count}</b> · wygrane:{' '}
                    <b className="font-semibold text-emerald-700">{p.won}</b> · odrzucone:{' '}
                    <b className="font-semibold text-rose-700">{p.lost}</b>
                  </span>
                </li>
              ))}
            </ul>
          </div>
          {data.loseReasons && data.loseReasons.length > 0 ? (
            <div className="crm-card overflow-hidden p-0">
              <div className="border-b border-slate-100 px-5 py-3 text-sm font-semibold text-hub-ink">
                Powody odrzuceń
              </div>
              <ul className="divide-y divide-slate-50">
                {data.loseReasons.map((r) => (
                  <li key={r.reason} className="flex justify-between gap-3 px-5 py-3 text-sm">
                    <span className="text-hub-ink">{r.reason}</span>
                    <span className="font-semibold text-slate-600">{r.count}</span>
                  </li>
                ))}
              </ul>
            </div>
          ) : null}
          <p>
            <button
              type="button"
              className="crm-btn-ghost inline-flex"
              onClick={() =>
                void secureDownload(`/api/export/analytics?period=${period}&program=${encodeURIComponent(program)}`).catch(
                  (e: Error) => setError(e.message)
                )
              }
            >
              Pobierz CSV
            </button>
          </p>
        </>
      )}
    </section>
  );
}


