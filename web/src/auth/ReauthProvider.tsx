/**
 * ReauthProvider — dostarcza globalny hook useReauthConfirm().
 * Wyrenderuj raz w drzewie (w AppShell lub App).
 *
 *   const ok = await confirm('Eksportować wszystkie dane?');
 *   if (!ok) return;
 */
import { createContext, useContext, type ReactNode } from 'react';
import { useReauth, type ReauthState } from './useReauth';
import { ReauthDialog } from './ReauthDialog';

const ReauthContext = createContext<ReauthState | null>(null);

export function ReauthProvider({ children }: { children: ReactNode }) {
  const reauth = useReauth();
  return (
    <ReauthContext.Provider value={reauth}>
      {children}
      <ReauthDialog reauth={reauth} />
    </ReauthContext.Provider>
  );
}

/** Użyj w dowolnym miejscu aplikacji do wymagania re-autentykacji (action = identyfikator z backendu). */
export function useReauthConfirm(): (action: string, prompt?: string) => Promise<boolean> {
  const ctx = useContext(ReauthContext);
  if (!ctx) throw new Error('useReauthConfirm: brak ReauthProvider w drzewie');
  return ctx.confirm;
}
