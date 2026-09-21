<?php
declare(strict_types=1);

namespace Crm;

final class Config
{
    /** @var array<string,string> */
    private static array $env = [];

    public static function load(): void
    {
        // Priorytety ładowania:
        // 1. .env (główny — zawsze nadpisuje wszystko)
        // 2. .env.development (gdy APP_ENV=development lub brak .env w dev)
        // Nigdy nie ładuj .env.production — produkcja dostarcza zmienne przez platformę wdrożeniową.
        $mainFile = CRM_ROOT . '/.env';
        $devFile  = CRM_ROOT . '/.env.development';
        $appEnv   = getenv('APP_ENV') ?: '';

        // Jeśli .env nie istnieje i jesteśmy w dev, załaduj .env.development
        if (!is_file($mainFile) && $appEnv !== 'production' && is_file($devFile)) {
            self::loadFile($devFile);
            return;
        }

        $file = $mainFile;
        if (!is_file($file)) {
            return;
        }
        self::loadFile($file);
    }

    private static function loadFile(string $file): void
    {
        $raw = file_get_contents($file);
        if ($raw === false) {
            return;
        }
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        foreach (preg_split('/\r?\n/', $raw) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $i = strpos($line, '=');
            if ($i === false) {
                continue;
            }
            $k = trim(substr($line, 0, $i));
            $v = trim(substr($line, $i + 1));
            if (
                (str_starts_with($v, '"') && str_ends_with($v, '"')) ||
                (str_starts_with($v, "'") && str_ends_with($v, "'"))
            ) {
                $v = substr($v, 1, -1);
            }
            if ($k !== '') {
                self::$env[$k] = $v;
                $_ENV[$k] = $v;
                putenv($k . '=' . $v);
            }
        }
    }

    public static function get(string $key, string $default = ''): string
    {
        if (array_key_exists($key, self::$env) && self::$env[$key] !== '') {
            return self::$env[$key];
        }
        $v = getenv($key);
        if ($v !== false && $v !== '') {
            return $v;
        }
        return $default;
    }

    public static function isProduction(): bool
    {
        return self::get('CRM_PRODUCTION', '') === '1' || self::get('APP_ENV', '') === 'production';
    }

    /**
     * Open self-signup for portfolio / demo (default on).
     * Set PUBLIC_REGISTER=0 to disable.
     */
    public static function publicRegisterEnabled(): bool
    {
        $v = strtolower(trim(self::get('PUBLIC_REGISTER', '1')));
        return !in_array($v, ['0', 'false', 'off', 'no'], true);
    }

    /** Operational pause; stored TOTP secrets remain intact for resuming MFA. */
    public static function twoFactorSuspended(): bool
    {
        return self::get('TWO_FACTOR_SUSPENDED', '0') === '1';
    }

    public static function sessionSecret(): string
    {
        $secret = self::get('SESSION_SECRET', '');
        if ($secret === '' || $secret === 'change-me-to-random-string' || $secret === 'crm-local-dev-secret') {
            if (self::isProduction()) {
                throw new \RuntimeException('SESSION_SECRET must be set to a strong random value in production');
            }
            return 'crm-local-dev-secret';
        }
        if (self::isProduction() && strlen($secret) < 24) {
            throw new \RuntimeException('SESSION_SECRET too short for production (min 24 chars)');
        }
        return $secret;
    }

    /**
     * Klucz HMAC do łańcucha integralności logu audytowego.
     *
     * Przechowywany POZA bazą danych (w .env lub w pliku data/audit-key.bin).
     * Oddzielenie klucza od DB jest kluczowe: posiadacz pliku .sqlite bez klucza
     * nie może sfałszować łańcucha HMAC i wygenerować poprawnych entry_hash.
     *
     * Priorytet:
     *   1. AUDIT_HMAC_KEY w .env (zalecane, hex 64 znaki = 32 bajty)
     *   2. Plik data/audit-key.bin (generowany automatycznie przy pierwszym uruchomieniu)
     *   3. Fallback: SESSION_SECRET (słabszy — klucz i DB mogą być razem)
     *
     * Procedura ręcznego ustawienia:
     *   openssl rand -hex 32   → wklej jako AUDIT_HMAC_KEY=<wartość> do .env
     */
    public static function auditHmacKey(): string
    {
        // Priorytet 1: zmienna środowiskowa
        $envKey = self::get('AUDIT_HMAC_KEY', '');
        if (strlen($envKey) === 64 && ctype_xdigit($envKey)) {
            return hex2bin($envKey) ?: self::auditHmacKeyFromFile();
        }
        // Priorytet 2: plik poza DB (ale na tym samym dysku)
        return self::auditHmacKeyFromFile();
    }

