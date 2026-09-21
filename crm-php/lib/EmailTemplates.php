<?php
declare(strict_types=1);

namespace Crm;

final class EmailTemplates
{
    /** @return list<array<string,mixed>> */
    public static function all(): array
    {
        return Db::pdo()->query('SELECT * FROM email_templates ORDER BY name COLLATE NOCASE')->fetchAll() ?: [];
    }

    public static function create(string $name, string $subject, string $body, string $by): int
    {
        $now = date('c');
        $st = Db::pdo()->prepare(
            'INSERT INTO email_templates (name, subject, body, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?)'
        );
        $st->execute([trim($name), trim($subject), trim($body), strtolower($by), $now, $now]);
        return (int) Db::pdo()->lastInsertId();
    }

    public static function delete(int $id): void
    {
        Db::pdo()->prepare('DELETE FROM email_templates WHERE id = ?')->execute([$id]);
    }

    /** Placeholders: {{client}}, {{deal_id}}, {{program}}, {{partner}} */
    public static function render(string $tpl, array $vars): string
    {
        $out = $tpl;
        foreach ($vars as $k => $v) {
            $out = str_replace('{{' . $k . '}}', (string) $v, $out);
        }
        return $out;
    }

    public static function sendToClient(int $dealId, int $templateId, string $by): bool
    {
        $deal = Db::getDeal($dealId);
        if (!$deal) {
            return false;
        }
        $st = Db::pdo()->prepare('SELECT * FROM email_templates WHERE id = ?');
        $st->execute([$templateId]);
        $tpl = $st->fetch();
        if (!$tpl) {
            return false;
        }
        $contact = null;
        $cid = (int) ($deal['contact_id'] ?? 0);
        if ($cid > 0) {
            $contact = Db::getContact($cid);
        }
        $to = trim((string) ($contact['email'] ?? ''));
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new \RuntimeException('Kontakt nie ma poprawnego e-maila');
        }
        $vars = [
            'client' => (string) ($contact['name'] ?? 'Kliencie'),
            'deal_id' => (string) $dealId,
            'program' => Pipelines::displayFormName((string) ($deal['title'] ?? '')),
            'partner' => (string) ($deal['partner_email'] ?? ''),
        ];
        $subject = self::render((string) $tpl['subject'], $vars);
        $body = self::render((string) $tpl['body'], $vars);
        $ok = Mail::send([$to], $subject, $body);
        if ($ok) {
            Db::pdo()->prepare(
                'INSERT INTO mail_messages (deal_id, direction, from_addr, to_addr, subject, body, created_at)
                 VALUES (?,?,?,?,?,?,?)'
            )->execute([
                $dealId,
                'out',
                Config::get('SMTP_FROM', ''),
                $to,
                $subject,
                $body,
                date('c'),
            ]);
            Db::addAudit($by, 'email_client', $dealId, 'to', null, $to);
        }
        return $ok;
    }
}
