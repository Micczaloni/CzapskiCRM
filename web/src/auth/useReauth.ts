/**
 * Hook zarządzający re-autentykacją (potwierdzenie hasłem) przed operacjami
 * wysokiego ryzyka: eksport, anonimizacja, usunięcie, zmiana roli, backup restore.
 *
 * Użycie:
 *   const confirmReauth = useReauthConfirm();
 *   const ok = await confirmReauth('bulk_export', 'Podaj hasło…');
 *   if (!ok) return;
 */

import { useCallback, useRef, useState } from 'react';
import { api } from '../api/client';

export type ReauthState = {
  /** action — identyfikator z ReauthGuard::highRiskOps (backend). */
  confirm: (action: string, prompt?: string) => Promise<boolean>;
  dialogState: ReauthDialogState | null;
  onSubmit: (password: string) => Promise<void>;
  onCancel: () => void;
};

export type ReauthDialogState = {
  prompt: string;
  loading: boolean;
  error: string | null;
};

export function useReauth(): ReauthState {
  const [dialogState, setDialogState] = useState<ReauthDialogState | null>(null);
  const pendingRef = useRef<{
    resolve: (ok: boolean) => void;
    action: string;
  } | null>(null);

  const confirm = useCallback((action: string, prompt?: string): Promise<boolean> => {
    const act = action.trim();
    if (act === '' || act === '*') {
      return Promise.resolve(false);
    }
    return new Promise<boolean>((resolve) => {
      pendingRef.current = { resolve, action: act };
      setDialogState({
        prompt: prompt ?? 'Podaj hasło, którym logujesz się do CRM.',
        loading: false,
        error: null,
      });
    });
  }, []);

  const onSubmit = useCallback(async (password: string) => {
    const pending = pendingRef.current;
    if (!pending) return;
    setDialogState((s) => (s ? { ...s, loading: true, error: null } : s));
    try {
      await api('/api/reauth', {
        method: 'POST',
        body: JSON.stringify({ password, action: pending.action }),
      });
      setDialogState(null);
      pending.resolve(true);
      pendingRef.current = null;
    } catch (e: unknown) {
      const msg = e instanceof Error ? e.message : 'Błędne hasło lub błąd serwera';
      setDialogState((s) => (s ? { ...s, loading: false, error: msg } : s));
    }
  }, []);

  const onCancel = useCallback(() => {
    setDialogState(null);
    pendingRef.current?.resolve(false);
    pendingRef.current = null;
  }, []);

  return { confirm, dialogState, onSubmit, onCancel };
}
