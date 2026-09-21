import { useEffect, useState } from 'react';
import { api } from '../api/client';
import { Alert } from '../ui/status';
import { PageHeading } from '../ui/PageHelp';

type OfferTpl = { id: number; name: string; body?: string; price?: string; power?: string; terms?: string };
type EmailTpl = { id: number; name: string; subject?: string; body?: string };

export function SzablonyOfertPage() {
  const [rows, setRows] = useState<OfferTpl[]>([]);
  const [error, setError] = useState<string | null>(null);
  async function load() {
    const r = await api<{ ok: boolean; templates: OfferTpl[] }>('/api/offer-templates');
    setRows(r.templates ?? []);
  }
  useEffect(() => {
    void load().catch((e: Error) => setError(e.message));
  }, []);
  return (
    <section className="space-y-5">
      <PageHeading
        eyebrow="Szablony"
        title="Szablony ofert"
        lead="Treść, cena, moc, warunki — wstawiasz na karcie leada (Narzędzia / oferta), nie w skrzynce WWW."
        help={{
          why: 'Żeby każda oferta PV / CP nie była pisana od zera.',
          how: 'Zapisz szablon. Na karcie leada wybierasz go i wysyłasz albo kopiujesz. To nie jest e-mail — to treść oferty.',
          who: 'Koordynator i admin edytują; handlowiec korzysta z karty leada.',
        }}
      />
      {error ? <Alert>{error}</Alert> : null}
      <form
        className="crm-card grid gap-3 p-5 sm:grid-cols-2"
        onSubmit={(e) => {
          e.preventDefault();
          const form = e.currentTarget;
          const fd = new FormData(form);
          void api('/api/offer-templates', {
            method: 'POST',
            body: JSON.stringify({
              action: 'save',
              name: fd.get('name'),
              body: fd.get('body'),
              price: fd.get('price'),
              power: fd.get('power'),
              terms: fd.get('terms'),
            }),
          }).then(() => {
            form.reset();
            return load();
          });
        }}
      >
        <input className="crm-input sm:col-span-2" name="name" required placeholder="Nazwa *" />
        <input className="crm-input" name="price" placeholder="Cena" />
        <input className="crm-input" name="power" placeholder="Moc" />
        <textarea className="crm-input sm:col-span-2" name="body" rows={5} placeholder="Treść oferty" />
        <textarea className="crm-input sm:col-span-2" name="terms" rows={3} placeholder="Warunki" />
        <button className="crm-btn-primary sm:col-span-2" type="submit">
          Zapisz
        </button>
      </form>
      <ul className="space-y-3">
        {rows.map((t) => (
          <li key={t.id} className="crm-card space-y-2 p-4">
            <div className="flex flex-wrap items-start justify-between gap-2">
              <div>
                <p className="font-semibold text-hub-ink">{t.name}</p>
                <p className="text-xs text-slate-500">
                  {[t.price, t.power].filter(Boolean).join(' · ') || 'Bez ceny / mocy'}
                </p>
              </div>
              <button
                type="button"
                className="crm-btn-ghost !min-h-9 !px-3 text-sm"
                onClick={() =>
                  void api('/api/offer-templates', { method: 'POST', body: JSON.stringify({ action: 'delete', id: t.id }) }).then(load)
                }
              >
                Usuń
              </button>
            </div>
            {t.body ? <p className="whitespace-pre-wrap text-sm text-slate-600">{t.body}</p> : null}
            {t.terms ? <p className="text-xs text-slate-500">{t.terms}</p> : null}
          </li>
        ))}
        {rows.length === 0 ? <li className="crm-card px-4 py-6 text-center text-sm text-slate-500">Brak szablonów.</li> : null}
      </ul>
    </section>
  );
}

export function SzablonyEmailPage() {
  const [rows, setRows] = useState<EmailTpl[]>([]);
  const [error, setError] = useState<string | null>(null);
  async function load() {
    const r = await api<{ ok: boolean; templates: EmailTpl[] }>('/api/email-templates');
    setRows(r.templates ?? []);
  }
  useEffect(() => {
    void load().catch((e: Error) => setError(e.message));
  }, []);
  return (
    <section className="space-y-5">
      <PageHeading
        eyebrow="Szablony"
        title="Szablony e-mail"
        lead="Gotowe maile do wysłania z karty leada. Zapisują się w historii. W skrzynce WWW nadal używasz szablonów odpowiedzi (otwierają Twoją pocztę)."
        help={{
          why: 'Oficjalna wiadomość z CRM, nie z prywatnej skrzynki handlowca.',
          how: 'Nazwa, temat, treść. Możesz wstawić imię klienta, numer leada, nazwę programu. Na karcie leada: wyślij szablon. Jeśli wysyłka z CRM nie jest skonfigurowana — mail nie wyjdzie.',
          who: 'Koordynator i admin tworzą; handlowiec wysyła z karty (nie ze skrzynki WWW).',
        }}
      />
      {error ? <Alert>{error}</Alert> : null}
      <form
        className="crm-card space-y-4 p-5"
        onSubmit={(e) => {
          e.preventDefault();
          const form = e.currentTarget;
          const fd = new FormData(form);
          void api('/api/email-templates', {
            method: 'POST',
            body: JSON.stringify({
              action: 'create',
              name: fd.get('name'),
              subject: fd.get('subject'),
              body: fd.get('body'),
            }),
          }).then(() => {
            form.reset();
            return load();
          });
        }}
      >
        <input className="crm-input" name="name" required placeholder="Nazwa *" />
        <input className="crm-input" name="subject" placeholder="Temat" />
        <textarea className="crm-input" name="body" rows={6} placeholder="Treść" />
        <button className="crm-btn-primary" type="submit">
          Dodaj
        </button>
      </form>
      <ul className="space-y-3">
        {rows.map((t) => (
          <li key={t.id} className="crm-card space-y-2 p-4">
            <div className="flex flex-wrap items-start justify-between gap-2">
              <div>
                <p className="font-semibold text-hub-ink">{t.name}</p>
                {t.subject ? <p className="text-xs text-slate-500">{t.subject}</p> : null}
              </div>
              <button
                type="button"
                className="crm-btn-ghost !min-h-9 !px-3 text-sm"
                onClick={() =>
                  void api('/api/email-templates', { method: 'POST', body: JSON.stringify({ action: 'delete', id: t.id }) }).then(load)
                }
              >
                Usuń
              </button>
            </div>
            {t.body ? <p className="whitespace-pre-wrap text-sm text-slate-600">{t.body}</p> : null}
          </li>
        ))}
        {rows.length === 0 ? <li className="crm-card px-4 py-6 text-center text-sm text-slate-500">Brak szablonów.</li> : null}
      </ul>
    </section>
  );
}
