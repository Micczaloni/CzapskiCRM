type Json = Record<string, unknown>;

let csrfToken = '';
let onUnauthorized: (() => void) | null = null;

export function getCsrf(): string {
  return csrfToken;
}

export function setCsrf(token: string | undefined | null): void {
  csrfToken = token ?? '';
}

export function setUnauthorizedHandler(handler: (() => void) | null): void {
  onUnauthorized = handler;
}

export class ApiError extends Error {
  status: number;
  payload: Json;
  code: string;

  constructor(message: string, status: number, payload: Json) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.payload = payload;
    this.code = typeof payload.error === 'string' ? payload.error : '';
  }
}

const CODE_MESSAGES: Record<string, string> = {
  unauthorized: 'Sesja wygasła. Zaloguj się ponownie.',
  csrf_invalid: 'Sesja wygasła. Odśwież stronę i spróbuj ponownie.',
  origin_denied: 'Żądanie odrzucone (origin).',
  referer_denied: 'Żądanie odrzucone (referer).',
  origin_required: 'Brak nagłówka Origin.',
  export_token_required: 'Token pobrania wygasł. Odśwież stronę i spróbuj ponownie.',
  export_token_invalid: 'Nieprawidłowy token pobrania. Wygeneruj nowy link.',
  forbidden: 'Brak dostępu.',
  not_found: 'Nie znaleziono.',
  must_change_password: 'Musisz zmienić hasło.',
  rodo_consent_required: 'Wymagana zgoda na politykę prywatności.',
  totp_required: 'Włącz weryfikację dwuskładnikową (2FA).',
  reauth_required: 'Potwierdź hasłem, aby kontynuować.',
  method_not_allowed: 'Nieobsługiwana metoda.',
  admin_only: 'Tylko administrator.',
};

const STATUS_MESSAGES: Record<number, string> = {
  400: 'Nieprawidłowe żądanie.',
  401: 'Sesja wygasła. Zaloguj się ponownie.',
  403: 'Brak dostępu.',
  404: 'Nie znaleziono.',
  409: 'Konflikt danych. Odśwież stronę i spróbuj ponownie.',
  429: 'Zbyt wiele prób. Poczekaj chwilę i spróbuj ponownie.',
  500: 'Błąd serwera. Spróbuj ponownie później.',
};

export function isSafeAppPath(path: string): boolean {
  return path.startsWith('/') && !path.startsWith('//') && !path.includes('\\');
}

export function goToPhp(path: string): void {
  if (!isSafeAppPath(path)) return;
  window.location.assign(path);
}

function looksLikeServerMessage(error: string): boolean {
  return /[\sąćęłńóśźż.]/i.test(error);
}

export function publicApiMessage(status: number, error?: string): string {
  if (error && looksLikeServerMessage(error)) return error;
  if (error && CODE_MESSAGES[error]) return CODE_MESSAGES[error];
  return STATUS_MESSAGES[status] ?? `Błąd ${status}`;
}

const SKIP_UNAUTHORIZED = new Set([
  '/api/login',
  '/api/login/2fa',
  '/api/csrf',
  '/api/me',
  '/api/password-reset/request',
  '/api/password-reset/confirm',
]);

async function parseJson(res: Response): Promise<Json> {
  const text = await res.text();
  if (!text.trim()) {
    throw new ApiError('Pusta odpowiedź serwera.', res.status, {});
  }
  try {
    return JSON.parse(text) as Json;
  } catch {
    throw new ApiError('Nieprawidłowa odpowiedź serwera.', res.status, {});
  }
}

export async function api<T>(path: string, init: RequestInit = {}): Promise<T> {
  const method = (init.method || 'GET').toUpperCase();
  const headers = new Headers(init.headers);
  if (!headers.has('Accept')) headers.set('Accept', 'application/json');
  const isFormData = typeof FormData !== 'undefined' && init.body instanceof FormData;
  if (init.body && !isFormData && !headers.has('Content-Type')) {
    headers.set('Content-Type', 'application/json');
  }
  if (method !== 'GET' && method !== 'HEAD' && csrfToken && !headers.has('X-CSRF-Token')) {
    headers.set('X-CSRF-Token', csrfToken);
  }

  const res = await fetch(path, {
    ...init,
    method,
    headers,
    credentials: 'same-origin',
  });
  const data = await parseJson(res);
  if (typeof data.csrf === 'string') setCsrf(data.csrf);

  if (!res.ok || data.ok === false) {
    if (res.status === 401 && !SKIP_UNAUTHORIZED.has(path.split('?')[0] ?? path)) {
      onUnauthorized?.();
    }
    if (res.status === 403 && typeof data.redirect === 'string' && isSafeAppPath(data.redirect)) {
      goToPhp(data.redirect);
    }
    const errText = typeof data.error === 'string' ? data.error : undefined;
    throw new ApiError(publicApiMessage(res.status, errText), res.status, data);
  }
  return data as T;
}

export async function loadCsrf(): Promise<string> {
  const data = await api<{ ok: boolean; csrf: string }>('/api/csrf');
  setCsrf(data.csrf);
  return data.csrf;
}

/** Sprawdza czy ApiError to żądanie re-autentykacji. */
export function isReauthRequired(err: unknown): boolean {
  return err instanceof ApiError && err.code === 'reauth_required';
}

/** Pobranie CSV/PDF z tokenem jednorazowym (ochrona CSRF). */
export async function secureDownload(path: string): Promise<void> {
  const q = path.indexOf('?');
  const pathname = q >= 0 ? path.slice(0, q) : path;
  const params: Record<string, string> = {};
  if (q >= 0) {
    new URLSearchParams(path.slice(q + 1)).forEach((v, k) => {
      params[k] = v;
    });
  }
  if (!csrfToken) {
    await loadCsrf();
  }
  const data = await api<{ ok: boolean; url: string }>('/api/export/token', {
    method: 'POST',
    body: JSON.stringify({ path: pathname, params, _csrf: getCsrf() }),
  });
  const url = data.url ?? '';
  const urlPath = url.split('?')[0] ?? '';
  if (!url || !isSafeAppPath(urlPath)) {
    throw new ApiError('Nieprawidłowy adres pobrania.', 500, {});
  }
  window.location.assign(url);
}
