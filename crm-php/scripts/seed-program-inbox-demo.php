<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    echo "Not found\n";
    exit;
}

require dirname(__DIR__) . '/bootstrap.php';

use Crm\ProgramInboxSeed;

$by = (string) (getenv('SEED_BY') ?: 'office@example.com');
$result = ProgramInboxSeed::run($by);

echo ($result['message'] ?? 'Done') . PHP_EOL;
foreach ($result['created'] ?? [] as $row) {
    echo '  #' . ($row['id'] ?? '?') . ' [' . ($row['slug'] ?? '') . '] ' . ($row['label'] ?? '') . PHP_EOL;
}
exit(empty($result['ok']) ? 1 : 0);
