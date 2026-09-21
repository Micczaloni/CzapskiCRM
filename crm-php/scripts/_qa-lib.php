<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
    exit;
}
/**
 * Shared HTTP helpers for local QA (SPA + API).
 */

function qa_http(string $cookieFile, string $method, string $url, array $opts = []): array
{
    $ch = curl_init($url);
    $headers = $opts['headers'] ?? [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADER => true,
        CURLOPT_TIMEOUT => $opts['timeout'] ?? 45,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    if (isset($opts['body'])) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $opts['body']);
    }
    $raw = curl_exec($ch);
    if ($raw === false) {
        $err = curl_error($ch);
        curl_close($ch);
        return ['status' => 0, 'headers' => '', 'body' => '', 'error' => $err];
    }
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    return [
        'status' => $status,
        'headers' => substr($raw, 0, $hs),
        'body' => substr($raw, $hs),
        'error' => null,
    ];
}

function qa_json(string $body): array
{
    $j = json_decode($body, true);
    return is_array($j) ? $j : [];
}

function qa_is_spa_shell(string $html): bool
{
    return str_contains($html, 'id="root"') && (str_contains($html, '/ui/assets/') || str_contains($html, 'CzapskiCRM'));
}

function qa_api_csrf(string $cookie, string $base): string
{
    $r = qa_http($cookie, 'GET', $base . '/api/csrf', [
        'headers' => ['Accept: application/json'],
    ]);
    $j = qa_json($r['body']);
    return is_string($j['csrf'] ?? null) ? $j['csrf'] : '';
}

function qa_accept_rodo(string $cookie, string $base, string $csrf): void
{
    qa_http($cookie, 'POST', $base . '/api/rodo/consent', [
        'headers' => [
            'Content-Type: application/json',
            'Accept: application/json',
            'X-CSRF-Token: ' . $csrf,
        ],
        'body' => json_encode(['accept' => true, '_csrf' => $csrf]),
    ]);
}

/** @return array{status:int,body:string} */
function qa_export_get(string $cookie, string $base, string $path, string $csrf): array
{
    $qPos = strpos($path, '?');
    $pathname = $qPos === false ? $path : substr($path, 0, $qPos);
    $params = [];
    if ($qPos !== false) {
        parse_str(substr($path, $qPos + 1), $params);
    }
    $tok = qa_http($cookie, 'POST', $base . '/api/export/token', [
        'headers' => [
            'Content-Type: application/json',
            'Accept: application/json',
            'X-CSRF-Token: ' . $csrf,
        ],
        'body' => json_encode(['path' => $pathname, 'params' => (object) $params, '_csrf' => $csrf], JSON_UNESCAPED_UNICODE),
    ]);
    $tj = qa_json($tok['body']);
    $url = is_string($tj['url'] ?? null) ? $tj['url'] : '';
    if ($url === '') {
        return ['status' => (int) ($tok['status'] ?? 500), 'body' => $tok['body'] ?? ''];
    }
    if (!str_starts_with($url, '/')) {
        $url = $base . (str_starts_with($url, '/api/') ? $url : '/' . ltrim($url, '/'));
    } else {
        $url = $base . $url;
    }
    return qa_http($cookie, 'GET', $url, ['headers' => ['Accept: text/csv']]);
}

/** @return array{ok:bool,csrf:string,detail:string} */
function qa_api_login(string $cookie, string $base, string $email, string $pass): array
{
    $csrf = qa_api_csrf($cookie, $base);
    if ($csrf === '') {
        return ['ok' => false, 'csrf' => '', 'detail' => 'no csrf'];
    }
    $r = qa_http($cookie, 'POST', $base . '/api/login', [
        'headers' => [
            'Content-Type: application/json',
            'Accept: application/json',
            'X-CSRF-Token: ' . $csrf,
        ],
        'body' => json_encode(['email' => $email, 'password' => $pass, '_csrf' => $csrf], JSON_UNESCAPED_UNICODE),
    ]);
    $j = qa_json($r['body']);
    if (empty($j['ok'])) {
        return ['ok' => false, 'csrf' => $csrf, 'detail' => substr($r['body'], 0, 180)];
    }
    $csrf2 = is_string($j['csrf'] ?? null) ? $j['csrf'] : $csrf;
    qa_accept_rodo($cookie, $base, $csrf2);
    return ['ok' => true, 'csrf' => $csrf2, 'detail' => 'api'];
}

function qa_api(string $cookie, string $base, string $method, string $path, ?array $json = null, string $csrf = ''): array
{
    $headers = ['Accept: application/json'];
    $opts = ['headers' => $headers];
    if ($json !== null) {
        $headers[] = 'Content-Type: application/json';
        if ($csrf !== '') {
            $headers[] = 'X-CSRF-Token: ' . $csrf;
            $json['_csrf'] = $json['_csrf'] ?? $csrf;
        }
        $opts['headers'] = $headers;
        $opts['body'] = json_encode($json, JSON_UNESCAPED_UNICODE);
    }
    $r = qa_http($cookie, $method, $base . $path, $opts);
    $r['json'] = qa_json($r['body']);
    return $r;
}
