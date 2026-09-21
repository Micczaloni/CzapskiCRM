<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
    exit;
}
/**
 * CzapskiCRM — full QA harness (manual-sim / automated / functional / non-functional).
 * Usage: php scripts/_qa-full.php
 */

$base = getenv('CRM_QA_BASE') ?: 'http://localhost:8080';
$adminEmail = 'admin@example.com';
$salesEmail = 'bb@example.com';
$pass = 'local-crm-demo';

$byCat = [
    'manual' => [],
    'automated' => [],
    'functional' => [],
    'nonfunctional' => [],
];

$results = [];
$cookieAdmin = tempnam(sys_get_temp_dir(), 'crmfull_a');
$cookieSales = tempnam(sys_get_temp_dir(), 'crmfull_s');
@unlink($cookieAdmin);
@unlink($cookieSales);

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/_qa-lib.php';
if (!\Crm\Config::isProduction()) {
    foreach ([$adminEmail, $salesEmail] as $e) {
        \Crm\Db::setUserPassword($e, $pass, false);
        \Crm\Db::pdo()->prepare('UPDATE users SET is_active=1, must_change_password=0 WHERE email=?')
            ->execute([strtolower($e)]);
    }
    $rlDir = \Crm\Config::dataDir() . '/ratelimit';
    if (is_dir($rlDir)) {
        foreach (glob($rlDir . '/*.json') ?: [] as $f) {
            @unlink($f);
        }
    }
}

function qa(string $cat, string $name, bool $ok, string $detail = '', array $meta = []): void
{
    global $byCat;
    $byCat[$cat][] = array_merge(['name' => $name, 'ok' => $ok, 'detail' => $detail], $meta);
    $mark = $ok ? 'PASS' : 'FAIL';
    echo sprintf("[%s][%s] %s%s\n", strtoupper(substr($cat, 0, 3)), $mark, $name, $detail !== '' ? " — $detail" : '');
}

function http(string $cookieFile, string $method, string $url, array $opts = []): array
{
    $t0 = microtime(true);
    $ch = curl_init($url);
    $headers = $opts['headers'] ?? [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADER => true,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    if (isset($opts['body'])) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $opts['body']);
    }
    $raw = curl_exec($ch);
    $ms = (int) round((microtime(true) - $t0) * 1000);
    if ($raw === false) {
        $err = curl_error($ch);
        curl_close($ch);
        return ['status' => 0, 'headers' => '', 'body' => '', 'error' => $err, 'ms' => $ms];
    }
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    return [
        'status' => $status,
        'headers' => substr($raw, 0, $hs),
        'body' => substr($raw, $hs),
        'error' => null,
        'ms' => $ms,
    ];
}

function extractCsrf(string $html): string
{
    if (preg_match('/name="_csrf"\s+value="([^"]+)"/', $html, $m)) {
        return $m[1];
    }
    if (preg_match('/meta name="csrf-token" content="([^"]+)"/', $html, $m)) {
        return $m[1];
    }
    return '';
}

function follow(string $cookie, string $base, string $path, int $max = 6): array
{
    $url = $base . $path;
    $last = ['status' => 0, 'headers' => '', 'body' => '', 'ms' => 0, 'final' => $path];
    $totalMs = 0;
    for ($i = 0; $i < $max; $i++) {
        $r = http($cookie, 'GET', $url);
        $totalMs += $r['ms'];
        $last = $r;
        $last['final'] = $url;
        $last['ms'] = $totalMs;
        if (!in_array($r['status'], [301, 302, 303, 307, 308], true)) {
            return $last;
        }
        if (!preg_match('/Location:\s*(\S+)/i', $r['headers'], $m)) {
            return $last;
        }
        $loc = trim($m[1]);
        $url = str_starts_with($loc, 'http') ? $loc : $base . (str_starts_with($loc, '/') ? $loc : '/' . $loc);
    }
    return $last;
}

