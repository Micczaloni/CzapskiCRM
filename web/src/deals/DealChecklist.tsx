import { useEffect, useState } from 'react';
import { api } from '../api/client';
import type { ChecklistStage } from '../types';
import { Alert, Loading } from '../ui/status';
import { AnkietaModal } from './AnkietaModal';

type Props = {
  dealId: number;
  onChanged?: () => void;
  compact?: boolean;
};

export function DealChecklist({ dealId, onChanged, compact }: Props) {
  const [stages, setStages] = useState<ChecklistStage[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [ankietaOpen, setAnkietaOpen] = useState(false);

  async function load() {
    const data = await api<{ ok: boolean; stages: ChecklistStage[] }>(`/api/deals/${dealId}/checklist`);
    setStages(data.stages ?? []);
  }

  useEffect(() => {
    setLoading(true);
    void load()
      .catch((e: Error) => setError(e.message))
      .finally(() => setLoading(false));
  }, [dealId]);

  async function toggle(fieldId: string, value: boolean) {
    await api(`/api/deals/${dealId}/field`, {
      method: 'POST',
      body: JSON.stringify({ field: fieldId, value }),
    });
    await load();
    onChanged?.();
  }

  if (loading) return <Loading text="Ładowanie checklisty…" />;
  if (error) return <Alert>{error}</Alert>;
  if (stages.length === 0) {
    return <p className="p-4 text-center text-sm text-slate-400">Brak checklisty dla tego programu.</p>;
  }

  return (
    <>
      <div className={compact ? 'deal-checklist-grid !py-3' : 'deal-checklist-grid'}>
        {stages.map((st) => (
          <section
            key={st.n}
            className={`stage-section${st.complete ? ' stage-section--done' : ''}${!st.unlocked ? ' stage-section--locked stage-locked' : ''}`}
          >
            <div className="stage-section-head">
              <h3 className="stage-section-title">{st.label}</h3>
              {st.complete ? (
                <span className="stage-badge stage-badge--ok">OK</span>
              ) : !st.unlocked ? (
                <span className="stage-badge stage-badge--locked">Zablokowany</span>
              ) : null}
            </div>
            {!st.unlocked ? (
              <p className="stage-lock-hint">Najpierw ukończ poprzedni etap.</p>
            ) : null}
            <div className="space-y-1.5">
              {st.items.map((it) => (
                <label
                  key={it.fieldId}
                  className={`stage-check-row flex items-start gap-2 rounded-lg px-2 py-2 ${it.checked ? 'is-checked' : ''} ${it.isAnkieta ? 'is-ankieta-row' : ''}`}
                >
                  {it.isAnkieta ? (
                    <button
                      type="button"
                      className="crm-btn-ghost !min-h-9 !px-3 text-sm"
                      onClick={() => setAnkietaOpen(true)}
                      disabled={!st.unlocked}
                    >
                      {it.checked ? 'Ankieta ✓' : 'Wypełnij ankietę'}
                    </button>
                  ) : (
                    <input
                      type="checkbox"
                      className="mt-1"
                      checked={it.checked}
                      disabled={!st.unlocked || it.disabled}
                      onChange={(e) =>
                        void toggle(it.fieldId, e.target.checked).catch((err: Error) => setError(err.message))
                      }
                    />
                  )}
                  <span className="stage-check-label text-sm">{it.label}</span>
                </label>
              ))}
            </div>
          </section>
        ))}
      </div>
      {ankietaOpen ? (
        <AnkietaModal
          dealId={dealId}
          onClose={() => setAnkietaOpen(false)}
          onSaved={() => {
            setAnkietaOpen(false);
            void load().then(() => onChanged?.());
          }}
        />
      ) : null}
    </>
  );
}
