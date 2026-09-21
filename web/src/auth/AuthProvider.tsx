import { createContext, useContext, useEffect, useMemo, useState, type ReactNode } from 'react';
import { api, ApiError, getCsrf, loadCsrf, setCsrf, setUnauthorizedHandler } from '../api/client';
import { clearSearchHistory } from '../layout/GlobalSearch';
import type { MeResponse, Pipeline, SessionGates, User } from '../types';

export type LoginResult = {
  need2fa: boolean;
  phpRedirect?: string;
};

type AuthState = {
  ready: boolean;
  user: User | null;
  unread: number;
  pipelines: Pipeline[];
  gates: SessionGates | null;
  login: (email: string, password: string) => Promise<LoginResult>;
  verify2fa: (code: string) => Promise<LoginResult>;
  logout: () => Promise<void>;
  refresh: () => Promise<void>;
};

const emptyGates: SessionGates = {
  must_change_password: false,
  rodo_consent_required: false,
  totp_required: false,
};

const AuthContext = createContext<AuthState | null>(null);

function applyMe(me: MeResponse): {
  user: User;
  unread: number;
  pipelines: Pipeline[];
  gates: SessionGates;
} {
  return {
    user: me.user,
    unread: me.unread ?? 0,
    pipelines: me.pipelines ?? [],
    gates: me.gates ?? emptyGates,
  };
}

export function AuthProvider({ children }: { children: ReactNode }) {
  const [ready, setReady] = useState(false);
  const [user, setUser] = useState<User | null>(null);
  const [unread, setUnread] = useState(0);
  const [pipelines, setPipelines] = useState<Pipeline[]>([]);
  const [gates, setGates] = useState<SessionGates | null>(null);

  function clearSession() {
    setUser(null);
    setUnread(0);
    setPipelines([]);
    setGates(null);
  }

  async function refresh() {
    await loadCsrf();
    try {
      const me = await api<MeResponse>('/api/me');
      const next = applyMe(me);
      setUser(next.user);
      setUnread(next.unread);
      setPipelines(next.pipelines);
      setGates(next.gates);
    } catch (err) {
      if (err instanceof ApiError && err.status === 401) {
        clearSession();
        return;
      }
      throw err;
    }
  }

  useEffect(() => {
    setUnauthorizedHandler(clearSession);
    void refresh()
      .catch(() => {
        clearSession();
      })
      .finally(() => setReady(true));
    return () => setUnauthorizedHandler(null);
  }, []);

  const value = useMemo<AuthState>(
    () => ({
      ready,
      user,
      unread,
      pipelines,
      gates,
      async login(email, password) {
        await loadCsrf();
        const data = await api<{
          ok: boolean;
          need_2fa?: boolean;
          csrf?: string;
          redirect?: string;
          must_change_password?: boolean;
          user?: User;
        }>('/api/login', {
          method: 'POST',
          body: JSON.stringify({ email, password, _csrf: getCsrf() }),
        });
        if (data.csrf) setCsrf(data.csrf);
        if (data.need_2fa) return { need2fa: true };
        await refresh();
        const phpRedirect =
          data.must_change_password || data.redirect === '/profil?force=1'
            ? '/profil?force=1'
            : undefined;
        return { need2fa: false, phpRedirect };
      },
      async verify2fa(code) {
        const data = await api<{
          ok: boolean;
          csrf?: string;
          redirect?: string;
          user?: User;
        }>('/api/login/2fa', {
          method: 'POST',
          body: JSON.stringify({ code, _csrf: getCsrf() }),
        });
        if (data.csrf) setCsrf(data.csrf);
        await refresh();
        const phpRedirect =
          typeof data.redirect === 'string' && data.redirect.startsWith('/profil')
            ? data.redirect
            : undefined;
        return { need2fa: false, phpRedirect };
      },
      async logout() {
        try {
          await loadCsrf();
          await api('/api/logout', { method: 'POST', body: JSON.stringify({ _csrf: getCsrf() }) });
        } catch {
          /* cookie may remain if CSRF failed — hard redirect still helps UX */
        } finally {
          clearSession();
          clearSearchHistory();
          setCsrf('');
        }
      },
      refresh,
    }),
    [ready, user, unread, pipelines, gates]
  );

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

export function useAuth(): AuthState {
  const ctx = useContext(AuthContext);
  if (!ctx) throw new Error('useAuth must be used within AuthProvider');
  return ctx;
}
