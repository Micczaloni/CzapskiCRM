import { useEffect, useState } from 'react';

/**
 * Czy publiczna rejestracja jest włączona (PUBLIC_REGISTER w .env).
 * Jedno zapytanie na sesję strony; do czasu odpowiedzi zwraca false,
 * żeby nie pokazywać linku „Załóż konto”, który zaraz zniknie.
 */
let cached: boolean | null = null;
let pending: Promise<boolean> | null = null;

function fetchRegistrationOpen(): Promise<boolean> {
  if (cached !== null) return Promise.resolve(cached);
  if (!pending) {
    pending = fetch('/api/setup/status', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then((r) => (r.ok ? r.json() : null))
      .then((j: { registration_open?: boolean } | null) => {
        cached = !!j && j.registration_open !== false;
        return cached;
      })
      .catch(() => {
        cached = false;
        return false;
      });
  }
  return pending;
}

export function useRegistrationOpen(): boolean {
  const [open, setOpen] = useState<boolean>(cached ?? false);
  useEffect(() => {
    let alive = true;
    void fetchRegistrationOpen().then((v) => {
      if (alive) setOpen(v);
    });
    return () => {
      alive = false;
    };
  }, []);
  return open;
}
