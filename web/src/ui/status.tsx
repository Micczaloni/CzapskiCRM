import type { ReactNode } from 'react';

export function Alert({ children }: { children: ReactNode }) {
  return (
    <p className="crm-alert crm-alert--error" role="alert">
      <span className="crm-alert-icon" aria-hidden="true">
        !
      </span>
      <span>{children}</span>
    </p>
  );
}

export function OkMsg({ children }: { children: ReactNode }) {
  return (
    <p className="crm-alert crm-alert--ok" role="status">
      <span className="crm-alert-icon" aria-hidden="true">
        ✓
      </span>
      <span>{children}</span>
    </p>
  );
}

export function Loading({ text = 'Ładowanie…' }: { text?: string }) {
  return (
    <div className="crm-loading" role="status" aria-live="polite">
      <div className="crm-loading-spinner" aria-hidden="true" />
      <p className="crm-loading-text">{text}</p>
    </div>
  );
}
