<?php
declare(strict_types=1);

namespace Crm;

/**
 * Prognoza sprzedaży: ważona wartość pipeline + cele miesiąca.
 */
final class Forecast
{
    /** @return array<string,float> bare stage → waga 0..1 */
    public static function weights(): array
    {
        return [
            'NEW' => 0.15,
            'PREPARATION' => 0.35,
            'PREPAYMENT_INVOICE' => 0.55,
            'PREPAYMENT_INVOIC' => 0.55,
            'EXECUTING' => 0.75,
            'FINAL_INVOICE' => 0.90,
            'WON' => 1.0,
            'PROCESSED' => 1.0,
            'LOSE' => 0.0,
            'LOST' => 0.0,
            'JUNK' => 0.0,
        ];
    }

    public static function bareStage(?string $stageId): string
    {
        if (!$stageId) {
            return '';
        }
        return str_contains($stageId, ':')
            ? (string) implode(':', array_slice(explode(':', $stageId), 1))
            : $stageId;
    }

    public static function weightForStage(?string $stageId): float
    {
        $bare = self::bareStage($stageId);
        $w = self::weights();
        if ($bare !== '' && isset($w[$bare])) {
            return $w[$bare];
        }
        if ($bare === '') {
            return 0.1;
        }
        return 0.25;
    }

    public static function dealValue(array $deal): float
    {
        $opp = (float) ($deal['opportunity'] ?? 0);
        if ($opp > 0) {
            return $opp;
        }
        $price = trim((string) ($deal['offer_price'] ?? ''));
        if ($price !== '') {
            $n = (float) preg_replace('/[^\d.,\-]/', '', str_replace(',', '.', $price));
            if ($n > 0) {
                return $n;
            }
        }
        return 0.0;
    }

    /** Etapy Oferta i dalej — bez kwoty prognoza / lejek są bezużyteczne. */
    public static function stageNeedsOfferValue(?string $stageId): bool
    {
        $bare = self::bareStage($stageId);
        return in_array($bare, [
            'PREPARATION',
            'PREPAYMENT_INVOICE',
            'PREPAYMENT_INVOIC',
            'EXECUTING',
            'FINAL_INVOICE',
        ], true);
    }

    /** @param array<string,mixed> $deal */
    public static function assertOfferValueForStage(array $deal, string $stageId): void
    {
        if (!self::stageNeedsOfferValue($stageId)) {
            return;
        }
        if (self::dealValue($deal) > 0) {
            return;
        }
        throw new \InvalidArgumentException(
            'Uzupełnij cenę oferty (Pola oferty) przed etapem Oferta / dalszymi — inaczej prognoza pokazuje 0 zł.'
        );
    }

