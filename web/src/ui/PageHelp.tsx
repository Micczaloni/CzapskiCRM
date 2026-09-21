import { useEffect, useId, useRef, useState, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { useTranslation } from 'react-i18next';

type HelpBits = {
  why?: string;
  how?: string;
  who?: string;
};

type PageHelpProps = HelpBits & {
  className?: string;
};

export function PageHelp({ why, how, who, className }: PageHelpProps) {
  const { t } = useTranslation();
  const [open, setOpen] = useState(false);
  const btnRef = useRef<HTMLButtonElement>(null);
  const panelRef = useRef<HTMLDivElement>(null);
  const panelId = useId();
  const [pos, setPos] = useState<{ top: number; left: number } | null>(null);

  useEffect(() => {
    if (!open) return;
    const place = () => {
      const btn = btnRef.current;
      if (!btn) return;
      const r = btn.getBoundingClientRect();
      const width = Math.min(352, window.innerWidth - 32);
      let left = r.left;
      if (left + width > window.innerWidth - 16) left = window.innerWidth - 16 - width;
      if (left < 16) left = 16;
      let top = r.bottom + 8;
      const approxH = 160;
      if (top + approxH > window.innerHeight - 16) top = Math.max(16, r.top - approxH - 8);
      setPos({ top, left });
    };
    place();
    const onDoc = (e: MouseEvent) => {
      const target = e.target as Node;
      if (btnRef.current?.contains(target) || panelRef.current?.contains(target)) return;
      setOpen(false);
    };
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') setOpen(false);
    };
    window.addEventListener('resize', place);
    window.addEventListener('scroll', place, true);
    document.addEventListener('mousedown', onDoc);
    window.addEventListener('keydown', onKey);
    return () => {
      window.removeEventListener('resize', place);
      window.removeEventListener('scroll', place, true);
      document.removeEventListener('mousedown', onDoc);
      window.removeEventListener('keydown', onKey);
    };
  }, [open]);

  if (!why && !how && !who) return null;

  return (
    <span className={`page-help ${className || ''}`.trim()}>
      <button
        ref={btnRef}
        type="button"
        className="page-help-btn"
        aria-expanded={open}
        aria-controls={panelId}
        aria-label={t('help.aria')}
        onClick={() => setOpen((v) => !v)}
      >
        i
      </button>
      {open && pos
        ? createPortal(
            <div
              ref={panelRef}
              id={panelId}
              role="note"
              className="page-help-panel"
              style={{ position: 'fixed', top: pos.top, left: pos.left, zIndex: 10000 }}
            >
              {why ? (
                <p>
                  <strong>{t('help.why')}</strong> {why}
                </p>
              ) : null}
              {how ? (
                <p>
                  <strong>{t('help.how')}</strong> {how}
                </p>
              ) : null}
              {who ? (
                <p>
                  <strong>{t('help.who')}</strong> {who}
                </p>
              ) : null}
            </div>,
            document.body,
          )
        : null}
    </span>
  );
}

type PageHeadingProps = {
  eyebrow?: string;
  title: ReactNode;
  lead?: ReactNode;
  help?: HelpBits;
  actions?: ReactNode;
  children?: ReactNode;
};

export function PageHeading({ eyebrow, title, lead, help, actions, children }: PageHeadingProps) {
  return (
    <div className="crm-page-heading">
      {eyebrow ? <p className="crm-eyebrow">{eyebrow}</p> : null}
      <div className="mt-1 flex flex-wrap items-start justify-between gap-3">
        <h1 className="flex flex-wrap items-center gap-2 text-2xl font-bold tracking-tight text-hub-ink">
          <span>{title}</span>
          {help ? <PageHelp {...help} /> : null}
        </h1>
        {actions ? <div className="flex flex-wrap items-center gap-2">{actions}</div> : null}
      </div>
      {lead ? <p className="mt-1.5 max-w-2xl text-sm leading-relaxed text-slate-500">{lead}</p> : null}
      {children}
    </div>
  );
}
