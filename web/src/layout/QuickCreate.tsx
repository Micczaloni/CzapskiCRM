import { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { leadsHomePath } from './leadsHome';

const ITEMS = [
  {
    to: '/programy',
    titleKey: 'quickCreate.lead',
    hintKey: 'quickCreate.leadHint',
  },
  {
    to: '/contacts',
    titleKey: 'quickCreate.contact',
    hintKey: 'quickCreate.contactHint',
  },
  {
    to: '/kalendarz',
    titleKey: 'quickCreate.task',
    hintKey: 'quickCreate.taskHint',
  },
  {
    to: '/kanban',
    titleKey: 'quickCreate.pipeline',
    hintKey: 'quickCreate.pipelineHint',
  },
] as const;

export function QuickCreate() {
  const { t } = useTranslation();
  const [open, setOpen] = useState(false);
  const rootRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (!open) return;
    const onPointer = (e: MouseEvent) => {
      if (!rootRef.current?.contains(e.target as Node)) setOpen(false);
    };
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') setOpen(false);
      if ((e.key === 'c' || e.key === 'C') && (e.metaKey || e.ctrlKey) && e.shiftKey) {
        e.preventDefault();
        setOpen(true);
      }
    };
    document.addEventListener('mousedown', onPointer);
    window.addEventListener('keydown', onKey);
    return () => {
      document.removeEventListener('mousedown', onPointer);
      window.removeEventListener('keydown', onKey);
    };
  }, [open]);

  useEffect(() => {
    const onHotkey = (e: KeyboardEvent) => {
      if ((e.key === 'c' || e.key === 'C') && (e.metaKey || e.ctrlKey) && e.shiftKey) {
        e.preventDefault();
        setOpen(true);
      }
    };
    window.addEventListener('keydown', onHotkey);
    return () => window.removeEventListener('keydown', onHotkey);
  }, []);

  return (
    <div className="v2-quick" ref={rootRef}>
      <button
        type="button"
        className="v2-quick-btn"
        aria-expanded={open}
        aria-haspopup="menu"
        onClick={() => setOpen((v) => !v)}
      >
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.4" aria-hidden="true">
          <path d="M12 4.5v15m7.5-7.5h-15" strokeLinecap="round" />
        </svg>
        {t('quickCreate.label')}
      </button>
      {open ? (
        <div className="v2-quick-menu" role="menu" aria-label={t('quickCreate.label')}>
          {ITEMS.map((item) => (
            <Link key={item.to} to={item.to} role="menuitem" onClick={() => setOpen(false)}>
              <span>
                <strong>{t(item.titleKey)}</strong>
                <span>{t(item.hintKey)}</span>
              </span>
            </Link>
          ))}
          <Link to={leadsHomePath()} role="menuitem" onClick={() => setOpen(false)}>
            <span>
              <strong>{t('quickCreate.inbox')}</strong>
              <span>{t('quickCreate.inboxHint')}</span>
            </span>
          </Link>
        </div>
      ) : null}
    </div>
  );
}
