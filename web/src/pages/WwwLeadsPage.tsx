import { FormEvent, useEffect, useMemo, useRef, useState } from 'react';
import { Link, useParams, useSearchParams } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { api, ApiError } from '../api/client';
import { useAuth } from '../auth/AuthProvider';
import type { DealComment } from '../types';
import { Alert, Loading, OkMsg } from '../ui/status';
import { Select } from '../ui/Select';
import { PageHelp } from '../ui/PageHelp';
import { DealDrawer } from '../deals/DealDrawer';
import { DealTimelinePanel, isOverdue, toDatetimeLocal, type TimelineItem } from '../deals/DealTimeline';
import { formatDateTime, formatRelativeShort, formatRelativeWithExact } from '../ui/formatDate';
import { rememberPipeline } from '../layout/leadsHome';
import './www-inbox.css';

export const INBOX_PIPELINES = ['consulting', 'workshops'] as const;
export type InboxPipeline = (typeof INBOX_PIPELINES)[number];

type WwwLeadRow = {
  id: number;
  title: string;
  partner_email?: string;
  partner_name?: string;
  stage_id?: string;
  stage_label?: string;
  date_create?: string;
  date_modify?: string;
  source_host?: string;
  source_path?: string;
  source_url?: string;
  source_owner?: string;
  message?: string;
  client_name?: string;
  client_phone?: string;
  client_email?: string;
  duplicate?: boolean;
  duplicate_ids?: number[];
  utm?: Record<string, string>;
  next_contact_at?: string | null;
  lose_reason?: string;
  sla_days?: number;
  wait_min?: number;
  claim?: { by: string; at: string; active: boolean } | null;
};

type StageCol = { id: string; title: string; subtitle?: string };
type SalesUser = { email: string; display_name?: string | null };
type EmailTplOpt = { id: number; name: string; subject?: string };

function fmtWhen(iso?: string): string {
  if (!iso) return '';
  return formatDateTime(iso);
}

function telHref(phone: string): string {
  return `tel:${phone.replace(/[^\d+]/g, '') || phone}`;
}

function waHref(phone: string): string | null {
  let digits = phone.replace(/\D+/g, '');
  if (digits.length < 9) return null;
  if (digits.startsWith('00')) digits = digits.slice(2);
  if (digits.length === 9) digits = '48' + digits;
  return `https://wa.me/${digits}`;
}

function bareStage(id: string): string {
  const i = id.indexOf(':');
  return i >= 0 ? id.slice(i + 1) : id;
}

function stageCount(chipId: string, counts: Record<string, number>): number {
  if (counts[chipId] != null) return counts[chipId];
  const bare = bareStage(chipId);
  let n = 0;
  for (const [k, v] of Object.entries(counts)) {
    if (bareStage(k) === bare) n += v;
  }
  return n;
}

function stageTone(id?: string): string {
  const b = bareStage(id || 'NEW');
  if (b === 'NEW') return 's-new';
  if (b === 'IN_PROCESS') return 's-work';
  if (b === 'PREPARATION') return 's-offer';
  if (b === 'EXECUTING') return 's-run';
  if (b === 'WON') return 's-won';
  if (b === 'LOSE' || b === 'LOST' || b === 'JUNK') return 's-lose';
  return 's-other';
}

function sourceLabel(d: Pick<WwwLeadRow, 'source_host' | 'source_path'>): string {
  if (!d.source_host) return '';
  return d.source_host + (d.source_path && d.source_path !== '/' ? d.source_path : '');
}

function initials(name?: string): string {
  const parts = (name || '').trim().split(/\s+/).filter(Boolean);
  if (parts.length === 0) return '#';
  const a = parts[0] || '';
  const b = parts[1] || a;
  if (parts.length === 1) return a.slice(0, 2).toUpperCase();
  return ((a[0] || '') + (b[0] || '')).toUpperCase() || '#';
}

function fmtRel(iso?: string): string {
  return formatRelativeShort(iso);
}

function fmtRelTitle(iso?: string): string {
  return formatRelativeWithExact(iso);
}

function waitMinutes(d: WwwLeadRow): number {
  if (typeof d.wait_min === 'number') return d.wait_min;
  if (!d.date_create) return 0;
  const t = new Date(d.date_create).getTime();
  if (Number.isNaN(t)) return 0;
  return Math.max(0, Math.floor((Date.now() - t) / 60000));
}

function slaKind(d: WwwLeadRow): 'ok' | 'warn' | 'bad' | '' {
  if (bareStage(d.stage_id || 'NEW') !== 'NEW') return '';
  const m = waitMinutes(d);
  if (m < 15) return 'ok';
  if (m < 60) return 'warn';
  return 'bad';
}

function slaText(mins: number): string {
  if (mins < 60) return `${mins} min`;
  const h = Math.floor(mins / 60);
  if (h < 24) return `${h} godz.`;
  return `${Math.floor(h / 24)} d`;
}

function isHot(d: WwwLeadRow): boolean {
  return slaKind(d) === 'bad' || slaKind(d) === 'warn' || isOverdue(d.next_contact_at);
}

const LOSE_REASONS = [
  'Nie odbiera',
  'Nie zainteresowany',
  'Za drogo',
  'Konkurencja',
  'Błędny numer',
  'Spam / test',
  'Inne',
];

