<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
    exit;
}
/**
 * Click-through — SPA shell + API (RBAC/CSRF).
 * Usage: php scripts/_qa-clickthrough.php
 */

$base = rtrim(getenv('CRM_QA_BASE') ?: 'http://127.0.0.1:8080', '/');
$adminEmail = 'admin@example.com';
$salesEmail = 'bb@example.com';
$pass = getenv('CRM_QA_PASS') ?: 'local-crm-demo';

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
$fail = 0;

function qa(string $name, bool $ok, string $detail = ''): void
{
    global $results, $fail;
    $results[] = compact('name', 'ok', 'detail');
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $name . ($detail !== '' ? " — $detail" : '') . PHP_EOL;
    if (!$ok) {
        $fail++;
    }
}

echo "=== CLICKTHROUGH @ $base ===\n";

$admin = tempnam(sys_get_temp_dir(), 'ct');
$sales = tempnam(sys_get_temp_dir(), 'ct');
@unlink($admin);
@unlink($sales);

$la = qa_api_login($admin, $base, $adminEmail, $pass);
$ls = qa_api_login($sales, $base, $salesEmail, $pass);
qa('login admin', $la['ok'], $la['detail']);
qa('login sales', $ls['ok'], $ls['detail']);
if (!$la['ok'] || !$ls['ok']) {
    echo "ABORT login\n";
    exit(1);
}
$csrfA = $la['csrf'];
$csrfS = $ls['csrf'];

$adminPages = [
    '/', '/deals/czyste-powietrze', '/kanban', '/kanban?pipeline=moj-prad',
    '/mapa', '/montaze', '/contacts', '/kontakty', '/notifications',
    '/profil', '/backup', '/raport', '/analytics', '/cele', '/programy',
    '/dysk', '/uzytkownicy', '/logs',
];
foreach ($adminPages as $path) {
    $r = qa_http($admin, 'GET', $base . $path);
    $ok = $r['status'] === 200 && qa_is_spa_shell($r['body']) && !preg_match('/Fatal error|Uncaught /i', $r['body']);
    qa("page $path", $ok, 'status=' . $r['status'] . ' bytes=' . strlen($r['body']));
}

foreach (['/', '/deals/czyste-powietrze', '/kanban', '/notifications', '/profil', '/contacts'] as $path) {
    $r = qa_http($sales, 'GET', $base . $path);
    qa("sales page $path", $r['status'] === 200 && qa_is_spa_shell($r['body']), 'status=' . $r['status']);
}

$bkS = qa_api($sales, $base, 'GET', '/api/backup');
qa('sales blocked /api/backup', $bkS['status'] === 403 || empty($bkS['json']['ok']), 'status=' . $bkS['status']);
$bkA = qa_api($admin, $base, 'GET', '/api/backup');
qa('admin /api/backup', $bkA['status'] === 200 && !empty($bkA['json']['ok']), 'status=' . $bkA['status']);

$k1 = qa_api($admin, $base, 'GET', '/api/kanban?pipeline=czyste-powietrze');
$k2 = qa_api($admin, $base, 'GET', '/api/kanban?pipeline=lead-sms');
qa('kanban API CP', !empty($k1['json']['ok']), 'status=' . $k1['status']);
qa('kanban API SMS', !empty($k2['json']['ok']), 'status=' . $k2['status']);
qa('kanban pipelines differ', json_encode($k1['json']) !== json_encode($k2['json']));

$pdo = \Crm\Db::pdo();
$titles = \Crm\Pipelines::get('czyste-powietrze')['titles'];
$ph = implode(',', array_fill(0, count($titles), '?'));
$st = $pdo->prepare("SELECT id FROM deals WHERE title IN ($ph) ORDER BY date_modify ASC LIMIT 1");
$st->execute($titles);
$deepId = (int) ($st->fetchColumn() ?: 0);
if ($deepId <= 0) {
    $st = $pdo->query('SELECT id FROM deals ORDER BY id ASC LIMIT 1');
    $deepId = (int) ($st->fetchColumn() ?: 0);
}
qa('sample deal exists', $deepId > 0, 'id=' . $deepId);