    /**
     * @return array{
     *   month:string,
     *   open_count:int,
     *   won_count:int,
     *   pipeline_value:float,
     *   weighted_forecast:float,
     *   won_value:float,
     *   goal_won:int|null,
     *   goal_leads:int|null,
     *   coverage_pct:float|null,
     *   by_stage:list<array{stage:string,count:int,value:float,weighted:float,weight:float}>,
     *   by_partner:list<array{email:string,open:int,weighted:float,won:int}>,
     *   top_deals:list<array{id:int,title:string,stage:string,value:float,weighted:float,weight:float}>
     * }
     */
    public static function build(string $email, bool $seeAll, string $program = 'all', bool $includeUnassigned = false): array
    {
        $titles = $program !== 'all' ? Pipelines::get($program)['titles'] : null;
        $deals = Db::listDealsForUser($email, $seeAll, null, $titles, $includeUnassigned);

        $month = date('Y-m');
        $monthStart = $month . '-01';
        $byStage = [];
        $byPartner = [];
        $top = [];
        $pipelineValue = 0.0;
        $weighted = 0.0;
        $wonValue = 0.0;
        $openCount = 0;
        $wonCount = 0;

        foreach ($deals as $d) {
            $bare = self::bareStage($d['stage_id'] ?? null);
            $w = self::weightForStage($d['stage_id'] ?? null);
            $val = self::dealValue($d);
            $wVal = round($val * $w, 2);
            $isWon = $w >= 1.0;
            $isLost = $w <= 0.0 && in_array($bare, ['LOSE', 'LOST', 'JUNK'], true);

            if ($isWon) {
                $created = (string) ($d['date_modify'] ?? $d['date_create'] ?? '');
                if ($created === '' || str_starts_with($created, $monthStart) || str_starts_with($created, $month)) {
                    $wonCount++;
                    $wonValue += $val;
                }
            } elseif (!$isLost) {
                $openCount++;
                $pipelineValue += $val;
                $weighted += $wVal;
                $label = StageLabels::format($d['stage_id'] ?? null, $program !== 'all' ? $program : Pipelines::slugForTitle((string) ($d['title'] ?? '')));
                if (!isset($byStage[$label])) {
                    $byStage[$label] = ['stage' => $label, 'count' => 0, 'value' => 0.0, 'weighted' => 0.0, 'weight' => $w];
                }
                $byStage[$label]['count']++;
                $byStage[$label]['value'] += $val;
                $byStage[$label]['weighted'] += $wVal;

                $pe = strtolower(trim((string) ($d['partner_email'] ?? ''))) ?: '(brak)';
                if (!isset($byPartner[$pe])) {
                    $byPartner[$pe] = ['email' => $pe, 'open' => 0, 'weighted' => 0.0, 'won' => 0];
                }
                $byPartner[$pe]['open']++;
                $byPartner[$pe]['weighted'] += $wVal;

                if ($wVal > 0) {
                    $top[] = [
                        'id' => (int) ($d['id'] ?? 0),
                        'title' => (string) ($d['title'] ?? ''),
                        'stage' => $label,
                        'value' => $val,
                        'weighted' => $wVal,
                        'weight' => $w,
                    ];
                }
            } elseif ($isWon === false && $isLost === false) {
                /* noop */
            }
        }

        // Won count for partner in month — second pass for partner won
        foreach ($deals as $d) {
            $w = self::weightForStage($d['stage_id'] ?? null);
            if ($w < 1.0) {
                continue;
            }
            $pe = strtolower(trim((string) ($d['partner_email'] ?? ''))) ?: '(brak)';
            if (!isset($byPartner[$pe])) {
                $byPartner[$pe] = ['email' => $pe, 'open' => 0, 'weighted' => 0.0, 'won' => 0];
            }
            $byPartner[$pe]['won']++;
        }

        usort($top, static fn ($a, $b) => $b['weighted'] <=> $a['weighted']);
        $top = array_slice($top, 0, 15);
        $stageRows = array_values($byStage);
        usort($stageRows, static fn ($a, $b) => $b['weighted'] <=> $a['weighted']);
        $partnerRows = array_values($byPartner);
        usort($partnerRows, static fn ($a, $b) => $b['weighted'] <=> $a['weighted']);

        $goal = null;
        try {
            $goal = SalesGoals::get($email, $month);
        } catch (\Throwable) {
            $goal = null;
        }
        $goalWon = $goal ? (int) ($goal['target_won'] ?? 0) : null;
        $goalLeads = $goal ? (int) ($goal['target_leads'] ?? 0) : null;
        if ($goalWon !== null && $goalWon <= 0) {
            $goalWon = null;
        }
        $coverage = $goalWon ? round(($wonCount / $goalWon) * 1000) / 10 : null;

        return [
            'month' => $month,
            'program' => $program,
            'open_count' => $openCount,
            'won_count' => $wonCount,
            'pipeline_value' => round($pipelineValue, 2),
            'weighted_forecast' => round($weighted, 2),
            'won_value' => round($wonValue, 2),
            'goal_won' => $goalWon,
            'goal_leads' => $goalLeads,
            'coverage_pct' => $coverage,
            'by_stage' => $stageRows,
            'by_partner' => array_slice($partnerRows, 0, 20),
            'top_deals' => $top,
            'weights' => self::weights(),
        ];
    }
}
