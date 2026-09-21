<?php
declare(strict_types=1);

namespace Crm;

final class DealTasks
{
    /** @return list<array<string,mixed>> */
    public static function forDeal(int $dealId): array
    {
        $st = Db::pdo()->prepare('SELECT * FROM deal_tasks WHERE deal_id = ? ORDER BY CASE status WHEN \'open\' THEN 0 ELSE 1 END, due_at IS NULL, due_at, id DESC');
        $st->execute([$dealId]);
        return $st->fetchAll() ?: [];
    }

    /** @return list<array<string,mixed>> */
    public static function upcomingForUser(string $email, bool $seeAll, int $limit = 30): array
    {
        if ($seeAll) {
            $st = Db::pdo()->prepare(
                "SELECT t.*, d.title AS deal_title FROM deal_tasks t
                 LEFT JOIN deals d ON d.id = t.deal_id
                 WHERE t.status = 'open'
                 ORDER BY t.due_at IS NULL, t.due_at LIMIT ?"
            );
            $st->bindValue(1, $limit, \PDO::PARAM_INT);
            $st->execute();
        } else {
            $st = Db::pdo()->prepare(
                "SELECT t.*, d.title AS deal_title FROM deal_tasks t
                 INNER JOIN deals d ON d.id = t.deal_id
                 WHERE t.status = 'open' AND lower(d.partner_email) = lower(?)
                 ORDER BY t.due_at IS NULL, t.due_at LIMIT ?"
            );
            $st->bindValue(1, $email);
            $st->bindValue(2, $limit, \PDO::PARAM_INT);
            $st->execute();
        }
        return $st->fetchAll() ?: [];
    }

    public static function create(int $dealId, string $title, ?string $dueAt, string $by, ?string $assigned = null): int
    {
        $title = trim($title);
        if ($title === '') {
            throw new \InvalidArgumentException('Tytuł zadania jest wymagany');
        }
        $dueNorm = self::normalizeDueAt($dueAt);
        $assignedNorm = null;
        if ($assigned !== null && trim($assigned) !== '') {
            $assignedNorm = Security::sanitizeEmail($assigned);
            if ($assignedNorm === '' || !filter_var($assignedNorm, FILTER_VALIDATE_EMAIL)) {
                throw new \InvalidArgumentException('Nieprawidłowy e-mail osoby przypisanej');
            }
            $assignee = Db::findUserByEmail($assignedNorm);
            if (!$assignee || (int) ($assignee['is_active'] ?? 1) !== 1) {
                throw new \InvalidArgumentException('Przypisanie: użytkownik nie istnieje lub jest nieaktywny');
            }
        }
        $now = date('c');
        $st = Db::pdo()->prepare(
            'INSERT INTO deal_tasks (deal_id, title, due_at, status, assigned_email, created_by, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?)'
        );
        $st->execute([
            $dealId,
            mb_substr($title, 0, 200),
            $dueNorm,
            'open',
            $assignedNorm,
            strtolower(trim($by)),
            $now,
            $now,
        ]);
        return (int) Db::pdo()->lastInsertId();
    }

