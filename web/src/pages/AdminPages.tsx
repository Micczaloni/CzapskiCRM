import { FormEvent, useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { api, isReauthRequired, secureDownload } from '../api/client';
import { useAuth } from '../auth/AuthProvider';
import { useReauthConfirm } from '../auth/ReauthProvider';
import { Alert, Loading, OkMsg } from '../ui/status';
import { PageHeading, PageHelp } from '../ui/PageHelp';
import { ConfirmDialog } from '../ui/ConfirmDialog';
import { Select } from '../ui/Select';
import { OsmMap } from '../ui/OsmMap';
import { phpToolsAdmin } from '../layout/phpNav';

export function AdminHubPage() {
  return (
    <section className="space-y-5">
      <div className="crm-page-heading">
        <p className="crm-eyebrow">Administracja</p>
        <h1 className="mt-1 flex flex-wrap items-center gap-2 text-2xl font-bold tracking-tight text-hub-ink">
          <span>Panel administracyjny</span>
          <PageHelp
            why="Tu zbierasz narzędzia tylko dla admina — konta, cele, audyt, RODO, kopie i alerty."
            how="Wybierz kafelek. Z podstron wracasz przyciskiem „Panel administracyjny”."
            who="Tylko administrator."
          />
        </h1>
        <p className="mt-1.5 max-w-2xl text-sm leading-relaxed text-slate-500">
          Użytkownicy, cele sprzedaży, historia zmian i bezpieczeństwo systemu.
        </p>
      </div>
      <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        {phpToolsAdmin.map((item) => (
          <Link key={item.href} to={item.href} className="crm-admin-tile">
            <span className="crm-admin-tile__icon" aria-hidden="true">
              {item.svgPath ? (
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round">
                  <path d={item.svgPath} />
                </svg>
              ) : (
                (item.label.slice(0, 2).toUpperCase())
              )}
            </span>
            <span className="min-w-0">
              <span className="crm-admin-tile__title">{item.label}</span>
              {item.desc ? <span className="crm-admin-tile__desc">{item.desc}</span> : null}
            </span>
          </Link>
        ))}
      </div>
    </section>
  );
}

// ── Wskaźnik siły hasła ───────────────────────────────────────────────────────
function passwordStrength(p: string): { score: 0 | 1 | 2 | 3; label: string; color: string } {
  if (!p) return { score: 0, label: '', color: '' };
  let s = 0;
  if (p.length >= 8)  s++;
  if (p.length >= 12) s++;
  if (/[A-Z]/.test(p) && /[0-9]/.test(p)) s++;
  if (/[^A-Za-z0-9]/.test(p)) s++;
  if (s <= 1) return { score: 1, label: 'Słabe',   color: '#ef4444' };
  if (s === 2) return { score: 2, label: 'Dobre',   color: '#f59e0b' };
  return              { score: 3, label: 'Mocne',   color: '#22c55e' };
}

function PasswordStrengthBar({ password }: { password: string }) {
  const { score, label, color } = passwordStrength(password);
  if (!password) return null;
  return (
    <div style={{ marginTop: '0.375rem' }}>
      <div style={{ display: 'flex', gap: '3px', marginBottom: '0.25rem' }}>
        {[1, 2, 3].map(i => (
          <div key={i} style={{
            flex: 1, height: 3, borderRadius: 9999,
            background: i <= score ? color : '#e2e8f0',
            transition: 'background .2s',
          }} />
        ))}
      </div>
      <p style={{ fontSize: '0.7rem', color, fontWeight: 600 }}>{label}</p>
    </div>
  );
}

export function ProfilPage() {
  const { refresh, gates } = useAuth();
  const confirmReauth = useReauthConfirm();
  const [error, setError] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  const [revokeOpen, setRevokeOpen] = useState(false);
  const [newPassword, setNewPassword] = useState('');
  const [profile, setProfile] = useState<{
    display_name: string;
    email: string;
    totp_enabled: boolean;
    totp_suspended?: boolean;
    must_change_password: boolean;
  } | null>(null);
  const [totp, setTotp] = useState<{ secret: string; uri: string } | null>(null);
  const [backup, setBackup] = useState<string[] | null>(null);

  useEffect(() => {
    void api<{ ok: boolean; profile: NonNullable<typeof profile> }>('/api/profile')
      .then((r) => setProfile(r.profile))
      .catch((e: Error) => setError(e.message));
  }, []);

  async function post(body: Record<string, unknown>) {
    setError(null);
    const r = await api<{ ok: boolean; message?: string; totpSetup?: typeof totp; backupCodes?: string[] }>(
      '/api/profile',
      { method: 'POST', body: JSON.stringify(body) }
    );
    setMsg(r.message || 'OK');
    if (r.totpSetup) setTotp(r.totpSetup);
    if (r.backupCodes) setBackup(r.backupCodes);
    await refresh();
  }

  if (!profile) return error ? <Alert>{error}</Alert> : <Loading />;
  return (
    <section className="space-y-6">
      <PageHeading
        eyebrow="Konto"
        title="Mój profil"
        lead="Zarządzaj swoją nazwą wyświetlaną, hasłem i weryfikacją dwuskładnikową."
        help={{
          why: 'Hasło i kod z telefonu chronią skrzynkę i dane klientów. Imię widać przy komentarzach.',
          how: 'Zmień wyświetlaną nazwę i hasło. Dwuskładnikowo: pokaż klucz, wpisz kod z aplikacji Authenticator. Gdy admin tego wymaga, bez kodu nie wejdziesz dalej.',
        }}
      />
      {gates?.must_change_password ? <Alert>Musisz zmienić hasło, aby kontynuować.</Alert> : null}
      {gates?.totp_required ? <Alert>Włącz weryfikację dwuskładnikową, aby kontynuować.</Alert> : null}
      {error ? <Alert>{error}</Alert> : null}
      {msg ? <OkMsg>{msg}</OkMsg> : null}
      <form
        className="crm-card space-y-4 p-6"
        onSubmit={(e) => {
          e.preventDefault();
          const fd = new FormData(e.currentTarget);
          void post({ action: 'profile', display_name: fd.get('display_name') }).catch((err: Error) => setError(err.message));
        }}
      >
        <p className="text-sm text-slate-500">{profile.email}</p>
        <label className="block space-y-1">
          <span className="text-sm font-medium text-slate-700">Nazwa wyświetlana</span>
          <input name="display_name" defaultValue={profile.display_name} className="crm-input" />
        </label>
        <button className="crm-btn-primary" type="submit">
          Zapisz
        </button>
      </form>
      <form
        className="crm-card space-y-4 p-6"
            onSubmit={(e) => {
              e.preventDefault();
              const fd = new FormData(e.currentTarget);
              void (async () => {
                const ok = await confirmReauth('password_change', 'Podaj hasło, aby zmienić hasło.');
                if (!ok) return;
                await post({ action: 'password', current: fd.get('current'), next: fd.get('next') });
              })().catch((err: Error) => setError(err.message));
            }}
      >
        <h2 className="text-base font-semibold text-hub-ink">Zmiana hasła</h2>
        {!profile.must_change_password ? (
          <label className="block space-y-1">
            <span className="text-sm font-medium text-slate-700">Obecne hasło</span>
            <input name="current" type="password" autoComplete="current-password" className="crm-input" />
          </label>
        ) : null}
        <div className="space-y-1">
          <label className="block space-y-1">
            <span className="text-sm font-medium text-slate-700">Nowe hasło</span>
            <input
              name="next" type="password" autoComplete="new-password" required
              className="crm-input"
              value={newPassword}
              onChange={e => setNewPassword(e.target.value)}
            />
          </label>
          <PasswordStrengthBar password={newPassword} />
        </div>
        <button className="crm-btn-primary" type="submit">
          Zmień hasło
        </button>
      </form>
      <div className="crm-card space-y-4 p-6">
        <h2 className="text-base font-semibold text-hub-ink">Weryfikacja dwuskładnikowa</h2>
        {profile.totp_suspended ? <p className="text-sm text-slate-600">2FA jest tymczasowo wyłączone przez administratora. Zapisana konfiguracja zostanie zachowana.</p> : <>
        <p className="text-sm text-slate-600">{profile.totp_enabled ? '✓ Włączone — konto chronione aplikacją Authenticator.' : 'Wyłączone — zalecamy włączenie dla bezpieczeństwa.'}</p>
        {!profile.totp_enabled ? (
          <button
            type="button"
            className="crm-btn-primary"
            onClick={() =>
              void (async () => {
                if (!gates?.totp_required) {
                  const ok = await confirmReauth('totp_setup', 'Podaj hasło, aby włączyć weryfikację dwuskładnikową.');
                  if (!ok) return;
                }
                await post({ action: 'totp_start' });
              })().catch((e: Error) => setError(e.message))
            }
          >
            Włącz ochronę
          </button>
        ) : null}
        {totp ? (
          <form
            className="space-y-3"
            onSubmit={(e) => {
              e.preventDefault();
              const fd = new FormData(e.currentTarget);
              void (async () => {
                if (!gates?.totp_required) {
                  const ok = await confirmReauth('totp_setup', 'Podaj hasło, aby potwierdzić konfigurację 2FA.');
                  if (!ok) return;
                }
                await post({ action: 'totp_confirm', code: fd.get('code') });
              })().catch((err: Error) => setError(err.message));
            }}
          >
            <div className="rounded-xl bg-slate-50 p-3">
              <p className="mb-1 text-xs font-semibold uppercase tracking-wide text-slate-400">Klucz — wpisz w aplikację (np. Google Authenticator)</p>
              <div className="flex items-center gap-2">
                <code className="flex-1 rounded-lg bg-white px-3 py-2 font-mono text-sm text-slate-800 border border-slate-200 select-all break-all">
                  {totp.secret}
                </code>
                <button
                  type="button"
                  className="crm-btn-ghost !min-h-9 !px-3 text-xs shrink-0"
                  onClick={() => void navigator.clipboard.writeText(totp.secret).catch(() => null)}
                >
                  Kopiuj
                </button>
              </div>
            </div>
            <label className="block space-y-1">
              <span className="text-sm font-medium text-slate-700">Kod z aplikacji</span>
              <input name="code" inputMode="numeric" autoComplete="one-time-code" placeholder="000000" required className="crm-input" />
            </label>
            <button className="crm-btn-primary" type="submit">
              Potwierdź
            </button>
          </form>
        ) : null}
        {backup ? (
          <pre className="pre">{backup.join('\n')}</pre>
        ) : null}
        {profile.totp_enabled ? (
          <form
            className="space-y-3"
            onSubmit={(e) => {
              e.preventDefault();
              const fd = new FormData(e.currentTarget);
              void (async () => {
                const ok = await confirmReauth('totp_disable', 'Podaj hasło, aby wyłączyć 2FA.');
                if (!ok) return;
                await post({ action: 'totp_disable', code: fd.get('code'), password: fd.get('password') });
              })().catch((err: Error) => setError(err.message));
            }}
          >
            <label className="block space-y-1">
              <span className="text-sm font-medium text-slate-700">Aktualne hasło</span>
              <input name="password" type="password" autoComplete="current-password" required className="crm-input" />
            </label>
            <label className="block space-y-1">
              <span className="text-sm font-medium text-slate-700">Kod z aplikacji</span>
              <input name="code" inputMode="numeric" autoComplete="one-time-code" placeholder="000000" required className="crm-input" />
            </label>
            <button className="crm-btn-ghost" type="submit">
              Wyłącz ochronę
            </button>
          </form>
        ) : null}
        </>}
      </div>
      <div className="crm-card space-y-3 p-6">
        <h2 className="text-base font-semibold text-hub-ink">Polityka prywatności</h2>
        <p className="text-sm text-slate-600">
          Możesz wycofać akceptację. System poprosi o ponowne potwierdzenie przed dalszą pracą.
        </p>
        <button
          type="button"
          className="crm-btn-ghost text-sm"
          onClick={() => setRevokeOpen(true)}
        >
          Wycofaj akceptację
        </button>
      </div>
      <ConfirmDialog
        open={revokeOpen}
        title="Wycofać akceptację polityki prywatności?"
        description="System zablokuje dostęp do CRM i poprosi o ponowne potwierdzenie przy następnym logowaniu. Twoje dane pozostają nienaruszone."
        confirmLabel="Wycofaj akceptację"
        cancelLabel="Anuluj"
        danger
        onConfirm={() => {
          setRevokeOpen(false);
          void api('/api/rodo/consent', { method: 'POST', body: JSON.stringify({ revoke: true }) })
            .then(() => refresh())
            .catch((e: Error) => setError(e.message));
        }}
        onCancel={() => setRevokeOpen(false)}
      />
    </section>
  );
}

export function RodoConsentPage() {
  const { refresh } = useAuth();
  const [error, setError] = useState<string | null>(null);
  return (
    <section className="space-y-6">
      <PageHeading
        eyebrow="Konto"
        title="Zgoda RODO"
        lead="Zaakceptuj politykę prywatności, aby korzystać z CRM."
        help={{
          why: 'RODO wymaga udokumentowanej zgody użytkownika na przetwarzanie danych — bez niej dostęp jest zablokowany.',
          how: 'Kliknij „Akceptuję" — zgoda jest zapisana jednorazowo. W razie pytań skontaktuj się z administratorem.',
        }}
      />
      <p>
        Zapoznaj się z{' '}
        <a href="/polityka-prywatnosci" target="_blank" rel="noreferrer" className="font-semibold text-hub underline">
          polityką prywatności
        </a>
        {' '}i zaakceptuj, aby kontynuować.
      </p>
      {error ? <Alert>{error}</Alert> : null}
      <button
        type="button"
        className="crm-btn-primary"
        onClick={() =>
          void api('/api/rodo/consent', { method: 'POST', body: JSON.stringify({ accept: true }) })
            .then(() => refresh())
            .then(() => {
              window.location.assign('/');
            })
            .catch((e: Error) => setError(e.message))
        }
      >
        Akceptuję
      </button>
    </section>
  );
}

// A02: sub-komponent z per-row stanem — bez getElementById
function UserRow({
  user: u,
  onSaved,
  onError,
  onReset,
}: {
  user: {
    email: string;
    display_name?: string;
    role?: string;
    role_label: string;
    is_active: number;
    env_admin?: boolean;
    www_group?: string | null;
  };
  onSaved: (msg: string) => void;
  onError: (msg: string) => void;
  onReset: (msg: string) => void;
}) {
  const [role, setRole] = useState(u.role || 'handlowiec');
  const [active, setActive] = useState(Number(u.is_active) === 1);
  const [pass, setPass] = useState('');
  const [showPass, setShowPass] = useState(false);
  const [confirmOpen, setConfirmOpen] = useState<'grant' | 'revoke' | null>(null);
  const confirmReauth = useReauthConfirm();

  async function doSave() {
    const isRoleEscalation = role === 'admin' && (u.role || 'handlowiec') !== 'admin';
    const isPasswordReset = pass.trim() !== '';
    if (isRoleEscalation || isPasswordReset || role !== (u.role || 'handlowiec')) {
      const ok = await confirmReauth('user_role_change', 'Zmiana roli lub hasła wymaga potwierdzenia hasłem.');
      if (!ok) return;
    }
    void api('/api/users', {
      method: 'POST',
      body: JSON.stringify({
        action: 'update',
        email: u.email,
        display_name: u.display_name || '',
        role,
        is_active: active ? 1 : 0,
        password: pass,
        confirm_admin: role === 'admin' && (u.role || 'handlowiec') !== 'admin' ? 1 : 0,
      }),
    })
      .then(() => {
        setPass('');
        onSaved(`Zapisano ${u.email}`);
      })
      .catch((err: Error) => onError(err.message));
  }

  return (
    <>
      <ConfirmDialog
        open={confirmOpen === 'grant'}
        title={`Nadać uprawnienia administratora?`}
        description={`Użytkownik ${u.display_name || u.email} uzyska pełny dostęp: widok danych wszystkich handlowców, zarządzanie kontami, backup, logi bezpieczeństwa. Operacja wymaga potwierdzenia.`}
        confirmLabel="Tak, nadaj uprawnienia"
        danger
        onConfirm={() => { setConfirmOpen(null); doSave(); }}
        onCancel={() => setConfirmOpen(null)}
      />
      <ConfirmDialog
        open={confirmOpen === 'revoke'}
        title={`Odebrać uprawnienia administratora?`}
        description={`Użytkownik ${u.display_name || u.email} straci dostęp do panelu administracyjnego. Rola zostanie zmieniona na: ${role === 'koordynator' ? 'Koordynator' : 'Handlowiec'}.`}
        confirmLabel="Tak, odbierz uprawnienia"
        danger
        onConfirm={() => { setConfirmOpen(null); doSave(); }}
        onCancel={() => setConfirmOpen(null)}
      />
    <tr>
      <td className="px-4 py-3">
        <div className="font-semibold text-hub-ink">{u.display_name || u.email}</div>
        <div className="text-xs text-slate-500">{u.email}</div>
      </td>
      <td className="px-4 py-3">
        <label className="sr-only" htmlFor={`role-row-${u.email}`}>Rola użytkownika {u.email}</label>
        <Select
          id={`role-row-${u.email}`}
          className="crm-input !min-h-10 text-sm"
          value={role}
          onChange={(e) => setRole(e.target.value)}
        >
          <option value="handlowiec">Handlowiec</option>
          <option value="koordynator">Koordynator (biuro)</option>
          <option value="admin">Administrator</option>
        </Select>
        {u.env_admin ? (
          <p className="mt-1 text-[11px] text-amber-700">Admin z konfiguracji serwera — zmiana roli w bazie nie odbiera dostępu.</p>
        ) : null}
      </td>
      <td className="px-4 py-3">
        <label className="inline-flex items-center gap-2 text-sm">
          <input type="checkbox" checked={active} onChange={(e) => setActive(e.target.checked)} />
          Aktywny
        </label>
      </td>
      <td className="px-4 py-3">
        {showPass ? (
          <div className="space-y-1">
            <label className="sr-only" htmlFor={`pass-row-${u.email}`}>Nowe hasło dla {u.email}</label>
            <input
              id={`pass-row-${u.email}`}
              className="crm-input !min-h-10 text-sm"
              type="password"
              placeholder="Nowe hasło"
              value={pass}
              onChange={(e) => setPass(e.target.value)}
              autoComplete="new-password"
            />
            <PasswordStrengthBar password={pass} />
          </div>
        ) : (
          <button
            type="button"
            className="text-xs font-semibold text-hub hover:underline"
            onClick={() => setShowPass(true)}
          >
            Zmień hasło
          </button>
        )}
      </td>
      <td className="px-4 py-3">
        <div className="flex flex-wrap gap-2">
          <button
            type="button"
            className="crm-btn-ghost !min-h-10 !px-3 text-sm"
            onClick={() => {
              const prevRole = u.role || 'handlowiec';
              if (role === 'admin' && prevRole !== 'admin') { setConfirmOpen('grant'); return; }
              if (prevRole === 'admin' && role !== 'admin') { setConfirmOpen('revoke'); return; }
              doSave();
            }}
          >
            Zapisz
          </button>
          <button
            type="button"
            className="crm-btn-ghost !min-h-10 !px-3 text-sm"
            onClick={() => {
              void (async () => {
                const ok = await confirmReauth(
                  'user_pwd_reset',
                  `Wysłanie linku resetu hasła do ${u.email} wymaga potwierdzenia hasłem.`
                );
                if (!ok) return;
                try {
                  const r = await api<{ ok: boolean; message?: string }>('/api/users', {
                    method: 'POST',
                    body: JSON.stringify({ action: 'send_reset', email: u.email }),
                  });
                  onReset(r.message || `Wysłano reset do ${u.email}`);
                } catch (err) {
                  onError(err instanceof Error ? err.message : 'Błąd wysyłki resetu');
                }
              })();
            }}
          >
            Wyślij reset
          </button>
        </div>
      </td>
    </tr>
    </>
  );
}

export function UsersPage() {
  type UserRow = {
    email: string;
    display_name?: string;
    role?: string;
    role_label: string;
    is_active: number;
    env_admin?: boolean;
    www_group?: string | null;
  };
  const [rows, setRows] = useState<UserRow[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  const [q, setQ] = useState('');
  const [roleFilter, setRoleFilter] = useState('');
  const [newRole, setNewRole] = useState('handlowiec');
  type SortKey = 'email' | 'role_label' | 'is_active';
  const [sortKey, setSortKey] = useState<SortKey>('email');
  const [sortAsc, setSortAsc] = useState(true);
  const [hints, setHints] = useState<Record<string, string>>({
    handlowiec: 'Tylko własne leady: lista, karta, komentarze do biura.',
    koordynator: 'Biuro: skrzynka WWW (źródła przypisane w „Kod na strony”), przydział, montaże. Bez użytkowników i backupu.',
    admin: 'Pełny dostęp: konta, backup, RODO, cała baza. Nadawaj oszczędnie.',
  });
  const [adminCount, setAdminCount] = useState(0);

  async function load(nextQ = q, nextRole = roleFilter) {
    const qs = new URLSearchParams();
    if (nextQ) qs.set('q', nextQ);
    if (nextRole) qs.set('role', nextRole);
    const r = await api<{
      ok: boolean;
      users: UserRow[];
      admin_count?: number;
      role_hints?: Record<string, string>;
    }>(`/api/users?${qs.toString()}`);
    setRows(r.users ?? []);
    if (typeof r.admin_count === 'number') setAdminCount(r.admin_count);
    if (r.role_hints) setHints((prev) => ({ ...prev, ...r.role_hints }));
  }
  useEffect(() => {
    void load().catch((e: Error) => setError(e.message));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  return (
    <div className="space-y-5">
      <PageHeading
        eyebrow="Administracja"
        title="Użytkownicy"
        lead={`${rows.length} kont · ${adminCount} aktywnych adminów. Koordynator = biuro. Admin = konta, kopia zapasowa, RODO.`}
        help={{
          why: 'Tu nadajesz kto w ogóle wchodzi do CRM i jaką ma rolę.',
          how: 'Dodaj e-mail, ustaw rolę, ewentualnie zresetuj hasło. Ostatniego administratora system nie pozwoli usunąć.',
          who: 'Tylko administrator.',
        }}
        actions={
          <Link to="/audit" className="crm-btn-ghost !min-h-11 !px-4 text-sm">
            Historia zmian
          </Link>
        }
      />
      {error ? <Alert>{error}</Alert> : null}
      {msg ? <OkMsg>{msg}</OkMsg> : null}

      <form
        className="crm-card flex flex-wrap items-end gap-3 p-4 sm:p-5"
        onSubmit={(e) => {
          e.preventDefault();
          void load(q, roleFilter).catch((err: Error) => setError(err.message));
        }}
      >
        <label className="min-w-[12rem] flex-1">
          <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-400">Szukaj</span>
          <input className="crm-input" value={q} onChange={(e) => setQ(e.target.value)} placeholder="e-mail / nazwa" />
        </label>
        <label>
          <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-400">Rola</span>
          <Select className="crm-input" value={roleFilter} onChange={(e) => setRoleFilter(e.target.value)}>
            <option value="">Wszystkie</option>
            <option value="handlowiec">Handlowiec</option>
            <option value="koordynator">Koordynator (biuro)</option>
            <option value="admin">Administrator</option>
          </Select>
        </label>
        <button type="submit" className="crm-btn-primary !min-h-11">
          Filtruj
        </button>
      </form>

      <form
        className="crm-card space-y-3 p-5"
        onSubmit={(e) => {
          e.preventDefault();
          const form = e.currentTarget;
          const fd = new FormData(form);
          const role = String(fd.get('role') || 'handlowiec');
          if (
            role === 'admin' &&
            !window.confirm('Nadajesz pełny dostęp administratora (konta, backup, RODO). Kontynuować?')
          ) {
            return;
          }
          void api('/api/users', {
            method: 'POST',
            body: JSON.stringify({
              action: 'create',
              email: fd.get('email'),
              display_name: fd.get('display_name'),
              role,
              password: fd.get('password'),
              confirm_admin: role === 'admin' ? 1 : 0,
            }),
          })
            .then(() => {
              setMsg('Utworzono');
              form.reset();
              setNewRole('handlowiec');
              return load();
            })
            .catch((err: Error) => setError(err.message));
        }}
      >
        <h2 className="text-base font-semibold text-hub-ink">Nowe konto</h2>
        <p className="text-sm text-slate-500">{hints[newRole] || hints.handlowiec}</p>
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <input className="crm-input" name="email" type="email" required placeholder="E-mail" />
          <input className="crm-input" name="display_name" placeholder="Nazwa" />
          <Select className="crm-input" name="role" value={newRole} onChange={(e) => setNewRole(e.target.value)}>
            <option value="handlowiec">Handlowiec</option>
            <option value="koordynator">Koordynator (biuro)</option>
            <option value="admin">Administrator</option>
          </Select>
          <input className="crm-input" name="password" type="password" required placeholder="Hasło" />
        </div>
        <button className="crm-btn-primary" type="submit">
          Utwórz
        </button>
      </form>

      <div className="crm-card overflow-hidden p-0">
        <div className="table-scroll-container">
          <table className="w-full min-w-[48rem] text-left text-sm">
            <thead className="border-b border-slate-100 bg-slate-50/80 text-xs uppercase tracking-wide text-slate-400">
              <tr>
                {(['email', 'role_label', 'is_active'] as SortKey[]).map((key) => (
                  <th
                    key={key}
                    className="cursor-pointer select-none px-4 py-3 hover:text-slate-700"
                    onClick={() => { if (sortKey === key) setSortAsc((v) => !v); else { setSortKey(key); setSortAsc(true); } }}
                    aria-sort={sortKey === key ? (sortAsc ? 'ascending' : 'descending') : 'none'}
                  >
                    {key === 'email' ? 'Użytkownik' : key === 'role_label' ? 'Rola' : 'Status'}
                    {sortKey === key ? (sortAsc ? ' ↑' : ' ↓') : ''}
                  </th>
                ))}
                <th className="px-4 py-3">Hasło</th>
                <th className="px-4 py-3">Akcja</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-50">
              {[...rows].sort((a, b) => {
                const av = String(a[sortKey] ?? '');
                const bv = String(b[sortKey] ?? '');
                return sortAsc ? av.localeCompare(bv) : bv.localeCompare(av);
              }).map((u) => (
                <UserRow
                  key={u.email}
                  user={u}
                  onSaved={(msg) => { setMsg(msg); void load().catch((err: Error) => setError(err.message)); }}
                  onError={setError}
                  onReset={(msg) => setMsg(msg)}
                />
              ))}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  );
}

export function AuditPage() {
  type AuditActionOpt = { value: string; label: string };
  type AuditEv = {
    id?: number;
    created_at?: string;
    user_email?: string;
    deal_id?: number | null;
    deal_title?: string | null;
    pipeline?: string | null;
    action?: string;
    display?: { summary?: string; actionLabel?: string };
  };
  const confirmReauth = useReauthConfirm();
  const [events, setEvents] = useState<AuditEv[]>([]);
  const [actions, setActions] = useState<AuditActionOpt[]>([]);
  const [total, setTotal] = useState(0);
  const [page, setPage] = useState(1);
  const [totalPages, setTotalPages] = useState(1);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [filters, setFilters] = useState({ user: '', action: '', q: '', date: '' });
  const [draft, setDraft] = useState(filters);

  function formatWhen(iso?: string | null): string {
    if (!iso) return '—';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return iso;
    return d.toLocaleString('pl-PL');
  }

  async function load(nextPage = page, nextFilters = filters) {
    setLoading(true);
    setError(null);
    const qs = new URLSearchParams();
    qs.set('page', String(nextPage));
    if (nextFilters.user) qs.set('user', nextFilters.user);
    if (nextFilters.action) qs.set('action', nextFilters.action);
    if (nextFilters.q) qs.set('q', nextFilters.q);
    if (nextFilters.date) qs.set('date', nextFilters.date);
    try {
      const r = await api<{
        ok: boolean;
        events: AuditEv[];
        total: number;
        page: number;
        totalPages: number;
        actions: Array<string | AuditActionOpt>;
      }>(`/api/audit/events?${qs.toString()}`);
      setEvents(r.events ?? []);
      setTotal(r.total ?? 0);
      setPage(r.page ?? 1);
      setTotalPages(r.totalPages ?? 1);
      setActions(
        (r.actions ?? []).map((a) =>
          typeof a === 'string' ? { value: a, label: a } : { value: a.value, label: a.label || a.value },
        ),
      );
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Błąd audytu');
    } finally {
      setLoading(false);
    }
  }

  useEffect(() => {
    void load(1, filters);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  function applyFilters(e: FormEvent) {
    e.preventDefault();
    setFilters(draft);
    void load(1, draft);
  }

  function clearFilters() {
    const empty = { user: '', action: '', q: '', date: '' };
    setDraft(empty);
    setFilters(empty);
    void load(1, empty);
  }

  function dealHref(ev: AuditEv): string {
    const id = Number(ev.deal_id || 0);
    if (!id) return '#';
    const slug = ev.pipeline || 'czyste-powietrze';
    return `/deals/${slug}?deal=${id}`;
  }


  return (
    <div className="space-y-5">
      <PageHeading
        eyebrow="Administracja"
        title="Historia zmian"
        lead={`Kto zmienił etap, partnera, komentarz. ${
          total > 0 ? `${total} ${total === 1 ? 'wpis' : total < 5 ? 'wpisy' : 'wpisów'}.` : 'Filtruj po osobie i dacie.'
        }`}
        help={{
          why: 'Gdy lead „zniknął” albo ktoś zmienił etap — tu widać historię, nie zgadywanie.',
          how: 'Filtruj po e-mailu, akcji i dacie. Klik w lead otwiera kartę. Eksport do Excela przy sporze.',
          who: 'Tylko administrator (RODO).',
        }}
        actions={
          <button
            type="button"
            className="crm-btn-ghost text-sm"
            onClick={() => {
                void (async () => {
                  const ok = await confirmReauth('export_audit', 'Eksport logu audytowego zawiera dane osobowe. Potwierdź tożsamość.');
                  if (!ok) return;
                  try {
                    await secureDownload('/api/export/audit');
                  } catch (e) {
                    if (!isReauthRequired(e)) setError(e instanceof Error ? e.message : 'Błąd eksportu');
                  }
                })();
              }}
          >
            Eksport do Excela
          </button>
        }
      />

      <form onSubmit={applyFilters} className="crm-card grid gap-3 p-4 sm:grid-cols-2 sm:p-5 lg:grid-cols-5">
        <label className="block space-y-1">
          <span className="text-xs font-semibold uppercase tracking-wide text-slate-400">Użytkownik</span>
          <input
            type="email"
            className="crm-input w-full"
            placeholder="e-mail…"
            value={draft.user}
            onChange={(e) => setDraft((f) => ({ ...f, user: e.target.value }))}
          />
        </label>
        <label className="block space-y-1">
          <span className="text-xs font-semibold uppercase tracking-wide text-slate-400">Akcja</span>
          <Select
            className="crm-input w-full"
            value={draft.action}
            onChange={(e) => setDraft((f) => ({ ...f, action: e.target.value }))}
          >
            <option value="">Wszystkie</option>
            {actions.map((a) => (
              <option key={a.value} value={a.value}>
                {a.label}
              </option>
            ))}
          </Select>
        </label>
        <label className="block space-y-1">
          <span className="text-xs font-semibold uppercase tracking-wide text-slate-400">Szukaj</span>
          <input
            type="search"
            className="crm-input w-full"
            placeholder="pole, wartość, ID…"
            value={draft.q}
            onChange={(e) => setDraft((f) => ({ ...f, q: e.target.value }))}
          />
        </label>
        <label className="block space-y-1">
          <span className="text-xs font-semibold uppercase tracking-wide text-slate-400">Data</span>
          <input
            type="date"
            className="crm-input w-full"
            value={draft.date}
            onChange={(e) => setDraft((f) => ({ ...f, date: e.target.value }))}
          />
        </label>
        <div className="flex items-end gap-2">
          <button type="submit" className="crm-btn-primary !min-h-11 flex-1">
            Filtruj
          </button>
          <button type="button" className="crm-btn-ghost !min-h-11 !px-3" onClick={clearFilters}>
            Wyczyść
          </button>
        </div>
      </form>

      {error ? <Alert>{error}</Alert> : null}

      <div className="crm-card overflow-hidden p-0">
        <div className="overflow-x-auto">
          <table className="w-full min-w-[40rem] text-left text-sm">
            <thead className="border-b border-slate-100 bg-slate-50/80 text-xs uppercase tracking-wide text-slate-400">
              <tr>
                <th className="px-4 py-3 font-semibold">Czas</th>
                <th className="px-4 py-3 font-semibold">Użytkownik</th>
                <th className="px-4 py-3 font-semibold">Akcja</th>
                <th className="px-4 py-3 font-semibold">Lead</th>
                <th className="px-4 py-3 font-semibold">Szczegóły</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-50">
              {loading ? (
                <tr>
                  <td colSpan={5} className="px-4 py-8 text-center text-slate-500">
                    Ładowanie…
                  </td>
                </tr>
              ) : null}
              {!loading && events.length === 0 ? (
                <tr>
                  <td colSpan={5} className="px-4 py-8 text-center text-slate-500">
                    Brak zdarzeń dla tych filtrów.
                  </td>
                </tr>
              ) : null}
              {!loading
                ? events.map((ev) => {
                    const dealId = Number(ev.deal_id || 0);
                    return (
                      <tr key={ev.id ?? `${ev.created_at}-${ev.user_email}-${ev.action}`} className="hover:bg-slate-50/60">
                        <td className="whitespace-nowrap px-4 py-2.5 text-xs text-slate-500">{formatWhen(ev.created_at)}</td>
                        <td className="px-4 py-2.5 text-xs">
                          {ev.user_email ? (
                            <button
                              type="button"
                              className="font-medium text-hub hover:underline"
                              onClick={() => {
                                const next = { ...filters, user: ev.user_email || '' };
                                setDraft(next);
                                setFilters(next);
                                void load(1, next);
                              }}
                            >
                              {ev.user_email}
                            </button>
                          ) : (
                            '-'
                          )}
                        </td>
                        <td className="px-4 py-2.5 text-xs font-medium text-slate-800">
                          {ev.display?.actionLabel || ev.action || '—'}
                        </td>
                        <td className="px-4 py-2.5 text-xs">
                          {dealId > 0 ? (
                            <Link className="font-semibold text-hub" to={dealHref(ev)}>
                              #{dealId}
                            </Link>
                          ) : (
                            '-'
                          )}
                        </td>
                        <td
                          className="max-w-xs truncate px-4 py-2.5 text-xs text-slate-600"
                          title={ev.display?.summary || ''}
                        >
                          {ev.display?.summary || '—'}
                        </td>
                      </tr>
                    );
                  })
                : null}
            </tbody>
          </table>
        </div>
      </div>

      {totalPages > 1 ? (
        <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
          <p className="text-slate-500">
            Strona {page} / {totalPages}
          </p>
          <div className="flex gap-2">
            {page > 1 ? (
              <button type="button" className="crm-btn-ghost !min-h-10 !px-3" onClick={() => void load(page - 1)}>
                ← Poprzednia
              </button>
            ) : null}
            {page < totalPages ? (
              <button type="button" className="crm-btn-ghost !min-h-10 !px-3" onClick={() => void load(page + 1)}>
                Następna →
              </button>
            ) : null}
          </div>
        </div>
      ) : null}
    </div>
  );
}

export function LogsPage() {
  type LogEv = { id?: number; created_at?: string; level?: string; category?: string; message?: string; context?: string };
  const [events, setEvents] = useState<LogEv[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [total, setTotal] = useState(0);
  const [page, setPage] = useState(1);
  const [totalPages, setTotalPages] = useState(1);
  const [filters, setFilters] = useState({ level: '', category: '', q: '', date: '' });
  const [draft, setDraft] = useState(filters);

  const levelLabels: Record<string, string> = { info: 'Info', warn: 'Ostrzeżenie', error: 'Błąd' };
  const categoryLabels: Record<string, string> = {
    auth: 'Auth',
    sync: 'Sync',
    api: 'API',
    bitrix: 'Sync',
    security: 'Security',
    system: 'System',
  };
  const levelPills: Record<string, string> = {
    info: 'bg-sky-100 text-sky-800',
    warn: 'bg-amber-100 text-amber-800',
    error: 'bg-red-100 text-red-800',
  };

  function formatWhen(iso?: string | null): string {
    if (!iso) return '—';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return iso;
    return d.toLocaleString('pl-PL');
  }

  async function load(nextPage = page, nextFilters = filters) {
    setLoading(true);
    setError(null);
    const qs = new URLSearchParams();
    qs.set('page', String(nextPage));
    if (nextFilters.level) qs.set('level', nextFilters.level);
    if (nextFilters.category) qs.set('category', nextFilters.category);
    if (nextFilters.q) qs.set('q', nextFilters.q);
    if (nextFilters.date) qs.set('date', nextFilters.date);
    try {
      const r = await api<{
        ok: boolean;
        events: LogEv[];
        total: number;
        page: number;
        totalPages: number;
      }>(`/api/logs?${qs.toString()}`);
      setEvents(r.events ?? []);
      setTotal(r.total ?? 0);
      setPage(r.page ?? 1);
      setTotalPages(r.totalPages ?? 1);
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Błąd logów');
    } finally {
      setLoading(false);
    }
  }

  useEffect(() => {
    void load(1, filters);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  return (
    <div className="space-y-5">
      <PageHeading
        eyebrow="Administracja"
        title="Dziennik systemu"
        lead={
          <>
            Logowanie, błędy, bezpieczeństwo — nie aktywność handlowca (to jest Historia zmian).
            {total > 0 ? <span> · {total} wpisów w filtrze</span> : null}
          </>
        }
        help={{
          why: 'Gdy ktoś nie może się zalogować albo automat milczy — tu widać błąd serwera, nie kartę leada.',
          how: 'Filtr poziomu i kategorii. To nie jest lista telefonów handlowców.',
          who: 'Tylko administrator.',
        }}
      />

      <form
        className="crm-card grid gap-3 p-4 sm:grid-cols-2 sm:p-5 lg:grid-cols-5"
        onSubmit={(e) => {
          e.preventDefault();
          setFilters(draft);
          void load(1, draft);
        }}
      >
        <label className="block space-y-1">
          <span className="text-xs font-semibold uppercase tracking-wide text-slate-400">Poziom</span>
          <Select className="crm-input w-full" value={draft.level} onChange={(e) => setDraft((f) => ({ ...f, level: e.target.value }))}>
            <option value="">Wszystkie</option>
            {Object.entries(levelLabels).map(([val, label]) => (
              <option key={val} value={val}>
                {label}
              </option>
            ))}
          </Select>
        </label>
        <label className="block space-y-1">
          <span className="text-xs font-semibold uppercase tracking-wide text-slate-400">Kategoria</span>
          <Select
            className="crm-input w-full"
            value={draft.category}
            onChange={(e) => setDraft((f) => ({ ...f, category: e.target.value }))}
          >
            <option value="">Wszystkie</option>
            {Object.entries(categoryLabels).map(([val, label]) => (
              <option key={val} value={val}>
                {label}
              </option>
            ))}
          </Select>
        </label>
        <label className="block space-y-1 sm:col-span-2 lg:col-span-1">
          <span className="text-xs font-semibold uppercase tracking-wide text-slate-400">Szukaj</span>
          <input
            type="search"
            className="crm-input w-full"
            placeholder="Wiadomość, e-mail, IP…"
            value={draft.q}
            onChange={(e) => setDraft((f) => ({ ...f, q: e.target.value }))}
          />
        </label>
        <label className="block space-y-1">
          <span className="text-xs font-semibold uppercase tracking-wide text-slate-400">Data</span>
          <input
            type="date"
            className="crm-input w-full"
            value={draft.date}
            onChange={(e) => setDraft((f) => ({ ...f, date: e.target.value }))}
          />
        </label>
        <div className="flex items-end gap-2">
          <button type="submit" className="crm-btn-primary !min-h-11 flex-1">
            Filtruj
          </button>
          <button
            type="button"
            className="crm-btn-ghost !min-h-11 !px-3"
            onClick={() => {
              const empty = { level: '', category: '', q: '', date: '' };
              setDraft(empty);
              setFilters(empty);
              void load(1, empty);
            }}
          >
            Wyczyść
          </button>
        </div>
      </form>

      {error ? <Alert>{error}</Alert> : null}

      <div className="crm-card overflow-hidden p-0">
        <div className="overflow-x-auto">
          <table className="w-full min-w-[40rem] text-left text-sm">
            <thead className="border-b border-slate-100 bg-slate-50/80 text-xs uppercase tracking-wide text-slate-400">
              <tr>
                <th className="px-4 py-3 font-semibold">Czas</th>
                <th className="px-4 py-3 font-semibold">Poziom</th>
                <th className="px-4 py-3 font-semibold">Kategoria</th>
                <th className="px-4 py-3 font-semibold">Wiadomość</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-50">
              {loading ? (
                <tr>
                  <td colSpan={4} className="px-4 py-8 text-center text-slate-500">
                    Ładowanie…
                  </td>
                </tr>
              ) : null}
              {!loading && events.length === 0 ? (
                <tr>
                  <td colSpan={4} className="px-4 py-8 text-center text-slate-500">
                    Brak logów dla tych filtrów.
                  </td>
                </tr>
              ) : null}
              {!loading
                ? events.map((ev, i) => (
                    <tr key={ev.id ?? i} className="hover:bg-slate-50/60">
                      <td className="whitespace-nowrap px-4 py-2.5 text-xs text-slate-500">{formatWhen(ev.created_at)}</td>
                      <td className="px-4 py-2.5 text-xs">
                        <span className={`inline-flex rounded-md px-1.5 py-0.5 text-[11px] font-semibold ${levelPills[ev.level || ''] || 'bg-slate-100 text-slate-700'}`}>
                          {levelLabels[ev.level || ''] || ev.level || '—'}
                        </span>
                      </td>
                      <td className="px-4 py-2.5 text-xs text-slate-700">
                        {categoryLabels[ev.category || ''] || ev.category || '—'}
                      </td>
                      <td className="max-w-lg px-4 py-2.5 text-xs text-slate-700">{ev.message || '—'}</td>
                    </tr>
                  ))
                : null}
            </tbody>
          </table>
        </div>
      </div>

      {totalPages > 1 ? (
        <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
          <p className="text-slate-500">
            Strona {page} / {totalPages}
          </p>
          <div className="flex gap-2">
            {page > 1 ? (
              <button type="button" className="crm-btn-ghost !min-h-10 !px-3" onClick={() => void load(page - 1)}>
                ← Poprzednia
              </button>
            ) : null}
            {page < totalPages ? (
              <button type="button" className="crm-btn-ghost !min-h-10 !px-3" onClick={() => void load(page + 1)}>
                Następna →
              </button>
            ) : null}
          </div>
        </div>
      ) : null}
    </div>
  );
}

export function BackupPage() {
  type BackupFile = { name?: string; file?: string; bytes?: number; mtime?: number; encrypted?: boolean; checksum_ok?: boolean | null };
  const [files, setFiles] = useState<BackupFile[]>([]);
  const [encEnabled, setEncEnabled] = useState<boolean | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  const [backupBusy, setBackupBusy] = useState(false);
  const confirmReauth = useReauthConfirm();
  async function load() {
    const r = await api<{ ok: boolean; files: BackupFile[]; encrypted_enabled?: boolean }>('/api/backup');
    setFiles(r.files ?? []);
    if (r.encrypted_enabled !== undefined) setEncEnabled(r.encrypted_enabled);
  }
  useEffect(() => {
    void load().catch((e: Error) => setError(e.message));
  }, []);
  function fileName(f: BackupFile) {
    return String(f.name || f.file || '');
  }
  function fmtBytes(n?: number) {
    if (!n) return '';
    if (n < 1024) return `${n} B`;
    if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
    return `${(n / 1024 / 1024).toFixed(1)} MB`;
  }
  return (
    <section className="space-y-5">
      <PageHeading
        eyebrow="Administracja"
        title="Kopia zapasowa"
        lead="Kopia bazy CRM. Przywrócenie nadpisuje bieżące dane — najpierw zrób świeżą kopię."
        help={{
          why: 'Cała baza to jeden plik. Bez kopii awaria dysku = utrata leadów.',
          how: 'Utwórz albo pobierz plik. Przywracaj tylko gdy wiesz, którą datę chcesz. System i tak robi dzienną kopię przy logowaniu.',
          who: 'Tylko administrator.',
        }}
      />
      {/* A03: baner szyfrowania aktywne/nieaktywne */}
      {encEnabled === false && (
        <div className="flex items-center gap-2 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm font-medium text-amber-800" role="alert">
          <span aria-hidden="true">⚠️</span>
          <span>Szyfrowanie kopii jest <strong>wyłączone</strong> — poproś admina serwera o włączenie w konfiguracji.</span>
        </div>
      )}
      {encEnabled === true && (
        <div className="flex items-center gap-2 rounded-xl border border-emerald-300 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-800">
          <span aria-hidden="true">🔒</span>
          <span>Szyfrowanie kopii <strong>włączone</strong>.</span>
        </div>
      )}
      {error ? <Alert>{error}</Alert> : null}
      {msg ? <OkMsg>{msg}</OkMsg> : null}
      <div className="crm-card space-y-4 p-5">
        <button
          type="button"
          className="crm-btn-primary inline-flex items-center gap-2"
          disabled={backupBusy}
          onClick={() => {
            setBackupBusy(true);
            setError(null);
            void api<{ ok: boolean; message?: string; files?: BackupFile[] }>('/api/backup', {
              method: 'POST',
              body: JSON.stringify({ action: 'run' }),
            })
              .then((r) => {
                setMsg(r.message || 'Utworzono kopię.');
                if (r.files) setFiles(r.files);
                else void load();
              })
              .catch((e: Error) => setError(e.message))
              .finally(() => setBackupBusy(false));
          }}
        >
          {backupBusy ? (
            <svg className="animate-spin" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" aria-hidden="true">
              <path strokeLinecap="round" d="M12 3a9 9 0 0 1 9 9" />
            </svg>
          ) : null}
          {backupBusy ? 'Tworzenie kopii…' : 'Utwórz kopię'}
        </button>
        {files.length === 0 ? <p className="text-sm text-slate-500">Brak kopii.</p> : null}
        <ul className="divide-y divide-slate-100">
          {files.map((f) => (
            <li key={fileName(f)} className="flex flex-wrap items-center justify-between gap-2 py-3 text-sm">
              <span className="font-medium text-hub-ink">
                {fileName(f)}
                <span className="ml-2 text-xs font-normal text-slate-400">{fmtBytes(f.bytes)}</span>
              </span>
              <span className="flex flex-wrap gap-2 items-center">
                {f.encrypted && (
                  <span
                    title={
                      f.checksum_ok === true
                        ? 'Podpis OK'
                        : f.checksum_ok === false
                          ? 'Podpis uszkodzony!'
                          : 'Zaszyfrowany'
                    }
                    className={`text-xs px-1.5 py-0.5 rounded font-mono ${
                      f.checksum_ok === false
                        ? 'bg-red-100 text-red-700'
                        : 'bg-emerald-100 text-emerald-700'
                    }`}
                  >
                    🔒 {f.checksum_ok === false ? 'Błąd podpisu' : 'Szyfrowane'}
                  </span>
                )}
                <button
                  type="button"
                  className="crm-btn-ghost !min-h-9 !px-3 text-sm"
                  onClick={() => {
                    void (async () => {
                      const ok = await confirmReauth('backup_download', 'Podaj hasło, aby pobrać kopię zapasową.');
                      if (!ok) return;
                      window.location.assign(`/backup/download?file=${encodeURIComponent(fileName(f))}`);
                    })();
                  }}
                >
                  Pobierz
                </button>
                <button
                  type="button"
                  className="crm-btn-ghost !min-h-9 !px-3 text-sm"
                  onClick={() => {
                    void api<{ ok: boolean; message?: string; bytes_plain?: number }>('/api/backup', {
                      method: 'POST',
                      body: JSON.stringify({ action: 'test_restore', file: fileName(f) }),
                    })
                      .then((r) => setMsg(r.message ?? (r.bytes_plain ? `Test OK — ${(r.bytes_plain / 1024).toFixed(1)} KB` : 'Test OK')))
                      .catch((e: Error) => setError(e.message));
                  }}
                >
                  Test
                </button>
                <button
                  type="button"
                  className="crm-btn-ghost !min-h-9 !px-3 text-sm text-red-700"
                  onClick={() => {
                    void (async () => {
                      const ok = await confirmReauth(
                        'backup_download',
                        `Przywrócić ${fileName(f)}? Bieżąca baza zostanie ZASTĄPIONA. Operacja nieodwracalna.`
                      );
                      if (!ok) return;
                      try {
                        const r = await api<{ ok: boolean; message?: string; files?: BackupFile[] }>('/api/backup', {
                          method: 'POST',
                          body: JSON.stringify({ action: 'restore', file: fileName(f) }),
                        });
                        setMsg(r.message || 'Przywrócono.');
                        if (r.files) setFiles(r.files);
                      } catch (e: unknown) {
                        setError(e instanceof Error ? e.message : 'Błąd przywracania');
                      }
                    })();
                  }}
                >
                  Przywróć
                </button>
              </span>
            </li>
          ))}
        </ul>
      </div>
    </section>
  );
}

export function RaportPage() {
  type Act = {
    id: number;
    client_name: string;
    city?: string;
    nip?: string;
    phone?: string;
    email?: string;
    start_date?: string | null;
    first_contact_flag?: number;
    meeting_flag?: number;
    offer_flag?: number;
  };
  const [rows, setRows] = useState<Act[]>([]);
  const [error, setError] = useState<string | null>(null);
  async function load() {
    const r = await api<{ ok: boolean; rows: Act[] }>('/api/activities');
    setRows(r.rows ?? []);
  }
  useEffect(() => {
    void load().catch((e: Error) => setError(e.message));
  }, []);
  return (
    <section className="space-y-5">
      <PageHeading
        eyebrow="Teren"
        title="Notatki terenowe"
        lead="To nie jest historia leada. Wpisujesz spotkanie / ofertę, gdy jeszcze nie ma karty w CRM (albo nie chcesz jej otwierać w polu)."
        help={{
          why: 'Szybki dziennik z terenu: klient, miasto, czy był telefon / spotkanie / oferta — niezależnie od pipeline.',
          how: 'Wypełnij formularz i Dodaj. Telefon przy leadzie zapisuj na karcie (Aktywności / skrzynka WWW), nie tutaj.',
          who: 'Każdy handlowiec widzi swoje wpisy; biuro — wszystkie.',
        }}
      />
      {error ? <Alert>{error}</Alert> : null}
      <form
        className="crm-card grid gap-3 p-5 sm:grid-cols-2"
        onSubmit={(e: FormEvent<HTMLFormElement>) => {
          e.preventDefault();
          const form = e.currentTarget;
          const fd = new FormData(form);
          void api<{ ok: boolean; rows?: Act[] }>('/api/activities', {
            method: 'POST',
            body: JSON.stringify({
              action: 'add',
              client_name: fd.get('client_name'),
              city: fd.get('city'),
              nip: fd.get('nip'),
              phone: fd.get('phone'),
              email: fd.get('email'),
              start_date: fd.get('start_date'),
              first_contact_flag: fd.get('first_contact_flag') === '1',
              meeting_flag: fd.get('meeting_flag') === '1',
              offer_flag: fd.get('offer_flag') === '1',
            }),
          })
            .then((r) => {
              form.reset();
              if (r.rows) setRows(r.rows);
              else return load();
            })
            .catch((err: Error) => setError(err.message));
        }}
      >
        <input className="crm-input" name="client_name" required placeholder="Klient *" />
        <input className="crm-input" name="city" placeholder="Miasto" />
        <input className="crm-input" name="nip" placeholder="NIP" />
        <input className="crm-input" name="phone" placeholder="Telefon" />
        <input className="crm-input" name="email" type="email" placeholder="E-mail" />
        <input className="crm-input" name="start_date" type="date" />
        <label className="flex items-center gap-2 text-sm text-slate-700">
          <input type="checkbox" name="first_contact_flag" value="1" /> Pierwszy kontakt
        </label>
        <label className="flex items-center gap-2 text-sm text-slate-700">
          <input type="checkbox" name="meeting_flag" value="1" /> Spotkanie
        </label>
        <label className="flex items-center gap-2 text-sm text-slate-700">
          <input type="checkbox" name="offer_flag" value="1" /> Oferta
        </label>
        <button className="crm-btn-primary sm:col-span-2" type="submit">
          Dodaj
        </button>
      </form>
      <ul className="crm-card divide-y divide-slate-100 overflow-hidden">
        {rows.map((r) => (
          <li key={r.id} className="flex flex-wrap items-start justify-between gap-2 px-4 py-3 text-sm text-hub-ink">
            <div>
              <p className="font-semibold">
                {r.client_name} {r.city ? <span className="font-normal text-slate-500">· {r.city}</span> : null}
              </p>
              <p className="mt-0.5 text-xs text-slate-500">
                {[r.phone, r.email, r.nip, r.start_date].filter(Boolean).join(' · ') || 'Bez kontaktu'}
                {r.first_contact_flag ? ' · 1. kontakt' : ''}
                {r.meeting_flag ? ' · spotkanie' : ''}
                {r.offer_flag ? ' · oferta' : ''}
              </p>
            </div>
            <button
              type="button"
              className="crm-btn-ghost !min-h-9 !px-3 text-sm"
              onClick={() =>
                void api<{ ok: boolean; rows?: Act[] }>('/api/activities', {
                  method: 'POST',
                  body: JSON.stringify({ action: 'delete', id: r.id }),
                })
                  .then((res) => (res.rows ? setRows(res.rows) : load()))
                  .catch((err: Error) => setError(err.message))
              }
            >
              Usuń
            </button>
          </li>
        ))}
        {rows.length === 0 ? <li className="px-4 py-6 text-center text-sm text-slate-500">Brak wpisów.</li> : null}
      </ul>
    </section>
  );
}

export function MapaPage() {
  type Point = {
    id: string;
    kind: string;
    install_id?: number;
    deal_id?: number | null;
    label: string;
    address: string;
    when?: string;
    status?: string;
    pipeline?: string | null;
    osm?: string;
  };
  const [points, setPoints] = useState<Point[]>([]);
  const [missing, setMissing] = useState<Point[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [active, setActive] = useState<string | null>(null);
  const [q, setQ] = useState('');
  const [coords, setCoords] = useState<{ lat: number; lon: number } | null>(null);
  const [geoMsg, setGeoMsg] = useState<string | null>(null);

  useEffect(() => {
    void api<{ ok: boolean; points: Point[]; missing?: Point[] }>('/api/mapa')
      .then((r) => {
        const list = r.points ?? [];
        setPoints(list);
        setMissing(r.missing ?? []);
        setActive(list[0]?.id ?? null);
      })
      .catch((e: Error) => setError(e.message));
  }, []);

  const filtered = q.trim()
    ? points.filter((p) => `${p.label} ${p.address}`.toLowerCase().includes(q.trim().toLowerCase()))
    : points;
  const current = filtered.find((p) => p.id === active) || filtered[0];

  useEffect(() => {
    if (!current?.address) {
      setCoords(null);
      return;
    }
    let cancelled = false;
    setGeoMsg(null);
    setCoords(null);
    void api<{ ok: boolean; lat: number; lon: number }>(`/api/mapa/geocode?q=${encodeURIComponent(current.address)}`)
      .then((r) => {
        if (cancelled) return;
        setCoords({ lat: r.lat, lon: r.lon });
      })
      .catch((e: Error) => {
        if (!cancelled) setGeoMsg(e.message || 'Brak pinu — otwórz OSM w nowej karcie.');
      });
    return () => {
      cancelled = true;
    };
  }, [current?.id, current?.address]);

  const dealHref = (p: Point) =>
    p.deal_id ? `/deals/${p.pipeline || 'czyste-powietrze'}?deal=${p.deal_id}` : '';

  return (
    <section className="space-y-5">
      <PageHeading
        eyebrow="Montaże"
        title="Mapa montaży"
        lead={`${points.length} z adresem · ${missing.length} bez adresu. To nie jest mapa wszystkich leadów — pin jest tam, gdzie ekipa jedzie.`}
        help={{
          why: 'Żeby biuro i ekipa widziały, gdzie jest zaplanowany montaż — nie po imieniu klienta, tylko po adresie ze zlecenia.',
          how: 'Uzupełnij adres w Biuro → Montaże. Tu klikasz punkt: mapa OSM + link do leada. Montaż bez adresu ląduje na liście na dole.',
          who: 'Wszyscy widzą swoje zlecenia; biuro — wszystkie.',
        }}
        actions={
          <Link className="crm-btn-ghost !min-h-10 text-sm" to="/montaze">
            Harmonogram montaży
          </Link>
        }
      />
      {error ? <Alert>{error}</Alert> : null}
      <input className="crm-input max-w-sm" value={q} onChange={(e) => setQ(e.target.value)} placeholder="Szukaj adresu albo nazwy…" />
      <div className="grid gap-4 lg:grid-cols-[minmax(0,18rem)_1fr]">
        <ul className="crm-card max-h-[70vh] divide-y divide-slate-100 overflow-auto p-0">
          {filtered.map((p) => (
            <li key={p.id}>
              <button
                type="button"
                className={`block w-full px-4 py-3 text-left text-sm ${p.id === current?.id ? 'bg-hub-soft font-semibold text-hub-dark' : 'text-hub-ink hover:bg-slate-50'}`}
                onClick={() => setActive(p.id)}
              >
                {p.label}
                <span className="mt-0.5 block text-xs font-normal text-slate-500">{p.address}</span>
              </button>
            </li>
          ))}
          {filtered.length === 0 ? (
            <li className="px-4 py-8 text-center text-sm text-slate-500">
              {points.length === 0
                ? 'Brak montaży z adresem. Dodaj zlecenie z ulicą w Harmonogramie montaży.'
                : 'Brak punktów dla tego wyszukiwania.'}
            </li>
          ) : null}
        </ul>
        {current ? (
          <div className="crm-card overflow-hidden p-0">
            {coords ? (
              <OsmMap
                lat={coords.lat}
                lon={coords.lon}
                label={`${current.label} — ${current.address}`}
                className="h-[28rem] w-full lg:h-[70vh]"
              />
            ) : (
              <div className="grid h-[12rem] place-items-center px-4 text-center text-sm text-slate-500 lg:h-[20rem]">
                {geoMsg || 'Szukam adresu na OpenStreetMap…'}
              </div>
            )}
            <div className="flex flex-wrap gap-3 px-4 py-3 text-sm">
              {current.osm || coords ? (
                <a
                  className="font-semibold text-hub underline"
                  href={
                    current.osm ||
                    `https://www.openstreetmap.org/?mlat=${coords!.lat}&mlon=${coords!.lon}#map=16/${coords!.lat}/${coords!.lon}`
                  }
                  target="_blank"
                  rel="noreferrer"
                >
                  Otwórz OSM
                </a>
              ) : null}
              {coords ? (
                <a
                  className="font-semibold text-hub underline"
                  href={`https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(`${coords.lat},${coords.lon}`)}`}
                  target="_blank"
                  rel="noreferrer"
                >
                  Google Maps
                </a>
              ) : null}
              {current.deal_id ? (
                <Link className="font-semibold text-hub underline" to={dealHref(current)}>
                  Lead #{current.deal_id}
                </Link>
              ) : null}
              <Link className="font-semibold text-hub underline" to="/montaze">
                Edytuj montaż
              </Link>
            </div>
          </div>
        ) : null}
      </div>
      {missing.length > 0 ? (
        <div className="crm-card overflow-hidden p-0">
          <div className="border-b border-slate-100 px-4 py-3 text-sm font-semibold text-hub-ink">
            Bez adresu — uzupełnij w Montażach
          </div>
          <ul className="divide-y divide-slate-50">
            {missing.slice(0, 40).map((j) => (
              <li key={j.id} className="flex flex-wrap justify-between gap-2 px-4 py-3 text-sm">
                <span className="font-medium text-hub-ink">{j.label}</span>
                <span className="text-slate-500">
                  {j.when || '—'}
                  {j.deal_id ? (
                    <>
                      {' · '}
                      <Link className="text-hub underline" to={dealHref(j)}>
                        #{j.deal_id}
                      </Link>
                    </>
                  ) : null}
                </span>
              </li>
            ))}
          </ul>
        </div>
      ) : null}
    </section>
  );
}

export function MontazePage() {
  type Job = {
    id: number;
    deal_id?: number | null;
    title?: string;
    scheduled_at?: string;
    status?: string;
    crew?: string;
    address?: string;
    notes?: string;
  };
  const defaultFrom = () => new Date().toISOString().slice(0, 10);
  const defaultTo = () => {
    const d = new Date();
    d.setDate(d.getDate() + 21);
    return d.toISOString().slice(0, 10);
  };
  const [jobs, setJobs] = useState<Job[]>([]);
  const [statuses, setStatuses] = useState<Record<string, string>>({
    planned: 'Zaplanowany',
    confirmed: 'Potwierdzony',
    in_progress: 'W trakcie',
    done: 'Wykonany',
    cancelled: 'Anulowany',
  });
  const [from, setFrom] = useState(defaultFrom);
  const [to, setTo] = useState(defaultTo);
  const [status, setStatus] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);

  async function load(nextFrom = from, nextTo = to, nextStatus = status) {
    const qs = new URLSearchParams({ from: nextFrom, to: nextTo });
    if (nextStatus) qs.set('status', nextStatus);
    const r = await api<{ ok: boolean; jobs: Job[]; statuses?: Record<string, string> }>(`/api/installs?${qs}`);
    setJobs(r.jobs ?? []);
    if (r.statuses) setStatuses(r.statuses);
  }
  useEffect(() => {
    void load().catch((e: Error) => setError(e.message));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  function jobPayload(fd: FormData, extra: Record<string, unknown> = {}) {
    return {
      title: fd.get('title'),
      scheduled_at: fd.get('scheduled_at'),
      status: fd.get('status') || 'planned',
      crew: fd.get('crew'),
      address: fd.get('address'),
      notes: fd.get('notes'),
      deal_id: Number(fd.get('deal_id') || 0),
      ...extra,
    };
  }

  return (
    <section className="space-y-5">
      <PageHeading
        eyebrow="Biuro"
        title="Montaże"
        lead="Harmonogram ekipy: data, adres, status, powiązany lead. Adres z tej listy idzie na Mapę montaży."
        help={{
          why: 'Żeby ekipa i biuro wiedziały, kiedy i gdzie jechać — osobno od etapu sprzedaży.',
          how: 'Dodaj zlecenie (tytuł, data, adres, opcjonalnie ID leada). Filtr dat na górze. Bez adresu nie pojawi się na mapie.',
          who: 'Koordynator i admin.',
        }}
      />
      {error ? <Alert>{error}</Alert> : null}
      {msg ? <OkMsg>{msg}</OkMsg> : null}
      <form
        className="crm-card flex flex-wrap items-end gap-3 p-4"
        onSubmit={(e) => {
          e.preventDefault();
          void load().catch((err: Error) => setError(err.message));
        }}
      >
        <label>
          <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-400">Od</span>
          <input className="crm-input" type="date" value={from} onChange={(e) => setFrom(e.target.value)} />
        </label>
        <label>
          <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-400">Do</span>
          <input className="crm-input" type="date" value={to} onChange={(e) => setTo(e.target.value)} />
        </label>
        <label>
          <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-400">Status</span>
          <Select className="crm-input" value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="">Wszystkie</option>
            {Object.entries(statuses).map(([id, label]) => (
              <option key={id} value={id}>
                {label}
              </option>
            ))}
          </Select>
        </label>
        <button className="crm-btn-primary !min-h-11" type="submit">
          Filtruj
        </button>
      </form>
      <form
        className="crm-card grid gap-3 p-5 sm:grid-cols-2"
        onSubmit={(e) => {
          e.preventDefault();
          const form = e.currentTarget;
          const fd = new FormData(form);
          setError(null);
          void api('/api/installs', { method: 'POST', body: JSON.stringify(jobPayload(fd, { action: 'create' })) })
            .then(() => {
              form.reset();
              setMsg('Dodano montaż.');
              return load();
            })
            .catch((err: Error) => setError(err.message));
        }}
      >
        <h2 className="text-base font-semibold text-hub-ink sm:col-span-2">Nowe zlecenie</h2>
        <input className="crm-input" name="title" required placeholder="Tytuł *" />
        <input className="crm-input" name="scheduled_at" type="datetime-local" required />
        <Select className="crm-input" name="status" defaultValue="planned">
          {Object.entries(statuses).map(([id, label]) => (
            <option key={id} value={id}>
              {label}
            </option>
          ))}
        </Select>
        <input className="crm-input" name="crew" placeholder="Ekipa" />
        <input className="crm-input" name="address" placeholder="Adres" />
        <input className="crm-input" name="deal_id" type="number" min={0} placeholder="ID leada (opcjonalnie)" />
        <textarea className="crm-input sm:col-span-2" name="notes" rows={2} placeholder="Uwagi" />
        <button className="crm-btn-primary sm:col-span-2" type="submit">
          Dodaj
        </button>
      </form>
      <ul className="space-y-3">
        {jobs.map((j) => (
          <li key={j.id} className="crm-card space-y-3 p-4">
            <form
              className="grid gap-3 sm:grid-cols-2"
              onSubmit={(e) => {
                e.preventDefault();
                const fd = new FormData(e.currentTarget);
                void api('/api/installs', {
                  method: 'POST',
                  body: JSON.stringify(jobPayload(fd, { action: 'update', id: j.id })),
                })
                  .then(() => {
                    setMsg(`Zapisano #${j.id}`);
                    return load();
                  })
                  .catch((err: Error) => setError(err.message));
              }}
            >
              <input className="crm-input" name="title" defaultValue={j.title || ''} required />
              <input className="crm-input" name="scheduled_at" type="datetime-local" defaultValue={(j.scheduled_at || '').replace(' ', 'T').slice(0, 16)} required />
              <Select className="crm-input" name="status" defaultValue={j.status || 'planned'}>
                {Object.entries(statuses).map(([id, label]) => (
                  <option key={id} value={id}>
                    {label}
                  </option>
                ))}
              </Select>
              <input className="crm-input" name="crew" defaultValue={j.crew || ''} placeholder="Ekipa" />
              <input className="crm-input" name="address" defaultValue={j.address || ''} placeholder="Adres" />
              <input className="crm-input" name="deal_id" type="number" defaultValue={j.deal_id || ''} placeholder="ID leada" />
              <textarea className="crm-input sm:col-span-2" name="notes" rows={2} defaultValue={j.notes || ''} />
              <div className="flex flex-wrap gap-2 sm:col-span-2">
                <button className="crm-btn-primary !min-h-10" type="submit">
                  Zapisz
                </button>
                {j.deal_id ? (
                  <Link className="crm-btn-ghost !min-h-10 !px-3 text-sm" to={`/deals/${j.deal_id}`}>
                    Lead #{j.deal_id}
                  </Link>
                ) : null}
                <button
                  type="button"
                  className="crm-btn-ghost !min-h-10 !px-3 text-sm text-red-700"
                  onClick={() => {
                    if (!window.confirm('Usunąć montaż?')) return;
                    void api('/api/installs', { method: 'POST', body: JSON.stringify({ action: 'delete', id: j.id }) })
                      .then(() => load())
                      .catch((err: Error) => setError(err.message));
                  }}
                >
                  Usuń
                </button>
              </div>
            </form>
          </li>
        ))}
        {jobs.length === 0 ? <li className="crm-card px-4 py-6 text-center text-sm text-slate-500">Brak zleceń w tym zakresie.</li> : null}
      </ul>
    </section>
  );
}

export function ProwizjePage() {
  const [data, setData] = useState<{ rows: { partner_email?: string; kwp?: number; amount?: number }[]; rate: number; totalAmount: number; totalKwp: number } | null>(null);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => {
    void api<NonNullable<typeof data> & { ok: boolean }>('/api/commissions')
      .then(setData)
      .catch((e: Error) => setError(e.message));
  }, []);
  if (error) return <Alert>{error}</Alert>;
  if (!data) return <Loading />;
  return (
    <section className="space-y-5">
      <PageHeading
        eyebrow="Biuro"
        title="Prowizje od mocy"
        lead="Suma mocy instalacji i kwota wg stawki — per handlowiec."
        help={{
          why: 'Szybki podgląd, ile mocy poszło na kogo, bez Excela.',
          how: 'Liczby biorą się z wygranych / pól mocy na leadach. Stawka jest systemowa — tu nic nie edytujesz.',
          who: 'Koordynator i admin.',
        }}
      />
      <div className="crm-card grid gap-3 p-5 sm:grid-cols-3">
        <div>
          <p className="text-xs font-semibold uppercase tracking-wide text-slate-400">Stawka</p>
          <p className="mt-1 text-xl font-bold text-hub-ink">{data.rate}</p>
        </div>
        <div>
          <p className="text-xs font-semibold uppercase tracking-wide text-slate-400">Suma mocy (kWp)</p>
          <p className="mt-1 text-xl font-bold text-hub-ink">{data.totalKwp}</p>
        </div>
        <div>
          <p className="text-xs font-semibold uppercase tracking-wide text-slate-400">Kwota</p>
          <p className="mt-1 text-xl font-bold text-hub-ink">{data.totalAmount}</p>
        </div>
      </div>
      <ul className="crm-card divide-y divide-slate-100 overflow-hidden">
        {data.rows.map((r, i) => (
          <li key={i} className="flex flex-wrap justify-between gap-2 px-4 py-3 text-sm">
            <span className="font-medium text-hub-ink">{r.partner_email || '—'}</span>
            <span className="text-slate-600">
              {r.kwp} kWp → {r.amount}
            </span>
          </li>
        ))}
        {data.rows.length === 0 ? <li className="px-4 py-6 text-center text-sm text-slate-500">Brak danych.</li> : null}
      </ul>
    </section>
  );
}

export function CelePage() {
  const [ym, setYm] = useState('');
  const [goals, setGoals] = useState<{ user_email: string; target_leads: number; target_won: number }[]>([]);
  const [users, setUsers] = useState<{ email: string }[]>([]);
  const [error, setError] = useState<string | null>(null);
  async function load(month?: string) {
    const r = await api<{ ok: boolean; ym: string; goals: typeof goals; salesUsers: typeof users }>(
      `/api/goals${month ? `?ym=${month}` : ''}`
    );
    setYm(r.ym);
    setGoals(r.goals ?? []);
    setUsers(r.salesUsers ?? []);
  }
  useEffect(() => {
    void load().catch((e: Error) => setError(e.message));
  }, []);
  return (
    <section className="space-y-5">
      <PageHeading
        eyebrow="Administracja"
        title="Cele sprzedaży"
        lead={`Miesiąc ${ym || '…'} — cel leadów i wygranych na osobę.`}
        help={{
          why: 'Żeby było widać, czy handlowiec jest „na celu”, nie tylko ile kart ma na liście.',
          how: 'Wybierz miesiąc, osobę, wpisz cel leadów i wygranych. Porównanie jest w Analityce / na pulpicie, gdy cele są ustawione.',
          who: 'Tylko administrator.',
        }}
      />
      {error ? <Alert>{error}</Alert> : null}
      <form
        className="crm-card space-y-4 p-5"
        onSubmit={(e) => {
          e.preventDefault();
          const fd = new FormData(e.currentTarget);
          void api('/api/goals', {
            method: 'POST',
            body: JSON.stringify({
              ym: String(fd.get('ym') || ym),
              user_email: fd.get('user_email'),
              target_leads: Number(fd.get('target_leads')),
              target_won: Number(fd.get('target_won')),
            }),
          }).then(() => load(String(fd.get('ym') || ym)));
        }}
      >
        <label>
          <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-400">Miesiąc</span>
          <input
            className="crm-input"
            name="ym"
            type="month"
            value={ym.length === 7 ? ym : ''}
            onChange={(e) => {
              setYm(e.target.value);
              void load(e.target.value).catch((err: Error) => setError(err.message));
            }}
          />
        </label>
        <Select className="crm-input" name="user_email">
          {users.map((u) => (
            <option key={u.email} value={u.email}>
              {u.email}
            </option>
          ))}
        </Select>
        <div className="grid gap-3 sm:grid-cols-2">
          <input className="crm-input" name="target_leads" type="number" placeholder="Leady" />
          <input className="crm-input" name="target_won" type="number" placeholder="Wygrane" />
        </div>
        <button className="crm-btn-primary" type="submit">
          Zapisz
        </button>
      </form>
      <ul className="crm-card divide-y divide-slate-100 overflow-hidden">
        {goals.map((g) => (
          <li key={g.user_email} className="flex flex-wrap justify-between gap-2 px-4 py-3 text-sm">
            <span className="font-medium text-hub-ink">{g.user_email}</span>
            <span className="text-slate-600">
              {g.target_leads} / {g.target_won}
            </span>
          </li>
        ))}
      </ul>
    </section>
  );
}

export function RodoAdminPage() {
  type CheckItem = { id: string; ok: boolean; label: string; hint: string };
  type Activity = { name: string; purpose: string; data: string; legal: string; retention: string };
  type Processor = { name: string; role: string; location: string; active: boolean };
  type ContactHit = { id: number; name?: string; phone?: string; email?: string };
  type Req = { id?: number; created_at?: string; request_type?: string; contact_id?: number; subject_email?: string; note?: string };
  type Breach = { id?: number; created_at?: string; description?: string; estimated_subjects?: number };

  const confirmReauth = useReauthConfirm();

  const [days, setDays] = useState(365);
  const [log, setLog] = useState<{ created_at?: string; actor_email?: string; action?: string }[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  const [score, setScore] = useState(0);
  const [items, setItems] = useState<CheckItem[]>([]);
  const [activities, setActivities] = useState<Activity[]>([]);
  const [processors, setProcessors] = useState<Processor[]>([]);
  const [requests, setRequests] = useState<Req[]>([]);
  const [breaches, setBreaches] = useState<Breach[]>([]);
  const [q, setQ] = useState('');
  const [hits, setHits] = useState<ContactHit[]>([]);

  async function load(search = q) {
    const qs = search.trim() !== '' ? `?q=${encodeURIComponent(search.trim())}` : '';
    const r = await api<{
      ok: boolean;
      retentionDays: number;
      accessLog: typeof log;
      checklist?: { score: number; items: CheckItem[] };
      activities?: Activity[];
      processors?: Processor[];
      requests?: Req[];
      breaches?: Breach[];
      contacts?: ContactHit[];
    }>(`/api/rodo${qs}`);
    setDays(r.retentionDays);
    setLog(r.accessLog ?? []);
    setScore(r.checklist?.score ?? 0);
    setItems(r.checklist?.items ?? []);
    setActivities(r.activities ?? []);
    setProcessors(r.processors ?? []);
    setRequests(r.requests ?? []);
    setBreaches(r.breaches ?? []);
    setHits(r.contacts ?? []);
  }

  useEffect(() => {
    void load().catch((e: Error) => setError(e.message));
  }, []);

  return (
    <section className="space-y-5">
      <PageHeading
        eyebrow="Administracja"
        title="RODO"
        lead="Prawa osób (dostęp / usunięcie), rejestr naruszeń i lista czynności przetwarzania."
        help={{
          why: 'Obowiązki RODO: osoba może poprosić o swoje dane albo o usunięcie; naruszenie zgłaszasz szybko.',
          how: 'Szukaj osoby → pobierz dane albo anonimizuj. Naruszenie wpisz od razu. Retencja czyści stare logi, nie leady.',
          who: 'Tylko administrator.',
        }}
      />
      {error ? <Alert>{error}</Alert> : null}
      {msg ? <OkMsg>{msg}</OkMsg> : null}

      <div className="crm-card p-5">
        <p className="crm-section-title">Zgodność</p>
        <p className="mt-1 text-3xl font-bold text-hub-ink">{score}/100</p>
        <ul className="mt-3 space-y-2 text-sm">
          {items.map((it) => (
            <li key={it.id} className={it.ok ? 'text-emerald-800' : 'text-amber-800'}>
              {it.ok ? 'OK' : 'Do poprawy'} · {it.label}
              <span className="block text-xs text-slate-500">{it.hint}</span>
            </li>
          ))}
        </ul>
      </div>

      <form
        className="crm-card flex flex-wrap items-end gap-3 p-5"
        onSubmit={(e) => {
          e.preventDefault();
          void load(q).catch((err: Error) => setError(err.message));
        }}
      >
        <label className="min-w-[14rem] flex-1">
          <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-400">Szukaj osoby (art. 15/17)</span>
          <input className="crm-input" value={q} onChange={(e) => setQ(e.target.value)} placeholder="e-mail, telefon, nazwisko…" />
        </label>
        <button className="crm-btn-primary" type="submit">
          Szukaj
        </button>
      </form>
      {hits.length > 0 ? (
        <ul className="crm-card divide-y divide-slate-100 overflow-hidden">
          {hits.map((c) => (
            <li key={c.id} className="flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-sm">
              <span>
                #{c.id} {c.name} · {c.email || '—'} · {c.phone || '—'}
              </span>
              <span className="flex gap-2">
                <button
                  type="button"
                  className="crm-btn-ghost !min-h-9 text-sm"
                  onClick={() => {
                    void (async () => {
                      const ok = await confirmReauth('rodo_erase', 'Eksport danych osobowych (RODO). Potwierdź tożsamość.');
                      if (!ok) return;
                      try {
                        await secureDownload(`/api/contacts/${c.id}/rodo-export`);
                      } catch (e) {
                        if (!isReauthRequired(e)) setError(e instanceof Error ? e.message : 'Błąd eksportu');
                      }
                    })();
                  }}
                >
                  Pobierz dane
                </button>
                <button
                  type="button"
                  className="crm-btn-ghost !min-h-9 text-sm text-red-700"
                  onClick={() => {
                    void (async () => {
                      const ok = await confirmReauth(
                        'rodo_erase',
                        `Anonimizacja kontaktu #${c.id} jest nieodwracalna i usunie wszystkie dane osobowe. Podaj hasło, aby potwierdzić.`
                      );
                      if (!ok) return;
                      try {
                        const r = await api<{ ok: boolean; message?: string }>('/api/rodo', {
                          method: 'POST',
                          body: JSON.stringify({ action: 'erase', contact_id: c.id }),
                        });
                        setMsg(r.message || 'Zanonimizowano.');
                        await load();
                      } catch (err: unknown) {
                        setError(err instanceof Error ? err.message : 'Błąd anonimizacji');
                      }
                    })();
                  }}
                >
                  Anonimizuj
                </button>
              </span>
            </li>
          ))}
        </ul>
      ) : null}

      <form
        className="crm-card space-y-3 p-5"
        onSubmit={(e) => {
          e.preventDefault();
          const fd = new FormData(e.currentTarget);
          void api<{ ok: boolean; message?: string }>('/api/rodo', {
            method: 'POST',
            body: JSON.stringify({
              action: 'breach',
              description: fd.get('description'),
              categories: fd.get('categories'),
              estimated_subjects: Number(fd.get('estimated_subjects') || 0),
              notified_authority: fd.get('notified_authority') === '1',
              notified_subjects: fd.get('notified_subjects') === '1',
            }),
          })
            .then((r) => {
              setMsg(r.message || 'Zapisano.');
              (e.target as HTMLFormElement).reset();
              return load();
            })
            .catch((err: Error) => setError(err.message));
        }}
      >
        <p className="crm-section-title">Rejestr naruszeń (72h do UODO)</p>
        <textarea className="crm-input min-h-[5rem]" name="description" required placeholder="Co się stało, zakres danych, działania…" />
        <input className="crm-input" name="categories" placeholder="Kategorie danych (np. telefon, e-mail)" />
        <input className="crm-input" name="estimated_subjects" type="number" min={0} placeholder="Szacowana liczba osób" />
        <label className="flex items-center gap-2 text-sm">
          <input type="checkbox" name="notified_authority" value="1" /> Zgłoszono UODO
        </label>
        <label className="flex items-center gap-2 text-sm">
          <input type="checkbox" name="notified_subjects" value="1" /> Powiadomiono osoby
        </label>
        <button className="crm-btn-primary" type="submit">
          Zapisz naruszenie
        </button>
        {breaches.length > 0 ? (
          <ul className="divide-y divide-slate-100 text-sm">
            {breaches.map((b) => (
              <li key={b.id} className="py-2 text-slate-700">
                {b.created_at} · #{b.id} · {b.description} {b.estimated_subjects ? `(~${b.estimated_subjects} os.)` : ''}
              </li>
            ))}
          </ul>
        ) : null}
      </form>

      <form
        className="crm-card flex flex-wrap items-end gap-3 p-5"
        onSubmit={(e) => {
          e.preventDefault();
          void api<{ ok: boolean; message?: string; retentionDays?: number }>('/api/rodo', {
            method: 'POST',
            body: JSON.stringify({ action: 'retention', days }),
          })
            .then((r) => {
              if (r.retentionDays) setDays(r.retentionDays);
              setMsg(r.message || 'Zapisano retencję.');
            })
            .catch((err: Error) => setError(err.message));
        }}
      >
        <label>
          <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-400">Dni retencji logów</span>
          <input className="crm-input" type="number" value={days} onChange={(e) => setDays(Number(e.target.value))} />
        </label>
        <button className="crm-btn-primary" type="submit">
          Zapisz retencję
        </button>
        <button
          type="button"
          className="crm-btn-ghost text-red-700"
          onClick={() => {
            if (!window.confirm('Uruchomić purge wygasłych logów dostępu? Leady nie są kasowane.')) return;
            void api<{ ok: boolean; message?: string }>('/api/rodo', { method: 'POST', body: JSON.stringify({ action: 'purge' }) })
              .then((r) => {
                setMsg(r.message || 'Purge zakończony.');
                return load();
              })
              .catch((err: Error) => setError(err.message));
          }}
        >
          Purge wygasłych logów
        </button>
      </form>

      <div className="crm-card overflow-hidden p-0">
        <p className="crm-section-title px-5 pt-4">Czynności przetwarzania (art. 30)</p>
        <ul className="divide-y divide-slate-100">
          {activities.map((a) => (
            <li key={a.name} className="px-5 py-3 text-sm">
              <strong className="text-hub-ink">{a.name}</strong>
              <span className="block text-slate-600">{a.purpose}</span>
              <span className="block text-xs text-slate-500">{a.data} · {a.legal} · {a.retention}</span>
            </li>
          ))}
        </ul>
      </div>
      <div className="crm-card overflow-hidden p-0">
        <p className="crm-section-title px-5 pt-4">Procesorzy / odbiorcy</p>
        <ul className="divide-y divide-slate-100">
          {processors.map((p) => (
            <li key={p.name} className="px-5 py-3 text-sm">
              {p.active ? 'aktywny' : 'wyłączony'} · {p.name} — {p.role} ({p.location})
            </li>
          ))}
        </ul>
      </div>
      {requests.length > 0 ? (
        <ul className="crm-card divide-y divide-slate-100 overflow-hidden">
          {requests.map((r) => (
            <li key={r.id} className="px-4 py-3 text-sm text-slate-700">
              {r.created_at} · {r.request_type} · {r.contact_id ? `kontakt #${r.contact_id}` : '—'} · {r.note}
            </li>
          ))}
        </ul>
      ) : null}
      <ul className="crm-card divide-y divide-slate-100 overflow-hidden">
        {log.map((l, i) => (
          <li key={i} className="px-4 py-3 text-sm text-slate-700">
            {l.created_at} · {l.actor_email} · {l.action}
          </li>
        ))}
      </ul>
    </section>
  );
}

export function BiuroPage() {
  const { user } = useAuth();
  const [rows, setRows] = useState<{ id: number; title?: string; partner_email?: string; stage_id?: string }[]>([]);
  const [busy, setBusy] = useState<number | null>(null);
  const [users, setUsers] = useState<{ email: string }[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  const [q, setQ] = useState('');
  const [partner, setPartner] = useState('');
  const [stage, setStage] = useState('');
  const [page, setPage] = useState(1);
  const [total, setTotal] = useState(0);
  const [unassigned, setUnassigned] = useState(0);
  const perPage = 40;
  const topRef = useRef<HTMLElement>(null);

  async function load(nextPage = page, nextQ = q, nextPartner = partner, nextStage = stage) {
    const r = await api<{
      ok: boolean;
      rows: typeof rows;
      salesUsers: typeof users;
      total?: number;
      unassignedCount?: number;
    }>(
      `/api/biuro?page=${nextPage}&q=${encodeURIComponent(nextQ)}&partner=${encodeURIComponent(nextPartner)}&stage=${encodeURIComponent(nextStage)}`
    );
    setRows(r.rows ?? []);
    setUsers(r.salesUsers ?? []);
    setTotal(r.total ?? 0);
    setUnassigned(r.unassignedCount ?? 0);
  }
  useEffect(() => {
    void load().catch((e: Error) => setError(e.message));
  }, [page, partner]);

  const pages = Math.max(1, Math.ceil(total / perPage));

  function goPage(next: number) {
    setPage(next);
    topRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  return (
    <section ref={topRef} className="space-y-5">
      <PageHeading
        eyebrow="Biuro"
        title="Przydział programów"
        lead="Leady programów CzapskiCRM bez partnera (historyczne). Nowe zgłoszenia ze stron trafiają od razu do AI / Energetyka."
        help={{
          why: 'Stare leady programów bez handlowca — ręczny przydział.',
          how: 'Filtr „Bez partnera” → wybierz handlowca → „Przypisz”. ROUND-ROBIN: rotacja po aktywnych handlowcach.',
          who: 'Koordynator i admin.',
        }}
      />
      {error ? <Alert>{error}</Alert> : null}
      {msg ? <OkMsg>{msg}</OkMsg> : null}
      {user?.is_admin ? (
        <div className="flex flex-wrap gap-2">
          {(
            [
              ['', 'Wszystkie'],
              ['assigned', 'Z partnerem'],
              ['none', 'Bez partnera'],
            ] as const
          ).map(([id, label]) => (
            <button
              key={id || 'all'}
              type="button"
              className={`crm-btn-ghost !min-h-10 text-sm${partner === id ? ' is-active' : ''}`}
              onClick={() => {
                setPartner(id);
                setPage(1);
              }}
            >
              {label}
              {id === 'none' && unassigned > 0 ? ` (${unassigned})` : ''}
            </button>
          ))}
        </div>
      ) : null}
      <form
        className="crm-card flex flex-wrap items-end gap-3 p-4"
        onSubmit={(e) => {
          e.preventDefault();
          setPage(1);
          void load(1, q, partner, stage).catch((err: Error) => setError(err.message));
        }}
      >
        <label className="min-w-[12rem] flex-1 text-sm">
          <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-400">Szukaj</span>
          <input className="crm-input" value={q} onChange={(e) => setQ(e.target.value)} placeholder="ID, tytuł, partner…" />
        </label>
        <label className="min-w-[10rem] text-sm">
          <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-400">Etap</span>
          <input className="crm-input" value={stage} onChange={(e) => setStage(e.target.value)} placeholder="np. Nowe" />
        </label>
        <button className="crm-btn-primary !min-h-11" type="submit">
          Filtruj
        </button>
        {user?.is_admin ? (
          <button
            type="button"
            className="crm-btn-ghost !min-h-11"
            title="Przydzieli każdy lead z tej strony po kolei do aktywnych handlowców. Potem można tylko poprawić ręcznie."
            onClick={() => {
              const ids = rows.map((d) => d.id);
              if (ids.length === 0) return;
              if (!window.confirm(
                `Przydzielić po kolei ${ids.length} lead(ów) z tej strony\n` +
                `do wszystkich aktywnych handlowców?\n\n` +
                `Czy na pewno chcesz kontynuować?`
              )) return;
              void api<{ ok: boolean; message?: string }>('/api/biuro', {
                method: 'POST',
                body: JSON.stringify({ action: 'round_robin', deal_ids: ids }),
              })
                .then((r) => {
                  setMsg(r.message || 'OK');
                  return load();
                })
                .catch((err: Error) => setError(err.message));
            }}
          >
            Przydziel po kolei ({rows.length})
          </button>
        ) : null}
      </form>
      <ul className="deal-list space-y-3">
        {rows.map((d) => (
          <li key={d.id} className="crm-card deal-card p-4">
            <div className="flex flex-wrap items-start justify-between gap-3">
              <div>
                <Link className="font-semibold text-hub-ink hover:text-hub" to={`/deals/${d.id}`}>
                  #{d.id} {d.title}
                </Link>
                <p className="mt-0.5 text-sm text-slate-500">
                  {d.partner_email || 'nieprzypisany'}
                  {d.stage_id ? ` · ${d.stage_id}` : ''}
                </p>
              </div>
              <form
                className="flex flex-wrap items-center gap-2"
                onSubmit={(e) => {
                  e.preventDefault();
                  const fd = new FormData(e.currentTarget);
                  const email = fd.get('assign_email') as string;
                  const action = email ? 'assign' : 'unassign';
                  void api('/api/biuro', {
                    method: 'POST',
                    body: JSON.stringify({ action, deal_id: d.id, assign_email: email }),
                  })
                    .then(() => load())
                    .catch((err: Error) => setError(err.message));
                }}
              >
                <Select
                  className="crm-input !min-h-10 text-sm"
                  name="assign_email"
                  value={d.partner_email || ''}
                  onChange={(e) => {
                    // aktualizuj optymistycznie widok
                    setRows(prev => prev.map(r => r.id === d.id ? { ...r, partner_email: e.target.value } : r));
                  }}
                >
                  <option value="">— nieprzypisany —</option>
                  {[...users].sort((a, b) => a.email.localeCompare(b.email)).map((u) => (
                    <option key={u.email} value={u.email}>
                      {u.email}
                    </option>
                  ))}
                </Select>
                <button className="crm-btn-ghost !min-h-10 !px-3 text-sm" type="submit">
                  Przypisz
                </button>
                <button
                  type="button"
                  className="crm-btn-ghost !min-h-10 !px-3 text-sm"
                  onClick={() =>
                    void api('/api/biuro', { method: 'POST', body: JSON.stringify({ action: 'take', deal_id: d.id }) })
                      .then(() => load())
                      .catch((err: Error) => setError(err.message))
                  }
                >
                  Weź
                </button>
                {d.partner_email ? (
                  <button
                    type="button"
                    className="crm-btn-ghost !min-h-10 !px-3 text-sm text-red-600 hover:border-red-300 hover:bg-red-50"
                    disabled={busy === d.id}
                    onClick={() => {
                      if (!window.confirm(`Odpiąć partnera od #${d.id} ${d.title ?? ''}?`)) return;
                      setBusy(d.id);
                      void api('/api/biuro', { method: 'POST', body: JSON.stringify({ action: 'unassign', deal_id: d.id }) })
                        .then(() => load())
                        .catch((err: Error) => setError(err.message))
                        .finally(() => setBusy(null));
                    }}
                  >
                    {busy === d.id ? '…' : 'Odepnij'}
                  </button>
                ) : null}
              </form>
            </div>
          </li>
        ))}
        {rows.length === 0 ? <li className="crm-card px-4 py-8 text-center text-sm text-slate-500">Brak leadów.</li> : null}
      </ul>
      {pages > 1 ? (
        <div className="flex items-center gap-2">
          {page > 1 ? (
            <button type="button" className="crm-btn-ghost !min-h-10" onClick={() => goPage(page - 1)}>
              ← Poprzednia
            </button>
          ) : null}
          <span className="text-sm text-slate-500">
            strona {page} / {pages}
          </span>
          {page < pages ? (
            <button type="button" className="crm-btn-ghost !min-h-10" onClick={() => goPage(page + 1)}>
              Następna →
            </button>
          ) : null}
        </div>
      ) : null}
    </section>
  );
}

export function MergePage() {
  const [error, setError] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  return (
    <section className="space-y-5">
      <PageHeading
        eyebrow="Narzędzia"
        title="Połącz duplikaty"
        lead="Scal dwa kontakty albo dwa leady. Zostaje ID „zachowaj”, drugie znika i historia idzie na pierwsze."
        help={{
          why: 'Ten sam klient wpada ze strony i z programu — dwie karty, dwa telefony do tej samej osoby.',
          how: 'Wybierz typ (kontakt/lead), wpisz ID które ZOSTAJE i ID które USUWAMY. Cofnąć się da tylko z backupu.',
          who: 'Koordynator i admin. W skrzynce WWW duplikat pokazuje #id — stąd bierz numer.',
        }}
      />
      {error ? <Alert>{error}</Alert> : null}
      {msg ? <OkMsg>{msg}</OkMsg> : null}
      <form
        className="crm-card space-y-4 p-5"
        onSubmit={(e) => {
          e.preventDefault();
          const fd = new FormData(e.currentTarget);
          void api('/api/merge', {
            method: 'POST',
            body: JSON.stringify({
              kind: fd.get('kind'),
              keep_id: Number(fd.get('keep_id')),
              drop_id: Number(fd.get('drop_id')),
            }),
          })
            .then((r) => setMsg(String((r as { message?: string }).message || 'OK')))
            .catch((err: Error) => setError(err.message));
        }}
      >
        <Select className="crm-input" name="kind">
          <option value="contact">Kontakty</option>
          <option value="deal">Leady</option>
        </Select>
        <div className="grid gap-3 sm:grid-cols-2">
          <input className="crm-input" name="keep_id" type="number" required placeholder="ID zachowane" />
          <input className="crm-input" name="drop_id" type="number" required placeholder="ID do scalenia" />
        </div>
        <button className="crm-btn-primary" type="submit">
          Połącz
        </button>
      </form>
    </section>
  );
}

export function ImportPage() {
  const example =
    'pipeline;client_name;phone;email;partner_email;source_url;next_contact;notes\nwww;Jan Kowalski;500100200;jan@example.com;;https://example.pl/oferta;2026-08-20 10:00;Chce ofertę';
  const [error, setError] = useState<string | null>(null);
  const [csv, setCsv] = useState(example);
  const [commit, setCommit] = useState(false);
  const [busy, setBusy] = useState(false);
  const [preview, setPreview] = useState<{
    ok: { line: number; pipeline: string; client_name: string; phone: string; email: string; partner_email: string; source_url?: string; deal_id?: number; duplicates?: string[] }[];
    errors: string[];
    created: number;
  } | null>(null);

  async function run() {
    setError(null);
    setBusy(true);
    try {
      const r = await api<{
        ok: boolean;
        result: NonNullable<typeof preview>;
      }>('/api/import', { method: 'POST', body: JSON.stringify({ csv, commit }) });
      setPreview(r.result);
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Import nieudany');
    } finally {
      setBusy(false);
    }
  }

  function onFile(e: FormEvent<HTMLInputElement>) {
    const file = (e.target as HTMLInputElement).files?.[0];
    if (!file) return;
    const reader = new FileReader();
    reader.onload = () => setCsv(String(reader.result || ''));
    reader.readAsText(file);
  }

  return (
    <section className="space-y-5">
      <PageHeading
        eyebrow="Narzędzia"
        title="Import z Excela"
        lead={
          <>
            Separator <code>;</code> albo <code>,</code>. Program <code>www</code> = skrzynka (handlowiec może być pusty).
            Kolumny ze starego Bitrix (TITLE, PHONE…) też działają.
          </>
        }
        help={{
          why: 'Przeniesienie starych leadów z Bitrix / Excela bez klikania po jednym.',
          how: 'Wgraj plik, sprawdź podgląd, dopiero zatwierdź. Błędne wiersze są na liście — popraw plik i wgraj ponownie.',
          who: 'Koordynator i admin.',
        }}
      />
      {error ? <Alert>{error}</Alert> : null}
      <form
        className="crm-card space-y-4 p-5"
        onSubmit={(e) => {
          e.preventDefault();
          void run();
        }}
      >
        <label className="block text-sm">
          <span className="mb-1 block text-[11px] font-semibold uppercase tracking-wide text-slate-400">Plik CSV / Excel</span>
          <input className="text-sm" type="file" accept=".csv,text/csv,text/plain" onChange={onFile} />
        </label>
        <textarea
          className="crm-input font-mono text-sm"
          rows={10}
          required
          value={csv}
          onChange={(e) => setCsv(e.target.value)}
          placeholder={example}
        />
        <label className="flex items-center gap-2 text-sm text-slate-700">
          <input type="checkbox" checked={commit} onChange={(e) => setCommit(e.target.checked)} /> Zapisz na stałe — bez tego tylko podgląd
        </label>
        <button className="crm-btn-primary" type="submit" disabled={busy || !csv.trim()}>
          {busy ? 'Przetwarzam…' : commit ? 'Importuj i zapisz' : 'Podgląd'}
        </button>
      </form>
      {preview ? (
        <div className="crm-card overflow-hidden p-0">
          <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 px-5 py-3">
            <p className="text-sm font-semibold text-hub-ink">
              {preview.created > 0 ? `Zapisano ${preview.created}` : 'Podgląd'} · {preview.ok.length} wierszy
            </p>
            {preview.errors.length > 0 ? (
              <p className="text-sm text-red-600">{preview.errors.length} błędów</p>
            ) : null}
          </div>
          {preview.errors.length > 0 ? (
            <ul className="space-y-1 border-b border-slate-100 px-5 py-3 text-sm text-red-700">
              {preview.errors.map((err) => (
                <li key={err}>{err}</li>
              ))}
            </ul>
          ) : null}
          <div className="overflow-x-auto">
            <table className="min-w-full text-left text-sm">
              <thead className="bg-slate-50 text-[11px] uppercase tracking-wide text-slate-400">
                <tr>
                  <th className="px-4 py-2">Wiersz</th>
                  <th className="px-4 py-2">Program</th>
                  <th className="px-4 py-2">Klient</th>
                  <th className="px-4 py-2">Telefon</th>
                  <th className="px-4 py-2">E-mail</th>
                  <th className="px-4 py-2">Handlowiec</th>
                  <th className="px-4 py-2">ID</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-50">
                {preview.ok.map((row) => (
                  <tr key={`${row.line}-${row.client_name}`}>
                    <td className="px-4 py-2 text-slate-400">{row.line}</td>
                    <td className="px-4 py-2">{row.pipeline}</td>
                    <td className="px-4 py-2 font-medium text-hub-ink">{row.client_name}</td>
                    <td className="px-4 py-2">{row.phone || '—'}</td>
                    <td className="px-4 py-2">{row.email || '—'}</td>
                    <td className="px-4 py-2">{row.partner_email || 'skrzynka'}</td>
                    <td className="px-4 py-2">
                      {row.deal_id ? `#${row.deal_id}` : row.duplicates?.length ? `dupl. ${row.duplicates.join(', ')}` : '—'}
                    </td>
                  </tr>
                ))}
                {preview.ok.length === 0 ? (
                  <tr>
                    <td className="px-4 py-6 text-center text-slate-500" colSpan={7}>
                      Brak poprawnych wierszy.
                    </td>
                  </tr>
                ) : null}
              </tbody>
            </table>
          </div>
        </div>
      ) : null}
    </section>
  );
}

export function SzablonyPage() {
  const [rows, setRows] = useState<{ id: number; title: string; body: string }[]>([]);
  const [error, setError] = useState<string | null>(null);
  async function load() {
    const r = await api<{ ok: boolean; templates: typeof rows }>('/api/reply-templates');
    setRows(r.templates ?? []);
  }
  useEffect(() => {
    void load().catch((e: Error) => setError(e.message));
  }, []);
  return (
    <section className="space-y-5">
      <PageHeading
        eyebrow="Szablony"
        title="Szablony odpowiedzi"
        lead="Krótkie teksty do komentarza i do otwarcia poczty w skrzynce WWW. W treści możesz wstawić imię klienta."
        help={{
          why: 'Żeby biuro nie pisało od zera „dzień dobry, oddzwonimy…”.',
          how: 'Nazwa + treść. W skrzynce: lista szablonów. Na karcie leada: lista przy komentarzach. To nie wysyła maila z CRM — otwiera Twoją pocztę albo wkleja komentarz.',
          who: 'Koordynator i admin tworzą; handlowiec używa.',
        }}
      />
      {error ? <Alert>{error}</Alert> : null}
      <form
        className="crm-card space-y-4 p-5"
        onSubmit={(e) => {
          e.preventDefault();
          const form = e.currentTarget;
          const fd = new FormData(form);
          void api('/api/reply-templates', {
            method: 'POST',
            body: JSON.stringify({ action: 'create', title: fd.get('title'), body: fd.get('body') }),
          }).then(() => {
            form.reset();
            return load();
          });
        }}
      >
        <input className="crm-input" name="title" required placeholder="Tytuł" />
        <textarea className="crm-input" name="body" rows={4} required placeholder="Treść" />
        <button className="crm-btn-primary" type="submit">
          Dodaj
        </button>
      </form>
      <ul className="crm-card divide-y divide-slate-100 overflow-hidden">
        {rows.map((t) => (
          <li key={t.id} className="flex flex-wrap items-start justify-between gap-3 px-4 py-3">
            <div>
              <p className="font-semibold text-hub-ink">{t.title}</p>
              <p className="mt-1 whitespace-pre-wrap text-sm text-slate-600">{t.body}</p>
            </div>
            <button
              type="button"
              className="crm-btn-ghost !min-h-9 !px-3 text-sm"
              onClick={() =>
                void api('/api/reply-templates', { method: 'POST', body: JSON.stringify({ action: 'delete', id: t.id }) }).then(load)
              }
            >
              Usuń
            </button>
          </li>
        ))}
        {rows.length === 0 ? <li className="px-4 py-6 text-center text-sm text-slate-500">Brak szablonów.</li> : null}
      </ul>
    </section>
  );
}

export function FormularzePage() {
  type SourceRow = { host: string; count: number; owner_email: string; category?: string };
  type OwnerOpt = { email: string; display_name?: string; role?: string };
  const [data, setData] = useState<{
    publicUrl: string;
    widgetUrl: string;
    universalIframe: string;
    forms: { slug: string; label: string; shortLabel: string }[];
  } | null>(null);
  const [sources, setSources] = useState<SourceRow[]>([]);
  const [owners, setOwners] = useState<OwnerOpt[]>([]);
  const [canEdit, setCanEdit] = useState(false);
  const [manualHost, setManualHost] = useState('');
  const [manualOwner, setManualOwner] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  const [slug, setSlug] = useState('czyste-powietrze');
  const [ref, setRef] = useState('');
  const [copied, setCopied] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  function categoryLabel(cat?: string): string {
    if (cat === 'ai') return 'AI';
    if (cat === 'energetyka') return 'Energetyka';
    if (cat === 'step') return 'STEP';
    return 'Inne';
  }

  function loadSources() {
    return api<{
      ok: boolean;
      sources: SourceRow[];
      owners?: OwnerOpt[];
      can_edit?: boolean;
    }>('/api/www-sources')
      .then((r) => {
        setSources(r.sources ?? []);
        setOwners(r.owners ?? []);
        setCanEdit(!!r.can_edit);
      })
      .catch(() => {
        /* brak uprawnień — sekcja opcjonalna */
      });
  }

  useEffect(() => {
    void api<{
      ok: boolean;
      publicUrl: string;
      widgetUrl: string;
      universalIframe?: string;
      forms: NonNullable<typeof data>['forms'];
    }>('/api/embed-forms')
      .then((r) => {
        const publicUrl = r.publicUrl;
        setData({
          publicUrl,
          widgetUrl: r.widgetUrl,
          universalIframe: r.universalIframe || `${publicUrl.replace(/\/$/, '')}/f/www?embed=1`,
          forms: r.forms ?? [],
        });
        if (r.forms?.[0]?.slug) setSlug(r.forms[0].slug);
      })
      .catch((e: Error) => setError(e.message));
    void loadSources();
  }, []);

  function universalIframe(): string {
    const base = data?.universalIframe || '/f/www?embed=1';
    const src = base.includes('?') ? `${base}&src=` : `${base}?embed=1&src=`;
    return `<iframe id="CzapskiCRM-form" src="${src}https://TWOJA-DOMENA.pl/ta-strona&accent=%230066FF" title="Formularz CRM" loading="lazy" scrolling="no" style="width:100%;height:980px;border:0;overflow:hidden"></iframe>
<script>(function(){var f=document.getElementById("CzapskiCRM-form");if(!f)return;window.addEventListener("message",function(e){if(!e.data||e.data.type!=="crm-form-height")return;if(e.origin!=="https://crm.example.com")return;var h=Math.ceil(Number(e.data.h)||0);if(h<480)h=480;if(h>3200)h=3200;f.style.height=h+"px";});f.addEventListener("load",function(){try{f.contentWindow.postMessage({type:"crm-form-request-height"},"https://crm.example.com");}catch(e){}});})();</script>`;
  }

  function universalScript(): string {
    return `<script src="${data?.widgetUrl || '/forms/widget.js'}" data-accent="#0066FF"></script>`;
  }

  function programSnippet(): string {
    const src = data?.widgetUrl || '/forms/widget.js';
    const refAttr = ref.trim() ? `\n  data-ref="${ref.trim()}"` : '';
    return `<script src="${src}"\n  data-form="${slug}"${refAttr}></script>`;
  }

  function copy(text: string, id: string) {
    void navigator.clipboard.writeText(text).then(() => {
      setCopied(id);
      window.setTimeout(() => setCopied(null), 1600);
    });
  }

  function assignHost(host: string, ownerEmail: string) {
    setSaving(true);
    setError(null);
    void api<{ ok: boolean; sources: SourceRow[] }>('/api/www-sources', {
      method: 'POST',
      body: JSON.stringify({ host, owner_email: ownerEmail }),
    })
      .then((r) => {
        setSources(r.sources ?? []);
        setMsg(ownerEmail ? `Przypisano ${host}` : `Usunięto przypisanie ${host}`);
      })
      .catch((e: Error) => setError(e.message))
      .finally(() => setSaving(false));
  }

  return (
    <section className="space-y-5">
      <PageHeading
        eyebrow="Strony WWW"
        title="Kod na strony"
        lead="Formularze na stronach CzapskiCRM. Legacy /f/www kieruje lead do programu AI lub Energetyka wg domeny."
        help={{
          why: 'Jeden kod na ~40 stron — lead od razu w programie AI / Energetyka z przypisaniem do biura.',
          how: 'Wklej iframe na stronę AI lub Energetyka. Osobny kod dla Czyste Powietrze na zewnętrznej domenie.',
          who: 'Admin może poprawić mapowanie domen; koordynatorzy widzą leady swojego programu.',
        }}
      />
      {error ? <Alert>{error}</Alert> : null}
      {msg ? <OkMsg>{msg}</OkMsg> : null}
      {!data ? (
        <Loading />
      ) : (
        <>
          <div className="crm-card space-y-3 p-5">
            <h2 className="text-base font-semibold text-hub-ink">1. CzapskiCRM — legacy /f/www (AI + Energetyka)</h2>
            <p className="text-sm text-slate-600">
              Ten sam kod na stronach ze stopki. Lead trafia od razu do programu <strong>AI</strong> lub{' '}
              <strong>Energetyka</strong> (wg domeny), przypisany do <code>office@example.com</code> /{' '}
              <code>energy@example.com</code>.
            </p>
            <pre className="overflow-x-auto rounded-xl bg-slate-50 p-3 text-xs text-slate-800">{universalIframe()}</pre>
            <div className="flex flex-wrap gap-2">
              <button type="button" className="crm-btn-primary !min-h-10 text-sm" onClick={() => copy(universalIframe(), 'iframe')}>
                {copied === 'iframe' ? 'Skopiowano' : 'Kopiuj kod'}
              </button>
              <button type="button" className="crm-btn-ghost !min-h-10 text-sm" onClick={() => copy(universalScript(), 'js')}>
                {copied === 'js' ? 'Skopiowano' : 'Kopiuj skrypt'}
              </button>
              <a className="crm-btn-ghost !min-h-10 text-sm" href="/f/www?embed=1" target="_blank" rel="noreferrer">
                Podgląd
              </a>
            </div>
            <p className="text-xs text-slate-500">
              W iframe dopisz <code>&amp;src=</code> z pełnym adresem strony (hotel, dotacje…), żeby w CRM widać było źródło leada.
              Kolor akcentu: <code>&amp;accent=%230066FF</code> (domyślnie zielony CzapskiCRM). Widget: <code>data-accent="#0066FF"</code>.
              Skrypt <code>widget.js</code> sam dokłada <code>src</code>. Adres widać przy leadzie jako „Źródło formularza”.
            </p>
          </div>

          <div className="crm-card space-y-3 p-5">
            <h2 className="text-base font-semibold text-hub-ink">2. Czyste Powietrze — osobna strona</h2>
            <pre className="overflow-x-auto rounded-xl bg-slate-50 p-3 text-xs text-slate-800">{`<script src="${data.widgetUrl}"></script>
<div data-crm-form="czyste-powietrze" data-crm-src="https://TWOJA-DOMENA.pl/kontakt"></div>`}</pre>
            <div className="flex flex-wrap gap-2">
              <a className="crm-btn-ghost !min-h-10 text-sm" href="/f/czyste-powietrze?embed=1" target="_blank" rel="noreferrer">
                Podgląd CP
              </a>
            </div>
          </div>

          <div className="crm-card space-y-4 p-5">
            <div>
              <h2 className="text-base font-semibold text-hub-ink">4. Źródła → konta biura</h2>
              <p className="mt-1 text-sm text-slate-500">
                Domyślnie: kategoria <strong>AI</strong> → <code>office@example.com</code>, <strong>Energetyka</strong> →{' '}
                <code>energy@example.com</code>. Leady trafiają od razu do programu AI / Energetyka.
              </p>
            </div>
            {!canEdit ? (
              <p className="text-xs text-slate-400">Podgląd — edycja tylko dla admina.</p>
            ) : (
              <form
                className="flex flex-wrap items-end gap-3"
                onSubmit={(e) => {
                  e.preventDefault();
                  if (!manualHost.trim()) return;
                  assignHost(manualHost.trim(), manualOwner);
                  setManualHost('');
                }}
              >
                <label className="min-w-[10rem] flex-1">
                  <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-400">Domena</span>
                  <input
                    className="crm-input"
                    value={manualHost}
                    onChange={(e) => setManualHost(e.target.value)}
                    placeholder="przyklad.pl"
                  />
                </label>
                <label className="min-w-[12rem] flex-1">
                  <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-400">Konto biura</span>
                  <Select className="crm-input" value={manualOwner} onChange={(e) => setManualOwner(e.target.value)}>
                    <option value="">— wybierz —</option>
                    {owners.map((o) => (
                      <option key={o.email} value={o.email}>
                        {o.display_name || o.email}
                      </option>
                    ))}
                  </Select>
                </label>
                <button type="submit" className="crm-btn-primary !min-h-11" disabled={saving || !manualOwner}>
                  Przypisz
                </button>
              </form>
            )}
            <div className="overflow-x-auto rounded-xl border border-slate-100">
              <table className="w-full min-w-[36rem] text-left text-sm">
                <thead className="border-b border-slate-100 bg-slate-50/80 text-xs uppercase tracking-wide text-slate-400">
                  <tr>
                    <th className="px-3 py-2">Źródło (domena)</th>
                    <th className="px-3 py-2">Kategoria</th>
                    <th className="px-3 py-2">Leady</th>
                    <th className="px-3 py-2">Przypisane do</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-50">
                  {sources.map((s) => (
                    <tr key={s.host}>
                      <td className="px-3 py-2 font-medium text-hub-ink">{s.host}</td>
                      <td className="px-3 py-2 text-slate-500">{categoryLabel(s.category)}</td>
                      <td className="px-3 py-2 text-slate-500">{s.count}</td>
                      <td className="px-3 py-2">
                        {canEdit ? (
                          <Select
                            className="crm-input !min-h-10 text-sm"
                            value={s.owner_email || ''}
                            disabled={saving}
                            onChange={(e) => assignHost(s.host, e.target.value)}
                          >
                            <option value="">— nieprzypisane —</option>
                            {owners.map((o) => (
                              <option key={o.email} value={o.email}>
                                {o.display_name || o.email}
                              </option>
                            ))}
                          </Select>
                        ) : (
                          <span className="text-slate-600">{s.owner_email || '—'}</span>
                        )}
                      </td>
                    </tr>
                  ))}
                  {sources.length === 0 ? (
                    <tr>
                      <td colSpan={4} className="px-3 py-6 text-center text-slate-500">
                        Brak źródeł — katalog AI/Energetyka zaseeduje się automatycznie (albo dodaj domenę ręcznie).
                      </td>
                    </tr>
                  ) : null}
                </tbody>
              </table>
            </div>
          </div>

          <div className="crm-card space-y-3 p-5">
            <h2 className="text-base font-semibold text-hub-ink">3. Formularz per program (opcjonalnie)</h2>
            <p className="text-sm text-slate-500">
              Bezpośrednio do programu AI, Energetyka lub Czyste Powietrze (zamiast legacy /f/www).
            </p>
            <div className="grid gap-3 sm:grid-cols-2">
              <label>
                <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-400">Program</span>
                <Select className="crm-input" value={slug} onChange={(e) => setSlug(e.target.value)}>
                  {data.forms.map((f) => (
                    <option key={f.slug} value={f.slug}>
                      {f.label}
                    </option>
                  ))}
                </Select>
              </label>
              <label>
                <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-400">Partner (e-mail)</span>
                <input className="crm-input" value={ref} onChange={(e) => setRef(e.target.value)} placeholder="opcjonalnie" />
              </label>
            </div>
            <pre className="overflow-x-auto rounded-xl bg-slate-50 p-3 text-xs text-slate-800">{programSnippet()}</pre>
            <button type="button" className="crm-btn-ghost !min-h-10 text-sm" onClick={() => copy(programSnippet(), 'program')}>
              {copied === 'program' ? 'Skopiowano' : 'Kopiuj skrypt programu'}
            </button>
          </div>
          <p className="text-xs text-slate-500">Limit: 8 zgłoszeń / godzinę z jednego IP. Honeypot + zgoda RODO.</p>
        </>
      )}
    </section>
  );
}

export { WwwLeadsPage as LeadyWwwPage } from './WwwLeadsPage';

// ── Panel alertów bezpieczeństwa ──────────────────────────────────────────────

type SecurityEvent = {
  id: number;
  event_type: string;
  severity: string;
  description: string;
  actor_email?: string | null;
  target_email?: string | null;
  meta?: Record<string, unknown>;
  reviewed: number;
  reviewed_by?: string | null;
  reviewed_at?: string | null;
  created_at: string;
};

const EVENT_TYPE_LABELS: Record<string, string> = {
  login_failure:    'Nieudane logowania',
  login_success:    'Logowanie (po błędach)',
  totp_disabled:    'Wyłączenie weryfikacji dwuskładnikowej',
  totp_enabled:     'Włączenie weryfikacji dwuskładnikowej',
  role_change:      'Zmiana roli',
  bulk_export:      'Masowy eksport',
  export_audit:     'Eksport historii zmian',
  auth_denied_many: 'Odmowy autoryzacji',
  audit_hmac_break: 'Naruszenie podpisu historii zmian',
  backup_failure:   'Błąd kopii zapasowej / testu przywracania',
  backup_test_ok:   'Test przywracania kopii — OK',
  bulk_delete:      'Masowe usunięcie / anonimizacja',
  reauth_required:  'Ponowne potwierdzenie hasła (wielokrotnie)',
  session_rotated:  'Odświeżenie sesji',
  config_error:     'Błąd konfiguracji',
  logger_failure:   'Błąd zapisu bezpieczeństwa',
};

export function SecurityAlertsPage() {
  const [events, setEvents] = useState<SecurityEvent[]>([]);
  const [unreviewed, setUnreviewed] = useState(0);
  const [onlyUnreviewed, setOnlyUnreviewed] = useState(false);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [marking, setMarking] = useState<number | null>(null);

  const load = async () => {
    setLoading(true);
    try {
      const data = await api<{ ok: boolean; events: SecurityEvent[]; unreviewed: number }>(
        `/api/security-alerts?limit=200${onlyUnreviewed ? '&unreviewed=1' : ''}`
      );
      setEvents(data.events ?? []);
      setUnreviewed(data.unreviewed ?? 0);
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Błąd ładowania');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => { void load(); }, [onlyUnreviewed]);

  const markReviewed = async (id: number) => {
    setMarking(id);
    try {
      const data = await api<{ ok: boolean; unreviewed: number }>('/api/security-alerts', {
        method: 'POST',
        body: JSON.stringify({ action: 'mark_reviewed', id }),
      });
      setUnreviewed(data.unreviewed ?? 0);
      setEvents(prev => prev.map(ev => ev.id === id ? { ...ev, reviewed: 1 } : ev));
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Błąd');
    } finally {
      setMarking(null);
    }
  };

  const markAll = async () => {
    try {
      const data = await api<{ ok: boolean; unreviewed: number }>('/api/security-alerts', {
        method: 'POST',
        body: JSON.stringify({ action: 'mark_all_reviewed' }),
      });
      setUnreviewed(data.unreviewed ?? 0);
      setEvents(prev => prev.map(ev => ({ ...ev, reviewed: 1 })));
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Błąd');
    }
  };

  const severityClass = (ev: SecurityEvent) => {
    if (ev.severity === 'high') return 'border-l-4 border-red-500 bg-red-50';
    return 'border-l-4 border-yellow-400 bg-yellow-50';
  };

  return (
    <section className="mx-auto max-w-4xl space-y-4 px-4 py-6">
      <PageHeading
        eyebrow="Administracja"
        title="Alerty bezpieczeństwa"
        lead="Nierozpatrzone zdarzenia wymagają uwagi administratora. Każde zdarzenie oznacz jako sprawdzone."
        help={{
          why: 'System loguje próby włamania, błędne logowania, podejrzane operacje. Administrator musi je rozpatrzyć i podjąć działanie.',
          how: 'Kliknij „Sprawdzone" przy każdym zdarzeniu po weryfikacji. Zdarzenia wysokiego ryzyka (czerwone) wymagają natychmiastowej reakcji. Przefiltruj „tylko nierozpatrzone" żeby skupić się na nowych.',
          who: 'Wyłącznie administrator systemu.',
        }}
      />

      <div className="flex flex-wrap items-center gap-3">
        <span className={`rounded-full px-3 py-0.5 text-sm font-semibold ${unreviewed > 0 ? 'bg-red-100 text-red-700' : 'bg-green-100 text-green-700'}`}>
          {unreviewed > 0 ? `${unreviewed} nierozpatrzonych` : 'Wszystko przejrzane'}
        </span>
        <label className="flex items-center gap-2 text-sm">
          <input type="checkbox" checked={onlyUnreviewed} onChange={e => setOnlyUnreviewed(e.target.checked)} />
          Tylko nierozpatrzone
        </label>
        {unreviewed > 0 && (
          <button type="button" className="crm-btn-ghost text-sm" onClick={() => void markAll()}>
            Oznacz wszystkie jako przejrzane
          </button>
        )}
        <button type="button" className="crm-btn-ghost text-sm ml-auto" onClick={() => void load()}>
          Odśwież
        </button>
      </div>

      {error && <Alert>{error}</Alert>}
      {loading && <Loading />}

      {!loading && events.length === 0 && (
        <div className="crm-card p-6 text-center text-sm text-slate-500">
          {onlyUnreviewed ? 'Brak nierozpatrzonych alertów.' : 'Brak zdarzeń bezpieczeństwa.'}
        </div>
      )}

      {(() => {
        const highEvents = events.filter(ev => ev.severity === 'high');
        const normalEvents = events.filter(ev => ev.severity !== 'high');
        const renderEvent = (ev: SecurityEvent) => (
          <div
            key={ev.id}
            className={`crm-card overflow-hidden p-4 ${severityClass(ev)} ${ev.reviewed ? 'opacity-50' : ''}`}
          >
            <div className="flex items-start justify-between gap-4">
              <div className="flex-1 min-w-0">
                <div className="flex flex-wrap items-center gap-2">
                  <span className={`rounded px-1.5 py-0.5 text-xs font-semibold ${ev.severity === 'high' ? 'bg-red-200 text-red-800' : 'bg-yellow-200 text-yellow-800'}`}>
                    {ev.severity === 'high' ? 'Wysoki' : 'Normalny'}
                  </span>
                  <span className="text-xs font-mono bg-slate-200 px-1.5 py-0.5 rounded text-slate-600">
                    {EVENT_TYPE_LABELS[ev.event_type] ?? ev.event_type}
                  </span>
                  <span className="text-xs text-slate-400">{ev.created_at}</span>
                </div>
                <p className="mt-1 text-sm font-medium text-slate-800">{ev.description}</p>
                {(ev.actor_email || ev.target_email) && (
                  <p className="mt-0.5 text-xs text-slate-500">
                    {ev.actor_email && <span>Aktor: {ev.actor_email}</span>}
                    {ev.actor_email && ev.target_email && <span className="mx-1">·</span>}
                    {ev.target_email && <span>Cel: {ev.target_email}</span>}
                  </p>
                )}
                {ev.reviewed === 1 && ev.reviewed_by && (
                  <p className="mt-0.5 text-xs text-green-600">✓ Przejrzane przez {ev.reviewed_by} {ev.reviewed_at ?? ''}</p>
                )}
              </div>
              {ev.reviewed === 0 && (
                <button
                  type="button"
                  className="crm-btn-ghost !min-h-7 shrink-0 text-xs"
                  disabled={marking === ev.id}
                  onClick={() => void markReviewed(ev.id)}
                >
                  {marking === ev.id ? '…' : 'Przejrzane'}
                </button>
              )}
            </div>
          </div>
        );
        return (
          <div className="space-y-4">
            {highEvents.length > 0 && (
              <div>
                <div className="mb-2 flex items-center gap-2">
                  <div className="h-px flex-1 bg-red-200" />
                  <span className="text-xs font-bold uppercase tracking-widest text-red-600">
                    Wysokie priorytety ({highEvents.length})
                  </span>
                  <div className="h-px flex-1 bg-red-200" />
                </div>
                <div className="space-y-2">{highEvents.map(renderEvent)}</div>
              </div>
            )}
            {normalEvents.length > 0 && (
              <div>
                {highEvents.length > 0 && (
                  <div className="mb-2 flex items-center gap-2">
                    <div className="h-px flex-1 bg-slate-200" />
                    <span className="text-xs font-bold uppercase tracking-widest text-slate-400">
                      Pozostałe ({normalEvents.length})
                    </span>
                    <div className="h-px flex-1 bg-slate-200" />
                  </div>
                )}
                <div className="space-y-2">{normalEvents.map(renderEvent)}</div>
              </div>
            )}
          </div>
        );
      })()}
    </section>
  );
}
