<?php
declare(strict_types=1);

namespace Crm;

final class ContactMerge
{
    public static function mergeContacts(int $keepId, int $dropId, string $by): void
    {
        if ($keepId <= 0 || $dropId <= 0 || $keepId === $dropId) {
            throw new \InvalidArgumentException('Wskaż dwa różne kontakty');
        }
        $keep = Db::getContact($keepId);
        $drop = Db::getContact($dropId);
        if (!$keep || !$drop) {
            throw new \RuntimeException('Kontakt nie istnieje');
        }
        $name = trim((string) ($keep['name'] ?? '')) ?: trim((string) ($drop['name'] ?? ''));
        $phone = trim((string) ($keep['phone'] ?? '')) ?: trim((string) ($drop['phone'] ?? ''));
        $email = trim((string) ($keep['email'] ?? '')) ?: trim((string) ($drop['email'] ?? ''));
        $st = Db::pdo()->prepare('UPDATE contacts SET name = ?, phone = ?, email = ? WHERE id = ?');
        $st->execute([$name ?: null, $phone ?: null, $email ?: null, $keepId]);
        Db::pdo()->prepare('UPDATE deals SET contact_id = ? WHERE contact_id = ?')->execute([$keepId, $dropId]);
        Db::pdo()->prepare('DELETE FROM contacts WHERE id = ?')->execute([$dropId]);
        Db::addAudit($by, 'contact_merge', null, 'contact', (string) $dropId, 'kept:' . $keepId);
        Cache::bustDeals();
    }

    public static function mergeDeals(int $keepId, int $dropId, string $by): void
    {
        if ($keepId <= 0 || $dropId <= 0 || $keepId === $dropId) {
            throw new \InvalidArgumentException('Wskaż dwa różne leady');
        }
        $keep = Db::getDeal($keepId);
        $drop = Db::getDeal($dropId);
        if (!$keep || !$drop) {
            throw new \RuntimeException('Lead nie istnieje');
        }
        $keepFields = is_array($keep['fields'] ?? null) ? $keep['fields'] : [];
        $dropFields = is_array($drop['fields'] ?? null) ? $drop['fields'] : [];
        $merged = array_merge($dropFields, $keepFields);
        $enc = Db::encodeDealCustomFields($merged);
        $st = Db::pdo()->prepare('UPDATE deals SET custom_fields = ?, pesel_hash = ?, date_modify = ? WHERE id = ?');
        $st->execute([$enc['json'], $enc['pesel_hash'], date('c'), $keepId]);
        Db::pdo()->prepare('UPDATE deal_comments SET deal_id = ? WHERE deal_id = ?')->execute([$keepId, $dropId]);
        Db::pdo()->prepare('UPDATE deal_files SET deal_id = ? WHERE deal_id = ?')->execute([$keepId, $dropId]);
        Db::pdo()->prepare('UPDATE deal_tasks SET deal_id = ? WHERE deal_id = ?')->execute([$keepId, $dropId]);
        DealLifecycle::delete($dropId, $by);
        Db::addAudit($by, 'deal_merge', $keepId, 'deal', (string) $dropId, 'merged');
    }
}