    /** Normalizuje due_at do ISO-8601 albo null (odrzuca śmieci). */
    public static function normalizeDueAt(?string $dueAt): ?string
    {
        $dueAt = trim((string) $dueAt);
        if ($dueAt === '') {
            return null;
        }
        if (strlen($dueAt) > 40) {
            throw new \InvalidArgumentException('Nieprawidłowa data terminu');
        }
        // datetime-local: 2026-08-24T15:00 or with seconds / Z / offset
        if (!preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2})?)?/', $dueAt)) {
            throw new \InvalidArgumentException('Nieprawidłowy format terminu');
        }
        $ts = strtotime($dueAt);
        if ($ts === false) {
            throw new \InvalidArgumentException('Nieprawidłowa data terminu');
        }
        return date('c', $ts);
    }

    /** @return list<array<string,mixed>> */
    public static function inRangeForUser(string $email, bool $seeAll, string $from, string $to, int $limit = 500): array
    {
        $from = trim($from);
        $to = trim($to);
        if ($from === '' || $to === '') {
            return self::upcomingForUser($email, $seeAll, min(100, $limit));
        }
        try {
            $fromNorm = self::normalizeDueAt($from) ?? $from;
            $toNorm = self::normalizeDueAt($to) ?? $to;
        } catch (\InvalidArgumentException) {
            return self::upcomingForUser($email, $seeAll, min(100, $limit));
        }
        if ($seeAll) {
            $st = Db::pdo()->prepare(
                "SELECT t.*, d.title AS deal_title, d.stage_id AS deal_stage, c.name AS contact_name
                 FROM deal_tasks t
                 LEFT JOIN deals d ON d.id = t.deal_id
                 LEFT JOIN contacts c ON c.id = d.contact_id
                 WHERE t.due_at IS NOT NULL AND t.due_at >= ? AND t.due_at <= ?
                 ORDER BY t.due_at, t.id
                 LIMIT ?"
            );
            $st->bindValue(1, $fromNorm);
            $st->bindValue(2, $toNorm);
            $st->bindValue(3, $limit, \PDO::PARAM_INT);
            $st->execute();
        } else {
            $st = Db::pdo()->prepare(
                "SELECT t.*, d.title AS deal_title, d.stage_id AS deal_stage, c.name AS contact_name
                 FROM deal_tasks t
                 INNER JOIN deals d ON d.id = t.deal_id
                 LEFT JOIN contacts c ON c.id = d.contact_id
                 WHERE lower(d.partner_email) = lower(?)
                   AND t.due_at IS NOT NULL AND t.due_at >= ? AND t.due_at <= ?
                 ORDER BY t.due_at, t.id
                 LIMIT ?"
            );
            $st->bindValue(1, $email);
            $st->bindValue(2, $fromNorm);
            $st->bindValue(3, $toNorm);
            $st->bindValue(4, $limit, \PDO::PARAM_INT);
            $st->execute();
        }
        return $st->fetchAll() ?: [];
    }

    /**
     * Zadania + next_contact_at jako pozycje kalendarza.
     *
     * @return list<array<string,mixed>>
     */
    public static function calendarForUser(string $email, bool $seeAll, string $from, string $to, int $limit = 500): array
    {
        $tasks = self::inRangeForUser($email, $seeAll, $from, $to, $limit);
        $out = [];
        foreach ($tasks as $t) {
            $dealId = (int) ($t['deal_id'] ?? 0);
            $t['kind'] = 'task';
            $t['contact_name'] = trim((string) ($t['contact_name'] ?? ''));
            $t['client_label'] = self::calendarClientLabel($t['contact_name'], (string) ($t['deal_title'] ?? ''), $dealId);
            if ($dealId > 0) {
                $t['href'] = Pipelines::dealAppHref(
                    (string) ($t['deal_title'] ?? ''),
                    $dealId,
                    null
                );
            }
            $out[] = $t;
        }
        try {
            foreach (Db::listNextContactsInRange($email, $seeAll, $from, $to, $limit) as $d) {
                $did = (int) ($d['id'] ?? 0);
                if ($did <= 0) {
                    continue;
                }
                $contactName = trim((string) ($d['contact_name'] ?? ''));
                $out[] = [
                    'id' => - $did,
                    'kind' => 'next_contact',
                    'deal_id' => $did,
                    'title' => 'Kontakt',
                    'due_at' => $d['next_contact_at'] ?? null,
                    'status' => 'open',
                    'deal_title' => (string) ($d['title'] ?? ''),
                    'contact_name' => $contactName,
                    'client_label' => self::calendarClientLabel($contactName, (string) ($d['title'] ?? ''), $did),
                    'deal_stage' => $d['stage_id'] ?? null,
                    'href' => Pipelines::dealAppHref(
                        (string) ($d['title'] ?? ''),
                        $did,
                        isset($d['partner_email']) ? (string) $d['partner_email'] : null
                    ),
                ];
            }
        } catch (\Throwable) {
            /* ignore */
        }
        usort($out, static function (array $a, array $b): int {
            return strcmp((string) ($a['due_at'] ?? ''), (string) ($b['due_at'] ?? ''));
        });
        return array_slice($out, 0, $limit);
    }

    private static function calendarClientLabel(string $contactName, string $dealTitle, int $dealId): string
    {
        if ($contactName !== '') {
            return $contactName;
        }
        $title = trim($dealTitle);
        if ($title !== '' && !preg_match('/^(Wypełniony formularz|WWW ·)/iu', $title)) {
            return $title;
        }
        return $dealId > 0 ? ('Lead #' . $dealId) : 'Lead';
    }

    public static function setStatus(int $id, string $status): void
    {
        $status = $status === 'done' ? 'done' : 'open';
        $st = Db::pdo()->prepare('UPDATE deal_tasks SET status = ?, updated_at = ? WHERE id = ?');
        $st->execute([$status, date('c'), $id]);
    }

    public static function delete(int $id): void
    {
        Db::pdo()->prepare('DELETE FROM deal_tasks WHERE id = ?')->execute([$id]);
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        $st = Db::pdo()->prepare('SELECT * FROM deal_tasks WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        return $row ?: null;
    }
}
