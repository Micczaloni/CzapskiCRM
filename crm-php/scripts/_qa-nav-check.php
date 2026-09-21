<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
    exit;
}
$base = getenv('CRM_QA_BASE') ?: 'http://localhost:8080';
$pass = 'local-crm-demo';

function http(string $c, string $m, string $u, array $o = []): array
{
    $ch = curl_init($u);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $m,
        CURLOPT_COOKIEJAR => $c,
        CURLOPT_COOKIEFILE => $c,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => $o['h'] ?? [],
        CURLOPT_TIMEOUT => 20,
    ]);
    if (isset($o['b'])) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $o['b']);
    }
    $raw = curl_exec($ch);
    $s = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    return ['s' => $s, 'h' => substr((string) $raw, 0, $hs), 'b' => substr((string) $raw, $hs)];
}
function csrf(string $html): string
{
    return preg_match('/name="_csrf"\s+value="([^"]+)"/', $html, $m) ? $m[1] : '';
}
function login(string $email): string
{
    global $base, $pass;
    $c = tempnam(sys_get_temp_dir(), 'nav');
    @unlink($c);
    $r = http($c, 'GET', $base . '/api/csrf');
    $j = json_decode($r['b'], true) ?: [];
    $tok = is_string($j['csrf'] ?? null) ? $j['csrf'] : '';
    http($c, 'POST', $base . '/api/login', [
        'h' => ['Content-Type: application/json'],
        'b' => json_encode(['email' => $email, 'password' => $pass, '_csrf' => $tok]),
    ]);
    $rodo = http($c, 'GET', $base . '/rodo/zgoda');
    $rc = csrf($rodo['b']);
    if ($rc !== '' && str_contains($rodo['b'], 'name="accept"')) {
        http($c, 'POST', $base . '/rodo/zgoda', [
            'h' => ['Content-Type: application/x-www-form-urlencoded'],
            'b' => http_build_query(['_csrf' => $rc, 'accept' => '1']),
        ]);
    }
    return $c;
}

$need = ['/raport', '/export', '/analytics'];
$forbidSales = ['/biuro', '/uzytkownicy', '/backup'];

foreach ([
    'sales' => 'bb@example.com',
    'admin' => 'admin@example.com',
] as $role => $email) {
    $c = login($email);
    $home = http($c, 'GET', $base . '/');
    echo strtoupper($role) . " home={$home['s']}\n";
    foreach ($need as $p) {
        $inNav = str_contains($home['b'], 'href="' . $p . '"');
        $page = http($c, 'GET', $base . $p);
        echo "  nav $p=" . ($inNav ? 'YES' : 'NO') . " page={$page['s']}\n";
    }
    if ($role === 'sales') {
        foreach ($forbidSales as $p) {
            $inNav = str_contains($home['b'], 'href="' . $p . '"');
            echo "  no-leak $p nav=" . ($inNav ? 'LEAK' : 'ok') . "\n";
        }
    }
}