    private static function auditHmacKeyFromFile(): string
    {
        $keyFile = CRM_ROOT . '/data/audit-key.bin';
        if (is_file($keyFile)) {
            $key = @file_get_contents($keyFile);
            if ($key !== false && strlen($key) === 32) {
                return $key;
            }
        }
        // Generuj nowy klucz przy pierwszym uruchomieniu
        $dir = CRM_ROOT . '/data';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        // Fallback: SESSION_SECRET z ostrzeżeniem (klucz razem z sesją)
        try {
            $newKey = random_bytes(32);
            if (@file_put_contents($keyFile, $newKey, LOCK_EX) !== false) {
                @chmod($keyFile, 0600);
                error_log('[CRM AuditHMAC] Wygenerowano klucz audit-key.bin — dla lepszego bezpieczeństwa ustaw AUDIT_HMAC_KEY w .env');
                return $newKey;
            }
        } catch (\Throwable) {}
        // Absolutny fallback: SESSION_SECRET
        error_log('[CRM AuditHMAC] UWAGA: klucz HMAC audytu = SESSION_SECRET (przenieś do .env jako AUDIT_HMAC_KEY)');
        return hash('sha256', self::sessionSecret() . '|audit-hmac-v1', true);
    }

    /**
     * Poprzedni klucz sesji (SESSION_SECRET_PREVIOUS) — używany wyłącznie do weryfikacji
     * starych tokenów podczas okna rotacji. Nowe tokeny są zawsze podpisywane SESSION_SECRET.
     *
     * Procedura rotacji:
     *   1. Skopiuj obecny SESSION_SECRET do SESSION_SECRET_PREVIOUS.
     *   2. Wygeneruj nowy SESSION_SECRET (openssl rand -hex 32).
     *   3. Restart aplikacji. Stare sesje działają przez TTL tokenu, nowe są podpisane nowym kluczem.
     *   4. Po wygaśnięciu wszystkich starych sesji usuń SESSION_SECRET_PREVIOUS.
     */
    public static function sessionSecretPrevious(): ?string
    {
        $prev = self::get('SESSION_SECRET_PREVIOUS', '');
        if ($prev === '' || $prev === 'crm-local-dev-secret') {
            return null;
        }
        // Nie akceptuj poprzedniego klucza jeśli jest taki sam jak aktualny
        if ($prev === self::sessionSecret()) {
            return null;
        }
        return $prev;
    }

    /**
     * Identyfikator aktualnego klucza szyfrowania backupów (KEY_ID).
     * Przechowywany w pliku .chk obok backupu — umożliwia rotację klucza
     * bez utraty dostępu do starych zaszyfrowanych kopii.
     */
    public static function backupKeyId(): string
    {
        $keyId = self::get('BACKUP_ENCRYPT_KEY_ID', '');
        if ($keyId !== '') {
            return substr(preg_replace('/[^a-zA-Z0-9_-]/', '', $keyId), 0, 32);
        }
        // Fallback: krótki hash pierwszych 8 bajtów klucza (nie ujawnia samego klucza)
        $key = self::get('BACKUP_ENCRYPT_KEY', '');
        if ($key !== '') {
            return 'k' . substr(hash('sha256', $key), 0, 8);
        }
        return 'default';
    }

    public static function cronSecret(): string
    {
        $secret = self::get('CRON_SECRET', '');
        if (self::isProduction()) {
            if ($secret === '' || strlen($secret) < 16 || str_starts_with($secret, 'use-long-random')) {
                return '';
            }
        }
        return $secret;
    }

    public static function localAuthPassword(): string
    {
        return self::get('LOCAL_AUTH_PASSWORD', 'local-crm-demo');
    }

    public static function dataDir(): string
    {
        return CRM_ROOT . '/data';
    }

    public static function bitrixDomain(): string
    {
        return rtrim(self::get('BITRIX_DOMAIN', ''), '/');
    }

