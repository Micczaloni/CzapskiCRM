import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { NavLink, useLocation } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { useAuth } from '../auth/AuthProvider';
import { leadsHomePath } from './leadsHome';
import { BrandMark } from './BrandMark';
import {
  phpToolsInsights,
  phpToolsWork,
  phpToolsOffice,
  phpToolsAdmin,
  type PhpNavItem,
} from './phpNav';

function userInitials(name?: string, email?: string): string {
  const n = (name || '').trim();
  if (n) {
    const parts = n.split(/\s+/).filter(Boolean);
    if (parts.length >= 2) {
      return ((parts[0]?.[0] || '') + (parts[1]?.[0] || '')).toUpperCase();
    }
    return n.slice(0, 2).toUpperCase();
  }
  const local = (email || '').split('@')[0] || 'CR';
  return local.slice(0, 2).toUpperCase();
}

// ── SVG ikona ────────────────────────────────────────────────────────────────
function NavIcon({ path, size = 18 }: { path: string; size?: number }) {
  return (
    <svg
      width={size} height={size}
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth="1.7"
      strokeLinecap="round"
      strokeLinejoin="round"
      aria-hidden="true"
      style={{ flexShrink: 0 }}
    >
      <path d={path} />
    </svg>
  );
}

// ── Ikonki głównych sekcji ────────────────────────────────────────────────────
const PRIMARY_ICONS: Record<string, string> = {
  '/': 'M2.25 12l8.954-8.955c.44-.439 1.152-.439 1.591 0L21.75 12M4.5 9.75v10.125c0 .621.504 1.125 1.125 1.125H9.75v-4.875c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125V21h4.125c.621 0 1.125-.504 1.125-1.125V9.75M8.25 21h8.25',
  '/deals': 'M9 12h3.75M9 15h3.75M9 18h3.75m3 .75H18a2.25 2.25 0 002.25-2.25V6.108c0-1.135-.845-2.098-1.976-2.192a48.424 48.424 0 00-1.123-.08m-5.801 0c-.065.21-.1.433-.1.664 0 .414.336.75.75.75h4.5a.75.75 0 00.75-.75 2.25 2.25 0 00-.1-.664m-5.8 0A2.251 2.251 0 0113.5 2.25H15c1.012 0 1.867.668 2.15 1.586m-5.8 0c-.376.023-.75.05-1.124.08C9.095 4.01 8.25 4.973 8.25 6.108V8.25m0 0H4.875c-.621 0-1.125.504-1.125 1.125v11.25c0 .621.504 1.125 1.125 1.125h9.75c.621 0 1.125-.504 1.125-1.125V9.375c0-.621-.504-1.125-1.125-1.125H8.25z',
  '/kanban': 'M3.75 6A2.25 2.25 0 016 3.75h2.25A2.25 2.25 0 0110.5 6v2.25a2.25 2.25 0 01-2.25 2.25H6a2.25 2.25 0 01-2.25-2.25V6zM3.75 15.75A2.25 2.25 0 016 13.5h2.25a2.25 2.25 0 012.25 2.25V18a2.25 2.25 0 01-2.25 2.25H6A2.25 2.25 0 013.75 18v-2.25zM13.5 6a2.25 2.25 0 012.25-2.25H18A2.25 2.25 0 0120.25 6v2.25A2.25 2.25 0 0118 10.5h-2.25a2.25 2.25 0 01-2.25-2.25V6zM13.5 15.75a2.25 2.25 0 012.25-2.25H18a2.25 2.25 0 012.25 2.25V18A2.25 2.25 0 0118 20.25h-2.25A2.25 2.25 0 0113.5 18v-2.25z',
  '/kalendarz': 'M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 012.25-2.25h13.5A2.25 2.25 0 0121 7.5v11.25m-18 0A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75m-18 0v-7.5A2.25 2.25 0 015.25 9h13.5A2.25 2.25 0 0121 11.25v7.5',
  '/contacts': 'M15.75 6a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0zM4.501 20.118a7.5 7.5 0 0114.998 0A17.933 17.933 0 0112 21.75c-2.676 0-5.216-.584-7.499-1.632z',
};

