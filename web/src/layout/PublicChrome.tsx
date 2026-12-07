import { Link, useLocation } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { SiteFooter } from '../layout/SiteFooter';
import { BrandMark } from './BrandMark';
import { LanguageSwitcher } from './LanguageSwitcher';
import { AuthHero } from '../auth/AuthHero';
import '../auth/auth-hero.css';
import type { ReactNode } from 'react';
import { useRegistrationOpen } from '../auth/useRegistrationOpen';

type Props = {
  children: ReactNode;
  /** Force immersive 3D auth chrome (404 etc.) */
  immersive?: boolean;
};

export function PublicChrome({ children, immersive: immersiveProp }: Props) {
  const { t } = useTranslation();
  const loc = useLocation();
  const registrationOpen = useRegistrationOpen();
  const onLoginRoot = loc.pathname === '/login';
  const onRegister = loc.pathname.startsWith('/register');
  const onReset = loc.pathname.startsWith('/reset-hasla');
  const onLoginFamily = onLoginRoot || loc.pathname.startsWith('/login/');
  const immersive = immersiveProp ?? (onLoginFamily || onRegister || onReset);

  return (
    <div className={`flex min-h-screen flex-col font-sans${immersive ? ' public-chrome--immersive' : ''}`}>
      {immersive ? (
        <div className="public-chrome__bg" aria-hidden="true">
          <AuthHero />
        </div>
      ) : null}

      <header className="crm-topbar sticky top-0 z-40 border-b border-slate-200/70 bg-white/80 backdrop-blur-xl">
        <div className="crm-shell flex items-center justify-between gap-2 py-3 sm:gap-3">
          <Link to="/login" className="group flex min-w-0 shrink items-center gap-2.5 no-underline sm:gap-3 notranslate" translate="no">
            <BrandMark className="!h-10 !w-10 !min-w-10" />
            <span className="min-w-0">
              <span className="crm-brand-text block truncate text-[13px] sm:text-[15px]">{t('brand.name')}</span>
              <span className="crm-brand-sub hidden sm:block">{t('brand.tagline')}</span>
            </span>
          </Link>
          <div className="flex items-center gap-3">
            <LanguageSwitcher />
            {onLoginRoot && !registrationOpen ? null : onLoginRoot ? (
              <Link
                to="/register"
                className="text-xs font-semibold uppercase tracking-wider text-hub hover:underline"
              >
                {t('chrome.register')}
              </Link>
            ) : (
              <Link
                to="/login"
                className="text-xs font-semibold uppercase tracking-wider text-hub hover:underline"
              >
                {t('chrome.login')}
              </Link>
            )}
          </div>
        </div>
      </header>

      <main
        id="main-content"
        className={
          immersive
            ? 'flex-1 animate-fade-up'
            : 'crm-shell flex-1 animate-fade-up py-7 sm:py-9'
        }
      >
        {children}
      </main>

      {!immersive ? <SiteFooter /> : null}
    </div>
  );
}
