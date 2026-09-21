<?php
declare(strict_types=1);

namespace Crm;

final class SlaReminders
{
    /**
     * @return array{ok:bool,checked:int,sent:int,errors:list<string>}
     */
    public static function run(): array
    {
        $days = max(1, (int) Config::get('SLA_STALE_DAYS', '14'));
        $cutoff = date('c', time() - $days * 86400);
        $st = Db::pdo()->prepare(
            "SELECT id, title, partner_email, date_modify FROM deals
             WHERE COALESCE(anonymized,0) = 0
               AND date_modify IS NOT NULL AND date_modify < ?
               AND IFNULL(partner_email,'') != ''"
        );
        $st->execute([$cutoff]);
        $rows = $st->fetchAll() ?: [];
        $sent = 0;
        $errors = [];
        $checked = count($rows);
        foreach ($rows as $row) {
            $dealId = (int) $row['id'];
            $kind = 'stale_' . $days;
            $chk = Db::pdo()->prepare('SELECT 1 FROM sla_reminders_sent WHERE deal_id = ? AND kind = ?');
            $chk->execute([$dealId, $kind]);
            if ($chk->fetchColumn()) {
                continue;
            }
            $to = strtolower(trim((string) ($row['partner_email'] ?? '')));
            if ($to === '' || !Mail::enabled()) {
                continue;
            }
            $slug = Pipelines::slugForTitle((string) ($row['title'] ?? ''));
            $url = Config::publicBaseUrl() . '/deals/' . $slug . '?deal=' . $dealId;
            $body = "Cześć,\n\nLead #{$dealId} nie miał ruchu od ponad {$days} dni (SLA).\n"
                . "Tytuł: " . ((string) ($row['title'] ?? '')) . "\n"
                . "Otwórz: {$url}\n\nCzapskiCRM\n";
            $ok = Mail::send([$to], "SLA · Lead #{$dealId} bez ruchu", $body);
            if ($ok) {
                Db::pdo()->prepare(
                    'INSERT OR REPLACE INTO sla_reminders_sent (deal_id, kind, sent_at) VALUES (?,?,?)'
                )->execute([$dealId, $kind, date('c')]);
                $sent++;
            } else {
                $errors[] = 'mail_fail:' . $dealId;
            }
        }

        $due = Db::listOverdueNextContacts('', true, 40);
        $checked += count($due);
        foreach ($due as $row) {
            $dealId = (int) ($row['id'] ?? 0);
            $kind = 'next_contact';
            $chk = Db::pdo()->prepare('SELECT 1 FROM sla_reminders_sent WHERE deal_id = ? AND kind = ?');
            $chk->execute([$dealId, $kind]);
            if ($chk->fetchColumn()) {
                continue;
            }
            $to = strtolower(trim((string) ($row['partner_email'] ?? '')));
            if ($to === '' || !Mail::enabled()) {
                continue;
            }
            $slug = Pipelines::slugForTitle((string) ($row['title'] ?? ''));
            $url = rtrim(Config::publicBaseUrl(), '/') . Pipelines::dealAppHref(
                (string) ($row['title'] ?? ''),
                $dealId,
                $row['partner_email'] ?? null
            );
            $when = (string) ($row['next_contact_at'] ?? '');
            $ok = Mail::send(
                [$to],
                'SLA · Kolejny kontakt · lead #' . $dealId,
                "Cześć,\n\nTermin kolejnego kontaktu przy leadzie #{$dealId} minął ({$when}).\nOtwórz: {$url}\n\nCzapskiCRM\n"
            );
            if ($ok) {
                Db::pdo()->prepare(
                    'INSERT OR REPLACE INTO sla_reminders_sent (deal_id, kind, sent_at) VALUES (?,?,?)'
                )->execute([$dealId, $kind, date('c')]);
                $sent++;
            }
        }

        $first = self::runWwwFirstTouch();
        $checked += $first['checked'];
        $sent += $first['sent'];
        foreach ($first['errors'] as $err) {
            $errors[] = $err;
        }

        return ['ok' => true, 'checked' => $checked, 'sent' => $sent, 'errors' => $errors];
    }

    /**
     * WWW w etapie NEW bez pierwszego kontaktu (timeline call/meeting/email) po X minutach.
     *
     * @return array{checked:int,sent:int,errors:list<string>}
     */
    private static function runWwwFirstTouch(): array
    {
        $mins = max(5, min(24 * 60, (int) Config::get('SLA_WWW_FIRST_TOUCH_MIN', '60')));
        $cutoff = date('c', time() - $mins * 60);
        $st = Db::pdo()->prepare(
            "SELECT id, title, partner_email, date_create, stage_id FROM deals
             WHERE COALESCE(anonymized,0) = 0
               AND (title LIKE 'WWW ·%' OR IFNULL(custom_fields,'') LIKE '%\"PUBLIC_FORM_KIND\":\"www\"%')
               AND date_create IS NOT NULL AND date_create <= ?
               AND (
                 stage_id IS NULL OR stage_id = '' OR stage_id = 'NEW'
                 OR stage_id LIKE '%:NEW'
               )
             ORDER BY date_create ASC
             LIMIT 80"
        );
        $st->execute([$cutoff]);
        $rows = $st->fetchAll() ?: [];
        $sent = 0;
        $errors = [];
        $kind = 'www_first_touch_' . $mins;

        foreach ($rows as $row) {
            $dealId = (int) ($row['id'] ?? 0);
            if ($dealId <= 0) {
                continue;
            }
            $chk = Db::pdo()->prepare('SELECT 1 FROM sla_reminders_sent WHERE deal_id = ? AND kind = ?');
            $chk->execute([$dealId, $kind]);
            if ($chk->fetchColumn()) {
                continue;
            }
            $touched = Db::pdo()->prepare(
                "SELECT 1 FROM deal_timeline
                 WHERE deal_id = ? AND kind IN ('call','meeting','email')
                 LIMIT 1"
            );
            $touched->execute([$dealId]);
            if ($touched->fetchColumn()) {
                continue;
            }

            $to = strtolower(trim((string) ($row['partner_email'] ?? '')));
            if ($to === '') {
                $recipients = Db::listStaffEmailsForNotify();
            } else {
                $recipients = [$to];
            }
            if ($recipients === [] || !Mail::enabled()) {
                continue;
            }

            $url = rtrim(Config::publicBaseUrl(), '/') . Pipelines::dealAppHref(
                (string) ($row['title'] ?? ''),
                $dealId,
                isset($row['partner_email']) ? (string) $row['partner_email'] : null
            );
            $waitH = $mins >= 60 ? (round($mins / 60, 1) . ' godz.') : ($mins . ' min');
            $ok = Mail::send(
                $recipients,
                'SLA · WWW bez kontaktu · #' . $dealId,
                "Cześć,\n\nLead WWW #{$dealId} czeka dłużej niż {$waitH} bez pierwszego kontaktu (telefon / e-mail / spotkanie).\n"
                . "Tytuł: " . ((string) ($row['title'] ?? '')) . "\n"
                . "Skrzynka: {$url}\n\nCzapskiCRM\n"
            );
            if ($ok) {
                Db::pdo()->prepare(
                    'INSERT OR REPLACE INTO sla_reminders_sent (deal_id, kind, sent_at) VALUES (?,?,?)'
                )->execute([$dealId, $kind, date('c')]);
                $sent++;
            } else {
                $errors[] = 'www_first_touch_mail:' . $dealId;
            }
        }

        return ['checked' => count($rows), 'sent' => $sent, 'errors' => $errors];
    }
}
