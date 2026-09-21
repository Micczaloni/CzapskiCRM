<?php
declare(strict_types=1);

namespace Crm;

/**
 * Program lead inbox — Consulting pipeline for the portfolio demo.
 */
final class ProgramInbox
{
    /** @return list<string> */
    public static function slugs(): array
    {
        return array_values(array_map(
            static fn (array $p): string => (string) $p['slug'],
            Pipelines::featured()
        ));
    }

    public static function isInboxSlug(string $slug): bool
    {
        return in_array($slug, self::slugs(), true);
    }

    public static function canAccess(string $slug, array $user): bool
    {
        if (!self::isInboxSlug($slug)) {
            return false;
        }
        $email = strtolower(trim((string) ($user['email'] ?? '')));
        // Handlowiec widzi skrzynkę (tylko własne leady — filtr w listLeads).
        // Wcześniej 403 dla CP/AI/Energetyka/BSE myliło z pustą kolejką.
        return $email !== '';
    }

    /** @return array<string,mixed> */
    public static function handle(string $slug, string $method, array $user, bool $isAdmin): array
    {
        $slug = trim($slug);
        if (!self::isInboxSlug($slug)) {
            return ['status' => 404, 'body' => ['ok' => false, 'error' => 'not_found']];
        }
        $email = strtolower(trim((string) ($user['email'] ?? '')));
        if (!self::canAccess($slug, $user)) {
            return ['status' => 403, 'body' => ['ok' => false, 'error' => 'forbidden']];
        }
        $seeAll = Roles::canSeeAllDeals($user['role'] ?? null, $email);
        $pipeline = Pipelines::get($slug);

        if ($method === 'GET' && (int) ($_GET['comments_for'] ?? 0) > 0) {
            return self::getDetail($slug, (int) $_GET['comments_for'], $email, $user, $pipeline);
        }
        if ($method === 'GET') {
            return self::listLeads($slug, $email, $seeAll, $pipeline, $user);
        }
        if ($method === 'POST') {
            return self::postAction($slug, $email, $user, $isAdmin, $seeAll, $pipeline);
        }
        return ['status' => 405, 'body' => ['ok' => false, 'error' => 'method_not_allowed']];
    }

    /** @param array<string,mixed> $pipeline */
    private static function getDetail(string $slug, int $dealId, string $email, array $user, array $pipeline): array
    {
        $deal = Db::getDeal($dealId);
        if (!$deal || !self::dealInPipeline($deal, $pipeline)) {
            return ['status' => 404, 'body' => ['ok' => false, 'error' => 'Nie znaleziono leada']];
        }
        if (!Roles::canViewDeal($user['role'] ?? null, $email, $deal['partner_email'] ?? null)) {
            return ['status' => 403, 'body' => ['ok' => false, 'error' => 'forbidden']];
        }
        Rodo::logAccess($email, 'deal', (string) $dealId, 'view', 'program_inbox:' . $slug);
        $claim = Db::wwwClaimInfo($deal);
        $mine = strtolower($email);
        if (!$claim || !$claim['active'] || $claim['by'] === $mine) {
            Db::setWwwClaim($dealId, $mine);
            $deal = Db::getDeal($dealId) ?? $deal;
            $claim = Db::wwwClaimInfo($deal);
        }
        return [
            'status' => 200,
            'body' => [
                'ok' => true,
                'comments' => LocalCrm::mapCommentsForUi(LocalCrm::listComments($dealId)),
                'timeline' => DealTimeline::forDeal($dealId),
                'next_contact_at' => $deal['next_contact_at'] ?? null,
                'claim' => $claim,
                'claim_ttl_min' => Db::wwwClaimTtlMinutes(),
            ],
        ];
    }

