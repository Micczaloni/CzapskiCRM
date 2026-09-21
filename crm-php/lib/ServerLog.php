<?php
declare(strict_types=1);

namespace Crm;

/** Lightweight server event logger - never throws. */
final class ServerLog
{
    public static function info(string $category, string $message, ?array $meta = null, ?string $userEmail = null, ?string $ip = null): void
    {
        self::write('info', $category, $message, $meta, $userEmail, $ip);
    }

    public static function warn(string $category, string $message, ?array $meta = null, ?string $userEmail = null, ?string $ip = null): void
    {
        self::write('warn', $category, $message, $meta, $userEmail, $ip);
    }

    public static function error(string $category, string $message, ?array $meta = null, ?string $userEmail = null, ?string $ip = null): void
    {
        self::write('error', $category, $message, $meta, $userEmail, $ip);
    }

    /** @param array<string,mixed>|null $meta */
    private static function write(string $level, string $category, string $message, ?array $meta, ?string $userEmail, ?string $ip): void
    {
        try {
            Db::logServerEvent($level, $category, $message, $meta, $userEmail, $ip);
        } catch (\Throwable) {
            /* never break the request */
        }
    }
}
