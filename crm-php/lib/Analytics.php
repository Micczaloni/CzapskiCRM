<?php
declare(strict_types=1);

namespace Crm;

final class Analytics
{
    private static function isWon(?string $stageId): bool
    {
        if (!$stageId) {
            return false;
        }
        $bare = str_contains($stageId, ':') ? implode(':', array_slice(explode(':', $stageId), 1)) : $stageId;
        return $bare === 'WON' || $bare === 'PROCESSED';
    }

    private static function isLost(?string $stageId): bool
    {
        if (!$stageId) {
            return false;
        }
        $bare = str_contains($stageId, ':') ? implode(':', array_slice(explode(':', $stageId), 1)) : $stageId;
        return in_array($bare, ['LOSE', 'LOST', 'JUNK'], true);
    }

    /** @return array<string,mixed> */
    public static function build(
        string $email,
        bool $seeAll,
        string $periodParam,
        string $program,
        bool $includeUnassigned = false
    ): array {
        $period = $periodParam === 'all' ? 0 : max(1, (int) $periodParam ?: 30);
        $titles = $program !== 'all' ? Pipelines::get($program)['titles'] : null;
        $deals = Db::listDealsForUser($email, $seeAll, null, $titles, $includeUnassigned);

        if ($period > 0) {
            $start = time() - $period * 86400;
            $deals = array_values(array_filter($deals, static function (array $d) use ($start): bool {
                if (empty($d['date_create'])) {
                    return true;
                }
                $ts = strtotime((string) $d['date_create']);
                return $ts !== false && $ts >= $start;
            }));
        }

        $featuredSlugs = ['czyste-powietrze', 'obrot-energia', 'projekty', 'moj-prad', 'oze', 'transformacja'];
        $byProgram = [];
        foreach (Pipelines::all() as $p) {
            $subset = array_values(array_filter($deals, static fn ($d) => Pipelines::titleMatches($d['title'] ?? null, $p)));
            $won = count(array_filter($subset, static fn ($d) => self::isWon($d['stage_id'] ?? null)));
            $lost = count(array_filter($subset, static fn ($d) => self::isLost($d['stage_id'] ?? null)));
            $count = count($subset);
            $row = [
                'slug' => $p['slug'],
                'label' => $p['shortLabel'] ?? $p['label'],
                'count' => $count,
                'won' => $won,
                'lost' => $lost,
                'open' => $count - $won - $lost,
                'conversion' => $count ? round(($won / $count) * 1000) / 10 : 0,
            ];
            if ($count > 0 || in_array($p['slug'], $featuredSlugs, true)) {
                $byProgram[] = $row;
            }
        }
        $maxProg = max(1, ...array_column($byProgram, 'count'));

        $byStageMap = [];
        foreach ($deals as $d) {
            $label = StageLabels::format($d['stage_id'] ?? null, $program !== 'all' ? $program : null);
            $byStageMap[$label] = ($byStageMap[$label] ?? 0) + 1;
        }
        arsort($byStageMap);
        $byStage = [];
        foreach (array_slice($byStageMap, 0, 12, true) as $label => $count) {
            $byStage[] = ['label' => $label, 'count' => $count];
        }
        $maxStage = max(1, ...array_column($byStage, 'count') ?: [1]);

        $trendDays = $period > 0 ? min($period, 60) : 30;
        $daily = [];
        for ($i = $trendDays - 1; $i >= 0; $i--) {
            $day = strtotime('today -' . $i . ' days');
            $key = date('Y-m-d', $day);
            $count = count(array_filter($deals, static fn ($d) => str_starts_with((string) ($d['date_create'] ?? ''), $key)));
            $daily[] = [
                'date' => $key,
                'label' => date('d.m', $day),
                'count' => $count,
            ];
        }
        $maxDaily = max(1, ...array_column($daily, 'count') ?: [1]);

        $wonTotal = count(array_filter($deals, static fn ($d) => self::isWon($d['stage_id'] ?? null)));
        $lostTotal = count(array_filter($deals, static fn ($d) => self::isLost($d['stage_id'] ?? null)));
        $openTotal = count($deals) - $wonTotal - $lostTotal;
        $conversion = count($deals) ? round(($wonTotal / count($deals)) * 1000) / 10 : 0;
        $funnelMax = max(1, count($deals), $wonTotal, $lostTotal, $openTotal);

        $speed = self::wwwSpeedToLead($deals);
        $loseReasons = self::loseReasonBreakdown($deals);

        return [
            'periodParam' => $periodParam,
            'period' => $period,
            'program' => $program,
            'deals' => $deals,
            'byProgram' => $byProgram,
            'byStage' => $byStage,
            'daily' => $daily,
            'wonTotal' => $wonTotal,
            'lostTotal' => $lostTotal,
            'openTotal' => $openTotal,
            'conversion' => $conversion,
            'funnelMax' => $funnelMax,
            'maxProg' => $maxProg,
            'maxStage' => $maxStage,
            'maxDaily' => $maxDaily,
            'sync' => Db::getSyncStatus('auto_sync'),
            'dealCount' => count($deals),
            'wwwSpeed' => $speed,
            'loseReasons' => $loseReasons,
        ];
    }

