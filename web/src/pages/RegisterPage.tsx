import { FormEvent, useEffect, useMemo, useState } from 'react';
import { Link, Navigate, useNavigate } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { api, ApiError, loadCsrf } from '../api/client';
import { useAuth } from '../auth/AuthProvider';
import { PublicChrome } from '../layout/PublicChrome';
import '../auth/auth-hero.css';

type SetupStatus = {
  needs_setup: boolean;
  registration_open?: boolean;
};

function passwordLevel(pwd: string): number {
  if (pwd.length < 8) return pwd.length === 0 ? 0 : 1;
  let score = 1;
  if (pwd.length >= 10) score++;
  if (/[A-Z]/.test(pwd) && /[a-z]/.test(pwd)) score++;
  if (/\d/.test(pwd) || /[^A-Za-z0-9]/.test(pwd)) score++;
  return Math.min(4, score);
}

export function RegisterPage() {
  const { t } = useTranslation();
  const { user, ready, refresh } = useAuth();
  const navigate = useNavigate();
  const [setup, setSetup] = useState<SetupStatus | null>(null);
  const [name, setName] = useState('');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [seedDemo, setSeedDemo] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<{ email?: string; password?: string }>({});
  const [busy, setBusy] = useState(false);
  const level = useMemo(() => passwordLevel(password), [password]);

  useEffect(() => {
    void loadCsrf()
      .then(() => api<SetupStatus & { ok: boolean }>('/api/setup/status'))
      .then((r) =>
        setSetup({
          needs_setup: !!r.needs_setup,
          registration_open: r.registration_open !== false,
        })
      )
      .catch(() => setSetup({ needs_setup: false, registration_open: true }));
  }, []);

  if (ready && user) return <Navigate to="/" replace />;

  if (setup && setup.registration_open === false) {
    return (
      <PublicChrome>
        <div className="auth-stage-immersive animate-fade-up">
          <div className="auth-stage-immersive__copy">
            <p className="crm-eyebrow">{t('register.eyebrow')}</p>
            <h1>{t('register.closedTitle')}</h1>
            <p>{t('register.closedLead')}</p>
          </div>
          <div className="auth-stage-immersive__panel">
            <div className="crm-card p-6 sm:p-8 text-center">
              <Link to="/login" className="crm-btn-primary inline-flex !min-h-11 px-5 text-sm">
                {t('register.signIn')}
              </Link>
            </div>
          </div>
        </div>
      </PublicChrome>
    );
  }

  const firstAdmin = !!setup?.needs_setup;

  function validate(): boolean {
    const next: { email?: string; password?: string } = {};
    const em = email.trim().toLowerCase();
    if (!em || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(em)) {
      next.email = t('register.invalidEmail');
    }
    if (password.length < 8) {
      next.password = t('register.invalidPassword');
    }
    setFieldErrors(next);
    return Object.keys(next).length === 0;
  }

  async function onSubmit(e: FormEvent) {
    e.preventDefault();
    setError(null);
    if (!validate()) return;
    setBusy(true);
    try {
      await api('/api/register', {
        method: 'POST',
        body: JSON.stringify({
          name: name.trim(),
          email: email.trim().toLowerCase(),
          password,
          seed_demo: seedDemo,
        }),
      });
      await refresh();
      navigate('/');
    } catch (err) {
      if (err instanceof ApiError) setError(err.message);
      else setError(t('register.errorGeneric'));
    } finally {
      setBusy(false);
    }
  }

  return (
    <PublicChrome>
      <div className="auth-stage-immersive animate-fade-up">
        <div className="auth-stage-immersive__copy">
          <p className="crm-eyebrow">{t('register.eyebrow')}</p>
          <h1>{firstAdmin ? t('register.titleFirst') : t('register.title')}</h1>
          <p>{firstAdmin ? t('register.leadFirst') : t('register.lead')}</p>
          <ul className="auth-stage-immersive__meta">
            <li>
              <b aria-hidden="true" /> {t('register.step1')}
            </li>
            <li>
              <b aria-hidden="true" /> {t('register.step2')}
            </li>
            <li>
              <b aria-hidden="true" /> {t('register.step3')}
            </li>
          </ul>
        </div>

        <div className="auth-stage-immersive__panel animate-fade-up-delay">
          <div className="crm-card p-6 sm:p-8">
            <h2 className="crm-display mb-1 text-xl font-bold text-hub-ink">{t('register.cardTitle')}</h2>
            <p className="mb-6 text-sm text-slate-500">
              {firstAdmin ? t('register.cardHintFirst') : t('register.cardHint')}
            </p>
            {error ? (
              <p className="crm-form-alert" role="alert">
                {error}
              </p>
            ) : null}
            <form className="space-y-4" onSubmit={(e) => void onSubmit(e)} noValidate>
              <label className="block text-sm">
                <span className="mb-1.5 block font-semibold text-slate-700">{t('register.name')}</span>
                <input
                  className="crm-input !min-h-12"
                  value={name}
                  onChange={(e) => setName(e.target.value)}
                  maxLength={120}
                  placeholder={t('register.namePlaceholderAdmin')}
                  autoComplete="name"
                />
              </label>
              <label className="block text-sm">
                <span className="mb-1.5 block font-semibold text-slate-700">{t('register.email')}</span>
                <input
                  type="email"
                  required
                  autoComplete="username"
                  className={`crm-input !min-h-12${fieldErrors.email ? ' is-invalid' : ''}`}
                  placeholder="you@firma.pl"
                  value={email}
                  aria-invalid={fieldErrors.email ? true : undefined}
                  aria-describedby={fieldErrors.email ? 'reg-email-err' : undefined}
                  onChange={(e) => {
                    setEmail(e.target.value);
                    if (fieldErrors.email) setFieldErrors((f) => ({ ...f, email: undefined }));
                  }}
                />
                {fieldErrors.email ? (
                  <p id="reg-email-err" className="crm-field-error">
                    {fieldErrors.email}
                  </p>
                ) : null}
              </label>
              <label className="block text-sm">
                <span className="mb-1.5 block font-semibold text-slate-700">{t('register.password')}</span>
                <input
                  type="password"
                  required
                  minLength={8}
                  autoComplete="new-password"
                  className={`crm-input !min-h-12${fieldErrors.password ? ' is-invalid' : ''}`}
                  placeholder={t('register.passwordPlaceholder')}
                  value={password}
                  aria-invalid={fieldErrors.password ? true : undefined}
                  aria-describedby="reg-pwd-hint"
                  onChange={(e) => {
                    setPassword(e.target.value);
                    if (fieldErrors.password) setFieldErrors((f) => ({ ...f, password: undefined }));
                  }}
                />
                <div className="crm-pwd-meter" data-level={level} aria-hidden="true">
                  <span />
                  <span />
                  <span />
                  <span />
                </div>
                <p id="reg-pwd-hint" className="crm-field-hint">
                  {fieldErrors.password || t('register.passwordHint')}
                </p>
              </label>
              <label className="flex items-start gap-2 text-sm text-slate-700">
                <input
                  type="checkbox"
                  className="mt-1"
                  checked={seedDemo}
                  onChange={(e) => setSeedDemo(e.target.checked)}
                />
                <span>{t('register.seedDemo')}</span>
              </label>
              <button
                type="submit"
                className="crm-btn-primary w-full !min-h-12 text-base"
                disabled={busy}
              >
                {busy ? t('register.submitting') : setup === null ? t('register.loading') : t('register.submit')}
              </button>
            </form>
            <p className="mt-5 text-center text-sm text-slate-500">
              {t('register.hasAccount')}{' '}
              <Link className="font-semibold text-hub underline" to="/login">
                {t('register.signIn')}
              </Link>
            </p>
          </div>
        </div>
      </div>
    </PublicChrome>
  );
}
