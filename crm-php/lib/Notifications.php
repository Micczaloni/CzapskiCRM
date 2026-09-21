<?php
declare(strict_types=1);

namespace Crm;

final class Notifications
{
    /** @return list<array<string,mixed>> */
    public static function historyFromCache(string $userEmail, bool $seeAll, int $limit = 80, bool $includeUnassigned = false): array
    {
        $items = [];
        $monthAgo = time() - 30 * 86400;
        $deals = Db::listDealsForUser($userEmail, $seeAll, null, null, $includeUnassigned);
        usort($deals, static fn ($a, $b) => strcmp(
            (string) ($b['date_modify'] ?? $b['date_create'] ?? ''),
            (string) ($a['date_modify'] ?? $a['date_create'] ?? '')
        ));

        foreach (array_slice($deals, 0, 60) as $d) {
            $created = isset($d['date_create']) ? strtotime((string) $d['date_create']) : false;
            if ($created === false || $created < $monthAgo) {
                continue;
            }
            $dealId = (int) ($d['id'] ?? 0);
            $slug = Pipelines::slugForTitle($d['title'] ?? null);
            $partnerEmpty = trim((string) ($d['partner_email'] ?? '')) === '';
            $isWwwNew = $slug === 'www' && $partnerEmpty;
            $items[] = [
                'id' => 'deal-' . $dealId,
                'type' => 'new_deal',
                'dealId' => $dealId,
                'title' => (string) ($d['title'] ?? ('Lead #' . $dealId)),
                'preview' => $isWwwNew
                    ? 'Nowy lead ze strony WWW — do przydzielenia'
                    : 'Nowy lead przypisany do Twojego konta',
                'date' => $d['date_create'] ?? null,
                'read' => true,
                'pipelineSlug' => $slug,
                'href' => Pipelines::dealAppHref($d['title'] ?? null, $dealId, $d['partner_email'] ?? null),
            ];
        }

        foreach (Db::listUnreadDeals($userEmail, 30) as $row) {
            $dealId = (int) ($row['deal_id'] ?? 0);
            $slug = Pipelines::slugForTitle($row['title'] ?? null);
            $n = (int) ($row['unread_count'] ?? 0);
            $partnerEmpty = trim((string) ($row['partner_email'] ?? '')) === '';
            $isWwwNew = $slug === 'www' && $partnerEmpty;
            $items[] = [
                'id' => 'cache-' . $dealId,
                'type' => $isWwwNew ? 'new_deal' : 'comment',
                'dealId' => $dealId,
                'title' => (string) ($row['title'] ?? ('Lead #' . $dealId)),
                'preview' => $isWwwNew
                    ? 'Nowy lead ze strony WWW — do przydzielenia'
                    : ($n > 1
                        ? $n . ' nieprzeczytanych komentarzy - kliknij, aby otworzyć'
                        : 'Nieprzeczytany komentarz - kliknij, aby otworzyć'),
                'date' => $row['updated_at'] ?? ($row['date_modify'] ?? null),
                'read' => false,
                'pipelineSlug' => $slug,
                'href' => Pipelines::dealAppHref($row['title'] ?? null, $dealId, $row['partner_email'] ?? null, !$isWwwNew),
                'cached' => true,
            ];
        }

        // Digest: leady bez ruchu (SLA) — już scoped przez listDealsForUser
        $staleDays = max(1, (int) Config::get('SLA_STALE_DAYS', '14'));
        $cutoff = date('c', time() - $staleDays * 86400);
        $staleCount = 0;
        foreach (array_slice($deals, 0, 200) as $d) {
            $mod = (string) ($d['date_modify'] ?? $d['date_create'] ?? '');
            if ($mod === '' || $mod >= $cutoff) {
                continue;
            }
            $bare = strtoupper((string) ($d['stage_id'] ?? ''));
            if (str_contains($bare, ':')) {
                $bare = explode(':', $bare, 2)[1];
            }
            if (in_array($bare, ['WON', 'LOSE', 'LOST', 'JUNK'], true)) {
                continue;
            }
            $staleCount++;
            if ($staleCount <= 8) {
                $dealId = (int) ($d['id'] ?? 0);
                $items[] = [
                    'id' => 'stale-' . $dealId,
                    'type' => 'stale_deal',
                    'dealId' => $dealId,
                    'title' => 'Lead bez ruchu #' . $dealId,
                    'preview' => 'Brak aktywności od ponad ' . $staleDays . ' dni',
                    'date' => $mod,
                    'read' => false,
                    'pipelineSlug' => Pipelines::slugForTitle($d['title'] ?? null),
                    'href' => Pipelines::dealAppHref($d['title'] ?? null, $dealId, $d['partner_email'] ?? null),
                ];
            }
        }
        if ($staleCount > 8) {
            $items[] = [
                'id' => 'stale-digest',
                'type' => 'digest',
                'dealId' => null,
                'title' => 'Digest: leady bez ruchu',
                'preview' => $staleCount . ' leadów stoi dłużej niż ' . $staleDays . ' dni',
                'date' => date('c'),
                'read' => false,
                'href' => '/deals',
            ];
        }

        foreach (self::installSoonDigestItems($userEmail, $seeAll, 20) as $inst) {
            $items[] = $inst;
        }

        usort($items, static function (array $a, array $b): int {
            $da = !empty($a['date']) ? strtotime((string) $a['date']) : 0;
            $db = !empty($b['date']) ? strtotime((string) $b['date']) : 0;
            return $db <=> $da;
        });

        return array_slice($items, 0, $limit);
    }

