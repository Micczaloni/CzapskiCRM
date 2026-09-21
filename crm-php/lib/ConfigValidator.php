<?php
declare(strict_types=1);

namespace Crm;

/**
 * Walidacja konfiguracji przy starcie aplikacji.
 *
 * Wywołaj ConfigValidator::assertSafe() zaraz po Config::load().
 * W trybie produkcyjnym (APP_ENV=production lub CRM_PRODUCTION=1) nieakceptowalna
 * konfiguracja rzuca \RuntimeException i uniemożliwia uruchomienie aplikacji.
 * W trybie dev zapisuje ostrzeżenia do logów, nie blokuje.
 */
final class ConfigValidator
{
    /** Minimalna długość sekretów produkcyjnych (bajty). */
    private const MIN_SECRET_LEN = 32;

    /** Domyślne wartości (placeholder) traktowane jako brak prawdziwego sekretu. */
    private const WEAK_SECRETS = [
        '',
        'change-me-to-random-string',
        'crm-local-dev-secret',
        'crm-secret',
        'changeme',
        'secret',
        'password',
        'dev',
        'local',
        '12345678901234567890123456789012',
        'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
    ];

    /** Sesja: max dozwolony idle w minutach (produkcja). */
    private const PROD_MAX_IDLE_OFF = 0;  // 0 = wyłączone idle oznacza blokadę w prod

