<?php
declare(strict_types=1);

/**
 * Jednorazowe sprzątanie: osierocone kontakty + nieszyfrowane backupy + ACK alertów.
 *
 * Użycie (CLI, z katalogu crm-php):
 *   php scripts/audit-cleanup-2026-09-10.php --ack-alerts
 *   php scripts/audit-cleanup-2026-09-10.php --ack-alerts --skip-backups
 *   php scripts/audit-cleanup-2026-09-10.php --ack-alerts --delete-plain-backups
 *
 * Opcjonalnie: CRM_SQLITE_PATH=/path/to/crm.sqlite
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    echo 'Not found';
    exit;
}

require __DIR__ . '/../bootstrap-cli.php';

use Crm\Backup;
use Crm\Db;
use Crm\DealLifecycle;
use Crm\SecurityLog;

$dbPath = getenv('CRM_SQLITE_PATH');
if (is_string($dbPath) && $dbPath !== '') {
    Db::connectFile($dbPath);
    echo "Using CRM_SQLITE_PATH={$dbPath}\n";
}

$ackAlerts = in_array('--ack-alerts', $argv, true);
$deletePlain = in_array('--delete-plain-backups', $argv, true);
$skipBackups = in_array('--skip-backups', $argv, true);

echo "=== Audit cleanup 2026-09-10 ===\n";

$orphans = DealLifecycle::purgeOrphanContacts('cli:audit-cleanup');
echo 'Orphan contacts deleted: ' . $orphans['deleted'] . "\n";
if ($orphans['ids'] !== []) {
    echo '  IDs: ' . implode(', ', $orphans['ids']) . "\n";
}

if (!$skipBackups) {
    $backups = Backup::securePlaintextBackups($deletePlain);
    echo 'Plain backups encrypted: ' . $backups['encrypted'] . ', deleted: ' . $backups['deleted'] . "\n";
    foreach ($backups['errors'] as $err) {
        echo "  ERR: {$err}\n";
    }
} else {
    echo "Plain backups: skipped (--skip-backups)\n";
}

if ($ackAlerts) {
    $n = SecurityLog::markAllReviewed('cli:audit-cleanup');
    echo "Security alerts marked reviewed: {$n}\n";
} else {
    echo "Security alerts: skip (pass --ack-alerts to mark all reviewed)\n";
    echo '  Unreviewed now: ' . SecurityLog::unreviewed() . "\n";
}

echo "Done.\n";