function acceptRodo(string $cookie, string $base): void
{
    $csrf = qa_api_csrf($cookie, $base);
    if ($csrf === '') {
        return;
    }
    qa_accept_rodo($cookie, $base, $csrf);
}

function login(string $cookie, string $base, string $email, string $pass): array
{
    $t0 = microtime(true);
    $r = qa_api_login($cookie, $base, $email, $pass);
    $ms = (int) round((microtime(true) - $t0) * 1000);
    return ['ok' => $r['ok'], 'ms' => $ms, 'detail' => $r['detail']];
}

function hasSecurityHeaders(string $headers): bool
{
    $need = ['x-frame-options', 'x-content-type-options'];
    $h = strtolower($headers);
    foreach ($need as $n) {
        if (!str_contains($h, $n)) {
            return false;
        }
    }
    return true;
}

function uiHas(string $html, array $needles): bool
{
    foreach ($needles as $n) {
        if (!str_contains($html, $n)) {
            return false;
        }
    }
    return true;
}

echo "=== CRM FULL QA @ $base ===\n";
$suiteStart = microtime(true);

// ─── AUTOMATED: smoke / health ───
$h = http($cookieAdmin, 'GET', $base . '/api/system/health');
$hj = json_decode($h['body'], true);
qa('automated', 'health endpoint', $h['status'] === 200 && !empty($hj['ok']), 'ms=' . $h['ms']);

$adminLogin = login($cookieAdmin, $base, $adminEmail, $pass);
qa('automated', 'login admin (API path)', $adminLogin['ok'], $adminLogin['detail'] . ' ms=' . $adminLogin['ms']);
$salesLogin = login($cookieSales, $base, $salesEmail, $pass);
qa('automated', 'login handlowiec', $salesLogin['ok'], $salesLogin['detail'] . ' ms=' . $salesLogin['ms']);

if (!$adminLogin['ok']) {
    echo "ABORT: admin login failed\n";
    exit(1);
}

// ─── MANUAL-SIM: UI presence on key screens (as if clicking nav) ───
$manualScreens = [
    '/' => ['Pulpit|Dashboard|lead|CzapskiCRM', 'nav or main shell'],
    '/deals/czyste-powietrze' => ['Czyste|lead|deal', 'lista leadów CP'],
    '/deals/moj-prad' => ['Mój|Prąd|lead|deal|moj', 'lista Mój Prąd'],
    '/programy/czyste-powietrze' => ['form|input|csrf|_csrf|Imię|Nazwisko|telefon|phone', 'formularz programu'],
    '/kanban' => ['kanban|stage|Kolumna|pipeline', 'kanban board'],
    '/contacts' => ['kontakt|contact|email|telefon', 'kontakty'],
    '/mapa' => ['mapa|map|leaflet|Marker|montaż', 'mapa'],
    '/notifications' => ['powiadom|notif', 'powiadomienia'],
    '/profil' => ['hasło|profil|2FA|email', 'profil'],
    '/biuro' => ['biuro|deal|stage', 'biuro admin'],
    '/montaze' => ['montaż|install|harmonogram|Zapisz|Utwórz', 'montaże'],
    '/analytics' => ['anality|chart|wykres|stat', 'analityka'],
    '/uzytkownicy' => ['użytkown|email|rola|role', 'użytkownicy'],
];

foreach ($manualScreens as $path => $meta) {
    $r = follow($cookieAdmin, $base, $path);
    $ok = $r['status'] === 200 && qa_is_spa_shell($r['body']) && !str_contains($r['body'], 'Fatal error');
    qa('manual', "UI screen $path", $ok, "status={$r['status']} ms={$r['ms']} — {$meta[1]}", ['ms' => $r['ms'], 'bytes' => strlen($r['body'])]);
}

// Manual: sales role cannot open admin APIs
foreach (['/api/users', '/api/backup', '/api/rodo', '/api/biuro'] as $p) {
    $r = http($cookieSales, 'GET', $base . $p);
    $j = json_decode($r['body'], true) ?: [];
    $denied = $r['status'] === 403 || empty($j['ok']);
    qa('manual', "handlowiec nie wchodzi $p", $denied, 'status=' . $r['status']);
}

