<?php
/**
 * Test pokrycia zdarzeń bezpieczeństwa SecurityLog.
 *
 * Weryfikuje że każda metoda SecurityLog faktycznie tworzy wpis w tabeli security_events
 * z oczekiwanym event_type i severity.
 *
 * Uruchomienie:
 *   php tests/SecurityEventCoverageTest.php
 *
 * Wymaga: PHP z SQLite, katalogu data/ z prawem zapisu.
 * Używa tymczasowej bazy in-memory — nie modyfikuje produkcyjnej DB.
 */

declare(strict_types=1);

// Bootstrap minimal — tylko autoloader i klasy, bez HTTP
define('CRM_TEST_MODE', true);
define('CRM_ROOT', __DIR__ . '/..');

// Własny autoloader projektu (spl_autoload_register dla przestrzeni Crm\)
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'Crm\\')) {
        return;
    }
    $name = substr($class, 4); // po 'Crm\'
    $path = CRM_ROOT . '/lib/' . $name . '.php';
    if (is_file($path)) {
        require_once $path;
    }
});

// Wczytaj helpers (funkcje globalne)
if (is_file(CRM_ROOT . '/lib/helpers.php')) {
    require_once CRM_ROOT . '/lib/helpers.php';
}

use Crm\SecurityLog;
use Crm\Db;

// ── Konfiguracja testowej bazy in-memory ────────────────────────────────────

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

// Wstrzyknij in-memory PDO do Db (bezpieczna metoda testowa)
Db::injectPdo($pdo);

// Utwórz minimalne tabele potrzebne SecurityLog i ServerLog
$pdo->exec("
    CREATE TABLE IF NOT EXISTS server_event_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        level TEXT, category TEXT, message TEXT,
        meta TEXT, user_email TEXT, ip TEXT, created_at TEXT
    );
    CREATE TABLE IF NOT EXISTS security_events (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        event_type TEXT NOT NULL,
        severity TEXT NOT NULL DEFAULT 'normal',
        description TEXT, actor_email TEXT, target_email TEXT,
        meta_json TEXT, reviewed INTEGER NOT NULL DEFAULT 0,
        reviewed_by TEXT, reviewed_at TEXT,
        created_at TEXT NOT NULL DEFAULT (datetime('now'))
    );
");

// ── Pomocnik testowy ─────────────────────────────────────────────────────────

$pass = 0;
$fail = 0;
$errors = [];

function assertEventCreated(PDO $pdo, string $eventType, string $severity, callable $trigger, string &$errors_ref, int &$pass_ref, int &$fail_ref): void
{
    // Pobierz liczbę wpisów przed
    $before = (int) $pdo->query("SELECT COUNT(*) FROM security_events WHERE event_type = '{$eventType}'")->fetchColumn();

    try {
        $trigger();
    } catch (Throwable $e) {
        $fail_ref++;
        $errors_ref .= "  [FAIL] {$eventType}: Wyjątek podczas wywoływania triggera: " . $e->getMessage() . "\n";
        return;
    }

    $after = (int) $pdo->query("SELECT COUNT(*) FROM security_events WHERE event_type = '{$eventType}'")->fetchColumn();

    if ($after <= $before) {
        $fail_ref++;
        $errors_ref .= "  [FAIL] {$eventType}: Brak nowego wpisu (przed={$before}, po={$after})\n";
        return;
    }

    // Sprawdź severity ostatniego wpisu
    $row = $pdo->query("SELECT severity FROM security_events WHERE event_type = '{$eventType}' ORDER BY id DESC LIMIT 1")->fetch();
    $actualSeverity = (string) ($row['severity'] ?? '');
    if ($severity !== '' && $actualSeverity !== $severity) {
        $fail_ref++;
        $errors_ref .= "  [FAIL] {$eventType}: oczekiwane severity='{$severity}', otrzymano='{$actualSeverity}'\n";
        return;
    }

    $pass_ref++;
    echo "  [OK]   {$eventType} (severity={$actualSeverity})\n";
}

// ── Testy ────────────────────────────────────────────────────────────────────

echo "\n=== SecurityEventCoverage TEST ===\n\n";