    /** Nieprzeczytane komentarze z cache (dropdown dzwonka). @return list<array<string,mixed>> */
    public static function unreadFromCache(string $userEmail, int $limit = 20, bool $seeAll = false): array
    {
        $items = [];
        foreach (Db::listUnreadDeals($userEmail, $limit) as $row) {
            $dealId = (int) ($row['deal_id'] ?? 0);
            if ($dealId <= 0) {
                continue;
            }
            $slug = Pipelines::slugForTitle($row['title'] ?? null);
            $n = (int) ($row['unread_count'] ?? 0);
            $partnerEmpty = trim((string) ($row['partner_email'] ?? '')) === '';
            $isWwwNew = $slug === 'www' && $partnerEmpty;
            $items[] = [
                'dealId' => $dealId,
                'commentId' => 0,
                'title' => (string) ($row['title'] ?? ('Lead #' . $dealId)),
                'preview' => $isWwwNew
                    ? 'Nowy lead ze strony WWW'
                    : ($n > 1
                        ? $n . ' nieprzeczytanych komentarzy'
                        : 'Nieprzeczytany komentarz'),
                'date' => $row['updated_at'] ?? ($row['date_modify'] ?? null),
                'unread' => max(1, $n),
                'href' => Pipelines::dealAppHref($row['title'] ?? null, $dealId, $row['partner_email'] ?? null, !$isWwwNew),
                'pipelineSlug' => $slug,
            ];
        }

        foreach (self::installSoonDigestItems($userEmail, $seeAll, 3) as $inst) {
            $items[] = [
                'dealId' => (int) ($inst['dealId'] ?? 0),
                'commentId' => 0,
                'title' => (string) ($inst['title'] ?? ''),
                'preview' => (string) ($inst['preview'] ?? ''),
                'date' => $inst['date'] ?? date('c'),
                'unread' => 1,
                'href' => (string) ($inst['href'] ?? '/montaze'),
                'pipelineSlug' => $inst['pipelineSlug'] ?? null,
            ];
        }

        return array_slice($items, 0, $limit);
    }

    /**
     * Montaże jutro — tylko dla ról z dostępem do harmonogramu (seeAll)
     * albo (partner) wyłącznie własne leady, bez cudzych adresów.
     *
     * @return list<array<string,mixed>>
     */
    private static function installSoonDigestItems(string $userEmail, bool $seeAll, int $max): array
    {
        $from = date('Y-m-d', time() + 86400) . ' 00:00:00';
        $to = date('Y-m-d', time() + 86400) . ' 23:59:59';
        $out = [];
        try {
            $jobs = InstallJobs::listRange($from, $to, '');
            if (!$seeAll) {
                // Partner: tylko montaże powiązane z jego dealami (jak /api/mapa)
                $deals = Db::listDealsForUser($userEmail, false, null, null, false);
                $allowed = [];
                foreach ($deals as $d) {
                    $did = (int) ($d['id'] ?? 0);
                    if ($did > 0) {
                        $allowed[$did] = $d;
                    }
                }
                $jobs = array_values(array_filter(
                    $jobs,
                    static function (array $job) use ($allowed): bool {
                        $did = (int) ($job['deal_id'] ?? 0);
                        return $did > 0 && isset($allowed[$did]);
                    }
                ));
            } else {
                $allowed = [];
            }

            $n = 0;
            foreach ($jobs as $job) {
                if ($n >= $max) {
                    break;
                }
                $jid = (int) ($job['id'] ?? 0);
                $dealId = (int) ($job['deal_id'] ?? 0);
                $when = (string) ($job['scheduled_at'] ?? '');
                // Adres pełny tylko dla biura (canSeeAll); partner — termin + link do własnego leada
                if ($seeAll) {
                    $preview = trim($when . (!empty($job['address']) ? ' · ' . (string) $job['address'] : ''));
                    $href = '/montaze';
                } else {
                    $deal = $allowed[$dealId] ?? null;
                    $preview = trim($when . ($dealId > 0 ? ' · Lead #' . $dealId : ''));
                    $href = $dealId > 0
                        ? Pipelines::dealAppHref(
                            (string) ($deal['title'] ?? ''),
                            $dealId,
                            $userEmail
                        )
                        : '/kalendarz';
                }
                $out[] = [
                    'id' => 'inst-' . $jid,
                    'type' => 'install_soon',
                    'dealId' => $dealId > 0 ? $dealId : null,
                    'title' => 'Montaż jutro: ' . (string) ($job['title'] ?? ('#' . $jid)),
                    'preview' => $preview,
                    'date' => $job['scheduled_at'] ?? date('c'),
                    'read' => false,
                    'href' => $href,
                    'pipelineSlug' => null,
                ];
                $n++;
            }
        } catch (\Throwable) {
            /* ignore */
        }
        return $out;
    }
}
