<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
    exit;
}
$base = 'http://localhost:8080';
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
        CURLOPT_HTTPHEADER => $o['h'] ?? [],
    ]);
    if (isset($o['b'])) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $o['b']);
    }
    $r = curl_exec($ch);
    $s = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    return ['s' => $s, 'b' => substr((string) $r, $hs)];
}
function csrf(string $h): string
{
    return preg_match('/name="_csrf"\s+value="([^"]+)"/', $h, $m) ? $m[1] : '';
}
$cs = tempnam(sys_get_temp_dir(), 's');
@unlink($cs);
$r = http($cs, 'GET', $base . '/api/csrf');
$j = json_decode($r['b'], true) ?: [];
$c = is_string($j['csrf'] ?? null) ? $j['csrf'] : '';
http($cs, 'POST', $base . '/api/login', [
    'h' => ['Content-Type: application/json'],
    'b' => json_encode(['email' => 'bb@example.com', 'password' => $pass, '_csrf' => $c]),
]);
$d = http($cs, 'GET', $base . '/dysk');
$csrf = csrf($d['b']);
$p = http($cs, 'POST', $base . '/dysk', [
    'h' => ['Content-Type: application/x-www-form-urlencoded'],
    'b' => http_build_query(['_csrf' => $csrf, 'action' => 'add', 'title' => 'x', 'url' => 'https://drive.google.com/x']),
]);
echo 'drive_add_sales status=' . $p['s'] . ' body=' . substr($p['b'], 0, 80) . PHP_EOL;
echo 'add_form_visible=' . (str_contains($d['b'], 'name="action"') && str_contains($d['b'], 'add') ? 'yes' : 'no') . PHP_EOL;
foreach (['hub-wodorowy', 'esco', 'partnerstwo', 'lead-sms', 'dotacje'] as $slug) {
    $r = http($cs, 'GET', $base . '/deals/' . $slug);
    echo "deals/$slug={$r['s']}\n";
}