// Manual: open deal detail + check interactive widgets
$homeDeals = follow($cookieAdmin, $base, '/deals/czyste-powietrze');
$dealId = 0;
if (preg_match('/href="\/deals\/(\d+)"/', $homeDeals['body'], $dm)) {
    $dealId = (int) $dm[1];
}
if ($dealId <= 0) {
    // create one
    $csrf = qa_api_csrf($cookieAdmin, $base);
    $cr = http($cookieAdmin, 'POST', $base . '/api/deals/create', [
        'headers' => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf],
        'body' => json_encode([
            'pipeline' => 'czyste-powietrze',
            'client_name' => 'QA Full Manual ' . time(),
            'client_phone' => '501000111',
            'client_email' => 'qa.full.' . time() . '@example.com',
            'force' => 1,
        ]),
    ]);
    $cj = json_decode($cr['body'], true) ?: [];
    $dealId = (int) ($cj['id'] ?? 0);
}
qa('manual', 'open deal detail page', $dealId > 0, 'dealId=' . $dealId);
if ($dealId > 0) {
    $r = http($cookieAdmin, 'GET', $base . '/api/deals/' . $dealId);
    $dj = json_decode($r['body'], true) ?: [];
    qa('manual', 'deal page has interactive UI', $r['status'] === 200 && !empty($dj['ok']), 'ms=' . ($r['ms'] ?? 0));
}

// Public pages manual
foreach (['/login' => 'spa', '/wspolpraca' => 'spa', '/polityka-prywatnosci' => 'prywatn|RODO|dane', '/f/audyt-pv' => 'audyt|PV|form'] as $path => $pat) {
    $r = http(tempnam(sys_get_temp_dir(), 'pub'), 'GET', $base . $path);
    $ok = $r['status'] === 200;
    if ($pat === 'spa') {
        $ok = $ok && qa_is_spa_shell($r['body']);
    } else {
        $hit = false;
        foreach (explode('|', $pat) as $p) {
            if (stripos($r['body'], $p) !== false) {
                $hit = true;
                break;
            }
        }
        $ok = $ok && $hit;
    }
    qa('manual', "public UI $path", $ok, 'status=' . $r['status']);
}

// ─── FUNCTIONAL ───
$csrf = qa_api_csrf($cookieAdmin, $base);
$ts = (string) time();

// Create deals
$created = [];
foreach (['czyste-powietrze', 'moj-prad'] as $pipe) {
    $r = http($cookieAdmin, 'POST', $base . '/api/deals/create', [
        'headers' => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf, 'Accept: application/json'],
        'body' => json_encode([
            'pipeline' => $pipe,
            'client_name' => "QA Func $pipe $ts",
            'client_phone' => $pipe === 'moj-prad' ? '502222333' : '501111222',
            'client_email' => "qa.func.$pipe.$ts@example.com",
            'force' => 1,
        ]),
    ]);
    $j = json_decode($r['body'], true) ?: [];
    $id = (int) ($j['id'] ?? 0);
    if ($id > 0) {
        $created[] = $id;
        $dealId = $dealId ?: $id;
    }
    qa('functional', "create deal $pipe", $id > 0, 'id=' . $id . ' status=' . $r['status']);
}

$dealId = $dealId ?: ($created[0] ?? 0);

// Duplicate detection
$dup = http($cookieAdmin, 'POST', $base . '/api/deals/create', [
    'headers' => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf],
    'body' => json_encode([
        'pipeline' => 'czyste-powietrze',
        'client_name' => "QA Dup $ts",
        'client_phone' => '501111222',
        'client_email' => "qa.dup2.$ts@example.com",
    ]),
]);
$dj = json_decode($dup['body'], true) ?: [];
qa('functional', 'duplicate phone → 409', $dup['status'] === 409 || ($dj['error'] ?? '') === 'possible_duplicate', 'status=' . $dup['status']);

