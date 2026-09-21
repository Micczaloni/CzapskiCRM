<?php
declare(strict_types=1);

namespace Crm;

final class Export
{
    /**
     * Neutralizuje formuły Excel/Sheets (=, +, -, @, tab, CR) w komórkach CSV.
     */
    public static function csvCell(mixed $value): string
    {
        $s = (string) $value;
        if ($s === '') {
            return '';
        }
        $first = $s[0];
        if ($first === '=' || $first === '+' || $first === '-' || $first === '@'
            || $first === "\t" || $first === "\r") {
            return "'" . $s;
        }
        return $s;
    }

    /** @return list<array<string,mixed>> */
    public static function filterDeals(array $deals, array $opts): array
    {
        $incomplete = !empty($opts['incomplete']);
        $ankietaPending = !empty($opts['ankieta_pending']);
        if (!$incomplete && !$ankietaPending) {
            return $deals;
        }
        return array_values(array_filter($deals, static function (array $d) use ($incomplete, $ankietaPending): bool {
            $fields = $d['fields'] ?? [];
            if ($incomplete) {
                $stages = Checklist::stages();
                $done = 0;
                foreach (array_keys($stages) as $n) {
                    if (Checklist::isStageComplete((int) $n, $fields)) {
                        $done++;
                    }
                }
                if ($done >= count($stages)) {
                    return false;
                }
            }
            if ($ankietaPending && Checklist::isTruthy($fields['UF_CRM_1764064122'] ?? null)) {
                return false;
            }
            return true;
        }));
    }

    /** @param list<array<string,mixed>> $deals */
    public static function streamCsv(array $deals, ?string $pipelineSlug = null): never
    {
        $contactIds = [];
        foreach ($deals as $d) {
            $cid = (int) ($d['contact_id'] ?? 0);
            if ($cid > 0) {
                $contactIds[$cid] = true;
            }
        }
        $contacts = Db::listContactsByIds(array_keys($contactIds));
        $contactById = [];
        foreach ($contacts as $c) {
            $contactById[(int) ($c['id'] ?? 0)] = $c;
        }

        $checkboxFields = Checklist::allFieldIds();
        $header = [
            'id', 'program', 'stage', 'stage_id', 'partner_email', 'contact_id',
            'contact_name', 'contact_phone', 'contact_email',
            'checklist_done', 'checklist_total', 'ankieta_cz2', 'admin_note',
            'date_create', 'date_modify',
            ...$checkboxFields,
        ];

        header('Content-Type: text/csv; charset=utf-8');
        $stamp = date('Y-m-d');
        $slugPart = $pipelineSlug ?: 'all';
        header('Content-Disposition: attachment; filename="crm-deals-' . $slugPart . '-' . $stamp . '.csv"');

        $out = fopen('php://output', 'w');
        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($out, $header, ',');

        foreach ($deals as $d) {
            $slug = $pipelineSlug ?: Pipelines::slugForTitle($d['title'] ?? null);
            $fields = $d['fields'] ?? [];
            $contactId = (int) ($d['contact_id'] ?? 0);
            $contact = $contactId > 0 ? ($contactById[$contactId] ?? Db::getContact($contactId)) : null;
            $stages = Checklist::stages();
            $done = 0;
            foreach (array_keys($stages) as $n) {
                if (Checklist::isStageComplete((int) $n, $fields)) {
                    $done++;
                }
            }
            $row = [
                self::csvCell($d['id'] ?? ''),
                self::csvCell(Pipelines::displayFormName($d['title'] ?? '') ?: ($d['title'] ?? '')),
                self::csvCell(StageLabels::format($d['stage_id'] ?? null, $slug)),
                self::csvCell($d['stage_id'] ?? ''),
                self::csvCell($d['partner_email'] ?? ''),
                self::csvCell($contactId ?: ''),
                self::csvCell($contact['name'] ?? ''),
                self::csvCell($contact['phone'] ?? ''),
                self::csvCell($contact['email'] ?? ''),
                $done,
                count($stages),
                Checklist::isTruthy($fields['UF_CRM_1764064122'] ?? null) ? '1' : '0',
                !empty($fields['UF_CRM_1738748190']) ? '1' : '0',
                self::csvCell(format_pl_datetime($d['date_create'] ?? null)),
                self::csvCell(format_pl_datetime($d['date_modify'] ?? null)),
            ];
            foreach ($checkboxFields as $fid) {
                $row[] = Checklist::isTruthy($fields[$fid] ?? null) ? '1' : '0';
            }
            fputcsv($out, $row, ',');
        }
        fclose($out);
        exit;
    }
}