    public static function bitrixUser(): string
    {
        return self::get('BITRIX_API_USER', '');
    }

    /** @return array{deals:string,update:string,fields:string,comments:string,contacts:string,contactList:string} */
    public static function bitrixKeys(): array
    {
        return [
            'deals' => self::get('BITRIX_API_KEY_DEALS'),
            'update' => self::get('BITRIX_API_KEY_UPDATE'),
            'fields' => self::get('BITRIX_API_KEY_FIELDS'),
            'comments' => self::get('BITRIX_API_KEY_COMMENTS'),
            'contacts' => self::get('BITRIX_API_KEY_CONTACTS'),
            'contactList' => self::get('BITRIX_API_KEY_CONTACT_LIST'),
        ];
    }

    public static function partnerEmailField(): string
    {
        return 'UF_CRM_PARTNER_EMAIL';
    }

    /** @return list<string> */
    public static function adminEmails(): array
    {
        $raw = self::get('ADMIN_EMAILS');
        if ($raw === '') {
            return [];
        }
        $out = [];
        foreach (explode(',', $raw) as $p) {
            $e = strtolower(trim($p));
            if ($e !== '') {
                $out[] = $e;
            }
        }
        return $out;
    }

    public static function calculatorDriveUrl(): string
    {
        return self::get('CALCULATOR_DRIVE_URL');
    }

    public static function bitrixOpenUrl(): string
    {
        return self::get('BITRIX_OPEN_URL', '');
    }

    /** Publiczny URL portalu (linki w mailach). */
    public static function publicBaseUrl(): string
    {
        $configured = rtrim(self::get('CRM_PUBLIC_URL', ''), '/');
        if ($configured !== '') {
            return $configured;
        }
        // Prod bez CRM_PUBLIC_URL: nie ufaj Host (host-header injection w resetach hasła).
        if (self::isProduction()) {
            return 'https://crm.example.com';
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || ((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
        if ($host === '' || !preg_match('/^[a-z0-9.\-]+(:\d{1,5})?$/i', $host)) {
            $host = '127.0.0.1:8080';
        }
        return ($https ? 'https' : 'http') . '://' . $host;
    }

    public static function crmfWebhookBase(): string
    {
        $b = self::get('CRM_CRMF_WEBHOOK_BASE');
        if ($b === '') {
            return '';
        }
        return rtrim($b, '/') . '/';
    }

    public static function fullSyncHours(): int
    {
        return max(1, (int) self::get('BITRIX_FULL_SYNC_HOURS', '12'));
    }

    /**
     * Własny CRM — bez integracji Bitrix24.
     * Dual-run został wyłączony na stałe.
     */
    public static function standalone(): bool
    {
        return true;
    }

    /** React SPA as HTML front controller (built files in crm-php/ui/). */
    public static function spaEnabled(): bool
    {
        return self::get('CRM_SPA', '1') === '1';
    }

    /** Domyślny koordynator programu Czyste Powietrze. */
    public static function cpDefaultOwner(): string
    {
        $e = strtolower(trim(self::get('CP_DEFAULT_OWNER', 'sales@example.com')));
        return filter_var($e, FILTER_VALIDATE_EMAIL) ? $e : 'sales@example.com';
    }

    /** Domyślny koordynator programu AI. */
    public static function aiDefaultOwner(): string
    {
        $e = strtolower(trim(self::get('AI_DEFAULT_OWNER', WwwSources::ownerAi())));
        return filter_var($e, FILTER_VALIDATE_EMAIL) ? $e : WwwSources::ownerAi();
    }

    /** Domyślny koordynator programu Energetyka. */
    public static function energetykaDefaultOwner(): string
    {
        $e = strtolower(trim(self::get('ENERGETYKA_DEFAULT_OWNER', WwwSources::ownerEnergy())));
        return filter_var($e, FILTER_VALIDATE_EMAIL) ? $e : WwwSources::ownerEnergy();
    }

    /** BSE — domyślny koordynator (jak CP); nadpisz BSE_DEFAULT_OWNER. */
    public static function bseDefaultOwner(): string
    {
        $e = strtolower(trim(self::get('BSE_DEFAULT_OWNER', 'sales@example.com')));
        return filter_var($e, FILTER_VALIDATE_EMAIL) ? $e : 'sales@example.com';
    }
}
