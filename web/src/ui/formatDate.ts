const pl = 'pl-PL';

function asDate(iso?: string | null): Date | null {
  if (!iso) return null;
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? null : d;
}

export function formatDateTime(iso?: string | null): string {
  const d = asDate(iso);
  if (!d) return iso || '';
  return d.toLocaleString(pl, {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
}

export function formatDateTimeCompact(iso?: string | null): string {
  const d = asDate(iso);
  if (!d) return iso || '';
  return d.toLocaleString(pl, {
    day: '2-digit',
    month: '2-digit',
    year: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
  });
}

export function formatTime(iso?: string | null): string {
  const d = asDate(iso);
  if (!d) return '';
  return d.toLocaleTimeString(pl, { hour: '2-digit', minute: '2-digit' });
}

/** Local calendar key YYYY-MM-DD */
export function localDateKey(input?: string | Date | null): string {
  const d = input instanceof Date ? input : asDate(typeof input === 'string' ? input : null);
  if (!d) {
    if (typeof input === 'string' && /^\d{4}-\d{2}-\d{2}/.test(input)) return input.slice(0, 10);
    return '';
  }
  const y = d.getFullYear();
  const m = String(d.getMonth() + 1).padStart(2, '0');
  const day = String(d.getDate()).padStart(2, '0');
  return `${y}-${m}-${day}`;
}

/** Local datetime as ISO-like string without Z (for API ranges). */
export function toLocalIso(d: Date): string {
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`;
}

export function formatRelativeWithExact(iso?: string | null): string {
  const d = asDate(iso);
  if (!d) return iso || '';
  const exact = formatDateTime(iso);
  return `${formatRelativeShort(iso)} (${exact})`;
}

/** Short relative label for dense list columns (full stamp goes in title). */
export function formatRelativeShort(iso?: string | null): string {
  const d = asDate(iso);
  if (!d) return iso || '';
  const diffMs = Date.now() - d.getTime();
  const abs = Math.abs(diffMs);
  const mins = Math.round(abs / 60000);
  if (mins < 1) return diffMs >= 0 ? 'teraz' : 'za chwilę';
  if (mins < 60) return diffMs >= 0 ? `${mins} min` : `za ${mins} min`;
  const hours = Math.round(mins / 60);
  if (hours < 24) return diffMs >= 0 ? `${hours} godz.` : `za ${hours} godz.`;
  const days = Math.round(hours / 24);
  return diffMs >= 0 ? `${days} dn.` : `za ${days} dn.`;
}
