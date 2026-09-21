<?php
declare(strict_types=1);
namespace Crm;
final class Config {
    public static function isProduction(): bool { return true; }
    public static function get(string $key, string $default = ''): string { return $default; }
    public static function sessionSecret(): string { return str_repeat('fixture-', 8); }
    public static function sessionSecretPrevious(): ?string { return null; }
}
$root = sys_get_temp_dir() . '/crm-qa-window-' . bin2hex(random_bytes(6));
mkdir($root . '/data', 0700, true);
define('CRM_ROOT', $root);
require __DIR__ . '/../lib/QaTestWindow.php';
require __DIR__ . '/../lib/Auth.php';
$path = $root . '/data/qa-test-window.json';
$n = 0;
function check(bool $ok, string $label): void { global $n; if (!$ok) throw new \RuntimeException($label); ++$n; echo "PASS $label\n"; }
try {
    check(QaTestWindow::window() === null, 'missing configuration keeps protections');
    $window = ['started_at'=>time()-2,'expires_at'=>time()+600,'skip_2fa'=>true,'admin_email'=>'admin@example.com','skip_lead_limits'=>true];
    file_put_contents($path, json_encode($window));
    check(QaTestWindow::forUser(['email'=>'admin@example.com']) !== null, 'authorized administrator can test');
    check(QaTestWindow::forUser(['email'=>'other@example.test']) === null, 'other users retain MFA');
    check(QaTestWindow::skipLeadLimits(), 'lead limits relaxed only during window');
    $token = Auth::createToken(['email'=>'admin@example.com']);
    check(Auth::readToken($token)['exp'] === $window['expires_at'], 'test session expires with window');
    unlink($path);
    check(Auth::readToken($token) === null, 'closing window invalidates test session immediately');
    foreach ([['started_at'=>time()-9000,'expires_at'=>time()+1],['started_at'=>time()+10,'expires_at'=>time()+60],['started_at'=>time()-60,'expires_at'=>time()-1]] as $times) {
        file_put_contents($path, json_encode(array_replace($window,$times)));
        check(QaTestWindow::window() === null, 'invalid or expired window fails closed');
    }
    file_put_contents($path, '{broken');
    check(QaTestWindow::window() === null, 'corrupt configuration fails closed');
    echo "PASS $n assertions\n";
} finally {
    if (is_file($path)) unlink($path);
    rmdir($root . '/data'); rmdir($root);
}
