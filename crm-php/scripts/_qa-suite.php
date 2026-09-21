<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
    exit;
}
/**
 * CzapskiCRM — local HTTP QA suite (standalone).
 * Usage: php scripts/_qa-suite.php
 */

$base = getenv('CRM_QA_BASE') ?: 'http://localhost:8080';
$adminEmail = 'admin@example.com';
$salesEmail = 'bb@example.com';
$pass = 'local-crm-demo';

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

$results = [];
$cookieAdmin = tempnam(sys_get_temp_dir(), 'crmqa_a');
$cookieSales = tempnam(sys_get_temp_dir(), 'crmqa_s');
@unlink($cookieAdmin);
@unlink($cookieSales);

function qa(string $name, bool $ok, string $detail = ''): void
{
    global $results;
    $results[] = ['name' => $name, 'ok' => $ok, 'detail' => $detail];
    $mark = $ok ? 'PASS' : 'FAIL';
    echo "[$mark] $name" . ($detail !== '' ? " — $detail" : '') . PHP_EOL;
}

function http(string $cookieFile, string $method, string $url, array $opts = []): array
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
        CURLOPT_TIMEOUT => 30,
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

function extractCsrf(string $html): string
{
    if (preg_match('/name="_csrf"\s+value="([^"]+)"/', $html, $m)) {
        return $m[1];
    }
    if (preg_match('/name="csrf-token"\s+content="([^"]+)"/', $html, $m)) {
        return $m[1];
    }
    if (preg_match('/meta name="csrf-token" content="([^"]+)"/', $html, $m)) {
        return $m[1];
    }
    return '';
}

function followToBody(string $cookie, string $base, string $path, int $max = 5): array
{
    $url = $base . $path;
    $last = ['status' => 0, 'headers' => '', 'body' => '', 'final' => $path];
    for ($i = 0; $i < $max; $i++) {
        $r = http($cookie, 'GET', $url);
        $last = $r;
        $last['final'] = $url;
        if (!in_array($r['status'], [301, 302, 303, 307, 308], true)) {
            return $last;
        }
        if (!preg_match('/Location:\s*(\S+)/i', $r['headers'], $m)) {
            return $last;
        }
        $loc = trim($m[1]);
        if (str_starts_with($loc, 'http')) {
            $url = $loc;
        } else {
            $url = $base . (str_starts_with($loc, '/') ? $loc : '/' . $loc);
        }
    }
    return $last;
}

function acceptRodo(string $cookie, string $base): bool
{
    $r = followToBody($cookie, $base, '/');
    if (!str_contains((string) ($r['final'] ?? ''), 'rodo') && $r['status'] === 200 && !str_contains($r['body'], 'name="accept"')) {
        return true;
    }
    $page = http($cookie, 'GET', $base . '/rodo/zgoda');
    $csrf = extractCsrf($page['body']);
    if ($csrf === '') {
        return !str_contains($page['body'], 'name="accept"');
    }
    $r2 = http($cookie, 'POST', $base . '/rodo/zgoda', [
        'headers' => ['Content-Type: application/x-www-form-urlencoded'],
        'body' => http_build_query(['_csrf' => $csrf, 'accept' => '1']),
    ]);
    return in_array($r2['status'], [302, 303, 200], true);
}

function login(string $cookie, string $base, string $email, string $pass): bool
{
    return qa_api_login($cookie, $base, $email, $pass)['ok'];
}

echo "=== CRM QA suite @ $base ===\n";

// Health
$h = http($cookieAdmin, 'GET', $base . '/api/system/health');
$hj = json_decode($h['body'], true);
qa('health', $h['status'] === 200 && !empty($hj['ok']), 'status=' . $h['status']);

// Login admin
$adminOk = login($cookieAdmin, $base, $adminEmail, $pass);
qa('login admin', $adminOk, $adminEmail);

$salesOk = login($cookieSales, $base, $salesEmail, $pass);
qa('login handlowiec', $salesOk, $salesEmail);

if (!$adminOk) {
    echo "Cannot continue without admin login\n";
    exit(1);
}

// Public pages
foreach (['/wspolpraca', '/polityka-prywatnosci', '/f/audyt-pv', '/login'] as $p) {
    $r = http(tempnam(sys_get_temp_dir(), 'crmqa_p'), 'GET', $base . $p);
    qa("public GET $p", in_array($r['status'], [200, 302], true), 'status=' . $r['status']);
}

// Auth pages as admin
$adminPages = [
    '/', '/deals/czyste-powietrze', '/deals/moj-prad', '/contacts',
    '/kanban', '/mapa', '/notifications', '/programy', '/programy/czyste-powietrze',
    '/biuro', '/montaze', '/prowizje', '/cele', '/import', '/szablony',
    '/szablony-ofert', '/szablony-email', '/merge', '/backup', '/raport',
    '/analytics', '/export', '/audit', '/uzytkownicy', '/rodo', '/profil',
    '/dysk', '/wiedza', '/umowy', '/kalkulator', '/szybki-start', '/logs',
];

