<?php
declare(strict_types=1);

namespace Crm;

final class Auth
{
    private const COOKIE = 'crm_session';

    /**
     * Bezwzględna długość sesji (token cookie).
     * Dev domyślnie: 1 dzień. Produkcja: SESSION_MAX_DAYS=1 (8–12h razem z idle).
     * Zalecany zakres dla CRM: 1 dzień.
     */
    public static function sessionMaxDays(): int
    {
        $configured = Config::get('SESSION_MAX_DAYS', '');
        if ($configured === '') {
            return Config::isProduction() ? 1 : 7;
        }
        return max(1, min(30, (int) $configured));
    }

    public static function createToken(array $user, ?int $days = null): string
    {
        $days ??= self::sessionMaxDays();
        $now = time();
        $payload = [
            'email' => strtolower((string) $user['email']),
            'role' => (string) ($user['role'] ?? 'handlowiec'),
            'name' => (string) ($user['display_name'] ?? $user['name'] ?? ''),
            'sv' => (int) ($user['session_version'] ?? 1),
            'iat' => $now,
            'exp' => $now + $days * 86400,
            // jti – unikalny ID sesji; pozwala na unieważnienie konkretnego tokenu
            'jti' => bin2hex(random_bytes(12)),
            'v' => 2,
        ];
        if ($qa = QaTestWindow::forUser($user)) {
            $payload['qa_started_at'] = $qa['started_at'];
            $payload['exp'] = min($payload['exp'], $qa['expires_at']);
        }
        $payloadB64 = self::b64url(json_encode($payload, JSON_UNESCAPED_UNICODE) ?: '{}');
        return $payloadB64 . '.' . self::sign($payloadB64);
    }

    public static function readToken(?string $token): ?array
    {
        if (!$token || strlen($token) > 4096) {
            return null;
        }
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2) {
            return null;
        }
        [$payloadB64, $sig] = $parts;
        if ($payloadB64 === '' || $sig === '') {
            return null;
        }

        // Weryfikuj aktywnym kluczem
        $valid = hash_equals(self::sign($payloadB64), $sig);

        // Okno rotacji: jeśli aktywny klucz nie pasuje, spróbuj poprzedniego
        if (!$valid) {
            $prevSecret = Config::sessionSecretPrevious();
            if ($prevSecret !== null) {
                $prevSig = self::b64url(hash_hmac('sha256', $payloadB64, $prevSecret, true));
                $valid = hash_equals($prevSig, $sig);
            }
        }

        if (!$valid) {
            return null;
        }

