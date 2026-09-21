<?php
declare(strict_types=1);
/**
 * Kompletny sprawdzian przepływu WWW + katalog AI/Energetyka + smoke publiczny prod.
 * Usage: php scripts/_qa-www-e2e.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    echo "Not found\n";
    exit;
}

require dirname(__DIR__) . '/bootstrap.php';

use Crm\Db;
use Crm\FeatureSchema;
use Crm\PublicLeadCapture;
use Crm\WwwSources;
use Crm\Roles;

FeatureSchema::migrate();
WwwSources::ensureCatalogSeeded();

$pass = 0;
$fail = 0;
$warn = 0;
$details = [];

function check(string $name, bool $ok, string $detail = '', bool $soft = false): void
{
    global $pass, $fail, $warn, $details;
    $tag = $ok ? 'PASS' : ($soft ? 'WARN' : 'FAIL');
    if ($ok) {
        $pass++;
    } elseif ($soft) {
        $warn++;
    } else {
        $fail++;
    }
    $line = "[$tag] $name" . ($detail !== '' ? " — $detail" : '');
    echo $line . PHP_EOL;
    $details[] = ['tag' => $tag, 'name' => $name, 'detail' => $detail];
}

function httpJson(string $method, string $url, ?array $body = null, array $headers = []): array
{
    $ch = curl_init($url);
    $hdr = array_merge(['Accept: application/json'], $headers);
    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER => $hdr,
    ];
    if ($body !== null) {
        $hdr[] = 'Content-Type: application/json';
        $opts[CURLOPT_HTTPHEADER] = $hdr;
        $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE);
    }
    curl_setopt_array($ch, $opts);
    $raw = (string) curl_exec($ch);
    $err = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $respBody = substr($raw, $hs);
    $j = json_decode($respBody, true);
    return [
        'status' => $code,
        'headers' => substr($raw, 0, $hs),
        'body' => $respBody,
        'json' => is_array($j) ? $j : [],
        'err' => $err,
    ];
}

echo "=== WWW E2E QA ===\n";

// ── 1. Katalog / mapowanie ──
$cat = WwwSources::catalog();
$map = WwwSources::catalogHostMap();
check('katalog AI niepusty', count($cat['ai'] ?? []) >= 20, 'n=' . count($cat['ai'] ?? []));
check('katalog Energetyka niepusty', count($cat['energetyka'] ?? []) >= 20, 'n=' . count($cat['energetyka'] ?? []));
check('mapa hostów >= 50', count($map) >= 50, 'n=' . count($map));
check('sprzedaz → office@example.com', WwwSources::ownerForHost('sales.example.com') === 'office@example.com');
check('doradca → office@example.com', WwwSources::ownerForHost('consulting.example.com') === 'office@example.com');
check('oze → energy@example.com', WwwSources::ownerForHost('solar.example.com') === 'energy@example.com');
check('czyste → energy@example.com', WwwSources::ownerForHost('czyste.example.com') === 'energy@example.com');
check('www. prefix strip', WwwSources::ownerForHost('www.sales.example.com') === 'office@example.com');
check('category sprzedaz=ai', WwwSources::categoryForHost('sales.example.com') === 'ai');
check('category oze=energetyka', WwwSources::categoryForHost('solar.example.com') === 'energetyka');

// ── 2. Użytkownicy biura ──
$users = [];
foreach (Db::pdo()->query('SELECT email, role, is_active FROM users') as $row) {
    $users[strtolower((string) $row['email'])] = $row;
}
$aiUser = $users['office@example.com'] ?? null;
$enUser = $users['energy@example.com'] ?? null;
check('konto office@example.com istnieje', $aiUser !== null, $aiUser ? 'role=' . $aiUser['role'] . ' active=' . $aiUser['is_active'] : 'BRAK', true);
check('konto energy@example.com istnieje', $enUser !== null, $enUser ? 'role=' . $enUser['role'] . ' active=' . $enUser['is_active'] : 'BRAK', true);
if ($aiUser) {
    check(
        'office@example.com aktywny + rola biura',
        (int) $aiUser['is_active'] === 1 && in_array(Roles::normalize($aiUser['role'] ?? null), ['admin', 'koordynator'], true),
        'role=' . ($aiUser['role'] ?? '') . ' active=' . $aiUser['is_active'],
        true
    );
}
if ($enUser) {
    check(
        'energy@example.com aktywny + rola biura',
        (int) $enUser['is_active'] === 1 && in_array(Roles::normalize($enUser['role'] ?? null), ['admin', 'koordynator'], true),
        'role=' . ($enUser['role'] ?? '') . ' active=' . $enUser['is_active'],
        true
    );
}

// ── 3. Lokalny ingest AI + Energetyka ──
$ts = time() - 8;
$phoneAi = '48' . substr((string) time(), -9);
$phoneEn = '48' . substr((string) (time() + 1), -9);

$rAi = PublicLeadCapture::create([
    'pipeline' => 'www',
    'client_name' => 'QA E2E AI ' . date('H:i:s'),
    'client_phone' => $phoneAi,
    'client_email' => 'qa-e2e-ai@example.com',
    'message' => 'e2e ai flow',
    'rodo' => 1,
    'page_url' => 'https://sales.example.com/#kontakt',
    '_t' => $ts,
]);
$idAi = (int) ($rAi['id'] ?? $rAi['deal_id'] ?? 0);
$dealAi = $idAi > 0 ? Db::getDeal($idAi) : null;
check('ingest AI ok', !empty($rAi['ok']) && $idAi > 0, json_encode($rAi, JSON_UNESCAPED_UNICODE));
check(
    'AI partner_email = office@example.com',
    strtolower((string) ($dealAi['partner_email'] ?? '')) === 'office@example.com',
    'partner=' . ($dealAi['partner_email'] ?? 'null')
);

$rEn = PublicLeadCapture::create([
    'pipeline' => 'www',
    'client_name' => 'QA E2E Energy ' . date('H:i:s'),
    'client_phone' => $phoneEn,
    'client_email' => 'qa-e2e-en@example.com',
    'message' => 'e2e energy flow',
    'rodo' => 1,
    'page_url' => 'https://solar.example.com/oferta',
    '_t' => $ts,
]);
$idEn = (int) ($rEn['id'] ?? $rEn['deal_id'] ?? 0);
$dealEn = $idEn > 0 ? Db::getDeal($idEn) : null;
check('ingest Energetyka ok', !empty($rEn['ok']) && $idEn > 0, json_encode($rEn, JSON_UNESCAPED_UNICODE));
check(
    'Energetyka partner_email = energy@example.com',
    strtolower((string) ($dealEn['partner_email'] ?? '')) === 'energy@example.com',
    'partner=' . ($dealEn['partner_email'] ?? 'null')
);

// fields host
$fieldsAi = [];
if ($dealAi) {
    $fieldsAi = is_array($dealAi['fields'] ?? null) ? $dealAi['fields'] : [];
    if ($fieldsAi === [] && !empty($dealAi['custom_fields'])) {
        $d = json_decode((string) $dealAi['custom_fields'], true);
        $fieldsAi = is_array($d) ? $d : [];
    }
}
check('AI PUBLIC_FORM_HOST', ($fieldsAi['PUBLIC_FORM_HOST'] ?? '') === 'sales.example.com', 'host=' . ($fieldsAi['PUBLIC_FORM_HOST'] ?? ''));
check('AI is WWW deal', PublicLeadCapture::isWwwDeal($dealAi ?? []), '');

// ── 4. Scope skrzynki ──
$scopeAi = Db::listDealsAdmin(50, 0, '', '', '', 'www', '', '', false, false, '', WwwSources::hostsForOwner('office@example.com'));
$scopeEn = Db::listDealsAdmin(50, 0, '', '', '', 'www', '', '', false, false, '', WwwSources::hostsForOwner('energy@example.com'));
$idsAi = array_map(static fn ($r) => (int) ($r['id'] ?? 0), $scopeAi['rows'] ?? []);
$idsEn = array_map(static fn ($r) => (int) ($r['id'] ?? 0), $scopeEn['rows'] ?? []);
check('scope AI widzi lead AI', in_array($idAi, $idsAi, true), 'total=' . ($scopeAi['total'] ?? 0));
check('scope AI NIE widzi lead Energetyka', !in_array($idEn, $idsAi, true));
check('scope Energetyka widzi lead Energetyka', in_array($idEn, $idsEn, true), 'total=' . ($scopeEn['total'] ?? 0));
check('scope Energetyka NIE widzi lead AI', !in_array($idAi, $idsEn, true));

// ── 5. Operacje na leadzie (komentarz / next contact / assign handlowiec) ──
$sales = null;
foreach ($users as $email => $u) {
    if (Roles::normalize($u['role'] ?? null) === 'handlowiec' && (int) ($u['is_active'] ?? 0) === 1) {
        $sales = $email;
        break;
    }
}
check('jest aktywny handlowiec', $sales !== null, $sales ?? 'BRAK', true);

if ($dealAi && $idAi > 0) {
        try {
            Db::addDealCommentLocal($idAi, 'office@example.com', 'BOK AI', 'QA komentarz biura AI', false);
            check('komentarz na leadzie AI', true);
        } catch (Throwable $e) {
            check('komentarz na leadzie AI', false, $e->getMessage());
        }
    try {
        if (method_exists(Db::class, 'setDealNextContact')) {
            Db::setDealNextContact($idAi, date('Y-m-d H:i:s', time() + 86400));
            check('next_contact ustawiony', true);
        } else {
            // fallback LocalCrm / FieldHistory
            $pdo = Db::pdo();
            $pdo->prepare('UPDATE deals SET next_contact_at = ? WHERE id = ?')->execute([
                date('Y-m-d H:i:s', time() + 86400),
                $idAi,
            ]);
            check('next_contact UPDATE', true);
        }
    } catch (Throwable $e) {
        check('next_contact', false, $e->getMessage(), true);
    }
    if ($sales) {
        try {
            \Crm\LocalCrm::assignPartner($idAi, $sales);
            $re = Db::getDeal($idAi);
            check(
                'przekazanie handlowcowi',
                strtolower((string) ($re['partner_email'] ?? '')) === $sales,
                'partner=' . ($re['partner_email'] ?? '')
            );
        } catch (Throwable $e) {
            check('przekazanie handlowcowi', false, $e->getMessage());
        }
    }
}

// ── 6. Honeypot / walidacja ──
$hp = PublicLeadCapture::create([
    'pipeline' => 'www',
    'client_name' => 'Bot',
    'client_phone' => '48111222333',
    'rodo' => 1,
    'website' => 'http://spam.example',
    'page_url' => 'https://sales.example.com/',
    '_t' => $ts,
]);
check('honeypot udaje sukces bez zapisu', !empty($hp['ok']) && empty($hp['id']) && empty($hp['deal_id']), json_encode($hp));

$bad = PublicLeadCapture::create([
    'pipeline' => 'www',
    'client_name' => '',
    'client_phone' => '',
    'rodo' => 1,
    'page_url' => 'https://sales.example.com/',
    '_t' => $ts,
]);
check('walidacja odrzuca puste dane', empty($bad['ok']), (string) ($bad['error'] ?? ''));

// ── 7. Prod public endpoints ──
$prod = rtrim(getenv('CRM_QA_BASE') ?: 'https://crm.example.com', '/');
echo "\n=== PROD PUBLIC @ $prod ===\n";

$emb = httpJson('GET', $prod . '/f/www?embed=1');
check('prod embed 200', $emb['status'] === 200, 'status=' . $emb['status']);
check('prod embed ma formularz', str_contains($emb['body'], 'crm-public-form') && str_contains($emb['body'], 'Zostaw kontakt'));
check('prod embed frame-ancestors *', (bool) preg_match('/frame-ancestors\s+\*/i', $emb['headers']));
check('prod embed bez X-Frame-Options DENY', stripos($emb['headers'], 'X-Frame-Options: DENY') === false);
check('prod embed honeypot crm-hp', str_contains($emb['body'], 'crm-hp'));
check('prod embed inline CSS', str_contains($emb['body'], 'crm-public-form--embed') || str_contains($emb['body'], '.crm-public-form'));

