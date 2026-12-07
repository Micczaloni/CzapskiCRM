import { useEffect, useRef, useState } from 'react';
import { NavLink, Outlet, useLocation } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { api } from '../api/client';
import { useAuth } from '../auth/AuthProvider';
import { GlobalSearch } from './GlobalSearch';
import { LanguageSwitcher } from './LanguageSwitcher';
import { QuickCreate } from './QuickCreate';
import { SideNav } from './SideNav';

const PAGE_PATHS = [
  '/',
  '/deals',
  '/contacts',
  '/notifications',
  '/profil',
  '/kanban',
  '/programy',
  '/analityka',
  '/analytics',
  '/mapa',
  '/export',
  '/formularze',
  '/biuro',
  '/montaze',
  '/prowizje',
  '/import',
  '/szablony',
  '/szablony-ofert',
  '/szablony-email',
  '/merge',
  '/uzytkownicy',
  '/cele',
  '/audit',
  '/security-alerts',
  '/rodo',
  '/backup',
  '/logs',
  '/webhooks',
  '/kalendarz',
  '/prognoza',
  '/poczta',
  '/admin',
] as const;

function usePageTitle(): string {
  const { t } = useTranslation();
  const loc = useLocation();
  const path = loc.pathname;
  const sorted = [...PAGE_PATHS].sort((a, b) => b.length - a.length);
  for (const prefix of sorted) {
    if (path === prefix || path.startsWith(prefix + '/') || (prefix !== '/' && path.startsWith(prefix))) {
      return t(`pages.${prefix}`);
    }
  }
  return t('pages.fallback');
}

// ── Typ powiadomienia w dzwonku ───────────────────────────────────────────────
type BellItem = {
  id: string;
  title: string;
  preview?: string;
  dealId?: number;
  pipelineSlug?: string;
  href?: string;
  read?: boolean;
};