    /** @param array<string,mixed> $pipeline */
    private static function listLeads(string $slug, string $email, bool $seeAll, array $pipeline, array $user): array
    {
        $q = trim((string) ($_GET['q'] ?? ''));
        $partnerFilter = trim((string) ($_GET['partner'] ?? ''));
        $assignee = '';
        if ($partnerFilter === 'mine') {
            $partnerFilter = '';
            $assignee = strtolower($email);
        }
        if (!in_array($partnerFilter, ['', 'none', 'assigned'], true)) {
            $partnerFilter = '';
        }
        $source = strtolower(trim((string) ($_GET['source'] ?? '')));
        $stage = trim((string) ($_GET['stage'] ?? ''));
        if ($stage !== '' && !preg_match('/^[A-Za-z0-9:_-]+$/', $stage)) {
            $stage = '';
        }
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = 40;
        $oldestFirst = (string) ($_GET['sort'] ?? 'queue') !== 'new';
        $scopedHosts = null;
        if (!$seeAll && in_array($slug, ['ai', 'energetyka'], true)) {
            $scopedHosts = WwwSources::scopedHostsForUser($user);
        }
        if (!$seeAll) {
            $assignee = strtolower($email);
        }
        $result = Db::listDealsAdmin(
            $perPage,
            ($page - 1) * $perPage,
            $q,
            $stage,
            $partnerFilter,
            $slug,
            $source,
            $assignee,
            false,
            $oldestFirst,
            '',
            $scopedHosts
        );
        $rows = self::mapRows($result['rows'], $slug);
        $salesUsers = Db::listActiveSalesUsers();
        $names = [];
        foreach ($salesUsers as $u) {
            $em = strtolower((string) ($u['email'] ?? ''));
            $label = trim((string) ($u['display_name'] ?? ''));
            $names[$em] = $label !== '' ? $label : $em;
        }
        foreach ($rows as $i => $row) {
            $pe = strtolower(trim((string) ($row['partner_email'] ?? '')));
            $rows[$i]['partner_name'] = $pe !== '' ? ($names[$pe] ?? $pe) : '';
        }
        $sources = Db::listProgramLeadSources($slug, $scopedHosts, $seeAll ? '' : $email);
        $stageCounts = Db::countProgramByStage($slug, $scopedHosts, $assignee, $source, $partnerFilter);
        $unassignedWhere = $seeAll ? Db::listDealsAdmin(1, 0, '', '', 'none', $slug, $source, '', false, false, '', $scopedHosts) : ['total' => 0];
        $mineWhere = Db::listDealsAdmin(1, 0, '', '', '', $slug, $source, strtolower($email), false, false, '', $scopedHosts);
        return [
            'status' => 200,
            'body' => [
                'ok' => true,
                'pipeline' => [
                    'slug' => $slug,
                    'label' => (string) ($pipeline['label'] ?? $slug),
                    'kind' => (string) ($pipeline['kind'] ?? 'list'),
                ],
                'coordinator' => self::programCoordinator($slug),
                'rows' => $rows,
                'total' => $result['total'],
                'page' => $page,
                'perPage' => $perPage,
                'sources' => $sources,
                'salesUsers' => $salesUsers,
                'unassignedCount' => $unassignedWhere['total'],
                'mineCount' => $mineWhere['total'],
                'stages' => StageLabels::columnsForPipeline($slug),
                'stageCounts' => $stageCounts,
                'sort' => $oldestFirst ? 'queue' : 'new',
                'scoped_hosts' => $scopedHosts,
                'templates' => ReplyTemplates::all(),
                'emailTemplates' => array_map(
                    static fn (array $t): array => [
                        'id' => (int) ($t['id'] ?? 0),
                        'name' => (string) ($t['name'] ?? ''),
                        'subject' => (string) ($t['subject'] ?? ''),
                    ],
                    EmailTemplates::all()
                ),
                'smtpEnabled' => Mail::enabled(),
            ],
        ];
    }

