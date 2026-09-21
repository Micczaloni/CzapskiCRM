<?php
declare(strict_types=1);
namespace Crm;
final class Config {
    public static string $origins = 'https://*.example.com';
    public static function get(string $key, string $default = ''): string { return $key === 'PUBLIC_FORM_ORIGINS' ? self::$origins : $default; }
    public static function publicBaseUrl(): string { return 'https://crm.example.com'; }
    public static function isProduction(): bool { return true; }
}
require __DIR__ . '/../lib/PublicLeadCapture.php';
foreach (['https://sales.example.com' => true, 'https://academy.example.com' => true, 'https://crm.example.com' => true, 'http://sales.example.com' => false, 'https://sales.example.com.evil.example' => false, 'https://evil.example' => false] as $origin => $expected) {
    if (PublicLeadCapture::originAllowed($origin) !== $expected) throw new \RuntimeException($origin);
}
Config::$origins = '';
if (PublicLeadCapture::allowedOrigins() !== [] || PublicLeadCapture::originAllowed('https://sales.example.com')) throw new \RuntimeException('Empty configuration must fail closed');
echo "PASS public form origin allowlist and fail-closed configuration\n";
