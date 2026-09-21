<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
    exit;
}

/**
 * @deprecated Użyj scripts/create-qa-sandbox.php — pusta baza bez leadów (zalecane).
 *
 * Przygotowanie anonimowej kopii bazy CRM dla testera QA.
 *
 * ZAWSZE pracuje na KOPII — nigdy nie modyfikuje --input w miejscu (chyba że --input == --output i --force).
 *
 * Przykład (lokalnie, po pobraniu backupu z serwera):
 *   php scripts/anonymize-sandbox.php \
 *     --input=data/backups/crm-restored.sqlite \
 *     --output=data/crm-sandbox.sqlite \
 *     --mode=demo \
 *     --password="Test-CRM-2026!" \
 *     --tester-email=tester@twojadomena.pl
 *
 * Następnie podmień aktywną bazę (lokalnie):
 *   cp data/crm-sandbox.sqlite data/crm.sqlite
 *
 * Na osobnym subdomenie staging (np. crm-test.example.com):
 *   1. Wgraj kod CRM (npm run release) na osobny katalog
 *   2. Wgraj crm-sandbox.sqlite jako data/crm.sqlite
 *   3. Skopiuj .env.sandbox.example → .env i ustaw CRM_PUBLIC_URL
 *   4. NIE wgrywaj prawdziwego .env produkcyjnego
 */
require dirname(__DIR__) . '/bootstrap-cli.php';

$opts = getopt('', [
    'input:',
    'output:',
    'mode:',
    'password:',
    'tester-email:',
    'force',
    'help',
]);

if (isset($opts['help']) || empty($opts['input'])) {
    echo <<<HELP

CRM — anonimizacja bazy do testów (RODO / sandbox QA)

Użycie:
  php scripts/anonymize-sandbox.php --input=PLIK.sqlite --output=PLIK-sandbox.sqlite [opcje]

Opcje:
  --input=PLIK           Źródłowa baza (backup prod lub crm.sqlite) — NIE jest modyfikowana
  --output=PLIK          Docelowa baza sandbox (domyślnie: data/crm-sandbox.sqlite)
  --mode=demo|deep       demo = syntetyczne dane testowe (domyślnie, zalecane dla QA)
                         deep = pełna anonimizacja [redacted] wg art. 17
  --password=HASLO       Hasło dla kont testowych (domyślnie: Test-CRM-2026!)
  --tester-email=EMAIL   Konto koordynatora testera (domyślnie: tester@example.com)
  --force                Nadpisz --output bez pytania
  --help                 Ta pomoc

Po uruchomieniu otrzymasz 3 konta:
  • tester (koordynator) — e-mail z --tester-email
  • sales@example.com (handlowiec)
  • admin@example.com (admin)
  Wszystkie mają to samo hasło (--password).

Co jest czyszczone:
  logi audytu, RODO, maile, aktywności handlowców, pliki załączników (wpisy w DB)

Staging na serwerze:
  1. Osobny katalog / subdomena (NIE crm.example.com produkcyjny)
  2. Wgraj wyłącznie crm-sandbox.sqlite + kod aplikacji
  3. .env z APP_ENV=development, wyłączone SMTP/IMAP, osobny SESSION_SECRET
  4. Przekaż testerowi URL + e-mail + hasło

HELP;
    exit(isset($opts['help']) ? 0 : 1);
}

$root = CRM_ROOT;
$input = (string) $opts['input'];
if (!str_starts_with($input, '/') && !preg_match('/^[A-Za-z]:/', $input)) {
    $input = $root . '/' . ltrim($input, '/');
}
$output = (string) ($opts['output'] ?? 'data/crm-sandbox.sqlite');
if (!str_starts_with($output, '/') && !preg_match('/^[A-Za-z]:/', $output)) {
    $output = $root . '/' . ltrim($output, '/');
}

$mode = (string) ($opts['mode'] ?? \Crm\AnonymizeSandbox::MODE_DEMO);
$password = (string) ($opts['password'] ?? 'Test-CRM-2026!');
$testerEmail = (string) ($opts['tester-email'] ?? 'tester@example.com');

$isTty = function_exists('posix_isatty') && posix_isatty(STDOUT);
function inf(string $msg): void { echo '[INF] ' . $msg . PHP_EOL; }
function ok(string $msg): void { echo '[OK]  ' . $msg . PHP_EOL; }
function err(string $msg): void { echo '[ERR] ' . $msg . PHP_EOL; }

if (!is_file($input)) {
    err("Brak pliku --input: $input");
    exit(1);
}

$realIn = realpath($input);
$realOut = realpath(dirname($output)) ?: dirname($output);
$outputReal = $realOut . DIRECTORY_SEPARATOR . basename($output);

if ($realIn && realpath($output) === $realIn && !isset($opts['force'])) {
    err('--input i --output wskazują ten sam plik. Użyj --force tylko jeśli świadomie nadpisujesz kopię roboczą.');
    exit(1);
}

if (is_file($output) && !isset($opts['force'])) {
    if ($isTty) {
        echo "Plik $output istnieje. Nadpisać? [t/N]: ";
        $conf = trim((string) fgets(STDIN));
        if (strtolower($conf) !== 't' && strtolower($conf) !== 'tak') {
            inf('Anulowano.');
            exit(0);
        }
    } else {
        err("Plik $output istnieje — użyj --force");
        exit(1);
    }
}

try {
    inf('Kopiuję bazę…');
    if ($realIn !== realpath($output)) {
        \Crm\AnonymizeSandbox::copyDatabase($input, $output);
    }
    ok('Kopia: ' . $output);

    inf("Anonimizacja (tryb: $mode)…");
    $result = \Crm\AnonymizeSandbox::run($output, [
        'mode' => $mode,
        'password' => $password,
        'tester_email' => $testerEmail,
    ]);

    echo PHP_EOL;
    ok('Sandbox gotowy.');
    foreach ($result['stats'] as $k => $v) {
        inf("$k: $v");
    }

    echo PHP_EOL;
    inf('Konta testowe (to samo hasło):');
    foreach ($result['accounts'] as $acc) {
        echo '  • ' . $acc['email'] . ' (' . $acc['role'] . ')' . PHP_EOL;
    }
    echo '  hasło: ' . $password . PHP_EOL;

    echo PHP_EOL;
    inf('Następne kroki:');
    echo "  Lokalnie:  cp \"$output\" data/crm.sqlite" . PHP_EOL;
    echo "  Staging:   wgraj $output jako data/crm.sqlite na osobną subdomenę" . PHP_EOL;
    echo "  Env:       skopiuj .env.sandbox.example → .env na stagingu" . PHP_EOL;
} catch (Throwable $e) {
    err($e->getMessage());
    exit(1);
}