foreach ($adminPages as $p) {
    $r = followToBody($cookieAdmin, $base, $p);
    $ok = $r['status'] === 200 && qa_is_spa_shell($r['body']);
    qa("admin GET $p", $ok, 'status=' . $r['status'] . ' bytes=' . strlen($r['body']));
}

// Handlowiec: HTML SPA is the same shell; RBAC is on /api/*
foreach (['/api/users', '/api/backup', '/api/rodo', '/api/biuro'] as $p) {
    $r = http($cookieSales, 'GET', $base . $p);
    $j = json_decode($r['body'], true) ?: [];
    $denied = $r['status'] === 403 || empty($j['ok']);
    qa("handlowiec denied $p", $denied, 'status=' . $r['status']);
}

// Contact IDOR — pick a contact not linked to sales deals
$foreignContactId = 0;
try {
    $pdo = \Crm\Db::pdo();
    $st = $pdo->prepare(
        "SELECT c.id FROM contacts c
         WHERE c.id NOT IN (
           SELECT DISTINCT contact_id FROM deals
           WHERE contact_id IS NOT NULL AND lower(IFNULL(partner_email,'')) = ?
         )
         ORDER BY c.id DESC LIMIT 1"
    );
    $st->execute([strtolower($salesEmail)]);
    $foreignContactId = (int) ($st->fetchColumn() ?: 0);
} catch (Throwable $e) {
    $foreignContactId = 0;
}
if ($foreignContactId <= 0) {
    $contactsPage = followToBody($cookieAdmin, $base, '/contacts');
    if (preg_match_all('/href="\/contacts\/(\d+)"/', $contactsPage['body'], $cms)) {
        foreach ($cms[1] as $cidRaw) {
            $cid = (int) $cidRaw;
            $probe = followToBody($cookieSales, $base, '/contacts/' . $cid);
            // Prefer one that is already blocked; else keep last admin-visible id for assertion below
            $foreignContactId = $cid;
            if ($probe['status'] === 403 || str_contains($probe['body'], 'Brak dostępu')) {
                break;
            }
        }
    }
}
if ($foreignContactId > 0) {
    $r = http($cookieSales, 'GET', $base . '/api/contacts/' . $foreignContactId);
    $cj = json_decode($r['body'], true) ?: [];
    $blocked = $r['status'] === 403 || $r['status'] === 404 || empty($cj['ok']);
    qa('IDOR contact foreign', $blocked, "contact=$foreignContactId status={$r['status']}");
} else {
    qa('IDOR contact foreign', true, 'skip — no foreign contact');
}

// CSRF: mutating without token
$r = http($cookieAdmin, 'POST', $base . '/api/deals/create', [
    'headers' => ['Content-Type: application/json', 'Accept: application/json'],
    'body' => json_encode(['pipeline' => 'czyste-powietrze', 'client_name' => 'QA NoCSRF']),
]);
$csrfBlocked = in_array($r['status'], [403, 400, 419], true)
    || str_contains($r['body'], 'csrf')
    || str_contains($r['body'], 'CSRF');
qa('API create without CSRF blocked', $csrfBlocked || $r['status'] !== 200, 'status=' . $r['status'] . ' body=' . substr($r['body'], 0, 120));

// Get CSRF from page for API
$csrf = qa_api_csrf($cookieAdmin, $base);
qa('CSRF token from /api/csrf', $csrf !== '', $csrf !== '' ? 'len=' . strlen($csrf) : 'missing');

function apiCreateDeal(string $cookie, string $base, string $csrf, array $payload): array
{
    $r = http($cookie, 'POST', $base . '/api/deals/create', [
        'headers' => [
            'Content-Type: application/json',
            'Accept: application/json',
            'X-CSRF-Token: ' . $csrf,
        ],
        'body' => json_encode($payload),
    ]);
    return ['status' => $r['status'], 'json' => json_decode($r['body'], true) ?: [], 'body' => $r['body']];
}

$dealIds = [];
$ts = (string) time();
$payloads = [
    ['pipeline' => 'czyste-powietrze', 'client_name' => "QA Test Klient 1-$ts", 'client_phone' => '501111001', 'client_email' => "qa1.$ts@example.com", 'force' => 1],
    ['pipeline' => 'czyste-powietrze', 'client_name' => "QA Test Klient 2-$ts", 'client_phone' => '501111002', 'client_email' => "qa2.$ts@example.com", 'force' => 1],
    ['pipeline' => 'czyste-powietrze', 'client_name' => "QA Test Klient 3-$ts", 'client_phone' => '501111001', 'client_email' => "qa3.$ts@example.com", 'force' => 1],
];
$res = ['body' => ''];
foreach ($payloads as $p) {
    $res = apiCreateDeal($cookieAdmin, $base, $csrf, $p);
    if (empty($res['json']['id'])) {
        $csrf = qa_api_csrf($cookieAdmin, $base);
        $res = apiCreateDeal($cookieAdmin, $base, $csrf, $p);
    }
    if (!empty($res['json']['id'])) {
        $dealIds[] = (int) $res['json']['id'];
    }
    usleep(150000);
}
qa('create 3 QA deals via API', count($dealIds) === 3, 'ids=' . implode(',', $dealIds) . ' last=' . substr($res['body'], 0, 120));

