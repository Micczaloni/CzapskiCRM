<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
    exit;
}
require __DIR__ . '/../bootstrap.php';
foreach (Crm\Db::pdo()->query('SELECT email, role, is_active, substr(password_hash,1,12) AS h FROM users ORDER BY email') as $r) {
    echo $r['email'] . "\t" . $r['role'] . "\t" . $r['is_active'] . "\t" . $r['h'] . PHP_EOL;
}
