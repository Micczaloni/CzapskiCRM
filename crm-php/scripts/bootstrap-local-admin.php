<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
    exit;
}
/**
 * Local only: create first admin if users table is empty.
 * Refuses production.
 */
require __DIR__ . '/../bootstrap.php';

if (\Crm\Config::isProduction()) {
    fwrite(STDERR, "Refuse: production\n");
    exit(1);
}

$count = (int) \Crm\Db::pdo()->query('SELECT COUNT(*) FROM users')->fetchColumn();
if ($count > 0) {
    echo "users already exist ($count) — not creating admin\n";
    exit(0);
}

$email = 'admin@example.com';
$pass = \Crm\Config::localAuthPassword();
\Crm\Db::upsertUser([
    'email' => $email,
    'display_name' => 'Administrator',
    'role' => 'admin',
    'is_active' => 1,
]);
\Crm\Db::setUserPassword($email, $pass, false);
echo "created $email\n";