if ($deepId > 0) {
    $one = qa_api($admin, $base, 'GET', '/api/deals/' . $deepId);
    qa('GET /api/deals/{id}', $one['status'] === 200 && !empty($one['json']['ok']), 'status=' . $one['status']);

    $dealRow = \Crm\Db::getDeal($deepId);
    $oldStage = (string) ($dealRow['stage_id'] ?? 'NEW');
    $slug = \Crm\Pipelines::slugForTitle((string) ($dealRow['title'] ?? '')) ?: 'czyste-powietrze';
    $cols = \Crm\StageLabels::columnsForPipeline($slug);
    $newStage = $oldStage;
    foreach ($cols as $col) {
        $cid = (string) $col['id'];
        if ($cid === $oldStage) {
            continue;
        }
        // Unikaj etapów wymagających ceny oferty (ASSERT), chyba że deal ma kwotę.
        if (\Crm\Forecast::stageNeedsOfferValue($cid) && \Crm\Forecast::dealValue($dealRow ?: []) <= 0) {
            continue;
        }
        $newStage = $cid;
        break;
    }
    if ($newStage === $oldStage) {
        // Fallback: ustaw kwotę i weź pierwszy inny etap.
        \Crm\Db::pdo()->prepare('UPDATE deals SET opportunity = COALESCE(NULLIF(opportunity, 0), 1000) WHERE id = ?')->execute([$deepId]);
        $dealRow = \Crm\Db::getDeal($deepId) ?: $dealRow;
        foreach ($cols as $col) {
            if ((string) $col['id'] !== $oldStage) {
                $newStage = (string) $col['id'];
                break;
            }
        }
    }
    $r = qa_http($admin, 'POST', $base . '/api/deals/' . $deepId . '/stage', [
        'headers' => ['Content-Type: application/json', 'Accept: application/json'],
        'body' => json_encode(['stage_id' => $newStage]),
    ]);
    $j = qa_json($r['body']);
    qa('stage API rejects missing CSRF', $r['status'] === 403 || ($j['error'] ?? '') === 'csrf_invalid', 'status=' . $r['status']);

    $r = qa_api($admin, $base, 'POST', '/api/deals/' . $deepId . '/stage', ['stage_id' => $newStage], $csrfA);
    qa('stage API with CSRF', !empty($r['json']['ok']), 'status=' . $r['status'] . ' body=' . substr($r['body'], 0, 120));
    qa_api($admin, $base, 'POST', '/api/deals/' . $deepId . '/stage', ['stage_id' => $oldStage], $csrfA);
}

$r = qa_http($admin, 'GET', $base . '/api/deals/page?pipeline=czyste-powietrze&format=json&offset=0&limit=40');
$j = qa_json($r['body']);
qa('deals page API JSON', !empty($j['ok']) && isset($j['deals']), 'status=' . $r['status'] . ' keys=' . implode(',', array_keys($j)));

foreach (['/api/me' => 'email', '/api/system/health' => 'ok'] as $path => $key) {
    $r = qa_http($admin, 'GET', $base . $path);
    $j = qa_json($r['body']);
    qa("api $path", $r['status'] === 200 && (isset($j[$key]) || !empty($j['ok'])), 'status=' . $r['status']);
}

$home = qa_http($admin, 'GET', $base . '/')['body'];
qa('SPA shell has no Bitrix', !preg_match('/\bBitrix24?\b/i', $home));
qa('SPA shell', qa_is_spa_shell($home));

foreach (['/assets/crm-ui.css', '/assets/crm.css'] as $a) {
    $r = qa_http($admin, 'GET', $base . $a);
    qa("asset $a", $r['status'] === 200 && strlen($r['body']) > 50, 'status=' . $r['status'] . ' bytes=' . strlen($r['body']));
}

$st = $pdo->query("SELECT id, partner_email FROM deals WHERE partner_email IS NOT NULL AND TRIM(partner_email) != '' AND lower(partner_email) != lower(" . $pdo->quote($salesEmail) . ') LIMIT 1');
$row = $st ? $st->fetch() : false;
if ($row) {
    $foreign = (int) $row['id'];
    $r = qa_api($sales, $base, 'POST', '/api/deals/' . $foreign . '/stage', ['stage_id' => 'C1:NEW'], $csrfS);
    qa('sales IDOR stage blocked', $r['status'] === 403 || empty($r['json']['ok']), 'status=' . $r['status'] . ' deal=' . $foreign);
} else {
    qa('sales IDOR stage blocked', true, 'skipped-no-foreign-deal');
}

$pol = qa_http($admin, 'GET', $base . '/polityka-prywatnosci');
qa('PHP polityka', $pol['status'] === 200 && str_contains($pol['body'], 'RODO'));
$aud = qa_http(tempnam(sys_get_temp_dir(), 'p'), 'GET', $base . '/f/audyt-pv');
qa('PHP audyt-pv', $aud['status'] === 200 && (str_contains($aud['body'], 'Audyt') || str_contains($aud['body'], '_csrf')));

echo "\n=== SUMMARY: " . (count($results) - $fail) . '/' . count($results) . ' pass, fail=' . $fail . " ===\n";
file_put_contents(__DIR__ . '/_qa-clickthrough-results.json', json_encode([
    'base' => $base,
    'fail' => $fail,
    'results' => $results,
    'at' => date('c'),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
exit($fail > 0 ? 1 : 0);