    /**
     * Uruchom wszystkie weryfikacje.
     * @throws \RuntimeException tylko w trybie produkcyjnym
     */
    public static function assertSafe(): void
    {
        $isProd = Config::isProduction();
        $errors  = [];
        $warnings = [];

        // 1. SESSION_SECRET
        $sessionSecret = Config::get('SESSION_SECRET', '');
        if (self::isWeak($sessionSecret)) {
            if ($isProd) {
                $errors[] = 'SESSION_SECRET nie jest ustawiony lub jest domyślną wartością. Wygeneruj: openssl rand -hex 32';
            } else {
                $warnings[] = 'SESSION_SECRET: używany klucz deweloperski — nie dla produkcji';
            }
        } elseif ($isProd && strlen($sessionSecret) < self::MIN_SECRET_LEN) {
            $errors[] = sprintf('SESSION_SECRET zbyt krótki (%d znaków, wymagane min. %d)', strlen($sessionSecret), self::MIN_SECRET_LEN);
        }

        // 2. SESSION_IDLE_MINUTES = 0 w trybie produkcyjnym
        $idleRaw = Config::get('SESSION_IDLE_MINUTES', '');
        $idleVal = ($idleRaw === '') ? null : (int) $idleRaw;
        if ($isProd && ($idleVal === 0)) {
            $errors[] = 'SESSION_IDLE_MINUTES=0 niedozwolone w trybie produkcyjnym. Ustaw np. SESSION_IDLE_MINUTES=45';
        } elseif (!$isProd && $idleVal === 0) {
            $warnings[] = 'SESSION_IDLE_MINUTES=0 — brak timeoutu sesji (dev OK, zablokowane w produkcji)';
        }

        // 3. SESSION_SECRET == BACKUP_ENCRYPT_KEY (ponowne użycie klucza)
        $backupKey = Config::get('BACKUP_ENCRYPT_KEY', '');
        if (
            $backupKey !== ''
            && $sessionSecret !== ''
            && hash('sha256', $sessionSecret) === hash('sha256', $backupKey)
        ) {
            if ($isProd) {
                $errors[] = 'SESSION_SECRET i BACKUP_ENCRYPT_KEY są identyczne — użyj osobnych kluczy dla każdego celu';
            } else {
                $warnings[] = 'SESSION_SECRET = BACKUP_ENCRYPT_KEY — w produkcji będzie to błąd';
            }
        }

        // 3b. AUDIT_HMAC_KEY — klucz HMAC logu audytowego powinien być poza DB
        $auditKey = Config::get('AUDIT_HMAC_KEY', '');
        if ($auditKey === '') {
            if ($isProd) {
                $errors[] = 'AUDIT_HMAC_KEY nie ustawiony — klucz HMAC logu audytowego będzie generowany w data/audit-key.bin. W produkcji ustaw jawnie: openssl rand -hex 32';
            } else {
                $warnings[] = 'AUDIT_HMAC_KEY: nie ustawiony — używany data/audit-key.bin (OK dla dev; w produkcji ustaw w .env)';
            }
        } elseif (strlen($auditKey) < 64 || !ctype_xdigit($auditKey)) {
            if ($isProd) {
                $errors[] = 'AUDIT_HMAC_KEY nieprawidłowy format (wymagane 64 znaki hex). Generuj: openssl rand -hex 32';
            }
        } elseif ($sessionSecret !== '' && hash('sha256', $sessionSecret) === hash('sha256', hex2bin($auditKey) ?: '')) {
            if ($isProd) {
                $errors[] = 'AUDIT_HMAC_KEY == SESSION_SECRET — użyj osobnego klucza dla każdego celu';
            } else {
                $warnings[] = 'AUDIT_HMAC_KEY = SESSION_SECRET — w produkcji będzie to błąd';
            }
        }

        // 4. BACKUP_ENCRYPT=1 wymagane w produkcji
        if (Config::get('BACKUP_ENCRYPT', '0') !== '1') {
            if ($isProd) {
                $errors[] = 'BACKUP_ENCRYPT=0 niedozwolone w trybie produkcyjnym — ustaw BACKUP_ENCRYPT=1 i wygeneruj klucz: openssl rand -hex 32 → BACKUP_ENCRYPT_KEY';
            } else {
                $warnings[] = 'BACKUP_ENCRYPT=0 — backupy nie są szyfrowane (OK dla dev z danymi syntetycznymi)';
            }
        } elseif (self::isWeak($backupKey) || strlen($backupKey) < 64) {
            if ($isProd) {
                $errors[] = 'BACKUP_ENCRYPT=1 ale BACKUP_ENCRYPT_KEY jest pusty lub nieprawidłowy (wymagane 64 znaki hex). Wygeneruj: openssl rand -hex 32';
            } else {
                $warnings[] = 'BACKUP_ENCRYPT=1 ale BACKUP_ENCRYPT_KEY nie ustawiony — backup nie będzie zaszyfrowany kluczem zewnętrznym';
            }
        }

        // 5. SESSION_ABSOLUTE_HOURS / SESSION_MAX_DAYS — produkcja: max 24h
        $maxDaysRaw = Config::get('SESSION_MAX_DAYS', '');
        if ($isProd && $maxDaysRaw !== '' && (int) $maxDaysRaw > 1) {
            $warnings[] = sprintf('SESSION_MAX_DAYS=%s — zalecana wartość produkcyjna: 1 (24h)', $maxDaysRaw);
        }

        // 6. CRON_SECRET — w produkcji musi być ustawiony
        $cronSecret = Config::get('CRON_SECRET', '');
        if ($isProd && (self::isWeak($cronSecret) || strlen($cronSecret) < 16)) {
            $warnings[] = 'CRON_SECRET nie ustawiony lub za krótki — endpointy cron będą zablokowane';
        }

        // 7. REAUTH_TTL — max sensowna wartość
        $reauthTtl = (int) Config::get('REAUTH_TTL', '300');
        if ($isProd && $reauthTtl > 900) {
            $warnings[] = sprintf('REAUTH_TTL=%ds przekracza zalecane 15 minut — rozważ zmniejszenie do 600', $reauthTtl);
        }

        // 8. 2FA — w produkcji wymagane (admin = biuro+admin, all = cała org)
        $force2fa = strtolower(Config::get('FORCE_2FA', 'off'));
        if (Config::twoFactorSuspended()) {
            $warnings[] = 'TWO_FACTOR_SUSPENDED=1: 2FA tymczasowo wyłączone przez administratora';
        }
        if ($isProd && !in_array($force2fa, ['admin', 'staff', 'office', 'all'], true)) {
            $errors[] = 'FORCE_2FA musi być admin|staff|office|all w produkcji (2FA/MFA)';
        } elseif ($isProd && $force2fa !== 'all') {
            $warnings[] = 'FORCE_2FA=' . $force2fa . ' — wymusza 2FA dla admina i koordynatora; zalecane FORCE_2FA=all';
        }

        // 9. Szyfrowanie danych w spoczynku (telefon/e-mail kontaktów, pliki)
        if ($isProd && Config::get('DATA_AT_REST', '0') !== '1') {
            $errors[] = 'DATA_AT_REST=0 niedozwolone w produkcji — ustaw DATA_AT_REST=1 (+ klucz poniżej)';
        } elseif (Config::get('DATA_AT_REST', '0') === '1') {
            $atKey = Config::get('DATA_AT_REST_KEY', '');
            $bkKey = Config::get('BACKUP_ENCRYPT_KEY', '');
            if ($isProd && ($atKey === '' || strlen($atKey) < 64) && (self::isWeak($bkKey) || strlen($bkKey) < 64)) {
                $errors[] = 'DATA_AT_REST=1 wymaga DATA_AT_REST_KEY lub BACKUP_ENCRYPT_KEY (64 znaki hex)';
            }
        }

        // 10. Sprawdź czy SESSION_SECRET_PREVIOUS != SESSION_SECRET
        $prevSecret = Config::get('SESSION_SECRET_PREVIOUS', '');
        if ($prevSecret !== '' && !self::isWeak($prevSecret) && $prevSecret === $sessionSecret) {
            $warnings[] = 'SESSION_SECRET_PREVIOUS jest taki sam jak SESSION_SECRET — rotacja kluczy nie ma efektu';
        }

        // 9. Publiczne formularze — CAPTCHA i whitelist origin na produkcji
        if ($isProd) {
            $requireTs = Config::get('PUBLIC_LEADS_REQUIRE_TURNSTILE', '1') === '1';
            if ($requireTs && !Turnstile::enabled()) {
                $warnings[] = 'PUBLIC_LEADS_REQUIRE_TURNSTILE=1 ale brak TURNSTILE_* — formularze WWW będą odrzucać zgłoszenia do czasu konfiguracji Cloudflare Turnstile';
            }
            $origins = trim(Config::get('PUBLIC_FORM_ORIGINS', ''));
            if ($origins === '') {
                $warnings[] = 'PUBLIC_FORM_ORIGINS puste — embed z obcych domen może być zablokowany (zalecana whitelistę example.com, example.com, …)';
            }
        }

        // ── Wynik ──────────────────────────────────────────────────────────
        foreach ($warnings as $w) {
            try {
                ServerLog::warn('config', '[ConfigValidator] ' . $w, []);
            } catch (\Throwable) {
                error_log('[CRM ConfigValidator WARNING] ' . $w);
            }
        }

        if ($errors !== []) {
            $msg = "Konfiguracja produkcyjna jest nieprawidłowa:\n" . implode("\n", array_map(
                static fn ($e) => '  - ' . $e,
                $errors
            ));
            // Loguj przed rzutem wyjątku
            foreach ($errors as $e) {
                try {
                    ServerLog::error('config', '[ConfigValidator BLOCKER] ' . $e, []);
                } catch (\Throwable) {
                    error_log('[CRM ConfigValidator ERROR] ' . $e);
                }
            }
            throw new \RuntimeException($msg);
        }
    }

