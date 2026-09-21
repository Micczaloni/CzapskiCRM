import { useEffect, useRef } from 'react';
import { createPortal } from 'react-dom';
import { useBodyScrollLock } from './useBodyScrollLock';

type Props = {
  open: boolean;
  title: string;
  description?: string;
  confirmLabel?: string;
  cancelLabel?: string;
  danger?: boolean;
  onConfirm: () => void;
  onCancel: () => void;
};

export function ConfirmDialog({
  open,
  title,
  description,
  confirmLabel = 'Potwierdź',
  cancelLabel = 'Anuluj',
  danger = false,
  onConfirm,
  onCancel,
}: Props) {
  const confirmRef = useRef<HTMLButtonElement>(null);
  useBodyScrollLock(open);

  useEffect(() => {
    if (!open) return;
    const t = window.setTimeout(() => confirmRef.current?.focus(), 40);
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onCancel();
    };
    window.addEventListener('keydown', onKey);
    return () => {
      window.clearTimeout(t);
      window.removeEventListener('keydown', onKey);
    };
  }, [open, onCancel]);

  if (!open) return null;

  return createPortal(
    <div
      className="crm-confirm-overlay fixed inset-0 z-[9999] flex items-center justify-center p-4"
      role="dialog"
      aria-modal="true"
      aria-labelledby="crm-confirm-title"
    >
      <div className="fixed inset-0 bg-slate-900/50 backdrop-blur-sm" aria-hidden="true" onClick={onCancel} />
      <div className="crm-confirm-dialog relative z-10 w-full max-w-md overflow-hidden rounded-2xl border border-slate-200 p-6 shadow-2xl">
        <div className="crm-popup-accent" aria-hidden="true" />
        <h2 id="crm-confirm-title" className="text-base font-bold text-hub-ink">
          {title}
        </h2>
        {description ? <p className="mt-2 text-sm leading-relaxed text-slate-600">{description}</p> : null}
        <div className="mt-5 flex justify-end gap-2">
          <button type="button" className="crm-btn-ghost !min-h-10 !px-4 text-sm" onClick={onCancel}>
            {cancelLabel}
          </button>
          <button
            ref={confirmRef}
            type="button"
            className={
              danger
                ? 'crm-btn-primary !min-h-10 !px-4 text-sm !bg-red-600 hover:!bg-red-700'
                : 'crm-btn-primary !min-h-10 !px-4 text-sm'
            }
            onClick={onConfirm}
          >
            {confirmLabel}
          </button>
        </div>
      </div>
    </div>,
    document.body,
  );
}
