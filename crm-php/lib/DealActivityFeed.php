<?php
declare(strict_types=1);

namespace Crm;

/** Zunifikowana oś czasu leada: aktywności + etapy + komentarze + zadania + montaże. */
final class DealActivityFeed
{
    /** @return list<array<string,mixed>> */
    public static function forDeal(int $dealId, int $limit = 80): array
    {
        $items = [];

        foreach (DealTimeline::forDeal($dealId) as $row) {
            $items[] = [
                'id' => 'tl-' . (int) ($row['id'] ?? 0),
                'source' => 'timeline',
                'kind' => (string) ($row['kind'] ?? 'note'),
                'kind_label' => (string) ($row['kind_label'] ?? 'Notatka'),
                'title' => (string) ($row['kind_label'] ?? 'Aktywność'),
                'summary' => (string) ($row['note'] ?? ''),
                'by' => (string) ($row['created_by'] ?? ''),
                'at' => (string) ($row['happened_at'] ?? $row['created_at'] ?? ''),
                'deletable_id' => (int) ($row['id'] ?? 0),
            ];
        }

        foreach (Db::listAuditForDeal($dealId, 40) as $ev) {
            $action = (string) ($ev['action'] ?? '');
            if (!in_array($action, ['stage_change', 'admin_stage', 'lead_assign', 'lead_unassign', 'comment', 'deal_create', 'mail_sent', 'email_client'], true)) {
                continue;
            }
            $d = AuditLabels::describe($ev);
            $items[] = [
                'id' => 'au-' . (int) ($ev['id'] ?? 0),
                'source' => 'audit',
                'kind' => $action,
                'kind_label' => (string) ($d['actionLabel'] ?? $action),
                'title' => (string) ($d['actionLabel'] ?? $action),
                'summary' => (string) ($d['summary'] ?? ''),
                'by' => (string) ($ev['user_email'] ?? ''),
                'at' => (string) ($ev['created_at'] ?? ''),
                'deletable_id' => null,
            ];
        }

        foreach (LocalCrm::mapCommentsForUi(LocalCrm::listComments($dealId)) as $c) {
            $items[] = [
                'id' => 'cm-' . (int) ($c['id'] ?? 0),
                'source' => 'comment',
                'kind' => 'comment',
                'kind_label' => 'Komentarz',
                'title' => 'Komentarz',
                'summary' => (string) ($c['text'] ?? ''),
                'by' => (string) ($c['authorEmail'] ?? $c['authorName'] ?? ''),
                'at' => (string) ($c['created'] ?? ''),
                'deletable_id' => null,
            ];
        }

        foreach (DealTasks::forDeal($dealId) as $t) {
            $status = (string) ($t['status'] ?? 'open');
            $items[] = [
                'id' => 'tk-' . (int) ($t['id'] ?? 0),
                'source' => 'task',
                'kind' => 'task',
                'kind_label' => $status === 'open' ? 'Zadanie otwarte' : 'Zadanie',
                'title' => (string) ($t['title'] ?? 'Zadanie'),
                'summary' => !empty($t['due_at']) ? ('Termin: ' . (($ts = strtotime((string) $t['due_at'])) ? date('d.m.Y, H:i', $ts) : (string) $t['due_at'])) : '',
                'by' => (string) ($t['created_by'] ?? $t['assigned_to'] ?? ''),
                'at' => (string) ($t['created_at'] ?? $t['due_at'] ?? ''),
                'deletable_id' => null,
            ];
        }

        foreach (InstallJobs::forDeal($dealId) as $j) {
            $items[] = [
                'id' => 'in-' . (int) ($j['id'] ?? 0),
                'source' => 'install',
                'kind' => 'install',
                'kind_label' => 'Montaż',
                'title' => (string) ($j['title'] ?? 'Montaż'),
                'summary' => trim(
                    ((string) ($j['scheduled_at'] ?? ''))
                    . (!empty($j['address']) ? ' · ' . (string) $j['address'] : '')
                    . (!empty($j['status']) ? ' · ' . (string) $j['status'] : '')
                ),
                'by' => (string) ($j['crew'] ?? ''),
                'at' => (string) ($j['scheduled_at'] ?? $j['created_at'] ?? ''),
                'deletable_id' => null,
            ];
        }

        usort($items, static function (array $a, array $b): int {
            $ta = !empty($a['at']) ? (strtotime((string) $a['at']) ?: 0) : 0;
            $tb = !empty($b['at']) ? (strtotime((string) $b['at']) ?: 0) : 0;
            return $tb <=> $ta;
        });

        return array_slice($items, 0, max(10, min(200, $limit)));
    }
}
