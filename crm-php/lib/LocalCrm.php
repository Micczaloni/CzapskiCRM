<?php
declare(strict_types=1);

namespace Crm;

/**
 * Lokalny CRM (bez Bitrix24) - tworzenie leadów, kontaktów, komentarzy.
 * Zachowuje klucze UF_* w custom_fields dla kompatybilności z istniejącą checklistą/ankietą.
 */
final class LocalCrm
{
    public static function defaultStageForPipeline(string $slug): string
    {
        return match ($slug) {
            'czyste-powietrze' => 'C1:NEW',
            'obrot-energia' => 'C5:NEW',
            'projekty' => 'C3:NEW',
            'moj-prad' => 'C16:NEW',
            'transformacja' => 'NEW',
            default => 'NEW',
        };
    }

    /**
     * @param array{
     *   pipeline:string,
     *   partner_email:string,
     *   client_name:string,
     *   client_email?:string,
     *   client_phone?:string,
     *   client_address?:string,
     *   notes?:string,
     *   opportunity?:float,
     *   fields?:array<string,mixed>
     * } $input
     * @return array{id:int,contact_id:int}
     */
    public static function createDeal(array $input): array
    {
        $slug = (string) ($input['pipeline'] ?? '');
        $pipeline = Pipelines::get($slug);
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            $title = (string) ($pipeline['createTitle'] ?? $pipeline['label'] ?? 'Nowy lead');
        }
        $partner = strtolower(trim((string) ($input['partner_email'] ?? '')));
        $clientName = trim((string) ($input['client_name'] ?? ''));
        if ($clientName === '') {
            throw new \InvalidArgumentException('Brak klienta');
        }
        // „Doradztwo ·” → „Doradztwo · Jan Kowalski” (prefiks nadal dopasowuje program).
        if (str_ends_with($title, ' ·')) {
            $title .= ' ' . mb_substr($clientName, 0, 120);
        }
        if ($partner === '' && empty($input['allow_unassigned'])) {
            throw new \InvalidArgumentException('Brak partnera');
        }

        $contactId = Db::createContactLocal(
            $clientName,
            trim((string) ($input['client_phone'] ?? '')),
            trim((string) ($input['client_email'] ?? ''))
        );

        /** @var array<string,mixed> $extra */
        $extra = is_array($input['fields'] ?? null) ? $input['fields'] : [];
        $street = trim((string) ($extra['UF_CRM_1762165581'] ?? ''));
        $city = trim((string) ($extra['UF_CRM_1762165600'] ?? ''));
        $postal = trim((string) ($extra['UF_CRM_1762165592'] ?? ''));
        $addrFromFields = trim(implode(', ', array_filter([$street, $postal, $city])));
        $address = trim((string) ($input['client_address'] ?? ''));
        if ($address === '' && $addrFromFields !== '') {
            $address = $addrFromFields;
        }
        $notes = trim((string) ($input['notes'] ?? ''));
        if ($notes === '' && !empty($extra['UF_CRM_1762165628'])) {
            $notes = is_scalar($extra['UF_CRM_1762165628']) ? trim((string) $extra['UF_CRM_1762165628']) : '';
        }

        // Nie duplikuj telefonu/e-maila w COMMENTS — są w contacts (DATA_AT_REST).
        $comments = implode("\n", array_filter([
            'Klient: ' . $clientName,
            $address !== '' ? 'Adres: ' . $address : '',
            $notes !== '' ? 'Uwagi: ' . $notes : '',
            $partner !== '' ? 'Utworzono w CzapskiCRM przez ' . $partner : 'Utworzono z publicznego formularza WWW (do przydzielenia).',
            $extra !== [] ? 'Pola formularza Programy zapisane w leadzie (' . count($extra) . ').' : '',
        ]));

