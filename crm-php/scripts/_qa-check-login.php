<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
    exit;
}
require __DIR__ . '/../bootstrap.php';
$email = 'admin@example.com';
$pass = 'local-crm-demo';
$user = \Crm\Db::findUserByEmail($email);
$ok = \Crm\Password::verify($pass, $user['password_hash'] ?? null);
echo ($ok ? "password_ok\n" : "password_bad\n");
$dir = \Crm\Config::dataDir() . '/ratelimit';
$n = is_dir($dir) ? count(glob($dir . '/*.json') ?: []) : 0;
echo "ratelimit_files=$n\n";
