<?php
declare(strict_types=1);

namespace Crm;

/**
 * Sample leads for portfolio demo — Consulting + Workshops pipelines.
 */
final class ProgramInboxSeed
{
    /** @return array{ok:bool,created:list<array{slug:string,id:int,label:string}>,message:string} */
    public static function run(string $byEmail = 'office@example.com'): array
    {
        FeatureSchema::migrate();
        $by = strtolower(trim($byEmail));
        if ($by === '') {
            $by = 'office@example.com';
        }
        $created = [];
        $ts = time();
        $partner = $by;

        $specs = [
            [
                'pipeline' => 'consulting',
                'label' => 'Consulting · Discovery call',
                'name' => 'Anna Kowalska',
                'phone' => '+48500100101',
                'email' => 'anna.demo.' . $ts . '@example.com',
                'stage' => 'NEW',
                'fields' => [
                    'PUBLIC_FORM' => '1',
                    'PUBLIC_FORM_HOST' => 'consulting.example.com',
                    'PUBLIC_FORM_MESSAGE' => 'Request for a discovery workshop on CRM process design.',
                ],
                'ops' => ['comment', 'snooze'],
            ],
            [
                'pipeline' => 'consulting',
                'label' => 'Consulting · Proposal review',
                'name' => 'Marek Nowak',
                'phone' => '+48500100102',
                'email' => 'marek.demo.' . $ts . '@example.com',
                'stage' => 'IN_PROCESS',
                'fields' => [
                    'PUBLIC_FORM' => '1',
                    'PUBLIC_FORM_HOST' => 'consulting.example.com',
                    'PUBLIC_FORM_MESSAGE' => 'Follow-up on the proposal sent last week.',
                ],
                'ops' => ['timeline', 'next_contact', 'activity_call'],
            ],
            [
                'pipeline' => 'consulting',
                'label' => 'Consulting · Retainer',
                'name' => 'Julia Wiśniewska',
                'phone' => '+48500100103',
                'email' => 'julia.demo.' . $ts . '@example.com',
                'stage' => 'PREPARATION',
                'fields' => [
                    'PUBLIC_FORM' => '1',
                    'PUBLIC_FORM_MESSAGE' => 'Interested in a monthly advisory retainer.',
                ],
                'ops' => ['timeline', 'comment'],
            ],
            [
                'pipeline' => 'workshops',
                'label' => 'Workshops · Team onboarding',
                'name' => 'Tomasz Lewandowski',
                'phone' => '+48500100201',
                'email' => 'tomasz.demo.' . $ts . '@example.com',
                'stage' => 'NEW',
                'fields' => [
                    'PUBLIC_FORM' => '1',
                    'PUBLIC_FORM_HOST' => 'workshops.example.com',
                    'PUBLIC_FORM_MESSAGE' => 'Looking for a 2-day sales workshop for 12 people.',
                ],
                'ops' => ['comment'],
            ],
            [
                'pipeline' => 'workshops',
                'label' => 'Workshops · Public session',
                'name' => 'Ewa Kamińska',
                'phone' => '+48500100202',
                'email' => 'ewa.demo.' . $ts . '@example.com',
                'stage' => 'IN_PROCESS',
                'fields' => [
                    'PUBLIC_FORM' => '1',
                    'PUBLIC_FORM_HOST' => 'workshops.example.com',
                    'PUBLIC_FORM_MESSAGE' => 'Seat reservation for the March open workshop.',
                ],
                'ops' => ['timeline', 'next_contact'],
            ],
            [
                'pipeline' => 'workshops',
                'label' => 'Workshops · Closed won',
                'name' => 'Krzysztof Dąbrowski',
                'phone' => '+48500100203',
                'email' => 'krzysztof.demo.' . $ts . '@example.com',
                'stage' => 'WON',
                'fields' => [],
                'ops' => ['comment', 'timeline'],
            ],
        ];

        foreach ($specs as $spec) {
            $slug = (string) ($spec['pipeline'] ?? 'consulting');
            $title = (string) ($spec['label'] ?? 'Demo lead');
            $input = [
                'pipeline' => $slug,
                'title' => $title,
                'partner_email' => $partner,
                'client_name' => (string) $spec['name'],
                'client_email' => (string) $spec['email'],
                'client_phone' => (string) $spec['phone'],
                'fields' => is_array($spec['fields'] ?? null) ? $spec['fields'] : [],
            ];
            $deal = LocalCrm::createDeal($input);
            $id = (int) ($deal['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }

            $stage = trim((string) ($spec['stage'] ?? 'NEW'));
            if ($stage !== '' && $stage !== 'NEW') {
                if ($stage === 'LOSE') {
                    Db::setDealLose($id, 'LOSE', 'Budget / timing');
                } else {
                    Db::setDealStage($id, $stage);
                }
            }

            $ops = is_array($spec['ops'] ?? null) ? $spec['ops'] : [];
            foreach ($ops as $op) {
                if ($op === 'comment') {
                    LocalCrm::addComment($id, ['email' => $by, 'name' => 'Demo'], 'Initial outreach completed.', 0);
                }
                if ($op === 'timeline') {
                    DealTimeline::add($id, 'call', $by, date('c', $ts - 3600), 'Introductory call');
                }
                if ($op === 'next_contact') {
                    Db::setNextContactAt($id, date('c', $ts + 86400));
                }
                if ($op === 'snooze') {
                    Db::setNextContactAt($id, date('c', $ts + 3600));
                }
                if ($op === 'activity_call') {
                    LocalCrm::addComment($id, ['email' => $by, 'name' => 'Demo'], 'Call logged — next steps agreed.', 0);
                    DealTimeline::add($id, 'call', $by, date('c'), 'Call logged — next steps agreed.');
                    Db::setDealStage($id, 'IN_PROCESS');
                }
            }

            Db::addAudit($by, 'deal_create', $id, 'seed_program_inbox', null, $slug);
            $created[] = ['slug' => $slug, 'id' => $id, 'label' => $title];
        }

        Cache::bustDeals();

        return [
            'ok' => true,
            'created' => $created,
            'message' => 'Created ' . count($created) . ' sample leads in Consulting and Workshops.',
        ];
    }
}
