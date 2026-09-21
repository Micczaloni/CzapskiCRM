<?php
declare(strict_types=1);

namespace Crm;

/**
 * Dziennik zdarzeń bezpieczeństwa (security event log).
 *
 * Każde zdarzenie trafia do tabeli security_events z flagą reviewed=0.
 * Panel alertów (AdminPages) pokazuje nierozpatrzone zdarzenia i pozwala je oznaczyć.
 *
 * Zdarzenia generowane automatycznie:
 *   login_failure     – seria nieudanych logowań
 *   login_success     – udane logowanie po serii błędów
 *   totp_disabled     – wyłączenie / reset 2FA
 *   totp_enabled      – włączenie 2FA
 *   role_change       – zmiana roli użytkownika
 *   bulk_export       – masowy eksport danych
 *   export_audit      – eksport logu audytowego
 *   auth_denied_many  – wiele odmów autoryzacji (potencjalny IDOR scan)
 *   audit_hmac_break  – naruszenie łańcucha HMAC audytu
 *   backup_failure    – błąd tworzenia backupu
 *   bulk_delete       – usunięcie/anonimizacja wielu rekordów
 *   reauth_required   – wielokrotne żądanie re-auth bez powodzenia (brute)
 *   session_rotated   – rotacja sesji po newralgicznej operacji
 *   config_error      – błąd walidacji konfiguracji przy starcie
 */
final class SecurityLog
{
    // Zdarzenia które zawsze wymagają uwagi admina (reviewed=0 auto-highlight)
    private const HIGH_SEVERITY = [
        'audit_hmac_break',
        'backup_failure',
        'bulk_delete',
        'config_error',
        'auth_denied_many',
        'logger_failure',
    ];

    /**
     * Ścieżka niezależnego pliku alarmowego (poza SQLite).
     * Używana gdy DB jest niedostępna — plik jest append-only i nie zależy od Db::pdo().
     * Uprawnienia powinny być 640 (właściciel + group read), nigdy world-readable.
     */
    private static function fallbackAlertFile(): string
    {
        try {
            $dir = Config::dataDir();
        } catch (\Throwable) {
            $dir = sys_get_temp_dir();
        }
        return $dir . '/security-fallback.log';
    }

    /**
     * Zapisuje wpis alarmowy do niezależnego pliku gdy DB niedostępna.
     * Format: ISO-timestamp TAB event_type TAB severity TAB description TAB actor
     * Nigdy nie rzuca wyjątku — last resort.
     */
    private static function writeFallbackAlert(
        string $eventType,
        string $severity,
        string $description,
        ?string $actorEmail
    ): void {
        $line = implode("\t", [
            date('c'),
            $eventType,
            $severity,
            str_replace(["\t", "\n", "\r"], ' ', $description),
            $actorEmail ?? '-',
        ]) . PHP_EOL;

        $file = self::fallbackAlertFile();
        // @ — celowe: nie możemy rzucić wyjątku w ścieżce fallback
        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
        // Uprawnienia tylko właściciel + group — nigdy world-readable
        @chmod($file, 0640);
    }

