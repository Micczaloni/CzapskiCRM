/** Client-side deal list filtering (ported from crm-php/client/deals). */

export type DatePreset = '' | 'today' | '7d' | '30d' | 'month';

export type DealFilterState = {
  stage: string;
  q: string;
  dateFrom: string;
  dateTo: string;
  datePreset: DatePreset;
  sort: 'desc' | 'asc';
  extra: '' | 'incomplete' | 'admin_note' | 'ankieta_pending';
};

const PRESETS: DatePreset[] = ['today', '7d', '30d', 'month'];

export function isDatePreset(v: unknown): v is DatePreset {
  return typeof v === 'string' && (PRESETS as string[]).includes(v);
}

export function defaultFilterState(): DealFilterState {
  return {
    stage: 'all',
    q: '',
    dateFrom: '',
    dateTo: '',
    datePreset: '',
    sort: 'desc',
    extra: '',
  };
}

export function presetDateRange(preset: string): { from: string; to: string } {
  const now = new Date();
  const toYmd = (d: Date) => {
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${y}-${m}-${day}`;
  };
  const today = toYmd(now);
  if (preset === 'today') return { from: today, to: today };
  if (preset === '7d') {
    const d = new Date(now);
    d.setDate(d.getDate() - 6);
    return { from: toYmd(d), to: today };
  }
  if (preset === '30d') {
    const d = new Date(now);
    d.setDate(d.getDate() - 29);
    return { from: toYmd(d), to: today };
  }
  if (preset === 'month') {
    const start = new Date(now.getFullYear(), now.getMonth(), 1);
    return { from: toYmd(start), to: today };
  }
  return { from: '', to: '' };
}

export function resolveFilterDates(state: DealFilterState): { dateFrom: string; dateTo: string } {
  if (state.datePreset && isDatePreset(state.datePreset)) {
    const r = presetDateRange(state.datePreset);
    return { dateFrom: r.from, dateTo: r.to };
  }
  return { dateFrom: state.dateFrom, dateTo: state.dateTo };
}

export function inferDatePreset(from: string, to: string): DatePreset {
  if (!from || !to) return '';
  for (const p of PRESETS) {
    if (!p) continue;
    const r = presetDateRange(p);
    if (r.from === from && r.to === to) return p;
  }
  return '';
}

export function hydrateFilterState(partial: Partial<DealFilterState> | null | undefined): DealFilterState {
  const base = { ...defaultFilterState(), ...(partial || {}) };
  let preset = isDatePreset(base.datePreset) ? base.datePreset : '';
  if (!preset && base.dateFrom && base.dateTo) {
    preset = inferDatePreset(base.dateFrom, base.dateTo);
  }
  base.datePreset = preset;
  if (preset) {
    const r = presetDateRange(preset);
    base.dateFrom = r.from;
    base.dateTo = r.to;
  }
  return base;
}

export function serializeFilterForSave(state: DealFilterState): DealFilterState {
  if (state.datePreset) return { ...state, dateFrom: '', dateTo: '' };
  return { ...state };
}

export type FilterableDeal = {
  id: number;
  stage_id: string | null;
  date_create: string | null;
  client_name: string;
  phone: string | null;
  email: string | null;
  checklist_done: number;
  checklist_total: number;
  ankieta_pending: boolean;
  admin_note?: boolean;
};

export function filterDeals<T extends FilterableDeal>(
  deals: T[],
  state: DealFilterState,
  pinDealId?: string | null
): T[] {
  const q = state.q.trim().toLowerCase();
  const dates = resolveFilterDates(state);
  const from = dates.dateFrom ? new Date(`${dates.dateFrom}T00:00:00`).getTime() : 0;
  const to = dates.dateTo ? new Date(`${dates.dateTo}T23:59:59.999`).getTime() : 0;
  const pin = (pinDealId || '').trim();

  const matched = deals.filter((d) => {
    if (pin && String(d.id) === pin) return true;
    if (state.stage !== 'all' && (d.stage_id || '') !== state.stage) return false;
    const search = `${d.client_name} ${d.phone || ''} ${d.email || ''} ${d.id}`.toLowerCase();
    if (q && !search.includes(q)) return false;
    const created = d.date_create ? new Date(d.date_create).getTime() : 0;
    if (from && (!created || created < from)) return false;
    if (to && (!created || created > to)) return false;
    if (state.extra === 'incomplete' && !(d.checklist_total > 0 && d.checklist_done < d.checklist_total)) {
      return false;
    }
    if (state.extra === 'ankieta_pending' && !d.ankieta_pending) return false;
    if (state.extra === 'admin_note' && !d.admin_note) return false;
    return true;
  });

  matched.sort((a, b) => {
    if (pin) {
      if (String(a.id) === pin) return -1;
      if (String(b.id) === pin) return 1;
    }
    const da = a.date_create ? new Date(a.date_create).getTime() : 0;
    const db = b.date_create ? new Date(b.date_create).getTime() : 0;
    return state.sort === 'asc' ? da - db : db - da;
  });
  return matched;
}
