<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
    exit;
}
/**
 * QA: set known test passwords (local only). Run once before suite.
 */
require __DIR__ . '/../bootstrap.php';

if (\Crm\Config::isProduction()) {
    fwrite(STDERR, "Refuse: production\n");
    exit(1);
}

$pass = 'QaTest!2026Hub';
$targets = [
    'admin@example.com' => 'admin',
    'bb@example.com' => 'handlowiec',
];
foreach ($targets as $email => $role) {
    $u = \Crm\Db::findUserByEmail($email);
    if (!$u) {
        echo "missing $email\n";
        continue;
    }
    \Crm\Db::setUserPassword($email, $pass, false);
    // clear force password / ensure active
    \Crm\Db::pdo()->prepare('UPDATE users SET is_active=1, must_change_password=0, role=? WHERE email=?')
        ->execute([$role === 'admin' ? 'admin' : 'handlowiec', strtolower($email)]);
    $ok = \Crm\Password::verify($pass, \Crm\Db::findUserByEmail($email)['password_hash'] ?? null);
    echo "$email set ok=" . ($ok ? '1' : '0') . PHP_EOL;
}
echo "PASS=$pass\n";