    /** @param list<array<string,mixed>> $dealRows
     * @return list<array<string,mixed>>
     */
    private static function mapRows(array $dealRows, string $slug): array
    {
        $rows = [];
        foreach ($dealRows as $d) {
            $fields = is_array($d['fields'] ?? null) ? $d['fields'] : [];
            $sid = (string) ($d['stage_id'] ?? 'NEW');
            $rows[] = [
                'id' => (int) ($d['id'] ?? 0),
                'title' => (string) ($d['title'] ?? ''),
                'partner_email' => $d['partner_email'] ?? '',
                'stage_id' => $sid !== '' ? $sid : 'NEW',
                'stage_label' => StageLabels::format($sid !== '' ? $sid : 'NEW', $slug),
                'date_create' => $d['date_create'] ?? null,
                'source_host' => (string) ($fields['PUBLIC_FORM_HOST'] ?? ''),
                'source_path' => (string) ($fields['PUBLIC_FORM_PATH'] ?? ''),
                'source_url' => (string) ($fields['PUBLIC_FORM_PAGE'] ?? ''),
                'source_owner' => WwwSources::ownerForHost((string) ($fields['PUBLIC_FORM_HOST'] ?? '')),
                'message' => PublicLeadCapture::messageFromFields($fields),
                'duplicate' => (string) ($fields['PUBLIC_FORM_DUP'] ?? '') === '1',
                'duplicate_ids' => array_values(array_filter(array_map(
                    static fn ($v) => (int) $v,
                    explode(',', (string) ($fields['PUBLIC_FORM_DUP_IDS'] ?? ''))
                ))),
                'utm' => PublicLeadCapture::captureMeta($fields)['utm'],
                'next_contact_at' => $d['next_contact_at'] ?? null,
                'lose_reason' => (string) ($d['lose_reason'] ?? ''),
                'date_modify' => $d['date_modify'] ?? null,
                'wait_min' => self::idleMinutes((string) ($d['date_create'] ?? '')),
                'sla_days' => self::idleDays((string) ($d['date_modify'] ?? $d['date_create'] ?? '')),
                'claim' => Db::wwwClaimInfo($d),
                'client_name' => '',
                'client_phone' => '',
                'client_email' => '',
            ];
        }
        $contactIds = [];
        foreach ($dealRows as $d) {
            $cid = (int) ($d['contact_id'] ?? 0);
            if ($cid > 0) {
                $contactIds[$cid] = true;
            }
        }
        $contacts = $contactIds !== [] ? Db::listContactsByIds(array_keys($contactIds)) : [];
        $cmap = [];
        foreach ($contacts as $c) {
            $cmap[(int) ($c['id'] ?? 0)] = $c;
        }
        foreach ($dealRows as $i => $d) {
            $cid = (int) ($d['contact_id'] ?? 0);
            $c = $cmap[$cid] ?? null;
            $rows[$i]['client_name'] = (string) ($c['name'] ?? '');
            $rows[$i]['client_phone'] = (string) ($c['phone'] ?? '');
            $rows[$i]['client_email'] = (string) ($c['email'] ?? '');
        }
        return $rows;
    }