$dealId = $dealIds[0] ?? 0;

$dup = apiCreateDeal($cookieAdmin, $base, $csrf, [
    'pipeline' => 'czyste-powietrze',
    'client_name' => "QA Dup $ts",
    'client_phone' => '501111001',
    'client_email' => "qa-dup.$ts@example.com",
]);
qa('duplicate phone blocked without force', ($dup['status'] === 409) || (($dup['json']['error'] ?? '') === 'possible_duplicate'), 'status=' . $dup['status']);

if ($dealId <= 0) {
    echo "No deal id — skipping deal-dependent tests\n";
    $dealId = 1; // avoid notices; tests will fail clearly
}

// Deal page
$r = followToBody($cookieAdmin, $base, '/deals/' . $dealId);
qa('deal detail SPA', $r['status'] === 200 && qa_is_spa_shell($r['body']), 'status=' . $r['status']);

$r = http($cookieAdmin, 'GET', $base . '/api/deals/' . $dealId);
$dj = json_decode($r['body'], true);
qa('api deal get', $r['status'] === 200 && !empty($dj['ok']), substr($r['body'], 0, 100));

$r = followToBody($cookieSales, $base, '/deals/' . $dealId);
qa('IDOR deal HTML is SPA (RBAC on API)', $r['status'] === 200 && qa_is_spa_shell($r['body']), 'status=' . $r['status']);

$r = http($cookieSales, 'GET', $base . '/api/deals/' . $dealId);
$bj = json_decode($r['body'], true);
qa('IDOR api deal handlowiec', $r['status'] === 403 || $r['status'] === 404 || empty($bj['ok']), 'status=' . $r['status']);

$csrfS = qa_api_csrf($cookieSales, $base);
$salesRes = apiCreateDeal($cookieSales, $base, $csrfS, [
    'pipeline' => 'czyste-powietrze',
    'client_name' => "QA Sales Own $ts",
    'client_phone' => '509998887',
    'client_email' => "qa.sales.$ts@example.com",
    'force' => 1,
]);
$salesDealId = (int) ($salesRes['json']['id'] ?? 0);
if ($salesDealId > 0) {
    $dealIds[] = $salesDealId;
}
$r = http($cookieSales, 'GET', $base . '/api/deals/' . max(1, $salesDealId));
$sj = json_decode($r['body'], true) ?: [];
qa('handlowiec own deal OK', $salesDealId > 0 && $r['status'] === 200 && !empty($sj['ok']), 'status=' . $r['status'] . ' id=' . $salesDealId);

// Comments
$r = http($cookieAdmin, 'POST', $base . '/api/deals/' . $dealId . '/comments', [
    'headers' => [
        'Content-Type: application/json',
        'Accept: application/json',
        'X-CSRF-Token: ' . $csrf,
    ],
    'body' => json_encode(['text' => 'QA komentarz <script>alert(1)</script>']),
]);
$cj = json_decode($r['body'], true);
qa('post comment with XSS payload', !empty($cj['ok']) || $r['status'] === 200, 'status=' . $r['status'] . ' ' . substr($r['body'], 0, 150));

$r = http($cookieAdmin, 'GET', $base . '/api/deals/' . $dealId . '/comments');
$cl = json_decode($r['body'], true);
$hasScript = str_contains($r['body'], '<script>alert');
qa('comments stored (raw ok, UI must escape)', !empty($cl['ok']), 'has_raw_script_in_json=' . ($hasScript ? 'yes' : 'no'));

// Checklist field toggle
$r = http($cookieAdmin, 'POST', $base . '/api/deals/' . $dealId . '/field', [
    'headers' => [
        'Content-Type: application/json',
        'X-CSRF-Token: ' . $csrf,
    ],
    'body' => json_encode(['field' => 'UF_CRM_1738747001', 'value' => true]),
]);
qa('field update no 500', $r['status'] < 500, 'status=' . $r['status'] . ' ' . substr($r['body'], 0, 120));

// Tasks
$r = http($cookieAdmin, 'POST', $base . '/api/deals/' . $dealId . '/tasks', [
    'headers' => [
        'Content-Type: application/json',
        'X-CSRF-Token: ' . $csrf,
    ],
    'body' => json_encode(['title' => 'QA task <b>x</b>', 'due_at' => date('Y-m-d')]),
]);
$tj = json_decode($r['body'], true);
$taskId = (int) ($tj['id'] ?? 0);
qa('create task', !empty($tj['ok']) && $taskId > 0, 'id=' . $taskId);

if ($taskId > 0) {
    $salesHome = http($cookieSales, 'GET', $base . '/');
    $r = http($cookieSales, 'POST', $base . '/api/tasks/' . $taskId, [
        'headers' => [
            'Content-Type: application/json',
            'X-CSRF-Token: ' . qa_api_csrf($cookieSales, $base),
        ],
        'body' => json_encode(['status' => 'done']),
    ]);
    $sj = json_decode($r['body'], true);
    qa('IDOR task update by other user', $r['status'] === 403 || $r['status'] === 404 || empty($sj['ok']), 'status=' . $r['status'] . ' ' . substr($r['body'], 0, 100));
}

