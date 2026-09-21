<?php
declare(strict_types=1);

namespace Crm;

/**
 * Minimalizacja danych w logach (RODO art. 5) — nie psuje danych w CRM.
 */
final class Pii
{
    public static function redact(string $text): string
    {
        $text = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[email]', $text) ?? $text;
        $text = preg_replace('/(?<!\d)(?:\+?48)?[\s\-.]?\d(?:[\s\-.]?\d){8}(?!\d)/', '[tel]', $text) ?? $text;
        $text = preg_replace('/\b\d{11}\b/', '[pesel]', $text) ?? $text;
        $text = preg_replace('/\b\d{10}\b/', '[nip]', $text) ?? $text;
        return $text;
    }

    /**
     * @param array<string,mixed>|null $meta
     * @return array<string,mixed>|null
     */
    public static function scrubMeta(?array $meta): ?array
    {
        if ($meta === null) {
            return null;
        }
        $out = [];
        foreach ($meta as $k => $v) {
            $key = strtolower((string) $k);
            if (in_array($key, ['email', 'client_email', 'phone', 'client_phone', 'password', 'token', 'secret', 'nip', 'pesel'], true)) {
                $out[$k] = '[redacted]';
                continue;
            }
            if (is_string($v)) {
                $out[$k] = self::redact($v);
            } elseif (is_array($v)) {
                $out[$k] = self::scrubMeta($v);
            } else {
                $out[$k] = $v;
            }
        }
        return $out;
    }
}
