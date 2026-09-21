<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
    exit;
}
/**
 * Ręczne odszyfrowanie backupu CRM.
 *
 * Użycie:
 *   php scripts/restore-backup.php \
 *     --key=KLUCZ_HEX_64_ZNAKI \
 *     --input=data/backups/crm-YYYY-MM-DD-HHMMSS.sqlite.enc \
 *     --output=data/crm-restored.sqlite
 *
 * Lub — klucz z .env:
 *   php scripts/restore-backup.php \
 *     --env=.env \
 *     --input=data/backups/crm-YYYY-MM-DD-HHMMSS.sqlite.enc \
 *     --output=data/crm-restored.sqlite
 *
 * Po restore zweryfikuj:
 *   php scripts/restore-backup.php --verify --input=data/crm-restored.sqlite --chk=data/backups/crm-....chk
 */

// ── Parsowanie argumentów ─────────────────────────────────────────────────────
$opts = getopt('', ['key:', 'env:', 'input:', 'output:', 'verify', 'chk:', 'help', 'dry-run']);

if (isset($opts['help']) || empty($opts)) {
    echo <<<HELP
    CRM Backup Restore Utility

    Użycie:
      php restore-backup.php --key=HEX64 --input=PLIK.sqlite.enc --output=PLIK.sqlite
      php restore-backup.php --env=.env  --input=PLIK.sqlite.enc --output=PLIK.sqlite

    Opcje:
      --key=HEX64      Klucz szyfrowania (64 znaki hex)
      --env=PLIK       Wczytaj BACKUP_ENCRYPT_KEY z pliku .env
      --input=PLIK     Zaszyfrowany backup (.sqlite.enc)
      --output=PLIK    Docelowy plik SQLite
      --verify         Zweryfikuj odtworzony plik (.chk) — zamiast odszyfrowania
      --chk=PLIK       Plik .chk do weryfikacji (z --verify)
      --dry-run        Sprawdź czy plik wygląda na backup bez odszyfrowania
      --help           Ta pomoc

    HELP;
    exit(0);
}

// ── Kolory (tylko gdy terminal) ───────────────────────────────────────────────
$isTty = function_exists('posix_isatty') && posix_isatty(STDOUT);
function clr(string $c, string $msg): string {
    global $isTty;
    if (!$isTty) return $msg;
    $codes = ['green' => "\033[32m", 'red' => "\033[31m", 'yellow' => "\033[33m", 'cyan' => "\033[36m", 'reset' => "\033[0m"];
    return ($codes[$c] ?? '') . $msg . $codes['reset'];
}
function ok(string $msg): void   { echo '  ' . clr('green',  '[OK] ') . $msg . PHP_EOL; }
function err(string $msg): void  { echo ' '  . clr('red',    '[ERR]') . ' ' . $msg . PHP_EOL; }
function inf(string $msg): void  { echo ' '  . clr('cyan',   '[INF]') . ' ' . $msg . PHP_EOL; }
function warn(string $msg): void { echo ''   . clr('yellow', '[WARN]') . ' ' . $msg . PHP_EOL; }

// ── Tryb verify ───────────────────────────────────────────────────────────────
if (isset($opts['verify'])) {
    $input = (string) ($opts['input'] ?? '');
    $chk   = (string) ($opts['chk']   ?? '');

    if (!$input || !is_file($input)) {
        err("Plik --input nie istnieje: $input"); exit(1);
    }
    $chkFile = $chk ?: preg_replace('/\.sqlite$/', '.chk', $input);
    if (!$chkFile || !is_file($chkFile)) {
        err("Plik .chk nie znaleziony: " . ($chkFile ?: 'brak')); exit(1);
    }

    $chkData = json_decode((string) file_get_contents($chkFile), true);
    if (!is_array($chkData) || empty($chkData['sha256'])) {
        err("Plik .chk nieprawidłowy lub uszkodzony."); exit(1);
    }

    $actual = hash('sha256', (string) file_get_contents($input));
    $expected = (string) $chkData['sha256'];

    echo PHP_EOL;
    inf("Weryfikacja integralności: $input");
    inf("Oczekiwany SHA-256 (z .chk): $expected");
    inf("Rzeczywisty SHA-256:         $actual");
    echo PHP_EOL;

    if (hash_equals($expected, $actual)) {
        ok("Plik jest IDENTYCZNY z oryginałem backupu — restore OK");
        if (!empty($chkData['key_id'])) ok("key_id: " . $chkData['key_id']);
        if (!empty($chkData['created'])) ok("Backup z: " . $chkData['created']);
    } else {
        err("SHA-256 NIE PASUJE — plik jest uszkodzony lub podmieniony!");
        exit(1);
    }
    exit(0);
}

// ── Dry-run ───────────────────────────────────────────────────────────────────
if (isset($opts['dry-run'])) {
    $input = (string) ($opts['input'] ?? '');
    if (!$input || !is_file($input)) { err("--input wymagany"); exit(1); }
    $header = file_get_contents($input, false, null, 0, 4);
    if ($header === 'CRMB') {
        ok("Plik wygląda na zaszyfrowany backup CRM (nagłówek CRMB)");
    } elseif ($header === 'SQLi') {
        warn("Plik wygląda na NIEZASZYFROWANY SQLite — brak szyfrowania lub już odszyfrowany");
    } else {
        err("Nieznany format: " . bin2hex((string)$header));
        exit(1);
    }
    ok("Rozmiar: " . number_format((int)filesize($input)) . " bajtów");
    exit(0);
}

// ── Tryb odszyfrowania ────────────────────────────────────────────────────────
$inputFile  = (string) ($opts['input']  ?? '');
$outputFile = (string) ($opts['output'] ?? '');

