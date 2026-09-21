import { useEffect, type ReactNode } from 'react';
import { Navigate, Route, Routes, useLocation, useParams } from 'react-router-dom';
import { useAuth } from './auth/AuthProvider';
import { phpGatePath } from './auth/sessionGate';
import { AppShell } from './layout/AppShell';
import {
  AdminHubPage,
  AuditPage,
  BackupPage,
  BiuroPage,
  CelePage,
  ImportPage,
  LogsPage,
  MapaPage,
  MergePage,
  MontazePage,
  ProfilPage,
  ProwizjePage,
  RaportPage,
  RodoAdminPage,
  RodoConsentPage,
  FormularzePage,
  SecurityAlertsPage,
  SzablonyPage,
  UsersPage,
} from './pages/AdminPages';
import { SzablonyEmailPage, SzablonyOfertPage } from './pages/TemplatePages';
import {
  AnalyticsPage,
  ContactDetailPage,
  ContactsPage,
  ExportPage,
  KanbanPage,
  NotificationsPage,
  ProgramFormPage,
  ProgramyPage,
} from './pages/CrmPages';
import { DashboardPage } from './pages/DashboardPage';
import { CalendarPage } from './pages/CalendarPage';
import { WebhooksPage } from './pages/WebhooksPage';
import { ForecastPage } from './pages/ForecastPage';
import { MailPage } from './pages/MailPage';
import { DealsPage } from './pages/DealsPage';
import { DealRouteSwitcher } from './pages/DealRouteSwitcher';
import { leadsHomePath } from './layout/leadsHome';
import { Login2faPage } from './pages/Login2faPage';
import { LoginPage } from './pages/LoginPage';
import { RegisterPage } from './pages/RegisterPage';
import { NotFoundPage } from './pages/NotFoundPage';
import { ResetHaslaPage } from './pages/ResetHaslaPage';

function InboxLegacyRedirect() {
  const { slug = 'ai' } = useParams();
  return <Navigate to={`/deals/${slug}`} replace />;
}

function RequireAuth({ children }: { children: ReactNode }) {
  const { ready, user, gates } = useAuth();
  const loc = useLocation();
  const gate = phpGatePath(gates);
  const onGatePage = loc.pathname === '/profil' || loc.pathname === '/rodo/zgoda';

  if (!ready) {
    return (
      <p className="px-5 py-16 text-center text-sm text-slate-500 animate-fade-up" role="status">
        Ładowanie przestrzeni CRM…
      </p>
    );
  }
  if (!user) {
    if (loc.pathname === '/') return <Navigate to="/login" replace />;
    return <Navigate to="/login" replace />;
  }
  if (gate && !onGatePage) return <Navigate to={gate} replace />;
  return <>{children}</>;
}

function Forbidden({ role }: { role: string }) {
  return (
    <section className="mx-auto max-w-lg space-y-4 py-10 text-center animate-fade-up">
      <p className="crm-eyebrow">403</p>
      <h1 className="crm-display text-2xl font-bold text-hub-ink">Brak dostępu</h1>
      <p className="text-sm text-slate-600">
        Ta strona jest dostępna tylko dla roli: <strong>{role}</strong>.
      </p>
      <a className="crm-btn-primary inline-flex !min-h-11 items-center px-5" href="/">
        ← Pulpit
      </a>
    </section>
  );
}

function CoordOnly({ children }: { children: ReactNode }) {
  const { user } = useAuth();
  if (!user?.can_see_all) return <Forbidden role="koordynator / admin" />;
  return <>{children}</>;
}

function AdminOnly({ children }: { children: ReactNode }) {
  const { user } = useAuth();
  if (!user?.is_admin) return <Forbidden role="admin" />;
  return <>{children}</>;
}

function LogoutPage() {
  const { logout } = useAuth();

  useEffect(() => {
    void logout().finally(() => {
      window.location.assign('/login');
    });
  }, [logout]);

  return <p className="px-5 py-10 text-center text-sm text-slate-500">Wylogowywanie…</p>;
}

