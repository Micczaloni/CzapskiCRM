<?php
declare(strict_types=1);
namespace Crm;

/** A private, explicit test window. Missing/invalid/expired configuration fails closed. */
final class QaTestWindow
{
    public static function window(): ?array
    {
        $file = CRM_ROOT . '/data/qa-test-window.json';
        if (!is_file($file) || filesize($file) > 4096) return null;
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data)) return null;
        $start = $data['started_at'] ?? 0;
        $end = $data['expires_at'] ?? 0;
        if (!is_int($start) || !is_int($end) || $start > time() || $end <= time()
            || $end <= $start || $end - $start > 7200) return null;
        return $data;
    }

    public static function forUser(array $user): ?array
    {
        $window = self::window();
        $email = strtolower(trim((string) ($user['email'] ?? '')));
        return $window && ($window['skip_2fa'] ?? false) === true
            && $email === 'admin@example.com'
            && $email === strtolower((string) ($window['admin_email'] ?? '')) ? $window : null;
    }

    public static function skipLeadLimits(): bool
    {
        return (self::window()['skip_lead_limits'] ?? false) === true;
    }
}
