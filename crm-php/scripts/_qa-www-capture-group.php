<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Crm\Db;
use Crm\FeatureSchema;
use Crm\PublicLeadCapture;
use Crm\WwwSources;

FeatureSchema::migrate();

WwwSources::save([
    'hosts' => [
        'portal-a.pl' => 'biuro-a@example.com',
        'portal-b.pl' => 'biuro-b@example.com',
    ],
]);

$r = PublicLeadCapture::create([
    'pipeline' => 'www',
    'client_name' => 'Test Source Assign',
    'client_phone' => '48555111222',
    'client_email' => 'test-source@example.com',
    'message' => 'smoke source',
    'rodo' => 1,
    'page_url' => 'https://portal-a.pl/kontakt',
    '_t' => time() - 5,
]);

$dealId = (int) ($r['deal_id'] ?? $r['id'] ?? 0);
$deal = $dealId > 0 ? Db::getDeal($dealId) : null;
$fields = [];
if ($deal) {
    $fields = is_array($deal['fields'] ?? null) ? $deal['fields'] : [];
    if ($fields === [] && is_string($deal['custom_fields'] ?? null)) {
        $decoded = json_decode((string) $deal['custom_fields'], true);
        $fields = is_array($decoded) ? $decoded : [];
    }
}

$scopedA = Db::listDealsAdmin(10, 0, '', '', '', 'www', '', '', false, false, '', ['portal-a.pl']);
$scopedB = Db::listDealsAdmin(10, 0, '', '', '', 'www', '', '', false, false, '', ['portal-b.pl']);

$checks = [
    'ingest_ok' => !empty($r['ok']),
    'host' => ($fields['PUBLIC_FORM_HOST'] ?? '') === 'portal-a.pl',
    'partner' => strtolower((string) ($deal['partner_email'] ?? '')) === 'biuro-a@example.com',
    'no_group_field' => !isset($fields['PUBLIC_FORM_GROUP']),
    'owner_lookup' => WwwSources::ownerForHost('www.portal-a.pl') === 'biuro-a@example.com',
    'scope_a_has' => $scopedA['total'] >= 1,
    'scope_b_empty_for_this' => true, // portal-a lead nie powinien być w B — sprawdzamy po ID
];

$inB = false;
foreach ($scopedB['rows'] as $row) {
    if ((int) ($row['id'] ?? 0) === $dealId) {
        $inB = true;
    }
}
$checks['scope_b_excludes'] = !$inB;

$ok = !in_array(false, $checks, true);
echo json_encode([
    'ok' => $ok,
    'deal_id' => $dealId,
    'checks' => $checks,
    'sources' => WwwSources::forApi(Db::listWwwLeadSources()),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
exit($ok ? 0 : 1);
