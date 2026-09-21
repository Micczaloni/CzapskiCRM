<?php
declare(strict_types=1);

namespace Crm;

/**
 * Password hashing: Argon2id (PHP 7.3+) z bcrypt jako fallback.
 *
 * Hierarchia weryfikacji:
 *   1. $argon2id$ — nowoczesny hash (nowe konta + automatyczna rehash po logowaniu)
 *   2. $2y$/$2a$/$2b$ — bcrypt (stare konta, rehashowane przy logowaniu)
 *   3. scrypt$ — wyłącznie migracja bootstrapowa (flaga ALLOW_SCRYPT_BOOTSTRAP=1)
 *   4. plaintext — wyłącznie dev (nigdy produkcja)
 *
 * Rekomendacja produkcyjna: PHP 8.x z Argon2id domyślnym algorytmem.
 */
final class Password
{
    /**
     * Parametry Argon2id — threads musi być 1 na wielu hostingach (PHP bez pthreads).
     * @return array{memory_cost:int,time_cost:int,threads:int}
     */
    private static function argonOptions(): array
    {
        return [
            'memory_cost' => 65536, // 64 MB
            'time_cost'   => 4,
            'threads'     => 1,
        ];
    }

    /**
     * Hashuje hasło algorytmem Argon2id (jeśli dostępny) lub bcrypt (fallback).
     * Argon2id = odporny na GPU i side-channel attacks (RFC 9106).
     */
    public static function hash(string $password): string
    {
        if (defined('PASSWORD_ARGON2ID')) {
            $hash = @password_hash($password, PASSWORD_ARGON2ID, self::argonOptions());
            if (is_string($hash) && $hash !== '') {
                return $hash;
            }
        }
        // Fallback: bcrypt z cost=12 (brak Argon2 albo hosting nie wspiera threads)
        $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
        if (!is_string($hash) || $hash === '') {
            throw new \RuntimeException('password_hash failed');
        }
        return $hash;
    }

    /**
     * Sprawdza czy hash wymaga aktualizacji (algorytm lub parametry).
     * Używać po udanej weryfikacji, aby automatycznie rehashować.
     */
    public static function needsRehash(string $stored): bool
    {
        if (defined('PASSWORD_ARGON2ID')) {
            return password_needs_rehash($stored, PASSWORD_ARGON2ID, self::argonOptions());
        }
        return password_needs_rehash($stored, PASSWORD_BCRYPT, ['cost' => 12]);
    }

    public static function verify(string $password, ?string $stored): bool
    {
        if ($stored === null || $stored === '') {
            if (Config::isProduction()) {
                return false;
            }
            return hash_equals(Config::localAuthPassword(), $password);
        }

        // Argon2id — preferowany
        if (str_starts_with($stored, '$argon2id$') || str_starts_with($stored, '$argon2i$')) {
            return password_verify($password, $stored);
        }

        // bcrypt — legacy, rehashowany przy następnym logowaniu
        if (str_starts_with($stored, '$2y$') || str_starts_with($stored, '$2a$') || str_starts_with($stored, '$2b$')) {
            return password_verify($password, $stored);
        }

        if (str_starts_with($stored, 'scrypt$')) {
            // Brak Node: scrypt nie jest weryfikowany kryptograficznie.
            if (Config::isProduction() && Config::get('ALLOW_SCRYPT_BOOTSTRAP') !== '1') {
                return false;
            }
            if (Config::get('ALLOW_SCRYPT_BOOTSTRAP') === '1' && hash_equals(Config::localAuthPassword(), $password)) {
                return true;
            }
            return false;
        }

        // legacy plaintext - never in production
        if (!Config::isProduction()) {
            return hash_equals($stored, $password) || hash_equals(Config::localAuthPassword(), $password);
        }

        return false;
    }

    public static function isScrypt(string $stored): bool
    {
        return str_starts_with($stored, 'scrypt$');
    }

    public static function isArgon2id(string $stored): bool
    {
        return str_starts_with($stored, '$argon2id$');
    }
}