        $custom = array_merge($extra, [
            Config::partnerEmailField() => $partner,
            'COMMENTS' => $comments,
        ]);
        $opp = (float) ($input['opportunity'] ?? 0);
        $now = date('c');
        $dealId = Db::createDealLocal([
            'title' => $title,
            'stage_id' => self::defaultStageForPipeline($slug),
            'opportunity' => $opp > 0 ? $opp : null,
            'currency_id' => $opp > 0 ? 'PLN' : null,
            'contact_id' => $contactId,
            'partner_email' => $partner,
            'custom_fields' => $custom,
            'date_create' => $now,
            'date_modify' => $now,
        ]);

        try {
            FieldHistory::record($dealId, '_created', null, $title, $partner !== '' ? $partner : 'system');
            if ($partner !== '') {
                FieldHistory::record($dealId, 'partner_email', null, $partner, $partner);
            }
        } catch (\Throwable) {
            /* ignore */
        }

        return ['id' => $dealId, 'contact_id' => $contactId];
    }

    /** @return list<array<string,mixed>> */
    public static function listComments(int $dealId): array
    {
        return Db::listDealCommentsLocal($dealId);
    }

    /**
     * @return list<array<string,mixed>> mapped jak Bitrix::mapDealComments (UI)
     */
    public static function mapCommentsForUi(array $rows): array
    {
        $byId = [];
        foreach ($rows as $c) {
            $id = (int) ($c['id'] ?? 0);
            if ($id > 0) {
                $byId[$id] = $c;
            }
        }

        $out = [];
        foreach ($rows as $c) {
            $rawText = (string) ($c['body'] ?? '');
            $fromSales = !empty($c['from_sales']) || (bool) preg_match('/^HANDLOWIEC:\s*/i', $rawText);
            $created = (string) ($c['created_at'] ?? '');

            $replyTo = (int) ($c['reply_to'] ?? 0);
            if ($replyTo <= 0 && preg_match('/^\[odp\.\s*#(\d+)\]/u', $rawText, $m)) {
                $replyTo = (int) $m[1];
            }

            $displayText = preg_replace('/^\[odp\.\s*#\d+\]\s*/u', '', $rawText) ?? $rawText;

            $reply = null;
            if ($replyTo > 0 && isset($byId[$replyTo])) {
                $parent = $byId[$replyTo];
                $parentText = (string) ($parent['body'] ?? '');
                $parentText = preg_replace('/^HANDLOWIEC:\s*/i', '', $parentText);
                $parentText = preg_replace('/^\[odp\.\s*#\d+\]\s*/u', '', $parentText) ?? $parentText;
                $parentText = trim($parentText);
                if ($parentText !== '') {
                    $reply = [
                        'id' => $replyTo,
                        'text' => mb_strlen($parentText) > 320 ? mb_substr($parentText, 0, 317) . '…' : $parentText,
                        'date' => self::formatPlDate((string) ($parent['created_at'] ?? '')),
                        'authorName' => $parent['author_name'] ?? null,
                    ];
                }
            }

            $out[] = [
                'id' => (int) ($c['id'] ?? 0),
                'date' => self::formatPlDate($created),
                'created' => $created,
                'text' => $displayText,
                'fromSales' => $fromSales,
                'authorName' => $c['author_name'] ?? null,
                'authorEmail' => isset($c['author_email']) ? strtolower((string) $c['author_email']) : null,
                'authorId' => null,
                'replyTo' => $replyTo > 0 ? $replyTo : null,
                'reply' => $reply,
            ];
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $user
     * @return list<array<string,mixed>>
     */
    public static function addComment(int $dealId, array $user, string $text, int $replyTo = 0): array
    {
        $text = trim($text);
        if ($text === '') {
            throw new \InvalidArgumentException('Pusty komentarz');
        }
        $isStaff = Roles::canSeeAllDeals($user['role'] ?? null, (string) ($user['email'] ?? ''));
        $body = $text;
        if (!$isStaff && !preg_match('/^HANDLOWIEC:\s*/i', $body)) {
            $body = 'HANDLOWIEC: ' . $body;
        }
        $fromSales = !$isStaff;
        Db::addDealCommentLocal(
            $dealId,
            (string) $user['email'],
            (string) ($user['display_name'] ?? $user['name'] ?? ''),
            $body,
            $fromSales,
            $replyTo > 0 ? $replyTo : null
        );

        $deal = Db::getDeal($dealId);
        if ($deal) {
            $authorEmail = strtolower(trim((string) ($user['email'] ?? '')));
            if ($fromSales) {
                // Handlowiec → nieprzeczytane u biura (admin/koord); wyczyść własne
                if ($authorEmail !== '') {
                    Db::setDealUnread($authorEmail, $dealId, 0);
                }
                foreach (Db::listStaffEmailsForNotify() as $staffEmail) {
                    if ($staffEmail === $authorEmail) {
                        continue;
                    }
                    $prev = Db::getDealUnreadBadges($staffEmail, [$dealId]);
                    $n = (int) ($prev[(string) $dealId] ?? 0);
                    Db::setDealUnread($staffEmail, $dealId, $n + 1);
                }
            } else {
                // Biuro → nieprzeczytane u partnera (handlowca)
                $partner = strtolower(trim((string) ($deal['partner_email'] ?? '')));
                if ($partner !== '' && $partner !== $authorEmail) {
                    $prev = Db::getDealUnreadBadges($partner, [$dealId]);
                    $n = (int) ($prev[(string) $dealId] ?? 0);
                    Db::setDealUnread($partner, $dealId, $n + 1);
                }
            }
            Db::touchDealModified($dealId);
        }

        return self::mapCommentsForUi(self::listComments($dealId));
    }

    private static function formatPlDate(?string $iso): string
    {
        if (!$iso) {
            return '';
        }
        $ts = strtotime($iso);
        return $ts ? date('d.m.Y H:i', $ts) : $iso;
    }

    /** @param array<string,mixed> $fields */
    public static function applyChecklistField(int $dealId, string $field, string $value): array
    {
        $deal = Db::getDeal($dealId);
        if (!$deal) {
            throw new \RuntimeException('Lead not found');
        }
        $merged = $deal['fields'] ?? [];
        $merged[$field] = $value;
        $stageId = DealProcess::determineStage($deal, $merged);
        Db::updateLocalDealField($dealId, $field, $value, $stageId);
        $stages = DealProcess::build($deal, $merged);
        $done = count(array_filter($stages, static fn ($s) => !empty($s['complete'])));
        return [
            'stage_id' => $stageId,
            'stages' => $stages,
            'checklist' => ['done' => $done, 'total' => count($stages)],
        ];
    }

    /** @param array<string,mixed> $payload */
    public static function saveAnkieta(int $dealId, array $payload): array
    {
        $deal = Db::getDeal($dealId);
        if (!$deal) {
            throw new \RuntimeException('Lead not found');
        }
        $merged = array_merge($deal['fields'] ?? [], $payload);
        $stageId = Checklist::determineStage($merged);
        foreach ($payload as $k => $v) {
            Db::updateLocalDealField(
                $dealId,
                (string) $k,
                is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string) $v,
                $k === 'UF_CRM_1764064122' ? $stageId : null
            );
        }
        $stages = Checklist::build($merged);
        $done = count(array_filter($stages, static fn ($s) => !empty($s['complete'])));
        return [
            'stage_id' => $stageId,
            'stages' => $stages,
            'checklist' => ['done' => $done, 'total' => count($stages)],
            'saved' => count($payload),
        ];
    }

    public static function setStage(int $dealId, string $stageId): void
    {
        $stageId = trim($stageId);
        if ($stageId === '' || strlen($stageId) > 80) {
            throw new \InvalidArgumentException('Nieprawidłowy etap');
        }
        Db::setDealStage($dealId, $stageId);
    }

    public static function setAdminNote(int $dealId, string $note): void
    {
        Db::updateLocalDealField($dealId, 'UF_CRM_1738748190', $note, null);
    }

    public static function assignPartner(int $dealId, string $partnerEmail): void
    {
        $partnerEmail = Security::sanitizeEmail($partnerEmail);
        if ($partnerEmail === '') {
            throw new \InvalidArgumentException('Nieprawidłowy e-mail partnera');
        }
        $deal = Db::getDeal($dealId);
        if (!$deal) {
            throw new \RuntimeException('Lead not found');
        }
        $old = strtolower(trim((string) ($deal['partner_email'] ?? '')));
        Db::assignDealPartner($dealId, $partnerEmail);
        try {
            $by = (string) (Auth::session()['email'] ?? $partnerEmail);
            FieldHistory::record($dealId, 'partner_email', $old !== '' ? $old : null, $partnerEmail, $by);
        } catch (\Throwable) {
            /* ignore */
        }
    }

    /**
     * Szuka możliwych duplikatów po telefonie / e-mailu / PESEL.
     * @return list<array{deal_id:int,contact_id:int,match:string,title:string}>
     */
    public static function findDuplicates(?string $phone, ?string $email, ?string $pesel = null, ?int $excludeDealId = null): array
    {
        $out = [];
        $phoneNorm = preg_replace('/\D+/', '', (string) $phone) ?? '';
        $emailNorm = strtolower(trim((string) $email));
        $peselNorm = preg_replace('/\D+/', '', (string) $pesel) ?? '';

        if ($phoneNorm !== '' && strlen($phoneNorm) >= 9) {
            $tail = substr($phoneNorm, -9);
            if (AtRestCrypto::enabled()) {
                $st = Db::pdo()->query(
                    'SELECT d.id AS deal_id, d.title, c.id AS contact_id, c.phone
                     FROM contacts c INNER JOIN deals d ON d.contact_id = c.id'
                );
                foreach ($st->fetchAll() ?: [] as $row) {
                    $phonePlain = AtRestCrypto::openString((string) ($row['phone'] ?? ''));
                    $digits = preg_replace('/\D+/', '', $phonePlain) ?? '';
                    if ($digits === '' || !str_ends_with($digits, $tail)) {
                        continue;
                    }
                    $did = (int) $row['deal_id'];
                    if ($excludeDealId && $did === $excludeDealId) {
                        continue;
                    }
                    $out[$did] = [
                        'deal_id' => $did,
                        'contact_id' => (int) $row['contact_id'],
                        'match' => 'telefon',
                        'title' => (string) ($row['title'] ?? ''),
                    ];
                }
            } else {
                $st = Db::pdo()->prepare(
                    "SELECT d.id AS deal_id, d.title, c.id AS contact_id, c.phone
                     FROM contacts c INNER JOIN deals d ON d.contact_id = c.id
                     WHERE replace(replace(replace(IFNULL(c.phone,''),' ',''),'-',''),'+','') LIKE ?"
                );
                $st->execute(['%' . $tail . '%']);
                foreach ($st->fetchAll() ?: [] as $row) {
                    $did = (int) $row['deal_id'];
                    if ($excludeDealId && $did === $excludeDealId) {
                        continue;
                    }
                    $out[$did] = [
                        'deal_id' => $did,
                        'contact_id' => (int) $row['contact_id'],
                        'match' => 'telefon',
                        'title' => (string) ($row['title'] ?? ''),
                    ];
                }
            }
        }
        if ($emailNorm !== '' && filter_var($emailNorm, FILTER_VALIDATE_EMAIL)) {
            if (AtRestCrypto::enabled()) {
                $st = Db::pdo()->query(
                    'SELECT d.id AS deal_id, d.title, c.id AS contact_id, c.email
                     FROM contacts c INNER JOIN deals d ON d.contact_id = c.id'
                );
                foreach ($st->fetchAll() ?: [] as $row) {
                    $emailPlain = strtolower(AtRestCrypto::openString((string) ($row['email'] ?? '')));
                    if ($emailPlain !== $emailNorm) {
                        continue;
                    }
                    $did = (int) $row['deal_id'];
                    if ($excludeDealId && $did === $excludeDealId) {
                        continue;
                    }
                    $out[$did] = [
                        'deal_id' => $did,
                        'contact_id' => (int) $row['contact_id'],
                        'match' => 'email',
                        'title' => (string) ($row['title'] ?? ''),
                    ];
                }
            } else {
                $st = Db::pdo()->prepare(
                    "SELECT d.id AS deal_id, d.title, c.id AS contact_id
                     FROM contacts c INNER JOIN deals d ON d.contact_id = c.id
                     WHERE lower(IFNULL(c.email,'')) = ?"
                );
                $st->execute([$emailNorm]);
                foreach ($st->fetchAll() ?: [] as $row) {
                    $did = (int) $row['deal_id'];
                    if ($excludeDealId && $did === $excludeDealId) {
                        continue;
                    }
                    $out[$did] = [
                        'deal_id' => $did,
                        'contact_id' => (int) $row['contact_id'],
                        'match' => 'email',
                        'title' => (string) ($row['title'] ?? ''),
                    ];
                }
            }
        }
        if ($peselNorm !== '' && strlen($peselNorm) === 11) {
            $hash = DealFields::peselHash($peselNorm);
            if ($hash !== null) {
                $st = Db::pdo()->prepare(
                    'SELECT id, title, contact_id FROM deals WHERE pesel_hash = ?'
                );
                $st->execute([$hash]);
                foreach ($st->fetchAll() ?: [] as $row) {
                    $did = (int) $row['id'];
                    if ($excludeDealId && $did === $excludeDealId) {
                        continue;
                    }
                    $out[$did] = [
                        'deal_id' => $did,
                        'contact_id' => (int) ($row['contact_id'] ?? 0),
                        'match' => 'PESEL',
                        'title' => (string) ($row['title'] ?? ''),
                    ];
                }
            }
            // Legacy plaintext (przed migracją) — tylko gdy hash nic nie znalazł.
            if ($hash === null || empty(array_filter($out, static fn ($r) => ($r['match'] ?? '') === 'PESEL'))) {
                $st = Db::pdo()->prepare(
                    "SELECT id, title, contact_id, custom_fields FROM deals WHERE custom_fields LIKE ?"
                );
                $st->execute(['%' . $peselNorm . '%']);
                foreach ($st->fetchAll() ?: [] as $row) {
                    $did = (int) $row['id'];
                    if ($excludeDealId && $did === $excludeDealId) {
                        continue;
                    }
                    $fields = DealFields::openSensitiveFields(
                        json_decode((string) ($row['custom_fields'] ?? '{}'), true) ?: []
                    );
                    $hit = DealFields::extractPesel($fields) === $peselNorm;
                    if ($hit) {
                        $out[$did] = [
                            'deal_id' => $did,
                            'contact_id' => (int) ($row['contact_id'] ?? 0),
                            'match' => 'PESEL',
                            'title' => (string) ($row['title'] ?? ''),
                        ];
                    }
                }
            }
        }
        return array_values($out);
    }

    /** Następny aktywny handlowiec (round-robin). */
    public static function nextRoundRobinPartner(): string
    {
        $users = array_values(array_filter(
            Db::listActiveSalesUsers(),
            static fn ($u) => Roles::normalize($u['role'] ?? null) === 'handlowiec'
        ));
        if ($users === []) {
            throw new \RuntimeException('Brak aktywnych handlowców do round-robin');
        }
        $last = strtolower(Db::getAppMeta('round_robin_last', ''));
        $idx = 0;
        foreach ($users as $i => $u) {
            if (strtolower((string) $u['email']) === $last) {
                $idx = ($i + 1) % count($users);
                break;
            }
        }
        $email = strtolower((string) $users[$idx]['email']);
        Db::setAppMeta('round_robin_last', $email);
        return $email;
    }

    /**
     * Partner przy tworzeniu leada z panelu Programy.
     */
    public static function partnerForProgramCreate(string $pipelineSlug, string $loggedInEmail): string
    {
        $slug = trim($pipelineSlug);
        return match ($slug) {
            'czyste-powietrze' => Config::cpDefaultOwner(),
            'ai' => Config::aiDefaultOwner(),
            'energetyka' => Config::energetykaDefaultOwner(),
            'bse' => Config::bseDefaultOwner(),
            default => strtolower(trim($loggedInEmail)),
        };
    }

    /**
     * Kwalifikacja: lead ze skrzynki WWW → pipeline programu (ta sama karta, nowy tytuł/etap).
     *
     * @return array{id:int,pipeline:string,title:string,stage_id:string,href:string}
     */
    public static function convertWwwToProgram(int $dealId, string $pipelineSlug, string $byEmail): array
    {
        $pipelineSlug = trim($pipelineSlug);
        $deal = Db::getDeal($dealId);
        if (!$deal || !PublicLeadCapture::isWwwDeal($deal)) {
            throw new \RuntimeException('To nie jest lead ze skrzynki WWW');
        }
        if ($pipelineSlug === '' || $pipelineSlug === 'www' || !Pipelines::exists($pipelineSlug)) {
            throw new \InvalidArgumentException('Wybierz program docelowy');
        }
        $pipe = Pipelines::get($pipelineSlug);
        if (empty($pipe['canCreate'])) {
            throw new \InvalidArgumentException('Ten program nie przyjmuje nowych leadów');
        }

        $oldTitle = (string) ($deal['title'] ?? '');
        $oldStage = (string) ($deal['stage_id'] ?? '');
        $newTitle = (string) ($pipe['createTitle'] ?? ($pipe['titles'][0] ?? $pipe['label']));
        $newStage = self::defaultStageForPipeline($pipelineSlug);

        $fields = is_array($deal['fields'] ?? null) ? $deal['fields'] : [];
        $fields['WWW_ORIGIN_TITLE'] = $oldTitle;
        $fields['WWW_CONVERTED_AT'] = date('c');
        $fields['WWW_CONVERTED_BY'] = strtolower(trim($byEmail));
        $fields['WWW_CONVERTED_TO'] = $pipelineSlug;
        if (($fields['PUBLIC_FORM_KIND'] ?? '') === 'www') {
            $fields['PUBLIC_FORM_KIND_WAS'] = 'www';
            unset($fields['PUBLIC_FORM_KIND']);
        }

        $st = Db::pdo()->prepare(
            'UPDATE deals SET title = ?, stage_id = ?, custom_fields = ?, pesel_hash = ?, date_modify = ? WHERE id = ?'
        );
        $enc = Db::encodeDealCustomFields($fields);
        $st->execute([
            $newTitle,
            $newStage,
            $enc['json'],
            $enc['pesel_hash'],
            date('c'),
            $dealId,
        ]);
        Cache::bustDeals();

        FieldHistory::record($dealId, 'title', $oldTitle, $newTitle, $byEmail);
        FieldHistory::record($dealId, 'stage_id', $oldStage, $newStage, $byEmail);
        Db::addAudit($byEmail, 'www_convert', $dealId, 'pipeline', 'www', $pipelineSlug);

        $note = 'Kwalifikacja WWW → ' . ($pipe['label'] ?? $pipelineSlug)
            . ' (było: ' . ($oldTitle !== '' ? $oldTitle : 'WWW') . ')';
        try {
            DealTimeline::add($dealId, 'note', $byEmail, date('c'), $note);
        } catch (\Throwable) {
            /* ignore */
        }
        $user = Db::findUserByEmail($byEmail) ?: ['email' => $byEmail, 'display_name' => $byEmail];
        self::addComment($dealId, $user, $note, 0);

        $href = '/deals/' . $pipelineSlug . '?deal=' . $dealId;
        $result = [
            'id' => $dealId,
            'pipeline' => $pipelineSlug,
            'title' => $newTitle,
            'stage_id' => $newStage,
            'href' => $href,
        ];
        try {
            Webhooks::dispatch('www.converted', [
                'deal_id' => $dealId,
                'pipeline' => $pipelineSlug,
                'by' => strtolower(trim($byEmail)),
            ]);
        } catch (\Throwable) {
            /* ignore */
        }
        return $result;
    }

    /**
     * Cofnięcie kwalifikacji WWW → program (gdy zapisano metadane konwersji).
     *
     * @return array{id:int,title:string,stage_id:string,href:string}
     */
    public static function undoWwwConvert(int $dealId, string $byEmail): array
    {
        $deal = Db::getDeal($dealId);
        if (!$deal) {
            throw new \RuntimeException('Nie znaleziono leada');
        }
        $fields = is_array($deal['fields'] ?? null) ? $deal['fields'] : [];
        $convertedTo = trim((string) ($fields['WWW_CONVERTED_TO'] ?? ''));
        $originTitle = trim((string) ($fields['WWW_ORIGIN_TITLE'] ?? ''));
        if ($convertedTo === '' || $originTitle === '') {
            throw new \RuntimeException('Brak metadanych konwersji WWW — nie można cofnąć');
        }

        $oldTitle = (string) ($deal['title'] ?? '');
        $oldStage = (string) ($deal['stage_id'] ?? '');
        $newStage = self::defaultStageForPipeline('www');

        if (($fields['PUBLIC_FORM_KIND_WAS'] ?? '') === 'www') {
            $fields['PUBLIC_FORM_KIND'] = 'www';
            unset($fields['PUBLIC_FORM_KIND_WAS']);
        }
        unset(
            $fields['WWW_ORIGIN_TITLE'],
            $fields['WWW_CONVERTED_AT'],
            $fields['WWW_CONVERTED_BY'],
            $fields['WWW_CONVERTED_TO']
        );
        $fields['WWW_CONVERT_UNDONE_AT'] = date('c');
        $fields['WWW_CONVERT_UNDONE_BY'] = strtolower(trim($byEmail));

        $st = Db::pdo()->prepare(
            'UPDATE deals SET title = ?, stage_id = ?, custom_fields = ?, pesel_hash = ?, date_modify = ? WHERE id = ?'
        );
        $enc = Db::encodeDealCustomFields($fields);
        $st->execute([
            $originTitle,
            $newStage,
            $enc['json'],
            $enc['pesel_hash'],
            date('c'),
            $dealId,
        ]);
        Cache::bustDeals();

        FieldHistory::record($dealId, 'title', $oldTitle, $originTitle, $byEmail);
        FieldHistory::record($dealId, 'stage_id', $oldStage, $newStage, $byEmail);
        Db::addAudit($byEmail, 'www_convert_undo', $dealId, 'pipeline', $convertedTo, 'www');

        $note = 'Cofnięto kwalifikację WWW (było: ' . ($oldTitle !== '' ? $oldTitle : $convertedTo) . ')';
        try {
            DealTimeline::add($dealId, 'note', $byEmail, date('c'), $note);
        } catch (\Throwable) {
            /* ignore */
        }
        $user = Db::findUserByEmail($byEmail) ?: ['email' => $byEmail, 'display_name' => $byEmail];
        self::addComment($dealId, $user, $note, 0);

        return [
            'id' => $dealId,
            'title' => $originTitle,
            'stage_id' => $newStage,
            'href' => Pipelines::dealAppHref($originTitle, $dealId, null),
        ];
    }
}
