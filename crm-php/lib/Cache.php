<?php
declare(strict_types=1);

namespace Crm;

/** Prosty cache plikowy (TTL) w data/cache - bez Redis. */
final class Cache
{
    public static function dir(): string
    {
        $dir = Config::dataDir() . '/cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        return $dir;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $file = self::path($key);
        if (!is_file($file)) {
            return $default;
        }
        $raw = @file_get_contents($file);
        if ($raw === false || $raw === '') {
            return $default;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['exp'], $data['v'])) {
            return $default;
        }
        if ((int) $data['exp'] < time()) {
            @unlink($file);
            return $default;
        }
        return $data['v'];
    }

    public static function set(string $key, mixed $value, int $ttlSec = 30): void
    {
        $ttlSec = max(1, $ttlSec);
        $payload = json_encode([
            'exp' => time() + $ttlSec,
            'v' => $value,
        ], JSON_UNESCAPED_UNICODE);
        if ($payload === false) {
            return;
        }
        @file_put_contents(self::path($key), $payload, LOCK_EX);
    }

    public static function forget(string $key): void
    {
        $file = self::path($key);
        if (is_file($file)) {
            @unlink($file);
        }
    }

    public static function forgetPrefix(string $prefix): void
    {
        foreach (glob(self::dir() . '/' . sha1($prefix) . '*.json') ?: [] as $f) {
            @unlink($f);
        }
        // also clear by scanning - keys are hashed; use bump token
        self::set('_bust_' . $prefix, time(), 86400 * 30);
    }

    public static function bustDeals(): void
    {
        self::set('deals_bust', (string) microtime(true), 86400 * 30);
        self::forget('sync_status_auto');
    }

    public static function dealsBustToken(): string
    {
        $t = self::get('deals_bust');
        return is_string($t) ? $t : '0';
    }

    private static function path(string $key): string
    {
        return self::dir() . '/' . hash('sha256', $key) . '.json';
    }
}