    /**
     * Mediana minut od utworzenia WWW do pierwszej aktywności call/meeting/email.
     *
     * @param list<array<string,mixed>> $deals
     * @return array{sample:int,median_min:int|null,p90_min:int|null,under_15pct:float|null}
     */
    private static function wwwSpeedToLead(array $deals): array
    {
        $www = array_values(array_filter(
            $deals,
            static fn (array $d): bool => PublicLeadCapture::isWwwDeal($d)
                || str_starts_with((string) ($d['title'] ?? ''), 'WWW ·')
        ));
        if ($www === []) {
            return ['sample' => 0, 'median_min' => null, 'p90_min' => null, 'under_15pct' => null];
        }
        $minsList = [];
        $st = Db::pdo()->prepare(
            "SELECT MIN(happened_at) FROM deal_timeline
             WHERE deal_id = ? AND kind IN ('call','meeting','email')"
        );
        foreach (array_slice($www, 0, 400) as $d) {
            $id = (int) ($d['id'] ?? 0);
            $created = strtotime((string) ($d['date_create'] ?? ''));
            if ($id <= 0 || $created === false) {
                continue;
            }
            $st->execute([$id]);
            $first = $st->fetchColumn();
            if (!$first) {
                continue;
            }
            $ts = strtotime((string) $first);
            if ($ts === false || $ts < $created) {
                continue;
            }
            $minsList[] = (int) floor(($ts - $created) / 60);
        }
        $n = count($minsList);
        if ($n === 0) {
            return ['sample' => 0, 'median_min' => null, 'p90_min' => null, 'under_15pct' => null];
        }
        sort($minsList);
        $median = $minsList[(int) floor(($n - 1) / 2)];
        $p90 = $minsList[(int) floor(($n - 1) * 0.9)];
        $under15 = count(array_filter($minsList, static fn ($m) => $m <= 15));
        return [
            'sample' => $n,
            'median_min' => $median,
            'p90_min' => $p90,
            'under_15pct' => round(($under15 / $n) * 1000) / 10,
        ];
    }

    /**
     * @param list<array<string,mixed>> $deals
     * @return list<array{reason:string,count:int}>
     */
    private static function loseReasonBreakdown(array $deals): array
    {
        $map = [];
        foreach ($deals as $d) {
            if (!self::isLost($d['stage_id'] ?? null)) {
                continue;
            }
            $reason = trim((string) ($d['lose_reason'] ?? ''));
            if ($reason === '') {
                $reason = '(bez powodu)';
            } else {
                $reason = WwwLoseReasons::bucket($reason);
            }
            $map[$reason] = ($map[$reason] ?? 0) + 1;
        }
        arsort($map);
        $out = [];
        foreach ($map as $reason => $count) {
            $out[] = ['reason' => $reason, 'count' => $count];
        }
        return array_slice($out, 0, 12);
    }

    /**
     * Porównanie dwóch okresów (bieżący vs poprzedni o tej samej długości).
     * @return array{current:array,previous:array,delta:array}|null
     */
    public static function compare(
        string $email,
        bool $seeAll,
        string $periodParam,
        string $program,
        bool $includeUnassigned = false
    ): ?array {
        if ($periodParam === 'all') {
            return null;
        }
        $days = max(1, (int) $periodParam ?: 30);
        $current = self::build($email, $seeAll, $periodParam, $program, $includeUnassigned);

        $titles = $program !== 'all' ? Pipelines::get($program)['titles'] : null;
        $all = Db::listDealsForUser($email, $seeAll, null, $titles, $includeUnassigned);
        $endPrev = time() - $days * 86400;
        $startPrev = $endPrev - $days * 86400;
        $prevDeals = array_values(array_filter($all, static function (array $d) use ($startPrev, $endPrev): bool {
            if (empty($d['date_create'])) {
                return false;
            }
            $ts = strtotime((string) $d['date_create']);
            return $ts !== false && $ts >= $startPrev && $ts < $endPrev;
        }));

        $won = count(array_filter($prevDeals, static fn ($d) => self::isWon($d['stage_id'] ?? null)));
        $lost = count(array_filter($prevDeals, static fn ($d) => self::isLost($d['stage_id'] ?? null)));
        $open = count($prevDeals) - $won - $lost;
        $conversion = count($prevDeals) ? round(($won / count($prevDeals)) * 1000) / 10 : 0.0;

        $previous = [
            'dealCount' => count($prevDeals),
            'wonTotal' => $won,
            'lostTotal' => $lost,
            'openTotal' => $open,
            'conversion' => $conversion,
        ];
        $delta = [
            'deals' => (int) ($current['dealCount'] ?? count($current['deals'])) - $previous['dealCount'],
            'won' => (int) $current['wonTotal'] - $previous['wonTotal'],
            'lost' => (int) $current['lostTotal'] - $previous['lostTotal'],
            'conversion' => round(((float) $current['conversion'] - $previous['conversion']) * 10) / 10,
        ];

        return [
            'current' => [
                'dealCount' => (int) ($current['dealCount'] ?? count($current['deals'])),
                'wonTotal' => (int) $current['wonTotal'],
                'lostTotal' => (int) $current['lostTotal'],
                'openTotal' => (int) $current['openTotal'],
                'conversion' => (float) $current['conversion'],
            ],
            'previous' => $previous,
            'delta' => $delta,
            'prevLabel' => 'Poprzednie ' . $days . ' dni',
        ];
    }
}