export function App() {
  return (
    <Routes>
      <Route path="/login" element={<LoginPage />} />
      <Route path="/register" element={<RegisterPage />} />
      <Route path="/wspolpraca" element={<Navigate to="/login" replace />} />
      <Route path="/login/2fa" element={<Login2faPage />} />
      <Route path="/reset-hasla" element={<ResetHaslaPage />} />
      <Route path="/logout" element={<LogoutPage />} />      <Route
        element={
          <RequireAuth>
            <AppShell />
          </RequireAuth>
        }
      >
        <Route path="/" element={<DashboardPage />} />
        <Route path="/deals" element={<Navigate to={leadsHomePath()} replace />} />
        <Route path="/deals/lista" element={<Navigate to={leadsHomePath()} replace />} />
        <Route path="/deals/:slug/lista" element={<DealsPage />} />
        <Route path="/deals/:slug" element={<DealRouteSwitcher />} />
        <Route path="/contacts" element={<ContactsPage />} />
        <Route path="/kontakty" element={<Navigate to="/contacts" replace />} />
        <Route path="/kontakty/:id" element={<ContactDetailPage />} />
        <Route path="/contacts/:id" element={<ContactDetailPage />} />
        <Route path="/notifications" element={<NotificationsPage />} />
        <Route path="/powiadomienia" element={<Navigate to="/notifications" replace />} />
        <Route path="/programy" element={<ProgramyPage />} />
        <Route path="/programy/:slug" element={<ProgramFormPage />} />
        <Route path="/kanban" element={<KanbanPage />} />
        <Route path="/kalendarz" element={<CalendarPage />} />
        <Route path="/mapa" element={<MapaPage />} />
        <Route path="/raport" element={<RaportPage />} />
        <Route path="/export" element={<ExportPage />} />
        <Route path="/analytics" element={<AnalyticsPage />} />
        <Route path="/prognoza" element={<ForecastPage />} />
        <Route path="/poczta" element={<MailPage />} />
        <Route path="/profil" element={<ProfilPage />} />
        <Route path="/rodo/zgoda" element={<RodoConsentPage />} />
        <Route
          path="/biuro"
          element={
            <CoordOnly>
              <BiuroPage />
            </CoordOnly>
          }
        />
        <Route
          path="/montaze"
          element={
            <CoordOnly>
              <MontazePage />
            </CoordOnly>
          }
        />
        <Route
          path="/prowizje"
          element={
            <CoordOnly>
              <ProwizjePage />
            </CoordOnly>
          }
        />
        <Route
          path="/import"
          element={
            <CoordOnly>
              <ImportPage />
            </CoordOnly>
          }
        />
        <Route
          path="/szablony"
          element={
            <CoordOnly>
              <SzablonyPage />
            </CoordOnly>
          }
        />
        <Route
          path="/szablony-ofert"
          element={
            <CoordOnly>
              <SzablonyOfertPage />
            </CoordOnly>
          }
        />
        <Route
          path="/szablony-email"
          element={
            <CoordOnly>
              <SzablonyEmailPage />
            </CoordOnly>
          }
        />
        <Route
          path="/merge"
          element={
            <CoordOnly>
              <MergePage />
            </CoordOnly>
          }
        />
        <Route
          path="/formularze"
          element={
            <CoordOnly>
              <FormularzePage />
            </CoordOnly>
          }
        />
        <Route path="/leady-www" element={<Navigate to="/deals/ai" replace />} />
        <Route path="/inbox/:slug" element={<InboxLegacyRedirect />} />
        <Route
          path="/uzytkownicy"
          element={
            <AdminOnly>
              <UsersPage />
            </AdminOnly>
          }
        />
        <Route
          path="/admin"
          element={
            <AdminOnly>
              <AdminHubPage />
            </AdminOnly>
          }
        />
        <Route path="/admin/users" element={<Navigate to="/uzytkownicy" replace />} />
        <Route
          path="/cele"
          element={
            <AdminOnly>
              <CelePage />
            </AdminOnly>
          }
        />
        <Route
          path="/audit"
          element={
            <AdminOnly>
              <AuditPage />
            </AdminOnly>
          }
        />
        <Route
          path="/security-alerts"
          element={
            <AdminOnly>
              <SecurityAlertsPage />
            </AdminOnly>
          }
        />
        <Route
          path="/rodo"
          element={
            <AdminOnly>
              <RodoAdminPage />
            </AdminOnly>
          }
        />
        <Route
          path="/backup"
          element={
            <AdminOnly>
              <BackupPage />
            </AdminOnly>
          }
        />
        <Route
          path="/logs"
          element={
            <AdminOnly>
              <LogsPage />
            </AdminOnly>
          }
        />
        <Route
          path="/webhooks"
          element={
            <AdminOnly>
              <WebhooksPage />
            </AdminOnly>
          }
        />
        <Route path="/admin/logs" element={<Navigate to="/logs" replace />} />
        <Route path="/admin/deale" element={<Navigate to="/biuro" replace />} />
      </Route>
      <Route path="*" element={<NotFoundPage />} />
    </Routes>
  );
}
