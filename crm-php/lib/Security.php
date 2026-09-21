<?php
declare(strict_types=1);

namespace Crm;

/**
 * Hardening: security headers, HTTPS detection, Origin checks, safe redirects.
 */
final class Security
{
    private static string $cspNonce = '';

    public static function boot(): void
    {
        self::$cspNonce = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
        self::sendBaseHeaders();
        self::sendCsp();
        self::limitRequestBody();
    }

    public static function cspNonce(): string
    {
        if (self::$cspNonce === '') {
            self::$cspNonce = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
        }
        return self::$cspNonce;
    }

    public static function requestPath(): string
    {
        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        return is_string($path) ? $path : '/';
    }

    /** Public lead form embedded on external marketing sites. */
    public static function isPublicFormEmbedPath(): bool
    {
        $path = rtrim(self::requestPath(), '/') ?: '/';
        $embed = (string) ($_GET['embed'] ?? '') === '1' || str_ends_with($path, '/embed');
        return $embed && (bool) preg_match('#^/f(/[a-z0-9\-]+)?(/embed)?$#', $path);
    }

    public static function sendBaseHeaders(): void
    {
        if (headers_sent()) {
            return;
        }
        // Publiczny formularz: CSP frame-ancestors; reszta: DENY (standalone, bez Bitrix embed)
        if (!self::isPublicFormEmbedPath()) {
            header('X-Frame-Options: DENY');
        }

        // Ochrona MIME sniffingu
        header('X-Content-Type-Options: nosniff');

        // Referrer ograniczony — nie przesyłaj ścieżek URL do zewnętrznych domen
        header('Referrer-Policy: strict-origin-when-cross-origin');

        // Ograniczenie możliwości przeglądarki — brak dostępu do czujników/kamery bez potrzeby
        header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), interest-cohort=()');

        // Cross-Origin isolation (chroni przed Spectre/cross-origin leaks)
        if (!self::isPublicFormEmbedPath()) {
            header('Cross-Origin-Opener-Policy: same-origin');
            header('Cross-Origin-Embedder-Policy: require-corp');
            header('Cross-Origin-Resource-Policy: same-origin');
        }

        // Wyłącz legacy XSS filter (może powodować błędne blokady, CSP jest lepszy)
        header('X-XSS-Protection: 0');
        header('X-Permitted-Cross-Domain-Policies: none');

        // HSTS — wymuszony nawet gdy PHP działa za proxy
        if (self::isHttps()) {
            // max-age=63072000 = 2 lata (Chrome HSTS preload minimum)
            header('Strict-Transport-Security: max-age=63072000; includeSubDomains; preload');
        }