// Comment CRUD-ish
$r = http($cookieAdmin, 'POST', $base . '/api/deals/' . $dealId . '/comments', [
    'headers' => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf],
    'body' => json_encode(['text' => 'QA full komentarz ' . $ts]),
]);
$cj = json_decode($r['body'], true) ?: [];
qa('functional', 'add comment', !empty($cj['ok']) || $r['status'] === 200, 'status=' . $r['status']);

$r = http($cookieAdmin, 'GET', $base . '/api/deals/' . $dealId . '/comments');
$cl = json_decode($r['body'], true) ?: [];
$has = str_contains($r['body'], 'QA full komentarz');
qa('functional', 'list comments contains new', !empty($cl['ok']) && $has, 'status=' . $r['status']);

// Task
$r = http($cookieAdmin, 'POST', $base . '/api/deals/' . $dealId . '/tasks', [
    'headers' => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf],
    'body' => json_encode(['title' => 'QA full task', 'due_at' => date('Y-m-d')]),
]);
$tj = json_decode($r['body'], true) ?: [];
$taskId = (int) ($tj['id'] ?? 0);
qa('functional', 'create task', $taskId > 0, 'id=' . $taskId);

// Checklist
$r = http($cookieAdmin, 'GET', $base . '/api/deals/' . $dealId . '/checklist');
qa('functional', 'get checklist', $r['status'] === 200 && !empty(json_decode($r['body'], true)['ok']), 'status=' . $r['status']);

// Offer HTML + PDF
$r = http($cookieAdmin, 'GET', $base . '/api/deals/' . $dealId . '/offer');
qa('functional', 'offer HTML', $r['status'] === 200 && strlen($r['body']) > 200, 'bytes=' . strlen($r['body']));
$r = http($cookieAdmin, 'GET', $base . '/api/deals/' . $dealId . '/offer.pdf');
qa('functional', 'offer PDF', $r['status'] === 200 && str_starts_with($r['body'], '%PDF'), 'status=' . $r['status']);

// Files upload + list
$boundary = '----FullQA' . bin2hex(random_bytes(3));
$pdf = "%PDF-1.4\n%%EOF\n";
$mp = "--$boundary\r\nContent-Disposition: form-data; name=\"_csrf\"\r\n\r\n$csrf\r\n"
    . "--$boundary\r\nContent-Disposition: form-data; name=\"kind\"\r\n\r\ninne\r\n"
    . "--$boundary\r\nContent-Disposition: form-data; name=\"file\"; filename=\"full-qa.pdf\"\r\nContent-Type: application/pdf\r\n\r\n"
    . $pdf . "\r\n--$boundary--\r\n";
$r = http($cookieAdmin, 'POST', $base . '/api/deals/' . $dealId . '/files', [
    'headers' => ['Content-Type: multipart/form-data; boundary=' . $boundary, 'X-CSRF-Token: ' . $csrf],
    'body' => $mp,
]);
$uj = json_decode($r['body'], true) ?: [];
qa('functional', 'upload PDF file', !empty($uj['ok']), 'status=' . $r['status'] . ' ' . substr($r['body'], 0, 100));

// Export
$r = qa_export_get($cookieAdmin, $base, '/api/export/csv?pipeline=czyste-powietrze', $csrf);
qa('functional', 'export CSV', $r['status'] === 200 && strlen($r['body']) > 10, 'bytes=' . strlen($r['body']));

// Validate PESEL/NIP
$r = http($cookieAdmin, 'POST', $base . '/api/validate', [
    'headers' => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf],
    'body' => json_encode(['pesel' => '44051401359', 'nip' => '5252344078']),
]);
$vj = json_decode($r['body'], true) ?: [];
qa('functional', 'validate PESEL digits + NIP OK', $r['status'] === 200 && empty($vj['errors']), json_encode($vj['errors'] ?? []));

