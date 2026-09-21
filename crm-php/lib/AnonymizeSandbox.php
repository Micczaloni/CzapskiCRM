<?php
declare(strict_types=1);

namespace Crm;

use PDO;

/**
 * Przygotowanie kopii bazy CRM do testów QA — bez prawdziwych danych osobowych (RODO).
 *
 * Tryby:
 *  - demo  — syntetyczne dane (imiona, telefony @example.test); zachowuje strukturę lejka
 *  - deep  — pełna anonimizacja art. 17 (DealLifecycle::anonymize) — teksty [redacted]
 */
final class AnonymizeSandbox
{
    public const MODE_DEMO = 'demo';
    public const MODE_DEEP = 'deep';

    /** @var list<string> */
    private const FIRST_NAMES = [
        'Jan', 'Anna', 'Piotr', 'Katarzyna', 'Tomasz', 'Magdalena', 'Michał', 'Agnieszka',
        'Krzysztof', 'Joanna', 'Andrzej', 'Monika', 'Paweł', 'Ewa', 'Marcin', 'Aleksandra',
    ];

    /** @var list<string> */
    private const LAST_NAMES = [
        'Kowalski', 'Nowak', 'Wiśniewski', 'Wójcik', 'Kowalczyk', 'Kamiński', 'Lewandowski',
        'Zieliński', 'Szymański', 'Woźniak', 'Dąbrowski', 'Kozłowski', 'Jankowski', 'Mazur',
    ];

    /** @var list<string> */
    private const CITIES = [
        'Warszawa', 'Kraków', 'Gdańsk', 'Wrocław', 'Poznań', 'Łódź', 'Katowice', 'Lublin',
    ];

    /** @var list<string> */
    private const LOG_TABLES = [
        'audit_events',
        'rodo_access_log',
        'rodo_consents',
        'rodo_subject_requests',
        'rodo_processing_blocks',
        'rodo_breaches',
        'server_event_log',
        'password_resets',
        'mail_messages',
        'bitrix_error_log',
        'user_activities',
        'deal_unread_cache',
        'news_reads',
        'sla_reminders_sent',
    ];

    /**
     * @param array{
     *   mode?:string,
     *   password?:string,
     *   tester_email?:string,
     *   keep_user_count?:int
     * } $options
     * @return array{ok:bool,stats:array<string,int>,warnings:list<string>,accounts:list<array{email:string,role:string,password:string}>}
     */
    public static function run(string $dbFile, array $options = []): array
    {
        $mode = strtolower(trim((string) ($options['mode'] ?? self::MODE_DEMO)));
        if (!in_array($mode, [self::MODE_DEMO, self::MODE_DEEP], true)) {
            throw new \InvalidArgumentException('Nieznany tryb: ' . $mode);
        }

        $password = (string) ($options['password'] ?? 'Test-CRM-2026!');
        if (strlen($password) < 8) {
            throw new \InvalidArgumentException('Hasło testowe musi mieć min. 8 znaków.');
        }

        $stats = [
            'deals' => 0,
            'contacts' => 0,
            'comments' => 0,
            'users' => 0,
            'log_rows_deleted' => 0,
            'files_removed' => 0,
        ];
        $warnings = [];

        $pdo = self::ensureSchemas($dbFile);
        $stats['log_rows_deleted'] = self::truncateLogTables($pdo);
        $stats['files_removed'] = self::purgeDealFiles($pdo);

        if ($mode === self::MODE_DEEP) {
            $stats['deals'] = self::deepAnonymizeAllDeals($pdo);
            $stats['contacts'] = self::countTable($pdo, 'contacts');
        } else {
            $demo = self::applyDemoData($pdo);
            $stats = array_merge($stats, $demo);
        }

        $accounts = self::resetTestUsers($pdo, $password, (string) ($options['tester_email'] ?? 'tester@example.com'));
        $stats['users'] = count($accounts);
        self::remapUserReferences($pdo, $accounts);
        self::stampSandbox($pdo, $mode);

        return [
            'ok' => true,
            'stats' => $stats,
            'warnings' => $warnings,
            'accounts' => $accounts,
        ];
    }