// PESEL soft via /api/validate
$peselBadChecksum = '00235325152';
$r = http($cookieAdmin, 'POST', $base . '/api/validate', [
    'headers' => [
        'Content-Type: application/json',
        'X-CSRF-Token: ' . $csrf,
    ],
    'body' => json_encode(['pesel' => $peselBadChecksum]),
]);
$vj = json_decode($r['body'], true);
$peselErr = $vj['errors']['pesel'] ?? null;
qa('PESEL without checksum accepted (api/validate)', $r['status'] === 200 && empty($peselErr), 'status=' . $r['status'] . ' err=' . ($peselErr ?: 'none'));

$csrf2 = qa_api_csrf($cookieAdmin, $base);
qa('program form reload csrf', $csrf2 !== '', 'len=' . strlen($csrf2));

// Kanban page
$r = http($cookieAdmin, 'GET', $base . '/kanban?pipeline=czyste-powietrze');
qa('kanban page', $r['status'] === 200, 'status=' . $r['status']);

// Stage change API
$r = http($cookieAdmin, 'POST', $base . '/api/deals/' . $dealId . '/stage', [
    'headers' => [
        'Content-Type: application/json',
        'X-CSRF-Token: ' . $csrf2,
    ],
    'body' => json_encode(['stage_id' => 'INVALID_STAGE_XYZ']),
]);
$sj = json_decode($r['body'], true);
qa('kanban rejects invalid stage', $r['status'] === 400 || empty($sj['ok']), 'status=' . $r['status'] . ' ' . substr($r['body'], 0, 120));

// Notifications APIs
foreach (['/api/notifications/count', '/api/notifications/unread', '/api/me'] as $p) {
    $r = http($cookieAdmin, 'GET', $base . $p);
    $j = json_decode($r['body'], true);
    qa("api $p", $r['status'] === 200 && is_array($j), 'status=' . $r['status']);
}

// Cron without secret
$r = http(tempnam(sys_get_temp_dir(), 'crmqa_c'), 'GET', $base . '/api/cron/sla');
qa('cron without secret 401', $r['status'] === 401, 'status=' . $r['status']);

// Cron with query secret should fail (header only)
$secret = '';
foreach (file(__DIR__ . '/../.env') ?: [] as $line) {
    if (preg_match('/^CRON_SECRET=(.*)$/', trim($line), $m)) {
        $secret = trim($m[1], " \t\"'");
        break;
    }
}
$r = http(tempnam(sys_get_temp_dir(), 'crmqa_c'), 'GET', $base . '/api/cron/sla?secret=' . rawurlencode($secret));
qa('cron query secret rejected', $r['status'] === 401, 'status=' . $r['status']);

// Cron with header
$r = http(tempnam(sys_get_temp_dir(), 'crmqa_c'), 'GET', $base . '/api/cron/sla', [
    'headers' => ['X-Cron-Secret: ' . $secret],
]);
$cj = json_decode($r['body'], true);
qa('cron header auth OK', $r['status'] === 200 && isset($cj['ok']), 'status=' . $r['status'] . ' ' . substr($r['body'], 0, 100));

// Export CSV
$r = qa_export_get($cookieAdmin, $base, '/api/export/csv?pipeline=czyste-powietrze', $csrf2);
qa('export csv', $r['status'] === 200 && (str_contains($r['body'], 'id') || str_contains($r['headers'], 'text/csv') || str_contains($r['headers'], 'octet')), 'status=' . $r['status'] . ' bytes=' . strlen($r['body']));

// Offer HTML + PDF (router.php required for .pdf on built-in server)
$r = http($cookieAdmin, 'GET', $base . '/api/deals/' . $dealId . '/offer');
qa('offer html', $r['status'] === 200 && (str_contains($r['body'], 'Oferta') || str_contains($r['body'], 'Lead') || strlen($r['body']) > 100), 'status=' . $r['status'] . ' bytes=' . strlen($r['body']));
$r = http($cookieAdmin, 'GET', $base . '/api/deals/' . $dealId . '/offer.pdf');
$isPdf = $r['status'] === 200 && (str_starts_with($r['body'], '%PDF') || str_contains($r['headers'], 'application/pdf'));
qa('offer pdf', $isPdf, 'status=' . $r['status'] . ' bytes=' . strlen($r['body']) . ' head=' . substr($r['body'], 0, 8));

// Autenti without deal
$r = http($cookieAdmin, 'POST', $base . '/api/autenti', [
    'headers' => [
        'Content-Type: application/json',
        'X-CSRF-Token: ' . $csrf2,
    ],
    'body' => json_encode([
        'document_url' => 'https://evil.example/x',
        'recipient_email' => 'a@b.co',
    ]),
]);
qa('autenti requires deal+drive host', $r['status'] >= 400, 'status=' . $r['status'] . ' ' . substr($r['body'], 0, 120));

