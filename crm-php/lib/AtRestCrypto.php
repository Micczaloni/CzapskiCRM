<?php
declare(strict_types=1);

namespace Crm;

/**
 * Szyfrowanie danych w spoczynku (AES-256-GCM) — kontakty, pliki upload.
 * Włącz: DATA_AT_REST=1 + DATA_AT_REST_KEY (hex 64) lub BACKUP_ENCRYPT_KEY.
 */
final class AtRestCrypto
{
    private const MAGIC      = 'CRMD';
    private const SALT_LEN   = 32;
    private const NONCE_LEN  = 12;
    private const HKDF_ENC   = 'crm-atrest-enc-v1';
    private const HKDF_MAC   = 'crm-atrest-mac-v1';

    public static function enabled(): bool
    {
        return Config::get('DATA_AT_REST', '0') === '1';
    }

    /** Zaszyfruj tekst (PII). Zwraca plaintext gdy wyłączone. */
    public static function sealString(string $plain): string
    {
        if (!self::enabled() || $plain === '') {
            return $plain;
        }
        return self::MAGIC . self::seal($plain);
    }

    /** Odszyfruj tekst; legacy plaintext przechodzi bez zmian. */
    public static function openString(string $stored): string
    {
        if ($stored === '' || !str_starts_with($stored, self::MAGIC)) {
            return $stored;
        }
        try {
            return self::open(substr($stored, strlen(self::MAGIC)));
        } catch (\Throwable) {
            return $stored;
        }
    }

    /** Zapisz zaszyfrowany plik (nadpisuje źródło jako .enc). */
    public static function sealFile(string $plainPath): string
    {
        if (!self::enabled()) {
            return $plainPath;
        }
        $data = file_get_contents($plainPath);
        if ($data === false) {
            throw new \RuntimeException('Nie można odczytać pliku do szyfrowania');
        }
        $encPath = preg_replace('/\.([a-z0-9]+)$/i', '.enc', $plainPath) ?: ($plainPath . '.enc');
        if ($encPath === $plainPath) {
            $encPath = $plainPath . '.enc';
        }
        file_put_contents($encPath, self::MAGIC . self::seal($data), LOCK_EX);
        @unlink($plainPath);
        @chmod($encPath, 0600);
        return $encPath;
    }

    /** Odczyt pliku (plain lub .enc). */
    public static function readFile(string $path): string
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException('Brak pliku');
        }
        if (!str_starts_with($raw, self::MAGIC)) {
            return $raw;
        }
        return self::open(substr($raw, strlen(self::MAGIC)));
    }

    public static function isEncryptedFile(string $storedName): bool
    {
        return str_ends_with(strtolower($storedName), '.enc');
    }

    private static function masterKey(): string
    {
        $hex = Config::get('DATA_AT_REST_KEY', '');
        if ($hex === '' || strlen($hex) !== 64 || !ctype_xdigit($hex)) {
            $hex = Config::get('BACKUP_ENCRYPT_KEY', '');
        }
        if (strlen($hex) === 64 && ctype_xdigit($hex)) {
            return hex2bin($hex) ?: random_bytes(32);
        }
        if (Config::isProduction()) {
            throw new \RuntimeException('DATA_AT_REST=1 wymaga DATA_AT_REST_KEY lub BACKUP_ENCRYPT_KEY (64 hex)');
        }
        return hash('sha256', Config::sessionSecret() . '|atrest-dev', true);
    }

    private static function hkdf(string $ikm, string $salt, string $info): string
    {
        $prk = hash_hmac('sha256', $ikm, $salt, true);
        return hash_hmac('sha256', $info . "\x01", $prk, true);
    }

    private static function seal(string $plaintext): string
    {
        $master = self::masterKey();
        $salt   = random_bytes(self::SALT_LEN);
        $nonce  = random_bytes(self::NONCE_LEN);
        $dkEnc  = self::hkdf($master, $salt, self::HKDF_ENC);
        $dkMac  = self::hkdf($master, $salt, self::HKDF_MAC);
        $tag    = '';
        $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $dkEnc, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($cipher === false || $tag === '') {
            throw new \RuntimeException('Błąd szyfrowania AES-256-GCM');
        }
        $body = $salt . $nonce . $cipher . $tag;
        return $body . hash_hmac('sha256', $body, $dkMac, true);
    }

    private static function open(string $blob): string
    {
        if (strlen($blob) < self::SALT_LEN + self::NONCE_LEN + 16 + 32) {
            throw new \RuntimeException('Nieprawidłowy blob');
        }
        $mac  = substr($blob, -32);
        $body = substr($blob, 0, -32);
        $salt = substr($body, 0, self::SALT_LEN);
        $dkMac = self::hkdf(self::masterKey(), $salt, self::HKDF_MAC);
        if (!hash_equals(hash_hmac('sha256', $body, $dkMac, true), $mac)) {
            throw new \RuntimeException('Integralność naruszona');
        }
        $offset = self::SALT_LEN;
        $nonce  = substr($body, $offset, self::NONCE_LEN);
        $offset += self::NONCE_LEN;
        $tag    = substr($body, -16);
        $cipher = substr($body, $offset, -16);
        $dkEnc  = self::hkdf(self::masterKey(), $salt, self::HKDF_ENC);
        $plain  = openssl_decrypt($cipher, 'aes-256-gcm', $dkEnc, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($plain === false) {
            throw new \RuntimeException('Błąd odszyfrowania');
        }
        return $plain;
    }
}