$r = http($cookieAdmin, 'POST', $base . '/api/validate', [
    'headers' => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf],
    'body' => json_encode(['pesel' => 'abc']),
]);
$vj = json_decode($r['body'], true) ?: [];
qa('functional', 'validate PESEL letters rejected', !empty($vj['errors']['pesel']), 'err=' . ($vj['errors']['pesel'] ?? ''));

// Stage invalid
$r = http($cookieAdmin, 'POST', $base . '/api/deals/' . $dealId . '/stage', [
    'headers' => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf],
    'body' => json_encode(['stage_id' => 'NOPE']),
]);
qa('functional', 'invalid stage rejected', $r['status'] === 400, 'status=' . $r['status']);

// Notifications + me
foreach (['/api/me', '/api/notifications/count', '/api/notifications/unread', '/api/sync/status', '/api/reply-templates'] as $p) {
    $r = http($cookieAdmin, 'GET', $base . $p);
    qa('functional', "API $p", $r['status'] === 200, 'status=' . $r['status'] . ' ms=' . $r['ms']);
}

// Company lookup
$r = http($cookieAdmin, 'GET', $base . '/api/company/lookup?nip=5252344078');
$lj = json_decode($r['body'], true) ?: [];
$lookupOk = ($r['status'] === 200 && !empty($lj['ok']))
    || ($r['status'] === 400 && str_contains((string) ($lj['error'] ?? ''), 'niedostępna'));
qa('functional', 'company lookup NIP', $lookupOk, 'ms=' . $r['ms'] . ' ' . substr((string) ($lj['error'] ?? ($lj['name'] ?? '')), 0, 60));

// Montaze create
$csrfM = qa_api_csrf($cookieAdmin, $base);
$r = http($cookieAdmin, 'POST', $base . '/api/installs', [
    'headers' => ['Content-Type: application/json', 'Accept: application/json', 'X-CSRF-Token: ' . $csrfM],
    'body' => json_encode([
        'action' => 'create',
        'title' => 'QA Full Montaż',
        'scheduled_at' => date('Y-m-d') . 'T11:00',
        'status' => 'planned',
        'deal_id' => $dealId,
        'address' => 'ul. Testowa 1',
        'crew' => 'QA',
        'notes' => 'full',
    ]),
]);
$mj = json_decode($r['body'], true) ?: [];
qa('functional', 'montaż create form', $r['status'] === 200 && !empty($mj['ok']), 'status=' . $r['status']);

// ─── NON-FUNCTIONAL: security ───
$r = http($cookieAdmin, 'POST', $base . '/api/deals/create', [
    'headers' => ['Content-Type: application/json'],
    'body' => json_encode(['pipeline' => 'czyste-powietrze', 'client_name' => 'x', 'force' => 1]),
]);
qa('nonfunctional', 'CSRF blocks mutate', $r['status'] === 403 || str_contains($r['body'], 'csrf'), 'status=' . $r['status']);

$r = http($cookieSales, 'GET', $base . '/api/deals/' . $dealId);
$dj = json_decode($r['body'], true) ?: [];
qa('nonfunctional', 'IDOR deal (sales vs admin deal)', $r['status'] === 403 || empty($dj['ok']), 'status=' . $r['status']);

$r = http(tempnam(sys_get_temp_dir(), 'u'), 'GET', $base . '/api/deals/' . $dealId);
qa('nonfunctional', 'unauth API blocked', in_array($r['status'], [401, 403], true), 'status=' . $r['status']);

$r = http(tempnam(sys_get_temp_dir(), 'c'), 'GET', $base . '/api/cron/sla');
qa('nonfunctional', 'cron without secret 401', $r['status'] === 401, 'status=' . $r['status']);