    /**
     * Loguj zdarzenie bezpieczeństwa.
     *
     * Strategia błędów ("fail-loud but non-blocking"):
     * – Normalnie: zapisuje do DB + ServerLog, nie przerywa operacji biznesowej.
     * – Przy błędzie: zawsze zapisuje do php-errors.log (never silent).
     * – Przy krytycznym błędzie loggera: próbuje wstawić meta-alert do security_events
     *   żeby admin widział w panelu że logger nie działa.
     * – Operacje HIGH_SEVERITY: wyjątek z loggera nie blokuje głównej operacji,
     *   ale błąd jest wyraźnie widoczny w logach i panelu.
     *
     * @param bool $critical Jeśli true, nieudany zapis loggera trafia do osobnego alarmu.
     */
    public static function event(
        string $eventType,
        string $description,
        ?string $actorEmail = null,
        ?string $targetEmail = null,
        ?array  $meta = null,
        bool    $critical = false
    ): void {
        $severity = in_array($eventType, self::HIGH_SEVERITY, true) ? 'high' : 'normal';
        $loggerFailed = false;

        try {
            self::ensureSchema();
            $pdo = Db::pdo();
            $st = $pdo->prepare(
                'INSERT INTO security_events
                 (event_type, severity, description, actor_email, target_email, meta_json, reviewed, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, 0, ?)'
            );
            $st->execute([
                $eventType,
                $severity,
                $description,
                $actorEmail !== null ? strtolower(trim($actorEmail)) : null,
                $targetEmail !== null ? strtolower(trim($targetEmail)) : null,
                $meta !== null ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null,
                date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            $loggerFailed = true;

            // Warstwa 1: php error_log (niezależny od SQLite)
            error_log(sprintf(
                '[CRM SecurityLog FAILED] %s | %s | actor=%s | db_err=%s',
                $eventType,
                $description,
                $actorEmail ?? '-',
                $e->getMessage()
            ));

            // Warstwa 2: dedykowany plik fallback (niezależny od DB i ServerLog)
            self::writeFallbackAlert($eventType, $severity, $description, $actorEmail);
        }

        // Zawsze zapisz do ServerLog (niezależnie od DB security_events)
        try {
            if ($severity === 'high') {
                ServerLog::error('security', "[{$eventType}] {$description}", $meta, $actorEmail);
            } else {
                ServerLog::warn('security', "[{$eventType}] {$description}", $meta, $actorEmail);
            }
        } catch (\Throwable $e2) {
            error_log('[CRM ServerLog FAILED] ' . $e2->getMessage());
            // Warstwa 2 też dla błędu ServerLog jeśli jeszcze nie zapisane
            if (!$loggerFailed) {
                self::writeFallbackAlert($eventType, $severity, $description, $actorEmail);
            }
        }

        // Warstwa 3 (meta-alarm DB): jeśli logger zawiódł — wstaw meta-alert
        if ($loggerFailed) {
            try {
                $pdo = Db::pdo();
                $st = $pdo->prepare(
                    'INSERT INTO security_events
                     (event_type, severity, description, actor_email, reviewed, created_at)
                     VALUES (?, ?, ?, ?, 0, ?)'
                );
                $st->execute([
                    'logger_failure',
                    'high',
                    "Logger bezpieczeństwa nie zadziałał przy zdarzeniu: {$eventType} — sprawdź php-errors.log i security-fallback.log",
                    'system',
                    date('Y-m-d H:i:s'),
                ]);
            } catch (\Throwable) {
                // DB całkowicie niedostępna — error_log i plik fallback już zapisane
                error_log('[CRM SecurityLog] meta-alarm DB insert failed — fallback file is the only record');
            }
        }
    }

    /**
     * Zwraca liczbę nierozpatrzonych alertów (badge w navbarze).
     */
    public static function unreviewed(): int
    {
        try {
            self::ensureSchema();
            $st = Db::pdo()->query('SELECT COUNT(*) FROM security_events WHERE reviewed = 0');
            return $st ? (int) $st->fetchColumn() : 0;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Pobierz listę zdarzeń do panelu.
     * @return list<array<string,mixed>>
     */
    public static function list(int $limit = 100, int $offset = 0, bool $onlyUnreviewed = false): array
    {
        try {
            self::ensureSchema();
            $where = $onlyUnreviewed ? 'WHERE reviewed = 0' : '';
            $st = Db::pdo()->prepare(
                "SELECT id, event_type, severity, description, actor_email, target_email,
                        meta_json, reviewed, reviewed_by, reviewed_at, created_at
                 FROM security_events
                 {$where}
                 ORDER BY created_at DESC
                 LIMIT ? OFFSET ?"
            );
            $st->execute([$limit, $offset]);
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC);
            foreach ($rows as &$row) {
                if ($row['meta_json'] !== null) {
                    $row['meta'] = json_decode((string) $row['meta_json'], true) ?? [];
                    unset($row['meta_json']);
                } else {
                    $row['meta'] = [];
                }
            }
            unset($row);
            return $rows ?: [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Oznacz zdarzenie jako rozpatrzone.
     */
    public static function markReviewed(int $id, string $reviewerEmail): bool
    {
        try {
            self::ensureSchema();
            $st = Db::pdo()->prepare(
                'UPDATE security_events SET reviewed = 1, reviewed_by = ?, reviewed_at = ? WHERE id = ?'
            );
            $st->execute([strtolower(trim($reviewerEmail)), date('Y-m-d H:i:s'), $id]);
            return $st->rowCount() > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Oznacz wszystkie nierozpatrzone zdarzenia danego typu jako rozpatrzone.
     */
    public static function markAllReviewed(string $reviewerEmail, ?string $eventType = null): int
    {
        try {
            self::ensureSchema();
            $where = $eventType !== null ? 'AND event_type = ?' : '';
            $params = $eventType !== null
                ? [strtolower(trim($reviewerEmail)), date('Y-m-d H:i:s'), $eventType]
                : [strtolower(trim($reviewerEmail)), date('Y-m-d H:i:s')];
            $st = Db::pdo()->prepare(
                "UPDATE security_events SET reviewed = 1, reviewed_by = ?, reviewed_at = ?
                 WHERE reviewed = 0 {$where}"
            );
            $st->execute($params);
            return $st->rowCount();
        } catch (\Throwable) {
            return 0;
        }
    }

    // ── Pomocniki dla typowych zdarzeń ────────────────────────────────────────

    public static function loginFailure(string $email, string $ip, int $failureCount): void
    {
        // Zgłaszaj alert przy kolejnych próbach po 3+ nieudanych
        if ($failureCount >= 3) {
            self::event('login_failure',
                "Seria {$failureCount} nieudanych logowań z {$ip}",
                $email, null,
                ['ip' => $ip, 'failures' => $failureCount]
            );
        }
    }

    public static function roleChange(string $actor, string $target, string $oldRole, string $newRole): void
    {
        self::event('role_change',
            "Zmiana roli: {$target} → {$oldRole} → {$newRole}",
            $actor, $target,
            ['old' => $oldRole, 'new' => $newRole]
        );
    }

    public static function totpDisabled(string $actor, ?string $target = null): void
    {
        self::event('totp_disabled',
            'Wyłączono weryfikację 2FA' . ($target && $target !== $actor ? " dla {$target}" : ''),
            $actor, $target
        );
    }

    public static function totpEnabled(string $actor): void
    {
        self::event('totp_enabled', 'Włączono weryfikację 2FA', $actor);
    }

    public static function bulkExport(string $actor, string $exportType, int $count = 0): void
    {
        self::event('bulk_export',
            "Masowy eksport: {$exportType}" . ($count > 0 ? " ({$count} rekordów)" : ''),
            $actor, null,
            ['type' => $exportType, 'count' => $count]
        );
    }

    public static function auditExport(string $actor): void
    {
        self::event('export_audit', 'Eksport logu audytowego', $actor);
    }

    public static function authDeniedMany(string $email, string $ip, int $count): void
    {
        if ($count >= 5) {
            self::event('auth_denied_many',
                "Wiele odmów autoryzacji ({$count}×) z {$ip} — możliwy IDOR scan",
                $email, null,
                ['ip' => $ip, 'count' => $count]
            );
        }
    }

    public static function backupFailure(string $error): void
    {
        self::event('backup_failure', 'Błąd tworzenia/testu backupu: ' . $error);
    }

    public static function backupTestOk(string $file): void
    {
        self::event('backup_test_ok', 'Automatyczny test restore backupu: OK — ' . $file, 'cron');
    }

    public static function bulkDelete(string $actor, int $count, string $operation): void
    {
        if ($count >= 5) {
            self::event('bulk_delete',
                "Masowa operacja: {$operation} ({$count} rekordów)",
                $actor, null,
                ['operation' => $operation, 'count' => $count]
            );
        }
    }

    private static bool $schemaEnsured = false;

    private static function ensureSchema(): void
    {
        if (self::$schemaEnsured) {
            return;
        }
        self::$schemaEnsured = true;
        $pdo = Db::pdo();
        $pdo->exec('
            CREATE TABLE IF NOT EXISTS security_events (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                event_type   TEXT NOT NULL,
                severity     TEXT NOT NULL DEFAULT \'normal\',
                description  TEXT NOT NULL,
                actor_email  TEXT,
                target_email TEXT,
                meta_json    TEXT,
                reviewed     INTEGER NOT NULL DEFAULT 0,
                reviewed_by  TEXT,
                reviewed_at  TEXT,
                created_at   TEXT NOT NULL
            )
        ');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_security_events_reviewed ON security_events (reviewed)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_security_events_type ON security_events (event_type)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_security_events_created ON security_events (created_at DESC)');
    }
}
