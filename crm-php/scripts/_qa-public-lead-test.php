<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit(1);
}
/**
 * Test public lead submit against prod (Basic Auth + Turnstile bypass via min timing).
 * Usage: CRM_QA_BASE=https://crm.example.com php scripts/_qa-public-lead-test.php
 */

$base = rtrim(getenv('CRM_QA_BASE') ?: 'https://crm.example.com', '/');
$basicUser = getenv('CRM_BASIC_USER') ?: 'vvv';
$basicPass = getenv('CRM_BASIC_PASS') ?: 'strona11';
$ts = time() - 5;

$payload = [
    'pipeline' => 'www',
    'client_name' => 'QA Test Lead ' . date('H:i:s'),
    'client_phone' => '501' . str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT),
    'client_email' => 'qa.test.' . $ts . '@example.com',
    'message' => 'Automatyczny test formularza publicznego',
    'rodo' => true,
    'page_url' => 'https://example.com/test',
    '_t' => $ts,
];

$ch = curl_init($base . '/api/public/forms');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
        'Accept: application/json',
        'Authorization: Basic ' . base64_encode($basicUser . ':' . $basicPass),
    ],
]);
$cfgRaw = curl_exec($ch);
curl_close($ch);
$cfg = json_decode((string) $cfgRaw, true) ?: [];
echo 'Turnstile enabled: ' . (!empty($cfg['turnstile']['enabled']) ? 'yes' : 'no') . PHP_EOL;

if (!empty($cfg['turnstile']['enabled'])) {
    echo "[SKIP] Submit test — Turnstile wymaga tokena z przeglądarki.\n";
    echo "       Otwórz https://crm.example.com/f/www?embed=1 i wyślij ręcznie.\n";
    exit(0);
}

$ch = curl_init($base . '/api/public/leads');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
        'Accept: application/json',
        'Content-Type: application/json',
        'Authorization: Basic ' . base64_encode($basicUser . ':' . $basicPass),
    ],
    CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
]);
$raw = curl_exec($ch);
$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
$j = json_decode((string) $raw, true) ?: [];
$ok = $code === 200 && !empty($j['ok']);
echo ($ok ? '[PASS]' : '[FAIL]') . " POST /api/public/leads status=$code\n";
echo substr((string) $raw, 0, 300) . PHP_EOL;
exit($ok ? 0 : 1);