    /** @param array<string,mixed> $pipeline */
    private static function postAction(
        string $slug,
        string $email,
        array $user,
        bool $isAdmin,
        bool $seeAll,
        array $pipeline
    ): array {
        $body = body_json();
        $action = (string) ($body['action'] ?? 'assign');
        if ($action === 'round_robin_inbox') {
            if (!$seeAll) {
                return ['status' => 403, 'body' => ['ok' => false, 'error' => 'forbidden']];
            }
            $limit = min(40, max(1, (int) ($body['limit'] ?? 20)));
            $batch = Db::listDealsAdmin($limit, 0, '', '', 'none', $slug, '', '', false, true, '', null);
            $assigned = [];
            $errors = [];
            foreach ($batch['rows'] as $d) {
                $id = (int) ($d['id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                try {
                    $p = LocalCrm::nextRoundRobinPartner();
                    LocalCrm::assignPartner($id, $p);
                    Db::clearWwwClaim($id);
                    Db::addAudit($email, 'lead_assign', $id, 'round_robin', null, $p);
                    $assigned[] = ['id' => $id, 'partner' => $p];
                } catch (\Throwable $e) {
                    $errors[] = '#' . $id . ': ' . $e->getMessage();
                }
            }
            return [
                'status' => 200,
                'body' => [
                    'ok' => true,
                    'assigned' => $assigned,
                    'errors' => $errors,
                    'message' => $assigned === []
                        ? 'Brak nieprzypisanych leadów albo brak handlowców.'
                        : 'Przydzielono kolejką ' . count($assigned) . ' lead(ów).',
                ],
            ];
        }
        $dealId = (int) ($body['deal_id'] ?? 0);
        $deal = $dealId > 0 ? Db::getDeal($dealId) : null;
        if (!$deal || !self::dealInPipeline($deal, $pipeline)) {
            return ['status' => 404, 'body' => ['ok' => false, 'error' => 'Nie znaleziono leada']];
        }
        if (!Roles::canViewDeal($user['role'] ?? null, $email, $deal['partner_email'] ?? null)
            || (!$seeAll && in_array($action, ['assign', 'round_robin'], true))) {
            return ['status' => 403, 'body' => ['ok' => false, 'error' => 'forbidden']];
        }
        if ($action === 'assign' || $action === 'take') {
            $partner = $action === 'take'
                ? strtolower($email)
                : Security::sanitizeEmail((string) ($body['assign_email'] ?? ''));
            if ($action === 'assign' && ($partner === '' || !Db::findUserByEmail($partner))) {
                return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Wybierz aktywnego handlowca']];
            }
            $claim = Db::wwwClaimInfo($deal);
            $force = !empty($body['force']);
            if (
                $action === 'take'
                && $claim
                && $claim['active']
                && $claim['by'] !== strtolower($email)
                && !$force
            ) {
                return [
                    'status' => 409,
                    'body' => [
                        'ok' => false,
                        'error' => 'Lead jest teraz u ' . $claim['by'] . ' — potwierdź przejęcie (force).',
                        'code' => 'claimed',
                        'claim' => $claim,
                    ],
                ];
            }
            LocalCrm::assignPartner($dealId, $partner);
            Db::clearWwwClaim($dealId);
            Db::setWwwClaim($dealId, strtolower($email));
            Db::addAudit($email, 'lead_assign', $dealId, 'partner_email', null, $partner);
            try {
                Webhooks::dispatch('deal.assigned', [
                    'deal_id' => $dealId,
                    'partner_email' => $partner,
                    'by' => $email,
                    'mode' => $action,
                ]);
            } catch (\Throwable) {
                /* ignore */
            }
            return [
                'status' => 200,
                'body' => [
                    'ok' => true,
                    'partner_email' => $partner,
                    'claim' => Db::wwwClaimInfo(Db::getDeal($dealId)),
                    'message' => $action === 'take' ? 'Lead #' . $dealId . ' jest teraz Twój.' : 'Przypisano lead #' . $dealId,
                ],
            ];
        }
        if ($action === 'round_robin') {
            $partner = LocalCrm::nextRoundRobinPartner();
            LocalCrm::assignPartner($dealId, $partner);
            Db::clearWwwClaim($dealId);
            Db::setWwwClaim($dealId, strtolower($email));
            Db::addAudit($email, 'lead_assign', $dealId, 'round_robin', null, $partner);
            return [
                'status' => 200,
                'body' => [
                    'ok' => true,
                    'partner_email' => $partner,
                    'claim' => Db::wwwClaimInfo(Db::getDeal($dealId)),
                    'message' => 'Przydzielono kolejką: ' . $partner,
                ],
            ];
        }
        if ($action === 'claim') {
            $claim = Db::wwwClaimInfo($deal);
            $mine = strtolower($email);
            $force = !empty($body['force']);
            if ($claim && $claim['active'] && $claim['by'] !== $mine && !$force) {
                return [
                    'status' => 409,
                    'body' => ['ok' => false, 'error' => 'Zajęte przez ' . $claim['by'], 'code' => 'claimed', 'claim' => $claim],
                ];
            }
            Db::setWwwClaim($dealId, $mine);
            return [
                'status' => 200,
                'body' => [
                    'ok' => true,
                    'claim' => Db::wwwClaimInfo(Db::getDeal($dealId)),
                    'message' => 'Lead #' . $dealId . ' oznaczony jako zajęty przez Ciebie',
                ],
            ];
        }
        if ($action === 'next_contact') {
            $at = trim((string) ($body['next_contact_at'] ?? ''));
            Db::setNextContactAt($dealId, $at !== '' ? $at : null);
            return [
                'status' => 200,
                'body' => [
                    'ok' => true,
                    'next_contact_at' => $at !== '' ? $at : null,
                    'message' => $at !== '' ? 'Zapisano kolejny kontakt' : 'Usunięto termin kontaktu',
                ],
            ];
        }
        if ($action === 'snooze') {
            $when = trim((string) ($body['when'] ?? ''));
            if ($when === 'tomorrow9') {
                $ts = strtotime('tomorrow 09:00') ?: (time() + 86400);
            } else {
                $mins = max(5, min(10080, (int) ($body['minutes'] ?? 15)));
                $ts = time() + $mins * 60;
            }
            $at = date('c', $ts);
            Db::setNextContactAt($dealId, $at);
            return [
                'status' => 200,
                'body' => ['ok' => true, 'next_contact_at' => $at, 'message' => 'Przypomnienie: ' . date('d.m H:i', $ts)],
            ];
        }
        if ($action === 'lose') {
            $reason = WwwLoseReasons::normalize((string) ($body['reason'] ?? ''));
            $old = (string) ($deal['stage_id'] ?? '');
            Db::setDealLose($dealId, 'LOSE', $reason);
            FieldHistory::record($dealId, 'stage_id', $old, 'LOSE', $email);
            FieldHistory::record($dealId, 'lose_reason', (string) ($deal['lose_reason'] ?? ''), $reason, $email);
            Db::addAudit($email, 'stage_change', $dealId, 'stage_id', $old, 'LOSE');
            $text = 'Odrzucone: ' . $reason;
            $comments = LocalCrm::addComment($dealId, $user, $text, 0);
            try {
                DealTimeline::add($dealId, 'note', $email, date('c'), $text);
            } catch (\Throwable) {
                /* ignore */
            }
            return [
                'status' => 200,
                'body' => [
                    'ok' => true,
                    'comments' => $comments,
                    'timeline' => DealTimeline::forDeal($dealId),
                    'stage_id' => 'LOSE',
                    'stage_label' => StageLabels::format('LOSE', $slug),
                    'lose_reason' => $reason,
                    'moved' => true,
                    'message' => $text,
                ],
            ];
        }
        if ($action === 'send_email') {
            if (!Mail::enabled()) {
                return ['status' => 400, 'body' => ['ok' => false, 'error' => 'SMTP nie jest skonfigurowane — ustaw SMTP_* w .env']];
            }
            $templateId = (int) ($body['template_id'] ?? 0);
            if ($templateId <= 0) {
                return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Wybierz szablon e-mail']];
            }
            if (trim((string) ($deal['partner_email'] ?? '')) === '') {
                try {
                    LocalCrm::assignPartner($dealId, $email);
                } catch (\Throwable) {
                    /* ignore */
                }
            }
            try {
                $ok = EmailTemplates::sendToClient($dealId, $templateId, $email);
            } catch (\RuntimeException $e) {
                return ['status' => 400, 'body' => ['ok' => false, 'error' => $e->getMessage()]];
            }
            if (!$ok) {
                return ['status' => 500, 'body' => ['ok' => false, 'error' => 'Nie udało się wysłać e-maila']];
            }
            try {
                DealTimeline::add($dealId, 'email', $email, date('c'), 'E-mail wysłany (szablon #' . $templateId . ')');
            } catch (\Throwable) {
                /* ignore */
            }
            return [
                'status' => 200,
                'body' => [
                    'ok' => true,
                    'timeline' => DealTimeline::forDeal($dealId),
                    'message' => 'E-mail wysłany do klienta (SMTP).',
                ],
            ];
        }
        if ($action === 'timeline') {
            $sub = (string) ($body['sub'] ?? 'add');
            if ($sub === 'delete') {
                $tlId = (int) ($body['id'] ?? 0);
                $item = DealTimeline::deleteOwned($tlId, $dealId);
                if (!$item) {
                    return ['status' => 404, 'body' => ['ok' => false, 'error' => 'not_found']];
                }
                FieldHistory::record($dealId, 'timeline.delete', (string) $tlId, null, $email);
                return [
                    'status' => 200,
                    'body' => ['ok' => true, 'timeline' => DealTimeline::forDeal($dealId), 'message' => 'Usunięto aktywność'],
                ];
            }
            DealTimeline::add(
                $dealId,
                (string) ($body['kind'] ?? 'note'),
                $email,
                isset($body['happened_at']) ? (string) $body['happened_at'] : null,
                (string) ($body['note'] ?? ''),
                isset($body['duration_min']) ? (int) $body['duration_min'] : null
            );
            FieldHistory::record($dealId, 'timeline.add', null, (string) ($body['kind'] ?? 'note'), $email);
            return [
                'status' => 200,
                'body' => ['ok' => true, 'timeline' => DealTimeline::forDeal($dealId), 'message' => 'Zapisano aktywność'],
            ];
        }
        if ($action === 'stage') {
            $stageId = trim((string) ($body['stage_id'] ?? ''));
            if (!StageLabels::isAllowedStage($stageId, $slug)) {
                return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Nieprawidłowy etap']];
            }
            $old = (string) ($deal['stage_id'] ?? '');
            Db::setDealStage($dealId, $stageId);
            FieldHistory::record($dealId, 'stage_id', $old, $stageId, $email);
            Db::addAudit($email, 'stage_change', $dealId, 'stage_id', $old, $stageId);
            $fresh = Db::getDeal($dealId) ?: $deal;
            StageAutomations::onStageChanged($fresh, $old, $stageId, $email);
            return [
                'status' => 200,
                'body' => [
                    'ok' => true,
                    'stage_id' => $stageId,
                    'stage_label' => StageLabels::format($stageId, $slug),
                    'message' => 'Etap: ' . StageLabels::format($stageId, $slug),
                ],
            ];
        }
        if ($action === 'comment') {
            $sub = (string) ($body['sub'] ?? 'add');
            if ($sub === 'delete') {
                $commentId = (int) ($body['id'] ?? 0);
                if ($commentId <= 0) {
                    return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Brak id komentarza']];
                }
                $existing = Db::getDealComment($commentId);
                if (!$existing || (int) ($existing['deal_id'] ?? 0) !== $dealId) {
                    return ['status' => 404, 'body' => ['ok' => false, 'error' => 'Komentarz nie istnieje lub nie należy do tego leadu']];
                }
                $authorEmail = strtolower(trim((string) ($existing['author_email'] ?? '')));
                if (!$isAdmin && $authorEmail !== strtolower($email)) {
                    return ['status' => 403, 'body' => ['ok' => false, 'error' => 'Możesz usuwać tylko własne komentarze']];
                }
                $preview = mb_substr((string) ($existing['body'] ?? ''), 0, 200);
                Db::deleteDealComment($commentId, $dealId);
                Db::addAudit($email, 'comment_delete', $dealId, null, $preview, null);
                return [
                    'status' => 200,
                    'body' => ['ok' => true, 'comments' => Db::listDealCommentsLocal($dealId), 'message' => 'Komentarz usunięty'],
                ];
            }
            $text = trim((string) ($body['text'] ?? $body['comment'] ?? ''));
            if ($text === '' || mb_strlen($text) > 8000) {
                return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Wpisz notatkę']];
            }
            $comments = LocalCrm::addComment($dealId, $user, $text, 0);
            Db::addAudit($email, 'comment', $dealId, null, null, mb_substr($text, 0, 500));
            return ['status' => 200, 'body' => ['ok' => true, 'comments' => $comments, 'message' => 'Notatka zapisana']];
        }
        if ($action === 'activity') {
            return self::postActivity($slug, $dealId, $deal, $email, $user, $body);
        }
        return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Nieznana akcja']];
    }

    /** @param array<string,mixed> $deal
     * @param array<string,mixed> $body
     * @return array{status:int,body:array<string,mixed>}
     */
    private static function postActivity(string $slug, int $dealId, array $deal, string $email, array $user, array $body): array
    {
        $kind = strtolower(trim((string) ($body['kind'] ?? '')));
        $presets = [
            'call' => ['text' => 'Telefon — kontakt nawiązany', 'stage' => 'IN_PROCESS', 'from' => ['NEW', '']],
            'meeting' => ['text' => 'Spotkanie umówione / odbyło się', 'stage' => 'IN_PROCESS', 'from' => ['NEW', '']],
            'offer' => ['text' => 'Oferta wysłana', 'stage' => 'PREPARATION', 'from' => ['NEW', '', 'IN_PROCESS']],
            'noanswer' => ['text' => 'Nie odbiera', 'stage' => '', 'from' => []],
            'voicemail' => ['text' => 'Poczta głosowa / SMS', 'stage' => '', 'from' => []],
        ];
        if (!isset($presets[$kind])) {
            return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Nieznana czynność']];
        }
        $preset = $presets[$kind];
        $text = trim((string) ($body['text'] ?? ''));
        if ($text === '') {
            $text = $preset['text'];
        }
        $comments = LocalCrm::addComment($dealId, $user, $text, 0);
        Db::addAudit($email, 'comment', $dealId, $kind, null, mb_substr($text, 0, 500));
        $tlKind = $kind === 'offer' ? 'note' : ($kind === 'meeting' ? 'meeting' : 'call');
        try {
            DealTimeline::add($dealId, $tlKind, $email, date('c'), $text);
        } catch (\Throwable) {
            /* ignore */
        }
        if (trim((string) ($deal['partner_email'] ?? '')) === '') {
            try {
                LocalCrm::assignPartner($dealId, $email);
            } catch (\Throwable) {
                /* ignore */
            }
        }
        if (in_array($kind, ['noanswer', 'voicemail'], true)) {
            Db::setNextContactAt($dealId, date('c', time() + 30 * 60));
        }
        $cur = (string) ($deal['stage_id'] ?? '');
        $bare = str_contains($cur, ':') ? explode(':', $cur, 2)[1] : $cur;
        $moved = false;
        $nextStage = $cur !== '' ? $cur : 'NEW';
        if (in_array($bare, $preset['from'], true) && $preset['stage'] !== '') {
            $nextStage = $preset['stage'];
            Db::setDealStage($dealId, $nextStage);
            FieldHistory::record($dealId, 'stage_id', $cur, $nextStage, $email);
            Db::addAudit($email, 'stage_change', $dealId, 'stage_id', $cur, $nextStage);
            $fresh = Db::getDeal($dealId) ?: $deal;
            StageAutomations::onStageChanged($fresh, $cur, $nextStage, $email);
            $moved = true;
        }
        return [
            'status' => 200,
            'body' => [
                'ok' => true,
                'comments' => $comments,
                'timeline' => DealTimeline::forDeal($dealId),
                'stage_id' => $nextStage,
                'stage_label' => StageLabels::format($nextStage, $slug),
                'moved' => $moved,
                'message' => $moved
                    ? ($preset['text'] . ' · etap: ' . StageLabels::format($nextStage, $slug))
                    : 'Zapisano: ' . $preset['text'],
            ],
        ];
    }

    private static function programCoordinator(string $slug): string
    {
        return match ($slug) {
            'czyste-powietrze' => Config::cpDefaultOwner(),
            'ai' => Config::aiDefaultOwner(),
            'energetyka' => Config::energetykaDefaultOwner(),
            'step' => Config::energetykaDefaultOwner(),
            'inne' => Config::aiDefaultOwner(),
            'bse' => Config::bseDefaultOwner(),
            default => '',
        };
    }

    /** @param array<string,mixed> $deal
     * @param array<string,mixed> $pipeline
     */
    private static function dealInPipeline(array $deal, array $pipeline): bool
    {
        return Pipelines::titleMatches((string) ($deal['title'] ?? ''), $pipeline);
    }

    private static function idleDays(string $iso): int
    {
        $ts = strtotime($iso);
        if ($ts === false) {
            return 0;
        }
        return (int) floor((time() - $ts) / 86400);
    }

    private static function idleMinutes(string $iso): int
    {
        $ts = strtotime($iso);
        if ($ts === false) {
            return 0;
        }
        return (int) floor((time() - $ts) / 60);
    }
}
