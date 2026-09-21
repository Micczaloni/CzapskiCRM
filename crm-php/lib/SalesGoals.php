<?php
declare(strict_types=1);

namespace Crm;

final class SalesGoals
{
    public static function yearMonth(?string $ym = null): string
    {
        if ($ym && preg_match('/^\d{4}-\d{2}$/', $ym)) {
            return $ym;
        }
        return date('Y-m');
    }

    /** @return array{user_email:string,year_month:string,target_leads:int,target_won:int}|null */
    public static function get(string $email, ?string $ym = null): ?array
    {
        $ym = self::yearMonth($ym);
        $st = Db::pdo()->prepare(
            'SELECT user_email, year_month, target_leads, target_won FROM sales_goals WHERE user_email = ? AND year_month = ?'
        );
        $st->execute([strtolower(trim($email)), $ym]);
        $row = $st->fetch();
        return $row ?: null;
    }

    public static function upsert(string $email, string $ym, int $targetLeads, int $targetWon): void
    {
        $email = strtolower(trim($email));
        $ym = self::yearMonth($ym);
        $st = Db::pdo()->prepare(
            'INSERT INTO sales_goals (user_email, year_month, target_leads, target_won) VALUES (?,?,?,?)
             ON CONFLICT(user_email, year_month) DO UPDATE SET
               target_leads = excluded.target_leads,
               target_won = excluded.target_won'
        );
        $st->execute([$email, $ym, max(0, $targetLeads), max(0, $targetWon)]);
    }

    /** @return list<array<string,mixed>> */
    public static function listForMonth(?string $ym = null): array
    {
        $ym = self::yearMonth($ym);
        $st = Db::pdo()->prepare(
            'SELECT * FROM sales_goals WHERE year_month = ? ORDER BY user_email'
        );
        $st->execute([$ym]);
        return $st->fetchAll() ?: [];
    }

    /**
     * Ranking handlowców w okresie (dni lub bieżący miesiąc).
     * @return list<array{email:string,leads:int,won:int}>
     */
    public static function ranking(int $periodDays = 30): array
    {
        $pdo = Db::pdo();
        $sql = "SELECT lower(trim(IFNULL(partner_email,''))) AS email, COUNT(*) AS leads,
                       SUM(CASE WHEN stage_id LIKE '%WON%' OR stage_id LIKE '%PROCESSED%' THEN 1 ELSE 0 END) AS won
                FROM deals
                WHERE partner_email IS NOT NULL AND trim(partner_email) != ''";
        $params = [];
        if ($periodDays > 0) {
            $sql .= ' AND date_create >= ?';
            $params[] = date('c', time() - $periodDays * 86400);
        }
        $sql .= ' GROUP BY lower(trim(partner_email)) ORDER BY leads DESC LIMIT 50';
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $out = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $out[] = [
                'email' => (string) $row['email'],
                'leads' => (int) $row['leads'],
                'won' => (int) $row['won'],
            ];
        }
        return $out;
    }

    /** @return array{leads:int,won:int} */
    public static function progressForUser(string $email, ?string $ym = null): array
    {
        $email = strtolower(trim($email));
        $ym = self::yearMonth($ym);
        $start = $ym . '-01';
        $end = date('Y-m-d', strtotime($start . ' +1 month'));
        $st = Db::pdo()->prepare(
            "SELECT COUNT(*) AS leads,
                    SUM(CASE WHEN stage_id LIKE '%WON%' OR stage_id LIKE '%PROCESSED%' THEN 1 ELSE 0 END) AS won
             FROM deals
             WHERE lower(IFNULL(partner_email,'')) = ?
               AND date_create >= ? AND date_create < ?"
        );
        $st->execute([$email, $start . 'T00:00:00', $end . 'T00:00:00']);
        $row = $st->fetch() ?: [];
        return ['leads' => (int) ($row['leads'] ?? 0), 'won' => (int) ($row['won'] ?? 0)];
    }
}