        // Zabezpieczenie przed danymi z zewnętrznych stron w fetch
        if (!self::isPublicFormEmbedPath()) {
            header('Vary: Origin');
        }
    }

    /** CSP: nonce-only scripts; bez unsafe-eval (Bitrix usunięty — standalone). */
    public static function sendCsp(): void
    {
        if (headers_sent()) {
            return;
        }
        $nonce = self::cspNonce();

        $frameAncestors = "'none'";
        if (self::isPublicFormEmbedPath()) {
            // Whitelist z PUBLIC_FORM_ORIGINS (+ 'self') — nigdy * na produkcji.
            $frameAncestors = self::cspFrameAncestorsForEmbed();
        }

        $reportUri = \Crm\Config::get('CSP_REPORT_URI', '');
        $reportDirective = $reportUri !== '' ? "report-uri {$reportUri}" : '';

        // 'none' nie może stać obok innych źródeł — przeglądarka ignoruje 'none' i sypie ostrzeżeniami CSP.
        $frameSrcParts = [];
        try {
            if (\Crm\Turnstile::enabled()) {
                $frameSrcParts[] = 'https://challenges.cloudflare.com';
            }
        } catch (\Throwable) { /* ignore */ }
        $frameSrcParts[] = 'https://www.openstreetmap.org';
        $frameSrc = $frameSrcParts === [] ? "'none'" : implode(' ', $frameSrcParts);

        $directives = [
            "default-src 'self'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors {$frameAncestors}",
            "frame-src {$frameSrc}",
            "object-src 'none'",
            "img-src 'self' data: blob: https://*.tile.openstreetmap.org https://tile.openstreetmap.org",
            "font-src 'self' data:",
            "connect-src 'self'",
            "media-src 'none'",
            "style-src 'self' 'unsafe-inline'",
            "script-src 'self' 'nonce-{$nonce}'",
            "worker-src 'self' blob:",
            "manifest-src 'self'",
            'upgrade-insecure-requests',
        ];
        // Cloudflare Turnstile (public forms) — tylko gdy włączony w .env
        try {
            if (\Crm\Turnstile::enabled()) {
                $cf = 'https://challenges.cloudflare.com';
                foreach ($directives as $i => $d) {
                    if (str_starts_with($d, 'script-src ')) {
                        $directives[$i] = $d . ' ' . $cf;
                    } elseif (str_starts_with($d, 'connect-src ')) {
                        $directives[$i] = $d . ' ' . $cf;
                    }
                }
            }
        } catch (\Throwable) { /* ignore */ }
        if ($reportDirective !== '') {
            $directives[] = $reportDirective;
        }
        header('Content-Security-Policy: ' . implode('; ', $directives));
    }

    public static function sendHeaders(): void
    {
        self::sendBaseHeaders();
        self::sendCsp();
    }

    public static function isHttps(): bool
    {
        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            return true;
        }
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        // X-Forwarded-Proto tylko gdy request realnie idzie przez zaufany proxy
        if (self::isTrustedProxy($remote)) {
            $proto = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
            if ($proto === 'https') {
                return true;
            }
        }
        $port = (int) ($_SERVER['SERVER_PORT'] ?? 0);
        return $port === 443;
    }

    /** Proxy, którym wolno ufać nagłówkom X-Forwarded-* (TRUSTED_PROXIES: IP lub CIDR). */
    public static function isTrustedProxy(?string $ip = null): bool
    {
        $ip = $ip ?? (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($ip === '127.0.0.1' || $ip === '::1') {
            return true;
        }
        $list = trim(Config::get('TRUSTED_PROXIES', ''));
        if ($list === '') {
            return false;
        }
        foreach (preg_split('/[\s,]+/', $list) ?: [] as $p) {
            $p = trim($p);
            if ($p !== '' && self::ipMatchesProxyEntry($ip, $p)) {
                return true;
            }
        }
        return false;
    }

    /** Dopasowanie pojedynczego wpisu TRUSTED_PROXIES (adres lub CIDR v4/v6). */
    public static function ipMatchesProxyEntry(string $ip, string $entry): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        if (!str_contains($entry, '/')) {
            return hash_equals($entry, $ip);
        }
        [$subnet, $bitsRaw] = explode('/', $entry, 2);
        $bits = (int) $bitsRaw;
        if (!filter_var($subnet, FILTER_VALIDATE_IP)) {
            return false;
        }
        $isV4 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        if ($isV4) {
            if ($bits < 0 || $bits > 32) {
                return false;
            }
            $ipLong = ip2long($ip);
            $subLong = ip2long($subnet);
            if ($ipLong === false || $subLong === false) {
                return false;
            }
            $mask = $bits === 0 ? 0 : (-1 << (32 - $bits)) & 0xffffffff;
            return ($ipLong & $mask) === ($subLong & $mask);
        }
        if ($bits < 0 || $bits > 128) {
            return false;
        }
        $ipBin = inet_pton($ip);
        $subBin = inet_pton($subnet);
        if ($ipBin === false || $subBin === false || strlen($ipBin) !== strlen($subBin)) {
            return false;
        }
        $fullBytes = intdiv($bits, 8);
        $remBits = $bits % 8;
        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subBin, 0, $fullBytes)) {
            return false;
        }
        if ($remBits === 0) {
            return true;
        }
        $mask = (0xff << (8 - $remBits)) & 0xff;
        return (ord($ipBin[$fullBytes]) & $mask) === (ord($subBin[$fullBytes]) & $mask);
    }

    public static function clientIp(): string
    {
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        // Domyślnie: REMOTE_ADDR (nie da się spoofować XFF z internetu).
        // XFF / X-Real-IP tylko gdy peer to zaufany proxy.
        if (self::isTrustedProxy($remote)) {
            $xff = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
            if ($xff !== '') {
                foreach (explode(',', $xff) as $part) {
                    $ip = trim($part);
                    if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
                        return $ip;
                    }
                }
            }
            $xr = trim((string) ($_SERVER['HTTP_X_REAL_IP'] ?? ''));
            if ($xr !== '' && filter_var($xr, FILTER_VALIDATE_IP)) {
                return $xr;
            }
        }
        if ($remote !== '' && filter_var($remote, FILTER_VALIDATE_IP)) {
            return $remote;
        }
        return '0.0.0.0';
    }

    public static function limitRequestBody(): void
    {
        $ct = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
        // Multipart (uploady plików do 12 MB) vs JSON/API (2 MB)
        $max = str_contains($ct, 'multipart/form-data')
            ? 13 * 1024 * 1024
            : 2 * 1024 * 1024;
        $len = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($len > $max) {
            http_response_code(413);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Payload too large';
            exit;
        }
    }

    /** Safe internal redirect only (path starting with / but not //). */
    public static function safeRedirectPath(string $path): string
    {
        $path = trim($path);
        if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//') || str_contains($path, "\r") || str_contains($path, "\n")) {
            return '/';
        }
        if (preg_match('#^[a-z]+://#i', $path)) {
            return '/';
        }
        return $path;
    }

    /** Same-origin check for state-changing requests. */
    public static function assertSameOrigin(): void
    {
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        if ($host === '') {
            return;
        }
        $expectHost = explode(':', $host)[0];
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');

        if ($origin !== '') {
            $oh = parse_url($origin, PHP_URL_HOST);
            $originHost = strtolower((string) $oh);
            if ($originHost !== '' && $originHost !== $expectHost) {
                http_response_code(403);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => false, 'error' => 'origin_denied']);
                exit;
            }
            return;
        }

        if ($referer !== '') {
            $rh = strtolower((string) parse_url($referer, PHP_URL_HOST));
            if ($rh !== '' && $rh !== $expectHost) {
                http_response_code(403);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => false, 'error' => 'referer_denied']);
                exit;
            }
            return;
        }

        // Brak Origin i Referer — w produkcji (lub SECURITY_STRICT_ORIGIN=1) odrzucamy mutacje API.
        $strict = Config::isProduction() || Config::get('SECURITY_STRICT_ORIGIN', '0') === '1';
        if ($strict) {
            $path = request_path();
            if (str_starts_with($path, '/api/')) {
                http_response_code(403);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => false, 'error' => 'origin_required']);
                exit;
            }
        }
    }

    public static function publicError(string $fallback, \Throwable $e): string
    {
        if (Config::isProduction() || Config::get('CRM_DEBUG') !== '1') {
            return $fallback;
        }
        return $fallback . ' (' . $e->getMessage() . ')';
    }

    /**
     * frame-ancestors dla embed formularza: 'self' + PUBLIC_FORM_ORIGINS.
     * Nigdy nie emituje * w produkcji (nawet jeśli ktoś wpisał * na liście).
     */
    public static function cspFrameAncestorsForEmbed(): string
    {
        $parts = ["'self'"];
        try {
            $self = rtrim(Config::publicBaseUrl(), '/');
            if ($self !== '' && preg_match('#^https?://#i', $self)) {
                $parts[] = $self;
            }
            foreach (PublicLeadCapture::allowedOrigins() as $origin) {
                $origin = rtrim(trim($origin), '/');
                if ($origin === '' || $origin === '*') {
                    continue;
                }
                // Dozwolone: pełny origin lub wildcard https://*.domena.pl (CSP Level 3)
                if (
                    preg_match('#^https?://[a-z0-9.\-]+(?::\d+)?$#i', $origin)
                    || preg_match('#^https?://\*\.[a-z0-9.\-]+$#i', $origin)
                ) {
                    $parts[] = $origin;
                }
            }
        } catch (\Throwable) {
            /* ignore — zostaje 'self' */
        }
        $parts = array_values(array_unique($parts));
        if (!Config::isProduction() && count($parts) <= 1) {
            // Dev bez whitelisty: ułatwia lokalne iframe; prod zawsze lista jawna.
            return '*';
        }
        return implode(' ', $parts);
    }

    public static function sanitizeEmail(string $email): string
    {
        $email = strtolower(trim($email));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
            return '';
        }
        return $email;
    }

    public static function assertValidPassword(string $password): ?string
    {
        if (strlen($password) < 8) {
            return 'Hasło musi mieć min. 8 znaków.';
        }
        if (strlen($password) > 200) {
            return 'Hasło jest zbyt długie.';
        }
        if (!preg_match('/[A-Za-zĄĆĘŁŃÓŚŹŻąćęłńóśźż]/u', $password) || !preg_match('/\d/', $password)) {
            return 'Hasło musi zawierać literę i cyfrę.';
        }
        return null;
    }
}