    public static function openPdo(string $dbFile): PDO
    {
        if (!is_file($dbFile)) {
            throw new \RuntimeException('Brak pliku bazy: ' . $dbFile);
        }
        if (substr((string) file_get_contents($dbFile, false, null, 0, 16), 0, 6) !== 'SQLite') {
            throw new \RuntimeException('Plik nie wygląda na bazę SQLite: ' . $dbFile);
        }
        $pdo = new PDO('sqlite:' . $dbFile, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA journal_mode=WAL;');
        $pdo->exec('PRAGMA busy_timeout=8000;');
        return $pdo;
    }

    public static function copyDatabase(string $source, string $dest): void
    {
        if (!is_file($source)) {
            throw new \RuntimeException('Źródło nie istnieje: ' . $source);
        }
        $dir = dirname($dest);
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        if (!copy($source, $dest)) {
            throw new \RuntimeException('Nie udało się skopiować bazy do: ' . $dest);
        }
        chmod($dest, 0600);
    }

    private static function ensureSchemas(string $dbFile): PDO
    {
        $pdo = Db::connectFile($dbFile);
        FeatureSchema::migrate();
        Rodo::ensureSchema();
        return $pdo;
    }

    private static function truncateLogTables(PDO $pdo): int
    {
        $total = 0;
        foreach (self::LOG_TABLES as $table) {
            try {
                $before = self::countTable($pdo, $table);
                $pdo->exec('DELETE FROM ' . $table);
                $total += $before;
            } catch (\Throwable) {
                // tabela opcjonalna
            }
        }
        try {
            $pdo->exec("DELETE FROM field_history");
            $pdo->exec("DELETE FROM deal_timeline");
        } catch (\Throwable) {
        }
        return $total;
    }

    private static function purgeDealFiles(PDO $pdo): int
    {
        try {
            $n = self::countTable($pdo, 'deal_files');
            $pdo->exec('DELETE FROM deal_files');
            return $n;
        } catch (\Throwable) {
            return 0;
        }
    }

    private static function deepAnonymizeAllDeals(PDO $pdo): int
    {
        $ids = $pdo->query('SELECT id FROM deals WHERE COALESCE(anonymized, 0) = 0 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $n = 0;
        foreach ($ids as $id) {
            $dealId = (int) $id;
            if ($dealId <= 0) {
                continue;
            }
            try {
                DealLifecycle::anonymize($dealId, 'sandbox-cli');
                $n++;
            } catch (\Throwable) {
                // pomijaj uszkodzone rekordy
            }
        }
        return $n;
    }

    /** @return array{deals:int,contacts:int,comments:int} */
    private static function applyDemoData(PDO $pdo): array
    {
        $contacts = 0;
        $st = $pdo->query('SELECT id FROM contacts ORDER BY id');
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $cid) {
            $id = (int) $cid;
            if ($id <= 0) {
                continue;
            }
            $name = self::fakeName($id);
            $phone = self::fakePhone($id);
            $email = 'lead' . $id . '@example.test';
            $city = self::CITIES[$id % count(self::CITIES)];
            $address = 'ul. Testowa ' . (($id % 90) + 1) . '/' . (($id % 12) + 1);

            $sql = 'UPDATE contacts SET name = ?, phone = ?, email = ?';
            $params = [$name, $phone, $email];
            if (self::hasColumn($pdo, 'contacts', 'city')) {
                $sql .= ', city = ?';
                $params[] = $city;
            }
            if (self::hasColumn($pdo, 'contacts', 'address')) {
                $sql .= ', address = ?';
                $params[] = $address;
            }
            if (self::hasColumn($pdo, 'contacts', 'lat')) {
                $sql .= ', lat = NULL, lng = NULL';
            }
            $sql .= ' WHERE id = ?';
            $params[] = $id;
            $pdo->prepare($sql)->execute($params);
            $contacts++;
        }

        $deals = 0;
        $st = $pdo->query('SELECT id, contact_id, custom_fields FROM deals ORDER BY id');
        foreach ($st->fetchAll() ?: [] as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $cid = (int) ($row['contact_id'] ?? 0);
            $title = $cid > 0
                ? 'Lead #' . $id . ' — ' . self::fakeName($cid)
                : 'Lead testowy #' . $id;
            $fields = json_decode((string) ($row['custom_fields'] ?? '{}'), true);
            if (!is_array($fields)) {
                $fields = [];
            }
            foreach ($fields as $k => $v) {
                if (!is_string($v) || $v === '') {
                    continue;
                }
                $lk = strtolower((string) $k);
                if (str_contains($lk, 'email') || str_contains($lk, 'mail')) {
                    $fields[$k] = 'pole' . $id . '@example.test';
                } elseif (str_contains($lk, 'phone') || str_contains($lk, 'tel')) {
                    $fields[$k] = self::fakePhone($id + crc32((string) $k));
                } elseif (str_contains($lk, 'nip')) {
                    $fields[$k] = self::fakeNip($id);
                } elseif (str_contains($lk, 'name') || str_contains($lk, 'imie') || str_contains($lk, 'nazw')) {
                    $fields[$k] = self::fakeName($id + crc32((string) $k));
                } elseif (str_contains($lk, 'address') || str_contains($lk, 'adres') || str_contains($lk, 'city') || str_contains($lk, 'miasto')) {
                    $fields[$k] = '[dane testowe]';
                } elseif (mb_strlen($v) > 3) {
                    $fields[$k] = '[treść testowa]';
                }
            }

            $pdo->prepare(
                'UPDATE deals SET title = ?, custom_fields = ?, offer_price = ?, offer_power = ?, offer_terms = ?,
                 www_claim_by = NULL, www_claim_at = NULL, anonymized = 0 WHERE id = ?'
            )->execute([
                $title,
                json_encode($fields, JSON_UNESCAPED_UNICODE),
                (string) (5000 + ($id % 50) * 500),
                (string) (3 + ($id % 12)),
                'Warunki testowe — sandbox QA',
                $id,
            ]);
            $deals++;
        }

        $comments = 0;
        try {
            $st = $pdo->prepare(
                "UPDATE deal_comments SET body = ?, author_email = 'tester@example.com', author_name = 'Tester QA'
                 WHERE id = ?"
            );
            $rows = $pdo->query('SELECT id FROM deal_comments')->fetchAll(PDO::FETCH_COLUMN) ?: [];
            foreach ($rows as $rid) {
                $st->execute(['Komentarz testowy #' . (int) $rid, (int) $rid]);
                $comments++;
            }
        } catch (\Throwable) {
        }

        try {
            $pdo->exec("UPDATE deal_tasks SET description = '[zadanie testowe]' WHERE description IS NOT NULL AND description != ''");
            $pdo->exec("UPDATE install_jobs SET address = '[adres testowy]', notes = '[notatka testowa]'");
        } catch (\Throwable) {
        }

        return ['deals' => $deals, 'contacts' => $contacts, 'comments' => $comments];
    }

    /**
     * @return list<array{email:string,role:string,password:string,name:string}>
     */
    private static function resetTestUsers(PDO $pdo, string $password, string $testerEmail): array
    {
        $testerEmail = strtolower(trim($testerEmail));
        if ($testerEmail === '' || !filter_var($testerEmail, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Nieprawidłowy e-mail testera.');
        }

        $accounts = [
            ['email' => $testerEmail, 'role' => 'koordynator', 'name' => 'Tester QA'],
            ['email' => 'sales@example.com', 'role' => 'handlowiec', 'name' => 'Jan Handlowiec'],
            ['email' => 'admin@example.com', 'role' => 'admin', 'name' => 'Admin Test'],
        ];

        $pdo->exec('DELETE FROM users');
        $hash = Password::hash($password);
        $ins = $pdo->prepare(
            'INSERT INTO users (email, display_name, role, login, password_hash, is_active, must_change_password,
             totp_enabled, totp_secret, totp_backup_hashes, session_version)
             VALUES (?,?,?,?,?,1,0,0,NULL,NULL,1)'
        );

        $out = [];
        foreach ($accounts as $acc) {
            $email = strtolower($acc['email']);
            $ins->execute([$email, $acc['name'], $acc['role'], $email, $hash]);
            $out[] = [
                'email' => $email,
                'role' => $acc['role'],
                'password' => $password,
                'name' => $acc['name'],
            ];
        }

        return $out;
    }

    /** @param list<array{email:string,role:string}> $accounts */
    private static function remapUserReferences(PDO $pdo, array $accounts): void
    {
        $handlowiec = 'sales@example.com';
        $koordynator = $accounts[0]['email'] ?? 'tester@example.com';

        $pdo->prepare(
            "UPDATE deals SET partner_email = CASE
                WHEN partner_email IS NULL OR TRIM(partner_email) = '' THEN partner_email
                WHEN LOWER(partner_email) LIKE '%bok%' OR LOWER(partner_email) LIKE '%biuro%' THEN ?
                ELSE ?
             END"
        )->execute([$koordynator, $handlowiec]);

        try {
            $pdo->exec("UPDATE saved_views SET user_email = '$handlowiec'");
        } catch (\Throwable) {
        }
    }

    private static function stampSandbox(PDO $pdo, string $mode): void
    {
        try {
            $pdo->exec('CREATE TABLE IF NOT EXISTS app_meta (key TEXT PRIMARY KEY, value TEXT)');
            $now = date('c');
            $st = $pdo->prepare('INSERT OR REPLACE INTO app_meta (key, value) VALUES (?, ?)');
            $st->execute(['sandbox_mode', $mode]);
            $st->execute(['sandbox_created_at', $now]);
            $st->execute(['sandbox_warning', 'KOPIA TESTOWA — brak prawdziwych danych osobowych']);
        } catch (\Throwable) {
        }
    }

    private static function fakeName(int $seed): string
    {
        $f = self::FIRST_NAMES[$seed % count(self::FIRST_NAMES)];
        $l = self::LAST_NAMES[($seed * 7) % count(self::LAST_NAMES)];
        return $f . ' ' . $l;
    }

    private static function fakePhone(int $seed): string
    {
        $n = 500000000 + ($seed * 7919) % 499999999;
        $s = str_pad((string) $n, 9, '0', STR_PAD_LEFT);
        return '+48 ' . substr($s, 0, 3) . ' ' . substr($s, 3, 3) . ' ' . substr($s, 6, 3);
    }

    private static function fakeNip(int $seed): string
    {
        $base = str_pad((string) (1000000000 + ($seed * 12345) % 8999999999), 10, '0', STR_PAD_LEFT);
        return substr($base, 0, 3) . '-' . substr($base, 3, 3) . '-' . substr($base, 6, 2) . '-' . substr($base, 8, 2);
    }

    private static function countTable(PDO $pdo, string $table): int
    {
        try {
            return (int) $pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
        } catch (\Throwable) {
            return 0;
        }
    }

    private static function hasColumn(PDO $pdo, string $table, string $column): bool
    {
        static $cache = [];
        $key = $table . '.' . $column;
        if (isset($cache[$key])) {
            return $cache[$key];
        }
        try {
            $st = $pdo->query('PRAGMA table_info(' . $table . ')');
            foreach ($st->fetchAll() ?: [] as $row) {
                if (($row['name'] ?? '') === $column) {
                    return $cache[$key] = true;
                }
            }
        } catch (\Throwable) {
        }
        return $cache[$key] = false;
    }
}
