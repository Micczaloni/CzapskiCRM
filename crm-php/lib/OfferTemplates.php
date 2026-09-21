<?php
declare(strict_types=1);

namespace Crm;

final class OfferTemplates
{
    /** @return list<array<string,mixed>> */
    public static function all(): array
    {
        return Db::pdo()->query('SELECT * FROM offer_templates ORDER BY id DESC')->fetchAll() ?: [];
    }

    public static function get(int $id): ?array
    {
        $st = Db::pdo()->prepare('SELECT * FROM offer_templates WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch();
        return $row ?: null;
    }

    public static function save(
        string $name,
        array $fieldKeys,
        string $body,
        string $price,
        string $power,
        string $terms,
        string $by,
        ?int $id = null
    ): int {
        $name = trim($name);
        if ($name === '') {
            throw new \InvalidArgumentException('Nazwa wymagana');
        }
        $now = date('c');
        $json = json_encode(array_values($fieldKeys), JSON_UNESCAPED_UNICODE) ?: '[]';
        // body_html trzymamy jako tekst (bez raw HTML) — PDF/SimplePdf i tak escapuje
        $body = trim(strip_tags($body));
        $price = trim(strip_tags($price));
        $power = trim(strip_tags($power));
        $terms = trim(strip_tags($terms));
        if ($id) {
            $st = Db::pdo()->prepare(
                'UPDATE offer_templates SET name=?, field_keys_json=?, body_html=?, price_note=?, power_note=?, terms_note=?, updated_at=? WHERE id=?'
            );
            $st->execute([$name, $json, $body, $price, $power, $terms, $now, $id]);
            return $id;
        }
        $st = Db::pdo()->prepare(
            'INSERT INTO offer_templates (name, field_keys_json, body_html, price_note, power_note, terms_note, created_by, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?)'
        );
        $st->execute([$name, $json, $body, $price, $power, $terms, strtolower($by), $now, $now]);
        return (int) Db::pdo()->lastInsertId();
    }

    public static function delete(int $id): void
    {
        Db::pdo()->prepare('DELETE FROM offer_templates WHERE id = ?')->execute([$id]);
    }
}