$cfg = httpJson('GET', $prod . '/api/public/forms');
// may be /api/public/config — probe both
if ($cfg['status'] !== 200) {
    $cfg = httpJson('OPTIONS', $prod . '/api/public/leads');
    check('prod CORS OPTIONS leads', in_array($cfg['status'], [200, 204], true), 'status=' . $cfg['status']);
} else {
    check('prod public forms/config', $cfg['status'] === 200);
}

$prodAiPhone = '48' . substr((string) (time() + 7), -9);
$prodAi = httpJson('POST', $prod . '/api/public/leads', [
    'pipeline' => 'www',
    'client_name' => 'QA Prod AI ' . date('H:i:s'),
    'client_phone' => $prodAiPhone,
    'client_email' => 'qa-prod-ai@example.com',
    'message' => 'prod e2e ai',
    'rodo' => true,
    'page_url' => 'https://sales.example.com/#kontakt',
    '_t' => time() - 10,
], ['Origin: https://crm.example.com']);
check('prod ingest AI', !empty($prodAi['json']['ok']), 'status=' . $prodAi['status'] . ' body=' . substr($prodAi['body'], 0, 180));
$prodAiId = (int) ($prodAi['json']['id'] ?? 0);

$prodEnPhone = '48' . substr((string) (time() + 9), -9);
$prodEn = httpJson('POST', $prod . '/api/public/leads', [
    'pipeline' => 'www',
    'client_name' => 'QA Prod Energy ' . date('H:i:s'),
    'client_phone' => $prodEnPhone,
    'client_email' => 'qa-prod-en@example.com',
    'message' => 'prod e2e energy',
    'rodo' => true,
    'page_url' => 'https://solar.example.com/',
    '_t' => time() - 10,
], ['Origin: https://crm.example.com']);
check('prod ingest Energetyka', !empty($prodEn['json']['ok']), 'status=' . $prodEn['status'] . ' body=' . substr($prodEn['body'], 0, 180));
$prodEnId = (int) ($prodEn['json']['id'] ?? 0);