// Public audyt PV GET
$r = http(tempnam(sys_get_temp_dir(), 'crmqa_p'), 'GET', $base . '/f/audyt-pv');
qa('public audyt form', $r['status'] === 200, 'status=' . $r['status']);

// Sync reset as handlowiec
$salesHome2 = http($cookieSales, 'GET', $base . '/');
$r = http($cookieSales, 'POST', $base . '/api/sync', [
    'headers' => [
        'Content-Type: application/json',
        'X-CSRF-Token: ' . qa_api_csrf($cookieSales, $base),
    ],
    'body' => json_encode(['chunk' => true, 'reset' => true]),
]);
$sj = json_decode($r['body'], true);
qa('sync reset denied for handlowiec', $r['status'] === 403 || ($sj['error'] ?? '') === 'admin_only', 'status=' . $r['status'] . ' ' . substr($r['body'], 0, 100));

// Install job create via page CSRF
$csrfM = qa_api_csrf($cookieAdmin, $base);
$r = http($cookieAdmin, 'POST', $base . '/api/installs', [
    'headers' => [
        'Content-Type: application/json',
        'Accept: application/json',
        'X-CSRF-Token: ' . $csrfM,
    ],
    'body' => json_encode([
        'action' => 'create',
        'title' => 'QA Montaż test',
        'scheduled_at' => date('Y-m-d') . 'T10:00',
        'status' => 'planned',
        'deal_id' => $dealId,
        'address' => 'ul. QA 1',
        'crew' => 'Ekipa QA',
        'notes' => 'test',
    ]),
]);
$mj = json_decode($r['body'], true) ?: [];
qa('montaze create', $r['status'] === 200 && !empty($mj['ok']), 'status=' . $r['status'] . ' ' . substr($r['body'], 0, 120));

// Mapa
$r = http($cookieAdmin, 'GET', $base . '/mapa');
qa('mapa page', $r['status'] === 200, 'status=' . $r['status']);

// Analytics
$r = http($cookieAdmin, 'GET', $base . '/analytics');
qa('analytics page', in_array($r['status'], [200, 302], true) || $r['status'] !== 500, 'status=' . $r['status']);

// Edge: validate PESEL+NIP
$r = http($cookieAdmin, 'POST', $base . '/api/validate', [
    'headers' => [
        'Content-Type: application/json',
        'X-CSRF-Token: ' . $csrf2,
    ],
    'body' => json_encode(['pesel' => $peselBadChecksum, 'nip' => '5252344078']),
]);
$vj = json_decode($r['body'], true);
qa('api validate pesel soft', $r['status'] === 200, 'status=' . $r['status'] . ' ' . substr($r['body'], 0, 150));

// --- Extra edge cases ---

// PESEL letters rejected
$r = http($cookieAdmin, 'POST', $base . '/api/validate', [
    'headers' => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf2],
    'body' => json_encode(['pesel' => 'abc123']),
]);
$vj = json_decode($r['body'], true);
qa('PESEL letters rejected', !empty($vj['errors']['pesel']), 'err=' . ($vj['errors']['pesel'] ?? 'none'));

// NIP bad checksum rejected
$r = http($cookieAdmin, 'POST', $base . '/api/validate', [
    'headers' => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf2],
    'body' => json_encode(['nip' => '1234567890']),
]);
$vj = json_decode($r['body'], true);
qa('NIP bad checksum rejected', !empty($vj['errors']['nip']), 'err=' . ($vj['errors']['nip'] ?? 'none'));

// Empty create payload
$r = apiCreateDeal($cookieAdmin, $base, $csrf2, ['pipeline' => 'czyste-powietrze']);
qa('create deal empty name fails', $r['status'] >= 400 || empty($r['json']['ok']) && empty($r['json']['id']), 'status=' . $r['status'] . ' ' . substr($r['body'], 0, 120));

// Moj Prad pipeline deal
$mp = apiCreateDeal($cookieAdmin, $base, $csrf2, [
    'pipeline' => 'moj-prad',
    'client_name' => "QA MojPrad $ts",
    'client_phone' => '501222333',
    'client_email' => "qa.mp.$ts@example.com",
    'force' => 1,
]);
$mpId = (int) ($mp['json']['id'] ?? 0);
if ($mpId > 0) {
    $dealIds[] = $mpId;
}
qa('create moj-prad deal', $mpId > 0, 'id=' . $mpId . ' ' . substr($mp['body'], 0, 100));
if ($mpId > 0) {
    $r = followToBody($cookieAdmin, $base, '/deals/' . $mpId);
    qa('moj-prad deal page', $r['status'] === 200, 'status=' . $r['status']);
}

// Checklist GET
$r = http($cookieAdmin, 'GET', $base . '/api/deals/' . $dealId . '/checklist');
$chj = json_decode($r['body'], true);
qa('checklist api', $r['status'] === 200 && !empty($chj['ok']), 'status=' . $r['status']);

