import { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { useNavigate } from 'react-router-dom';
import { api } from '../api/client';
import { useBodyScrollLock } from '../ui/useBodyScrollLock';

type SearchHit = {
  id: number;
  href: string;
  title?: string;
  client_name?: string;
  name?: string;
  phone?: string;
  email?: string;
  pipeline?: string;
  deals_count?: number;
};

type SearchResponse = { ok: boolean; deals: SearchHit[]; contacts: SearchHit[]; scope?: string };
type SearchScope = '' | 'recent' | 'mine' | 'today';

const HISTORY_KEY = 'crm_search_history';
const HISTORY_MAX = 5;

const SCOPE_CHIPS: { value: SearchScope; label: string }[] = [
  { value: 'recent', label: 'Ostatnie' },
  { value: 'mine', label: 'Moje' },
  { value: 'today', label: 'Dziś' },
];

export function clearSearchHistory(): void {
  try {
    localStorage.removeItem(HISTORY_KEY);
  } catch {
    /* ignore */
  }
}

function loadHistory(): string[] {
  try { return JSON.parse(localStorage.getItem(HISTORY_KEY) ?? '[]') as string[]; } catch { return []; }
}
function saveHistory(q: string) {
  try {
    const prev = loadHistory().filter(h => h !== q);
    localStorage.setItem(HISTORY_KEY, JSON.stringify([q, ...prev].slice(0, HISTORY_MAX)));
  } catch { /* */ }
}

function isIdQuery(q: string): boolean {
  return /^#?\d{1,9}$/.test(q.trim());
}

export function GlobalSearch() {
  const nav = useNavigate();
  const inputRef = useRef<HTMLInputElement | null>(null);
  const [open, setOpen] = useState(false);
  const [q, setQ] = useState('');
  const [scope, setScope] = useState<SearchScope>('recent');
  const [busy, setBusy] = useState(false);
  const [deals, setDeals] = useState<SearchHit[]>([]);
  const [contacts, setContacts] = useState<SearchHit[]>([]);
  const [history, setHistory] = useState<string[]>([]);

  useBodyScrollLock(open);

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
        e.preventDefault();
        setOpen(true);
      }
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, []);

  useEffect(() => {
    if (open) setHistory(loadHistory());
  }, [open]);

  useEffect(() => {
    if (!open) return;
    const t = window.setTimeout(() => inputRef.current?.focus(), 30);
    const onEsc = (e: KeyboardEvent) => {
      if (e.key === 'Escape') setOpen(false);
    };
    window.addEventListener('keydown', onEsc);
    return () => {
      window.clearTimeout(t);
      window.removeEventListener('keydown', onEsc);
    };
  }, [open]);

  useEffect(() => {
    if (!open) return;
    const query = q.trim();
    const canTextSearch = isIdQuery(query) || query.length >= 2;
    const useBrowse = !canTextSearch;

    setBusy(true);
    const t = window.setTimeout(() => {
      const params = new URLSearchParams();
      if (canTextSearch) params.set('q', query);
      if (useBrowse || scope) params.set('scope', scope || 'recent');
      params.set('limit', '10');
      void api<SearchResponse>(`/api/search?${params.toString()}`)
        .then((r) => {
          setDeals(r.deals ?? []);
          setContacts(r.contacts ?? []);
        })
        .catch(() => {
          setDeals([]);
          setContacts([]);
        })
        .finally(() => setBusy(false));
    }, canTextSearch ? 220 : 80);
    return () => window.clearTimeout(t);
  }, [q, open, scope]);

  function go(href: string, query?: string) {
    if (query) saveHistory(query);
    setOpen(false);
    setQ('');
    nav(href);
  }

  const query = q.trim();
  const browsing = !isIdQuery(query) && query.length < 2;
  const empty = !busy && deals.length === 0 && contacts.length === 0 && (isIdQuery(query) || query.length >= 2);

  const searchOverlay = open ? createPortal(
    <div
      style={{
        position: 'fixed',
        inset: 0,
        zIndex: 99999,
        background: 'rgba(15,23,42,0.6)',
        backdropFilter: 'blur(4px)',
        WebkitBackdropFilter: 'blur(4px)',
        display: 'flex',
        alignItems: 'flex-start',
        justifyContent: 'center',
        padding: '5vh 1rem 1rem',
        overflowY: 'auto',
      }}
      role="presentation"
      onClick={(e) => {
        if (e.target === e.currentTarget) setOpen(false);
      }}
    >
      <div
        role="dialog"
        aria-modal="true"
        aria-label="Szukaj w CRM"
        className="crm-search-dialog"
        style={{
          width: '100%',
          maxWidth: '36rem',
          borderRadius: '1.25rem',
          background: '#fff',
          boxShadow: '0 25px 60px rgba(0,0,0,0.3), 0 0 0 1px rgba(0,0,0,0.06)',
          overflow: 'hidden',
          display: 'flex',
          flexDirection: 'column',
          maxHeight: 'calc(90vh - 5vh)',
          outline: 'none',
        }}
      >
        <div style={{
          display: 'flex',
          alignItems: 'center',
          gap: '0.75rem',
          borderBottom: '1px solid #e2e8f0',
          padding: '0.875rem 1.125rem',
          flexShrink: 0,
        }}>
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#94a3b8" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true" style={{ flexShrink: 0 }}>
            <circle cx="11" cy="11" r="8" /><path d="m21 21-4.35-4.35" />
          </svg>
          <label htmlFor="global-search-input" className="sr-only">Szukaj w CRM</label>
          <input
            id="global-search-input"
            ref={inputRef}
            role="combobox"
            aria-expanded={!browsing}
            aria-controls="global-search-results"
            aria-autocomplete="list"
            aria-label="Szukaj: imię, telefon, e-mail lub #ID leada"
            className="crm-search-input"
            placeholder="Szukaj: imię, telefon, e-mail, #1373…"
            value={q}
            onChange={(e) => setQ(e.target.value)}
            autoComplete="off"
          />
          {busy ? (
            <svg className="animate-spin" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#94a3b8" strokeWidth="2.5" aria-hidden="true" style={{ flexShrink: 0 }}>
              <path strokeLinecap="round" d="M12 3a9 9 0 0 1 9 9" />
            </svg>
          ) : null}
          <button
            type="button"
            style={{
              flexShrink: 0,
              background: '#f1f5f9',
              border: 'none',
              borderRadius: '0.4rem',
              padding: '0.2rem 0.45rem',
              fontSize: '0.7rem',
              color: '#64748b',
              cursor: 'pointer',
            }}
            aria-label="Zamknij wyszukiwanie"
            onClick={() => setOpen(false)}
          >
            ESC
          </button>
        </div>

        <div style={{ display: 'flex', gap: '0.375rem', padding: '0.5rem 1rem', borderBottom: '1px solid #f1f5f9', flexShrink: 0 }}>
          {SCOPE_CHIPS.map((chip) => {
            const active = scope === chip.value;
            return (
              <button
                key={chip.value}
                type="button"
                onClick={() => setScope(chip.value)}
                style={{
                  border: active ? '1px solid #0ea5e9' : '1px solid #e2e8f0',
                  background: active ? '#f0f9ff' : '#fff',
                  color: active ? '#0369a1' : '#64748b',
                  borderRadius: '999px',
                  padding: '0.25rem 0.7rem',
                  fontSize: '0.75rem',
                  fontWeight: 600,
                  cursor: 'pointer',
                }}
              >
                {chip.label}
              </button>
            );
          })}
        </div>

        <div
          id="global-search-results"
          role="listbox"
          aria-label="Wyniki wyszukiwania"
          style={{
            overflowY: 'auto',
            flex: 1,
            padding: '0.375rem',
            fontSize: '0.875rem',
          }}
        >
          {browsing && history.length > 0 ? (
            <div style={{ padding: '0.375rem 0' }}>
              <p style={{ padding: '0.5rem 0.75rem 0.25rem', fontSize: '0.625rem', fontWeight: 700, textTransform: 'uppercase', letterSpacing: '0.1em', color: '#94a3b8' }}>
                Ostatnie wyszukiwania
              </p>
              {history.map(h => (
                <button
                  key={h}
                  type="button"
                  className="crm-search-result"
                  onClick={() => { setQ(h); inputRef.current?.focus(); }}
                >
                  <span style={{ display: 'flex', alignItems: 'center', gap: '0.5rem' }}>
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#94a3b8" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                      <path d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                    </svg>
                    <span className="crm-search-result__title">{h}</span>
                  </span>
                </button>
              ))}
              <button
                type="button"
                style={{ width: '100%', padding: '0.375rem 0.75rem', fontSize: '0.75rem', color: '#94a3b8', background: 'none', border: 'none', cursor: 'pointer', textAlign: 'left' }}
                onClick={() => { localStorage.removeItem(HISTORY_KEY); setHistory([]); }}
              >
                Wyczyść historię
              </button>
            </div>
          ) : null}

          {browsing && deals.length > 0 ? (
            <p style={{
              padding: '0.5rem 0.625rem 0.25rem',
              fontSize: '0.625rem',
              fontWeight: 700,
              textTransform: 'uppercase',
              letterSpacing: '0.1em',
              color: '#94a3b8',
            }}>
              {scope === 'mine' ? 'Moje leady' : scope === 'today' ? 'Zmienione dziś' : 'Ostatnio otwierane'}
            </p>
          ) : null}

          {empty ? (
            <p style={{ padding: '1.75rem 1rem', textAlign: 'center', color: '#94a3b8' }}>Brak wyników dla „{query}".</p>
          ) : null}

          {deals.length > 0 ? (
            <div style={{ marginBottom: '0.25rem' }}>
              {!browsing ? (
                <p style={{
                  padding: '0.5rem 0.625rem 0.25rem',
                  fontSize: '0.625rem',
                  fontWeight: 700,
                  textTransform: 'uppercase',
                  letterSpacing: '0.1em',
                  color: '#94a3b8',
                }}>
                  Leady
                </p>
              ) : null}
              {deals.map((d) => (
                <button
                  key={`d-${d.id}`}
                  type="button"
                  className="crm-search-result"
                  onClick={() => go(d.href, query || undefined)}
                >
                  <span className="crm-search-result__title">
                    {d.client_name || d.title || `Lead #${d.id}`}
                    <span className="crm-search-result__id">#{d.id}</span>
                  </span>
                  <span className="crm-search-result__meta">
                    {[d.phone, d.email, d.pipeline].filter(Boolean).join(' · ')}
                  </span>
                </button>
              ))}
            </div>
          ) : null}

          {contacts.length > 0 ? (
            <div>
              {deals.length > 0 ? (
                <div style={{ height: '1px', background: '#f1f5f9', margin: '0.25rem 0.625rem' }} />
              ) : null}
              <p style={{
                padding: '0.5rem 0.625rem 0.25rem',
                fontSize: '0.625rem',
                fontWeight: 700,
                textTransform: 'uppercase',
                letterSpacing: '0.1em',
                color: '#94a3b8',
              }}>
                Kontakty
              </p>
              {contacts.map((c) => (
                <button
                  key={`c-${c.id}`}
                  type="button"
                  className="crm-search-result"
                  onClick={() => go(c.href, query || undefined)}
                >
                  <span className="crm-search-result__title">
                    {c.name || `Kontakt #${c.id}`}
                  </span>
                  <span className="crm-search-result__meta">
                    {[c.phone, c.email, c.deals_count ? `${c.deals_count} leadów` : ''].filter(Boolean).join(' · ')}
                  </span>
                </button>
              ))}
            </div>
          ) : null}

          {browsing && !busy && deals.length === 0 && contacts.length === 0 && history.length === 0 ? (
            <div style={{ padding: '1.75rem 1rem', textAlign: 'center', color: '#94a3b8' }}>
              <p style={{ marginBottom: '0.25rem' }}>Wpisz imię, telefon lub #ID leada</p>
              <p style={{ fontSize: '0.75rem' }}>Skrót Ctrl+K · filtry Ostatnie / Moje / Dziś</p>
            </div>
          ) : null}
        </div>

        <div className="crm-search-footer" style={{
          borderTop: '1px solid #f1f5f9',
          padding: '0.5rem 1rem',
          display: 'flex',
          gap: '1rem',
          flexShrink: 0,
        }}>
          <span style={{ fontSize: '0.7rem', color: '#94a3b8' }}>↵ Otwórz</span>
          <span style={{ fontSize: '0.7rem', color: '#94a3b8' }}>#ID leada</span>
          <span style={{ fontSize: '0.7rem', color: '#94a3b8' }}>Esc Zamknij</span>
        </div>
      </div>
    </div>,
    document.body,
  ) : null;

  return (
    <>
      <button
        type="button"
        className="crm-btn-ghost crm-search-trigger !min-h-10 !px-2.5 text-xs sm:!px-3"
        title="Szukaj (Ctrl+K)"
        aria-label="Szukaj"
        onClick={() => setOpen(true)}
      >
        <span className="hidden sm:inline">Szukaj</span>
        <svg className="sm:hidden" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" aria-hidden="true">
          <circle cx="11" cy="11" r="7" />
          <path d="m20 20-3.5-3.5" />
        </svg>
        <kbd className="ml-1.5 hidden rounded border border-slate-200 bg-slate-50 px-1 py-0.5 text-[10px] font-medium text-slate-400 lg:inline">
          Ctrl+K
        </kbd>
      </button>
      {searchOverlay}
    </>
  );
}
