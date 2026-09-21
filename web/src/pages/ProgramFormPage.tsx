import { FormEvent, useEffect, useMemo, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { api, ApiError } from '../api/client';
import { Alert, Loading } from '../ui/status';
import { PageHeading } from '../ui/PageHelp';

type FormItem = { value: string; label: string };
type FormField = {
  name: string;
  label: string;
  type: string;
  required?: boolean;
  multiple?: boolean;
  layout?: string;
  items?: FormItem[];
};
type FormSchema = {
  slug: string;
  title?: string;
  buttonCaption?: string;
  fields: FormField[];
};
type DupRow = { id?: number; deal_id?: number; title?: string; pipeline?: string | null; match?: string };

const AUTO_PARTNER_KEYS = new Set(['UF_CRM_1762166239', 'UF_CRM_1762166257', 'UF_CRM_PARTNER_EMAIL']);

function storageKey(name: string): string | null {
  if (name === '' || name.startsWith('section_') || name.startsWith('CONTACT_')) return null;
  if (name.startsWith('DEAL_')) return name.slice(5);
  if (name.startsWith('UF_')) return name;
  return null;
}

function isAutoPartnerField(name: string): boolean {
  const key = storageKey(name);
  return key !== null && AUTO_PARTNER_KEYS.has(key);
}

function isTextarea(field: FormField): boolean {
  if (field.type !== 'string') return false;
  return /informacje|opis|uwagi|notatk|komentarz|dokładka|szczegóły|szczegoly|brief|notes|need|topic/iu.test(field.label);
}

function formToPayload(form: HTMLFormElement): Record<string, unknown> {
  const fd = new FormData(form);
  const out: Record<string, unknown> = {};
  for (const key of new Set(fd.keys())) {
    const all = fd.getAll(key).map(String).filter((v) => v !== '');
    out[key] = all.length > 1 ? all : (all[0] ?? '');
  }
  return out;
}

const CLIENT_TYPE_FIELD = 'DEAL_UF_CRM_1762167733';
const CLIENT_TYPE_PRIVATE = '179';
const CLIENT_TYPE_COMPANY = '181';
const PESEL_FIELD = 'DEAL_UF_CRM_DEAL_1763562597019';
const COMPANY_NAME_FIELD = 'DEAL_UF_CRM_1762165567';
const COMPANY_NIP_FIELD = 'DEAL_UF_CRM_1762165608';

function effectiveRequired(field: FormField, clientType: string): boolean {
  const base = !!field.required;
  if (clientType === '') return base;
  if (field.name === PESEL_FIELD) return clientType === CLIENT_TYPE_PRIVATE;
  if (field.name === COMPANY_NAME_FIELD || field.name === COMPANY_NIP_FIELD) {
    return clientType === CLIENT_TYPE_COMPANY;
  }
  return base;
}

function FieldControl({
  field,
  error,
  required,
  onClientTypeChange,
}: {
  field: FormField;
  error?: string;
  required: boolean;
  onClientTypeChange?: (v: string) => void;
}) {
  const id = `pf-${field.name}`;
  const items = field.items ?? [];
  const mark = required ? ' *' : '';
  const errClass = error ? ' ring-2 ring-red-300' : '';

  if (field.type === 'radio') {
    return (
      <fieldset className="space-y-2">
        <legend className="text-sm font-medium text-slate-700">
          {field.label}
          {mark}
        </legend>
        <div className="flex flex-col gap-1.5">
          {items.map((it) => (
            <label key={it.value} className="flex items-start gap-2 text-sm text-slate-700">
              <input
                className="mt-0.5"
                type="radio"
                name={field.name}
                value={it.value}
                required={required}
                onChange={() => onClientTypeChange?.(it.value)}
              />
              <span>{it.label}</span>
            </label>
          ))}
        </div>
        {error ? <p className="text-sm text-red-600">{error}</p> : null}
      </fieldset>
    );
  }

  if (items.length > 0) {
    return (
      <label className="block text-sm" htmlFor={id}>
        <span className="mb-1.5 block font-medium text-slate-700">
          {field.label}
          {mark}
        </span>
        <select id={id} name={field.name} required={required} className={`crm-input !min-h-11${errClass}`} defaultValue="">
          <option value="" disabled>
            —
          </option>
          {items.map((it) => (
            <option key={it.value} value={it.value}>
              {it.label}
            </option>
          ))}
        </select>
        {error ? <p className="mt-1 text-sm text-red-600">{error}</p> : null}
      </label>
    );
  }

  const inputType =
    field.type === 'email' ? 'email' : field.type === 'phone' ? 'tel' : field.type === 'name' ? 'text' : 'text';

  if (isTextarea(field)) {
    return (
      <label className="block text-sm" htmlFor={id}>
        <span className="mb-1.5 block font-medium text-slate-700">
          {field.label}
          {mark}
        </span>
        <textarea id={id} name={field.name} required={required} rows={4} className={`crm-input${errClass}`} />
        {error ? <p className="mt-1 text-sm text-red-600">{error}</p> : null}
      </label>
    );
  }

  return (
    <label className="block text-sm" htmlFor={id}>
      <span className="mb-1.5 block font-medium text-slate-700">
        {field.label}
        {mark}
      </span>
      <input
        id={id}
        name={field.name}
        type={inputType}
        required={required}
        className={`crm-input !min-h-11${errClass}`}
        onChange={
          field.name === CLIENT_TYPE_FIELD
            ? (e) => onClientTypeChange?.(e.target.value)
            : undefined
        }
      />
      {error ? <p className="mt-1 text-sm text-red-600">{error}</p> : null}
    </label>
  );
}

export function ProgramFormPage() {
  const { t } = useTranslation();
  const { slug = '' } = useParams();
  const navigate = useNavigate();
  const [schema, setSchema] = useState<FormSchema | null>(null);
  const [title, setTitle] = useState(slug);
  const [error, setError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [dups, setDups] = useState<DupRow[]>([]);
  const [busy, setBusy] = useState(false);
  const [loading, setLoading] = useState(true);
  const [forceDup, setForceDup] = useState(false);
  const [clientType, setClientType] = useState('');

  useEffect(() => {
    setLoading(true);
    setError(null);
    setFieldErrors({});
    setDups([]);
    setForceDup(false);
    setClientType('');
    void api<{ ok: boolean; pipeline?: { label?: string; canCreate?: boolean }; schema: FormSchema | null }>(
      `/api/programy/${encodeURIComponent(slug)}`
    )
      .then((r) => {
        setTitle(r.pipeline?.label || r.schema?.title || slug);
        setSchema(r.schema);
        if (!r.schema) setError(t('programForm.noSchema'));
      })
      .catch((e: Error) => setError(e.message))
      .finally(() => setLoading(false));
  }, [slug, t]);

  const sections = useMemo(() => {
    const fields = schema?.fields ?? [];
    const groups: { heading: string; fields: FormField[] }[] = [];
    let current: { heading: string; fields: FormField[] } = { heading: '', fields: [] };
    for (const field of fields) {
      if (field.type === 'layout') {
        if (current.fields.length > 0 || current.heading) groups.push(current);
        current = { heading: field.label, fields: [] };
        continue;
      }
      if (isAutoPartnerField(field.name)) continue;
      current.fields.push(field);
    }
    if (current.fields.length > 0 || current.heading) groups.push(current);
    return groups;
  }, [schema]);

  async function onSubmit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault();
    setError(null);
    setFieldErrors({});
    setBusy(true);
    const payload = formToPayload(e.currentTarget);
    if (forceDup) payload.force_duplicate = 1;
    try {
      const r = await api<{ ok: boolean; id: number; pipeline: string }>(`/api/programy/${encodeURIComponent(slug)}`, {
        method: 'POST',
        body: JSON.stringify(payload),
      });
      navigate(`/deals/${r.pipeline || slug}?deal=${r.id}&created=1`);
    } catch (err) {
      setBusy(false);
      if (err instanceof ApiError && err.status === 409) {
        const list = Array.isArray(err.payload.duplicates) ? (err.payload.duplicates as DupRow[]) : [];
        setDups(list);
        setError(t('programForm.dupWarn'));
        return;
      }
      if (err instanceof ApiError && err.payload.fieldErrors && typeof err.payload.fieldErrors === 'object') {
        setFieldErrors(err.payload.fieldErrors as Record<string, string>);
      }
      setError(err instanceof Error ? err.message : 'Error');
    }
  }

  const coordinatorProgram = slug === 'czyste-powietrze' || slug === 'bse';
  const leadText = coordinatorProgram ? t('programForm.leadCoordinator') : t('programForm.leadPartner');

  if (loading) return <Loading />;

  return (
    <section className="mx-auto max-w-3xl space-y-5">
      <PageHeading
        eyebrow={t('programForm.eyebrow')}
        title={title}
        lead={leadText}
        help={{
          why: t('programForm.helpWhy'),
          how: coordinatorProgram ? t('programForm.helpHowCoord') : t('programForm.helpHow'),
        }}
      />
      {error ? <Alert>{error}</Alert> : null}
      {dups.length > 0 ? (
        <div className="crm-card space-y-2 p-4">
          <p className="text-sm font-semibold text-hub-ink">{t('programForm.duplicatesTitle')}</p>
          <ul className="space-y-1 text-sm">
            {dups.map((d) => {
              const id = d.deal_id || d.id || 0;
              return (
                <li key={id}>
                  <Link className="font-semibold text-hub underline" to={`/deals/${d.pipeline || slug}?deal=${id}`}>
                    #{id} {d.title || ''}
                  </Link>
                  {d.match ? <span className="text-slate-500"> · {d.match}</span> : null}
                </li>
              );
            })}
          </ul>
          <label className="flex items-center gap-2 text-sm text-slate-700">
            <input type="checkbox" checked={forceDup} onChange={(e) => setForceDup(e.target.checked)} />
            {t('programForm.forceDup')}
          </label>
        </div>
      ) : null}
      {schema ? (
        <form className="space-y-5" onSubmit={(e) => void onSubmit(e)}>
          {sections.map((sec, i) => (
            <div key={`${sec.heading}-${i}`} className="crm-card space-y-4 p-5 sm:p-6">
              {sec.heading ? <h2 className="text-sm font-semibold uppercase tracking-wide text-slate-400">{sec.heading}</h2> : null}
              {sec.fields.map((field) => (
                <FieldControl
                  key={field.name}
                  field={field}
                  error={fieldErrors[field.name]}
                  required={effectiveRequired(field, clientType)}
                  onClientTypeChange={setClientType}
                />
              ))}
            </div>
          ))}
          <button className="crm-btn-primary !min-h-12 w-full text-base" type="submit" disabled={busy}>
            {busy ? t('programForm.creating') : t('programForm.submit')}
          </button>
        </form>
      ) : null}
      <Link to={`/deals/${slug}`} className="inline-block text-sm text-hub underline">
        {t('programForm.backToList')}
      </Link>
    </section>
  );
}
