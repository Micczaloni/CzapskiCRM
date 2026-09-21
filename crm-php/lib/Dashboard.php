<?php
declare(strict_types=1);

namespace Crm;

final class Dashboard
{
    /**
     * @return array{
     *   mode:string,
     *   todos:list<array>,
     *   tasks:list<array>,
     *   stats:array{deals:int,ankieta:int,checklist:int,stale:int,www_unassigned:int,www_new:int,open_tasks:int},
     *   installs:list<array>
     * }
     */
    public static function build(string $email, bool $seeAll, bool $includeUnassigned = false): array
    {
        unset($includeUnassigned);
        $own = Db::listDealsForUser($email, false, null, null, false);
        $todos = [];
        $ankieta = 0;
        $checklist = 0;
        $stale = 0;
        $staleDays = max(1, (int) Config::get('SLA_STALE_DAYS', '14'));
        $staleMs = $staleDays * 86400;
        $now = time();
        $dealIds = [];

        foreach ($own as $d) {
            $dealIds[] = (int) $d['id'];
            $title = (string) ($d['title'] ?? ('Lead #' . $d['id']));
            $isCp = str_contains($title, 'Czyste Powietrze');
            $fields = $d['fields'] ?? [];
            $href = Pipelines::dealAppHref($title, (int) $d['id'], $d['partner_email'] ?? null);

            if ($isCp && !Checklist::isTruthy($fields['UF_CRM_1764064122'] ?? null)) {
                $ankieta++;
                $todos[] = [
                    'kind' => 'ankieta',
                    'dealId' => (int) $d['id'],
                    'label' => 'Brak Ankiety Technicznej cz.2',
                    'href' => $href,
                ];
            }
            if ($isCp && self::incompleteChecklist($fields)) {
                $checklist++;
                $todos[] = [
                    'kind' => 'checklist',
                    'dealId' => (int) $d['id'],
                    'label' => 'Niekompletna checklista etapów',
                    'href' => $href,
                ];
            }
            $mod = !empty($d['date_modify']) ? strtotime((string) $d['date_modify']) : 0;
            if ($mod && ($now - $mod) > $staleMs) {
                $stale++;
                $days = (int) round(($now - $mod) / 86400);
                $todos[] = [
                    'kind' => 'stale',
                    'dealId' => (int) $d['id'],
                    'label' => "Brak ruchu od {$days} dni",
                    'href' => $href,
                ];
            }
        }

        $from = date('Y-m-d');
        $to = date('Y-m-d', strtotime('+14 days'));
        $installs = [];
        foreach (Db::listInstallJobs($from . 'T00:00:00', $to . 'T23:59:59', '') as $job) {
            $status = (string) ($job['status'] ?? '');
            if (in_array($status, ['done', 'cancelled'], true)) {
                continue;
            }
            $jid = (int) ($job['deal_id'] ?? 0);
            if (!$seeAll && $jid > 0 && !in_array($jid, $dealIds, true)) {
                continue;
            }
            if (!$seeAll && $jid <= 0) {
                continue;
            }
            $installs[] = $job;
            if (count($installs) >= 8) {
                break;
            }
        }

        $wwwUnassigned = 0;
        $wwwNew = 0;

        $nextOverdue = 0;
        try {
            foreach (Db::listOverdueNextContacts($email, false, 8) as $row) {
                $nextOverdue++;
                $did = (int) ($row['id'] ?? 0);
                $when = (string) ($row['next_contact_at'] ?? '');
                $todos[] = [
                    'kind' => 'next_contact',
                    'dealId' => $did,
                    'label' => 'Kolejny kontakt' . ($when !== '' ? ' (' . substr($when, 0, 16) . ')' : ''),
                    'href' => Pipelines::dealAppHref((string) ($row['title'] ?? ''), $did, $row['partner_email'] ?? null),
                ];
            }
        } catch (\Throwable) {
            /* ignore */
        }

        $tasksOut = [];
        try {
            foreach (DealTasks::upcomingForUser($email, false, 10) as $t) {
                $did = (int) ($t['deal_id'] ?? 0);
                $due = (string) ($t['due_at'] ?? '');
                $dealTitle = (string) ($t['deal_title'] ?? '');
                $tasksOut[] = [
                    'id' => (int) ($t['id'] ?? 0),
                    'deal_id' => $did,
                    'title' => (string) ($t['title'] ?? ''),
                    'due_at' => $due !== '' ? $due : null,
                    'deal_title' => $dealTitle,
                    'href' => Pipelines::dealAppHref($dealTitle, $did),
                    'overdue' => $due !== '' && strtotime($due) !== false && strtotime($due) < time(),
                ];
            }
        } catch (\Throwable) {
            $tasksOut = [];
        }

        return [
            'mode' => $seeAll ? 'office' : 'sales',
            'todos' => array_slice($todos, 0, 20),
            'tasks' => $tasksOut,
            'stats' => [
                'deals' => count($own),
                'ankieta' => $ankieta,
                'checklist' => $checklist,
                'stale' => $stale,
                'www_unassigned' => $wwwUnassigned,
                'www_new' => $wwwNew,
                'open_tasks' => count($tasksOut),
                'next_overdue' => $nextOverdue,
            ],
            'installs' => $installs,
            'ops' => $seeAll ? [
                'smtp' => Mail::enabled(),
                'imap' => ImapMail::enabled(),
            ] : null,
        ];
    }

    /** @param array<string,mixed> $fields */
    private static function incompleteChecklist(array $fields): bool
    {
        foreach (Checklist::stages() as $stage) {
            foreach (array_keys($stage['fields']) as $fid) {
                if ($fid === 'UF_CRM_1764064122') {
                    continue;
                }
                if (!Checklist::isTruthy($fields[$fid] ?? null)) {
                    return true;
                }
            }
        }
        return false;
    }
}
