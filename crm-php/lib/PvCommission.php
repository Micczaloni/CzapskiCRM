<?php
declare(strict_types=1);

namespace Crm;

/** Prowizja partnerska od mocy instalacji (kWp). */
final class PvCommission
{
    public static function ratePerKwp(): float
    {
        $v = (float) Config::get('PV_COMMISSION_PLN_PER_KWP', '150');
        return $v > 0 ? $v : 150.0;
    }

    public static function kwpFromDeal(array $deal): float
    {
        $fields = $deal['fields'] ?? [];
        $raw = $fields[PvChecklist::KWP_FIELD] ?? $fields['PV_KWP'] ?? '';
        if (is_array($raw)) {
            $raw = $raw[0] ?? '';
        }
        $n = (float) str_replace(',', '.', trim((string) $raw));
        return $n > 0 ? round($n, 3) : 0.0;
    }

    public static function amount(float $kwp, ?float $rate = null): float
    {
        $rate ??= self::ratePerKwp();
        return round($kwp * $rate, 2);
    }

    /**
     * @return list<array{deal_id:int,title:string,partner_email:string,stage_id:string,stage_label:string,kwp:float,rate:float,amount:float,commission_done:bool,client:string}>
     */
    public static function reportRows(string $viewerEmail, bool $seeAll, bool $includeUnassigned = false): array
    {
        $pipeline = Pipelines::get('moj-prad');
        $deals = Db::listDealsForUser($viewerEmail, $seeAll, null, $pipeline['titles'], $includeUnassigned);
        $rate = self::ratePerKwp();
        $out = [];
        $contactIds = [];
        foreach ($deals as $d) {
            $cid = (int) ($d['contact_id'] ?? 0);
            if ($cid > 0) {
                $contactIds[] = $cid;
            }
        }
        $contacts = Db::getContactsByIds($contactIds);
        foreach ($deals as $d) {
            $kwp = self::kwpFromDeal($d);
            if ($kwp <= 0 && empty(($d['fields'] ?? [])[PvChecklist::COMMISSION_DONE])) {
                // still show deals with kwp or any moj-prad - only those with kwp for report focus
            }
            if ($kwp <= 0) {
                continue;
            }
            $cid = (int) ($d['contact_id'] ?? 0);
            $client = (string) (($contacts[$cid]['name'] ?? '') ?: ('#' . (int) $d['id']));
            $fields = $d['fields'] ?? [];
            $out[] = [
                'deal_id' => (int) $d['id'],
                'title' => (string) ($d['title'] ?? ''),
                'partner_email' => (string) ($d['partner_email'] ?? ''),
                'stage_id' => (string) ($d['stage_id'] ?? ''),
                'stage_label' => StageLabels::format($d['stage_id'] ?? null, 'moj-prad'),
                'kwp' => $kwp,
                'rate' => $rate,
                'amount' => self::amount($kwp, $rate),
                'commission_done' => PvChecklist::isTruthy($fields[PvChecklist::COMMISSION_DONE] ?? null),
                'client' => $client,
            ];
        }
        usort($out, static fn ($a, $b) => $b['amount'] <=> $a['amount']);
        return $out;
    }
}
