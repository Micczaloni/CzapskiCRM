<?php
declare(strict_types=1);

/**
 * Przywróć niepuste custom_fields z backupu DB, potem zaszyfruj PESEL kluczami z --env.
 *
 * php scripts/restore-custom-fields-and-seal.php --current=CUR.sqlite --backup=BAK.sqlite --env=prod.env
 */
if (PHP_SAPI !== 'cli') {
    exit;
}

$opts = getopt('', ['current:', 'backup:', 'env:']);
$current = (string) ($opts['current'] ?? '');
$backup = (string) ($opts['backup'] ?? '');
$envPath = (string) ($opts['env'] ?? '');
foreach ([$current, $backup, $envPath] as $p) {
    if ($p === '' || !is_file($p)) {
        fwrite(STDERR, "Need --current= --backup= --env= existing files\n");
        exit(1);
    }
}

foreach (file($envPath, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
    $line = trim($line);
    if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
        continue;
    }
    [$k, $v] = array_map('trim', explode('=', $line, 2));
    if ($k === '') {
        continue;
    }
    if ((str_starts_with($v, '"') && str_ends_with($v, '"')) || (str_starts_with($v, "'") && str_ends_with($v, "'"))) {
        $v = substr($v, 1, -1);
    }
    putenv("$k=$v");
    $_ENV[$k] = $v;
}

require __DIR__ . '/../bootstrap-cli.php';

use Crm\AtRestCrypto;
use Crm\Config;
use Crm\Db;
use Crm\FeatureSchema;

$ref = new ReflectionClass(Config::class);
$prop = $ref->getProperty('env');
$prop->setAccessible(true);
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
    if ((str_starts_with($v, '"') && str_ends_with($v, '"')) || (str_starts_with($v, "'") && str_ends_with($v, "'"))) {
        $v = substr($v, 1, -1);
    }
    $env[$k] = $v;
    putenv("$k=$v");
    $_ENV[$k] = $v;
}
$prop->setValue(null, $env);

echo 'AtRestCrypto.enabled=' . (AtRestCrypto::enabled() ? '1' : '0') . "\n";
if (!AtRestCrypto::enabled()) {
    fwrite(STDERR, "At-rest crypto off — abort\n");
    exit(1);
}

$bak = new PDO('sqlite:' . $backup);
$bak->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
Db::connectFile($current);
$upd = Db::pdo()->prepare('UPDATE deals SET custom_fields = ? WHERE id = ?');

$restored = 0;
$st = $bak->query('SELECT id, custom_fields FROM deals WHERE custom_fields IS NOT NULL AND length(custom_fields) > 2');
foreach ($st as $row) {
    $id = (int) $row['id'];
    $cfBak = (string) $row['custom_fields'];
    $cur = Db::pdo()->prepare('SELECT custom_fields FROM deals WHERE id = ?');
    $cur->execute([$id]);
    $cfCur = (string) ($cur->fetchColumn() ?: '');
    if (strlen($cfCur) >= strlen($cfBak)) {
        continue; // current looks fine / larger
    }
    // Przywróć gdy current puste lub wyraźnie ucięte
    if ($cfCur === '' || strlen($cfCur) < 20) {
        $upd->execute([$cfBak, $id]);
        $restored++;
    }
}
echo "restored_custom_fields={$restored}\n";

Db::setAppMeta('seal_sensitive_custom_fields_v1', '');
$fs = new ReflectionClass(FeatureSchema::class);
$m = $fs->getMethod('sealSensitiveCustomFieldsOnce');
$m->setAccessible(true);
$m->invoke(null);
echo 'seal_meta=' . Db::getAppMeta('seal_sensitive_custom_fields_v1', '') . "\n";

$plain = 0;
$enc = 0;
$st = Db::pdo()->query("SELECT id, custom_fields FROM deals WHERE custom_fields LIKE '%1763562597019%'");
foreach ($st as $row) {
    $fields = json_decode((string) $row['custom_fields'], true) ?: [];
    $v = (string) ($fields['UF_CRM_DEAL_1763562597019'] ?? '');
    if (str_starts_with($v, 'CRMD')) {
        $enc++;
    } elseif ($v !== '') {
        $plain++;
        echo 'plain #' . $row['id'] . ' len=' . strlen($v) . "\n";
    }
}
$hash = (int) Db::pdo()->query("SELECT COUNT(*) FROM deals WHERE pesel_hash IS NOT NULL AND pesel_hash != ''")->fetchColumn();
echo "pesel_plain={$plain} pesel_enc={$enc} pesel_hash_rows={$hash}\n";
echo "Done.\n";
