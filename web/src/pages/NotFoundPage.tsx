import { Link } from 'react-router-dom';
import { useAuth } from '../auth/AuthProvider';
import { useRegistrationOpen } from '../auth/useRegistrationOpen';
import { PublicChrome } from '../layout/PublicChrome';
import '../auth/auth-hero.css';

export function NotFoundPage() {
  const { user, ready } = useAuth();
  const loggedIn = ready && !!user;
  const registrationOpen = useRegistrationOpen();

  return (
    <PublicChrome immersive>
      <div className="auth-stage-immersive animate-fade-up">
        <div className="auth-stage-immersive__copy">
          <p className="crm-eyebrow">404</p>
          <h1>Nie znaleziono</h1>
          <p>Ta ścieżka nie istnieje w CzapskiCRM. Wróć do pulpitu albo zaloguj się ponownie.</p>
        </div>
        <div className="auth-stage-immersive__panel animate-fade-up-delay">
          <div className="crm-card p-6 sm:p-8 space-y-3 text-center">
            {loggedIn ? (
              <>
                <Link to="/" className="crm-btn-primary inline-flex !min-h-11 w-full items-center justify-center">
                  Pulpit
                </Link>
                <Link to="/deals/consulting" className="crm-btn-ghost inline-flex !min-h-11 w-full items-center justify-center">
                  Skrzynka leadów
                </Link>
              </>
            ) : (
              <>
                <Link to="/login" className="crm-btn-primary inline-flex !min-h-11 w-full items-center justify-center">
                  Logowanie
                </Link>
                {registrationOpen ? (
                  <Link to="/register" className="crm-btn-ghost inline-flex !min-h-11 w-full items-center justify-center">
                    Załóż konto
                  </Link>
                ) : null}
              </>
            )}
          </div>
        </div>
      </div>
    </PublicChrome>
  );
}
