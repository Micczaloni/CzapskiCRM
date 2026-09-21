import { FormEvent, useState } from 'react';
import { Link, Navigate, useSearchParams } from 'react-router-dom';
import { api } from '../api/client';
import { useAuth } from '../auth/AuthProvider';
import { PublicChrome } from '../layout/PublicChrome';
import '../auth/auth-hero.css';

export function ResetHaslaPage() {
  const { ready, user } = useAuth();
  const [params] = useSearchParams();
  const token = params.get('token') || '';
  const [error, setError] = useState<string | null>(null);
  const [ok, setOk] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [pwd, setPwd] = useState('');
  const [pwd2, setPwd2] = useState('');

  if (ready && user) return <Navigate to="/" replace />;

  async function onSubmit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault();
    setError(null);
    setOk(null);
    if (pwd.length < 8) {
      setError('Hasło musi mieć co najmniej 8 znaków.');
      return;
    }
    if (pwd !== pwd2) {
      setError('Hasła muszą być takie same.');
      return;
    }
    setBusy(true);
    try {
      const r = await api<{ ok: boolean; message?: string }>('/api/password-reset/confirm', {
        method: 'POST',
        body: JSON.stringify({
          token,
          password: pwd,
          password2: pwd2,
        }),
      });
      setOk(r.message || 'Hasło zmienione. Możesz się zalogować.');
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Nie udało się ustawić hasła.');
    } finally {
      setBusy(false);
    }
  }

  return (
    <PublicChrome>
      <div className="auth-stage-immersive animate-fade-up">
        <div className="auth-stage-immersive__copy">
          <p className="crm-eyebrow">Konto</p>
          <h1>Nowe hasło</h1>
          <p>Ustaw nowe hasło do konta demo. Link resetu dostajesz e-mailem po użyciu „Nie pamiętam hasła” na logowaniu.</p>
        </div>
        <div className="auth-stage-immersive__panel animate-fade-up-delay">
          <div className="crm-card p-6 sm:p-8 space-y-4">
            {ok ? (
              <div className="space-y-4 text-center">
                <p className="rounded-xl bg-emerald-50 px-3 py-2 text-sm font-medium text-emerald-800" role="status">
                  {ok}
                </p>
                <Link className="crm-btn-primary inline-flex !min-h-11 items-center px-5" to="/login">
                  Przejdź do logowania
                </Link>
              </div>
            ) : token === '' ? (
              <div className="space-y-4 text-center">
                <p className="text-sm text-slate-600">
                  Brak tokenu w linku. Wróć do logowania i użyj „Nie pamiętam hasła”, albo{' '}
                  <Link className="font-semibold text-hub underline" to="/register">
                    załóż nowe konto
                  </Link>
                  .
                </p>
                <Link className="crm-btn-primary inline-flex !min-h-11 items-center px-5" to="/login">
                  Wróć do logowania
                </Link>
              </div>
            ) : (
              <form className="space-y-4" onSubmit={(e) => void onSubmit(e)} noValidate>
                {error ? (
                  <p className="crm-form-alert" role="alert">
                    {error}
                  </p>
                ) : null}
                <label className="block text-sm">
                  <span className="mb-1.5 block font-semibold text-slate-700">Nowe hasło</span>
                  <input
                    className={`crm-input !min-h-12${error ? ' is-invalid' : ''}`}
                    type="password"
                    required
                    minLength={8}
                    autoComplete="new-password"
                    value={pwd}
                    onChange={(e) => {
                      setPwd(e.target.value);
                      if (error) setError(null);
                    }}
                  />
                </label>
                <label className="block text-sm">
                  <span className="mb-1.5 block font-semibold text-slate-700">Powtórz hasło</span>
                  <input
                    className={`crm-input !min-h-12${error ? ' is-invalid' : ''}`}
                    type="password"
                    required
                    minLength={8}
                    autoComplete="new-password"
                    value={pwd2}
                    onChange={(e) => {
                      setPwd2(e.target.value);
                      if (error) setError(null);
                    }}
                  />
                </label>
                <button className="crm-btn-primary w-full !min-h-12" type="submit" disabled={busy}>
                  {busy ? 'Zapisywanie…' : 'Ustaw hasło'}
                </button>
              </form>
            )}
          </div>
        </div>
      </div>
    </PublicChrome>
  );
}
