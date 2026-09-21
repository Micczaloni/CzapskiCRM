<?php
declare(strict_types=1);

namespace Crm;

/** Walidacja PESEL / NIP (PL). */
final class Validators
{
    public static function nip(string $nip): bool
    {
        $nip = preg_replace('/\D+/', '', $nip) ?? '';
        if (strlen($nip) !== 10) {
            return false;
        }
        $w = [6, 5, 7, 2, 3, 4, 5, 1, 7];
        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $sum += (int) $nip[$i] * $w[$i];
        }
        return $sum % 11 === (int) $nip[9];
    }

    /** PESEL: 11 cyfr + suma kontrolna + sensowna data urodzenia. */
    public static function pesel(string $pesel): bool
    {
        $pesel = preg_replace('/\D+/', '', trim($pesel)) ?? '';
        if (strlen($pesel) !== 11 || !ctype_digit($pesel)) {
            return false;
        }
        // Odrzuć oczywiste placeholdery (same cyfry).
        if (preg_match('/^(\d)\1{10}$/', $pesel)) {
            return false;
        }
        $w = [1, 3, 7, 9, 1, 3, 7, 9, 1, 3];
        $sum = 0;
        for ($i = 0; $i < 10; $i++) {
            $sum += (int) $pesel[$i] * $w[$i];
        }
        $check = (10 - ($sum % 10)) % 10;
        if ($check !== (int) $pesel[10]) {
            return false;
        }
        $yy = (int) substr($pesel, 0, 2);
        $mm = (int) substr($pesel, 2, 2);
        $dd = (int) substr($pesel, 4, 2);
        $century = match (true) {
            $mm >= 1 && $mm <= 12 => 1900,
            $mm >= 21 && $mm <= 32 => 2000,
            $mm >= 41 && $mm <= 52 => 2100,
            $mm >= 61 && $mm <= 72 => 2200,
            $mm >= 81 && $mm <= 92 => 1800,
            default => null,
        };
        if ($century === null) {
            return false;
        }
        $month = $mm % 20;
        if ($month < 1 || $month > 12) {
            return false;
        }
        $year = $century + $yy;
        return checkdate($month, $dd, $year);
    }

    /** @return ?string error message */
    public static function assertNip(?string $nip): ?string
    {
        $nip = trim((string) $nip);
        if ($nip === '') {
            return null;
        }
        return self::nip($nip) ? null : 'Nieprawidłowy NIP';
    }

    /** @return ?string error message */
    public static function assertPesel(?string $pesel): ?string
    {
        $pesel = trim((string) $pesel);
        if ($pesel === '') {
            return null;
        }
        return self::pesel($pesel) ? null : 'Nieprawidłowy PESEL (suma kontrolna / data)';
    }
}