export function ProgramInboxPage() {
  const { t } = useTranslation();
  const { slug: rawSlug = 'consulting' } = useParams();
  const slug = (INBOX_PIPELINES.includes(rawSlug as InboxPipeline) ? rawSlug : 'consulting') as InboxPipeline;
  const { user } = useAuth();
  const [params, setParams] = useSearchParams();
  const [rows, setRows] = useState<WwwLeadRow[]>([]);
  const [users, setUsers] = useState<SalesUser[]>([]);
  const [sources, setSources] = useState<{ host: string; count: number }[]>([]);
  const [stages, setStages] = useState<StageCol[]>([]);
  const [stageCounts, setStageCounts] = useState<Record<string, number>>({});
  const [error, setError] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  const [q, setQ] = useState(() => params.get('q') || '');
  const [qDebounced, setQDebounced] = useState(() => params.get('q') || '');
  const [partner, setPartner] = useState(() => params.get('partner') || '');
  const [source, setSource] = useState(() => params.get('source') || '');
  const [scopedHosts, setScopedHosts] = useState<string[] | null>(null);
  const [sort, setSort] = useState(() => params.get('sort') || 'queue');
  const [hotOnly, setHotOnly] = useState(false);
  const [templates, setTemplates] = useState<{ id: number; title: string; body: string }[]>([]);
  const [emailTemplates, setEmailTemplates] = useState<EmailTplOpt[]>([]);
  const [coordinator, setCoordinator] = useState('');
  const [smtpEnabled, setSmtpEnabled] = useState(false);
  const [drawerId, setDrawerId] = useState<number | null>(null);
  const [drawerTab, setDrawerTab] = useState<'info' | 'check'>('info');
  const [emailTplId, setEmailTplId] = useState('');
  const [loseReason, setLoseReason] = useState('Nie zainteresowany');
  const [stage, setStage] = useState(() => params.get('stage') ?? '');
  const [page, setPage] = useState(1);
  const [total, setTotal] = useState(0);
  const [unassigned, setUnassigned] = useState(0);
  const [mineCount, setMineCount] = useState(0);
  const [selectedId, setSelectedId] = useState<number | null>(() => {
    const n = Number(params.get('deal') || 0);
    return n > 0 ? n : null;
  });
  const [assignEmail, setAssignEmail] = useState('');
  const [comments, setComments] = useState<DealComment[]>([]);
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [ready, setReady] = useState(false);
  const [copied, setCopied] = useState<string | null>(null);
  const [busyKind, setBusyKind] = useState<string | null>(null);
  const [timeline, setTimeline] = useState<TimelineItem[]>([]);
  const [nextAt, setNextAt] = useState('');
  const listRef = useRef<HTMLUListElement | null>(null);
  const searchRef = useRef<HTMLInputElement | null>(null);
  const paneFetchRef = useRef(0);
  const perPage = 40;
  const apiBase = `/api/inbox/${encodeURIComponent(slug)}`;
  const showSourceFilter = ['ai', 'energetyka', 'step', 'inne'].includes(slug);

  const dealPin = params.get('deal') || '';

  useEffect(() => {
    rememberPipeline(slug);
    setStage('');
    setPartner('');
    setSource('');
    setQ('');
    setQDebounced('');
    setHotOnly(false);
    setPage(1);
  }, [slug]);

  useEffect(() => {
    const pin = Number(dealPin || 0);
    if (pin > 0) setSelectedId(pin);
  }, [dealPin, slug]);

  const selected = useMemo(() => rows.find((r) => r.id === selectedId) ?? null, [rows, selectedId]);
  const allCount = Object.values(stageCounts).reduce((a, b) => a + b, 0);
  const isMine = !!selected?.partner_email && selected.partner_email.toLowerCase() === (user?.email || '').toLowerCase();

  useEffect(() => {
    const t = window.setTimeout(() => {
      setQDebounced(q.trim());
      setPage(1);
    }, 320);
    return () => window.clearTimeout(t);
  }, [q]);

  useEffect(() => {
    const next = new URLSearchParams();
    if (stage) next.set('stage', stage);
    if (partner) next.set('partner', partner);
    if (source) next.set('source', source);
    if (qDebounced) next.set('q', qDebounced);
    if (sort && sort !== 'queue') next.set('sort', sort);
    if (selectedId) next.set('deal', String(selectedId));
    setParams(next, { replace: true });
  }, [stage, partner, source, qDebounced, selectedId, sort, setParams]);

  async function load() {
    const r = await api<{
      ok: boolean;
      rows: WwwLeadRow[];
      salesUsers: SalesUser[];
      sources?: { host: string; count: number }[];
      stages?: StageCol[];
      stageCounts?: Record<string, number>;
      total?: number;
      unassignedCount?: number;
      mineCount?: number;
      templates?: { id: number; title: string; body: string }[];
      emailTemplates?: EmailTplOpt[];
      scoped_hosts?: string[] | null;
      coordinator?: string;
      smtpEnabled?: boolean;
    }>(
      `${apiBase}?page=${page}&q=${encodeURIComponent(qDebounced)}&partner=${encodeURIComponent(partner)}&source=${encodeURIComponent(source)}&stage=${encodeURIComponent(stage)}&sort=${encodeURIComponent(sort)}`
    );
    const nextRows = r.rows ?? [];
    setRows(nextRows);
    setUsers(r.salesUsers ?? []);
    setSources(r.sources ?? []);
    setStages(r.stages ?? []);
    setStageCounts(r.stageCounts ?? {});
    setTotal(r.total ?? 0);
    setUnassigned(r.unassignedCount ?? 0);
    setMineCount(r.mineCount ?? 0);
    if (r.scoped_hosts !== undefined) setScopedHosts(r.scoped_hosts);
    if (r.templates) setTemplates(r.templates);
    if (r.emailTemplates) setEmailTemplates(r.emailTemplates);
    setCoordinator(r.coordinator ?? '');
    setSmtpEnabled(!!r.smtpEnabled);
    setReady(true);
    return nextRows;
  }

  useEffect(() => {
    void (async () => {
      try {
        const pin = Number(dealPin || 0);
        const nextRows = await load();
        if (pin > 0 && !nextRows.some((r) => r.id === pin)) {
          const r = await api<{
            ok: boolean;
            rows: WwwLeadRow[];
          }>(
            `${apiBase}?page=1&q=${encodeURIComponent(String(pin))}&partner=${encodeURIComponent(partner)}&source=${encodeURIComponent(source)}&stage=${encodeURIComponent(stage)}&sort=${encodeURIComponent(sort)}`
          );
          const found = (r.rows ?? []).find((row) => row.id === pin);
          if (found) {
            setRows((prev) => [found, ...prev.filter((row) => row.id !== pin)]);
          }
        }
        if (pin > 0) {
          setSelectedId(pin);
        } else {
          setSelectedId((cur) => {
            if (cur && nextRows.some((row) => row.id === cur)) return cur;
            return nextRows[0]?.id ?? null;
          });
        }
      } catch (e) {
        setReady(true);
        setRows([]);
        setTotal(0);
        setUnassigned(0);
        setMineCount(0);
        setStageCounts({});
        setSelectedId(null);
        if (e instanceof ApiError && e.status === 403) {
          setError(
            '403 — Ta skrzynka jest niedostępna dla Twojej roli. Wróć do listy leadów albo poproś administratora o dostęp.'
          );
        } else {
          setError(e instanceof Error ? e.message : 'Błąd');
        }
      }
    })();
  }, [page, partner, source, stage, qDebounced, sort, slug, dealPin]);

  async function refreshPane(dealId: number): Promise<void> {
    const fetchId = ++paneFetchRef.current;
    try {
      const r = await api<{
        ok: boolean;
        comments: DealComment[];
        timeline?: TimelineItem[];
        next_contact_at?: string | null;
        claim?: { by: string; at: string; active: boolean } | null;
      }>(`${apiBase}?comments_for=${dealId}`);
      if (fetchId !== paneFetchRef.current) return;
      setComments(r.comments ?? []);
      setTimeline(r.timeline ?? []);
      if (r.next_contact_at != null) setNextAt(toDatetimeLocal(r.next_contact_at));
      if (r.claim) {
        setRows((prev) => prev.map((row) => (row.id === dealId ? { ...row, claim: r.claim } : row)));
      }
    } catch {
      if (fetchId !== paneFetchRef.current) return;
      setComments([]);
      setTimeline([]);
    }
  }

  useEffect(() => {
    if (!selected?.id) {
      paneFetchRef.current += 1;
      setComments([]);
      setTimeline([]);
      setAssignEmail('');
      setNextAt('');
      return;
    }
    setAssignEmail(selected.partner_email || '');
    setNextAt(toDatetimeLocal(selected.next_contact_at));
    void refreshPane(selected.id);
  }, [selected?.id, apiBase]);

  useEffect(() => {
    if (!msg) return;
    const t = window.setTimeout(() => setMsg(null), 2800);
    return () => window.clearTimeout(t);
  }, [msg]);

  useEffect(() => {
    const el = listRef.current?.querySelector('[data-active="1"]');
    el?.scrollIntoView({ block: 'nearest' });
  }, [selectedId]);

  useEffect(() => {
    function onKey(e: KeyboardEvent) {
      const tag = (e.target as HTMLElement | null)?.tagName;
      if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return;
      if (e.key === 'ArrowDown' || e.key === 'j') {
        e.preventDefault();
        moveSelection(1);
      } else if (e.key === 'ArrowUp' || e.key === 'k') {
        e.preventDefault();
        moveSelection(-1);
      } else if (e.key === '/') {
        e.preventDefault();
        searchRef.current?.focus();
      }
    }
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [rows, selectedId]);

  const pages = Math.max(1, Math.ceil(total / perPage));

  async function act(body: Record<string, unknown>, keepId = selected?.id) {
    setError(null);
    setBusy(true);
    const kind = String(body.kind || body.action || '');
    setBusyKind(kind);
    const prevIdx = keepId ? rows.findIndex((r) => r.id === keepId) : -1;
    try {
      const r = await api<{
        ok: boolean;
        message?: string;
        comments?: DealComment[];
        timeline?: TimelineItem[];
        stage_id?: string;
        stage_label?: string;
        moved?: boolean;
        converted?: boolean;
        href?: string;
        next_contact_at?: string | null;
        lose_reason?: string;
        partner_email?: string;
        claim?: { by: string; at: string; active: boolean } | null;
      }>(apiBase, { method: 'POST', body: JSON.stringify(body) });
      setMsg(r.message || 'Zapisano');
      if (r.comments) setComments(r.comments);
      if (Array.isArray(r.timeline)) {
        setTimeline(r.timeline);
      }
      if (keepId) {
        paneFetchRef.current += 1;
        await refreshPane(keepId);
      }
      if (keepId && r.stage_id) {
        setRows((prev) =>
          prev.map((row) =>
            row.id === keepId
              ? {
                  ...row,
                  stage_id: r.stage_id,
                  stage_label: r.stage_label || row.stage_label,
                  lose_reason: r.lose_reason ?? row.lose_reason,
                }
              : row
          )
        );
      }
      if (
        keepId &&
        (body.action === 'take' || body.action === 'assign' || body.action === 'round_robin')
      ) {
        const partnerEmail =
          r.partner_email ||
          (body.action === 'take' ? user?.email || '' : String(body.assign_email || ''));
        if (partnerEmail) {
          setRows((prev) =>
            prev.map((row) =>
              row.id === keepId
                ? {
                    ...row,
                    partner_email: partnerEmail,
                    claim: r.claim ?? row.claim,
                  }
                : row
            )
          );
          setAssignEmail(partnerEmail);
        }
      }
      if (keepId) setSelectedId(keepId);

      const movedStage =
        (body.action === 'stage' && body.stage_id) ||
        (body.action === 'activity' && r.moved && r.stage_id) ||
        body.action === 'lose';
      if (movedStage) {
        const nextRows = await load();
        const pick =
          nextRows[prevIdx] ??
          nextRows[Math.max(0, prevIdx - 1)] ??
          nextRows[0] ??
          null;
        setSelectedId(pick?.id ?? null);
        if (body.action === 'lose') {
          setMsg(r.message || 'Odrzucono — następne zgłoszenie z kolejki.');
        }
        if (body.action === 'comment') setNote('');
        return;
      }
      if (body.action === 'take') {
        setPartner('mine');
        return;
      }
      if ((body.action === 'assign' || body.action === 'round_robin') && partner === 'none') {
        setPartner('');
        return;
      }
      if (body.action === 'next_contact' && keepId) {
        const at = r.next_contact_at ?? null;
        setRows((prev) => prev.map((row) => (row.id === keepId ? { ...row, next_contact_at: at } : row)));
        setNextAt(toDatetimeLocal(at));
        return;
      }
      if (body.action === 'snooze' && keepId) {
        const at = r.next_contact_at ?? null;
        setRows((prev) => prev.map((row) => (row.id === keepId ? { ...row, next_contact_at: at } : row)));
        setNextAt(toDatetimeLocal(at));
        return;
      }
      if (body.action === 'timeline' || body.action === 'send_email' || body.action === 'activity' || body.action === 'comment') {
        return;
      }
      const nextRows = await load();
      if (keepId && nextRows.some((row) => row.id === keepId)) setSelectedId(keepId);
      if (body.action === 'comment') setNote('');
    } catch (e) {
      if (
        e instanceof ApiError &&
        e.status === 409 &&
        (body.action === 'take' || body.action === 'claim') &&
        !body.force
      ) {
        const who = typeof e.payload.claim === 'object' && e.payload.claim && 'by' in (e.payload.claim as object)
          ? String((e.payload.claim as { by?: string }).by || '')
          : '';
        const ok = window.confirm(
          (e.message || 'Lead jest zajęty') +
            (who ? `\n\nZajęte przez: ${who}` : '') +
            '\n\nPrzejąć mimo to?'
        );
        if (ok) {
          setBusy(false);
          setBusyKind(null);
          await act({ ...body, force: true }, keepId);
          return;
        }
      }
      setError(e instanceof Error ? e.message : 'Nie udało się zapisać');
    } finally {
      setBusy(false);
      setBusyKind(null);
    }
  }

  function onSearch(e: FormEvent) {
    e.preventDefault();
    setQDebounced(q.trim());
    setPage(1);
  }

  function moveSelection(dir: 1 | -1) {
    if (rows.length === 0) return;
    const idx = Math.max(0, rows.findIndex((r) => r.id === selectedId));
    const next = rows[Math.min(rows.length - 1, Math.max(0, idx + dir))];
    if (next) setSelectedId(next.id);
  }

  async function copyText(text: string, id: string) {
    try {
      await navigator.clipboard.writeText(text);
      setCopied(id);
      window.setTimeout(() => setCopied(null), 1400);
    } catch {
      /* ignore */
    }
  }

  function clearFilters() {
    setQ('');
    setQDebounced('');
    setPartner('');
    setSource('');
    setHotOnly(false);
    setStage('');
    setPage(1);
  }

  function setView(next: { stage?: string; partner?: string }) {
    if (next.stage !== undefined) setStage(next.stage);
    if (next.partner !== undefined) setPartner(next.partner);
    setPage(1);
  }

  function jumpToDeal(id: number) {
    setQ(String(id));
    setQDebounced(String(id));
    setSource('');
    setView({ stage: '', partner: '' });
    setSelectedId(id);
  }

  const wa = selected?.client_phone ? waHref(selected.client_phone) : null;
  const realMessage = (selected?.message || '').trim();
  const utmEntries = Object.entries(selected?.utm || {}).filter(([, v]) => !!v);
  const hasFilters = !!(q || partner || source || hotOnly || stage);
  const queueActive = stage === '' && partner === '' && !hotOnly && !q;
  const newCount = Object.entries(stageCounts).reduce((n, [k, v]) => n + (bareStage(k) === 'NEW' ? v : 0), 0);
  const visibleRows = hotOnly ? rows.filter(isHot) : rows;
  const hotCount = rows.filter(isHot).length;

  return (
    <section className="www-inbox">
      <div className="www-head">
        <div>
          <p className="crm-eyebrow">{t(`inbox.${slug}.eyebrow`)}</p>
          <h1 className="mt-1 flex flex-wrap items-center gap-2 text-2xl font-bold tracking-tight text-hub-ink">
            <span>{t(`inbox.${slug}.title`)}</span>
            <PageHelp why={t(`inbox.${slug}.why`)} how={t(`inbox.${slug}.how`)} who={t('inbox.who')} />
          </h1>
          {coordinator ? (
            <p className="mt-1 text-sm text-slate-500">
              {t('inbox.coordinator')} <strong>{coordinator}</strong>
            </p>
          ) : null}
        </div>
        <div className="flex flex-wrap gap-2">
          {unassigned > 0 && user?.can_see_all ? (
            <button
              type="button"
              className="crm-btn-primary !min-h-10 text-sm"
              disabled={busy}
              onClick={() => void act({ action: 'round_robin_inbox', limit: 20 })}
            >
              {busyKind === 'round_robin_inbox' ? t('inbox.assigning') : t('inbox.assignRound', { count: unassigned })}
            </button>
          ) : null}
          <Link className="crm-btn-ghost !min-h-10 text-sm" to={`/deals/${slug}/lista`}>
            {t('inbox.listView')}
          </Link>
          <Link className="crm-btn-ghost !min-h-10 text-sm" to="/formularze">
            {t('inbox.formsCode')}
          </Link>
        </div>
      </div>

      <nav className="lead-pipe-tabs" aria-label={t('common.programs')}>
        {INBOX_PIPELINES.map((p) => (
          <Link
            key={p}
            to={`/deals/${p}`}
            aria-current={p === slug ? 'page' : undefined}
            className={`lead-pipe-tab${p === slug ? ' is-on' : ''}`}
          >
            {t(`inbox.${p}.eyebrow`)}
          </Link>
        ))}
      </nav>

      {error ? <Alert>{error}</Alert> : null}
      {msg ? <OkMsg>{msg}</OkMsg> : null}

      <div className="lead-workbench">
        <div className="lead-workbench__views" role="tablist" aria-label="Widoki skrzynki">
          <button
            type="button"
            role="tab"
            aria-selected={queueActive}
            className={`lead-view-tab${queueActive ? ' is-on' : ''}`}
            onClick={() => clearFilters()}
          >
            Wszystko <em>{allCount}</em>
          </button>
          <button
            type="button"
            role="tab"
            aria-selected={stage === 'NEW' && partner === '' && !hotOnly}
            className={`lead-view-tab${stage === 'NEW' && partner === '' && !hotOnly ? ' is-on' : ''}`}
            onClick={() => {
              setHotOnly(false);
              setView({
                stage: stage === 'NEW' && partner === '' ? '' : 'NEW',
                partner: '',
              });
            }}
          >
            Nowe <em>{newCount}</em>
          </button>
          <button
            type="button"
            role="tab"
            aria-selected={partner === 'none'}
            className={`lead-view-tab${partner === 'none' ? ' is-on' : ''}`}
            onClick={() => {
              setHotOnly(false);
              setView({ partner: partner === 'none' ? '' : 'none', stage: '' });
            }}
          >
            Do wzięcia <em>{unassigned}</em>
          </button>
          <button
            type="button"
            role="tab"
            aria-selected={partner === 'mine'}
            className={`lead-view-tab${partner === 'mine' ? ' is-on' : ''}`}
            onClick={() => {
              setHotOnly(false);
              setView({ partner: partner === 'mine' ? '' : 'mine', stage: '' });
            }}
          >
            Moje <em>{mineCount}</em>
          </button>
          <button
            type="button"
            role="tab"
            aria-selected={hotOnly}
            className={`lead-view-tab lead-view-tab--hot${hotOnly ? ' is-on' : ''}`}
            onClick={() => {
              setHotOnly((v) => !v);
              setPage(1);
            }}
          >
            Pilne <em>{hotCount}</em>
          </button>
        </div>

        {stages.length > 0 ? (
          <div className="lead-stage-rail" role="tablist" aria-label="Filtr etapów">
            <button
              type="button"
              className={`lead-stage-pill${!stage ? ' is-on' : ''}`}
              onClick={() => {
                setStage('');
                setPage(1);
              }}
            >
              Wszystkie etapy
            </button>
            {stages.map((s) => {
              const n = stageCount(s.id, stageCounts);
              const on = stage === s.id;
              return (
                <button
                  key={s.id}
                  type="button"
                  className={`lead-stage-pill${on ? ' is-on' : ''}${n === 0 ? ' is-empty' : ''}`}
                  onClick={() => {
                    setStage(on ? '' : s.id);
                    setPartner('');
                    setHotOnly(false);
                    setPage(1);
                  }}
                >
                  <span>{s.title}</span>
                  <em>{n}</em>
                </button>
              );
            })}
          </div>
        ) : null}

        <div className="lead-workbench__filters">
          <form className="lead-search" onSubmit={onSearch}>
            <span className="lead-search__icon" aria-hidden="true">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                <path strokeLinecap="round" strokeLinejoin="round" d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 15.803 7.5 7.5 0 0016.803 15.8z" />
              </svg>
            </span>
            <input
              ref={searchRef}
              className="lead-search__input"
              type="text"
              inputMode="search"
              enterKeyHint="search"
              value={q}
              onChange={(e) => setQ(e.target.value)}
              placeholder={t('inbox.searchPlaceholder')}
              autoComplete="off"
              aria-label={t('inbox.searchAria')}
            />
          </form>
          <Select
            className="crm-input lead-select"
            value={sort}
            onChange={(e) => {
              setSort(e.target.value);
              setPage(1);
            }}
            aria-label={t('inbox.sortAria')}
          >
            <option value="queue">{t('inbox.sortOldest')}</option>
            <option value="new">{t('inbox.sortNewest')}</option>
          </Select>
          {showSourceFilter && sources.length > 0 ? (
            <Select
              className="crm-input lead-select"
              value={source}
              onChange={(e) => {
                setSource(e.target.value);
                setPage(1);
              }}
              aria-label="Filtr domeny"
            >
              <option value="">Wszystkie domeny</option>
              {sources.map((s) => (
                <option key={s.host} value={s.host}>
                  {s.host} ({s.count})
                </option>
              ))}
            </Select>
          ) : null}
          {hasFilters ? (
            <button type="button" className="lead-clear" onClick={clearFilters}>
              Wyczyść filtry
            </button>
          ) : null}
        </div>

        {scopedHosts && scopedHosts.length > 0 ? (
          <p className="www-toolbar-hint">
            Twoje źródła: <strong>{scopedHosts.join(', ')}</strong>
          </p>
        ) : scopedHosts && scopedHosts.length === 0 ? (
          <p className="www-toolbar-hint www-toolbar-hint-warn">
            Brak przypisanych źródeł —{' '}
            <Link className="underline" to="/formularze">
              Kod na strony
            </Link>
          </p>
        ) : null}
      </div>

      {!ready ? <Loading text="Ładowanie skrzynki…" /> : null}

      {ready ? (
        <div className="www-split">
          <div className="www-list-wrap lead-board">
            <div className="www-list-bar lead-board__bar">
              <span>
                {total} {total === 1 ? 'lead' : total < 5 ? 'leady' : 'leadów'}
                {source ? ` · ${source}` : ''}
              </span>
              <span className="lead-board__hint">↑↓ kolejny · / szukaj</span>
            </div>
            <div className="lead-board__cols" aria-hidden="true">
              <span>Kontakt</span>
              <span>Etap</span>
              <span>Czas</span>
            </div>
            <ul ref={listRef} className="www-list lead-board__list">
              {visibleRows.map((d) => {
                const active = selected?.id === d.id;
                const phone = (d.client_phone || '').trim();
                const wait = waitMinutes(d);
                const sla = slaKind(d);
                return (
                  <li
                    key={d.id}
                    className={`www-row lead-row www-row--${stageTone(d.stage_id)}${active ? ' is-active' : ''}${!d.partner_email ? ' is-unassigned' : ''}`}
                  >
                    <button type="button" className="www-row-hit lead-row__hit" data-active={active ? '1' : '0'} onClick={() => setSelectedId(d.id)}>
                      <span className="www-av">{initials(d.client_name)}</span>
                      <span className="lead-row__main">
                        <span className="lead-row__name">{d.client_name || `Lead #${d.id}`}</span>
                        <span className="lead-row__sub">
                          <span className={`www-phone${phone ? '' : ' is-empty'}`}>{phone || 'brak telefonu'}</span>
                          {d.source_host ? <span className="www-host">{d.source_host}</span> : null}
                          <span className="www-id">#{d.id}</span>
                          {d.duplicate ? <span className="lead-flag lead-flag--dup">Duplikat</span> : null}
                          {!d.partner_email ? <span className="lead-flag lead-flag--open">Do wzięcia</span> : null}
                          {isOverdue(d.next_contact_at) ? (
                            <span className="lead-flag lead-flag--late">Zaległy kontakt</span>
                          ) : null}
                        </span>
                      </span>
                      <span className={`www-stage lead-row__stage ${stageTone(d.stage_id)}`}>{d.stage_label || 'Nowe'}</span>
                      <span className="lead-row__time">
                        {sla ? (
                          <span className={`lead-wait lead-wait--${sla}`} title={`Czeka ${slaText(wait)}`}>
                            {slaText(wait)}
                          </span>
                        ) : (
                          <span className="lead-rel" title={fmtRelTitle(d.date_create)}>
                            {fmtRel(d.date_create)}
                          </span>
                        )}
                      </span>
                    </button>
                    <div className="www-quick">
                      {user?.email && !d.partner_email ? (
                        <button
                          type="button"
                          disabled={busy}
                          onClick={() => void act({ action: 'take', deal_id: d.id }, d.id)}
                        >
                          Weź
                        </button>
                      ) : null}
                    </div>
                  </li>
                );
              })}
              {visibleRows.length === 0 ? (
                <li className="www-empty">
                  Brak zgłoszeń w tym widoku.
                  {qDebounced || source || partner ? (
                    <button
                      type="button"
                      className="mt-3 block w-full text-hub hover:underline"
                      onClick={() => {
                        setQ('');
                        setQDebounced('');
                        setSource('');
                        setView({ stage: 'NEW', partner: '' });
                      }}
                    >
                      Wyczyść filtry
                    </button>
                  ) : null}
                </li>
              ) : null}
            </ul>
            {pages > 1 ? (
              <div className="flex flex-wrap items-center gap-2 px-3 py-2">
                <button type="button" className="crm-btn-ghost !min-h-9 text-sm" disabled={page <= 1} onClick={() => setPage((p) => Math.max(1, p - 1))}>
                  Wstecz
                </button>
                <span className="text-sm text-slate-500">
                  {page} / {pages}
                </span>
                <button
                  type="button"
                  className="crm-btn-ghost !min-h-9 text-sm"
                  disabled={page >= pages}
                  onClick={() => setPage((p) => Math.min(pages, p + 1))}
                >
                  Dalej
                </button>
              </div>
            ) : null}
          </div>

          <div className="www-pane">
            {!selected ? (
              <p className="www-empty">Wybierz zgłoszenie z listy.</p>
            ) : (
              <div className="www-pane-inner">
                <div className="www-pane-head">
                  <div className="www-pane-head-top">
                    <div className="www-pane-title">
                      <p className="www-pane-kicker">#{selected.id}</p>
                      <h2>{selected.client_name || 'Bez imienia'}</h2>
                      {selected.source_url ? (
                        <a className="www-source" href={selected.source_url} target="_blank" rel="noreferrer">
                          {sourceLabel(selected) || selected.source_url}
                        </a>
                      ) : (
                        <p className="www-source">{sourceLabel(selected) || selected.title}</p>
                      )}
                    </div>
                    <div className="www-pane-toolbar">
                      <button
                        type="button"
                        className="crm-btn-ghost !min-h-9 text-sm"
                        onClick={() => {
                          setDrawerTab('info');
                          setDrawerId(selected.id);
                        }}
                      >
                        Karta leada
                      </button>
                      <div className="www-nav-leads" aria-label="Kolejne zgłoszenia">
                        <button
                          type="button"
                          className="www-nav-btn"
                          disabled={rows.length <= 1}
                          title="Poprzednie (↑)"
                          onClick={() => moveSelection(-1)}
                        >
                          ←
                        </button>
                        <button
                          type="button"
                          className="www-nav-btn"
                          disabled={rows.length <= 1}
                          title="Następne (↓)"
                          onClick={() => moveSelection(1)}
                        >
                          →
                        </button>
                      </div>
                      <span className={`www-stage ${stageTone(selected.stage_id)}`}>{selected.stage_label || 'Nowe'}</span>
                    </div>
                  </div>
                </div>

                {selected.duplicate ? (
                  <p className="www-dup">
                    Możliwy duplikat
                    {selected.duplicate_ids?.length
                      ? selected.duplicate_ids.slice(0, 4).map((id) => (
                          <button key={id} type="button" onClick={() => jumpToDeal(id)}>
                            #{id}
                          </button>
                        ))
                      : null}
                  </p>
                ) : null}

                {selected.claim?.active &&
                selected.claim.by &&
                selected.claim.by.toLowerCase() !== (user?.email || '').toLowerCase() ? (
                  <p className="www-pane-notice www-pane-notice-warn">
                    Teraz zajęte przez <strong>{selected.claim.by}</strong>. Możesz przejąć (Weź) — CRM poprosi o
                    potwierdzenie.
                  </p>
                ) : selected.claim?.active &&
                  selected.claim.by?.toLowerCase() === (user?.email || '').toLowerCase() ? (
                  <p className="www-pane-notice www-pane-notice-info">
                    Pracujesz nad tym leadem — inni użytkownicy widzą go jako „zajęty”.
                  </p>
                ) : null}

                <div className="www-cta">
                  {selected.client_phone ? (
                    <>
                      <a className="crm-btn-primary" href={telHref(selected.client_phone)}>
                        Zadzwoń {selected.client_phone}
                      </a>
                      {wa ? (
                        <a className="crm-btn-ghost" href={wa} target="_blank" rel="noopener noreferrer">
                          WhatsApp
                        </a>
                      ) : null}
                      <button type="button" className="crm-btn-ghost" onClick={() => void copyText(selected.client_phone || '', 'phone')}>
                        {copied === 'phone' ? 'Skopiowano' : 'Kopiuj tel.'}
                      </button>
                    </>
                  ) : (
                    <span className="text-sm text-slate-500">Brak telefonu</span>
                  )}
                  {selected.client_email ? (
                    <>
                      <a className="crm-btn-ghost" href={`mailto:${selected.client_email}`}>
                        E-mail
                      </a>
                      {templates.length > 0 ? (
                        <Select
                          className="crm-input !min-h-9 max-w-[14rem] text-sm"
                          defaultValue=""
                          onChange={(e) => {
                            const t = templates.find((x) => String(x.id) === e.target.value);
                            e.target.value = '';
                            if (!t || !selected.client_email) return;
                            const body = t.body.split('{imie}').join(selected.client_name || '');
                            window.location.href = `mailto:${selected.client_email}?subject=${encodeURIComponent(t.title)}&body=${encodeURIComponent(body)}`;
                          }}
                        >
                          <option value="">Szablon do skopiowania w mail…</option>
                          {templates.map((t) => (
                            <option key={t.id} value={t.id}>
                              {t.title}
                            </option>
                          ))}
                        </Select>
                      ) : null}
                    </>
                  ) : null}
                </div>

                {selected.client_email && emailTemplates.length > 0 ? (
                  <div className="www-block">
                    <span className="www-label">Wyślij e-mail z CRM</span>
                    <div className="www-assign">
                      <Select
                        className="crm-input text-sm"
                        value={emailTplId}
                        onChange={(e) => setEmailTplId(e.target.value)}
                        disabled={!smtpEnabled}
                      >
                        <option value="">{smtpEnabled ? '— wybierz szablon —' : 'Wyślij e-mail niedostępne (brak konfiguracji)'}</option>
                        {emailTemplates.map((t) => (
                          <option key={t.id} value={t.id}>
                            {t.name}
                          </option>
                        ))}
                      </Select>
                      <button
                        type="button"
                        className="crm-btn-primary !min-h-9 text-sm"
                        disabled={busy || !smtpEnabled || !emailTplId}
                        onClick={() =>
                          void act(
                            { action: 'send_email', deal_id: selected.id, template_id: Number(emailTplId) },
                            selected.id
                          )
                        }
                      >
                        {busyKind === 'send_email' ? '…' : 'Wyślij'}
                      </button>
                    </div>
                    {!smtpEnabled ? (
                      <p className="mt-1 text-xs text-slate-500">
                        Żeby wysyłać stąd maile, biuro musi ustawić skrzynkę pocztową w konfiguracji serwera.
                      </p>
                    ) : null}
                  </div>
                ) : null}

                <div className="www-work">
                  {(
                    [
                      ['call', 'Zadzwoniłem'],
                      ['noanswer', 'Nie odbiera'],
                      ['voicemail', 'Poczta / SMS'],
                      ['meeting', 'Spotkanie'],
                      ['offer', 'Oferta'],
                    ] as const
                  ).map(([kind, label]) => (
                    <button
                      key={kind}
                      type="button"
                      disabled={busy}
                      onClick={() => void act({ action: 'activity', kind, deal_id: selected.id }, selected.id)}
                    >
                      {busyKind === kind ? '…' : label}
                    </button>
                  ))}
                </div>

                <div className="www-block www-remind">
                  <span className="www-label">Przypomnij później</span>
                  <div className="www-tabs www-remind-tabs">
                    <button type="button" className="www-tab" disabled={busy} onClick={() => void act({ action: 'snooze', minutes: 15, deal_id: selected.id }, selected.id)}>
                      15 min
                    </button>
                    <button type="button" className="www-tab" disabled={busy} onClick={() => void act({ action: 'snooze', minutes: 60, deal_id: selected.id }, selected.id)}>
                      1 godz.
                    </button>
                    <button type="button" className="www-tab" disabled={busy} onClick={() => void act({ action: 'snooze', when: 'tomorrow9', deal_id: selected.id }, selected.id)}>
                      Jutro 9:00
                    </button>
                  </div>
                </div>

                <dl className="www-facts">
                  <div>
                    <dt>Telefon</dt>
                    <dd>
                      {selected.client_phone ? (
                        <a href={telHref(selected.client_phone)}>{selected.client_phone}</a>
                      ) : (
                        '—'
                      )}
                    </dd>
                  </div>
                  <div>
                    <dt>E-mail</dt>
                    <dd>
                      {selected.client_email ? <a href={`mailto:${selected.client_email}`}>{selected.client_email}</a> : '—'}
                    </dd>
                  </div>
                  <div>
                    <dt>Handlowiec</dt>
                    <dd>
                      {selected.partner_name || selected.partner_email
                        ? `${selected.partner_name || selected.partner_email}${isMine ? ' (Ty)' : ''}`
                        : 'Nieprzypisany'}
                    </dd>
                  </div>
                  <div>
                    <dt>Wpłynęło</dt>
                    <dd>{selected.date_create ? fmtWhen(selected.date_create) : '—'}</dd>
                  </div>
                  <div className="www-facts-wide">
                    <dt>Ostatnia zmiana</dt>
                    <dd>
                      {selected.date_modify || selected.date_create
                        ? fmtWhen(selected.date_modify || selected.date_create)
                        : '—'}
                    </dd>
                  </div>
                </dl>

                {realMessage ? (
                  <div className="www-msg">
                    <p>Wiadomość klienta</p>
                    <p>{realMessage}</p>
                  </div>
                ) : null}

                {utmEntries.length > 0 ? (
                  <div className="www-utm">
                    {utmEntries.map(([k, v]) => (
                      <span key={k}>
                        {k.replace('utm_', '')}: {v}
                      </span>
                    ))}
                  </div>
                ) : null}

                <div className="www-block">
                  <span className="www-label">Etap</span>
                  <div className="www-stages" role="group" aria-label="Etap">
                    {stages.map((s) => {
                      const current = bareStage(selected.stage_id || 'NEW') === bareStage(s.id);
                      return (
                        <button
                          key={s.id}
                          type="button"
                          disabled={busy || current}
                          className={current ? 'is-on' : undefined}
                          onClick={() => void act({ action: 'stage', deal_id: selected.id, stage_id: s.id }, selected.id)}
                        >
                          {s.title}
                        </button>
                      );
                    })}
                  </div>
                </div>

                <div className="www-block">
                  <span className="www-label">Przydziel</span>
                  <div className="www-assign">
                    <Select className="crm-input text-sm" value={assignEmail} onChange={(e) => setAssignEmail(e.target.value)}>
                      <option value="">— handlowiec —</option>
                      {users.map((u) => (
                        <option key={u.email} value={u.email}>
                          {u.display_name ? `${u.display_name} (${u.email})` : u.email}
                        </option>
                      ))}
                    </Select>
                    <button
                      type="button"
                      className="crm-btn-primary !min-h-9 text-sm"
                      disabled={busy || !assignEmail || assignEmail.toLowerCase() === (selected.partner_email || '').toLowerCase()}
                      onClick={() => void act({ action: 'assign', deal_id: selected.id, assign_email: assignEmail }, selected.id)}
                    >
                      {busyKind === 'assign' ? '…' : 'Przypisz'}
                    </button>
                    {user?.email && !isMine ? (
                      <button
                        type="button"
                        className="crm-btn-ghost !min-h-9 text-sm"
                        disabled={busy}
                        onClick={() => void act({ action: 'take', deal_id: selected.id }, selected.id)}
                      >
                        {busyKind === 'take' ? '…' : 'Weź'}
                      </button>
                    ) : null}
                    {!selected.partner_email ? (
                      <button
                        type="button"
                        className="crm-btn-ghost !min-h-9 text-sm"
                        disabled={busy}
                        onClick={() => void act({ action: 'round_robin', deal_id: selected.id }, selected.id)}
                      >
                        {busyKind === 'round_robin' ? '…' : 'Następny handlowiec'}
                      </button>
                    ) : null}
                  </div>
                </div>

                <div className="www-block">
                  <span className="www-label">Odrzuć z powodem</span>
                  <div className="www-assign">
                    <Select className="crm-input text-sm" value={loseReason} onChange={(e) => setLoseReason(e.target.value)}>
                      {LOSE_REASONS.map((reason) => (
                        <option key={reason} value={reason}>
                          {reason}
                        </option>
                      ))}
                    </Select>
                    <button
                      type="button"
                      className="crm-btn-ghost !min-h-9 text-sm"
                      disabled={busy || bareStage(selected.stage_id || '') === 'LOSE'}
                      onClick={() => void act({ action: 'lose', reason: loseReason, deal_id: selected.id }, selected.id)}
                    >
                      {busyKind === 'lose' ? '…' : 'Odrzuć'}
                    </button>
                  </div>
                  {bareStage(selected.stage_id || '') === 'LOSE' && selected.lose_reason ? (
                    <p className="mt-1 text-xs text-slate-500">Powód: {selected.lose_reason}</p>
                  ) : null}
                </div>

                <div className="www-block">
                  <form
                    className="flex flex-col gap-2 sm:flex-row sm:items-end"
                    onSubmit={(e) => {
                      e.preventDefault();
                      void act({ action: 'next_contact', deal_id: selected.id, next_contact_at: nextAt }, selected.id);
                    }}
                  >
                    <label className="block min-w-0 flex-1 text-sm">
                      <span className="www-label">Kolejny kontakt</span>
                      <input
                        type="datetime-local"
                        className={`crm-input !min-h-9 text-sm${isOverdue(selected.next_contact_at) ? ' ring-1 ring-red-300' : ''}`}
                        value={nextAt}
                        onChange={(e) => setNextAt(e.target.value)}
                      />
                    </label>
                    <button className="crm-btn-primary !min-h-9 text-sm" type="submit" disabled={busy}>
                      {busyKind === 'next_contact' ? '…' : 'Zapisz'}
                    </button>
                    {selected.next_contact_at ? (
                      <button
                        type="button"
                        className="crm-btn-ghost !min-h-9 text-sm"
                        disabled={busy}
                        onClick={() => {
                          setNextAt('');
                          void act({ action: 'next_contact', deal_id: selected.id, next_contact_at: '' }, selected.id);
                        }}
                      >
                        Wyczyść
                      </button>
                    ) : null}
                  </form>
                </div>

                <div className="www-block">
                  <DealTimelinePanel
                    items={timeline}
                    busy={busy}
                    onAdd={(kind, text, happenedAt) =>
                      void act(
                        { action: 'timeline', deal_id: selected.id, kind, note: text, happened_at: happenedAt },
                        selected.id
                      )
                    }
                    onDelete={(id) =>
                      void act({ action: 'timeline', sub: 'delete', deal_id: selected.id, id }, selected.id)
                    }
                  />
                </div>

                <div className="www-block">
                  <form
                    className="space-y-2"
                    onSubmit={(e) => {
                      e.preventDefault();
                      const text = note.trim();
                      if (!text) return;
                      void act({ action: 'comment', deal_id: selected.id, text }, selected.id);
                    }}
                  >
                    <label className="block text-sm">
                      <span className="www-label">Notatka</span>
                      <textarea
                        className="crm-input min-h-[4rem]"
                        value={note}
                        onChange={(e) => setNote(e.target.value)}
                        placeholder="Co ustaliliście, kiedy oddzwonić…"
                        maxLength={8000}
                      />
                    </label>
                    <button className="crm-btn-primary !min-h-9 text-sm" type="submit" disabled={busy || !note.trim()}>
                      Dodaj notatkę
                    </button>
                  </form>
                  {comments.length > 0 ? (
                    <ul className="www-notes">
                      {comments.map((c) => (
                        <li key={c.id}>
                          <time>
                            {c.date}
                            {c.authorName ? ` · ${c.authorName}` : ''}
                          </time>
                          <p className="whitespace-pre-wrap">{c.text}</p>
                        </li>
                      ))}
                    </ul>
                  ) : null}
                </div>
              </div>
            )}
          </div>
        </div>
      ) : null}

      {drawerId ? (
        <DealDrawer
          dealId={drawerId}
          pipeline={slug}
          initialTab={drawerTab}
          onClose={() => setDrawerId(null)}
          onChanged={() => void load()}
        />
      ) : null}
    </section>
  );
}

/** @deprecated alias — użyj ProgramInboxPage */
export const WwwLeadsPage = ProgramInboxPage;
export { ProgramInboxPage as LeadyWwwPage };