    /**
     * Zwraca listę wszystkich problemów jako tablicę ['level' => 'error'|'warning', 'message' => string].
     * Przydatne do panelu diagnostyki admina.
     *
     * @return list<array{level:string,message:string}>
     */
    public static function diagnose(): array
    {
        $isProd = Config::isProduction();
        $out = [];

        $sessionSecret = Config::get('SESSION_SECRET', '');
        $backupKey     = Config::get('BACKUP_ENCRYPT_KEY', '');
        $idleRaw       = Config::get('SESSION_IDLE_MINUTES', '');
        $idleVal       = ($idleRaw === '') ? null : (int) $idleRaw;

        $add = static function (string $level, string $msg) use (&$out): void {
            $out[] = ['level' => $level, 'message' => $msg];
        };

        if (self::isWeak($sessionSecret)) {
            $add($isProd ? 'error' : 'warning', 'SESSION_SECRET: domyślna/słaba wartość');
        } elseif (strlen($sessionSecret) < self::MIN_SECRET_LEN) {
            $add('warning', sprintf('SESSION_SECRET: %d znaków (min. %d)', strlen($sessionSecret), self::MIN_SECRET_LEN));
        } else {
            $add('ok', sprintf('SESSION_SECRET: OK (%d znaków)', strlen($sessionSecret)));
        }

        if ($isProd && $idleVal === 0) {
            $add('error', 'SESSION_IDLE_MINUTES=0 niedozwolone w produkcji');
        } elseif ($idleVal === null) {
            $add('ok', 'SESSION_IDLE_MINUTES: auto (' . ($isProd ? '60 min' : 'wyłączony') . ')');
        } else {
            $add('ok', sprintf('SESSION_IDLE_MINUTES: %d min', $idleVal));
        }

        if ($backupKey !== '' && $sessionSecret !== '' && hash('sha256', $sessionSecret) === hash('sha256', $backupKey)) {
            $add('error', 'SESSION_SECRET = BACKUP_ENCRYPT_KEY — ponowne użycie klucza');
        } elseif ($backupKey !== '') {
            $add('ok', 'BACKUP_ENCRYPT_KEY: ustawiony');
        } else {
            $add('warning', 'BACKUP_ENCRYPT_KEY: nie ustawiony (backupy bez szyfrowania zewnętrznym kluczem)');
        }

        if (Config::get('BACKUP_ENCRYPT', '0') === '1') {
            $add('ok', 'Szyfrowanie backupów: włączone (AES-256-GCM)');
        } else {
            $add('warning', 'Szyfrowanie backupów: wyłączone (BACKUP_ENCRYPT=0)');
        }

        $prevSecret = Config::get('SESSION_SECRET_PREVIOUS', '');
        if ($prevSecret !== '' && !self::isWeak($prevSecret)) {
            $add('ok', 'SESSION_SECRET_PREVIOUS: ustawiony (rotacja kluczy aktywna)');
        } else {
            $add('info', 'SESSION_SECRET_PREVIOUS: nie ustawiony (rotacja kluczy nieaktywna)');
        }

        $add($isProd ? 'ok' : 'info', 'Tryb: ' . ($isProd ? 'PRODUKCJA' : 'development'));

        return $out;
    }

    private static function isWeak(string $value): bool
    {
        if ($value === '') {
            return true;
        }
        $lower = strtolower($value);
        foreach (self::WEAK_SECRETS as $w) {
            if ($lower === strtolower($w)) {
                return true;
            }
        }
        // Wykryj powtarzający się znak (np. 'aaaaa...')
        if (strlen($value) >= 8 && strlen(count_chars($value, 3)) <= 2) {
            return true;
        }
        return false;
    }
}
