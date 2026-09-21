<?php
declare(strict_types=1);

namespace Crm;

final class Bitrix
{
    private static float $lastAt = 0;

    private static function restUrl(string $token, string $method): string
    {
        return Config::bitrixDomain() . '/rest/' . Config::bitrixUser() . '/' . $token . '/' . $method;
    }

    /** @param array<string,mixed> $body */
    public static function post(string $token, string $method, array $body = []): array
    {
        if (Config::standalone()) {
            throw new \RuntimeException('Bitrix API wyłączone — CRM działa w trybie standalone');
        }
        self::throttle();
        $ch = curl_init(self::restUrl($token, $method));
        if ($ch === false) {
            throw new \RuntimeException('curl_init failed');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 30,
        ]);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            Db::logBitrixError('error', $err ?: 'curl failed', $method);
            throw new \RuntimeException($err ?: 'Bitrix request failed');
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new \RuntimeException('Invalid Bitrix JSON');
        }
        if (!empty($data['error'])) {
            $msg = trim(($data['error'] ?? '') . ': ' . ($data['error_description'] ?? ''));
            Db::logBitrixError('error', $msg, $method);
            if (stripos($msg, 'QUERY_LIMIT') !== false) {
                // Adaptacyjny backoff: 1.2s → 2.4s → 3.6s (mniej spamów przy dużej bazie)
                static $limitHits = 0;
                $limitHits++;
                usleep(min(4_000_000, 1_200_000 * $limitHits));
                return self::post($token, $method, $body);
            }
            throw new \RuntimeException($msg);
        }
        return $data;
    }

    private static function throttle(): void
    {
        // Domyślnie ~2 req/s; przy QUERY_LIMIT jest backoff w post()
        $gapMs = (int) Config::get('BITRIX_THROTTLE_MS', '450');
        $gapMs = max(200, min(2000, $gapMs));
        $wait = (int) max(0, $gapMs - ((microtime(true) * 1000) - self::$lastAt));
        if ($wait > 0) {
            usleep($wait * 1000);
        }
        self::$lastAt = microtime(true) * 1000;
    }

    /** Lżejszy select do list/sync - pełne UF dociągamy przy otwarciu deala. */
    public static function selectFieldsLight(): array
    {
        return array_values(array_unique([
            'ID', 'TITLE', 'STAGE_ID', 'OPPORTUNITY', 'CURRENCY_ID', 'CONTACT_ID', 'ASSIGNED_BY_ID',
            'DATE_CREATE', 'DATE_MODIFY', Config::partnerEmailField(),
            // kluczowe UF Czyste Powietrze (checklist + ankieta) - bez pełnej listy rzadkich pól
            'UF_CRM_1764064122',
            'UF_CRM_1738748190', 'UF_CRM_1764081777',
            'UF_CRM_1738670070', 'UF_CRM_1738670082', 'UF_CRM_1738670090', 'UF_CRM_1738670095',
        ]));
    }

    /** @return list<string> */
    public static function selectFields(): array
    {
        return array_values(array_unique(array_merge(self::selectFieldsLight(), Checklist::allFieldIds())));
    }

    /**
     * Sync stronami Bitrix.
     * $since = null → seed (wszystkie deale); string → tylko >DATE_MODIFY.
     * @return array{total:int,errors:list<string>,pages:int,done:bool,next_start:int}
     */
    public static function syncDealsPage(?string $since, int $start = 0, int $maxPages = 2): array
    {
        $key = Config::bitrixKeys()['deals'];
        if ($key === '') {
            throw new \RuntimeException('Missing BITRIX_API_KEY_DEALS');
        }
        $total = 0;
        $errors = [];
        $pages = 0;
        $done = false;
        $cursor = max(0, $start);
        $filter = $since !== null && $since !== '' ? ['>DATE_MODIFY' => $since] : [];
        $pdo = Db::pdo();
        while ($pages < $maxPages) {
            try {
                $data = self::post($key, 'crm.deal.list.json', [
                    'start' => $cursor,
                    'filter' => $filter,
                    'select' => self::selectFieldsLight(),
                    'order' => ['DATE_MODIFY' => 'ASC'],
                ]);
            } catch (\Throwable $e) {
                $errors[] = $e->getMessage();
                break;
            }
            $batch = $data['result'] ?? [];
            if (!is_array($batch) || $batch === []) {
                $done = true;
                break;
            }
            $pdo->beginTransaction();
            try {
                foreach ($batch as $deal) {
                    if (is_array($deal)) {
                        Db::upsertDeal($deal);
                        $total++;
                    }
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errors[] = $e->getMessage();
                break;
            }
            $pages++;
            if (isset($data['next']) && is_numeric($data['next'])) {
                $cursor = (int) $data['next'];
                if ($cursor > 12000) {
                    $done = true;
                    break;
                }
                continue;
            }
            // Brak `next` = koniec listy Bitrix
            $done = true;
            break;
        }
        return [
            'total' => $total,
            'errors' => $errors,
            'pages' => $pages,
            'done' => $done,
            'next_start' => $cursor,
        ];
    }

    /** @deprecated use syncDealsPage */
    public static function syncDealsModifiedSince(string $since, int $start = 0, int $maxPages = 3): array
    {
        return self::syncDealsPage($since, $start, $maxPages);
    }

    /** @return array{total:int,errors:list<string>} */
    public static function syncDealsByTitle(string $title, ?string $since = null): array
    {
        $key = Config::bitrixKeys()['deals'];
        if ($key === '') {
            throw new \RuntimeException('Missing BITRIX_API_KEY_DEALS');
        }
        $start = 0;
        $total = 0;
        $errors = [];
        while (true) {
            $filter = ['TITLE' => $title];
            if ($since) {
                $filter['>DATE_MODIFY'] = $since;
            }
            try {
                $data = self::post($key, 'crm.deal.list.json', [
                    'start' => $start,
                    'filter' => $filter,
                    'select' => self::selectFieldsLight(),
                    'order' => ['DATE_MODIFY' => 'DESC'],
                ]);
            } catch (\Throwable $e) {
                $errors[] = $title . ': ' . $e->getMessage();
                break;
            }
            $batch = $data['result'] ?? [];
            if (!is_array($batch)) {
                break;
            }
            foreach ($batch as $deal) {
                if (is_array($deal)) {
                    Db::upsertDeal($deal);
                    $total++;
                }
            }
            if (count($batch) < 50) {
                break;
            }
            $start += 50;
            if ($start > 5000) {
                break;
            }
        }
        return ['total' => $total, 'errors' => $errors];
    }

    /** @param list<string> $titles */
    public static function syncDealsByTitles(array $titles, ?string $since = null): array
    {
        $total = 0;
        $errors = [];
        foreach ($titles as $title) {
            $r = self::syncDealsByTitle($title, $since);
            $total += $r['total'];
            $errors = array_merge($errors, $r['errors']);
        }
        return ['total' => $total, 'errors' => $errors];
    }

    /** @param array<string,mixed> $fields */
    public static function updateDealFields(int $dealId, array $fields): array
    {
        $key = Config::bitrixKeys()['update'] ?: Config::bitrixKeys()['deals'];
        if ($key === '') {
            throw new \RuntimeException('Missing BITRIX_API_KEY_UPDATE');
        }
        return self::post($key, 'crm.deal.update.json', [
            'id' => $dealId,
            'fields' => $fields,
        ]);
    }

    public static function getDealRemote(int $dealId): ?array
    {
        $key = Config::bitrixKeys()['deals'];
        if ($key === '') {
            return null;
        }
        $data = self::post($key, 'crm.deal.get.json', ['id' => $dealId]);
        $result = $data['result'] ?? null;
        return is_array($result) ? $result : null;
    }

    /** @return list<array<string,mixed>> */
    public static function listDealComments(int $dealId): array
    {
        $key = Config::bitrixKeys()['comments'] ?: Config::bitrixKeys()['deals'];
        if ($key === '') {
            return [];
        }
        $data = self::post($key, 'crm.timeline.comment.list.json', [
            'filter' => [
                'ENTITY_ID' => $dealId,
                'ENTITY_TYPE' => 'deal',
            ],
            'order' => ['ID' => 'DESC'],
        ]);
        $result = $data['result'] ?? [];
        return is_array($result) ? $result : [];
    }

    /** @param list<array<string,mixed>> $rows @return list<array<string,mixed>> */
    public static function mapDealComments(array $rows): array
    {
        $out = [];
        foreach ($rows as $c) {
            if (!isset($c['ID'])) {
                continue;
            }
            $text = (string) ($c['COMMENT'] ?? '');
            $created = isset($c['CREATED']) ? (string) $c['CREATED'] : null;
            $out[] = [
                'id' => (int) $c['ID'],
                'date' => self::formatPlDate($created),
                'created' => $created,
                'text' => $text,
                'fromSales' => (bool) preg_match('/^HANDLOWIEC:\s*/i', $text),
                'authorName' => isset($c['AUTHOR_NAME']) ? (string) $c['AUTHOR_NAME'] : null,
                'authorId' => isset($c['AUTHOR_ID']) ? (int) $c['AUTHOR_ID'] : null,
            ];
        }
        return $out;
    }

    private static function formatPlDate(?string $iso): string
    {
        if ($iso === null || $iso === '') {
            return '';
        }
        $ts = strtotime($iso);
        return $ts !== false ? date('d.m.Y H:i', $ts) : $iso;
    }

    /** @param array{name?:string,phone?:string|null,email?:string|null} $fields */
    public static function updateContactFields(int $contactId, array $fields): ?array
    {
        $key = Config::bitrixKeys()['contacts'] ?: Config::bitrixKeys()['update'] ?: Config::bitrixKeys()['deals'];
        if ($key === '') {
            throw new \RuntimeException('Missing BITRIX_API_KEY_CONTACTS');
        }
        $payload = [];
        if (array_key_exists('name', $fields) && $fields['name'] !== null) {
            $parts = preg_split('/\s+/', trim((string) $fields['name'])) ?: [];
            $payload['NAME'] = $parts[0] ?? trim((string) $fields['name']);
            $payload['LAST_NAME'] = count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : '';
        }
        if (array_key_exists('phone', $fields)) {
            $payload['PHONE'] = [['VALUE' => (string) ($fields['phone'] ?? ''), 'VALUE_TYPE' => 'WORK']];
        }
        if (array_key_exists('email', $fields)) {
            $payload['EMAIL'] = [['VALUE' => (string) ($fields['email'] ?? ''), 'VALUE_TYPE' => 'WORK']];
        }
        if ($payload === []) {
            return null;
        }
        return self::post($key, 'crm.contact.update.json', ['id' => $contactId, 'fields' => $payload]);
    }

    /** @param array<string,mixed> $fields */
    public static function addDeal(array $fields): int
    {
        $key = Config::bitrixKeys()['update'] ?: Config::bitrixKeys()['deals'];
        if ($key === '') {
            throw new \RuntimeException('Missing BITRIX_API_KEY_UPDATE / DEALS');
        }
        $data = self::post($key, 'crm.deal.add.json', ['fields' => $fields]);
        $id = (int) ($data['result'] ?? 0);
        if ($id <= 0) {
            throw new \RuntimeException('Bitrix nie zwrócił ID deala');
        }
        return $id;
    }

    public static function getDeal(int $dealId): ?array
    {
        $key = Config::bitrixKeys()['deals'];
        if ($key === '') {
            throw new \RuntimeException('Missing BITRIX_API_KEY_DEALS');
        }
        $data = self::post($key, 'crm.deal.get.json', ['id' => $dealId]);
        $result = $data['result'] ?? null;
        return is_array($result) ? $result : null;
    }

    public static function addDealComment(int $dealId, string $text): array
    {
        $key = Config::bitrixKeys()['comments'] ?: Config::bitrixKeys()['deals'];
        if ($key === '') {
            throw new \RuntimeException('Missing BITRIX_API_KEY_COMMENTS');
        }
        return self::post($key, 'crm.timeline.comment.add.json', [
            'fields' => [
                'ENTITY_ID' => $dealId,
                'ENTITY_TYPE' => 'deal',
                'COMMENT' => $text,
            ],
        ]);
    }
}
