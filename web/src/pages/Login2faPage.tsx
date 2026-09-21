import { FormEvent, useState } from 'react';
import { Link, Navigate, useNavigate } from 'react-router-dom';
import { ApiError } from '../api/client';
import { useAuth } from '../auth/AuthProvider';
import { phpGatePath } from '../auth/sessionGate';
import { PublicChrome } from '../layout/PublicChrome';
import '../auth/auth-hero.css';

export function Login2faPage() {
  const { user, ready, gates, verify2fa } = useAuth();
  const navigate = useNavigate();
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const gate = phpGatePath(gates);
  if (ready && user && gate) return <Navigate to={gate} replace />;
  if (ready && user) return <Navigate to="/" replace />;

  async function onSubmit(e: FormEvent) {
    e.preventDefault();
    setError(null);
    if (!/^\d{6}$/.test(code.trim()) && !/^[a-z0-9-]{8,}$/i.test(code.trim())) {
      setError('Wpisz 6-cyfrowy kod z aplikacji albo kod zapasowy.');
      return;
    }
    setBusy(true);
    try {
      const result = await verify2fa(code);
      if (result.phpRedirect) {
        navigate(result.phpRedirect);
        return;
      }
      navigate('/');
    } catch (err) {
      if (err instanceof ApiError && err.status === 401) {
        const expired =
          err.code.includes('wygas') ||
          (typeof err.payload.redirect === 'string' && err.payload.redirect === '/login');
        if (expired) {
          navigate('/login');
          return;
        }
      }
      setError(err instanceof ApiError ? err.message : 'Nie udało się zweryfikować kodu.');
    } finally {
      setBusy(false);
    }
  }

  return (
    <PublicChrome>
      <div className="auth-stage-immersive animate-fade-up">
        <div className="auth-stage-immersive__copy">
          <p className="crm-eyebrow">Weryfikacja</p>
          <h1>Kod 2FA</h1>
          <p>Wpisz kod z aplikacji uwierzytelniającej albo kod zapasowy, aby dokończyć logowanie.</p>
          <ul className="auth-stage-immersive__meta">
            <li>
              <b aria-hidden="true" /> Aplikacja authenticator
            </li>
            <li>
              <b aria-hidden="true" /> Kod zapasowy
            </li>
          </ul>
        </div>
        <div className="auth-stage-immersive__panel animate-fade-up-delay">
          <form className="crm-card p-6 sm:p-8 space-y-4" onSubmit={(e) => void onSubmit(e)} noValidate>
            {error ? (
              <p className="crm-form-alert" role="alert">
                {error}
              </p>
            ) : null}
            <label className="block text-sm">
              <span className="mb-1.5 block font-semibold text-slate-700">Kod</span>
              <input
                className={`crm-input !min-h-12${error ? ' is-invalid' : ''}`}
                inputMode="numeric"
                autoComplete="one-time-code"
                required
                value={code}
                aria-invalid={error ? true : undefined}
                onChange={(e) => {
                  setCode(e.target.value);
                  if (error) setError(null);
                }}
              />
            </label>
            <button type="submit" className="crm-btn-primary w-full !min-h-12" disabled={busy}>
              {busy ? 'Sprawdzam…' : 'Potwierdź'}
            </button>
            <p className="text-center text-sm text-slate-500">
              <Link to="/login" className="font-semibold text-hub underline">
                Wróć do logowania
              </Link>
            </p>
          </form>
        </div>
      </div>
    </PublicChrome>
  );
}