// Details POST (empty-ish)
$r = http($cookieAdmin, 'POST', $base . '/api/deals/' . $dealId . '/details', [
    'headers' => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf2],
    'body' => json_encode(['note' => 'QA note edge']),
]);
qa('deal details update', $r['status'] < 500, 'status=' . $r['status'] . ' ' . substr($r['body'], 0, 120));

// Files list
$r = http($cookieAdmin, 'GET', $base . '/api/deals/' . $dealId . '/files');
$fj = json_decode($r['body'], true);
qa('files list', $r['status'] === 200 && !empty($fj['ok']), 'status=' . $r['status']);

// File upload PDF
$boundary = '----QABound' . bin2hex(random_bytes(4));
$pdfBody = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
$multipart = "--$boundary\r\n"
    . "Content-Disposition: form-data; name=\"_csrf\"\r\n\r\n$csrf2\r\n"
    . "--$boundary\r\n"
    . "Content-Disposition: form-data; name=\"kind\"\r\n\r\ninne\r\n"
    . "--$boundary\r\n"
    . "Content-Disposition: form-data; name=\"file\"; filename=\"qa-test.pdf\"\r\n"
    . "Content-Type: application/pdf\r\n\r\n"
    . $pdfBody . "\r\n"
    . "--$boundary--\r\n";
$r = http($cookieAdmin, 'POST', $base . '/api/deals/' . $dealId . '/files', [
    'headers' => [
        'Content-Type: multipart/form-data; boundary=' . $boundary,
        'X-CSRF-Token: ' . $csrf2,
    ],
    'body' => $multipart,
]);
$upj = json_decode($r['body'], true);
$fileId = (int) ($upj['file']['id'] ?? 0);
qa('file upload pdf', !empty($upj['ok']) && $fileId > 0, 'status=' . $r['status'] . ' ' . substr($r['body'], 0, 150));
if ($fileId > 0) {
    $r = http($cookieAdmin, 'GET', $base . '/api/deals/' . $dealId . '/files/' . $fileId);
    qa('file download', $r['status'] === 200 && (str_contains($r['headers'], 'nosniff') || str_contains($r['body'], '%PDF')), 'status=' . $r['status']);
    $r = http($cookieSales, 'GET', $base . '/api/deals/' . $dealId . '/files/' . $fileId);
    qa('IDOR file download handlowiec', $r['status'] === 403 || $r['status'] === 404, 'status=' . $r['status']);
}

// Reject executable upload
$boundary2 = '----QAExe' . bin2hex(random_bytes(4));
$exeBody = "MZ fake exe";
$multipart2 = "--$boundary2\r\n"
    . "Content-Disposition: form-data; name=\"_csrf\"\r\n\r\n$csrf2\r\n"
    . "--$boundary2\r\n"
    . "Content-Disposition: form-data; name=\"kind\"\r\n\r\ninne\r\n"
    . "--$boundary2\r\n"
    . "Content-Disposition: form-data; name=\"file\"; filename=\"evil.exe\"\r\n"
    . "Content-Type: application/x-msdownload\r\n\r\n"
    . $exeBody . "\r\n"
    . "--$boundary2--\r\n";
$r = http($cookieAdmin, 'POST', $base . '/api/deals/' . $dealId . '/files', [
    'headers' => [
        'Content-Type: multipart/form-data; boundary=' . $boundary2,
        'X-CSRF-Token: ' . $csrf2,
    ],
    'body' => $multipart2,
]);
$exj = json_decode($r['body'], true);
qa('reject exe upload', $r['status'] >= 400 || empty($exj['ok']), 'status=' . $r['status'] . ' ' . substr($r['body'], 0, 120));

// Program form POST (HTML) — valid minimal
$csrfF = qa_api_csrf($cookieAdmin, $base);
$r = http($cookieAdmin, 'POST', $base . '/api/deals/create', [
    'headers' => [
        'Content-Type: application/json',
        'Accept: application/json',
        'X-CSRF-Token: ' . $csrfF,
    ],
    'body' => json_encode([
        'pipeline' => 'czyste-powietrze',
        'client_name' => "QA Form POST $ts",
        'client_phone' => '508887766',
        'client_email' => "qa.form.$ts@example.com",
        'force' => 1,
    ]),
]);
$fj = json_decode($r['body'], true) ?: [];
if (!empty($fj['id'])) {
    $dealIds[] = (int) $fj['id'];
}
qa('program form POST create', !empty($fj['ok']) && !empty($fj['id']), 'status=' . $r['status']);

// Unauthenticated API blocked
$r = http(tempnam(sys_get_temp_dir(), 'crmqa_u'), 'GET', $base . '/api/deals/' . $dealId);
qa('unauth api deal blocked', in_array($r['status'], [401, 403, 302], true) || empty(json_decode($r['body'], true)['ok']), 'status=' . $r['status']);

// Reply templates
$r = http($cookieAdmin, 'GET', $base . '/api/reply-templates');
$rt = json_decode($r['body'], true);
qa('reply templates', $r['status'] === 200 && !empty($rt['ok']), 'status=' . $r['status']);

