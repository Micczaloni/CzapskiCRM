<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Crm\FeatureSchema;
use Crm\WwwGroups;

FeatureSchema::migrate();

$saved = WwwGroups::save([
    'groups' => [
        'a' => [
            'label' => 'Portale A',
            'owner_email' => 'biuro-a@example.com',
            'hosts' => "demo-a.pl\nother-a.pl",
        ],
        'b' => [
            'label' => 'Portale B',
            'owner_email' => 'biuro-b@example.com',
            'hosts' => 'demo-b.pl',
        ],
    ],
]);

$checks = [
    'resolve_host_a' => WwwGroups::resolveId('', 'demo-a.pl') === 'a',
    'resolve_sub_a' => WwwGroups::resolveId('', 'www.other-a.pl') === 'a',
    'resolve_bucket_override' => WwwGroups::resolveId('b', 'demo-a.pl') === 'b',
    'owner_a' => WwwGroups::ownerEmail('a') === 'biuro-a@example.com',
    'label_b' => WwwGroups::label('b') === 'Portale B',
    'host_count' => count($saved['groups']['a']['hosts']) === 2,
];

$ok = !in_array(false, $checks, true);
echo json_encode(['ok' => $ok, 'checks' => $checks, 'groups' => WwwGroups::forApi()], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
exit($ok ? 0 : 1);
