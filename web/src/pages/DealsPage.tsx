import { FormEvent, KeyboardEvent, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { api } from '../api/client';
import { useAuth } from '../auth/AuthProvider';
import { DealDrawer } from '../deals/DealDrawer';
import { DealChecklist } from '../deals/DealChecklist';
import {
  defaultFilterState,
  filterDeals,
  hydrateFilterState,
  serializeFilterForSave,
  type DealFilterState,
} from '../deals/filters';
import { rememberPipeline } from '../layout/leadsHome';
import type { DealCard, DealsPageResponse, Pipeline } from '../types';
import { Alert, Loading } from '../ui/status';
import { Select } from '../ui/Select';
import { PageHelp } from '../ui/PageHelp';
import { useBodyScrollLock } from '../ui/useBodyScrollLock';
import { formatDateTime, formatDateTimeCompact } from '../ui/formatDate';

const PDF_ANKIETA = '/downloads/Ankieta-CP-Czesc-II-26.05.2025-r.-.pdf';

type StageCol = { id: string; title: string; subtitle?: string };
type SavedView = { id: number; name: string; pipeline?: string | null; query?: Partial<DealFilterState> };
type DrawerMode = 'info' | 'edit';

function telHref(phone: string): string {
  return `tel:${phone.replace(/[^\d+]/g, '') || phone}`;
}

function bareStage(id: string): string {
  const i = id.indexOf(':');
  return i >= 0 ? id.slice(i + 1) : id;
}

function stageCountFor(chipId: string, counts: Record<string, number>): number {
  if (counts[chipId] != null) return counts[chipId];
  const bare = bareStage(chipId);
  let n = 0;
  for (const [k, v] of Object.entries(counts)) {
    if (k === 'all') continue;
    if (k === chipId || bareStage(k) === bare) n += v;
  }
  return n;
}

function extraFromUrl(raw: string | null): DealFilterState['extra'] {
  if (raw === 'incomplete' || raw === 'ankieta_pending' || raw === 'admin_note') return raw;
  return '';
}

export function DealsPage() {
  const { t } = useTranslation();
  const { slug = 'consulting' } = useParams();
  const navigate = useNavigate();
  const [params, setParams] = useSearchParams();
  const pinDeal = params.get('deal') || params.get('lead') || '';
  const dealIdRoute = /^\d+$/.test(slug) ? Number(slug) : 0;
  const { pipelines } = useAuth();
  const [deals, setDeals] = useState<DealCard[]>([]);
  const [total, setTotal] = useState(0);
  const [hasMore, setHasMore] = useState(false);
  const [nextOffset, setNextOffset] = useState(0);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [stages, setStages] = useState<StageCol[]>([]);
  const [counts, setCounts] = useState<Record<string, number>>({});
  const [stageCounts, setStageCounts] = useState<Record<string, number>>({});
  const [seeAll, setSeeAll] = useState(false);
  const [pipeMeta, setPipeMeta] = useState<{ kind: string; canCreate: boolean; label: string } | null>(null);
  const [filters, setFilters] = useState<DealFilterState>(() => {
    const base = hydrateFilterState(defaultFilterState());
    return { ...base, extra: extraFromUrl(params.get('extra')), q: params.get('q') || '' };
  });
  const [searchDraft, setSearchDraft] = useState(() => params.get('q') || '');
  const [openId, setOpenId] = useState<number | null>(pinDeal ? Number(pinDeal) : null);
  const [drawerMode, setDrawerMode] = useState<DrawerMode>('info');
  const [createOpen, setCreateOpen] = useState(false);
  const [createBusy, setCreateBusy] = useState(false);
  const [createMsg, setCreateMsg] = useState('');
  const [expanded, setExpanded] = useState<Record<number, boolean>>({});
  const [views, setViews] = useState<SavedView[]>([]);
  const [moreOpen, setMoreOpen] = useState(false);
  const sentinelRef = useRef<HTMLDivElement>(null);
  const [pipesMore, setPipesMore] = useState(() => {
    try {
      return sessionStorage.getItem('crm_pipes_more') === '1';
    } catch {
      return false;
    }
  });

  const current: Pipeline | undefined = useMemo(
    () => pipelines.find((p) => p.slug === slug) ?? pipelines[0],
    [pipelines, slug]
  );
  const featured = pipelines.filter((p) => p.group === 'featured');
  const more = pipelines.filter((p) => p.group !== 'featured');
  const moreExpanded = pipesMore || more.some((p) => p.slug === slug);
  const showChecklist = (pipeMeta?.kind || current?.kind || '') === 'checklist' || (pipeMeta?.kind || current?.kind || '') === 'pv-checklist';
  const isWww = slug === 'www';
  const canCreate = !isWww && (pipeMeta?.canCreate ?? current?.canCreate) !== false;
  const label = pipeMeta?.label || current?.label || slug;

  useEffect(() => {
    rememberPipeline(slug);
  }, [slug]);

  // DRW-07: zapamiętaj trigger żeby przywrócić focus po zamknięciu
  const drawerTriggerRef = useRef<Element | null>(null);

  function openDeal(id: number, mode: DrawerMode = 'info') {
    drawerTriggerRef.current = document.activeElement;
    setDrawerMode(mode);
    setOpenId(id);
    const next = new URLSearchParams(params);
    next.set('deal', String(id));
    next.delete('lead');
    setParams(next, { replace: true });
  }

  function closeDeal() {
    setOpenId(null);
    // przywróć focus do elementu który otworzył drawer
    requestAnimationFrame(() => {
      (drawerTriggerRef.current as HTMLElement | null)?.focus();
    });
    const next = new URLSearchParams(params);
    next.delete('deal');
    next.delete('lead');
    setParams(next, { replace: true });
  }

  async function onCreateLead(e: FormEvent<HTMLFormElement>) {
    e.preventDefault();
    const fd = new FormData(e.currentTarget);
    const first = String(fd.get('first_name') || '').trim();
    const last = String(fd.get('last_name') || '').trim();
    const clientName = [first, last].filter(Boolean).join(' ').trim();
    if (!clientName) {
      setCreateMsg('Podaj imię i nazwisko klienta.');
      return;
    }
    setCreateBusy(true);
    setCreateMsg('Tworzenie…');
    try {
      const r = await api<{ ok: boolean; id: number; pipeline: string }>('/api/deals/create', {
        method: 'POST',
        body: JSON.stringify({
          pipeline: slug,
          client_name: clientName,
          client_email: String(fd.get('client_email') || '').trim(),
          client_phone: String(fd.get('client_phone') || '').trim(),
          notes: String(fd.get('notes') || '').trim(),
          force: 1,
        }),
      });
      setCreateOpen(false);
      setCreateBusy(false);
      setCreateMsg('');
      await load(0, false);
      navigate(`/deals/${r.pipeline || slug}?deal=${r.id}&created=1`);
    } catch (err) {
      setCreateMsg(err instanceof Error ? err.message : 'Błąd');
      setCreateBusy(false);
    }
  }

  async function load(offset = 0, append = false, q = filters.q) {
    setLoading(true);
    setError(null);
    const res = await api<DealsPageResponse>(
      `/api/deals/page?pipeline=${encodeURIComponent(slug)}&format=json&limit=40&offset=${offset}&q=${encodeURIComponent(q)}`
    );
    setDeals((prev) => (append ? [...prev, ...(res.deals ?? [])] : res.deals ?? []));
    setTotal(res.total ?? 0);
    setHasMore(!!res.hasMore);
    setNextOffset(res.nextOffset ?? 0);
    setCounts(res.counts ?? {});
    setStageCounts(res.stageCounts ?? {});
    setSeeAll(!!res.seeAll);
    if (res.pipeline) {
      setPipeMeta({
        kind: res.pipeline.kind,
        canCreate: res.pipeline.canCreate !== false,
        label: res.pipeline.label,
      });
    }
    setLoading(false);
  }

  useEffect(() => {
    if (dealIdRoute > 0) {
      void api<{ ok: boolean; deal: { id: number; pipeline?: string } }>(`/api/deals/${dealIdRoute}`)
        .then((r) => {
          const pipe = r.deal.pipeline || 'consulting';
          navigate(`/deals/${pipe}?deal=${dealIdRoute}`, { replace: true });
        })
        .catch((err: Error) => {
          setError(err.message);
          setLoading(false);
        });
      return;
    }
    setSearchDraft(params.get('q') || '');
    setFilters((f) => ({
      ...f,
      q: params.get('q') || '',
      extra: extraFromUrl(params.get('extra')) || f.extra,
    }));
    setExpanded({});
    void load(0, false, params.get('q') || '').catch((err: Error) => {
      setError(err.message);
      setLoading(false);
    });
    void api<{ ok: boolean; columns: StageCol[] }>(`/api/stages?pipeline=${encodeURIComponent(slug)}`)
      .then((r) => setStages(r.columns ?? []))
      .catch(() => setStages([]));
    void api<{ ok: boolean; views: SavedView[] }>('/api/views')
      .then((r) => setViews((r.views ?? []).filter((v) => !v.pipeline || v.pipeline === slug)))
      .catch(() => setViews([]));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [slug]);

  useBodyScrollLock(createOpen);

  useEffect(() => {
    if (pinDeal) setOpenId(Number(pinDeal));
  }, [pinDeal]);

  // DLS-05: IntersectionObserver — auto-load więcej przy scroll
  useEffect(() => {
    const el = sentinelRef.current;
    if (!el) return;
    const obs = new IntersectionObserver(
      (entries) => {
        if (entries[0]?.isIntersecting && hasMore && !loading) {
          void load(nextOffset, true).catch((err: Error) => setError(err.message));
        }
      },
      { rootMargin: '200px' },
    );
    obs.observe(el);
    return () => obs.disconnect();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [hasMore, loading, nextOffset]);

  const stageChips = useMemo(() => {
    const used = new Set<string>();
    const chips: StageCol[] = [];
    for (const col of stages) {
      chips.push(col);
      used.add(col.id);
      used.add(bareStage(col.id));
    }
    for (const sid of Object.keys(stageCounts)) {
      if (sid === 'all') continue;
      if (used.has(sid) || used.has(bareStage(sid))) continue;
      const parts = (sid || 'Etap').split(' - ');
      chips.push({ id: sid, title: parts[0] || sid, subtitle: parts[1] || '' });
    }
    return chips;
  }, [stages, stageCounts]);

  const allCount = useMemo(() => {
    const sum = Object.entries(stageCounts)
      .filter(([k]) => k !== 'all')
      .reduce((acc, [, v]) => acc + v, 0);
    return sum || total;
  }, [stageCounts, total]);

  const visible = filterDeals(deals, filters, pinDeal);

  function applySearch(q?: string) {
    const val = (q ?? searchDraft).trim();
    setFilters((f) => ({ ...f, q: val }));
    void load(0, false, val).catch((err: Error) => setError(err.message));
  }

  // P01: debounce live-search — uruchamia po 400ms przerwy w pisaniu
  const debounceRef = useRef<ReturnType<typeof setTimeout> | null>(null);
  const onSearchChange = useCallback((val: string) => {
    setSearchDraft(val);
    if (debounceRef.current) clearTimeout(debounceRef.current);
    debounceRef.current = setTimeout(() => applySearch(val), 400);
  }, []); // eslint-disable-line react-hooks/exhaustive-deps

  function onSearchKey(e: KeyboardEvent<HTMLInputElement>) {
    if (e.key === 'Enter') {
      e.preventDefault();
      if (debounceRef.current) clearTimeout(debounceRef.current);
      applySearch();
    }
  }

  function resetFilters() {
    const next = defaultFilterState();
    setFilters(next);
    setSearchDraft('');
    void load(0, false, '').catch((err: Error) => setError(err.message));
  }

  async function saveView() {
    const name = window.prompt('Nazwa widoku');
    if (!name) return;
    await api('/api/views', {
      method: 'POST',
      body: JSON.stringify({ name, pipeline: slug, query: serializeFilterForSave(filters) }),
    });
    const r = await api<{ ok: boolean; views: SavedView[] }>('/api/views');
    setViews((r.views ?? []).filter((v) => !v.pipeline || v.pipeline === slug));
  }

  function pipeLinkClass(active: boolean): string {
    return active
      ? 'group flex items-start justify-between gap-2 rounded-xl px-3 py-2.5 text-sm transition bg-hub-ink text-white shadow-soft'
      : 'group flex items-start justify-between gap-2 rounded-xl px-3 py-2.5 text-sm transition text-slate-700 hover:bg-white/90 hover:text-hub-ink';
  }

  function pipeCountClass(active: boolean): string {
    return active
      ? 'shrink-0 rounded-md px-1.5 py-0.5 text-[11px] font-semibold tabular-nums bg-white/15 text-white'
      : 'shrink-0 rounded-md px-1.5 py-0.5 text-[11px] font-semibold tabular-nums bg-hub-soft text-hub group-hover:bg-teal-100';
  }

  function extraClass(key: DealFilterState['extra']): string {
    return filters.extra === key
      ? 'extra-filter crm-btn-ghost !min-h-10 !px-3 text-sm bg-hub-ink text-white'
      : 'extra-filter crm-btn-ghost !min-h-10 !px-3 text-sm';
  }

  function presetClass(key: DealFilterState['datePreset']): string {
    return filters.datePreset === key
      ? 'date-preset crm-btn-ghost !min-h-11 !px-3 text-sm bg-hub-ink text-white'
      : 'date-preset crm-btn-ghost !min-h-11 !px-3 text-sm';
  }

  if (dealIdRoute > 0) {
    return error ? <Alert>{error}</Alert> : <Loading text="Otwieranie leada…" />;
  }

  return (
    <div className="grid gap-4 lg:grid-cols-[240px_minmax(0,1fr)]">
      <aside className="pipeline-nav min-w-0">
        <div className="mb-2 px-0.5 lg:mb-3 lg:px-1">
          <p className="text-[11px] font-semibold uppercase tracking-[0.16em] text-slate-400">Programy leadów</p>
        </div>
        <label className="block lg:hidden">
          <span className="sr-only">Wybierz program</span>
          <Select
            className="crm-input pipeline-select-mobile !min-h-12 text-base font-medium"
            value={slug}
            onChange={(e) => navigate(`/deals/${e.target.value}`)}
          >
            <optgroup label="Główne">
              {featured.map((p) => (
                <option key={p.slug} value={p.slug}>
                  {p.shortLabel || p.label} ({counts[p.slug] ?? 0})
                </option>
              ))}
            </optgroup>
            <optgroup label="Pozostałe">
              {more.map((p) => (
                <option key={p.slug} value={p.slug}>
                  {p.shortLabel || p.label} ({counts[p.slug] ?? 0})
                </option>
              ))}
            </optgroup>
          </Select>
        </label>
        <nav className="hidden flex-col gap-1 lg:flex" aria-label="Leady">
          <p className="mb-1 px-3 text-[10px] font-semibold uppercase tracking-wider text-slate-400">Główne</p>
          {featured.map((p) => {
            const active = p.slug === slug;
            return (
              <Link key={p.slug} to={`/deals/${p.slug}`} className={pipeLinkClass(active)}>
                <span className="leading-snug font-medium">{p.shortLabel || p.label}</span>
                <span className={pipeCountClass(active)}>{counts[p.slug] ?? 0}</span>
              </Link>
            );
          })}
          {more.length > 0 ? (
            <>
              <button
                type="button"
                className="mb-1 mt-4 flex w-full items-center justify-between px-3 text-left text-[10px] font-semibold uppercase tracking-wider text-slate-400 hover:text-slate-600"
                onClick={() => {
                  const next = !moreExpanded;
                  setPipesMore(next);
                  try {
                    sessionStorage.setItem('crm_pipes_more', next ? '1' : '0');
                  } catch {
                    /* ignore */
                  }
                }}
              >
                <span>Więcej programów</span>
                <span aria-hidden="true">{moreExpanded ? '▾' : '▸'}</span>
              </button>
              {moreExpanded
                ? more.map((p) => {
                    const active = p.slug === slug;
                    return (
                      <Link key={p.slug} to={`/deals/${p.slug}`} className={pipeLinkClass(active)}>
                        <span className="leading-snug font-medium">{p.shortLabel || p.label}</span>
                        <span className={pipeCountClass(active)}>{counts[p.slug] ?? 0}</span>
                      </Link>
                    );
                  })
                : null}
            </>
          ) : null}
        </nav>
      </aside>

      <section className="min-w-0">
        <div className="mb-5 flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end sm:justify-between">
          <div className="crm-page-hero mb-0 min-w-0">
            <p className="crm-eyebrow">{t('dealsList.eyebrow')}</p>
            <h1 className="!mt-1 flex flex-wrap items-center gap-2 !text-xl sm:!text-[1.85rem]">
              <span>{label}</span>
              <PageHelp
                why="Lista sprzedaży tego programu: kto czeka, na jakim etapie, czy trzeba dzwonić."
                how="Filtry etapów u góry. Klik wiersz = karta. + Nowy otwiera formularz programu."
                who="Handlowiec widzi swoje. Biuro może widok globalny."
              />
            </h1>
            <p className="lead !mt-1.5 !text-sm">
              <span>
                {total} {total === 1 ? 'lead' : 'leadów'}
              </span>
              {seeAll ? <span className="font-medium text-hub"> · widok globalny</span> : null}
            </p>
          </div>
          <div className="flex w-full flex-col gap-2 sm:w-auto sm:items-end">
            {canCreate ? (
              <div className="grid grid-cols-2 gap-2 sm:flex sm:flex-wrap sm:justify-end">
                <button
                  type="button"
                  className="crm-btn-ghost !min-h-11 !px-4 text-center text-sm inline-flex items-center justify-center"
                  onClick={() => {
                    setCreateMsg('');
                    setCreateOpen(true);
                  }}
                >
                  + Nowy
                </button>
              </div>
            ) : null}
          </div>
        </div>

        <div className="deal-hint-bar">
          <p>
            <strong>Szybki start:</strong> kliknij <strong>+ Nowy</strong> (formularz programu) albo rozwiń wiersz (▸).
          </p>
        </div>

        {showChecklist ? (
          <div className="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
            {(pipeMeta?.kind || current?.kind) === 'pv-checklist' ? (
              <div className="min-w-0">
                <p className="text-sm font-semibold text-slate-800">Proces PV - sprzedaż i montaż</p>
                <p className="text-xs text-slate-500">Checklisty w leadzie</p>
              </div>
            ) : (
              <>
                <div className="min-w-0">
                  <p className="text-sm font-semibold text-slate-800">Ankieta Techniczna cz.2</p>
                  <p className="text-xs text-slate-500">Wzór PDF - wklej linki Drive w formularzu na leadzie</p>
                </div>
                <a
                  href={PDF_ANKIETA}
                  download="Ankieta-CP-Czesc-II-26.05.2025-r.pdf"
                  target="_blank"
                  rel="noopener noreferrer"
                  className="crm-btn-ghost !min-h-10 shrink-0 text-sm"
                >
                  Pobierz PDF
                </a>
              </>
            )}
          </div>
        ) : null}

        <div className="deals-filters crm-card mb-5 p-4 sm:p-5">
          <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
            {/* P03: 'X z Y leadów' */}
            <div className="flex flex-wrap items-center gap-2">
              <p className="text-sm font-medium text-slate-700">
                {visible.length} z {total} {total === 1 ? 'leada' : total < 5 ? 'leady' : 'leadów'}
                {hasMore ? ' — jest więcej' : ''}
              </p>
              {/* DLS-04: badge widok "wszyscy handlowcy" */}
              {seeAll ? (
                <span className="inline-flex items-center gap-1 rounded-full border border-blue-200 bg-blue-50 px-2 py-0.5 text-xs font-semibold text-blue-700">
                  <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" aria-hidden="true">
                    <path strokeLinecap="round" strokeLinejoin="round" d="M15 19l-7-7 7-7" />
                  </svg>
                  Widok: wszyscy handlowcy
                </span>
              ) : null}
            </div>
            <button
              type="button"
              className="text-sm font-medium text-slate-500 underline-offset-2 hover:text-slate-800 hover:underline"
              onClick={resetFilters}
            >
              Wyczyść filtry
            </button>
          </div>
          <label className="mb-3 block">
            <span className="sr-only">Szukaj</span>
            <input
              type="search"
              className="crm-input !min-h-12 text-base"
              placeholder={t('dealsList.searchPlaceholder')}
              autoComplete="off"
              value={searchDraft}
              onChange={(e) => onSearchChange(e.target.value)}
              onKeyDown={onSearchKey}
            />
          </label>
          <div className="stage-filter-row" role="tablist" aria-label="Filtr etapów">
            <button
              type="button"
              className={`stage-filter-chip${filters.stage === 'all' ? ' active' : ''}`}
              data-stage-filter="all"
              onClick={() => setFilters((f) => ({ ...f, stage: 'all' }))}
            >
              <span className="chip-title">Wszystkie</span>
              <span className="chip-count">{allCount}</span>
            </button>
            {stageChips.map((chip) => {
              const cnt = stageCountFor(chip.id, stageCounts);
              return (
                <button
                  key={chip.id}
                  type="button"
                  className={`stage-filter-chip${filters.stage === chip.id ? ' active' : ''}${cnt === 0 ? ' is-empty' : ''}`}
                  data-stage-filter={chip.id}
                  onClick={() => setFilters((f) => ({ ...f, stage: chip.id }))}
                >
                  <span className="chip-title">{chip.title}</span>
                  {chip.subtitle ? <span className="chip-sub">{chip.subtitle}</span> : null}
                  <span className="chip-count">{cnt}</span>
                </button>
              );
            })}
          </div>
          <div className="mt-3 flex flex-wrap gap-2">
            {showChecklist ? (
              <>
                <button
                  type="button"
                  className={extraClass('incomplete')}
                  onClick={() => setFilters((f) => ({ ...f, extra: f.extra === 'incomplete' ? '' : 'incomplete' }))}
                >
                  Nieukończona checklista
                </button>
                <button
                  type="button"
                  className={extraClass('ankieta_pending')}
                  onClick={() =>
                    setFilters((f) => ({ ...f, extra: f.extra === 'ankieta_pending' ? '' : 'ankieta_pending' }))
                  }
                >
                  Brak ankiety cz.2
                </button>
              </>
            ) : null}
            <button
              type="button"
              className={extraClass('admin_note')}
              onClick={() => setFilters((f) => ({ ...f, extra: f.extra === 'admin_note' ? '' : 'admin_note' }))}
            >
              Uwagi admina
            </button>
          </div>
          <div className="mt-3 flex flex-wrap gap-2" role="group" aria-label="Szybkie zakresy dat">
            {(['today', '7d', '30d', 'month'] as const).map((p) => (
              <button
                key={p}
                type="button"
                className={presetClass(p)}
                aria-pressed={filters.datePreset === p}
                onClick={() =>
                  setFilters((f) =>
                    hydrateFilterState({ ...f, datePreset: f.datePreset === p ? '' : p, dateFrom: '', dateTo: '' })
                  )
                }
              >
                {p === 'today' ? 'Dziś' : p === '7d' ? '7 dni' : p === '30d' ? '30 dni' : 'Ten miesiąc'}
              </button>
            ))}
          </div>
          <details
            className="deals-filters-more mt-3 border-t border-slate-100 pt-3"
            open={moreOpen}
            onToggle={(e) => setMoreOpen((e.target as HTMLDetailsElement).open)}
          >
            <summary className="cursor-pointer text-sm font-medium text-slate-600 hover:text-slate-900">
              Więcej filtrów (daty ręczne, zapisane)
            </summary>
            <div className="mt-3 grid gap-3 sm:grid-cols-2">
              <label className="block">
                <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-400">Data od</span>
                <input
                  type="date"
                  className="crm-input !min-h-12 text-base"
                  value={filters.dateFrom}
                  onChange={(e) => setFilters((f) => ({ ...f, datePreset: '', dateFrom: e.target.value }))}
                />
              </label>
              <label className="block">
                <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-400">Data do</span>
                <input
                  type="date"
                  className="crm-input !min-h-12 text-base"
                  value={filters.dateTo}
                  onChange={(e) => setFilters((f) => ({ ...f, datePreset: '', dateTo: e.target.value }))}
                />
              </label>
            </div>
            <div className="saved-filters mt-4 border-t border-slate-100 pt-4">
              <p className="text-xs font-semibold uppercase tracking-wide text-slate-400">Zapisane filtry</p>
              <p className="mt-1 text-xs text-slate-500">
                Tylko Twoje zestawy - widoczne wyłącznie na tym koncie. Zapisz aktualne filtry albo wczytaj wcześniej
                zapisany zestaw.
              </p>
              <div className="mt-3 flex flex-wrap gap-2">
                <button type="button" className="crm-btn-ghost !min-h-10 text-sm" onClick={() => void saveView()}>
                  Zapisz widok
                </button>
                {views.length > 0 ? (
                  <Select
                    className="crm-input !min-h-10 w-auto text-sm"
                    defaultValue=""
                    onChange={(e) => {
                      const v = views.find((x) => String(x.id) === e.target.value);
                      if (v?.query) {
                        const next = hydrateFilterState(v.query);
                        setFilters(next);
                        setSearchDraft(next.q);
                      }
                      e.target.value = '';
                    }}
                  >
                    <option value="">Wczytaj widok…</option>
                    {views.map((v) => {
                      // DLS-07: opis zapisanych filtrów w title/option
                      const parts: string[] = [];
                      if (v.query?.stage && v.query.stage !== 'all') parts.push(`Etap: ${v.query.stage}`);
                      if (v.query?.q) parts.push(`Szukaj: "${v.query.q}"`);
                      if (v.query?.datePreset) parts.push(`Okres: ${v.query.datePreset}`);
                      const hint = parts.length > 0 ? ` — ${parts.join(' · ')}` : '';
                      return (
                        <option key={v.id} value={v.id} title={hint || undefined}>
                          {v.name}{hint}
                        </option>
                      );
                    })}
                  </Select>
                ) : null}
              </div>
            </div>
          </details>
        </div>

        {error ? <Alert>{error}</Alert> : null}
        {loading && deals.length === 0 ? <Loading text="Ładowanie leadów…" /> : null}

        {/* Pusty pipeline vs brak wyników filtrów */}
        {!loading && visible.length === 0 && deals.length > 0 ? (
          <div className="flex flex-col items-center gap-3 rounded-2xl border border-dashed border-slate-200 bg-slate-50/60 px-6 py-10 text-center">
            <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5" className="text-slate-300" aria-hidden="true">
              <path strokeLinecap="round" strokeLinejoin="round" d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 15.803 7.5 7.5 0 0016.803 15.8z" />
            </svg>
            <p className="text-sm font-semibold text-slate-600">Brak leadów dla tych filtrów</p>
            <p className="text-xs text-slate-400">Zmień etap, datę lub wyczyść wyszukiwanie.</p>
            <button type="button" className="crm-btn-ghost !min-h-9 !px-4 text-sm" onClick={resetFilters}>
              Wyczyść filtry
            </button>
          </div>
        ) : null}

        <div className="space-y-3">
          {visible.map((d) => {
            const incomplete = d.checklist_total > 0 && d.checklist_done < d.checklist_total;
            const isOpen = !!expanded[d.id];
            const phone = (d.phone || '').trim();
            const email = (d.email || '').trim();
            const isOverdueContact = !!d.next_contact_at && new Date(d.next_contact_at).getTime() < Date.now();
            return (
              <article
                key={d.id}
                className={`crm-card overflow-hidden deal-card${isOpen ? '' : ' is-collapsed'}${isOverdueContact ? ' deal-card--overdue' : ''}`}
                data-stage-id={d.stage_id ?? ''}
              >
                <div className="deal-header deal-header-collapsed px-4 py-4 sm:px-5">
                  <button
                    type="button"
                    className="deal-expand-toggle deal-header-main min-w-0 flex-1 text-left"
                    aria-expanded={isOpen}
                    onClick={() => setExpanded((m) => ({ ...m, [d.id]: !m[d.id] }))}
                  >
                    <div className="deal-header-top">
                      <span className="deal-chevron" aria-hidden="true">
                        {isOpen ? '▾' : '▸'}
                      </span>
                      <h2 className="deal-client-name">{d.client_name}</h2>
                      <span className="deal-stage-pill stage-label">{d.stage_label}</span>
                    </div>
                    <p className={`deal-contact-row${!phone && !email ? ' is-empty' : ''}`}>
                      {phone ? (
                        <span className="deal-contact-phone">
                          <a className="contact-phone" href={telHref(phone)} onClick={(e) => e.stopPropagation()}>
                            {phone}
                          </a>
                        </span>
                      ) : null}
                      {phone && email ? (
                        <span className="deal-sep" aria-hidden="true">
                          ·
                        </span>
                      ) : null}
                      {email ? (
                        <span className="deal-contact-email">
                          <a className="contact-email" href={`mailto:${email}`} onClick={(e) => e.stopPropagation()}>
                            {email}
                          </a>
                        </span>
                      ) : null}
                    </p>
                    <p className="deal-meta-row">
                      <span className="deal-meta-date" title="Utworzono">
                        {formatDateTimeCompact(d.date_create)}
                      </span>
                      {d.date_modify && d.date_modify !== d.date_create ? (
                        <>
                          <span className="deal-sep" aria-hidden="true">
                            ·
                          </span>
                          <span className="deal-meta-date" title="Ostatnia zmiana">
                            zm. {formatDateTimeCompact(d.date_modify)}
                          </span>
                        </>
                      ) : null}
                      <span className="deal-sep" aria-hidden="true">
                        ·
                      </span>
                      <span className="deal-meta-id">#{d.id}</span>
                      {showChecklist ? (
                        <>
                          <span className="deal-sep" aria-hidden="true">
                            ·
                          </span>
                          <span className={`deal-meta-check ${incomplete ? 'is-warn' : 'is-ok'}`}>
                            Checklista {d.checklist_done}/{d.checklist_total}
                          </span>
                        </>
                      ) : null}
                      {d.ankieta_pending ? (
                        <>
                          <span className="deal-sep" aria-hidden="true">
                            ·
                          </span>
                          <span className="deal-meta-ankieta">Brak ankiety cz.2</span>
                        </>
                      ) : null}
                      {d.admin_note ? (
                        <>
                          <span className="deal-sep" aria-hidden="true">
                            ·
                          </span>
                          <span className="deal-meta-note">Uwaga admina</span>
                        </>
                      ) : null}
                      {d.next_contact_at ? (
                        <>
                          <span className="deal-sep" aria-hidden="true">
                            ·
                          </span>
                          <span
                            className={
                              new Date(d.next_contact_at).getTime() < Date.now()
                                ? 'deal-meta-ankieta'
                                : 'deal-meta-date'
                            }
                            title="Kolejny kontakt"
                          >
                            Kontakt {formatDateTime(d.next_contact_at)}
                          </span>
                        </>
                      ) : null}
                    </p>
                  </button>
                  <div className="deal-header-actions">
                    <button
                      type="button"
                      className="detail-btn crm-btn-ghost deal-action-btn !min-h-11"
                      onClick={() => openDeal(d.id, 'info')}
                    >
                      Info
                    </button>
                    <button
                      type="button"
                      className="detail-btn crm-btn-ghost deal-action-btn !min-h-11"
                      onClick={() => openDeal(d.id, 'edit')}
                    >
                      Edytuj
                    </button>
                    {d.contact_id ? (
                      <Link to={`/contacts/${d.contact_id}`} className="crm-btn-ghost deal-action-btn contact-360-link">
                        Kontakt
                      </Link>
                    ) : null}
                  </div>
                </div>
                {isOpen ? (
                  <div className="deal-body border-t border-slate-100">
                    {showChecklist ? (
                      <div className="deal-checklist-mount" data-loaded="1">
                        <DealChecklist
                          dealId={d.id}
                          compact
                          onChanged={() => void load(0, false).catch((err: Error) => setError(err.message))}
                        />
                      </div>
                    ) : (
                      <div className="px-4 py-4 sm:px-5">
                        <p className="text-sm text-slate-600">
                          Szczegóły, edycja, komentarze i pliki — użyj <strong>Info</strong> albo <strong>Edytuj</strong>.
                        </p>
                      </div>
                    )}
                    <div className="deal-body-extra border-t border-slate-100 px-4 py-3 sm:px-5">
                      <div className="flex flex-wrap gap-2">
                        <button
                          type="button"
                          className="crm-btn-ghost !min-h-10 text-sm"
                          onClick={() => openDeal(d.id, 'info')}
                        >
                          Info
                        </button>
                        <button
                          type="button"
                          className="crm-btn-ghost !min-h-10 text-sm"
                          onClick={() => openDeal(d.id, 'edit')}
                        >
                          Edytuj
                        </button>
                        <button
                          type="button"
                          className="crm-btn-primary !min-h-10 text-sm"
                          onClick={() => openDeal(d.id, 'info')}
                        >
                          Otwórz kartę
                        </button>
                      </div>
                    </div>
                  </div>
                ) : null}
              </article>
            );
          })}
          {!loading && visible.length === 0 && !error ? (
            deals.length === 0 ? (
              <div className="crm-card flex flex-col items-center gap-3 px-6 py-12 text-center">
                <p className="text-base font-semibold text-hub-ink">Brak leadów w tym programie</p>
                <p className="max-w-md text-sm text-slate-500">
                  {canCreate
                    ? 'Dodaj pierwszego leada albo przełącz program z lewej listy.'
                    : 'Brak leadów w tym programie. Utwórz nowy z menu Nowy lead.'}
                </p>
                {canCreate ? (
                  <button type="button" className="crm-btn-primary !min-h-11" onClick={() => setCreateOpen(true)}>
                    + Nowy lead
                  </button>
                ) : (
                  <Link to="/programy" className="crm-btn-primary !min-h-11">
                    Otwórz programy
                  </Link>
                )}
              </div>
            ) : (
              <p className="crm-card px-5 py-10 text-center text-sm text-slate-500">Brak leadów w tym widoku.</p>
            )
          ) : null}
        </div>

        {/* DLS-05: sentinel dla IntersectionObserver — przycisk jako fallback */}
        {hasMore ? (
          <div ref={sentinelRef} className="mt-4 flex flex-col items-center gap-2 pb-2">
            {loading ? (
              <svg className="animate-spin text-slate-400" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" aria-label="Ładowanie kolejnych leadów">
                <path strokeLinecap="round" d="M12 3a9 9 0 0 1 9 9" />
              </svg>
            ) : (
              <button
                type="button"
                className="crm-btn-ghost w-full !min-h-12"
                onClick={() => void load(nextOffset, true).catch((err: Error) => setError(err.message))}
              >
                Wczytaj więcej
              </button>
            )}
          </div>
        ) : null}

        {openId ? (
          <DealDrawer
            dealId={openId}
            pipeline={slug}
            initialTab={drawerMode === 'edit' ? 'edit' : 'info'}
            onClose={closeDeal}
            onChanged={() => void load(0, false).catch((err: Error) => setError(err.message))}
          />
        ) : null}

        {createOpen
          ? createPortal(
              <div
                className="deal-modal-overlay is-open flex"
                role="presentation"
                onClick={(e) => {
                  if (e.target === e.currentTarget && !createBusy) setCreateOpen(false);
                }}
              >
                <div
                  className="deal-modal-dialog deal-modal-dialog--sm"
                  role="dialog"
                  aria-modal="true"
                  aria-labelledby="deal-create-title"
                >
                  <div className="deal-modal-header">
                    <h3 id="deal-create-title" className="deal-modal-title">
                      Nowy lead · {label}
                    </h3>
                    <button
                      type="button"
                      className="crm-btn-ghost !min-h-10 !px-3 text-sm"
                      disabled={createBusy}
                      onClick={() => setCreateOpen(false)}
                    >
                      Zamknij
                    </button>
                  </div>
                  <form className="deal-modal-body space-y-3" onSubmit={(e) => void onCreateLead(e)}>
                    <p className="text-xs text-slate-500">
                      Szybkie utworzenie. Pełniejsza ścieżka także w{' '}
                      <Link className="text-hub underline" to={`/programy/${slug}`}>
                        Programy
                      </Link>
                      .
                    </p>
                    <label className="block text-sm">
                      <span className="mb-1 block font-medium text-slate-700">Imię *</span>
                      <input
                        className="crm-input !min-h-12 text-base"
                        name="first_name"
                        required
                        autoComplete="given-name"
                        placeholder="Jan"
                      />
                    </label>
                    <label className="block text-sm">
                      <span className="mb-1 block font-medium text-slate-700">Nazwisko *</span>
                      <input
                        className="crm-input !min-h-12 text-base"
                        name="last_name"
                        required
                        autoComplete="family-name"
                        placeholder="Kowalski"
                      />
                    </label>
                    <label className="block text-sm">
                      <span className="mb-1 block font-medium text-slate-700">E-mail</span>
                      <input
                        className="crm-input !min-h-12 text-base"
                        name="client_email"
                        type="email"
                        autoComplete="email"
                        placeholder="klient@example.com"
                      />
                    </label>
                    <label className="block text-sm">
                      <span className="mb-1 block font-medium text-slate-700">Telefon</span>
                      <input
                        className="crm-input !min-h-12 text-base"
                        name="client_phone"
                        type="tel"
                        inputMode="tel"
                        autoComplete="tel"
                        placeholder="+48 …"
                      />
                    </label>
                    <label className="block text-sm">
                      <span className="mb-1 block font-medium text-slate-700">Uwagi</span>
                      <textarea
                        className="crm-input min-h-[5rem] text-base"
                        name="notes"
                        rows={3}
                        placeholder="Dodatkowe informacje…"
                      />
                    </label>
                    <p className="min-h-[1.25rem] text-sm text-slate-500" role="status">
                      {createMsg}
                    </p>
                    <button type="submit" className="crm-btn-primary !min-h-12 w-full text-base" disabled={createBusy}>
                      {createBusy ? 'Tworzenie…' : 'Utwórz lead'}
                    </button>
                  </form>
                </div>
              </div>,
              document.body
            )
          : null}

        {canCreate && !createOpen ? (
          <button
            type="button"
            className={`deal-create-fab${openId ? ' is-hidden' : ''}`}
            aria-label="Nowy lead"
            onClick={() => {
              setCreateMsg('');
              setCreateOpen(true);
            }}
          >
            <span aria-hidden="true">+</span>
            <span className="deal-create-fab-label">Nowy</span>
          </button>
        ) : null}
      </section>
    </div>
  );
}
