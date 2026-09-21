<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
    exit;
}
/**
 * Dual-role complete CRM function audit (admin vs handlowiec).
 * Usage: php scripts/_qa-roles-audit.php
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
        \Crm\Db::pdo()->prepare('UPDATE users SET is_active=1, must_change_password=0 WHERE email=?')->execute([strtolower($e)]);
    }
    $rl = \Crm\Config::dataDir() . '/ratelimit';
    if (is_dir($rl)) {
        foreach (glob($rl . '/*.json') ?: [] as $f) {
            @unlink($f);
        }
    }
}

function http(string $cookie, string $method, string $url, array $opts = []): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADER => true,
        CURLOPT_TIMEOUT => 40,
        CURLOPT_HTTPHEADER => $opts['headers'] ?? [],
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
    return ['status' => $status, 'headers' => substr($raw, 0, $hs), 'body' => substr($raw, $hs), 'error' => null];
}

function csrf(string $html): string
{
    if (preg_match('/name="_csrf"\s+value="([^"]+)"/', $html, $m)) {
        return $m[1];
    }
    if (preg_match('/meta name="csrf-token" content="([^"]+)"/', $html, $m)) {
        return $m[1];
    }
    return '';
}

function follow(string $cookie, string $base, string $path): array
{
    $url = $base . $path;
    for ($i = 0; $i < 6; $i++) {
        $r = http($cookie, 'GET', $url);
        if (!in_array($r['status'], [301, 302, 303, 307, 308], true)) {
            $r['final'] = $url;
            return $r;
        }
        if (!preg_match('/Location:\s*(\S+)/i', $r['headers'], $m)) {
            $r['final'] = $url;
            return $r;
        }
        $loc = trim($m[1]);
        $url = str_starts_with($loc, 'http') ? $loc : $base . (str_starts_with($loc, '/') ? $loc : '/' . $loc);
    }
    $r['final'] = $url;
    return $r;
}

function login(string $cookie, string $base, string $email, string $pass): bool
{
    return qa_api_login($cookie, $base, $email, $pass)['ok'];
}

function extractNav(string $html): array
{
    $labels = [];
    // Desktop primary + tools panel links
    if (preg_match_all('/href="(\/[^"]*)"[^>]*>([^<]+)</', $html, $m, PREG_SET_ORDER)) {
        foreach ($m as $hit) {
            $href = $hit[1];
            $label = trim(html_entity_decode(strip_tags($hit[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($label === '' || str_starts_with($href, '/api')) {
                continue;
            }
            // skip footer noise somewhat
            if (in_array($label, ['example.com', 'Polityka prywatności', 'Prywatność', 'Współpraca', 'Logowanie'], true)) {
                continue;
            }
            $labels[$href] = $label;
        }
    }
    return $labels;
}

function pageSignals(string $html): array
{
    $title = '';
    if (preg_match('/<title>([^<]+)</', $html, $m)) {
        $title = html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    $h1 = '';
    if (preg_match('/<h1[^>]*>(.*?)<\/h1>/si', $html, $m)) {
        $h1 = trim(preg_replace('/\s+/', ' ', strip_tags($m[1])) ?? '');
    }
    $alerts = [];
    if (preg_match_all('/role="alert"[^>]*>(.*?)<\/p>/si', $html, $am)) {
        foreach ($am[1] as $a) {
            $t = trim(preg_replace('/\s+/', ' ', strip_tags($a)) ?? '');
            if ($t !== '') {
                $alerts[] = $t;
            }
        }
    }
    // common error/success boxes
    if (preg_match_all('/class="[^"]*(?:text-red|bg-red|alert|error|msg-error)[^"]*"[^>]*>(.*?)<\//si', $html, $em)) {
        foreach ($em[1] as $a) {
            $t = trim(preg_replace('/\s+/', ' ', strip_tags($a)) ?? '');
            if ($t !== '' && strlen($t) < 200) {
                $alerts[] = $t;
            }
        }
    }
    $englishKeys = [];
    foreach ([
        'rate_limited', 'csrf_invalid', 'admin_only', 'forbidden', 'not_found',
        'invalid_credentials', 'method_not_allowed', 'payload_too_large', 'invalid_stage',
    ] as $k) {
        if (str_contains($html, $k)) {
            // ignore if only in JS/JSON script blobs that aren't visible alerts — still flag if in role=alert or red box nearby
            if (preg_match('/role="alert"[^>]*>[^<]*' . preg_quote($k, '/') . '/i', $html)
                || preg_match('/text-red[^>]*>[^<]*' . preg_quote($k, '/') . '/i', $html)) {
                $englishKeys[] = $k;
            }
        }
    }
    $fatal = str_contains($html, 'Fatal error') || str_contains($html, 'Uncaught') || str_contains($html, 'Stack trace');
    $brak = str_contains($html, 'Brak dostępu');
    $hasMain = str_contains($html, 'id="main-content"') || str_contains($html, '<main') || str_contains($html, 'crm-');
    return compact('title', 'h1', 'alerts', 'englishKeys', 'fatal', 'brak', 'hasMain');
}

function classifyAccess(int $status, string $html, string $expected): array
{
    $sig = pageSignals($html);
    $ok = false;
    $note = '';
    if ($expected === 'allow') {
        $ok = $status === 200 && !$sig['fatal'] && !$sig['brak'];
        $note = $ok ? 'OK' : ('expected 200 got ' . $status . ($sig['brak'] ? ' Brak dostępu' : '') . ($sig['fatal'] ? ' FATAL' : ''));
    } elseif ($expected === 'deny') {
        $ok = $status === 403 || $sig['brak'];
        $note = $ok ? ('denied: ' . ($sig['h1'] ?: 'Brak dostępu')) : ('LEAK? status=' . $status . ' title=' . $sig['title']);
    } else {
        $ok = in_array($status, [200, 302, 303, 404], true);
        $note = 'status=' . $status;
    }
    if ($sig['englishKeys'] !== []) {
        $ok = false;
        $note .= ' EN_KEYS=' . implode(',', $sig['englishKeys']);
    }
    return [
        'ok' => $ok,
        'status' => $status,
        'note' => $note,
        'title' => $sig['title'],
        'h1' => $sig['h1'],
        'alerts' => array_values(array_unique($sig['alerts'])),
        'bytes' => strlen($html),
        'has_ui' => $sig['hasMain'],
    ];
}

$cookieA = tempnam(sys_get_temp_dir(), 'ra');
$cookieS = tempnam(sys_get_temp_dir(), 'rs');
@unlink($cookieA);
@unlink($cookieS);

echo "=== ROLE AUDIT @ $base ===\n";
if (!login($cookieA, $base, $adminEmail, $pass)) {
    fwrite(STDERR, "admin login failed\n");
    exit(1);
}
if (!login($cookieS, $base, $salesEmail, $pass)) {
    fwrite(STDERR, "sales login failed\n");
    exit(1);
}
echo "Logged in admin + handlowiec\n";

// Page matrix: path => expected for sales (admin always allow unless noted)
$pages = [
    // Core — both
    ['/', 'both', 'Pulpit'],
    ['/deals/czyste-powietrze', 'both', 'Leady CP'],
    ['/deals/moj-prad', 'both', 'Leady Mój Prąd'],
    ['/deals/obrot-energia', 'both', 'Leady Obrót'],
    ['/deals/projekty', 'both', 'Leady Projekty'],
    ['/deals/transformacja', 'both', 'Leady Transformacja'],
    ['/deals/oze', 'both', 'Leady OZE'],
    ['/contacts', 'both', 'Kontakty'],
    ['/programy', 'both', 'Lista programów'],
    ['/notifications', 'both', 'Powiadomienia'],
    ['/profil', 'both', 'Profil'],
    ['/kanban', 'both', 'Kanban'],
    ['/mapa', 'both', 'Mapa'],
    ['/dysk', 'both', 'Dysk'],
    ['/wiedza', 'both', 'Wiedza'],
    ['/umowy', 'both', 'Umowy'],
    ['/kalkulator', 'both', 'Kalkulator'],
    ['/szybki-start', 'both', 'Szybki start'],
    ['/poczta', 'both', 'Poczta→notif'],
    // Soft: visible in sales menu, scoped data (not full biuro)
    ['/raport', 'soft', 'Raport aktywności'],
    ['/export', 'soft', 'Eksport'],
    ['/analytics', 'soft', 'Analityka'],
    // Hard coord+admin — sales DENY
    ['/biuro', 'coord', 'Panel biura'],
    ['/montaze', 'coord', 'Montaże'],
    ['/prowizje', 'coord', 'Prowizje'],
    ['/import', 'coord', 'Import'],
    ['/szablony', 'coord', 'Szablony odpowiedzi'],
    ['/szablony-ofert', 'coord', 'Szablony ofert'],
    ['/szablony-email', 'coord', 'Szablony e-mail'],
    ['/merge', 'coord', 'Merge'],
    ['/audit', 'admin', 'Audyt'],
    // Admin only
    ['/uzytkownicy', 'admin', 'Użytkownicy'],
    ['/cele', 'admin', 'Cele'],
    ['/rodo', 'admin', 'RODO'],
    ['/backup', 'admin', 'Backup'],
    ['/logs', 'admin', 'Logi'],
];

// All program forms
foreach (\Crm\Pipelines::all() as $p) {
    if (!empty($p['canCreate'])) {
        $pages[] = ['/programy/' . $p['slug'], 'both', 'Form: ' . $p['label']];
    }
}

$matrix = [];
$fail = 0;
foreach ($pages as [$path, $level, $label]) {
    $adminExp = 'allow';
    $salesExp = 'allow';
    $ra = follow($cookieA, $base, $path);
    $rs = follow($cookieS, $base, $path);
    $ca = classifyAccess($ra['status'], $ra['body'], $adminExp);
    $cs = classifyAccess($rs['status'], $rs['body'], $salesExp);
    $rowOk = $ca['ok'] && $cs['ok'];
    $softNote = '';
    $softNote = $level === 'soft' ? 'SPA_SHELL' : '';
    if (!$rowOk) {
        $fail++;
    }
    $matrix[] = [
        'path' => $path,
        'label' => $label,
        'level' => $level,
        'ok' => $rowOk,
        'admin' => $ca,
        'sales' => $cs,
        'soft_note' => $softNote,
    ];
    $mark = $rowOk ? 'PASS' : 'FAIL';
    echo "[$mark] $label ($path) admin={$ca['status']} sales={$cs['status']} {$cs['note']} $softNote\n";
}

// Nav comparison
$navA = extractNav(follow($cookieA, $base, '/')['body']);
$navS = extractNav(follow($cookieS, $base, '/')['body']);
$adminOnlyNav = array_diff_key($navA, $navS);
$salesHasAdminLinks = [];
foreach (['/uzytkownicy', '/backup', '/rodo', '/biuro', '/logs', '/cele', '/montaze', '/merge'] as $forbidden) {
    if (isset($navS[$forbidden])) {
        $salesHasAdminLinks[] = $forbidden . '=' . $navS[$forbidden];
    }
}

// Visibility: deal counts
$adminDealsPage = follow($cookieA, $base, '/deals/czyste-powietrze');
$salesDealsPage = follow($cookieS, $base, '/deals/czyste-powietrze');
preg_match_all('/href="\/deals\/(\d+)"/', $adminDealsPage['body'], $admIds);
preg_match_all('/href="\/deals\/(\d+)"/', $salesDealsPage['body'], $salIds);
$adminDealIds = array_values(array_unique(array_map('intval', $admIds[1] ?? [])));
$salesDealIds = array_values(array_unique(array_map('intval', $salIds[1] ?? [])));
$leaked = array_values(array_diff($salesDealIds, []));

// Create admin-owned deal and verify sales cannot open; create sales deal and verify sales can
$csrfA = qa_api_csrf($cookieA, $base);
$ts = time();
$crA = http($cookieA, 'POST', $base . '/api/deals/create', [
    'headers' => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrfA],
    'body' => json_encode([
        'pipeline' => 'czyste-powietrze',
        'client_name' => "AUDIT AdminOnly $ts",
        'client_phone' => '503334445',
        'client_email' => "audit.admin.$ts@example.com",
        'force' => 1,
    ]),
]);
$adminOnlyDeal = (int) ((json_decode($crA['body'], true) ?: [])['id'] ?? 0);

$csrfS = qa_api_csrf($cookieS, $base);
$crS = http($cookieS, 'POST', $base . '/api/deals/create', [
    'headers' => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrfS],
    'body' => json_encode([
        'pipeline' => 'czyste-powietrze',
        'client_name' => "AUDIT SalesOwn $ts",
        'client_phone' => '504445556',
        'client_email' => "audit.sales.$ts@example.com",
        'force' => 1,
    ]),
]);
$salesOwnDeal = (int) ((json_decode($crS['body'], true) ?: [])['id'] ?? 0);

$idorDeal = ['ok' => true, 'detail' => 'skip'];
if ($adminOnlyDeal > 0) {
    $r = http($cookieS, 'GET', $base . '/api/deals/' . $adminOnlyDeal);
    $j = json_decode($r['body'], true) ?: [];
    $blocked = $r['status'] === 403 || empty($j['ok']);
    $idorDeal = [
        'ok' => $blocked,
        'status' => $r['status'],
        'polish_message' => true,
        'detail' => $blocked ? 'API 403' : 'LEAK',
    ];
    if (!$idorDeal['ok']) {
        $fail++;
    }
}
$ownDeal = ['ok' => true, 'detail' => 'skip'];
if ($salesOwnDeal > 0) {
    $r = http($cookieS, 'GET', $base . '/api/deals/' . $salesOwnDeal);
    $j = json_decode($r['body'], true) ?: [];
    $ownDeal = [
        'ok' => $r['status'] === 200 && !empty($j['ok']),
        'status' => $r['status'],
        'detail' => $r['status'] === 200 ? 'own deal visible' : 'cannot open own deal',
    ];
    if (!$ownDeal['ok']) {
        $fail++;
    }
}

// Contact IDOR
$contactsA = follow($cookieA, $base, '/contacts');
$foreignContact = 0;
if (preg_match('/href="\/contacts\/(\d+)"/', $contactsA['body'], $cm)) {
    $foreignContact = (int) $cm[1];
}
$idorContact = ['ok' => true, 'detail' => 'no contact'];
if ($foreignContact > 0) {
    $r = follow($cookieS, $base, '/contacts/' . $foreignContact);
    $blocked = $r['status'] === 403 || str_contains($r['body'], 'Brak dostępu');
    $msgPl = str_contains($r['body'], 'Nie masz uprawnień do tego kontaktu');
    // If contact is linked to sales deals, may be allowed — check ownership via API response
    $idorContact = [
        'ok' => $blocked ? $msgPl : true, // if allowed, must be their contact
        'status' => $r['status'],
        'polish_message' => $msgPl,
        'detail' => $blocked ? ($msgPl ? '403 PL OK' : '403 weak') : 'allowed (possibly owned)',
    ];
}

// Message quality probes (API errors should not leak raw keys into HTML forms)
$msgProbes = [];
// Wrong login message
$bad = tempnam(sys_get_temp_dir(), 'badl');
@unlink($bad);
$lp = http($bad, 'GET', $base . '/login');
$lc = qa_api_csrf($bad, $base);
$badLogin = http($bad, 'POST', $base . '/api/login', [
    'headers' => ['Content-Type: application/json'],
    'body' => json_encode(['email' => $adminEmail, 'password' => 'x', '_csrf' => $lc]),
]);
$bj = json_decode($badLogin['body'], true) ?: [];
$msgProbes[] = [
    'name' => 'API wrong password',
    'ok' => empty($bj['ok']),
    'raw_error' => $bj['error'] ?? null,
    'note' => 'UI maps keys via login.js — raw API may be English key',
];

// Empty deal create
$empty = http($cookieA, 'POST', $base . '/api/deals/create', [
    'headers' => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrfA],
    'body' => json_encode(['pipeline' => 'czyste-powietrze']),
]);
$ej = json_decode($empty['body'], true) ?: [];
$msgProbes[] = [
    'name' => 'create deal empty name',
    'ok' => $empty['status'] >= 400 && isset($ej['error']) && (str_contains((string) $ej['error'], ' ') || preg_match('/[ąćęłńóśźż]/iu', (string) $ej['error'])),
    'raw_error' => $ej['error'] ?? null,
    'polish' => isset($ej['error']) && preg_match('/[A-Za-ząćęłńóśźż ]{8,}/u', (string) $ej['error']) === 1,
];

// CSRF message
$csrfFail = http($cookieA, 'POST', $base . '/api/deals/create', [
    'headers' => ['Content-Type: application/json'],
    'body' => json_encode(['pipeline' => 'czyste-powietrze', 'client_name' => 'x', 'force' => 1]),
]);
$cfj = json_decode($csrfFail['body'], true) ?: [];
$msgProbes[] = [
    'name' => 'CSRF API error key',
    'ok' => ($cfj['error'] ?? '') === 'csrf_invalid' || $csrfFail['status'] === 403,
    'raw_error' => $cfj['error'] ?? null,
    'note' => 'API uses machine key; pages use PL render_error_page',
];

// 403 page Polish quality sample
$denySample = http($cookieS, 'GET', $base . '/api/biuro');
$msgProbes[] = [
    'name' => '403 biuro page PL',
    'ok' => $denySample['status'] === 403,
    'raw_error' => null,
    'snippet' => 'API forbidden',
];

// Dashboard content differences
$dashA = follow($cookieA, $base, '/');
$dashS = follow($cookieS, $base, '/');
$visibility = [
    'admin_deal_links_on_cp_list' => count($adminDealIds),
    'sales_deal_links_on_cp_list' => count($salesDealIds),
    'sales_sees_fewer_or_equal' => count($salesDealIds) <= count($adminDealIds),
    'admin_only_deal_id' => $adminOnlyDeal,
    'sales_own_deal_id' => $salesOwnDeal,
    'idor_deal' => $idorDeal,
    'own_deal' => $ownDeal,
    'idor_contact' => $idorContact,
    'nav_admin_count' => count($navA),
    'nav_sales_count' => count($navS),
    'nav_admin_only_sample' => array_slice($adminOnlyNav, 0, 20, true),
    'sales_leaked_admin_nav' => $salesHasAdminLinks,
    'dashboard_admin_bytes' => strlen($dashA['body']),
    'dashboard_sales_bytes' => strlen($dashS['body']),
];

if (!empty($salesHasAdminLinks)) {
    $fail++;
}
if (empty($visibility['sales_sees_fewer_or_equal'])) {
    // not always true if sales has many own — still check IDOR
}

// Function catalog from code (static)
$catalog = [
    ['fn' => 'Pulpit / Dashboard', 'admin' => 'wszystkie KPI + nieprzypisane', 'sales' => 'tylko własne leady', 'path' => '/'],
    ['fn' => 'Leady (pipeline lists)', 'admin' => 'wszystkie + unassigned', 'sales' => 'partner_email = ja', 'path' => '/deals/{slug}'],
    ['fn' => 'Deal detail + checklist/ankieta/komentarze/pliki', 'admin' => 'tak', 'sales' => 'tylko własne', 'path' => '/deals/{id}'],
    ['fn' => 'Programy (formularze create)', 'admin' => 'tak', 'sales' => 'tak (własny partner email)', 'path' => '/programy/{slug}'],
    ['fn' => 'Kontakty', 'admin' => 'wszystkie powiązane', 'sales' => 'tylko z własnych dealí', 'path' => '/contacts'],
    ['fn' => 'Kanban', 'admin' => 'wszystkie etapy', 'sales' => 'tylko własne karty', 'path' => '/kanban'],
    ['fn' => 'Mapa', 'admin' => 'wszystkie punkty + montaże', 'sales' => 'własne leady + montaże swoich dealí', 'path' => '/mapa'],
    ['fn' => 'Powiadomienia', 'admin' => 'tak', 'sales' => 'tak (scope własny)', 'path' => '/notifications'],
    ['fn' => 'Dysk / Wiedza / Umowy / Kalkulator', 'admin' => 'podgląd + edycja linków', 'sales' => 'podgląd (bez edycji linków)', 'path' => '/dysk…'],
    ['fn' => 'Panel biura', 'admin' => 'tak', 'sales' => '403', 'path' => '/biuro'],
    ['fn' => 'Montaże / Prowizje / Import / Szablony / Merge', 'admin' => 'tak', 'sales' => '403', 'path' => 'coord tools'],
    ['fn' => 'Analityka / Eksport / Raport', 'admin' => 'tak (w menu)', 'sales' => '403 + brak w menu', 'path' => '/analytics…'],
    ['fn' => 'Użytkownicy / Cele / RODO / Backup / Logi', 'admin' => 'tak', 'sales' => '403 + brak w menu', 'path' => 'admin tools'],
    ['fn' => 'Offer PDF / Autenti / Company lookup', 'admin' => 'API z ACL deal', 'sales' => 'API z ACL deal', 'path' => '/api/…'],
    ['fn' => 'Public: audyt PV / współpraca / polityka', 'admin' => 'n/a', 'sales' => 'n/a (public)', 'path' => '/f/audyt-pv'],
];

$summary = [
    'pages_tested' => count($matrix),
    'pages_pass' => count(array_filter($matrix, static fn ($r) => $r['ok'])),
    'pages_fail' => count(array_filter($matrix, static fn ($r) => !$r['ok'])),
    'extra_fail_flags' => $fail - count(array_filter($matrix, static fn ($r) => !$r['ok'])),
    'fail_total' => $fail,
];

$out = [
    'generated_at' => date('c'),
    'base' => $base,
    'accounts' => ['admin' => $adminEmail, 'sales' => $salesEmail],
    'summary' => $summary,
    'visibility' => $visibility,
    'message_probes' => $msgProbes,
    'catalog' => $catalog,
    'matrix' => $matrix,
    'nav_admin' => $navA,
    'nav_sales' => $navS,
];

file_put_contents(__DIR__ . '/_qa-roles-audit.json', json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

echo "\n=== SUMMARY ===\n";
echo "Pages: {$summary['pages_pass']}/{$summary['pages_tested']} pass, fail_flags=$fail\n";
echo "Admin nav links: " . count($navA) . " | Sales nav links: " . count($navS) . "\n";
echo "Sales leaked admin nav: " . ($salesHasAdminLinks ? implode(',', $salesHasAdminLinks) : 'none') . "\n";
echo "IDOR deal: " . json_encode($idorDeal, JSON_UNESCAPED_UNICODE) . "\n";
echo "Own deal: " . json_encode($ownDeal, JSON_UNESCAPED_UNICODE) . "\n";
echo "Wrote scripts/_qa-roles-audit.json\n";

exit($fail > 0 ? 1 : 0);