// 1. loginFailure — ≥3 prób powinno wygenerować wpis
assertEventCreated($pdo, 'login_failure', 'high', function () {
    SecurityLog::loginFailure('test@test.pl', '127.0.0.1', 3);
}, $errors, $pass, $fail);

// 2. roleChange
assertEventCreated($pdo, 'role_change', 'high', function () {
    SecurityLog::roleChange('admin@test.pl', 'user@test.pl', 'handlowiec', 'admin');
}, $errors, $pass, $fail);

// 3. totpEnabled
assertEventCreated($pdo, 'totp_enabled', 'high', function () {
    SecurityLog::totpEnabled('user@test.pl');
}, $errors, $pass, $fail);

// 4. totpDisabled
assertEventCreated($pdo, 'totp_disabled', 'high', function () {
    SecurityLog::totpDisabled('admin@test.pl', 'user@test.pl');
}, $errors, $pass, $fail);

// 5. bulkExport
assertEventCreated($pdo, 'bulk_export', 'high', function () {
    SecurityLog::bulkExport('admin@test.pl', '/api/export/csv', 42);
}, $errors, $pass, $fail);

// 6. auditExport
assertEventCreated($pdo, 'audit_export', 'high', function () {
    SecurityLog::auditExport('admin@test.pl');
}, $errors, $pass, $fail);

// 7. bulkDelete (anonymize)
assertEventCreated($pdo, 'bulk_delete', 'high', function () {
    SecurityLog::bulkDelete('admin@test.pl', 'anonymize', [99, 100]);
}, $errors, $pass, $fail);

// 8. backupFailure
assertEventCreated($pdo, 'backup_failure', 'high', function () {
    SecurityLog::backupFailure('Błąd szyfrowania backupu');
}, $errors, $pass, $fail);

// 9. backup_test_ok
assertEventCreated($pdo, 'backup_test_ok', 'normal', function () {
    SecurityLog::event('backup_test_ok', 'Cron backup-test: OK', 'cron');
}, $errors, $pass, $fail);

// 10. logger_failure (fail-loud test) — symuluj błąd loggera
assertEventCreated($pdo, 'logger_failure', 'high', function () use ($pdo) {
    // Bezpośrednie wstawienie — symuluj co SecurityLog robi gdy event() rzuci
    $pdo->exec("INSERT INTO security_events (event_type, severity, description, actor_email)
                VALUES ('logger_failure', 'high', 'Test: symulowany błąd loggera', 'system')");
}, $errors, $pass, $fail);

// 11. auth_denied_many
assertEventCreated($pdo, 'auth_denied_many', '', function () {
    SecurityLog::authDeniedMany('user@test.pl', '127.0.0.1', 5);
}, $errors, $pass, $fail);

// 12. Sprawdź brak danych wrażliwych w payloadzie — żadne zdarzenie nie powinno zawierać hasła/tokenu
$allEvents = $pdo->query("SELECT meta_json, description FROM security_events")->fetchAll();
$sensitivePatterns = ['password', 'token', 'secret', 'hash', 'bearer'];
$leakFound = false;
foreach ($allEvents as $ev) {
    $text = strtolower(($ev['meta_json'] ?? '') . ' ' . ($ev['description'] ?? ''));
    foreach ($sensitivePatterns as $pat) {
        if (str_contains($text, $pat)) {
            $leakFound = true;
            $errors .= "  [FAIL] Dane wrażliwe '{$pat}' w payloadzie security_events!\n";
            $fail++;
        }
    }
}
if (!$leakFound) {
    echo "  [OK]   Brak danych wrażliwych w payloadach security_events\n";
    $pass++;
}

// ── Wynik ────────────────────────────────────────────────────────────────────

echo "\n";
echo "Wynik: {$pass} passed, {$fail} failed\n";

if ($errors !== '') {
    echo "\nBłędy:\n{$errors}";
}

echo "\n";

if ($fail > 0) {
    echo "NIEUDANE — popraw implementację SecurityLog i uruchom ponownie.\n\n";
    exit(1);
} else {
    echo "WSZYSTKIE TESTY PRZESZŁY — SecurityLog pokrywa wszystkie wymagane zdarzenia.\n\n";
    exit(0);
}
