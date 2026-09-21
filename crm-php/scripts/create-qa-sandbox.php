<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
    exit;
}

/**
 * Pusta baza CRM — zero leadów, konto testera (domyślnie admin).
 *
 * Przykład:
 *   php scripts/create-qa-sandbox.php \
 *     --output=data/crm.sqlite \
 *     --email=tester@twojadomena.pl \
 *     --password="Test-CRM-2026!" \
 *     --force
 */
require dirname(__DIR__) . '/bootstrap-cli.php';

$opts = getopt('', [
    'output:',
    'email:',
    'name:',
    'password:',
    'role:',
    'force',
    'help',
]);

if (isset($opts['help'])) {
    echo <<<HELP

CRM — pusta baza QA (zero leadów)

Użycie:
  php scripts/create-qa-sandbox.php [opcje]

Opcje:
  --output=PLIK       Docelowa baza (domyślnie: data/crm-sandbox.sqlite)
  --email=EMAIL       Konto testera (domyślnie: tester@example.com)
  --name=IMIE         Wyświetlana nazwa (domyślnie: Tester QA)
  --role=admin|koordynator|handlowiec   (domyślnie: admin)
  --password=HASLO    Hasło logowania (domyślnie: Test-CRM-2026!)
  --force             Nadpisz istniejący plik --output
  --help              Ta pomoc

HELP;
    exit(0);
}

$root = CRM_ROOT;
$output = (string) ($opts['output'] ?? 'data/crm-sandbox.sqlite');
if (!str_starts_with($output, '/') && !preg_match('/^[A-Za-z]:/', $output)) {
    $output = $root . '/' . ltrim($output, '/');
}

$email = (string) ($opts['email'] ?? 'tester@example.com');
$name = (string) ($opts['name'] ?? 'Tester QA');
$role = (string) ($opts['role'] ?? 'admin');
$password = (string) ($opts['password'] ?? 'Test-CRM-2026!');

function inf(string $msg): void { echo '[INF] ' . $msg . PHP_EOL; }
function ok(string $msg): void { echo '[OK]  ' . $msg . PHP_EOL; }
function err(string $msg): void { echo '[ERR] ' . $msg . PHP_EOL; }

if (is_file($output)) {
    if (!isset($opts['force'])) {
        err("Plik $output istnieje — użyj --force aby nadpisać");
        exit(1);
    }
    if (!unlink($output)) {
        err("Nie można usunąć: $output");
        exit(1);
    }
}

try {
    inf('Tworzę pustą bazę QA…');
    $result = \Crm\QaSandbox::create($output, [
        'email' => $email,
        'name' => $name,
        'role' => $role,
        'password' => $password,
    ]);

    ok('Baza gotowa: ' . $output);
    inf('Leady: ' . $result['stats']['deals']);
    inf('Kontakty: ' . $result['stats']['contacts']);
    inf('Użytkownicy: ' . $result['stats']['users']);

    echo PHP_EOL;
    inf('Konto testera:');
    echo '  e-mail: ' . $result['account']['email'] . PHP_EOL;
    echo '  rola:   ' . $result['account']['role'] . PHP_EOL;
    echo '  hasło:  ' . $result['account']['password'] . PHP_EOL;

    echo PHP_EOL;
    inf('Następne kroki:');
    echo "  Lokalnie:  skopiuj \"$output\" → data/crm.sqlite" . PHP_EOL;
    echo "  Staging:   wgraj na osobną subdomenę + .env.sandbox.example → .env" . PHP_EOL;
} catch (Throwable $e) {
    err($e->getMessage());
    exit(1);
}