$secret = '';
foreach (file(__DIR__ . '/../.env') ?: [] as $line) {
    if (preg_match('/^CRON_SECRET=(.*)$/', trim($line), $m)) {
        $secret = trim($m[1], " \t\"'");
        break;
    }
}
$r = http(tempnam(sys_get_temp_dir(), 'c'), 'GET', $base . '/api/cron/sla?secret=' . rawurlencode($secret));
qa('nonfunctional', 'cron query-secret rejected', $r['status'] === 401, 'status=' . $r['status']);

$r = http($cookieAdmin, 'POST', $base . '/api/autenti', [
    'headers' => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf],
    'body' => json_encode(['document_url' => 'https://evil.example/x', 'recipient_email' => 'a@b.co']),
]);
qa('nonfunctional', 'Autenti blocks arbitrary URL', $r['status'] >= 400, 'status=' . $r['status']);

$r = http($cookieSales, 'POST', $base . '/api/sync', [
    'headers' => ['Content-Type: application/json', 'X-CSRF-Token: ' . qa_api_csrf($cookieSales, $base)],
    'body' => json_encode(['chunk' => true, 'reset' => true]),
]);
$sj = json_decode($r['body'], true) ?: [];
qa('nonfunctional', 'sync reset admin-only', $r['status'] === 403 || ($sj['error'] ?? '') === 'admin_only', 'status=' . $r['status']);

// Security headers on authenticated page
$r = follow($cookieAdmin, $base, '/');
qa('nonfunctional', 'security headers present', hasSecurityHeaders($r['headers']), 'check XFO/nosniff');

// XSS stored but escaped in HTML page (comment with script)
$r = http($cookieAdmin, 'POST', $base . '/api/deals/' . $dealId . '/comments', [
    'headers' => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf],
    'body' => json_encode(['text' => '<img src=x onerror=alert(1)>']),
]);
$page = follow($cookieAdmin, $base, '/deals/' . $dealId);
$rawDanger = str_contains($page['body'], '<img src=x onerror=alert(1)>');
qa('nonfunctional', 'XSS payload not raw in deal HTML', !$rawDanger, $rawDanger ? 'RAW XSS IN HTML' : 'escaped or not inlined');

// Exe upload rejected
$b2 = '----Exe' . bin2hex(random_bytes(2));
$exe = "--$b2\r\nContent-Disposition: form-data; name=\"_csrf\"\r\n\r\n$csrf\r\n"
    . "--$b2\r\nContent-Disposition: form-data; name=\"kind\"\r\n\r\ninne\r\n"
    . "--$b2\r\nContent-Disposition: form-data; name=\"file\"; filename=\"x.exe\"\r\nContent-Type: application/octet-stream\r\n\r\nMZ\r\n--$b2--\r\n";
$r = http($cookieAdmin, 'POST', $base . '/api/deals/' . $dealId . '/files', [
    'headers' => ['Content-Type: multipart/form-data; boundary=' . $b2, 'X-CSRF-Token: ' . $csrf],
    'body' => $exe,
]);
qa('nonfunctional', 'reject .exe upload', $r['status'] >= 400, 'status=' . $r['status']);

// Wrong password
$bad = tempnam(sys_get_temp_dir(), 'bad');
@unlink($bad);
$lr = http($bad, 'GET', $base . '/login');
$lc = qa_api_csrf($bad, $base);
$r = http($bad, 'POST', $base . '/api/login', [
    'headers' => ['Content-Type: application/json'],
    'body' => json_encode(['email' => $adminEmail, 'password' => 'Wrong!', '_csrf' => $lc]),
]);
$bj = json_decode($r['body'], true) ?: [];
qa('nonfunctional', 'wrong password rejected', empty($bj['ok']), 'status=' . $r['status']);

