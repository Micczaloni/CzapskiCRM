<?php
declare(strict_types=1);

namespace Crm;

/** Dziennik aktywności na leadzie (telefon, e-mail, spotkanie) — zamiennik Bitrix „Sprawy”. */
final class DealTimeline
{
    private const KINDS = ['call', 'email', 'meeting', 'note'];

    /** @return list<array<string,mixed>> */
    public static function forDeal(int $dealId): array
    {
        $st = Db::pdo()->prepare(
            'SELECT * FROM deal_timeline WHERE deal_id = ? ORDER BY happened_at DESC, id DESC'
        );
        $st->execute([$dealId]);
        $out = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $out[] = self::map($row);
        }
        return $out;
    }

    /**
     * @return array<string,mixed>
     */
    public static function add(
        int $dealId,
        string $kind,
        string $by,
        ?string $happenedAt = null,
        string $note = '',
        ?int $durationMin = null
    ): array {
        $kind = strtolower(trim($kind));
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Nieznany typ aktywności');
        }
        $at = trim((string) $happenedAt);
        if ($at === '') {
            $at = date('c');
        } elseif (strtotime($at) === false) {
            throw new \InvalidArgumentException('Nieprawidłowa data aktywności');
        }
        $note = mb_substr(trim($note), 0, 2000);
        $now = date('c');
        $st = Db::pdo()->prepare(
            'INSERT INTO deal_timeline (deal_id, kind, happened_at, duration_min, note, created_by, created_at)
             VALUES (?,?,?,?,?,?,?)'
        );
        $st->execute([
            $dealId,
            $kind,
            $at,
            $durationMin !== null && $durationMin > 0 ? $durationMin : null,
            $note !== '' ? $note : null,
            strtolower(trim($by)),
            $now,
        ]);
        $id = (int) Db::pdo()->lastInsertId();
        Db::touchDealModified($dealId);
        $row = self::find($id);
        return $row ?? ['id' => $id, 'deal_id' => $dealId, 'kind' => $kind];
    }

    public static function delete(int $id, int $dealId): void
    {
        $st = Db::pdo()->prepare('DELETE FROM deal_timeline WHERE id = ? AND deal_id = ?');
        $st->execute([$id, $dealId]);
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id, ?int $dealId = null): ?array
    {
        if ($dealId !== null && $dealId > 0) {
            $st = Db::pdo()->prepare('SELECT * FROM deal_timeline WHERE id = ? AND deal_id = ?');
            $st->execute([$id, $dealId]);
        } else {
            $st = Db::pdo()->prepare('SELECT * FROM deal_timeline WHERE id = ?');
            $st->execute([$id]);
        }
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        return $row ? self::map($row) : null;
    }

    /** Usuwa wpis tylko gdy należy do leada; zwraca usunięty wiersz albo null. */
    public static function deleteOwned(int $id, int $dealId): ?array
    {
        $item = self::find($id, $dealId);
        if (!$item) {
            return null;
        }
        self::delete($id, $dealId);
        return $item;
    }

    public static function kindLabel(string $kind): string
    {
        return match ($kind) {
            'call' => 'Telefon',
            'email' => 'E-mail',
            'meeting' => 'Spotkanie',
            default => 'Notatka',
        };
    }

    /** @param array<string,mixed> $row */
    private static function map(array $row): array
    {
        $kind = (string) ($row['kind'] ?? 'note');
        return [
            'id' => (int) ($row['id'] ?? 0),
            'deal_id' => (int) ($row['deal_id'] ?? 0),
            'kind' => $kind,
            'kind_label' => self::kindLabel($kind),
            'happened_at' => (string) ($row['happened_at'] ?? ''),
            'duration_min' => isset($row['duration_min']) ? (int) $row['duration_min'] : null,
            'note' => (string) ($row['note'] ?? ''),
            'created_by' => (string) ($row['created_by'] ?? ''),
            'created_at' => (string) ($row['created_at'] ?? ''),
        ];
    }
}
