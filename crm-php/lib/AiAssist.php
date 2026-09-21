<?php
declare(strict_types=1);

namespace Crm;

/** Lokalne podsumowanie leada (heurystyka — bez zewnętrznego API / modelu AI). */
final class AiAssist
{
    /** @return array{ok:bool,mode:string,summary:string,next_step:string,draft_reply:string} */
    public static function summarizeDeal(array $deal, ?array $contact): array
    {
        $id = (int) ($deal['id'] ?? 0);
        $title = (string) ($deal['title'] ?? '');
        $stage = StageLabels::format($deal['stage_id'] ?? null, Pipelines::slugForTitle($title));
        $client = (string) ($contact['name'] ?? 'brak kontaktu');
        $partner = (string) ($deal['partner_email'] ?? '-');
        $fields = is_array($deal['fields'] ?? null) ? $deal['fields'] : [];
        $filled = 0;
        foreach ($fields as $v) {
            if (is_scalar($v) && trim((string) $v) !== '') {
                $filled++;
            }
        }
        $tasks = DealTasks::forDeal($id);
        $openTasks = count(array_filter($tasks, static fn ($t) => ($t['status'] ?? '') === 'open'));
        $summary = "Lead #{$id}: {$client}. Program: " . Pipelines::displayFormName($title)
            . ". Etap: {$stage}. Partner: {$partner}. Wypełnione pola: {$filled}. Otwarte zadania: {$openTasks}.";
        $next = $openTasks > 0
            ? 'Domknij otwarte follow-upy na leadzie.'
            : 'Zaktualizuj etap lub dodaj follow-up z terminem.';
        $draft = "Dzień dobry {$client},\n\nwracam w sprawie wniosku (" . Pipelines::displayFormName($title)
            . "). Proszę o potwierdzenie dostępności na krótki kontakt.\n\nPozdrawiam";
        return [
            'ok' => true,
            'mode' => 'local_template',
            'summary' => $summary,
            'next_step' => $next,
            'draft_reply' => $draft,
        ];
    }
}
