import { FormEvent, useEffect, useRef, useState } from 'react';
import { Link, Navigate, useNavigate } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { api, ApiError, loadCsrf } from '../api/client';
import { useAuth } from '../auth/AuthProvider';
import { phpGatePath } from '../auth/sessionGate';
import { useRegistrationOpen } from '../auth/useRegistrationOpen';
import { PublicChrome } from '../layout/PublicChrome';
import '../auth/auth-hero.css';
export function LoginPage() {
  const { t } = useTranslation();
  const { user, ready, gates, login } = useAuth();
  const navigate = useNavigate();
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [forgot, setForgot] = useState(false);
  const [forgotMsg, setForgotMsg] = useState<string | null>(null);
  const [showPwd, setShowPwd] = useState(false);
  const [needsSetup, setNeedsSetup] = useState(false);
  const registrationOpen = useRegistrationOpen();
  const emailInputRef = useRef<HTMLInputElement>(null);

  useEffect(() => {
    void loadCsrf()
      .then(() => api<{ needs_setup?: boolean }>('/api/setup/status'))
      .then((r) => {
        if (r.needs_setup) setNeedsSetup(true);
      })
      .catch(() => {
        /* ignore — login still works */
      });
  }, []);

  const gate = phpGatePath(gates);
  if (ready && user && gate) return <Navigate to={gate} replace />;
  if (ready && user) return <Navigate to="/" replace />;

  async function onSubmit(e: FormEvent) {
    e.preventDefault();
    setError(null);
    setBusy(true);
    try {
      const result = await login(email.trim().toLowerCase(), password);
      if (result.need2fa) {
        navigate('/login/2fa');
        return;
      }
      if (result.phpRedirect) {
        navigate(result.phpRedirect);
        return;
      }
      navigate('/');
    } catch (err) {
      if (err instanceof ApiError) {
        setError(err.message);
      } else {
        setError(t('login.offline'));
      }
    } finally {
      setBusy(false);
    }
  }

  return (
    <PublicChrome>
      <div className="auth-stage-immersive animate-fade-up">
        <div className="auth-stage-immersive__copy">
          <p className="crm-eyebrow">{t('login.eyebrow')}</p>
          <h1>{t('login.title')}</h1>
          <p>{t('login.lead')}</p>
          <p className="!mt-3 !text-sm !text-slate-300/90">{t('login.visualHint')}</p>
          <ul className="auth-stage-immersive__meta" aria-label={t('login.visualHint')}>
            <li>
              <b aria-hidden="true" /> {t('login.step1')}
            </li>
            <li>
              <b aria-hidden="true" /> {t('login.step2')}
            </li>
            <li>
              <b aria-hidden="true" /> {t('login.step3')}
            </li>
          </ul>
        </div>

        <div className="auth-stage-immersive__panel animate-fade-up-delay">
          <div className="crm-card p-6 sm:p-8">
            <h2 className="crm-display mb-1 text-xl font-bold text-hub-ink">{t('login.cardTitle')}</h2>
            <p className="mb-6 text-sm text-slate-500">{t('login.cardHint')}</p>
            {needsSetup ? (
              <p
                className="mb-4 rounded-xl border border-amber-200/80 bg-amber-50 px-3.5 py-3 text-sm font-medium text-amber-950"
                role="status"
              >
                {t('login.setupBanner')}{' '}
                <Link className="font-semibold text-hub underline" to="/register">
                  {t('login.setupCta')}
                </Link>
              </p>
            ) : null}
            {error ? (
              <p className="crm-form-alert" role="alert">
                {error}
              </p>
            ) : null}
            <form className="space-y-4" onSubmit={(e) => void onSubmit(e)} noValidate>
              <label className="block text-sm">
                <span className="mb-1.5 block font-semibold text-slate-700">{t('login.email')}</span>
                <input
                  ref={emailInputRef}
                  id="login-email"
                  name="email"
                  type="email"
                  autoComplete="username"
                  required
                  maxLength={190}
                  className={`crm-input !min-h-12${error ? ' is-invalid' : ''}`}
                  placeholder="jan.kowalski@firma.pl"
                  value={email}
                  aria-invalid={error ? true : undefined}
                  onChange={(e) => {
                    setEmail(e.target.value);
                    if (error) setError(null);
                  }}
                />
              </label>
              <label className="block text-sm">
                <span className="mb-1.5 block font-semibold text-slate-700">{t('login.password')}</span>
                <div className="crm-pwd-wrap">
                  <input
                    name="password"
                    type={showPwd ? 'text' : 'password'}
                    autoComplete="current-password"
                    required
                    maxLength={200}
                    className={`crm-input !min-h-12 !pr-12${error ? ' is-invalid' : ''}`}
                    placeholder={t('login.passwordPlaceholder')}
                    value={password}
                    aria-invalid={error ? true : undefined}
                    onChange={(e) => {
                      setPassword(e.target.value);
                      if (error) setError(null);
                    }}
                  />
                  <button
                    type="button"
                    tabIndex={-1}
                    aria-label={showPwd ? t('login.hidePassword') : t('login.showPassword')}
                    className="crm-pwd-toggle"
                    onClick={() => setShowPwd((v) => !v)}
                  >
                    {showPwd ? (
                      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" aria-hidden="true">
                        <path strokeLinecap="round" strokeLinejoin="round" d="M3.98 8.223A10.477 10.477 0 001.934 12C3.226 16.338 7.244 19.5 12 19.5c.993 0 1.953-.138 2.863-.395M6.228 6.228A10.45 10.45 0 0112 4.5c4.756 0 8.773 3.162 10.065 7.498a10.523 10.523 0 01-4.293 5.774M6.228 6.228L3 3m3.228 3.228l3.65 3.65m7.894 7.894L21 21m-3.228-3.228l-3.65-3.65m0 0a3 3 0 10-4.243-4.243m4.242 4.242L9.88 9.88" />
                      </svg>
                    ) : (
                      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" aria-hidden="true">
                        <path strokeLinecap="round" strokeLinejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178z" /><path strokeLinecap="round" strokeLinejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                      </svg>
                    )}
                  </button>
                </div>
              </label>
              <button type="submit" className="crm-btn-primary w-full !min-h-12 text-base" disabled={busy}>
                {busy ? t('login.submitting') : t('login.submit')}
              </button>
            </form>

            <div className="crm-login-card-foot">
              <button
                type="button"
                className="crm-login-card-foot__link"
                onClick={() => {
                  setForgot((v) => {
                    const next = !v;
                    if (next) {
                      setForgotMsg(null);
                      setTimeout(() => emailInputRef.current?.focus(), 50);
                    }
                    return next;
                  });
                }}
              >
                {t('login.forgot')}
              </button>

              {forgot ? (
                <div className="crm-login-forgot space-y-3 rounded-xl bg-slate-50 px-3 py-3 text-sm text-slate-600">
                  <p className="font-medium text-slate-700">{t('login.forgotHint')}</p>
                  <label className="block space-y-1">
                    <span className="text-xs font-semibold uppercase tracking-wide text-slate-400">{t('login.forgotEmail')}</span>
                    <input
                      type="email"
                      className="crm-input"
                      placeholder="jan.kowalski@firma.pl"
                      value={email}
                      onChange={(e) => setEmail(e.target.value)}
                      autoComplete="username"
                    />
                  </label>
                  <button
                    type="button"
                    className="crm-btn-ghost !min-h-10 w-full text-sm"
                    disabled={busy || email.trim() === ''}
                    onClick={() => {
                      setBusy(true);
                      setForgotMsg(null);
                      void api<{ ok: boolean; message?: string }>('/api/password-reset/request', {
                        method: 'POST',
                        body: JSON.stringify({ email: email.trim().toLowerCase() }),
                      })
                        .then((r) => setForgotMsg(r.message || 'Jeśli konto istnieje, wyślemy wiadomość.'))
                        .catch((err: Error) => setForgotMsg(err.message))
                        .finally(() => setBusy(false));
                    }}
                  >
                    {busy ? t('login.sending') : t('login.sendReset')}
                  </button>
                  {forgotMsg ? (
                    <p className="rounded-lg bg-green-50 px-3 py-2 text-sm font-medium text-green-700">{forgotMsg}</p>
                  ) : null}
                  <p className="text-xs text-slate-500">{t('login.forgotFallback')}</p>
                </div>
              ) : null}

              <div className="crm-login-card-foot__secondary">
                {registrationOpen ? (
                  <p className="text-slate-500">
                    {t('login.noAccount')}{' '}
                    <Link className="font-semibold text-hub underline" to="/register">
                      {t('login.createAccount')}
                    </Link>
                  </p>
                ) : (
                  <p className="text-slate-500">{t('login.askAdmin')}</p>
                )}
                <a href="/polityka-prywatnosci" className="crm-login-card-foot__muted">
                  {t('login.privacy')}
                </a>
              </div>
            </div>
          </div>
        </div>
      </div>
    </PublicChrome>
  );
}