        $json = base64_decode(strtr($payloadB64, '-_', '+/'), true);
        if ($json === false) {
            return null;
        }
        $payload = json_decode($json, true);
        if (!is_array($payload) || empty($payload['exp']) || (int) $payload['exp'] < time()) {
            return null;
        }
        if (empty($payload['email']) || !is_string($payload['email'])) {
            return null;
        }
        if (isset($payload['qa_started_at'])) {
            $qa = QaTestWindow::forUser($payload);
            if (!$qa || $qa['started_at'] !== $payload['qa_started_at']) return null;
        }
        return $payload;
    }

    public static function session(): ?array
    {
        $token = $_COOKIE[self::COOKIE] ?? null;
        $payload = self::readToken(is_string($token) ? $token : null);
        if (!$payload) {
            return null;
        }
        $dbUser = Db::findUserByEmail((string) $payload['email']);
        if (!$dbUser) {
            return null;
        }
        if ((int) ($dbUser['is_active'] ?? 1) !== 1) {
            return null;
        }
        $tokenSv = (int) ($payload['sv'] ?? 0);
        $dbSv = (int) ($dbUser['session_version'] ?? 1);
        // Legacy tokens without sv: reject after password columns exist (force re-login once)
        if ($tokenSv !== $dbSv) {
            return null;
        }
        $payload['role'] = $dbUser['role'] ?? $payload['role'];
        $payload['name'] = $dbUser['display_name'] ?: ($payload['name'] ?? '');
        $payload['must_change_password'] = (int) ($dbUser['must_change_password'] ?? 0) === 1;
        if (self::idleExpired()) {
            self::clearCookie();
            return null;
        }
        self::touchActivity();
        return $payload;
    }

    /**
     * Timeout bezczynności sesji w minutach.
     * Dev domyślnie: 0 (wyłączony). Produkcja: ustaw SESSION_IDLE_MINUTES=60.
     * Zalecany zakres dla CRM: 30–60 min.
     */
    private static function idleMinutes(): int
    {
        $configured = Config::get('SESSION_IDLE_MINUTES', '');
        // Jeśli nie ustawione — w produkcji (APP_ENV=production) stosuj 60, w dev wyłącz
        if ($configured === '') {
            return Config::isProduction() ? 60 : 0;
        }
        return max(0, min(20160, (int) $configured));
    }

    /**
     * Tworzy podpisaną wartość cookie crm_lat: "{timestamp}.{hmac}".
     * HMAC wiąże timestamp z JTI sesji — cookie z innej sesji lub zmodyfikowane
     * jest odrzucane tak samo jak fałszywe.
     * Klucz podpisujący: SESSION_SECRET (oddzielny od klucza backupu).
     */
    private static function signLat(int $ts, string $jti): string
    {
        $secret = Config::sessionSecret();
        $mac = self::b64url(hash_hmac('sha256', $jti . '|' . $ts, $secret, true));
        return $ts . '.' . $mac;
    }

    /**
     * Weryfikuje podpisane crm_lat. Zwraca timestamp lub null jeśli nieważne.
     */
    private static function verifyLat(string $raw, string $jti): ?int
    {
        $dot = strrpos($raw, '.');
        if ($dot === false) {
            return null;
        }
        $ts  = (int) substr($raw, 0, $dot);
        $mac = substr($raw, $dot + 1);
        if ($ts <= 0 || $mac === '') {
            return null;
        }
        $expected = self::b64url(hash_hmac('sha256', $jti . '|' . $ts, Config::sessionSecret(), true));
        if (!hash_equals($expected, $mac)) {
            return null;
        }
        return $ts;
    }

    private static function idleExpired(): bool
    {
        $mins = self::idleMinutes();
        if ($mins <= 0) {
            return false;
        }
        $token = $_COOKIE[self::COOKIE] ?? null;
        if (!$token || !is_string($token)) {
            return true;
        }
        $parts = explode('.', $token, 2);
        $json  = isset($parts[0]) ? base64_decode(strtr($parts[0], '-_', '+/'), true) : false;
        $payload = $json ? json_decode($json, true) : null;
        $jti   = is_array($payload) ? (string) ($payload['jti'] ?? '') : '';
        if ($jti === '') {
            return true;
        }

        $now = time();
        $serverLat = Db::getSessionLastSeen($jti);
        if ($serverLat === null) {
            // Brak wiersza = pierwsza aktywność tej sesji (np. tuż po 2FA).
            // Nie wylogowuj — touchActivity() utworzy rekord.
            // Obejście idle przez samo usunięcie crm_lat nadal nie działa:
            // po pierwszym requeście wiersz serwerowy już istnieje.
            return false;
        }
        return ($now - $serverLat) > ($mins * 60);
    }

    private static function touchActivity(): void
    {
        $mins = self::idleMinutes();
        if ($mins <= 0) {
            return;
        }
        $token = $_COOKIE[self::COOKIE] ?? null;
        if (!$token || !is_string($token)) {
            return;
        }
        $parts = explode('.', $token, 2);
        $json  = isset($parts[0]) ? base64_decode(strtr($parts[0], '-_', '+/'), true) : false;
        $payload = $json ? json_decode($json, true) : null;
        if (!is_array($payload)) {
            return;
        }
        $jti     = (string) ($payload['jti'] ?? '');
        $email   = strtolower(trim((string) ($payload['email'] ?? '')));
        if ($jti === '' || $email === '') {
            return;
        }

        $now = time();
        try {
            Db::touchSessionActivity($jti, $email, $now);
        } catch (\Throwable) {
            /* nieblokujące — cookie nadal ustawia limity w UI */
        }

        $secure = Security::isHttps() || Config::isProduction() || Config::get('SESSION_SECURE') === '1';
        $value = self::signLat($now, $jti);
        setcookie('crm_lat', $value, [
            'expires' => $now + $mins * 60,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE['crm_lat'] = $value;
    }

    public static function requireUser(): ?array
    {
        $s = self::session();
        if (!$s) {
            return null;
        }
        return Db::findUserByEmail((string) $s['email']);
    }

    public static function setCookie(string $token): void
    {
        $secure = Security::isHttps() || Config::isProduction() || Config::get('SESSION_SECURE') === '1';
        setcookie(self::COOKIE, $token, [
            'expires' => time() + self::sessionMaxDays() * 86400,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[self::COOKIE] = $token;
        // Zainicjuj idle po stronie serwera dla nowego JTI (przed pierwszym session()).
        if (self::idleMinutes() > 0) {
            $payload = self::readToken($token);
            $jti = is_array($payload) ? (string) ($payload['jti'] ?? '') : '';
            $email = is_array($payload) ? strtolower(trim((string) ($payload['email'] ?? ''))) : '';
            if ($jti !== '' && $email !== '') {
                try {
                    Db::touchSessionActivity($jti, $email, time());
                } catch (\Throwable) {
                    /* nieblokujące */
                }
            }
            self::touchActivity();
        }
    }

    /**
     * Rotacja tokenu sesji — wywołać po logowaniu i zmianie uprawnień.
     * Stary token wygasa natychmiast (session_version inkrementacja w DB).
     * Zwraca nowy token do ustawienia przez setCookie.
     */
    public static function rotateSession(array $user): string
    {
        // Inkrementuj session_version → stary token traci ważność
        try {
            Db::bumpSessionVersion((string) $user['email']);
            $user = Db::findUserByEmail((string) $user['email']) ?: $user;
        } catch (\Throwable) {
            /* nieblokujące — token i tak będzie nowy jti */
        }
        return self::createToken($user);
    }

    /** Wylogowanie: unieważnia token w DB (session_version) i czyści cookies. */
    public static function logout(): void
    {
        $token = $_COOKIE[self::COOKIE] ?? null;
        $payload = self::readToken(is_string($token) ? $token : null);
        if ($payload && !empty($payload['email'])) {
            try {
                Db::bumpSessionVersion((string) $payload['email']);
            } catch (\Throwable) {
                /* nieblokujące */
            }
        }
        if ($payload && !empty($payload['jti'])) {
            try {
                Db::clearSessionActivity((string) $payload['jti']);
            } catch (\Throwable) {
                /* nieblokujące */
            }
        }
        self::clearCookie();
    }

    public static function clearCookie(): void
    {
        $secure = Security::isHttps() || Config::isProduction() || Config::get('SESSION_SECURE') === '1';
        setcookie(self::COOKIE, '', [
            'expires' => time() - 3600,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        foreach (['crm_csrf', '__Host-crm_csrf'] as $csrfName) {
            setcookie($csrfName, '', [
                'expires' => time() - 3600,
                'path' => '/',
                'secure' => $secure || str_starts_with($csrfName, '__Host-'),
                'httponly' => true,
                'samesite' => 'Strict',
            ]);
        }
        unset($_COOKIE[self::COOKIE], $_COOKIE['crm_csrf'], $_COOKIE['__Host-crm_csrf'], $_COOKIE['crm_lat']);
        ReauthGuard::revoke();
        setcookie('crm_lat', '', [
            'expires' => time() - 3600,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    public static function login(string $email, string $password): ?array
    {
        $email = Security::sanitizeEmail($email);
        if ($email === '' || $password === '' || strlen($password) > 200) {
            return null;
        }
        $user = Db::findUserByEmail($email);
        if (!$user) {
            password_verify($password, '$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWX');
            return null;
        }
        if ((int) ($user['is_active'] ?? 1) !== 1) {
            return null;
        }
        $hash = $user['password_hash'] ?? null;
        if (!Password::verify($password, $hash)) {
            return null;
        }
        // Automatyczny rehash: scrypt/bcrypt/plaintext → Argon2id przy logowaniu
        if ($hash === null || $hash === '' || Password::isScrypt((string) $hash)
            || Password::needsRehash((string) $hash)
        ) {
            Db::setUserPassword($email, $password, false);
            $user = Db::findUserByEmail($email) ?: $user;
        }
        return $user;
    }

    /** Krótkotrwały token po haśle, przed kodem 2FA. */
    public static function setPending2fa(string $email): void
    {
        $payload = [
            'email' => strtolower(trim($email)),
            'exp' => time() + 300,
            't' => '2fa',
        ];
        $b64 = self::b64url(json_encode($payload, JSON_UNESCAPED_UNICODE) ?: '{}');
        $token = $b64 . '.' . self::sign($b64);
        $secure = Security::isHttps() || Config::isProduction() || Config::get('SESSION_SECURE') === '1';
        setcookie('crm_2fa', $token, [
            'expires' => time() + 300,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    public static function clearPending2fa(): void
    {
        $secure = Security::isHttps() || Config::isProduction() || Config::get('SESSION_SECURE') === '1';
        setcookie('crm_2fa', '', [
            'expires' => time() - 3600,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        unset($_COOKIE['crm_2fa']);
    }

    public static function pending2faEmail(): ?string
    {
        $token = $_COOKIE['crm_2fa'] ?? null;
        if (!is_string($token) || $token === '') {
            return null;
        }
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2) {
            return null;
        }
        [$b64, $sig] = $parts;
        if (!hash_equals(self::sign($b64), $sig)) {
            return null;
        }
        $json = base64_decode(strtr($b64, '-_', '+/'), true);
        if ($json === false) {
            return null;
        }
        $payload = json_decode($json, true);
        if (!is_array($payload) || ($payload['t'] ?? '') !== '2fa') {
            return null;
        }
        if (empty($payload['exp']) || (int) $payload['exp'] < time()) {
            return null;
        }
        $email = Security::sanitizeEmail((string) ($payload['email'] ?? ''));
        return $email !== '' ? $email : null;
    }

    private static function b64url(string $input): string
    {
        return rtrim(strtr(base64_encode($input), '+/', '-_'), '=');
    }

    private static function sign(string $payloadB64): string
    {
        return self::b64url(hash_hmac('sha256', $payloadB64, Config::sessionSecret(), true));
    }
}
