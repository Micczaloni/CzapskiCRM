<?php
declare(strict_types=1);

namespace Crm;

/**
 * Double-submit CSRF: cookie (id) + presented HMAC token.
 * When logged in, HMAC binds to session jti+email so a tossed parent-domain cookie alone is useless.
 */
final class Csrf
{
    private const COOKIE = 'crm_csrf';
    private const COOKIE_HOST = '__Host-crm_csrf';
    private const HEADER = 'HTTP_X_CSRF_TOKEN';

    public static function ensureCookie(): string
    {
        $id = self::readCookieId();
        if ($id === null) {
            $id = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            self::writeCookieId($id);
        }
        return self::tokenFromId($id);
    }

    public static function token(): string
    {
        return self::ensureCookie();
    }

    /** Rotate CSRF cookie id (call after login so old anonymous token cannot be reused). */
    public static function rotate(): string
    {
        $id = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        self::writeCookieId($id);
        return self::tokenFromId($id);
    }

    public static function tokenFromId(string $id): string
    {
        return hash_hmac('sha256', self::bindingMaterial($id), Config::sessionSecret() . '|csrf');
    }

    public static function validate(?string $presented): bool
    {
        $id = self::readCookieId();
        if ($id === null || !is_string($presented) || $presented === '') {
            return false;
        }
        $expected = self::tokenFromId($id);
        return hash_equals($expected, $presented);
    }

    /** Read token from POST, JSON body key, or header. */
    public static function presentedToken(?array $body = null): string
    {
        if (isset($_POST['_csrf']) && is_string($_POST['_csrf'])) {
            return $_POST['_csrf'];
        }
        if (is_array($body) && isset($body['_csrf']) && is_string($body['_csrf'])) {
            return $body['_csrf'];
        }
        $header = $_SERVER[self::HEADER] ?? ($_SERVER['HTTP_X_XSRF_TOKEN'] ?? '');
        return is_string($header) ? $header : '';
    }

    public static function requireValid(?array $body = null): void
    {
        Security::assertSameOrigin();
        if (!self::validate(self::presentedToken($body))) {
            http_response_code(403);
            $wantsJson = str_starts_with(request_path(), '/api/')
                || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
            if ($wantsJson) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => false, 'error' => 'csrf_invalid']);
            } else {
                header('Content-Type: text/plain; charset=utf-8');
                echo 'Forbidden (CSRF)';
            }
            exit;
        }
    }

    public static function fieldHtml(): string
    {
        return '<input type="hidden" name="_csrf" value="' . e(self::token()) . '">';
    }

    private static function useHostCookie(): bool
    {
        return Security::isHttps() || Config::isProduction() || Config::get('SESSION_SECURE') === '1';
    }

    private static function readCookieId(): ?string
    {
        foreach ([self::COOKIE_HOST, self::COOKIE] as $name) {
            $id = $_COOKIE[$name] ?? '';
            if (is_string($id) && strlen($id) >= 32 && preg_match('/^[A-Za-z0-9\-_]+$/', $id)) {
                return $id;
            }
        }
        return null;
    }

    private static function writeCookieId(string $id): void
    {
        $secure = self::useHostCookie();
        $name = $secure ? self::COOKIE_HOST : self::COOKIE;
        $opts = [
            'expires' => time() + 14 * 86400,
            'path' => '/',
            'secure' => $secure,
            // SPA bierze token z /api/csrf — cookie nie musi być czytelne z JS
            'httponly' => true,
            'samesite' => 'Strict',
        ];
        // __Host- forbids Domain attribute (omit entirely)
        setcookie($name, $id, $opts);
        $_COOKIE[$name] = $id;
        // Clear the other name so only one cookie is authoritative
        $other = $secure ? self::COOKIE : self::COOKIE_HOST;
        if (isset($_COOKIE[$other])) {
            setcookie($other, '', [
                'expires' => time() - 3600,
                'path' => '/',
                'secure' => $secure,
                'httponly' => true,
                'samesite' => 'Strict',
            ]);
            unset($_COOKIE[$other]);
        }
    }

    /**
     * Bind CSRF to logged-in session (jti+email) without Auth::session() side effects.
     */
    private static function bindingMaterial(string $id): string
    {
        $raw = $_COOKIE['crm_session'] ?? '';
        $payload = is_string($raw) && $raw !== '' ? Auth::readToken($raw) : null;
        $jti = is_array($payload) ? (string) ($payload['jti'] ?? '') : '';
        $email = is_array($payload) ? strtolower((string) ($payload['email'] ?? '')) : '';
        $sv = is_array($payload) ? (string) ((int) ($payload['sv'] ?? 0)) : '0';
        return $id . '|sv:' . $sv . '|jti:' . $jti . '|e:' . $email;
    }
}