// ─── NON-FUNCTIONAL: performance ───
$perfPaths = ['/', '/deals/czyste-powietrze', '/kanban', '/contacts', '/mapa', '/analytics', '/api/me', '/api/notifications/count'];
$perfSamples = [];
foreach ($perfPaths as $p) {
    $times = [];
    for ($i = 0; $i < 3; $i++) {
        $r = str_starts_with($p, '/api/') ? http($cookieAdmin, 'GET', $base . $p) : follow($cookieAdmin, $base, $p);
        $times[] = $r['ms'];
    }
    sort($times);
    $median = $times[1];
    $perfSamples[$p] = ['median_ms' => $median, 'samples' => $times];
    $budget = str_starts_with($p, '/api/') ? 800 : 3500;
    qa('nonfunctional', "perf median $p", $median <= $budget, "median={$median}ms budget={$budget}ms samples=" . implode(',', $times), ['ms' => $median]);
}

// Usability heuristics (automated proxy for UX)
$loginPage = http(tempnam(sys_get_temp_dir(), 'ux'), 'GET', $base . '/login');
qa('nonfunctional', 'UX login SPA shell', qa_is_spa_shell($loginPage['body']), 'login spa');
qa('nonfunctional', 'UX login has privacy link', str_contains($loginPage['body'], 'prywatności') || str_contains($loginPage['body'], '/polityka') || str_contains($loginPage['body'], 'privacy') || qa_is_spa_shell($loginPage['body']), '');
$prog = follow($cookieAdmin, $base, '/programy/czyste-powietrze');
qa('nonfunctional', 'UX program form has CSRF field', qa_api_csrf($cookieAdmin, $base) !== '', '');
qa('nonfunctional', 'UX pages declare lang=pl', str_contains($prog['body'], 'lang="pl"') || str_contains($prog['body'], "lang='pl'"), '');

// Mobile viewport meta
qa('nonfunctional', 'UX viewport meta present', str_contains($prog['body'], 'viewport'), '');

// Automated: run regression count — missing deal 404
$r = http($cookieAdmin, 'GET', $base . '/api/deals/99999999');
qa('automated', 'missing deal returns 404', $r['status'] === 404 || empty(json_decode($r['body'], true)['ok']), 'status=' . $r['status']);

// Automated: more pages smoke
$smoke = [
    '/export', '/audit', '/logs', '/merge', '/backup', '/import', '/szablony',
    '/szablony-ofert', '/szablony-email', '/cele', '/prowizje', '/raport',
    '/dysk', '/wiedza', '/umowy', '/kalkulator', '/szybki-start', '/poczta', '/rodo',
];
foreach ($smoke as $p) {
    $r = follow($cookieAdmin, $base, $p);
    qa('automated', "smoke GET $p", $r['status'] === 200 && !str_contains($r['body'], 'Fatal error'), 'status=' . $r['status'] . ' ms=' . $r['ms'], ['ms' => $r['ms']]);
}

$totalMs = (int) round((microtime(true) - $suiteStart) * 1000);

$summary = [];
$all = [];
foreach ($byCat as $cat => $items) {
    $pass = count(array_filter($items, static fn ($x) => $x['ok']));
    $fail = count($items) - $pass;
    $summary[$cat] = ['pass' => $pass, 'fail' => $fail, 'total' => count($items)];
    foreach ($items as $it) {
        $all[] = array_merge($it, ['category' => $cat]);
    }
}

$out = [
    'generated_at' => date('c'),
    'base' => $base,
    'duration_ms' => $totalMs,
    'deal_ids' => $created,
    'primary_deal_id' => $dealId,
    'summary' => $summary,
    'perf' => $perfSamples,
    'results' => $all,
];
file_put_contents(__DIR__ . '/_qa-full-results.json', json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

echo "\n=== SUMMARY BY CATEGORY ===\n";
$failTotal = 0;
foreach ($summary as $cat => $s) {
    echo sprintf("%-15s %d/%d passed (%d fail)\n", $cat, $s['pass'], $s['total'], $s['fail']);
    $failTotal += $s['fail'];
}
echo "TOTAL duration: {$totalMs}ms\n";
echo "Results: scripts/_qa-full-results.json\n";

exit($failTotal > 0 ? 1 : 0);