// ── Główny komponent ──────────────────────────────────────────────────────────
export function AppShell() {
  const { t } = useTranslation();
  const { unread, logout, refresh } = useAuth();
  const loc = useLocation();
  const pageTitle = usePageTitle();

  const [menuOpen, setMenuOpen] = useState(false);
  const [bellOpen, setBellOpen] = useState(false);
  const [bellItems, setBellItems] = useState<BellItem[]>([]);
  const [dark, setDark] = useState(false);

  // Wczytaj dark mode z localStorage przy starcie
  useEffect(() => {
    try {
      if (localStorage.getItem('crm_dark') === '1') {
        document.documentElement.classList.add('crm-dark');
        document.documentElement.style.colorScheme = 'dark';
        setDark(true);
      } else {
        document.documentElement.style.colorScheme = 'light';
      }
    } catch { /* ignore */ }
  }, []);

  // Zamknij bell po zmianie ścieżki (menuOpen obsługuje SideNav)
  useEffect(() => {
    setBellOpen(false);
  }, [loc.pathname]);

  const bellBtnRef  = useRef<HTMLButtonElement>(null);
  const bellPanelRef = useRef<HTMLDivElement>(null);

  // Focus trap dla panelu powiadomień
  useEffect(() => {
    if (!bellOpen) return;
    const panel = bellPanelRef.current;
    if (!panel) return;
    const SEL = 'a[href],button:not([disabled]),[tabindex]:not([tabindex="-1"])';
    const els = Array.from(panel.querySelectorAll<HTMLElement>(SEL));
    els[0]?.focus();
    const onTab = (e: KeyboardEvent) => {
      if (e.key !== 'Tab') return;
      const list = Array.from(panel.querySelectorAll<HTMLElement>(SEL));
      if (!list.length) return;
      const first = list[0]!;
      const last  = list[list.length - 1]!;
      if (e.shiftKey) { if (document.activeElement === first) { e.preventDefault(); last.focus(); } }
      else            { if (document.activeElement === last)  { e.preventDefault(); first.focus(); } }
    };
    window.addEventListener('keydown', onTab);
    return () => window.removeEventListener('keydown', onTab);
  }, [bellOpen]);

  // Załaduj powiadomienia gdy otwarte
  useEffect(() => {
    if (!bellOpen) return;
    void api<{ ok: boolean; items: BellItem[] }>('/api/notifications/history?limit=12')
      .then(r => setBellItems(r.items ?? []))
      .catch(() => setBellItems([]));
  }, [bellOpen]);

  // Escape zamyka bell
  useEffect(() => {
    if (!bellOpen) return;
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') { setBellOpen(false); bellBtnRef.current?.focus(); }
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [bellOpen]);

  function toggleDark() {
    const next = !dark;
    setDark(next);
    document.documentElement.classList.toggle('crm-dark', next);
    document.documentElement.style.colorScheme = next ? 'dark' : 'light';
    try { localStorage.setItem('crm_dark', next ? '1' : '0'); } catch { /* */ }
  }

  async function doLogout() {
    await logout();
    window.location.assign('/login');
  }

  async function markAll() {
    await api('/api/notifications/mark', { method: 'POST', body: JSON.stringify({ all: true }) });
    await refresh();
    const r = await api<{ ok: boolean; items: BellItem[] }>('/api/notifications/history?limit=12');
    setBellItems(r.items ?? []);
  }

  return (
    <div className="crm-app-layout font-sans">
      <a
        href="#main-content"
        className="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-[9999] focus:rounded-lg focus:bg-white focus:px-3 focus:py-2 focus:text-sm focus:font-semibold focus:shadow"
      >
        {t('shell.skipToContent')}
      </a>

      {/* ── Overlay dla mobilnego sidebara ── */}
      {menuOpen && (
        <div
          className="crm-sidenav-overlay"
          onClick={() => setMenuOpen(false)}
          aria-hidden="true"
        />
      )}

      {/* ── Boczna nawigacja ── */}
      <SideNav
        unread={unread}
        mobileOpen={menuOpen}
        onMobileClose={() => setMenuOpen(false)}
        onLogout={() => void doLogout()}
        dark={dark}
        onToggleDark={toggleDark}
      />

      {/* ── Główna część — topbar + treść + footer ── */}
      <div className="crm-app-main">

        {/* Slim topbar */}
        <header className="crm-slim-topbar" style={{ isolation: 'isolate' }}>
          <div className="crm-slim-topbar-inner">

            {/* Lewa: hamburger (mobile) + tytuł strony */}
            <div className="crm-slim-topbar-left">
              <button
                type="button"
                className="crm-slim-mobile-toggle"
                aria-expanded={menuOpen}
                aria-controls="crm-sidenav"
                aria-label={t('shell.openMenu')}
                onClick={() => setMenuOpen(true)}
              >
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" aria-hidden="true">
                  <path d="M4 7h16M4 12h16M4 17h16" strokeLinecap="round" />
                </svg>
              </button>

              {/* Tytuł aktualnej strony */}
              <h1 className="crm-page-title">{pageTitle}</h1>
            </div>

            {/* Prawa: język + wyszukiwarka + quick create + dzwonek */}
            <div className="crm-slim-topbar-right">
              <LanguageSwitcher />
              <GlobalSearch />
              <QuickCreate />

              {/* Dzwonek powiadomień */}
              <div className="notif-bell relative">
                <button
                  ref={bellBtnRef}
                  type="button"
                  className={`notif-bell-btn relative inline-flex h-9 w-9 items-center justify-center rounded-xl border text-slate-700 transition-all ${
                    bellOpen
                      ? 'border-hub/40 bg-hub/5 text-hub shadow-sm'
                      : 'border-slate-200 bg-white/80 hover:border-slate-300 hover:bg-slate-50'
                  }`}
                  aria-label={unread > 0 ? t('shell.notificationsUnread', { count: unread }) : t('shell.notifications')}
                  aria-expanded={bellOpen}
                  aria-haspopup="true"
                  onClick={() => setBellOpen(v => !v)}
                >
                  <svg className="h-4.5 w-4.5" style={{ width: 18, height: 18 }} fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="1.8" aria-hidden="true">
                    <path strokeLinecap="round" strokeLinejoin="round" d="M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75V9A6 6 0 006 9v.75a8.967 8.967 0 01-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0" />
                  </svg>
                  {unread > 0 && (
                    <span className="notif-bell-badge absolute -right-1 -top-1 min-w-[1.1rem] rounded-full bg-red-500 px-1 text-center text-[10px] font-bold leading-5 text-white">
                      {unread > 99 ? '99+' : unread}
                    </span>
                  )}
                </button>

                {bellOpen && (
                  <div
                    ref={bellPanelRef}
                    className="notif-bell-panel absolute right-0 z-50 mt-2 overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xl"
                    role="dialog"
                    aria-modal="true"
                    aria-label={t('shell.bellPanel')}
                  >
                    <div className="notif-bell-accent" aria-hidden="true" />
                    <div className="flex items-start justify-between gap-2 border-b border-slate-100 px-3 py-2.5">
                      <div className="min-w-0">
                        <p className="text-sm font-semibold text-slate-900">{t('shell.notifications')}</p>
                        <p className="text-xs text-slate-500">{t('shell.bellHint')}</p>
                      </div>
                      <div className="flex shrink-0 flex-col items-end gap-1">
                        <button type="button" className="text-xs font-semibold text-hub hover:underline" onClick={() => void markAll()}>
                          {t('shell.markAll')}
                        </button>
                        <NavLink to="/notifications" className="text-xs font-semibold text-slate-500 hover:text-slate-800">
                          {t('shell.viewAll')}
                        </NavLink>
                      </div>
                    </div>
                    <div className="max-h-80 overflow-y-auto text-sm">
                      {bellItems.length === 0
                        ? (
                          <div className="crm-empty-soft px-3 py-8 text-center">
                            <p className="text-sm font-medium text-slate-500">{t('shell.emptyTitle')}</p>
                            <p className="mt-1 text-xs text-slate-400">{t('shell.emptyHint')}</p>
                          </div>
                          )
                        : bellItems.map(n => (
                          <NavLink
                            key={n.id}
                            to={
                              n.href?.startsWith('/')
                                ? n.href
                                : n.dealId
                                  ? `/deals/${n.pipelineSlug || 'consulting'}?deal=${n.dealId}`
                                  : '/notifications'
                            }
                            className={`notif-item block border-b border-slate-50 px-3 py-2.5 hover:bg-slate-50 ${n.read ? '' : 'log-unread'}`}
                          >
                            <div className="flex items-start justify-between gap-1">
                              <p className="font-medium text-hub-ink">{n.title}</p>
                              {n.dealId && (
                                <span className="ml-1 shrink-0 text-[11px] font-medium text-slate-400">#{n.dealId}</span>
                              )}
                            </div>
                            {n.preview && <p className="mt-0.5 text-xs text-slate-500">{n.preview}</p>}
                          </NavLink>
                        ))
                      }
                    </div>
                    <div className="border-t border-slate-100 px-3 py-2">
                      <NavLink to="/notifications" className="block text-center text-xs font-semibold text-slate-600 hover:text-slate-900">
                        {t('shell.fullHistory')}
                      </NavLink>
                    </div>
                  </div>
                )}
              </div>
            </div>
          </div>
        </header>

        {/* Treść strony */}
        <main id="main-content" className="crm-app-content animate-fade-up">
          <Outlet />
        </main>

        <footer className="crm-app-footer">
          <span>{t('footer.copyright')}</span>
          <a href="/polityka-prywatnosci">{t('footer.privacyPolicy')}</a>
        </footer>
      </div>
    </div>
  );
}
