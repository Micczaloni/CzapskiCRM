import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { api } from '../api/client';
import { useAuth } from '../auth/AuthProvider';
import { leadsHomePath } from '../layout/leadsHome';
import type { DashboardResponse, DashboardTodo } from '../types';
import { PageHelp } from '../ui/PageHelp';

function todoHref(t: DashboardTodo): string {
  if (t.href.startsWith('/')) return t.href;
  const m = /\/deals\/([a-z0-9\-]+).*[?&]deal=(\d+)/i.exec(t.href || '');
  if (m?.[1] && m[2]) return `/deals/${m[1]}?deal=${m[2]}`;
  return leadsHomePath();
}

export function DashboardPage() {
  const { t } = useTranslation();
  const { user, ready } = useAuth();
  const [data, setData] = useState<DashboardResponse | null>(null);
  const [news, setNews] = useState<{ id: string; title: string; body: string; date: string }[]>([]);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ready || !user) return;
    void api<DashboardResponse>('/api/dashboard')
      .then(setData)
      .catch((err: Error) => setError(err.message));
    void api<{ ok: boolean; unread: { id: string; title: string; body: string; date: string }[] }>('/api/news')
      .then((r) => setNews(r.unread ?? []))
      .catch(() => setNews([]));
  }, [ready, user]);

  const name = user?.name || user?.email?.split('@')[0] || '';
  const loading = data === null && !error;
  const stats = data?.stats;
  const unread = data?.unread ?? 0;
  const office = (data?.mode || (user?.can_see_all ? 'office' : 'sales')) === 'office';
  const leadsHome = leadsHomePath();
  const tasks = [...(data?.tasks ?? [])].sort((a, b) => {
    if (a.overdue && !b.overdue) return -1;
    if (!a.overdue && b.overdue) return 1;
    if (a.due_at && b.due_at) return a.due_at.localeCompare(b.due_at);
    if (a.due_at) return -1;
    if (b.due_at) return 1;
    return 0;
  });

  type Kpi = { label: string; value: string | number; hint: string; to: string; danger?: boolean };
  const kpis: Kpi[] = [
    {
      label: t('dashboard.kpiLeads'),
      value: stats?.deals ?? '—',
      hint: office ? t('dashboard.kpiLeadsHintOffice') : t('dashboard.kpiLeadsHintSales'),
      to: leadsHome,
    },
    {
      label: t('dashboard.kpiStale'),
      value: stats?.stale ?? '—',
      hint: office ? t('dashboard.kpiStaleHintOffice') : t('dashboard.kpiStaleHintSales'),
      to: leadsHome,
      danger: (stats?.stale ?? 0) > 0,
    },
    {
      label: (stats?.next_overdue ?? 0) > 0 ? t('dashboard.kpiContact') : t('dashboard.kpiTasks'),
      value: (stats?.next_overdue ?? 0) > 0 ? (stats?.next_overdue ?? 0) : (stats?.open_tasks ?? tasks.length),
      hint: (stats?.next_overdue ?? 0) > 0 ? t('dashboard.kpiContactHint') : t('dashboard.kpiTasksHint'),
      to: (stats?.next_overdue ?? 0) > 0 ? leadsHome : '/kalendarz',
      danger: (stats?.next_overdue ?? 0) > 0,
    },
    {
      label: t('dashboard.kpiMessages'),
      value: unread,
      hint: t('dashboard.kpiMessagesHint'),
      to: '/notifications',
      danger: unread > 0,
    },
  ];

  return (
    <section className="v2-dash animate-fade-up">
      <header className="v2-dash-hero">
        <p className="crm-eyebrow">{t('dashboard.eyebrow')}</p>
        <h1 className="flex flex-wrap items-center gap-2">
          <span>{t('dashboard.hello', { name: name ? `, ${name}` : '' })}</span>
          <PageHelp
            why={t('dashboard.helpWhy')}
            how={office ? t('dashboard.helpHowOffice') : t('dashboard.helpHowSales')}
            who={office ? t('dashboard.helpWhoOffice') : t('dashboard.helpWhoSales')}
          />
        </h1>
        <p>{office ? t('dashboard.leadOffice') : t('dashboard.leadSales')}</p>
        <div className="v2-rail-actions" style={{ marginTop: '0.85rem' }}>
          <Link to="/programy" className="crm-btn-primary text-sm inline-flex items-center gap-2">
            {t('dashboard.newLead')}
          </Link>
          <Link to={leadsHome} className="crm-btn-ghost text-sm">
            {t('dashboard.yourLeadsLink')}
          </Link>
          <Link to="/kanban" className="crm-btn-ghost text-sm">
            {t('nav.pipeline')}
          </Link>
          {office ? (
            <>
              <Link to="/biuro" className="crm-btn-ghost text-sm">
                {t('dashboard.assignment')}
              </Link>
              <Link to="/formularze" className="crm-btn-ghost text-sm">
                {t('dashboard.formsCode')}
              </Link>
            </>
          ) : null}
        </div>
      </header>

      {error ? (
        <p className="rounded-xl bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">
          {error}
        </p>
      ) : null}

      {office && user?.is_admin && data?.ops && (!data.ops.smtp || !data.ops.imap) ? (
        <div className="v2-panel" role="status">
          <div className="v2-panel__head">
            <div>
              <p className="v2-panel__title">{t('dashboard.mailTitle')}</p>
              <p className="v2-panel__sub">
                {!data.ops.smtp ? t('dashboard.mailSmtpOff') : null}
                {!data.ops.imap ? t('dashboard.mailImapOff') : null}
                {t('dashboard.mailOk')}
              </p>
            </div>
            <Link className="crm-btn-ghost text-sm" to="/poczta">
              {t('dashboard.mailConfig')}
            </Link>
          </div>
        </div>
      ) : null}

      <div className="v2-kpi-row" aria-busy={loading}>
        {loading
          ? Array.from({ length: 4 }).map((_, i) => (
              <div key={i} className="v2-kpi animate-pulse" aria-hidden="true">
                <div className="h-3 w-16 rounded bg-slate-200" />
                <div className="mt-2 h-7 w-12 rounded bg-slate-200" />
                <div className="mt-2 h-3 w-24 rounded bg-slate-200" />
              </div>
            ))
          : kpis.map((s) => (
              <Link
                key={s.label}
                to={s.to}
                className="v2-kpi"
                aria-label={`${s.label}: ${s.value} — ${s.hint}`}
                title={`${s.label}: ${s.value} — ${s.hint}`}
              >
                <div className="v2-kpi__label">{s.label}</div>
                <div className="v2-kpi__value" style={s.danger ? { color: 'var(--v2-danger)' } : undefined}>
                  {s.value}
                </div>
                <div className="v2-kpi__hint">{s.hint}</div>
              </Link>
            ))}
      </div>

      <div className="v2-dash-grid">
        <div className="v2-panel">
          <div className="v2-panel__head">
            <div>
              <h2 className="v2-panel__title">{t('dashboard.todo')}</h2>
              <p className="v2-panel__sub">{t('dashboard.todoHint')}</p>
            </div>
            <Link to={leadsHome} className="text-sm font-semibold text-hub hover:underline">
              {t('dashboard.yourLeadsLink')}
            </Link>
          </div>
          {!data ? (
            <p className="v2-empty">{t('common.loading')}</p>
          ) : data.todos.length === 0 ? (
            <div className="v2-empty">
              <p>{t('dashboard.nothingUrgent')}</p>
              <p style={{ marginTop: '0.5rem' }}>
                <Link to="/programy" className="font-semibold text-hub hover:underline">
                  {t('dashboard.newLead')}
                </Link>
              </p>
            </div>
          ) : (
            data.todos.slice(0, 10).map((item) => (
              <Link
                key={`${item.kind}-${item.dealId}-${item.href}`}
                to={todoHref(item)}
                className="v2-attention-item"
              >
                <div className="min-w-0">
                  <div className="v2-attention-item__title">{item.label}</div>
                  {item.dealId > 0 ? (
                    <div className="v2-attention-item__meta">Lead #{item.dealId}</div>
                  ) : null}
                </div>
                <span className="v2-badge">{t('common.open')}</span>
              </Link>
            ))
          )}
        </div>

        <div className="space-y-4">
          <div className="v2-panel">
            <div className="v2-panel__head">
              <div>
                <h2 className="v2-panel__title">{t('dashboard.yourTasks')}</h2>
                <p className="v2-panel__sub">{t('dashboard.yourTasksHint')}</p>
              </div>
              <Link to="/kalendarz" className="text-sm font-semibold text-hub hover:underline">
                {t('nav.calendar')}
              </Link>
            </div>
            {loading ? (
              <p className="v2-empty">{t('common.loading')}</p>
            ) : tasks.length === 0 ? (
              <p className="v2-empty">{t('dashboard.noTasks')}</p>
            ) : (
              tasks.slice(0, 8).map((task) => (
                <Link
                  key={task.id}
                  to={task.href || `/deals/consulting?deal=${task.deal_id}`}
                  className="v2-attention-item"
                >
                  <div className="min-w-0">
                    <div className="v2-attention-item__title">{task.title}</div>
                    <div className="v2-attention-item__meta">
                      {task.deal_title || `Lead #${task.deal_id}`}
                      {task.due_at ? ` · ${task.due_at.slice(0, 10)}` : ''}
                    </div>
                  </div>
                  {task.overdue ? (
                    <span className="v2-badge v2-badge--danger">{t('dashboard.overdue')}</span>
                  ) : (
                    <span className="v2-badge">{t('common.open')}</span>
                  )}
                </Link>
              ))
            )}
          </div>

          {news.length > 0 ? (
            <div className="v2-panel">
              <div className="v2-panel__head">
                <div>
                  <h2 className="v2-panel__title">{t('dashboard.news')}</h2>
                  <p className="v2-panel__sub">{t('dashboard.newsUnread', { count: news.length })}</p>
                </div>
              </div>
              <ul className="divide-y divide-slate-50">
                {news.slice(0, 3).map((item) => (
                  <li key={item.id} className="space-y-2 px-4 py-3.5">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                      <p className="text-sm font-semibold text-hub-ink">{item.title}</p>
                      <span className="text-xs text-slate-400">{item.date}</span>
                    </div>
                    <p className="text-sm text-slate-600">{item.body}</p>
                    <button
                      type="button"
                      className="crm-btn-ghost !min-h-9 !px-3 text-sm"
                      onClick={() =>
                        void api('/api/news', { method: 'POST', body: JSON.stringify({ news_id: item.id }) }).then(() =>
                          setNews((prev) => prev.filter((n) => n.id !== item.id))
                        )
                      }
                    >
                      {t('dashboard.markRead')}
                    </button>
                  </li>
                ))}
              </ul>
            </div>
          ) : null}

          {data?.featured && data.featured.length > 0 ? (
            <div className="v2-panel">
              <div className="v2-panel__head">
                <div>
                  <h2 className="v2-panel__title">{t('dashboard.yourPrograms')}</h2>
                  <p className="v2-panel__sub">{t('dashboard.todoHint')}</p>
                </div>
              </div>
              <div className="v2-rail-actions" style={{ padding: '0.9rem 1.1rem 1.1rem' }}>
                {data.featured.map((p) => (
                  <Link key={p.slug} to={`/deals/${p.slug}`} className="crm-btn-ghost text-sm">
                    {p.shortLabel || p.label}
                  </Link>
                ))}
              </div>
            </div>
          ) : null}
        </div>
      </div>
    </section>
  );
}
