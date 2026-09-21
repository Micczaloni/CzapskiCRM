<?php
declare(strict_types=1);

namespace Crm;

/**
 * Krótkotrwałe tokeny HMAC do pobierania eksportów CSV/PDF (ochrona przed CSRF przez &lt;a href&gt;).
 */
final class ExportToken
{
    private const TTL_SEC = 120;

    /**
     * @param array<string, scalar|null> $params
     * @return array<string, string>
     */
    public static function normalizeParamsPublic(array $params): array
    {
        return self::normalizeParams($params);
    }

    /**
     * @param array<string, scalar|null> $params query bez "token"
     */
    public static function issue(string $email, string $path, array $params = []): string
    {
        $params = self::normalizeParams($params);
        $payload = [
            'sub' => strtolower(trim($email)),
            'path' => $path,
            'q' => $params,
            'exp' => time() + self::TTL_SEC,
            'nonce' => bin2hex(random_bytes(8)),
        ];
        $b64 = self::b64url(json_encode($payload, JSON_UNESCAPED_UNICODE) ?: '{}');
        return $b64 . '.' . self::sign($b64);
    }

    /**
     * @param array<string, scalar|null> $params
     */
    public static function assertValid(string $email, string $path, array $params): void
    {
        if (Config::get('EXPORT_REQUIRE_TOKEN', '1') === '0') {
            return;
        }
        $token = trim((string) ($_GET['token'] ?? ''));
        if ($token === '') {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'export_token_required']);
            exit;
        }
        $params = self::normalizeParams($params);
        $payload = self::read($token);
        if (
            !$payload
            || ($payload['sub'] ?? '') !== strtolower(trim($email))
            || ($payload['path'] ?? '') !== $path
            || ($payload['q'] ?? []) !== $params
        ) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'export_token_invalid']);
            exit;
        }
    }

    /** @param array<string, scalar|null> $params */
    public static function downloadUrl(string $path, array $params, string $token): string
    {
        $qs = http_build_query(array_merge($params, ['token' => $token]));
        return $path . ($qs !== '' ? '?' . $qs : '');
    }

    /** @return array<string, string> */
    public static function queryFromRequest(): array
    {
        $q = $_GET;
        unset($q['token']);
        return self::normalizeParams($q);
    }

    public static function isAllowedPath(string $path): bool
    {
        if (str_starts_with($path, '/api/export/')) {
            return true;
        }
        return (bool) preg_match('#^/api/contacts/\d+/rodo-export$#', $path);
    }

    /**
     * @param array<string, scalar|null> $params
     * @return array<string, string>
     */
    private static function normalizeParams(array $params): array
    {
        $out = [];
        foreach ($params as $k => $v) {
            if (!is_string($k) || $k === '' || $k === 'token') {
                continue;
            }
            if ($v === null) {
                continue;
            }
            if (is_bool($v)) {
                $out[$k] = $v ? '1' : '0';
            } elseif (is_int($v) || is_float($v)) {
                $out[$k] = (string) $v;
            } elseif (is_string($v)) {
                $out[$k] = $v;
            }
        }
        ksort($out);
        return $out;
    }

    /** @return array{sub:string,path:string,q:array<string,string>,exp:int}|null */
    private static function read(string $token): ?array
    {
        if (strlen($token) > 8192) {
            return null;
        }
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2) {
            return null;
        }
        [$b64, $sig] = $parts;
        if ($b64 === '' || $sig === '' || !hash_equals(self::sign($b64), $sig)) {
            return null;
        }
        $json = base64_decode(strtr($b64, '-_', '+/'), true);
        if ($json === false) {
            return null;
        }
        $payload = json_decode($json, true);
        if (!is_array($payload) || empty($payload['exp']) || (int) $payload['exp'] < time()) {
            return null;
        }
        $sub = strtolower(trim((string) ($payload['sub'] ?? '')));
        $path = (string) ($payload['path'] ?? '');
        if ($sub === '' || $path === '' || !self::isAllowedPath($path)) {
            return null;
        }
        $q = is_array($payload['q'] ?? null) ? self::normalizeParams($payload['q']) : [];
        return [
            'sub' => $sub,
            'path' => $path,
            'q' => $q,
            'exp' => (int) $payload['exp'],
        ];
    }

    private static function b64url(string $input): string
    {
        return rtrim(strtr(base64_encode($input), '+/', '-_'), '=');
    }

    private static function sign(string $payloadB64): string
    {
        return self::b64url(hash_hmac('sha256', $payloadB64, Config::sessionSecret() . '|export', true));
    }
}
