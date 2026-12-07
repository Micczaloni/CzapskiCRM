import { useEffect, useState } from 'react';
import { api } from '../api/client';
import { Alert, Loading } from '../ui/status';
import { PageHeading } from '../ui/PageHelp';
import { Select } from '../ui/Select';

type ForecastData = {
  month: string;
  program: string;
  open_count: number;
  won_count: number;
  pipeline_value: number;
  weighted_forecast: number;
  won_value: number;
  goal_won: number | null;
  goal_leads: number | null;
  coverage_pct: number | null;
  by_stage: { stage: string; count: number; value: number; weighted: number; weight: number }[];
  by_partner: { email: string; open: number; weighted: number; won: number }[];
  top_deals: { id: number; title: string; stage: string; value: number; weighted: number; weight: number }[];
};

function pln(n: number): string {
  return n.toLocaleString('pl-PL', { style: 'currency', currency: 'PLN', maximumFractionDigits: 0 });
}

const PL_MONTHS = ['styczeń', 'luty', 'marzec', 'kwiecień', 'maj', 'czerwiec', 'lipiec', 'sierpień', 'wrzesień', 'październik', 'listopad', 'grudzień'];

/** '2026-12' → 'grudzień 2026' */
function monthLabel(ym: string): string {
  const m = /^(\d{4})-(\d{2})$/.exec(ym);
  if (!m) return ym;
  return `${PL_MONTHS[Number(m[2]) - 1] ?? m[2]} ${m[1]}`;
}

export function ForecastPage() {
  const [program, setProgram] = useState('all');
  const [data, setData] = useState<ForecastData | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    setLoading(true);
    void api<{ ok: boolean; data: ForecastData }>(`/api/forecast?program=${encodeURIComponent(program)}`)
      .then((r) => setData(r.data))
      .catch((e: Error) => setError(e.message))
      .finally(() => setLoading(false));
  }, [program]);

  return (
    <section className="space-y-5 sm:space-y-6">
      <PageHeading
        eyebrow="Analityka"
        title="Prognoza sprzedaży"
        lead="Ile realnie „warty” jest otwarty lejek: etap × kwota oferty. Porównanie z celem miesiąca."
        help={{
          why: 'Żeby biuro widziało nie tylko liczbę leadów, ale realistyczną prognozę.',
          how: 'Kwota z pola szansy / ceny oferty. Im dalej w procesie, tym wyższa waga (Nowe ~15%, wygrane 100%). Cel ustawiasz w Cele sprzedaży.',
        }}
        actions={
          <Select className="crm-input sm:w-auto" value={program} onChange={(e) => setProgram(e.target.value)}>
            <option value="all">Wszystkie programy</option>
            <option value="consulting">Doradztwo</option>
            <option value="workshops">Szkolenia</option>
          </Select>
        }
      />
      {error ? <Alert>{error}</Alert> : null}
      {loading || !data ? (
        <Loading />
      ) : (
        <>
          <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <div className="crm-card p-4">
              <p className="text-xs font-semibold uppercase tracking-wide text-slate-500">Prognoza (ważona)</p>
              <p className="mt-1 text-2xl font-bold text-hub-ink">{pln(data.weighted_forecast)}</p>
            </div>
            <div className="crm-card p-4">
              <p className="text-xs font-semibold uppercase tracking-wide text-slate-500">Suma w lejku</p>
              <p className="mt-1 text-2xl font-bold text-hub-ink">{pln(data.pipeline_value)}</p>
              <p className="text-xs text-slate-500">{`${data.open_count} otwartych`}</p>
            </div>
            <div className="crm-card p-4">
              <p className="text-xs font-semibold uppercase tracking-wide text-slate-500">Wygrane — {monthLabel(data.month)}</p>
              <p className="mt-1 text-2xl font-bold text-hub-ink">{data.won_count}</p>
              <p className="text-xs text-slate-500">{pln(data.won_value)}</p>
            </div>
            <div className="crm-card p-4">
              <p className="text-xs font-semibold uppercase tracking-wide text-slate-500">Cel wygranych</p>
              <p className="mt-1 text-2xl font-bold text-hub-ink">
                {data.goal_won != null ? `${data.coverage_pct ?? 0}%` : '—'}
              </p>
              <p className="text-xs text-slate-500">
                {data.goal_won != null ? `${data.won_count} / ${data.goal_won}` : 'Ustaw w Cele sprzedaży'}
              </p>
            </div>
          </div>

          <div className="grid gap-4 lg:grid-cols-2">
            <div className="crm-card overflow-hidden">
              <h2 className="border-b border-slate-100 px-4 py-3 text-sm font-semibold text-hub-ink">Według etapu</h2>
              <ul className="divide-y divide-slate-50">
                {data.by_stage.length === 0 ? (
                  <li className="px-4 py-3 text-sm text-slate-500">Brak otwartych z kwotą</li>
                ) : (
                  data.by_stage.map((s) => (
                    <li key={s.stage} className="flex items-center justify-between gap-3 px-4 py-2.5 text-sm">
                      <span className="min-w-0 truncate font-medium text-slate-800">
                        {s.stage} <span className="text-slate-400">×{s.count}</span>
                      </span>
                      <span className="shrink-0 tabular-nums text-hub-dark">{pln(s.weighted)}</span>
                    </li>
                  ))
                )}
              </ul>
            </div>
            <div className="crm-card overflow-hidden">
              <h2 className="border-b border-slate-100 px-4 py-3 text-sm font-semibold text-hub-ink">Handlowcy</h2>
              <ul className="divide-y divide-slate-50">
                {data.by_partner.slice(0, 12).map((p) => (
                  <li key={p.email} className="flex items-center justify-between gap-3 px-4 py-2.5 text-sm">
                    <span className="min-w-0 truncate text-slate-800">{p.email}</span>
                    <span className="shrink-0 text-xs text-slate-500">
                      {`otwarte: ${p.open} · wygrane: ${p.won} · ${pln(p.weighted)}`}
                    </span>
                  </li>
                ))}
              </ul>
            </div>
          </div>

          <div className="crm-card overflow-hidden">
            <h2 className="border-b border-slate-100 px-4 py-3 text-sm font-semibold text-hub-ink">Największe szanse</h2>
            <ul className="divide-y divide-slate-50">
              {data.top_deals.map((d) => (
                <li key={d.id} className="flex flex-col gap-0.5 px-4 py-2.5 sm:flex-row sm:items-center sm:justify-between">
                  <div className="min-w-0">
                    <p className="truncate text-sm font-medium text-hub-ink">
                      #{d.id} {d.title}
                    </p>
                    <p className="text-xs text-slate-500">
                      {`${d.stage} · waga ${(d.weight * 100).toFixed(0)}%`}
                    </p>
                  </div>
                  <p className="text-sm font-semibold tabular-nums text-hub-dark">
                    {pln(d.weighted)} <span className="font-normal text-slate-400">/ {pln(d.value)}</span>
                  </p>
                </li>
              ))}
            </ul>
          </div>
        </>
      )}
    </section>
  );
}