// ── Pojedynczy link nawigacyjny ───────────────────────────────────────────────
function SideLink({
  href, label, icon, badge, end = false, match, collapsed,
}: {
  href: string; label: string; icon?: string; badge?: number;
  end?: boolean; match?: string; collapsed: boolean;
}) {
  const loc = useLocation();
  const isActive = end
    ? loc.pathname === href
    : loc.pathname === href || (!!match && loc.pathname.startsWith(match));

  return (
    <NavLink
      to={href}
      end={end}
      title={collapsed ? label : undefined}
      aria-label={collapsed ? label : undefined}
      className={`side-nav-link${isActive ? ' is-active' : ''}`}
    >
      {icon
        ? <NavIcon path={icon} />
        : <span className="side-nav-abbr" aria-hidden="true">{label.slice(0, 2).toUpperCase()}</span>
      }
      {!collapsed && (
        <>
          <span className="side-nav-label">{label}</span>
          {badge && badge > 0
            ? <span className="side-nav-badge">{badge > 99 ? '99+' : badge}</span>
            : null}
        </>
      )}
      {collapsed && badge && badge > 0
        ? <span className="side-nav-badge-dot" aria-label={`${badge} nieprzeczytanych`} />
        : null}
    </NavLink>
  );
}

// ── Sekcja z grupą linków (rozwijana) ─────────────────────────────────────────
function SideSection({
  label, items, collapsed, defaultOpen = true,
}: {
  label: string; items: PhpNavItem[]; collapsed: boolean; defaultOpen?: boolean;
}) {
  const { t } = useTranslation();
  const [open, setOpen] = useState(defaultOpen);
  const loc = useLocation();
  const anyActive = items.some(
    i => loc.pathname === i.href || loc.pathname.startsWith(i.href + '/')
  );

  useEffect(() => {
    if (anyActive) setOpen(true);
  }, [anyActive]);

  return (
    <div className={`side-nav-section${anyActive ? ' has-active' : ''}`}>
      {!collapsed && (
        <button
          type="button"
          className={`side-nav-section-header${anyActive ? ' has-active' : ''}`}
          onClick={() => setOpen(v => !v)}
          aria-expanded={open}
        >
          <span className="side-nav-section-label">{label}</span>
          <svg
            width="12" height="12" viewBox="0 0 24 24"
            fill="none" stroke="currentColor" strokeWidth="2.5"
            aria-hidden="true"
            style={{ transition: 'transform .15s', transform: open ? 'rotate(0deg)' : 'rotate(-90deg)', flexShrink: 0 }}
          >
            <path d="M6 9l6 6 6-6" strokeLinecap="round" strokeLinejoin="round" />
          </svg>
        </button>
      )}
      {(open || collapsed) && (
        <div className="side-nav-section-items">
          {items.map(item => (
            <SideLink
              key={item.href}
              href={item.href}
              label={t(`nav.items.${item.href}`, { defaultValue: item.label })}
              icon={item.svgPath}
              collapsed={collapsed}
            />
          ))}
        </div>
      )}
    </div>
  );
}

