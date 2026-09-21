<?php
declare(strict_types=1);

namespace Crm;

/**
 * Reautentykacja przy operacjach wysokiego ryzyka (OWASP ASVS L2, req. 3.7.1).
 *
 * Operacje wymagające potwierdzenia hasłem/2FA w ciągu ostatnich REAUTH_TTL sekund:
 *  - anonimizacja/usunięcie leada (art. 17 RODO)
 *  - eksport wszystkich danych (bulk CSV/audit)
 *  - zmiana roli użytkownika
 *  - reset hasła innego użytkownika (admin)
 *  - usunięcie konta
 *  - akcje na danych RODO (erase, bulk)
 *
 * Mechanizm: cookie crm_reauth — HMAC(email + action + timestamp, SESSION_SECRET)
 * TTL domyślnie 300s (5 minut). Nie wymaga PHP session.
 */
final class ReauthGuard
{
    private const COOKIE = 'crm_reauth';

    /** Ważność potwierdzenia reautentykacji (sekundy). */
    public static function ttl(): int
    {
        return max(60, min(900, (int) Config::get('REAUTH_TTL', '300')));
    }

    /**
     * Operacje wysokiego ryzyka. Klucz = nazwa akcji, wartość = opis dla UI.
     * @return array<string,string>
     */
    public static function highRiskOps(): array
    {
        return [
            // ── Dane osobowe ──────────────────────────────────────────────
            'deal_anonymize'   => 'Anonimizacja danych leada (art. 17 RODO)',
            'deal_delete'      => 'Trwałe usunięcie leada',
            'rodo_erase'       => 'Anonimizacja z wniosku osoby (art. 17)',
            // ── Eksport ───────────────────────────────────────────────────
            'bulk_export'      => 'Masowy eksport danych (CSV)',
            'export_audit'     => 'Eksport logu audytowego',
            // ── Konto i role ──────────────────────────────────────────────
            'user_role_change' => 'Zmiana roli użytkownika',
            'user_delete'      => 'Usunięcie konta użytkownika',
            'user_pwd_reset'   => 'Reset hasła innego użytkownika',
            'password_change'  => 'Zmiana własnego hasła',
            'email_change'     => 'Zmiana adresu e-mail',
            'totp_disable'     => 'Wyłączenie weryfikacji 2FA',
            'totp_setup'       => 'Konfiguracja weryfikacji 2FA',
            'recovery_codes'   => 'Generowanie kodów odzyskiwania 2FA',
            // ── Backup ────────────────────────────────────────────────────
            'backup_download'  => 'Pobranie kopii zapasowej',
        ];
    }

    /**
     * Czy bieżąca sesja przeszła reautentykację dla danej akcji w ostatnim TTL?
     */
    public static function isConfirmed(string $email, string $action): bool
    {
        $raw = $_COOKIE[self::COOKIE] ?? '';
        if (!is_string($raw) || $raw === '') {
            return false;
        }
        $parts = explode('.', $raw, 2);
        if (count($parts) !== 2) {
            return false;
        }
        [$b64, $sig] = $parts;
        $expected = self::sign($b64);
        if (!hash_equals($expected, $sig)) {
            return false;
        }
        $json = base64_decode(strtr($b64, '-_', '+/'), true);
        if ($json === false) {
            return false;
        }
        $payload = json_decode($json, true);
        if (!is_array($payload)) {
            return false;
        }
        if ((string) ($payload['email'] ?? '') !== strtolower(trim($email))) {
            return false;
        }
        if ((int) ($payload['exp'] ?? 0) < time()) {
            return false;
        }
        $confirmedAction = (string) ($payload['action'] ?? '');
        return $confirmedAction !== '' && $confirmedAction === $action;
    }

    /**
     * Wymagaj reautentykacji jeśli jej brak — zwraca odpowiedź 403 z kodem reauth_required.
     * Frontend powinien pokazać dialog z prośbą o hasło.
     */
    public static function requireFor(string $email, string $action): void
    {
        if (!self::isConfirmed($email, $action)) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'ok'     => false,
                'error'  => 'reauth_required',
                'action' => $action,
                'label'  => self::highRiskOps()[$action] ?? $action,
                'ttl'    => self::ttl(),
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    /**
     * Potwierdź reautentykację po weryfikacji hasła — ustawia cookie reauth (jedna akcja w TTL).
     */
    public static function confirm(string $email, string $action): void
    {
        $payload = [
            'email'  => strtolower(trim($email)),
            'action' => $action,
            'iat'    => time(),
            'exp'    => time() + self::ttl(),
        ];
        $b64   = self::b64url(json_encode($payload, JSON_UNESCAPED_UNICODE) ?: '{}');
        $token = $b64 . '.' . self::sign($b64);

        $secure = Security::isHttps() || Config::isProduction() || Config::get('SESSION_SECURE') === '1';
        setcookie(self::COOKIE, $token, [
            'expires'  => time() + self::ttl(),
            'path'     => '/',
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        $_COOKIE[self::COOKIE] = $token;
    }

    /** Unieważnij token reautentykacji (np. po wykonaniu akcji). */
    public static function revoke(): void
    {
        $secure = Security::isHttps() || Config::isProduction() || Config::get('SESSION_SECURE') === '1';
        setcookie(self::COOKIE, '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        unset($_COOKIE[self::COOKIE]);
    }

    private static function b64url(string $input): string
    {
        return rtrim(strtr(base64_encode($input), '+/', '-_'), '=');
    }

    private static function sign(string $b64): string
    {
        return self::b64url(hash_hmac('sha256', $b64, Config::sessionSecret() . '|reauth', true));
    }
}
