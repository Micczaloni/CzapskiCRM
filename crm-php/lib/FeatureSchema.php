<?php
declare(strict_types=1);

namespace Crm;

/** Rozszerzony schemat Fazy „wszystkie funkcje”. */
final class FeatureSchema
{
    public static function migrate(): void
    {
        $pdo = Db::pdo();
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS deal_tasks (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  deal_id INTEGER NOT NULL,
  title TEXT NOT NULL,
  due_at TEXT,
  status TEXT NOT NULL DEFAULT 'open',
  assigned_email TEXT,
  created_by TEXT,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_deal_tasks_deal ON deal_tasks(deal_id);
CREATE INDEX IF NOT EXISTS idx_deal_tasks_due ON deal_tasks(due_at);

CREATE TABLE IF NOT EXISTS offer_templates (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT NOT NULL,
  field_keys_json TEXT NOT NULL DEFAULT '[]',
  body_html TEXT NOT NULL DEFAULT '',
  price_note TEXT,
  power_note TEXT,
  terms_note TEXT,
  created_by TEXT,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS email_templates (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT NOT NULL,
  subject TEXT NOT NULL,
  body TEXT NOT NULL,
  created_by TEXT,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS mail_messages (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  deal_id INTEGER,
  direction TEXT NOT NULL,
  from_addr TEXT,
  to_addr TEXT,
  subject TEXT,
  body TEXT,
  message_id TEXT,
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_mail_messages_deal ON mail_messages(deal_id);

CREATE TABLE IF NOT EXISTS field_history (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  deal_id INTEGER NOT NULL,
  field_id TEXT NOT NULL,
  old_value TEXT,
  new_value TEXT,
  changed_by TEXT,
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_field_history_deal ON field_history(deal_id);

CREATE TABLE IF NOT EXISTS sla_reminders_sent (
  deal_id INTEGER NOT NULL,
  kind TEXT NOT NULL,
  sent_at TEXT NOT NULL,
  PRIMARY KEY (deal_id, kind)
);

CREATE TABLE IF NOT EXISTS deal_timeline (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  deal_id INTEGER NOT NULL,
  kind TEXT NOT NULL,
  happened_at TEXT NOT NULL,
  duration_min INTEGER,
  note TEXT,
  created_by TEXT,
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_deal_timeline_deal ON deal_timeline(deal_id);

CREATE TABLE IF NOT EXISTS tenants (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  slug TEXT NOT NULL UNIQUE,
  name TEXT NOT NULL,
  created_at TEXT NOT NULL
);
SQL);
        Webhooks::migrate();
        Db::ensureColumnPublic('deals', 'tenant_id', 'INTEGER');
        Db::ensureColumnPublic('deals', 'anonymized', 'INTEGER NOT NULL DEFAULT 0');
        Db::ensureColumnPublic('deals', 'offer_price', 'TEXT');
        Db::ensureColumnPublic('deals', 'offer_power', 'TEXT');
        Db::ensureColumnPublic('deals', 'offer_terms', 'TEXT');
        Db::ensureColumnPublic('deals', 'next_contact_at', 'TEXT');
        Db::ensureColumnPublic('deals', 'lose_reason', 'TEXT');
        Db::ensureColumnPublic('deals', 'www_claim_by', 'TEXT');
        Db::ensureColumnPublic('deals', 'www_claim_at', 'TEXT');
        Db::ensureColumnPublic('deals', 'pesel_hash', 'TEXT');
        Db::ensureColumnPublic('users', 'tenant_id', 'INTEGER');
        Db::ensureColumnPublic('contacts', 'lat', 'REAL');
        Db::ensureColumnPublic('contacts', 'lng', 'REAL');
        try {
            Db::pdo()->exec('CREATE INDEX IF NOT EXISTS idx_deals_pesel_hash ON deals(pesel_hash)');
        } catch (\Throwable) {
            /* ignore */
        }
        WwwSources::migrate();
        try {
            self::scrubDealCommentPiiOnce();
        } catch (\Throwable $e) {
            // Nie wolno blokować bootu CRM — scrub jest best-effort.
            try {
                \crm_log_exception($e, 'scrub-deal-comments-pii');
            } catch (\Throwable) {
                /* ignore */
            }
        }
        try {
            self::sealSensitiveCustomFieldsOnce();
        } catch (\Throwable $e) {
            try {
                \crm_log_exception($e, 'seal-sensitive-custom-fields');
            } catch (\Throwable) {
                /* ignore */
            }
        }
    }

    /**
     * Jednorazowo usuwa linie Email/Telefon z COMMENTS w custom_fields
     * (duplikaty plaintext przy DATA_AT_REST na contacts).
     */
    private static function scrubDealCommentPiiOnce(): void
    {
        if (Db::getAppMeta('scrub_deal_comments_pii_v1', '') === '1') {
            return;
        }
        // Jeśli poprzedni przebieg padł w trakcie ('running') — nie blokuj bootu; dokończ bezpiecznie w batchach.
        if (Db::getAppMeta('scrub_deal_comments_pii_v1', '') !== 'running') {
            Db::setAppMeta('scrub_deal_comments_pii_v1', 'running');
        }
        $pdo = Db::pdo();
        $upd = $pdo->prepare('UPDATE deals SET custom_fields = ? WHERE id = ?');
        $lastId = 0;
        $batch = 100;
        while (true) {
            $st = $pdo->prepare(
                'SELECT id, custom_fields FROM deals
                 WHERE id > ? AND custom_fields IS NOT NULL AND custom_fields != \'\'
                 ORDER BY id ASC LIMIT ' . (int) $batch
            );
            $st->execute([$lastId]);
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            if ($rows === []) {
                break;
            }
            foreach ($rows as $row) {
                $lastId = (int) ($row['id'] ?? 0);
                $raw = (string) ($row['custom_fields'] ?? '');
                $fields = json_decode($raw, true);
                if (!is_array($fields) || !isset($fields['COMMENTS']) || !is_string($fields['COMMENTS'])) {
                    continue;
                }
                $lines = preg_split("/\r\n|\n|\r/", $fields['COMMENTS']) ?: [];
                $kept = [];
                $changed = false;
                foreach ($lines as $line) {
                    if (@preg_match('/^\s*(Email klienta|Telefon)\s*:/iu', $line)) {
                        $changed = true;
                        continue;
                    }
                    $kept[] = $line;
                }
                if (!$changed) {
                    continue;
                }
                $fields['COMMENTS'] = trim(implode("\n", $kept));
                $upd->execute([json_encode($fields, JSON_UNESCAPED_UNICODE), $lastId]);
            }
            if (count($rows) < $batch) {
                break;
            }
        }
        Db::setAppMeta('scrub_deal_comments_pii_v1', '1');
    }

    /**
     * Jednorazowo: szyfruj PESEL w custom_fields + uzupełnij pesel_hash.
     * Nie rusza wyszukiwarki LIKE — po migracji PESEL nie leży już jawnym tekstem w JSON.
     */
    private static function sealSensitiveCustomFieldsOnce(): void
    {
        if (!AtRestCrypto::enabled()) {
            return;
        }
        if (Db::getAppMeta('seal_sensitive_custom_fields_v1', '') === '1') {
            return;
        }
        if (Db::getAppMeta('seal_sensitive_custom_fields_v1', '') !== 'running') {
            Db::setAppMeta('seal_sensitive_custom_fields_v1', 'running');
        }
        $pdo = Db::pdo();
        $upd = $pdo->prepare('UPDATE deals SET custom_fields = ?, pesel_hash = ? WHERE id = ?');
        $lastId = 0;
        $batch = 80;
        while (true) {
            $st = $pdo->prepare(
                'SELECT id, custom_fields, pesel_hash FROM deals
                 WHERE id > ? AND custom_fields IS NOT NULL AND custom_fields != \'\'
                 ORDER BY id ASC LIMIT ' . (int) $batch
            );
            $st->execute([$lastId]);
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            if ($rows === []) {
                break;
            }
            foreach ($rows as $row) {
                $lastId = (int) ($row['id'] ?? 0);
                $fields = json_decode((string) ($row['custom_fields'] ?? ''), true);
                if (!is_array($fields)) {
                    continue;
                }
                $before = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                $opened = DealFields::openSensitiveFields($fields);
                $pesel = DealFields::extractPesel($opened);
                $sealed = DealFields::sealSensitiveFields($opened);
                $after = json_encode($sealed, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                $hash = DealFields::peselHash($pesel);
                $oldHash = $row['pesel_hash'] ?? null;
                if ($before === false || $after === false || $after === null) {
                    continue;
                }
                if ($before === $after && ($hash === null || $hash === $oldHash)) {
                    continue;
                }
                $upd->execute([$after, $hash, $lastId]);
            }
            if (count($rows) < $batch) {
                break;
            }
        }
        Db::setAppMeta('seal_sensitive_custom_fields_v1', '1');
    }
}
