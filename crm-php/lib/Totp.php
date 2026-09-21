<?php
declare(strict_types=1);

namespace Crm;

/** TOTP (RFC 6238) - Google Authenticator / Authy, bez zewnętrznego API. */
final class Totp
{
    private const PERIOD = 30;
    private const DIGITS = 6;
    private const ALGO = 'sha1';

    public static function generateSecret(int $bytes = 20): string
    {
        return self::base32Encode(random_bytes($bytes));
    }

    public static function provisioningUri(string $secret, string $email, string $issuer = 'CzapskiCRM'): string
    {
        $label = rawurlencode($issuer . ':' . $email);
        $q = http_build_query([
            'secret' => $secret,
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => self::DIGITS,
            'period' => self::PERIOD,
        ], '', '&', PHP_QUERY_RFC3986);
        return 'otpauth://totp/' . $label . '?' . $q;
    }

    public static function code(string $secret, ?int $time = null): string
    {
        $time ??= time();
        $counter = intdiv($time, self::PERIOD);
        $key = self::base32Decode($secret);
        $bin = pack('N*', 0, $counter);
        $hash = hash_hmac(self::ALGO, $bin, $key, true);
        $offset = ord($hash[strlen($hash) - 1]) & 0x0f;
        $truncated = (
            ((ord($hash[$offset]) & 0x7f) << 24)
            | ((ord($hash[$offset + 1]) & 0xff) << 16)
            | ((ord($hash[$offset + 2]) & 0xff) << 8)
            | (ord($hash[$offset + 3]) & 0xff)
        ) % (10 ** self::DIGITS);
        return str_pad((string) $truncated, self::DIGITS, '0', STR_PAD_LEFT);
    }

    public static function verify(string $secret, string $code, int $window = 1): bool
    {
        return self::verifyWithStep($secret, $code, $window) !== null;
    }

    /** Zwraca numer kroku TOTP (counter) przy poprawnym kodzie — do ochrony przed replay. */
    public static function verifyWithStep(string $secret, string $code, int $window = 1): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (!preg_match('/^\d{6}$/', $code)) {
            return null;
        }
        $now = time();
        for ($i = -$window; $i <= $window; $i++) {
            $t = $now + $i * self::PERIOD;
            $expected = self::code($secret, $t);
            if (hash_equals($expected, $code)) {
                return intdiv($t, self::PERIOD);
            }
        }
        return null;
    }

    /** @return list<string> */
    public static function generateBackupCodes(int $n = 8): array
    {
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = strtoupper(bin2hex(random_bytes(4)));
        }
        return $out;
    }

    /** @param list<string> $codes */
    public static function hashBackupCodes(array $codes): string
    {
        $hashes = array_map(static fn (string $c) => hash('sha256', strtoupper(trim($c))), $codes);
        return json_encode(array_values($hashes), JSON_UNESCAPED_UNICODE) ?: '[]';
    }

    /** @return array{ok:bool,remaining:?string} */
    public static function consumeBackupCode(string $storedJson, string $code): array
    {
        $hashes = json_decode($storedJson, true);
        if (!is_array($hashes)) {
            return ['ok' => false, 'remaining' => null];
        }
        $needle = hash('sha256', strtoupper(preg_replace('/\s+/', '', $code) ?? ''));
        $found = false;
        $left = [];
        foreach ($hashes as $h) {
            if (!$found && is_string($h) && hash_equals($h, $needle)) {
                $found = true;
                continue;
            }
            $left[] = $h;
        }
        if (!$found) {
            return ['ok' => false, 'remaining' => null];
        }
        return ['ok' => true, 'remaining' => json_encode(array_values($left), JSON_UNESCAPED_UNICODE) ?: '[]'];
    }

    private static function base32Encode(string $data): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split($data) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            if (strlen($chunk) < 5) {
                $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            }
            $out .= $alphabet[bindec($chunk)];
        }
        return $out;
    }

    private static function base32Decode(string $b32): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper(preg_replace('/[^A-Z2-7]/', '', $b32) ?? '');
        $bits = '';
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $v = strpos($alphabet, $b32[$i]);
            if ($v === false) {
                continue;
            }
            $bits .= str_pad(decbin($v), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $chunk) {
            if (strlen($chunk) === 8) {
                $out .= chr(bindec($chunk));
            }
        }
        return $out;
    }
}
