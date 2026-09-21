<?php
declare(strict_types=1);

namespace Crm;

/**
 * Proste automatyzacje po zmianie etapu (zamiennik Bitrix Automation — bez UI reguł).
 */
final class StageAutomations
{
    /**
     * @param array<string,mixed> $deal
     * @return array{timeline:bool,task_id:?int,actions:list<string>}
     */
    public static function onStageChanged(array $deal, string $oldStage, string $newStage, string $byEmail): array
    {
        $dealId = (int) ($deal['id'] ?? 0);
        $actions = [];
        $taskId = null;
        $timeline = false;
        if ($dealId <= 0 || $oldStage === $newStage) {
            return ['timeline' => false, 'task_id' => null, 'actions' => []];
        }

        $slug = Pipelines::slugForTitle((string) ($deal['title'] ?? '')) ?: null;
        $oldLabel = StageLabels::format($oldStage, $slug);
        $newLabel = StageLabels::format($newStage, $slug);
        $by = strtolower(trim($byEmail));

        try {
            DealTimeline::add(
                $dealId,
                'note',
                $by !== '' ? $by : 'system',
                date('c'),
                'Zmiana etapu: ' . $oldLabel . ' → ' . $newLabel
            );
            $timeline = true;
            $actions[] = 'timeline_note';
        } catch (\Throwable) {
            /* ignore */
        }

        $bare = strtoupper(str_contains($newStage, ':') ? explode(':', $newStage, 2)[1] : $newStage);
        $isClosed = in_array($bare, ['WON', 'LOSE', 'LOST', 'JUNK'], true);

        if (!$isClosed) {
            try {
                $due = date('c', time() + 2 * 86400);
                $assignee = strtolower(trim((string) ($deal['partner_email'] ?? '')));
                if ($assignee === '' || !filter_var($assignee, FILTER_VALIDATE_EMAIL)) {
                    $assignee = filter_var($by, FILTER_VALIDATE_EMAIL) ? $by : '';
                }
                $taskId = DealTasks::create(
                    $dealId,
                    'Follow-up po etapie: ' . $newLabel,
                    $due,
                    $by !== '' ? $by : 'system',
                    $assignee !== '' ? $assignee : null
                );
                $actions[] = 'followup_task';
            } catch (\Throwable) {
                /* ignore */
            }
        }

        $partner = strtolower(trim((string) ($deal['partner_email'] ?? '')));
        if ($partner !== '' && $partner !== $by) {
            try {
                $st = Db::pdo()->prepare(
                    'SELECT unread_count FROM deal_unread_cache WHERE user_email = ? AND deal_id = ?'
                );
                $st->execute([$partner, $dealId]);
                $cur = (int) ($st->fetchColumn() ?: 0);
                Db::setDealUnread($partner, $dealId, $cur + 1);
                $actions[] = 'notify_partner';
            } catch (\Throwable) {
                /* ignore */
            }
        }

        return ['timeline' => $timeline, 'task_id' => $taskId, 'actions' => $actions];
    }
}
