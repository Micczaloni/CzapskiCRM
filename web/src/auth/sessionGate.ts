import type { SessionGates } from '../types';

export function phpGatePath(gates: SessionGates | null | undefined): string | null {
  if (!gates) return null;
  if (gates.must_change_password) return '/profil?force=1';
  if (gates.rodo_consent_required) return '/rodo/zgoda';
  if (gates.totp_required) return '/profil?setup2fa=1';
  return null;
}