if (!$inputFile) { err("--input jest wymagany"); exit(1); }
if (!$outputFile) {
    $outputFile = preg_replace('/\.enc$/', '', $inputFile);
    if ($outputFile === $inputFile) $outputFile = $inputFile . '.decrypted.sqlite';
    warn("--output nie podany, używam: $outputFile");
}

if (!is_file($inputFile)) { err("Plik wejściowy nie istnieje: $inputFile"); exit(1); }

// Klucz
$keyHex = '';
if (!empty($opts['key'])) {
    $keyHex = trim((string) $opts['key']);
} elseif (!empty($opts['env'])) {
    $envFile = (string) $opts['env'];
    if (!is_file($envFile)) { err("Plik .env nie istnieje: $envFile"); exit(1); }
    foreach (file($envFile) ?: [] as $line) {
        $line = trim($line);
        if (str_starts_with($line, 'BACKUP_ENCRYPT_KEY=')) {
            $keyHex = trim(substr($line, strlen('BACKUP_ENCRYPT_KEY=')));
            break;
        }
    }
    if (!$keyHex) { err("BACKUP_ENCRYPT_KEY nie znaleziony w $envFile"); exit(1); }
} else {
    // Zapytaj interaktywnie
    if ($isTty) {
        echo clr('cyan', ' [INF]') . " Podaj klucz szyfrowania (64 znaki hex): ";
        $keyHex = trim((string)fgets(STDIN));
    } else {
        err("Podaj --key=HEX lub --env=PLIK"); exit(1);
    }
}

if (strlen($keyHex) !== 64 || !ctype_xdigit($keyHex)) {
    err("Klucz musi mieć dokładnie 64 znaki hex. Podany: " . strlen($keyHex) . " znaków.");
    exit(1);
}

putenv('BACKUP_ENCRYPT_KEY=' . $keyHex);
putenv('BACKUP_ENCRYPT=1');

require dirname(__DIR__) . '/bootstrap-cli.php';

echo PHP_EOL;
inf("Input:  $inputFile (" . number_format((int)filesize($inputFile)) . " B)");
inf("Output: $outputFile");
inf("Klucz:  " . substr($keyHex, 0, 8) . "..." . substr($keyHex, -8) . " (pokazuję 8+8 znaków)");
echo PHP_EOL;

$data = @file_get_contents($inputFile);
if ($data === false) { err("Nie można wczytać pliku: $inputFile"); exit(1); }

if (substr($data, 0, 4) === 'CRMB') {
    try {
        $plain = \Crm\Backup::decrypt($data);
    } catch (\Throwable $e) {
        err("Błąd odszyfrowania: " . $e->getMessage());
        exit(1);
    }
    ok("Odszyfrowanie OK (" . number_format(strlen($plain)) . " B)");
} elseif (substr($data, 0, 6) === 'SQLite') {
    warn("Plik nie jest zaszyfrowany — kopiuję bez zmian");
    $plain = $data;
} else {
    err("Nieznany format (oczekiwano CRMB lub SQLite)");
    exit(1);
}

// Sprawdź czy to SQLite
if (substr($plain, 0, 6) !== 'SQLite') {
    warn("Odszyfrowane dane nie wyglądają jak SQLite — sprawdź czy użyto właściwego klucza");
}

// Sprawdź czy output nie nadpisze ważnego pliku
if (is_file($outputFile)) {
    if ($isTty) {
        echo clr('yellow', '[WARN]') . " Plik $outputFile już istnieje. Nadpisać? [t/N]: ";
        $conf = trim((string)fgets(STDIN));
        if (strtolower($conf) !== 't' && strtolower($conf) !== 'tak') {
            inf("Anulowano. Użyj innej nazwy --output."); exit(0);
        }
    } else {
        warn("Nadpisuję istniejący plik: $outputFile");
    }
}

// Zapisz
if (file_put_contents($outputFile, $plain) === false) {
    err("Nie można zapisać: $outputFile"); exit(1);
}
chmod($outputFile, 0600);

ok("Zapisano: $outputFile");

// Weryfikacja SHA-256 z .chk
$chkFile = preg_replace('/\.sqlite\.enc$/', '.chk', $inputFile);
if (is_file($chkFile)) {
    $chkData = json_decode((string) file_get_contents($chkFile), true);
    if (is_array($chkData) && !empty($chkData['sha256'])) {
        $actualSha = hash('sha256', $plain);
        if (hash_equals((string)$chkData['sha256'], $actualSha)) {
            ok("SHA-256 z pliku .chk pasuje — restore kompletny i zweryfikowany");
            if (!empty($chkData['key_id'])) ok("key_id: " . $chkData['key_id']);
            if (!empty($chkData['created'])) ok("Backup z: " . $chkData['created']);
        } else {
            err("SHA-256 NIE PASUJE do .chk — plik może być uszkodzony lub podmieniony!");
            exit(1);
        }
    }
} else {
    warn("Plik .chk nie znaleziony ($chkFile) — brak automatycznej weryfikacji SHA-256");
    inf("Możesz zweryfikować ręcznie: php restore-backup.php --verify --input=$outputFile --chk=PLIK.chk");
}

echo PHP_EOL;
inf("Następne kroki:");
echo "  1. Sprawdź bazę: sqlite3 $outputFile '.tables'\n";
echo "  2. Uruchom aplikację z nowym plikiem: APP_DATA_DIR=... php index.php\n";
echo "  3. Wykonaj cron backup-test: curl -H 'X-Cron-Secret: \$CRON_SECRET' .../api/cron/backup-test\n";
echo PHP_EOL;
ok("Restore zakończony pomyślnie.");