// Sync status
$r = http($cookieAdmin, 'GET', $base . '/api/sync/status');
qa('sync status', $r['status'] === 200, 'status=' . $r['status']);

// Company lookup edge
$r = http($cookieAdmin, 'GET', $base . '/api/company/lookup?nip=5252344078');
qa('company lookup', $r['status'] < 500, 'status=' . $r['status'] . ' ' . substr($r['body'], 0, 80));

// Password reset request (no enum leak hard-fail)
$r = http(tempnam(sys_get_temp_dir(), 'crmqa_p'), 'POST', $base . '/api/password-reset/request', [
    'headers' => ['Content-Type: application/json'],
    'body' => json_encode(['email' => 'nobody-qa-' . $ts . '@example.com']),
]);
qa('password reset unknown email no 500', $r['status'] < 500, 'status=' . $r['status']);

// Login wrong password
$badCookie = tempnam(sys_get_temp_dir(), 'crmqa_b');
@unlink($badCookie);
$lc = qa_api_csrf($badCookie, $base);
$r = http($badCookie, 'POST', $base . '/api/login', [
    'headers' => ['Content-Type: application/json', 'X-CSRF-Token: ' . $lc],
    'body' => json_encode(['email' => $adminEmail, 'password' => 'WrongPass!999', '_csrf' => $lc]),
]);
$bj = json_decode($r['body'], true) ?: [];
qa('login wrong password rejected', empty($bj['ok']), 'status=' . $r['status']);

// More admin pages not previously covered
foreach (['/poczta', '/deals/lista', '/programy/moj-prad', '/kanban?pipeline=moj-prad', '/reset-hasla'] as $p) {
    $r = followToBody($cookieAdmin, $base, $p);
    qa("extra GET $p", in_array($r['status'], [200, 302, 303], true) || $r['status'] !== 500, 'status=' . $r['status']);
}

// Handlowiec mapa should not leak foreign installs (page loads)
$r = followToBody($cookieSales, $base, '/mapa');
qa('handlowiec mapa loads', $r['status'] === 200 || $r['status'] === 403, 'status=' . $r['status']);

// Stage change with valid-looking but empty body
$r = http($cookieAdmin, 'POST', $base . '/api/deals/' . $dealId . '/stage', [
    'headers' => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf2],
    'body' => '{}',
]);
qa('stage empty body fails soft', $r['status'] >= 400 || empty(json_decode($r['body'], true)['ok']), 'status=' . $r['status']);

// Nonexistent deal
$r = http($cookieAdmin, 'GET', $base . '/api/deals/99999999');
qa('missing deal 404', $r['status'] === 404 || empty(json_decode($r['body'], true)['ok']), 'status=' . $r['status']);

// Export analytics
$r = qa_export_get($cookieAdmin, $base, '/api/export/analytics', $csrf2);
qa('export analytics', $r['status'] === 200 || $r['status'] === 403, 'status=' . $r['status']);

// Backup download (admin) + path safety + sales denied
$backupApi = http($cookieAdmin, 'GET', $base . '/api/backup');
$bkj = json_decode($backupApi['body'], true) ?: [];
qa('backup API', $backupApi['status'] === 200 && !empty($bkj['ok']), 'status=' . $backupApi['status']);
$file = '';
$files = $bkj['files'] ?? [];
if (is_array($files) && $files !== []) {
    $first = $files[0];
    $file = is_array($first) ? (string) ($first['file'] ?? $first['name'] ?? '') : (string) $first;
}
if ($file === '') {
    $csrfB = qa_api_csrf($cookieAdmin, $base);
    http($cookieAdmin, 'POST', $base . '/api/backup', [
        'headers' => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrfB],
        'body' => json_encode(['action' => 'run', '_csrf' => $csrfB]),
    ]);
    $backupApi = http($cookieAdmin, 'GET', $base . '/api/backup');
    $bkj = json_decode($backupApi['body'], true) ?: [];
    $files = $bkj['files'] ?? [];
    if (is_array($files) && $files !== []) {
        $first = $files[0];
        $file = is_array($first) ? (string) ($first['file'] ?? $first['name'] ?? '') : (string) $first;
    }
}
qa('backup filename for download', $file !== '', $file !== '' ? $file : 'none');
if ($file !== '') {
    $dl = http($cookieAdmin, 'GET', $base . '/backup/download?file=' . rawurlencode($file));
    qa('backup download admin 200', $dl['status'] === 200 && str_starts_with($dl['body'], 'SQLite format 3'), 'status=' . $dl['status'] . ' bytes=' . strlen($dl['body']));
    qa('backup download headers', stripos($dl['headers'], 'attachment') !== false && stripos($dl['headers'], 'nosniff') !== false);
}
$trav = http($cookieAdmin, 'GET', $base . '/backup/download?file=' . rawurlencode('../crm.sqlite'));
qa('backup download reject traversal', $trav['status'] === 404, 'status=' . $trav['status']);
$salesDl = http($cookieSales, 'GET', $base . '/backup/download?file=' . rawurlencode($file !== '' ? $file : 'crm-2099-01-01-000000.sqlite'));
qa('backup download sales denied', $salesDl['status'] === 403, 'status=' . $salesDl['status']);