// ── Główny komponent SideNav ──────────────────────────────────────────────────
export function SideNav({
  unread,
  mobileOpen,
  onMobileClose,
  onLogout,
  dark,
  onToggleDark,
}: {
  unread: number;
  mobileOpen: boolean;
  onMobileClose: () => void;
  onLogout: () => void;
  dark: boolean;
  onToggleDark: () => void;
}) {
  const { t } = useTranslation();
  const { user } = useAuth();
  const loc = useLocation();
  const [collapsed, setCollapsed] = useState(false);
  const [profileOpen, setProfileOpen] = useState(false);
  const profileBtnRef = useRef<HTMLButtonElement>(null);
  const popupRef = useRef<HTMLDivElement>(null);
  const [popupPos, setPopupPos] = useState<{ top: number; left: number } | null>(null);
  const leadsHome = leadsHomePath();

  const initials = userInitials(user?.name, user?.email);
  const name = user?.name || user?.email?.split('@')[0] || '';
  const email = user?.email || '';

  const toolsOffice = user?.can_see_all ? phpToolsOffice : [];
  const toolsAdmin  = user?.is_admin    ? phpToolsAdmin  : [];

  useLayoutEffect(() => {
    if (!profileOpen || !profileBtnRef.current) {
      setPopupPos(null);
      return;
    }
    const place = () => {
      const btn = profileBtnRef.current;
      if (!btn) return;
      const r = btn.getBoundingClientRect();
      const menuW = 228;
      const gap = 10;
      if (collapsed) {
        let left = r.right + gap;
        if (left + menuW > window.innerWidth - 8) {
          left = Math.max(8, r.left - menuW - gap);
        }
        setPopupPos({ top: Math.max(8, r.bottom - 210), left });
      } else {
        let left = r.left;
        if (left + menuW > window.innerWidth - 8) {
          left = Math.max(8, window.innerWidth - menuW - 8);
        }
        // Nad przyciskiem profilu
        const h = 210;
        let top = r.top - h - 8;
        if (top < 8) top = Math.min(r.bottom + 8, window.innerHeight - h - 8);
        setPopupPos({ top: Math.max(8, top), left });
      }
    };
    place();
    window.addEventListener('resize', place);
    window.addEventListener('scroll', place, true);
    return () => {
      window.removeEventListener('resize', place);
      window.removeEventListener('scroll', place, true);
    };
  }, [profileOpen, collapsed]);

  // Zamknij profil po kliknięciu poza / Escape
  useEffect(() => {
    if (!profileOpen) return;
    const onPointer = (e: MouseEvent) => {
      const t = e.target as Node;
      if (profileBtnRef.current?.contains(t) || popupRef.current?.contains(t)) return;
      setProfileOpen(false);
    };
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') setProfileOpen(false);
    };
    document.addEventListener('mousedown', onPointer);
    document.addEventListener('keydown', onKey);
    return () => {
      document.removeEventListener('mousedown', onPointer);
      document.removeEventListener('keydown', onKey);
    };
  }, [profileOpen]);

  // Zamknij mobile sidebar po zmianie ścieżki
  useEffect(() => {
    onMobileClose();
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [loc.pathname]);

  // Zamknij profil popup po zmianie ścieżki
  useEffect(() => {
    setProfileOpen(false);
  }, [loc.pathname]);

  // Zapamiętaj stan zwinięcia + zarezerwuj miejsce w layoucie (html.nav-collapsed)
  useEffect(() => {
    try { localStorage.setItem('crm_sidenav_collapsed', collapsed ? '1' : '0'); } catch { /* */ }
    document.documentElement.classList.toggle('nav-collapsed', collapsed);
    return () => document.documentElement.classList.remove('nav-collapsed');
  }, [collapsed]);
  useEffect(() => {
    try {
      if (localStorage.getItem('crm_sidenav_collapsed') === '1') setCollapsed(true);
    } catch { /* */ }
  }, []);

  return (
    <aside
      id="crm-sidenav"
      className={`crm-sidenav${collapsed ? ' is-collapsed' : ''}${mobileOpen ? ' is-mobile-open' : ''}`}
      aria-label={t('nav.ariaApp')}
    >
      {/* ── Logo: ikona PNG + tekst (chowa się przy zwinięciu) ── */}
      <div className="side-logo">
        <NavLink
          to="/"
          className="side-logo-link"
          title={t('nav.logoTitle')}
          tabIndex={undefined}
        >
          <BrandMark />
          <span className="side-logo-divider" aria-hidden="true" />
          <span className="side-logo-text">
            <span className="crm-brand-text">{t('brand.name')}</span>
            <span className="crm-brand-sub">{t('brand.workspace')}</span>
          </span>
        </NavLink>
        <button
          type="button"
          className="side-collapse-btn"
          onClick={() => setCollapsed(v => !v)}
          title={collapsed ? t('nav.expand') : t('nav.collapse')}
          aria-label={collapsed ? t('nav.expandAria') : t('nav.collapseAria')}
        >
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" aria-hidden="true">
            {collapsed
              ? <path d="M9 18l6-6-6-6" strokeLinecap="round" strokeLinejoin="round" />
              : <path d="M15 18l-6-6 6-6" strokeLinecap="round" strokeLinejoin="round" />
            }
          </svg>
        </button>
      </div>

      {/* ── Nawigacja ── */}
      <nav className="side-nav-body" aria-label={t('nav.ariaMain')}>
        {!collapsed && <p className="side-nav-group-label">{t('nav.daily')}</p>}

        <div className="side-nav-primary">
          <SideLink href="/" label={t('nav.home')} icon={PRIMARY_ICONS['/']} end collapsed={collapsed} />
          <SideLink href={leadsHome} label={t('nav.inbox')} icon={PRIMARY_ICONS['/deals']} match="/deals" collapsed={collapsed} />
          <SideLink href="/kanban" label={t('nav.pipeline')} icon={PRIMARY_ICONS['/kanban']} collapsed={collapsed} />
          <SideLink href="/contacts" label={t('nav.people')} icon={PRIMARY_ICONS['/contacts']} collapsed={collapsed} />
          <SideLink href="/kalendarz" label={t('nav.calendar')} icon={PRIMARY_ICONS['/kalendarz']} collapsed={collapsed} />
          <SideLink
            href="/notifications" label={t('nav.inboxActivity')}
            icon="M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75V9A6 6 0 006 9v.75a8.967 8.967 0 01-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0"
            badge={unread}
            collapsed={collapsed}
          />
        </div>

        {!collapsed ? (
          <>
            <p className="side-nav-group-label">{t('nav.more')}</p>
            <SideSection label={t('nav.insights')} items={phpToolsInsights} collapsed={false} defaultOpen={false} />
            <SideSection label={t('nav.workspace')} items={phpToolsWork} collapsed={false} defaultOpen={false} />
            {toolsOffice.length > 0
              ? <SideSection label={t('nav.office')} items={toolsOffice} collapsed={false} defaultOpen={false} />
              : null}
            {toolsAdmin.length > 0 ? (
              <>
                <p className="side-nav-group-label">{t('nav.admin')}</p>
                <SideSection label={t('nav.admin')} items={toolsAdmin} collapsed={false} defaultOpen={false} />
              </>
            ) : null}
          </>
        ) : null}
      </nav>

      {/* ── Stopka ── */}
      <div className="side-nav-footer">
        {!collapsed && <div className="side-nav-divider" />}

        {/* Dark mode */}
        <button
          type="button"
          className="side-nav-link side-nav-footer-btn"
          onClick={onToggleDark}
          title={dark ? t('nav.darkOn') : t('nav.darkOff')}
          aria-label={dark ? t('nav.darkOn') : t('nav.darkOff')}
        >
          <NavIcon path={dark
            ? 'M12 3v2.25m6.364.386l-1.591 1.591M21 12h-2.25m-.386 6.364l-1.591-1.591M12 18.75V21m-4.773-4.227l-1.591 1.591M5.25 12H3m4.227-4.773L5.636 5.636M15.75 12a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0z'
            : 'M21.752 15.002A9.718 9.718 0 0118 15.75c-5.385 0-9.75-4.365-9.75-9.75 0-1.33.266-2.597.748-3.752A9.753 9.753 0 003 11.25C3 16.635 7.365 21 12.75 21a9.753 9.753 0 009.002-5.998z'
          } />
          {!collapsed && <span className="side-nav-label">{dark ? t('nav.darkOn') : t('nav.darkOff')}</span>}
        </button>

        {/* Profil */}
        <div className="side-profile-wrap">
          <button
            ref={profileBtnRef}
            type="button"
            className="side-profile-btn"
            onClick={() => setProfileOpen(v => !v)}
            aria-expanded={profileOpen}
            aria-haspopup="dialog"
            title={collapsed ? name : undefined}
          >
            <span className="crm-brand-mark side-profile-avatar" aria-hidden="true">{initials}</span>
            {!collapsed && (
              <div className="side-profile-info min-w-0">
                <p className="side-profile-name truncate">{name}</p>
                <p className="side-profile-email truncate">{email}</p>
              </div>
            )}
            {!collapsed && (
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" aria-hidden="true" className="side-profile-chevron">
                <path d="M8 9l4-4 4 4m0 6l-4 4-4-4" strokeLinecap="round" strokeLinejoin="round" />
              </svg>
            )}
          </button>

          {profileOpen && popupPos
            ? createPortal(
                <div
                  ref={popupRef}
                  className="side-profile-popup"
                  role="dialog"
                  aria-modal="true"
                  aria-label={t('nav.profile')}
                  style={{ top: popupPos.top, left: popupPos.left }}
                >
                  <div className="side-profile-popup-header">
                    <span className="crm-brand-mark side-profile-avatar side-profile-popup-avatar" aria-hidden="true">
                      {initials}
                    </span>
                    <div className="min-w-0">
                      <p className="font-semibold text-sm truncate">{name}</p>
                      <p className="text-xs text-slate-400 truncate">{email}</p>
                    </div>
                  </div>
                  <div className="side-profile-popup-items">
                    <NavLink to="/profil" className="side-profile-popup-link" onClick={() => setProfileOpen(false)}>
                      <NavIcon path="M15.75 6a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0zM4.501 20.118a7.5 7.5 0 0114.998 0A17.933 17.933 0 0112 21.75c-2.676 0-5.216-.584-7.499-1.632z" />
                      {t('pages./profil')}
                    </NavLink>
                    <div className="side-profile-popup-divider" />
                    <button
                      type="button"
                      className="side-profile-popup-link side-profile-popup-logout"
                      onClick={() => { setProfileOpen(false); onLogout(); }}
                    >
                      <NavIcon path="M15.75 9V5.25A2.25 2.25 0 0013.5 3h-6a2.25 2.25 0 00-2.25 2.25v13.5A2.25 2.25 0 007.5 21h6a2.25 2.25 0 002.25-2.25V15m3 0l3-3m0 0l-3-3m3 3H9" />
                      {t('nav.logout')}
                    </button>
                  </div>
                </div>,
                document.body,
              )
            : null}
        </div>
      </div>
    </aside>
  );
}
