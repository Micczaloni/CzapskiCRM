<?php
declare(strict_types=1);

namespace Crm;

final class FieldHistory
{
    public static function record(int $dealId, string $fieldId, ?string $old, ?string $new, string $by): void
    {
        if ((string) $old === (string) $new) {
            return;
        }
        $st = Db::pdo()->prepare(
            'INSERT INTO field_history (deal_id, field_id, old_value, new_value, changed_by, created_at) VALUES (?,?,?,?,?,?)'
        );
        $st->execute([
            $dealId,
            mb_substr($fieldId, 0, 120),
            $old !== null ? mb_substr($old, 0, 2000) : null,
            $new !== null ? mb_substr($new, 0, 2000) : null,
            strtolower(trim($by)),
            date('c'),
        ]);
    }

    /**
     * @param array<string,mixed> $before
     * @param array<string,mixed> $changes
     */
    public static function recordScalarChanges(int $dealId, array $before, array $changes, string $by): void
    {
        foreach ($changes as $key => $new) {
            self::record(
                $dealId,
                (string) $key,
                self::scalarString($before[$key] ?? null),
                self::scalarString($new),
                $by
            );
        }
    }

    private static function scalarString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $s = trim((string) $value);
        return $s === '' ? null : $s;
    }

    /** @return list<array<string,mixed>> */
    public static function forDeal(int $dealId, int $limit = 80): array
    {
        $st = Db::pdo()->prepare('SELECT * FROM field_history WHERE deal_id = ? ORDER BY id DESC LIMIT ?');
        $st->bindValue(1, $dealId, \PDO::PARAM_INT);
        $st->bindValue(2, max(1, min(300, $limit)), \PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll() ?: [];
    }

    /** @return list<array<string,mixed>> */
    public static function forDealUi(int $dealId, ?array $deal = null): array
    {
        $deal ??= Db::getDeal($dealId);
        $pipeline = $deal ? (Pipelines::slugForTitle($deal['title'] ?? null) ?? '') : '';
        $schemaMap = [];
        foreach (Db::listFieldSchema() as $row) {
            $schemaMap[(string) ($row['field_id'] ?? '')] = $row;
        }
        $out = [];
        foreach (self::forDeal($dealId) as $row) {
            $fieldId = (string) ($row['field_id'] ?? '');
            $oldRaw = array_key_exists('old_value', $row) && $row['old_value'] !== null ? (string) $row['old_value'] : null;
            $newRaw = array_key_exists('new_value', $row) && $row['new_value'] !== null ? (string) $row['new_value'] : null;
            $out[] = [
                'field_id' => $fieldId,
                'field_label' => DealFields::historyFieldLabel($fieldId, $schemaMap),
                'old_value' => $oldRaw,
                'new_value' => $newRaw,
                'old_display' => DealFields::historyValueDisplay($fieldId, $oldRaw, $pipeline, $schemaMap),
                'new_display' => DealFields::historyValueDisplay($fieldId, $newRaw, $pipeline, $schemaMap),
                'changed_by' => $row['changed_by'] ?? null,
                'created_at' => $row['created_at'] ?? null,
            ];
        }
        return $out;
    }
}