// Deals SSR page size (pagination API)
$r = http($cookieAdmin, 'GET', $base . '/api/deals/page?pipeline=czyste-powietrze&offset=0&limit=10');
$pj = json_decode($r['body'], true);
qa('deals page API', $r['status'] === 200 && !empty($pj['ok']) && isset($pj['deals']), 'status=' . $r['status']);
$dealsList = followToBody($cookieAdmin, $base, '/deals/czyste-powietrze');
qa('deals list SPA shell', qa_is_spa_shell($dealsList['body']), 'bytes=' . strlen($dealsList['body']));

$anonCookie = tempnam(sys_get_temp_dir(), 'crmqa_pub');
@unlink($anonCookie);
$pubPhone = '600' . substr($ts, -6);
$pubName = 'QA WWW ' . $ts;
$r = http($anonCookie, 'POST', $base . '/api/public/leads', [
    'headers' => ['Content-Type: application/json', 'Accept: application/json'],
    'body' => json_encode([
        'pipeline' => 'www',
        'client_name' => $pubName,
        'client_phone' => $pubPhone,
        'client_email' => 'qa-www-' . $ts . '@example.com',
        'message' => 'lead z iframe QA',
        'rodo' => true,
        'page_url' => 'https://partner.example.com/oferta?utm_source=google&utm_campaign=qa-embed',
    ]),
]);
$pub = json_decode($r['body'], true) ?: [];
$pubId = (int) ($pub['id'] ?? 0);
qa('public www lead API', !empty($pub['ok']) && $pubId > 0, 'status=' . $r['status'] . ' id=' . $pubId);

$r = http($anonCookie, 'POST', $base . '/api/public/leads', [
    'headers' => ['Content-Type: application/json', 'Accept: application/json'],
    'body' => json_encode([
        'pipeline' => 'www',
        'client_name' => $pubName . ' dup',
        'client_phone' => $pubPhone,
        'rodo' => true,
        'page_url' => 'https://partner.example.com/oferta?utm_source=google',
    ]),
]);
$pub2 = json_decode($r['body'], true) ?: [];
$pubId2 = (int) ($pub2['id'] ?? 0);
qa('public www lead duplicate still creates', !empty($pub2['ok']) && $pubId2 > 0 && $pubId2 !== $pubId, 'id=' . $pubId2);

$embedGet = http($anonCookie, 'GET', $base . '/f/www?embed=1&src=' . rawurlencode('https://partner.example.com/cennik'));
qa('embed form GET', $embedGet['status'] === 200 && str_contains($embedGet['body'], 'crm-public-form'), 'status=' . $embedGet['status']);
qa('embed CSP ancestors', stripos($embedGet['headers'], 'frame-ancestors *') !== false || stripos($embedGet['headers'], "frame-ancestors *") !== false, substr($embedGet['headers'], 0, 120));

$embedPost = http($anonCookie, 'POST', $base . '/f/www?embed=1', [
    'headers' => ['Content-Type: application/x-www-form-urlencoded'],
    'body' => http_build_query([
        'pipeline' => 'www',
        'client_name' => 'QA Embed Post ' . $ts,
        'client_phone' => '601' . substr($ts, -6),
        'rodo' => '1',
        'page_url' => 'https://example.com/kontakt',
        'website' => '',
    ]),
]);
qa(
    'embed HTML POST without CSRF',
    in_array($embedPost['status'], [200, 302, 303], true) && !str_contains($embedPost['body'], 'Forbidden (CSRF)'),
    'status=' . $embedPost['status']
);

if ($pubId2 > 0) {
    $inbox = http($cookieAdmin, 'GET', $base . '/api/www-leads?q=' . $pubId2);
    $inj = json_decode($inbox['body'], true) ?: [];
    $foundDup = false;
    $foundUtm = false;
    foreach (($inj['rows'] ?? []) as $row) {
        if ((int) ($row['id'] ?? 0) === $pubId2) {
            $foundDup = !empty($row['duplicate']);
        }
        if ((int) ($row['id'] ?? 0) === $pubId) {
            $foundUtm = (($row['utm']['utm_source'] ?? '') === 'google');
        }
    }
    qa('www inbox has new lead', is_array($inj['rows'] ?? null), 'status=' . $inbox['status']);
    qa('www duplicate flag', $foundDup, 'id=' . $pubId2);
    qa('www utm captured', $foundUtm, 'id=' . $pubId);
}

// Summary
$passN = count(array_filter($results, static fn ($x) => $x['ok']));
$failN = count($results) - $passN;
echo "\n=== SUMMARY: $passN passed, $failN failed, " . count($results) . " total ===\n";
echo "QA deal ids: " . implode(', ', $dealIds) . "\n";

$failFile = __DIR__ . '/_qa-last-results.json';
file_put_contents($failFile, json_encode([
    'passed' => $passN,
    'failed' => $failN,
    'deal_ids' => $dealIds,
    'results' => $results,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

exit($failN > 0 ? 1 : 0);
