import type { ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import './SiteFooter.css';
import { useRegistrationOpen } from '../auth/useRegistrationOpen';

function IconChip({ children }: { children: ReactNode }) {
  return <span className="inline-flex items-center gap-2">{children}</span>;
}

export function SiteFooter() {
  const { t } = useTranslation();
  const registrationOpen = useRegistrationOpen();

  return (
    <footer className="forge-site-footer crm-site-footer relative mt-auto shrink-0">
      <div className="mx-auto max-w-7xl px-4 pb-4 pt-12 sm:px-6 lg:px-8">
        <div className="grid grid-cols-1 gap-8 md:grid-cols-3">
          <div className="space-y-4">
            <p className="text-lg font-bold tracking-tight text-white">{t('brand.name')}</p>
            <p className="footer-text leading-relaxed">{t('footer.blurb')}</p>
          </div>

          <div>
            <h3 className="footer-heading mb-3 font-bold">
              <IconChip>{t('footer.product')}</IconChip>
            </h3>
            <ul className="footer-text space-y-1">
              <li>
                <Link to="/login">{t('footer.login')}</Link>
              </li>
              {registrationOpen ? (
                <li>
                  <Link to="/register">{t('footer.createAdmin')}</Link>
                </li>
              ) : null}
              <li>
                <a href="/polityka-prywatnosci">{t('footer.privacy')}</a>
              </li>
            </ul>
          </div>

          <div>
            <h3 className="footer-heading mb-3 font-bold">
              <IconChip>{t('footer.demoContact')}</IconChip>
            </h3>
            <div className="footer-contact space-y-2 footer-text">
              <div>office@example.com</div>
              <div>(+48) 000 000 000</div>
              <div>{t('footer.address')}</div>
            </div>
          </div>
        </div>
      </div>

      <div className="ft-bottom">
        <div className="mx-auto max-w-7xl px-4 py-4 sm:px-6 lg:px-8">
          <div className="footer-text flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
            <div>{t('footer.copyright')}</div>
            <a href="/polityka-prywatnosci" className="ft-link">
              {t('footer.privacyPolicy')}
            </a>
          </div>
        </div>
      </div>
    </footer>
  );
}