$blocked = httpJson('GET', $prod . '/data/www-sources.json');
check('prod blokuje data/www-sources.json', in_array($blocked['status'], [403, 404], true), 'status=' . $blocked['status']);
$blocked2 = httpJson('GET', $prod . '/.env');
check('prod blokuje .env', in_array($blocked2['status'], [403, 404], true), 'status=' . $blocked2['status']);
$me = httpJson('GET', $prod . '/api/me');
check('prod api/me bez sesji = 401', $me['status'] === 401, 'status=' . $me['status']);

// SPA shell
$login = httpJson('GET', $prod . '/login');
check('prod /login SPA', $login['status'] === 200 && str_contains($login['body'], 'id="root"'));

echo "\n=== SUMMARY ===\n";
echo "PASS=$pass FAIL=$fail WARN=$warn\n";
echo "local_ai_id=$idAi local_en_id=$idEn prod_ai_id=$prodAiId prod_en_id=$prodEnId\n";

$out = [
    'ok' => $fail === 0,
    'pass' => $pass,
    'fail' => $fail,
    'warn' => $warn,
    'details' => $details,
    'ids' => [
        'local_ai' => $idAi,
        'local_en' => $idEn,
        'prod_ai' => $prodAiId,
        'prod_en' => $prodEnId,
    ],
];
file_put_contents(__DIR__ . '/_qa-www-e2e-results.json', json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
exit($fail === 0 ? 0 : 1);
