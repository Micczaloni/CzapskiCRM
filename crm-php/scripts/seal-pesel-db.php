<?php
declare(strict_types=1);

/**
 * CLI: zaszyfruj PESEL w wskazanej bazie kluczami z wskazanego .env (prod).
 * Usage: php scripts/seal-pesel-db.php --db=PATH --env=PATH
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$opts = getopt('', ['db:', 'env:']);
$dbPath = (string) ($opts['db'] ?? getenv('CRM_SQLITE_PATH') ?: '');
$envPath = (string) ($opts['env'] ?? '');
if ($dbPath === '' || !is_file($dbPath)) {
    fwrite(STDERR, "Need --db=... existing sqlite\n");
    exit(1);
}
if ($envPath === '' || !is_file($envPath)) {
    fwrite(STDERR, "Need --env=... prod .env with DATA_AT_REST keys\n");
    exit(1);
}

// Najpierw wczytaj klucze prod do środowiska, zanim Config::load() weźmie lokalne .env
foreach (file($envPath, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
    $line = trim($line);
    if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
        continue;
    }
    [$k, $v] = array_map('trim', explode('=', $line, 2));
    if ($k === '') {
        continue;
    }
    if (
        (str_starts_with($v, '"') && str_ends_with($v, '"')) ||
        (str_starts_with($v, "'") && str_ends_with($v, "'"))
    ) {
        $v = substr($v, 1, -1);
    }
    putenv("$k=$v");
    $_ENV[$k] = $v;
}

require __DIR__ . '/../bootstrap-cli.php';

use Crm\AtRestCrypto;
use Crm\Config;
use Crm\Db;
use Crm\DealFields;
use Crm\FeatureSchema;

// Nadpisz Config::$env wartościami z prod .env (lokalne .env właśnie je nadpisało).
$ref = new ReflectionClass(Config::class);
$prop = $ref->getProperty('env');
$prop->setAccessible(true);
/** @var array<string,string> $env */
$env = $prop->getValue();
foreach (file($envPath, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
    $line = trim($line);
    if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
        continue;
    }
    [$k, $v] = array_map('trim', explode('=', $line, 2));
    if ($k === '') {
        continue;
    }
    if (
        (str_starts_with($v, '"') && str_ends_with($v, '"')) ||
        (str_starts_with($v, "'") && str_ends_with($v, "'"))
    ) {
        $v = substr($v, 1, -1);
    }
    $env[$k] = $v;
    putenv("$k=$v");
    $_ENV[$k] = $v;
}
$prop->setValue(null, $env);

echo 'DATA_AT_REST=' . Config::get('DATA_AT_REST', '0') . "\n";
echo 'AtRestCrypto.enabled=' . (AtRestCrypto::enabled() ? '1' : '0') . "\n";
if (!AtRestCrypto::enabled()) {
    fwrite(STDERR, "AtRestCrypto disabled — abort\n");
    exit(1);
}

Db::connectFile($dbPath);
Db::setAppMeta('seal_sensitive_custom_fields_v1', '');

$fs = new ReflectionClass(FeatureSchema::class);
$m = $fs->getMethod('sealSensitiveCustomFieldsOnce');
$m->setAccessible(true);
$m->invoke(null);

echo 'seal_meta=' . Db::getAppMeta('seal_sensitive_custom_fields_v1', '') . "\n";

$plain = 0;
$enc = 0;
$hash = 0;
$st = Db::pdo()->query('SELECT id, custom_fields, pesel_hash FROM deals WHERE custom_fields LIKE \'%1763562597019%\'');
foreach ($st as $row) {
    $fields = json_decode((string) $row['custom_fields'], true) ?: [];
    $v = (string) ($fields['UF_CRM_DEAL_1763562597019'] ?? '');
    if (str_starts_with($v, 'CRMD')) {
        $enc++;
    } elseif ($v !== '') {
        $plain++;
        echo 'still_plain #' . $row['id'] . ' len=' . strlen($v) . "\n";
    }
    if (!empty($row['pesel_hash'])) {
        $hash++;
    }
}
echo "pesel_plain={$plain} pesel_enc={$enc} with_hash={$hash}\n";
echo "Done.\n";
