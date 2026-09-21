<?php
declare(strict_types=1);

namespace Crm;

use PDO;

final class Db
{
    private static ?PDO $pdo = null;

    public static function init(): void
    {
        self::pdo();
    }

    /** Close PDO so next pdo() reopens (after Backup::restore replaces the DB file). */
    public static function resetConnection(): void
    {
        self::$pdo = null;
    }

    /**
     * Otwórz wskazany plik SQLite i uruchom migracje (skrypty CLI / sandbox QA).
     */
    public static function connectFile(string $file): PDO
    {
        self::resetConnection();
        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        self::$pdo = new PDO('sqlite:' . $file, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        self::$pdo->exec('PRAGMA journal_mode=WAL;');
        self::$pdo->exec('PRAGMA busy_timeout=8000;');
        self::migrate();
        if (is_file($file)) {
            @chmod($file, 0600);
        }
        return self::$pdo;
    }

    /**
     * Wstrzyknij zewnętrzne PDO — tylko do testów jednostkowych/integracyjnych.
     * Nie używaj w produkcji.
     * @internal
     */
    public static function injectPdo(PDO $pdo): void
    {
        if (!defined('CRM_TEST_MODE')) {
            throw new \LogicException('Db::injectPdo() dostępne tylko w trybie testowym (CRM_TEST_MODE)');
        }
        self::$pdo = $pdo;
    }

    public static function pdo(): PDO
    {
        if (self::$pdo) {
            return self::$pdo;
        }
        $dir = Config::dataDir();
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        @chmod($dir, 0700);
        $file = $dir . '/crm.sqlite';
        self::$pdo = new PDO('sqlite:' . $file, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        if (is_file($file)) {
            @chmod($file, 0600);
        }
        self::$pdo->exec('PRAGMA journal_mode=WAL;');
        self::$pdo->exec('PRAGMA busy_timeout=8000;');
        self::migrate();
        return self::$pdo;
    }

    private static function migrate(): void
    {
        self::$pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS users (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  email TEXT NOT NULL UNIQUE,
  display_name TEXT,
  role TEXT NOT NULL DEFAULT 'handlowiec',
  login TEXT,
  password_hash TEXT
);
CREATE TABLE IF NOT EXISTS deals (
  id INTEGER PRIMARY KEY,
  title TEXT,
  stage_id TEXT,
  opportunity REAL,
  currency_id TEXT,
  contact_id INTEGER,
  assigned_by_id INTEGER,
  date_create TEXT,
  date_modify TEXT,
  partner_email TEXT,
  custom_fields TEXT,
  sync_time TEXT
);
CREATE INDEX IF NOT EXISTS idx_deals_partner ON deals(partner_email);
CREATE INDEX IF NOT EXISTS idx_deals_title ON deals(title);
CREATE TABLE IF NOT EXISTS sync_status (
  sync_type TEXT PRIMARY KEY,
  last_sync TEXT,
  status TEXT,
  total_records INTEGER,
  error_message TEXT
);
CREATE TABLE IF NOT EXISTS field_schema (
  field_id TEXT PRIMARY KEY,
  field_label TEXT,
  field_type TEXT,
  enum_values TEXT,
  sync_time TEXT
);
CREATE TABLE IF NOT EXISTS contacts (
  id INTEGER PRIMARY KEY,
  name TEXT,
  phone TEXT,
  email TEXT,
  sync_time TEXT
);
CREATE TABLE IF NOT EXISTS audit_events (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_email TEXT NOT NULL,
  deal_id INTEGER,
  action TEXT NOT NULL,
  field_id TEXT,
  old_value TEXT,
  new_value TEXT,
  meta TEXT,
  created_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS drive_links (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  title TEXT NOT NULL,
  url TEXT NOT NULL,
  category TEXT NOT NULL DEFAULT 'dysk',
  program TEXT,
  description TEXT,
  created_by TEXT,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS bitrix_error_log (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  kind TEXT NOT NULL,
  method TEXT,
  message TEXT NOT NULL,
  meta TEXT,
  created_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS deal_unread_cache (
  user_email TEXT NOT NULL,
  deal_id INTEGER NOT NULL,
  unread_count INTEGER NOT NULL DEFAULT 0,
  updated_at TEXT NOT NULL,
  PRIMARY KEY (user_email, deal_id)
);
CREATE TABLE IF NOT EXISTS saved_views (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_email TEXT NOT NULL,
  name TEXT NOT NULL,
  pipeline TEXT,
  query_json TEXT NOT NULL,
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_saved_views_user ON saved_views(user_email);
CREATE TABLE IF NOT EXISTS user_activities (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_email TEXT NOT NULL,
  client_name TEXT NOT NULL DEFAULT '',
  start_date TEXT,
  nip TEXT DEFAULT '',
  postal_code TEXT DEFAULT '',
  city TEXT DEFAULT '',
  address TEXT,
  contact_person TEXT DEFAULT '',
  position TEXT DEFAULT '',
  email TEXT DEFAULT '',
  phone TEXT DEFAULT '',
  first_contact_flag INTEGER NOT NULL DEFAULT 0,
  first_contact_date TEXT,
  meeting_flag INTEGER NOT NULL DEFAULT 0,
  meeting_date TEXT,
  client_decision_flag INTEGER NOT NULL DEFAULT 0,
  client_decision_date TEXT,
  client_decision_result TEXT DEFAULT '',
  survey_nda_fv_flag INTEGER NOT NULL DEFAULT 0,
  survey_nda_fv_date TEXT,
  concept_quote_flag INTEGER NOT NULL DEFAULT 0,
  concept_quote_date TEXT,
  offer_flag INTEGER NOT NULL DEFAULT 0,
  offer_date TEXT,
  acceptance_flag INTEGER NOT NULL DEFAULT 0,
  acceptance_date TEXT,
  acceptance_result TEXT DEFAULT '',
  clean_air_agreement_flag INTEGER NOT NULL DEFAULT 0,
  clean_air_agreement_date TEXT,
  pv_contract_flag INTEGER NOT NULL DEFAULT 0,
  pv_contract_date TEXT,
  electricity_gas_contract_flag INTEGER NOT NULL DEFAULT 0,
  electricity_gas_contract_date TEXT,
  negotiation_notes_1 TEXT,
  negotiation_notes_2 TEXT,
  negotiation_notes_3 TEXT,
  employee_display_name TEXT DEFAULT '',
  created_at TEXT NOT NULL,
  updated_at TEXT
);
CREATE INDEX IF NOT EXISTS idx_activities_user ON user_activities(user_email);
CREATE TABLE IF NOT EXISTS news_reads (
  user_email TEXT NOT NULL,
  news_id TEXT NOT NULL,
  read_at TEXT NOT NULL,
  PRIMARY KEY (user_email, news_id)
);
CREATE TABLE IF NOT EXISTS server_event_log (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  level TEXT NOT NULL,
  category TEXT NOT NULL,
  message TEXT NOT NULL,
  meta TEXT,
  user_email TEXT,
  ip TEXT,
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_server_event_log_created ON server_event_log(created_at);
CREATE INDEX IF NOT EXISTS idx_server_event_log_level ON server_event_log(level);
CREATE INDEX IF NOT EXISTS idx_server_event_log_category ON server_event_log(category);
CREATE INDEX IF NOT EXISTS idx_audit_created ON audit_events(created_at);
CREATE INDEX IF NOT EXISTS idx_audit_deal ON audit_events(deal_id);
CREATE INDEX IF NOT EXISTS idx_deals_contact ON deals(contact_id);
CREATE INDEX IF NOT EXISTS idx_deals_stage ON deals(stage_id);
CREATE INDEX IF NOT EXISTS idx_deals_modify ON deals(date_modify);
CREATE INDEX IF NOT EXISTS idx_deals_partner_modify ON deals(partner_email, date_modify);
CREATE TABLE IF NOT EXISTS password_resets (
  email TEXT NOT NULL,
  token_hash TEXT NOT NULL UNIQUE,
  expires_at TEXT NOT NULL,
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_password_resets_email ON password_resets(email);
CREATE TABLE IF NOT EXISTS session_activity (
  jti TEXT PRIMARY KEY,
  email TEXT NOT NULL,
  last_seen_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_session_activity_email ON session_activity(email);
CREATE TABLE IF NOT EXISTS deal_comments (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  deal_id INTEGER NOT NULL,
  author_email TEXT NOT NULL,
  author_name TEXT,
  body TEXT NOT NULL,
  reply_to INTEGER,
  from_sales INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_deal_comments_deal ON deal_comments(deal_id, created_at);
CREATE TABLE IF NOT EXISTS deal_files (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  deal_id INTEGER NOT NULL,
  kind TEXT NOT NULL DEFAULT 'inne',
  original_name TEXT NOT NULL,
  stored_name TEXT NOT NULL,
  mime TEXT,
  size INTEGER NOT NULL DEFAULT 0,
  uploaded_by TEXT,
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_deal_files_deal ON deal_files(deal_id, created_at);
CREATE TABLE IF NOT EXISTS install_jobs (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  deal_id INTEGER,
  title TEXT NOT NULL,
  scheduled_at TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'planned',
  crew TEXT DEFAULT '',
  address TEXT DEFAULT '',
  notes TEXT DEFAULT '',
  created_by TEXT,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_install_jobs_when ON install_jobs(scheduled_at);
CREATE INDEX IF NOT EXISTS idx_install_jobs_deal ON install_jobs(deal_id);
SQL);
        self::ensureColumn('users', 'is_active', 'INTEGER NOT NULL DEFAULT 1');
        self::ensureColumn('users', 'session_version', 'INTEGER NOT NULL DEFAULT 1');
        self::ensureColumn('users', 'must_change_password', 'INTEGER NOT NULL DEFAULT 0');
        self::ensureColumn('users', 'totp_secret', 'TEXT');
        self::ensureColumn('users', 'totp_enabled', 'INTEGER NOT NULL DEFAULT 0');
        self::ensureColumn('users', 'totp_backup_hashes', 'TEXT');
        self::ensureColumn('users', 'totp_last_step', 'INTEGER NOT NULL DEFAULT 0');
        Rodo::ensureSchema();
        self::$pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS app_meta (
  key TEXT PRIMARY KEY,
  value TEXT NOT NULL DEFAULT '',
  updated_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS sales_goals (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_email TEXT NOT NULL,
  year_month TEXT NOT NULL,
  target_leads INTEGER NOT NULL DEFAULT 0,
  target_won INTEGER NOT NULL DEFAULT 0,
  UNIQUE(user_email, year_month)
);
CREATE TABLE IF NOT EXISTS reply_templates (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  title TEXT NOT NULL,
  body TEXT NOT NULL,
  created_by TEXT,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);
SQL);
        FeatureSchema::migrate();
    }

    private static function ensureColumn(string $table, string $column, string $ddl): void
    {
        $st = self::$pdo->query('PRAGMA table_info(' . $table . ')');
        $cols = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $cols[strtolower((string) ($row['name'] ?? ''))] = true;
        }
        if (!isset($cols[strtolower($column)])) {
            self::$pdo->exec('ALTER TABLE ' . $table . ' ADD COLUMN ' . $column . ' ' . $ddl);
        }
    }

    public static function ensureColumnPublic(string $table, string $column, string $ddl): void
    {
        self::pdo();
        self::ensureColumn($table, $column, $ddl);
    }

    /** @param array<string,mixed>|null $meta */
    public static function logServerEvent(
        string $level,
        string $category,
        string $message,
        ?array $meta = null,
        ?string $userEmail = null,
        ?string $ip = null
    ): void {
        $level = in_array($level, ['info', 'warn', 'error'], true) ? $level : 'info';
        $category = trim($category) !== '' ? trim($category) : 'system';
        $st = self::pdo()->prepare(
            'INSERT INTO server_event_log (level, category, message, meta, user_email, ip, created_at) VALUES (?,?,?,?,?,?,?)'
        );
        $st->execute([
            $level,
            $category,
            mb_substr(Pii::redact($message), 0, 4000),
            $meta !== null ? json_encode(Pii::scrubMeta($meta), JSON_UNESCAPED_UNICODE) : null,
            $userEmail !== null && $userEmail !== '' ? strtolower(trim($userEmail)) : null,
            $ip !== null && $ip !== '' ? $ip : null,
            date('c'),
        ]);
    }

    /**
     * @param array{level?:string,category?:string,q?:string,date?:string} $filters
     * @return list<array<string,mixed>>
     */
    public static function listServerEvents(int $limit = 50, int $offset = 0, array $filters = []): array
    {
        [$where, $params] = self::serverEventWhere($filters);
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);
        $sql = 'SELECT * FROM server_event_log' . $where . ' ORDER BY id DESC LIMIT ? OFFSET ?';
        $st = self::pdo()->prepare($sql);
        $i = 1;
        foreach ($params as $p) {
            $st->bindValue($i++, $p);
        }
        $st->bindValue($i++, $limit, PDO::PARAM_INT);
        $st->bindValue($i, $offset, PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll() ?: [];
    }

    /** @param array{level?:string,category?:string,q?:string,date?:string} $filters */
    public static function countServerEvents(array $filters = []): int
    {
        [$where, $params] = self::serverEventWhere($filters);
        $st = self::pdo()->prepare('SELECT COUNT(*) FROM server_event_log' . $where);
        $st->execute($params);
        return (int) $st->fetchColumn();
    }

    /** @param array{level?:string,category?:string,q?:string,date?:string} $filters @return array{0:string,1:list<mixed>} */
    private static function serverEventWhere(array $filters): array
    {
        $where = ' WHERE 1=1';
        $params = [];
        $level = trim((string) ($filters['level'] ?? ''));
        if ($level !== '' && in_array($level, ['info', 'warn', 'error'], true)) {
            $where .= ' AND level = ?';
            $params[] = $level;
        }
        $category = trim((string) ($filters['category'] ?? ''));
        $allowedCategories = ['auth', 'sync', 'api', 'bitrix', 'security', 'system'];
        if ($category !== '' && in_array($category, $allowedCategories, true)) {
            $where .= ' AND category = ?';
            $params[] = $category;
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where .= ' AND (message LIKE ? OR IFNULL(user_email,\'\') LIKE ? OR IFNULL(ip,\'\') LIKE ?)';
            $like = '%' . $q . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        $date = trim((string) ($filters['date'] ?? ''));
        if ($date !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $where .= ' AND created_at LIKE ?';
            $params[] = $date . '%';
        }
        return [$where, $params];
    }

    public static function findUserByEmail(string $email): ?array
    {
        $st = self::pdo()->prepare('SELECT * FROM users WHERE email = ?');
        $st->execute([strtolower(trim($email))]);
        $row = $st->fetch();
        return $row ?: null;
    }

    /** @return list<array<string,mixed>> */
    public static function listUsers(): array
    {
        $st = self::pdo()->query(
            'SELECT id, email, display_name, role, login, COALESCE(is_active, 1) AS is_active,
                    CASE WHEN password_hash IS NOT NULL AND password_hash != \'\' THEN 1 ELSE 0 END AS has_password
             FROM users
             ORDER BY email COLLATE NOCASE'
        );
        return $st->fetchAll() ?: [];
    }

    /** Aktywni administratorzy (rola w bazie albo ADMIN_EMAILS). */
    public static function countActiveAdmins(): int
    {
        $n = 0;
        foreach (self::listUsers() as $u) {
            if ((int) ($u['is_active'] ?? 1) !== 1) {
                continue;
            }
            if (Roles::isAdmin($u['role'] ?? null, $u['email'] ?? null)) {
                $n++;
            }
        }
        return $n;
    }

    public static function setUserActive(string $email, bool $active): void
    {
        $email = strtolower(trim($email));
        $st = self::pdo()->prepare('UPDATE users SET is_active = ? WHERE email = ?');
        $st->execute([$active ? 1 : 0, $email]);
        if (!$active) {
            self::invalidatePasswordResets($email);
            self::bumpSessionVersion($email);
            self::clearSessionActivityForEmail($email);
        }
    }

    public static function setUserRole(string $email, string $role): void
    {
        $role = Roles::normalize($role);
        $st = self::pdo()->prepare('UPDATE users SET role = ? WHERE email = ?');
        $st->execute([$role, strtolower(trim($email))]);
    }

    public static function setUserDisplayName(string $email, ?string $name): void
    {
        $st = self::pdo()->prepare('UPDATE users SET display_name = ? WHERE email = ?');
        $st->execute([$name !== null && trim($name) !== '' ? trim($name) : null, strtolower(trim($email))]);
    }

    public static function setUserWwwGroup(string $email, ?string $group): void
    {
        // Legacy column — kategorie A/B wycofane; mapowanie jest po źródłach (WwwSources).
        $st = self::pdo()->prepare('UPDATE users SET www_group = NULL WHERE email = ?');
        $st->execute([strtolower(trim($email))]);
    }

    public static function invalidatePasswordResets(string $email): void
    {
        $email = strtolower(trim($email));
        if ($email === '') {
            return;
        }
        self::pdo()->prepare('DELETE FROM password_resets WHERE email = ?')->execute([$email]);
    }

    /** Tworzy token resetu hasła; zwraca plain token albo null (nieaktywne = jak brak konta). */
    public static function createPasswordResetToken(string $email): ?string
    {
        $email = strtolower(trim($email));
        if ($email === '') {
            return null;
        }
        $user = self::findUserByEmail($email);
        if (!$user || (int) ($user['is_active'] ?? 1) !== 1) {
            return null;
        }
        $pdo = self::pdo();
        $pdo->prepare('DELETE FROM password_resets WHERE email = ? OR expires_at < ?')->execute([$email, date('c')]);
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $st = $pdo->prepare(
            'INSERT INTO password_resets (email, token_hash, expires_at, created_at) VALUES (?,?,?,?)'
        );
        $st->execute([$email, hash('sha256', $token), date('c', time() + 3600), date('c')]);
        return $token;
    }

    /** @return ?string email jeśli token OK i konto aktywne */
    public static function consumePasswordResetToken(string $token): ?string
    {
        $token = trim($token);
        if ($token === '' || strlen($token) > 200) {
            return null;
        }
        $hash = hash('sha256', $token);
        $st = self::pdo()->prepare(
            'SELECT email FROM password_resets WHERE token_hash = ? AND expires_at >= ? LIMIT 1'
        );
        $st->execute([$hash, date('c')]);
        $email = $st->fetchColumn();
        if (!is_string($email) || $email === '') {
            return null;
        }
        self::pdo()->prepare('DELETE FROM password_resets WHERE token_hash = ? OR email = ?')->execute([$hash, $email]);
        $user = self::findUserByEmail($email);
        if (!$user || (int) ($user['is_active'] ?? 1) !== 1) {
            return null;
        }
        return $email;
    }

    public static function peekPasswordResetToken(string $token): ?string
    {
        $token = trim($token);
        if ($token === '' || strlen($token) > 200) {
            return null;
        }
        $st = self::pdo()->prepare(
            'SELECT email FROM password_resets WHERE token_hash = ? AND expires_at >= ? LIMIT 1'
        );
        $st->execute([hash('sha256', $token), date('c')]);
        $email = $st->fetchColumn();
        if (!is_string($email) || $email === '') {
            return null;
        }
        $user = self::findUserByEmail($email);
        if (!$user || (int) ($user['is_active'] ?? 1) !== 1) {
            return null;
        }
        return $email;
    }

    /**
     * Liczba dealów per partner_email × title (jedno zapytanie dla panelu admina).
     * @return array<string, array<string,int>> partnerEmail => [title => count]
     */
    public static function countDealsGroupedByPartnerAndTitle(): array
    {
        $st = self::pdo()->query(
            'SELECT LOWER(TRIM(COALESCE(partner_email, \'\'))) AS partner_email, title, COUNT(*) AS c
             FROM deals
             WHERE partner_email IS NOT NULL AND TRIM(partner_email) != \'\'
             GROUP BY LOWER(TRIM(partner_email)), title'
        );
        $out = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $email = (string) ($row['partner_email'] ?? '');
            if ($email === '') {
                continue;
            }
            $title = (string) ($row['title'] ?? '');
            $out[$email][$title] = (int) ($row['c'] ?? 0);
        }
        return $out;
    }

    /** @return array<string,int> partnerEmail => unread sum */
    public static function unreadTotalsByUser(): array
    {
        $st = self::pdo()->query(
            'SELECT LOWER(TRIM(user_email)) AS user_email, COALESCE(SUM(unread_count),0) AS c
             FROM deal_unread_cache
             GROUP BY LOWER(TRIM(user_email))'
        );
        $out = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $email = (string) ($row['user_email'] ?? '');
            if ($email !== '') {
                $out[$email] = (int) ($row['c'] ?? 0);
            }
        }
        return $out;
    }

    /**
     * Ostatnia aktywność audit per użytkownik.
     * @return array<string, array{last_at:?string, events:int}>
     */
    public static function auditStatsByUser(int $days = 30): array
    {
        $days = max(1, min(365, $days));
        $st = self::pdo()->prepare(
            'SELECT LOWER(TRIM(user_email)) AS user_email,
                    COUNT(*) AS events,
                    MAX(created_at) AS last_at
             FROM audit_events
             WHERE created_at >= datetime(\'now\', ?)
             GROUP BY LOWER(TRIM(user_email))'
        );
        $st->execute(['-' . $days . ' days']);
        $out = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $email = (string) ($row['user_email'] ?? '');
            if ($email === '') {
                continue;
            }
            $out[$email] = [
                'events' => (int) ($row['events'] ?? 0),
                'last_at' => $row['last_at'] ?? null,
            ];
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    public static function listAuditForUser(string $email, int $limit = 40): array
    {
        $limit = max(1, min(500, $limit));
        $st = self::pdo()->prepare(
            'SELECT a.*, d.title AS deal_title
             FROM audit_events a
             LEFT JOIN deals d ON d.id = a.deal_id
             WHERE LOWER(TRIM(a.user_email)) = ?
             ORDER BY a.id DESC
             LIMIT ?'
        );
        $st->bindValue(1, strtolower(trim($email)));
        $st->bindValue(2, $limit, PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll() ?: [];
    }

    /** @return list<array<string,mixed>> */
    public static function listDealsByPartner(string $email, int $limit = 40): array
    {
        $limit = max(1, min(200, $limit));
        $st = self::pdo()->prepare(
            'SELECT id, title, stage_id, partner_email, date_create, date_modify
             FROM deals
             WHERE partner_email = ?
             ORDER BY COALESCE(date_modify, date_create, \'\') DESC
             LIMIT ?'
        );
        $st->bindValue(1, strtolower(trim($email)));
        $st->bindValue(2, $limit, PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll() ?: [];
    }

    /** Partnerzy z dealów bez konta w users. @return list<string> */
    public static function listPartnerEmailsWithoutAccount(): array
    {
        $st = self::pdo()->query(
            'SELECT DISTINCT LOWER(TRIM(d.partner_email)) AS email
             FROM deals d
             WHERE d.partner_email IS NOT NULL AND TRIM(d.partner_email) != \'\'
               AND NOT EXISTS (
                 SELECT 1 FROM users u WHERE u.email = LOWER(TRIM(d.partner_email))
               )
             ORDER BY email COLLATE NOCASE'
        );
        $out = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $email = (string) ($row['email'] ?? '');
            if ($email !== '') {
                $out[] = $email;
            }
        }
        return $out;
    }

    public static function setUserPassword(string $email, string $password, bool $mustChange = false): void
    {
        $email = strtolower(trim($email));
        $hash = Password::hash($password);
        $st = self::pdo()->prepare(
            'UPDATE users SET password_hash = ?, session_version = COALESCE(session_version, 1) + 1, must_change_password = ? WHERE email = ?'
        );
        $st->execute([$hash, $mustChange ? 1 : 0, $email]);
    }

    public static function clearMustChangePassword(string $email): void
    {
        $st = self::pdo()->prepare('UPDATE users SET must_change_password = 0 WHERE email = ?');
        $st->execute([strtolower(trim($email))]);
    }

    public static function bumpSessionVersion(string $email): void
    {
        $email = strtolower(trim($email));
        $st = self::pdo()->prepare(
            'UPDATE users SET session_version = COALESCE(session_version, 1) + 1 WHERE email = ?'
        );
        $st->execute([$email]);
        self::clearSessionActivityForEmail($email);
    }

    public static function touchSessionActivity(string $jti, string $email, int $now): void
    {
        $jti = trim($jti);
        $email = strtolower(trim($email));
        if ($jti === '' || $email === '') {
            return;
        }
        self::ensureSessionActivityTable();
        // INSERT OR REPLACE — kompatybilniejsze niż ON CONFLICT na starszym SQLite
        $st = self::pdo()->prepare(
            'INSERT OR REPLACE INTO session_activity (jti, email, last_seen_at) VALUES (?,?,?)'
        );
        $st->execute([$jti, $email, $now]);
        if (random_int(1, 50) === 1) {
            try {
                self::pdo()->prepare('DELETE FROM session_activity WHERE last_seen_at < ?')
                    ->execute([$now - 20 * 86400]);
            } catch (\Throwable) {
                /* ignore */
            }
        }
    }

    public static function getSessionLastSeen(string $jti): ?int
    {
        $jti = trim($jti);
        if ($jti === '') {
            return null;
        }
        try {
            self::ensureSessionActivityTable();
            $st = self::pdo()->prepare('SELECT last_seen_at FROM session_activity WHERE jti = ? LIMIT 1');
            $st->execute([$jti]);
            $v = $st->fetchColumn();
            return $v !== false && $v !== null ? (int) $v : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function clearSessionActivity(string $jti): void
    {
        $jti = trim($jti);
        if ($jti === '') {
            return;
        }
        try {
            self::ensureSessionActivityTable();
            self::pdo()->prepare('DELETE FROM session_activity WHERE jti = ?')->execute([$jti]);
        } catch (\Throwable) {
            /* ignore */
        }
    }

    public static function clearSessionActivityForEmail(string $email): void
    {
        $email = strtolower(trim($email));
        if ($email === '') {
            return;
        }
        try {
            self::ensureSessionActivityTable();
            self::pdo()->prepare('DELETE FROM session_activity WHERE email = ?')->execute([$email]);
        } catch (\Throwable) {
            /* ignore */
        }
    }

    private static function ensureSessionActivityTable(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        self::pdo()->exec(
            'CREATE TABLE IF NOT EXISTS session_activity (
                jti TEXT PRIMARY KEY,
                email TEXT NOT NULL,
                last_seen_at INTEGER NOT NULL
            );
            CREATE INDEX IF NOT EXISTS idx_session_activity_email ON session_activity(email);'
        );
        $done = true;
    }

    public static function setTotpPending(string $email, string $secret): void
    {
        $st = self::pdo()->prepare(
            'UPDATE users SET totp_secret = ?, totp_enabled = 0 WHERE email = ?'
        );
        $st->execute([$secret, strtolower(trim($email))]);
    }

    /** @param list<string> $plainBackupCodes */
    public static function verifyUserTotp(string $email, string $code): bool
    {
        $user = self::findUserByEmail($email);
        if (!$user || (int) ($user['totp_enabled'] ?? 0) !== 1) {
            return false;
        }
        $secret = trim((string) ($user['totp_secret'] ?? ''));
        if ($secret === '') {
            return false;
        }
        $step = Totp::verifyWithStep($secret, $code);
        if ($step === null) {
            return false;
        }
        return self::consumeTotpStep($email, $step);
    }

    /** Atomowo zapisuje ostatni użyty krok TOTP — odrzuca replay tego samego okna. */
    public static function consumeTotpStep(string $email, int $matchedStep): bool
    {
        $st = self::pdo()->prepare(
            'UPDATE users SET totp_last_step = ? WHERE email = ? AND COALESCE(totp_last_step, 0) < ?'
        );
        $st->execute([$matchedStep, strtolower(trim($email)), $matchedStep]);
        return $st->rowCount() > 0;
    }

    public static function enableTotp(string $email, string $secret, array $plainBackupCodes): void
    {
        $st = self::pdo()->prepare(
            'UPDATE users SET totp_secret = ?, totp_enabled = 1, totp_backup_hashes = ?, totp_last_step = 0 WHERE email = ?'
        );
        $st->execute([
            $secret,
            Totp::hashBackupCodes($plainBackupCodes),
            strtolower(trim($email)),
        ]);
    }

    public static function disableTotp(string $email): void
    {
        $st = self::pdo()->prepare(
            'UPDATE users SET totp_secret = NULL, totp_enabled = 0, totp_backup_hashes = NULL,
             totp_last_step = 0, session_version = COALESCE(session_version, 1) + 1 WHERE email = ?'
        );
        $st->execute([strtolower(trim($email))]);
    }

    public static function updateTotpBackupHashes(string $email, string $json): void
    {
        $st = self::pdo()->prepare('UPDATE users SET totp_backup_hashes = ? WHERE email = ?');
        $st->execute([$json, strtolower(trim($email))]);
    }

    /** @return list<int> contact IDs the user may see (via owned deals; all if $seeAll) */
    public static function filterAccessibleContactIds(array $ids, string $email, bool $seeAll): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($n) => $n > 0)));
        if ($ids === []) {
            return [];
        }
        if ($seeAll) {
            return $ids;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $params = array_merge([strtolower(trim($email))], $ids);
        $st = self::pdo()->prepare(
            "SELECT DISTINCT contact_id FROM deals
             WHERE lower(IFNULL(partner_email,'')) = ? AND contact_id IN ($placeholders)"
        );
        $st->execute($params);
        $ok = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $cid = (int) ($row['contact_id'] ?? 0);
            if ($cid > 0) {
                $ok[$cid] = true;
            }
        }
        return array_values(array_filter($ids, static fn ($id) => isset($ok[$id])));
    }

    public static function getAppMeta(string $key, string $default = ''): string
    {
        $st = self::pdo()->prepare('SELECT value FROM app_meta WHERE "key" = ?');
        $st->execute([$key]);
        $v = $st->fetchColumn();
        return is_string($v) ? $v : $default;
    }

    public static function setAppMeta(string $key, string $value): void
    {
        // Kolumna "key" musi być w cudzysłowach — KEY jest słowem kluczowym SQLite
        // (ON CONFLICT(key) → "near ON: syntax error" i 500 przy boocie).
        $st = self::pdo()->prepare(
            'INSERT INTO app_meta ("key", value, updated_at) VALUES (?,?,?)
             ON CONFLICT("key") DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at'
        );
        $st->execute([$key, $value, date('c')]);
    }

    /** @return list<array{email:string,display_name:?string,role:string}> */
    public static function listActiveSalesUsers(): array
    {
        $st = self::pdo()->query(
            "SELECT email, display_name, role FROM users
             WHERE COALESCE(is_active, 1) = 1
             ORDER BY email COLLATE NOCASE"
        );
        $out = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $out[] = [
                'email' => (string) $row['email'],
                'display_name' => $row['display_name'] ?? null,
                'role' => (string) ($row['role'] ?? 'handlowiec'),
            ];
        }
        return $out;
    }

    /** E-maile aktywnych użytkowników biura (admin + koordynator) do powiadomień dzwonka. */
    public static function listStaffEmailsForNotify(): array
    {
        $out = [];
        foreach (self::listActiveSalesUsers() as $u) {
            $email = strtolower(trim((string) ($u['email'] ?? '')));
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            if (Roles::canSeeAllDeals($u['role'] ?? null, $email)) {
                $out[$email] = true;
            }
        }
        // ADMIN_EMAILS z .env — na wypadek gdy rola w DB nie jest jeszcze „admin”
        foreach (Config::adminEmails() as $admin) {
            $email = strtolower(trim($admin));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $out[$email] = true;
            }
        }
        return array_keys($out);
    }

    public static function upsertUser(array $u): void
    {
        $email = strtolower(trim((string) ($u['email'] ?? '')));
        if ($email === '') {
            return;
        }
        $existing = self::findUserByEmail($email);
        $display = array_key_exists('display_name', $u) ? ($u['display_name'] ?? null) : ($existing['display_name'] ?? null);
        $role = Roles::normalize((string) ($u['role'] ?? ($existing['role'] ?? 'handlowiec')));
        $login = array_key_exists('login', $u) ? ($u['login'] ?? null) : ($existing['login'] ?? null);
        $hash = (!empty($u['password_hash'])) ? $u['password_hash'] : ($existing['password_hash'] ?? null);
        $active = array_key_exists('is_active', $u)
            ? ((int) $u['is_active'] ? 1 : 0)
            : (int) ($existing['is_active'] ?? 1);
        if ($existing) {
            $st = self::pdo()->prepare('UPDATE users SET display_name=?, role=?, login=?, password_hash=?, is_active=? WHERE email=?');
            $st->execute([$display, $role, $login, $hash, $active, $email]);
            return;
        }
        $st = self::pdo()->prepare('INSERT INTO users (email, display_name, role, login, password_hash, is_active) VALUES (?,?,?,?,?,?)');
        $st->execute([$email, $display, $role, $login, $hash, $active]);
    }

    public static function upsertDeal(array $deal): void
    {
        $id = (int) ($deal['ID'] ?? $deal['id'] ?? 0);
        if ($id <= 0) {
            return;
        }
        $partnerField = Config::partnerEmailField();
        $partner = $deal[$partnerField] ?? $deal['partner_email'] ?? null;
        if (is_array($partner)) {
            $partner = $partner[0] ?? null;
        }
        $custom = $deal;
        unset($custom['ID'], $custom['TITLE'], $custom['STAGE_ID'], $custom['OPPORTUNITY'], $custom['CURRENCY_ID'], $custom['CONTACT_ID'], $custom['ASSIGNED_BY_ID'], $custom['DATE_CREATE'], $custom['DATE_MODIFY']);

        $st = self::pdo()->prepare(
            'INSERT OR REPLACE INTO deals (id, title, stage_id, opportunity, currency_id, contact_id, assigned_by_id, date_create, date_modify, partner_email, custom_fields, sync_time)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        $st->execute([
            $id,
            $deal['TITLE'] ?? $deal['title'] ?? null,
            $deal['STAGE_ID'] ?? $deal['stage_id'] ?? null,
            isset($deal['OPPORTUNITY']) && $deal['OPPORTUNITY'] !== '' ? (float) $deal['OPPORTUNITY'] : null,
            $deal['CURRENCY_ID'] ?? null,
            isset($deal['CONTACT_ID']) ? (int) $deal['CONTACT_ID'] : null,
            isset($deal['ASSIGNED_BY_ID']) ? (int) $deal['ASSIGNED_BY_ID'] : null,
            $deal['DATE_CREATE'] ?? null,
            $deal['DATE_MODIFY'] ?? null,
            $partner ? strtolower(trim((string) $partner)) : null,
            self::encodeDealCustomFields(is_array($custom) ? $custom : [])['json'],
            date('c'),
        ]);
    }

    /**
     * Przy szyfrowanym PII SQL LIKE na phone/email nie działa — skan kontaktów w PHP.
     *
     * @return list<int>
     */
    private static function contactIdsMatchingPlainSearch(string $q, int $scanLimit = 2500): array
    {
        $q = trim($q);
        if ($q === '' || mb_strlen($q) < 2 || !AtRestCrypto::enabled()) {
            return [];
        }
        $qLower = mb_strtolower($q);
        $digits = preg_replace('/\D+/', '', $q) ?? '';
        $st = self::pdo()->prepare('SELECT id, name, phone, email FROM contacts ORDER BY id DESC LIMIT ?');
        $st->bindValue(1, max(500, min(5000, $scanLimit)), PDO::PARAM_INT);
        $st->execute();
        $ids = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $row = self::contactRowOut($row);
            $name = mb_strtolower((string) ($row['name'] ?? ''));
            $phone = (string) ($row['phone'] ?? '');
            $email = mb_strtolower((string) ($row['email'] ?? ''));
            if (str_contains($name, $qLower) || str_contains($email, $qLower)) {
                $ids[] = (int) ($row['id'] ?? 0);
                continue;
            }
            if ($digits !== '' && strlen($digits) >= 4) {
                $phoneDigits = preg_replace('/\D+/', '', $phone) ?? '';
                if (str_contains($phoneDigits, $digits)) {
                    $ids[] = (int) ($row['id'] ?? 0);
                }
            }
        }
        return array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
    }

    /**
     * Filtr wyszukiwania — tytuł, ID, partner, custom_fields oraz kontakt (imię, tel, e-mail).
     *
     * @param list<mixed> $params
     */
    private static function appendDealSearchClause(string &$sql, ?string $q, array &$params): void
    {
        $q = $q !== null ? trim($q) : '';
        if ($q === '') {
            return;
        }
        $like = '%' . $q . '%';
        $cryptoIds = self::contactIdsMatchingPlainSearch($q);
        $peselHash = null;
        $digitsOnly = preg_replace('/\D+/', '', $q) ?? '';
        if (strlen($digitsOnly) === 11) {
            $peselHash = DealFields::peselHash($digitsOnly);
        }
        $sql .= ' AND (
            title LIKE ?
            OR CAST(id AS TEXT) LIKE ?
            OR IFNULL(partner_email, \'\') LIKE ?
            OR IFNULL(custom_fields, \'\') LIKE ?
            OR EXISTS (
                SELECT 1 FROM contacts c
                WHERE c.id = deals.contact_id
                AND (
                    IFNULL(c.name, \'\') LIKE ?
                    OR IFNULL(c.phone, \'\') LIKE ?
                    OR IFNULL(c.email, \'\') LIKE ?
                )
            )';
        array_push($params, $like, $like, $like, $like, $like, $like, $like);
        if ($cryptoIds !== []) {
            $sql .= ' OR deals.contact_id IN (' . implode(',', array_fill(0, count($cryptoIds), '?')) . ')';
            array_push($params, ...$cryptoIds);
        }
        if ($peselHash !== null) {
            $sql .= ' OR IFNULL(deals.pesel_hash, \'\') = ?';
            $params[] = $peselHash;
        }
        $sql .= '
        )';
    }

    /**
     * @param list<string>|null $titles
     * @return list<array<string,mixed>>
     */
    public static function listDealsForUser(
        string $email,
        bool $seeAll = false,
        ?string $q = null,
        ?array $titles = null,
        bool $includeUnassigned = false,
        int $limit = 500,
        int $offset = 0,
        ?string $stageId = null
    ): array {
        $limit = max(1, min(500, $limit));
        $offset = max(0, $offset);
        $cacheKey = 'listDeals:' . Cache::dealsBustToken() . ':' . hash('sha256', json_encode([
            strtolower(trim($email)),
            $seeAll,
            $includeUnassigned,
            $q,
            $titles,
            $limit,
            $offset,
            $stageId,
        ], JSON_UNESCAPED_UNICODE) ?: '');
        $hit = Cache::get($cacheKey);
        if (is_array($hit)) {
            return $hit;
        }

        $pdo = self::pdo();
        $partner = strtolower(trim($email));
        $sql = 'SELECT * FROM deals WHERE 1=1';
        $params = [];
        if (!$seeAll) {
            $sql .= ' AND partner_email = ?';
            $params[] = $partner;
        } elseif (!$includeUnassigned) {
            $sql .= ' AND partner_email IS NOT NULL AND TRIM(partner_email) != \'\'';
        }
        $sql .= Pipelines::sqlTitleClause('title', $titles, $params);
        self::appendDealSearchClause($sql, $q, $params);
        if ($stageId !== null && $stageId !== '') {
            $sql .= ' AND stage_id = ?';
            $params[] = $stageId;
        }
        $sql .= ' ORDER BY date_modify DESC LIMIT ' . $limit . ' OFFSET ' . $offset;
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $rows = $st->fetchAll();
        $mapped = array_map([self::class, 'mapDeal'], $rows ?: []);
        Cache::set($cacheKey, $mapped, 45);
        return $mapped;
    }

    /** @param list<string>|null $titles */
    public static function countDealsForUser(
        string $email,
        bool $seeAll = false,
        ?string $q = null,
        ?array $titles = null,
        bool $includeUnassigned = false,
        ?string $stageId = null
    ): int {
        $pdo = self::pdo();
        $partner = strtolower(trim($email));
        $sql = 'SELECT COUNT(*) FROM deals WHERE 1=1';
        $params = [];
        if (!$seeAll) {
            $sql .= ' AND partner_email = ?';
            $params[] = $partner;
        } elseif (!$includeUnassigned) {
            $sql .= ' AND partner_email IS NOT NULL AND TRIM(partner_email) != \'\'';
        }
        $sql .= Pipelines::sqlTitleClause('title', $titles, $params);
        self::appendDealSearchClause($sql, $q, $params);
        if ($stageId !== null && $stageId !== '') {
            $sql .= ' AND stage_id = ?';
            $params[] = $stageId;
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return (int) $st->fetchColumn();
    }

    /**
     * @param list<string>|null $titles
     * @return array<string,int> stage_id => count
     */
    public static function countDealsGroupedByStage(
        string $email,
        bool $seeAll = false,
        ?array $titles = null,
        bool $includeUnassigned = false,
        ?string $q = null
    ): array {
        $pdo = self::pdo();
        $partner = strtolower(trim($email));
        $sql = 'SELECT IFNULL(stage_id, \'\') AS stage_id, COUNT(*) AS c FROM deals WHERE 1=1';
        $params = [];
        if (!$seeAll) {
            $sql .= ' AND partner_email = ?';
            $params[] = $partner;
        } elseif (!$includeUnassigned) {
            $sql .= ' AND partner_email IS NOT NULL AND TRIM(partner_email) != \'\'';
        }
        $sql .= Pipelines::sqlTitleClause('title', $titles, $params);
        self::appendDealSearchClause($sql, $q, $params);
        $sql .= ' GROUP BY stage_id';
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $out = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $sid = (string) ($row['stage_id'] ?? '');
            if ($sid === '') {
                continue;
            }
            $out[$sid] = (int) ($row['c'] ?? 0);
        }
        return $out;
    }

    /** @return array<string,int> */
    public static function countDealsGroupedByTitle(
        string $email,
        bool $seeAll = false,
        bool $includeUnassigned = false
    ): array {
        $cacheKey = 'countByTitle:' . Cache::dealsBustToken() . ':' . hash(
            'sha256',
            strtolower(trim($email)) . '|' . ($seeAll ? '1' : '0') . '|' . ($includeUnassigned ? '1' : '0')
        );
        $hit = Cache::get($cacheKey);
        if (is_array($hit)) {
            return $hit;
        }

        $pdo = self::pdo();
        if ($seeAll) {
            $sql = 'SELECT title, COUNT(*) AS c FROM deals WHERE 1=1';
            if (!$includeUnassigned) {
                $sql .= ' AND partner_email IS NOT NULL AND TRIM(partner_email) != \'\'';
            }
            $sql .= ' GROUP BY title';
            $st = $pdo->query($sql);
        } else {
            $st = $pdo->prepare('SELECT title, COUNT(*) AS c FROM deals WHERE partner_email = ? GROUP BY title');
            $st->execute([strtolower(trim($email))]);
        }
        $out = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $out[(string) ($row['title'] ?? '')] = (int) $row['c'];
        }
        Cache::set($cacheKey, $out, 60);
        return $out;
    }

    /** Liczba leadów bez partner_email (Panel biura). */
    public static function countDealsWithoutPartner(bool $excludeWww = false): int
    {
        $sql = "SELECT COUNT(*) FROM deals WHERE (partner_email IS NULL OR TRIM(partner_email) = '')";
        if ($excludeWww) {
            $sql .= " AND NOT (title LIKE 'WWW ·%' OR IFNULL(custom_fields,'') LIKE '%\"PUBLIC_FORM_KIND\":\"www\"%')";
        }
        $n = self::pdo()->query($sql)->fetchColumn();
        return (int) $n;
    }

    public static function updateLocalDealField(int $id, string $fieldId, string $value, ?string $stageId = null): void
    {
        $deal = self::getDeal($id);
        if (!$deal) {
            return;
        }
        $fields = $deal['fields'] ?? [];
        $old = isset($fields[$fieldId]) && is_scalar($fields[$fieldId]) ? (string) $fields[$fieldId] : null;
        $fields[$fieldId] = $value;
        $enc = self::encodeDealCustomFields($fields);
        $st = self::pdo()->prepare('UPDATE deals SET custom_fields = ?, pesel_hash = ?, stage_id = COALESCE(?, stage_id), date_modify = ? WHERE id = ?');
        $st->execute([
            $enc['json'],
            $enc['pesel_hash'],
            $stageId,
            date('c'),
            $id,
        ]);
        try {
            $by = (string) (Auth::session()['email'] ?? 'system');
            FieldHistory::record($id, $fieldId, $old, (string) $value, $by);
            if ($stageId !== null) {
                $oldStage = self::scalarString($deal['stage_id'] ?? null);
                $newStage = self::scalarString($stageId);
                if ($newStage !== null && $oldStage !== $newStage) {
                    FieldHistory::record($id, 'stage_id', $oldStage, $newStage, $by);
                }
            }
        } catch (\Throwable) {
            /* ignore */
        }
        Cache::bustDeals();
    }

    /**
     * @param array{user?:string,action?:string,date?:string,q?:string,deal_id?:int} $filters
     * @return array{0:string,1:list<mixed>}
     */
    private static function auditWhere(array $filters, ?int $dealId = null): array
    {
        $where = ' WHERE 1=1';
        $params = [];
        if ($dealId) {
            $where .= ' AND a.deal_id = ?';
            $params[] = $dealId;
        } elseif (!empty($filters['deal_id'])) {
            $where .= ' AND a.deal_id = ?';
            $params[] = (int) $filters['deal_id'];
        }
        $user = strtolower(trim((string) ($filters['user'] ?? '')));
        if ($user !== '') {
            $where .= ' AND LOWER(TRIM(a.user_email)) = ?';
            $params[] = $user;
        }
        $action = trim((string) ($filters['action'] ?? ''));
        if ($action !== '') {
            $where .= ' AND a.action = ?';
            $params[] = $action;
        }
        $date = trim((string) ($filters['date'] ?? ''));
        if ($date !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $where .= ' AND a.created_at LIKE ?';
            $params[] = $date . '%';
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where .= ' AND (a.user_email LIKE ? OR IFNULL(a.field_id,\'\') LIKE ? OR IFNULL(a.new_value,\'\') LIKE ? OR CAST(IFNULL(a.deal_id,0) AS TEXT) LIKE ?)';
            array_push($params, $like, $like, $like, $like);
        }
        return [$where, $params];
    }

    /**
     * @param array{user?:string,action?:string,date?:string,q?:string,deal_id?:int} $filters
     * @return list<array<string,mixed>>
     */
    public static function listAudit(int $limit = 100, ?int $dealId = null, array $filters = [], int $offset = 0): array
    {
        $limit = max(1, min(2000, $limit));
        $offset = max(0, $offset);
        [$where, $params] = self::auditWhere($filters, $dealId);
        $sql = 'SELECT a.*, d.title AS deal_title
                FROM audit_events a
                LEFT JOIN deals d ON d.id = a.deal_id'
            . $where . ' ORDER BY a.id DESC LIMIT ? OFFSET ?';
        $st = self::pdo()->prepare($sql);
        $i = 1;
        foreach ($params as $p) {
            $st->bindValue($i++, $p, is_int($p) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $st->bindValue($i++, $limit, PDO::PARAM_INT);
        $st->bindValue($i, $offset, PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll() ?: [];
    }

    /** @param array{user?:string,action?:string,date?:string,q?:string,deal_id?:int} $filters */
    public static function countAudit(array $filters = [], ?int $dealId = null): int
    {
        [$where, $params] = self::auditWhere($filters, $dealId);
        $st = self::pdo()->prepare('SELECT COUNT(*) FROM audit_events a' . $where);
        $st->execute($params);
        return (int) $st->fetchColumn();
    }

    /**
     * Usuń stare wpisy audytu starsze niż $keepDays dni.
     * Przed wywołaniem zapisz kotwicę (AuditAnchor::anchor()).
     * Zwraca liczbę usuniętych wierszy.
     */
    public static function pruneAuditEvents(int $keepDays = 365): int
    {
        $keepDays = max(30, $keepDays);
        $cutoff   = date('Y-m-d H:i:s', strtotime("-{$keepDays} days"));
        $st = self::pdo()->prepare(
            'DELETE FROM audit_events WHERE created_at < ? AND created_at IS NOT NULL'
        );
        $st->execute([$cutoff]);
        return (int) $st->rowCount();
    }

    /** @return list<string> */
    public static function distinctAuditActions(int $limit = 40): array
    {
        $st = self::pdo()->query(
            'SELECT DISTINCT action FROM audit_events ORDER BY action COLLATE NOCASE LIMIT ' . max(1, min(100, $limit))
        );
        $out = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $a = (string) ($row['action'] ?? '');
            if ($a !== '') {
                $out[] = $a;
            }
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    public static function listAuditForDeal(int $dealId, int $limit = 50): array
    {
        return self::listAudit($limit, $dealId);
    }

    public static function getTotalUnreadCached(string $email): int
    {
        $st = self::pdo()->prepare('SELECT COALESCE(SUM(unread_count),0) FROM deal_unread_cache WHERE user_email = ?');
        $st->execute([strtolower(trim($email))]);
        return (int) $st->fetchColumn();
    }

    /** @return list<array<string,mixed>> */
    public static function listUnreadDeals(string $email, int $limit = 40): array
    {
        $st = self::pdo()->prepare(
            'SELECT c.deal_id, c.unread_count, c.updated_at, d.title, d.stage_id, d.date_modify, d.partner_email
             FROM deal_unread_cache c
             LEFT JOIN deals d ON d.id = c.deal_id
             WHERE c.user_email = ? AND c.unread_count > 0
             ORDER BY c.updated_at DESC LIMIT ?'
        );
        $st->bindValue(1, strtolower(trim($email)));
        $st->bindValue(2, $limit, PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll() ?: [];
    }

    public static function setDealUnread(string $email, int $dealId, int $count): void
    {
        $st = self::pdo()->prepare(
            'INSERT OR REPLACE INTO deal_unread_cache (user_email, deal_id, unread_count, updated_at) VALUES (?,?,?,?)'
        );
        $st->execute([strtolower(trim($email)), $dealId, $count, date('c')]);
    }

    /** Zeruje wszystkie nieprzeczytane dla użytkownika. */
    public static function clearAllUnread(string $email): int
    {
        $st = self::pdo()->prepare(
            'UPDATE deal_unread_cache SET unread_count = 0, updated_at = ? WHERE user_email = ? AND unread_count > 0'
        );
        $st->execute([date('c'), strtolower(trim($email))]);
        return $st->rowCount();
    }

    /** @return list<array<string,mixed>> */
    public static function listDealsByContact(int $contactId): array
    {
        $st = self::pdo()->prepare('SELECT * FROM deals WHERE contact_id = ? ORDER BY date_modify DESC');
        $st->execute([$contactId]);
        return array_map([self::class, 'mapDeal'], $st->fetchAll() ?: []);
    }

    /** @return list<array<string,mixed>> */
    public static function listContactsForUser(string $email, bool $seeAll = false, ?string $q = null, int $limit = 150): array
    {
        $limit = min(300, max(20, $limit));
        $partner = strtolower(trim($email));
        $qTrim = trim((string) $q);
        $params = [];
        $dealFilter = $seeAll ? '' : 'AND lower(d.partner_email) = ?';
        if (!$seeAll) {
            $params[] = $partner;
        }
        $searchSql = '';
        if ($qTrim !== '') {
            $searchSql = "AND (lower(IFNULL(c.name,'')) LIKE ? OR lower(IFNULL(c.phone,'')) LIKE ? OR lower(IFNULL(c.email,'')) LIKE ? OR CAST(c.id AS TEXT) LIKE ? OR CAST(d.id AS TEXT) LIKE ?)";
            $like = '%' . strtolower($qTrim) . '%';
            array_push($params, $like, $like, $like, $like, $like);
        }
        $sql = "SELECT c.id, c.name, c.phone, c.email, c.sync_time,
                       COUNT(d.id) AS deals_count,
                       MIN(d.partner_email) AS partner_email
                FROM contacts c
                INNER JOIN deals d ON d.contact_id = c.id
                WHERE 1=1 {$dealFilter} {$searchSql}
                GROUP BY c.id
                ORDER BY deals_count DESC, c.name COLLATE NOCASE ASC
                LIMIT ?";
        $params[] = $limit;
        $st = self::pdo()->prepare($sql);
        foreach ($params as $i => $val) {
            $st->bindValue($i + 1, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $st->execute();
        $rows = $st->fetchAll() ?: [];
        foreach ($rows as &$row) {
            $row['deals_count'] = (int) ($row['deals_count'] ?? 0);
            $row = self::contactRowOut($row);
        }
        unset($row);
        return $rows;
    }

    /**
     * Global header search: own deals (or all when $seeAll), plus matching contacts.
     *
     * @return array{deals:list<array<string,mixed>>,contacts:list<array<string,mixed>>}
     */
    public static function quickSearch(string $email, bool $seeAll, string $q, int $limit = 8): array
    {
        $q = trim($q);
        $limit = max(1, min(12, $limit));

        // Skrót Bitrix-like: #1373 / 1373 → konkretny lead
        if (preg_match('/^#?(\d{1,9})$/', $q, $mId)) {
            $dealId = (int) $mId[1];
            $deal = self::getDeal($dealId);
            if ($deal) {
                $partner = strtolower(trim((string) ($deal['partner_email'] ?? '')));
                $allowed = $seeAll || $partner === strtolower(trim($email));
                if ($allowed) {
                    $cid = (int) ($deal['contact_id'] ?? 0);
                    $contact = $cid > 0 ? self::getContact($cid) : null;
                    $title = (string) ($deal['title'] ?? '');
                    return [
                        'deals' => [[
                            'id' => $dealId,
                            'title' => $title,
                            'client_name' => (string) ($contact['name'] ?? ''),
                            'phone' => (string) ($contact['phone'] ?? ''),
                            'email' => (string) ($contact['email'] ?? ''),
                            'pipeline' => Pipelines::slugForTitle($title),
                            'href' => Pipelines::dealAppHref($title, $dealId, $deal['partner_email'] ?? null),
                        ]],
                        'contacts' => [],
                    ];
                }
            }
            return ['deals' => [], 'contacts' => []];
        }

        if ($q === '' || mb_strlen($q) < 2) {
            return ['deals' => [], 'contacts' => []];
        }
        $like = '%' . $q . '%';
        $params = [];
        $access = '';
        if (!$seeAll) {
            $access = ' AND LOWER(TRIM(IFNULL(d.partner_email,\'\'))) = ?';
            $params[] = strtolower(trim($email));
        }
        $search = '(CAST(d.id AS TEXT) LIKE ? OR IFNULL(d.title,\'\') LIKE ? OR IFNULL(c.name,\'\') LIKE ? OR IFNULL(c.phone,\'\') LIKE ? OR IFNULL(c.email,\'\') LIKE ?)';
        array_push($params, $like, $like, $like, $like, $like);
        $digits = preg_replace('/\D+/', '', $q) ?? '';
        if (strlen($digits) >= 4) {
            $search = '(' . $search . " OR replace(replace(replace(IFNULL(c.phone,''),' ',''),'-',''),'+','') LIKE ?)";
            $params[] = '%' . $digits . '%';
        }
        $sql = 'SELECT d.id, d.title, d.partner_email, d.stage_id, c.name, c.phone, c.email
                FROM deals d
                LEFT JOIN contacts c ON c.id = d.contact_id
                WHERE 1=1' . $access . ' AND ' . $search . '
                ORDER BY d.date_modify DESC LIMIT ' . $limit;
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        $deals = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $row = self::contactRowOut($row);
            $dealId = (int) ($row['id'] ?? 0);
            $title = (string) ($row['title'] ?? '');
            $partner = (string) ($row['partner_email'] ?? '');
            $deals[] = [
                'id' => $dealId,
                'title' => $title,
                'client_name' => (string) ($row['name'] ?? ''),
                'phone' => (string) ($row['phone'] ?? ''),
                'email' => (string) ($row['email'] ?? ''),
                'pipeline' => Pipelines::slugForTitle($title),
                'href' => Pipelines::dealAppHref($title, $dealId, $partner),
            ];
        }
        $contacts = [];
        foreach (self::listContactsForUser($email, $seeAll, $q, min(6, $limit)) as $c) {
            $cid = (int) ($c['id'] ?? 0);
            if ($cid <= 0) {
                continue;
            }
            $contacts[] = [
                'id' => $cid,
                'name' => (string) ($c['name'] ?? ''),
                'phone' => (string) ($c['phone'] ?? ''),
                'email' => (string) ($c['email'] ?? ''),
                'deals_count' => (int) ($c['deals_count'] ?? 0),
                'href' => '/contacts/' . $cid,
            ];
        }
        return ['deals' => $deals, 'contacts' => $contacts];
    }

    /** Ostatnie leady użytkownika (pusty search / „ostatnie”). */
    public static function recentDealsForSearch(string $email, bool $seeAll, int $limit = 8, string $scope = 'recent'): array
    {
        $limit = max(1, min(20, $limit));
        $params = [];
        $where = ' WHERE COALESCE(d.anonymized,0) = 0 ';
        if (!$seeAll || $scope === 'mine') {
            $where .= ' AND LOWER(TRIM(IFNULL(d.partner_email,\'\'))) = ? ';
            $params[] = strtolower(trim($email));
        }
        if ($scope === 'today') {
            $where .= " AND date(COALESCE(d.date_modify, d.date_create)) = date('now','localtime') ";
        }
        $sql = 'SELECT d.id, d.title, d.partner_email, c.name, c.phone, c.email
                FROM deals d
                LEFT JOIN contacts c ON c.id = d.contact_id
                ' . $where . '
                ORDER BY COALESCE(d.date_modify, d.date_create) DESC
                LIMIT ' . $limit;
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        $deals = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $row = self::contactRowOut($row);
            $dealId = (int) ($row['id'] ?? 0);
            $title = (string) ($row['title'] ?? '');
            $deals[] = [
                'id' => $dealId,
                'title' => $title,
                'client_name' => (string) ($row['name'] ?? ''),
                'phone' => (string) ($row['phone'] ?? ''),
                'email' => (string) ($row['email'] ?? ''),
                'pipeline' => Pipelines::slugForTitle($title),
                'href' => Pipelines::dealAppHref($title, $dealId, $row['partner_email'] ?? null),
            ];
        }
        return $deals;
    }

    public static function mapDeal(array $row): array
    {
        $fields = [];
        if (!empty($row['custom_fields'])) {
            $decoded = json_decode((string) $row['custom_fields'], true);
            if (is_array($decoded)) {
                $fields = DealFields::openSensitiveFields($decoded);
            }
        }
        $row['fields'] = $fields;
        // API / UI dostaje odszyfrowany widok; w SQLite zostaje CRMD…
        $row['custom_fields'] = $fields !== []
            ? json_encode($fields, JSON_UNESCAPED_UNICODE)
            : ($row['custom_fields'] ?? null);
        return $row;
    }

    /**
     * Zakoduj custom_fields do zapisu + zaktualizuj pesel_hash w tym samym UPDATE gdy podane $dealId.
     *
     * @param array<string,mixed> $fields
     * @return array{json:string,pesel_hash:?string}
     */
    public static function encodeDealCustomFields(array $fields): array
    {
        $opened = DealFields::openSensitiveFields($fields);
        $pesel = DealFields::extractPesel($opened);
        $sealed = DealFields::sealSensitiveFields($opened);
        return [
            'json' => json_encode($sealed, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}',
            'pesel_hash' => DealFields::peselHash($pesel),
        ];
    }

    public static function getDeal(int $id): ?array
    {
        $st = self::pdo()->prepare('SELECT * FROM deals WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch();
        return $row ? self::mapDeal($row) : null;
    }

    public static function setSyncStatus(string $type, string $status, int $total = 0, ?string $error = null): void
    {
        $st = self::pdo()->prepare(
            'INSERT OR REPLACE INTO sync_status (sync_type, last_sync, status, total_records, error_message) VALUES (?,?,?,?,?)'
        );
        $st->execute([$type, date('c'), $status, $total, $error]);
    }

    public static function getSyncStatus(string $type): ?array
    {
        $st = self::pdo()->prepare('SELECT * FROM sync_status WHERE sync_type = ?');
        $st->execute([$type]);
        $row = $st->fetch();
        return $row ?: null;
    }

    public static function upsertContact(array $c): void
    {
        $id = (int) ($c['ID'] ?? $c['id'] ?? 0);
        if ($id <= 0) {
            return;
        }
        $name = trim((string) ($c['NAME'] ?? $c['name'] ?? ''));
        if (isset($c['LAST_NAME'])) {
            $name = trim($name . ' ' . $c['LAST_NAME']);
        }
        $phone = '';
        if (!empty($c['PHONE']) && is_array($c['PHONE'])) {
            $phone = trim((string) ($c['PHONE'][0]['VALUE'] ?? ''));
        } elseif (array_key_exists('phone', $c)) {
            $phone = trim((string) ($c['phone'] ?? ''));
        }
        $email = '';
        if (!empty($c['EMAIL']) && is_array($c['EMAIL'])) {
            $email = trim((string) ($c['EMAIL'][0]['VALUE'] ?? ''));
        } elseif (array_key_exists('email', $c)) {
            $email = trim((string) ($c['email'] ?? ''));
        }
        $st = self::pdo()->prepare(
            'INSERT OR REPLACE INTO contacts (id, name, phone, email, sync_time) VALUES (?,?,?,?,?)'
        );
        $st->execute([$id, $name, AtRestCrypto::sealString($phone), AtRestCrypto::sealString($email), date('c')]);
    }

    /** @return list<array<string,mixed>> */
    public static function listContacts(int $limit = 200): array
    {
        $st = self::pdo()->query('SELECT * FROM contacts ORDER BY name LIMIT ' . (int) $limit);
        $rows = $st->fetchAll() ?: [];
        return array_map([self::class, 'contactRowOut'], $rows);
    }

    public static function getContact(int $id): ?array
    {
        $st = self::pdo()->prepare('SELECT * FROM contacts WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch();
        return $row ? self::contactRowOut($row) : null;
    }

    /**
     * @param list<int> $ids
     * @return array<int, array<string,mixed>>
     */
    public static function getContactsByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($n) => $n > 0)));
        if ($ids === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = self::pdo()->prepare("SELECT * FROM contacts WHERE id IN ($ph)");
        $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $out[(int) $row['id']] = self::contactRowOut($row);
        }
        return $out;
    }

    /**
     * Dodaje wpis do logu audytowego z HMAC chain (odporność na modyfikację).
     *
     * HMAC chain: każdy wpis zawiera HMAC(prev_hash || payload, AUDIT_HMAC_KEY).
     * Klucz HMAC pochodzi z .env (AUDIT_HMAC_KEY) lub pliku data/audit-key.bin —
     * POZA bazą danych. Posiadacz .sqlite bez klucza nie może sfałszować łańcucha.
     *
     * Weryfikacja łańcucha poza systemem:
     *   SELECT id, prev_hash, entry_hash, user_email, action, created_at
     *   FROM audit_events ORDER BY id
     *   → przelicz HMAC(prev_hash||payload, AUDIT_HMAC_KEY) dla każdego wiersza.
     */
    public static function addAudit(string $email, string $action, ?int $dealId = null, ?string $field = null, ?string $old = null, ?string $new = null): void
    {
        self::ensureAuditHmacColumns();

        $now = date('c');
        $payload = implode('|', [
            strtolower($email),
            (string) $dealId,
            (string) $action,
            (string) $field,
            (string) $old,
            (string) $new,
            $now,
        ]);

        // Pobierz hash ostatniego wpisu (prev_hash)
        $prevHash = '';
        try {
            $st = self::pdo()->query('SELECT entry_hash FROM audit_events ORDER BY id DESC LIMIT 1');
            $prevHash = (string) ($st ? ($st->fetchColumn() ?: '') : '');
        } catch (\Throwable) { /* tabela może nie mieć kolumny jeszcze */ }

        // Klucz HMAC pochodzi z .env lub pliku audit-key.bin — POZA bazą danych
        $hmacKey = \Crm\Config::auditHmacKey();
        $entryHash = hash_hmac('sha256', $prevHash . '|' . $payload, $hmacKey);

        $st = self::pdo()->prepare(
            'INSERT INTO audit_events
             (user_email, deal_id, action, field_id, old_value, new_value, created_at, prev_hash, entry_hash)
             VALUES (?,?,?,?,?,?,?,?,?)'
        );
        $st->execute([strtolower($email), $dealId, $action, $field, $old, $new, $now, $prevHash ?: null, $entryHash]);
    }

    private static bool $auditHmacEnsured = false;

    private static function ensureAuditHmacColumns(): void
    {
        if (self::$auditHmacEnsured) {
            return;
        }
        self::ensureColumnPublic('audit_events', 'prev_hash', 'TEXT');
        self::ensureColumnPublic('audit_events', 'entry_hash', 'TEXT');
        self::$auditHmacEnsured = true;
    }

    /** @return list<array<string,mixed>> */
    public static function listDriveLinks(string $category = 'dysk'): array
    {
        $st = self::pdo()->prepare('SELECT * FROM drive_links WHERE category = ? ORDER BY title');
        $st->execute([$category]);
        return $st->fetchAll() ?: [];
    }

    /** @param array{title:string,url:string,category?:string,program?:?string,description?:?string,created_by?:?string} $link */
    public static function insertDriveLink(array $link): int
    {
        $now = date('c');
        $st = self::pdo()->prepare(
            'INSERT INTO drive_links (title, url, category, program, description, created_by, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?)'
        );
        $st->execute([
            trim((string) ($link['title'] ?? 'Bez nazwy')) ?: 'Bez nazwy',
            trim((string) ($link['url'] ?? '')),
            trim((string) ($link['category'] ?? 'dysk')) ?: 'dysk',
            isset($link['program']) && $link['program'] !== '' ? (string) $link['program'] : null,
            isset($link['description']) && $link['description'] !== '' ? (string) $link['description'] : null,
            isset($link['created_by']) ? strtolower(trim((string) $link['created_by'])) : null,
            $now,
            $now,
        ]);
        return (int) self::pdo()->lastInsertId();
    }

    public static function deleteDriveLink(int $id): void
    {
        $st = self::pdo()->prepare('DELETE FROM drive_links WHERE id = ?');
        $st->execute([$id]);
    }

    /** @return list<string> */
    public static function listNewsReads(string $email): array
    {
        $st = self::pdo()->prepare('SELECT news_id FROM news_reads WHERE user_email = ?');
        $st->execute([strtolower(trim($email))]);
        return array_map(static fn ($r) => (string) ($r['news_id'] ?? ''), $st->fetchAll() ?: []);
    }

    public static function markNewsRead(string $email, string $newsId): void
    {
        $st = self::pdo()->prepare(
            'INSERT OR REPLACE INTO news_reads (user_email, news_id, read_at) VALUES (?,?,?)'
        );
        $st->execute([strtolower(trim($email)), $newsId, date('c')]);
    }

    public static function logBitrixError(string $kind, string $message, ?string $method = null): void
    {
        $st = self::pdo()->prepare(
            'INSERT INTO bitrix_error_log (kind, method, message, meta, created_at) VALUES (?,?,?,?,?)'
        );
        $st->execute([$kind, $method, $message, null, date('c')]);
        try {
            self::logServerEvent('error', 'bitrix', $message, ['kind' => $kind, 'method' => $method]);
        } catch (\Throwable) {
            /* mirror must not break Bitrix flow */
        }
    }

    public static function countAllDeals(): int
    {
        return (int) self::pdo()->query('SELECT COUNT(*) FROM deals')->fetchColumn();
    }

    public static function countDeals(string $email, bool $seeAll): int
    {
        $cacheKey = 'countDeals:' . Cache::dealsBustToken() . ':' . hash('sha256', strtolower(trim($email)) . '|' . ($seeAll ? '1' : '0'));
        $hit = Cache::get($cacheKey);
        if (is_int($hit) || (is_numeric($hit) && (string) (int) $hit === (string) $hit)) {
            return (int) $hit;
        }
        if ($seeAll) {
            $n = self::countAllDeals();
        } else {
            $st = self::pdo()->prepare('SELECT COUNT(*) FROM deals WHERE partner_email = ?');
            $st->execute([strtolower(trim($email))]);
            $n = (int) $st->fetchColumn();
        }
        Cache::set($cacheKey, $n, 60);
        return $n;
    }

    /** @return list<array<string,mixed>> */
    public static function listFieldSchema(): array
    {
        $st = self::pdo()->query('SELECT field_id, field_label, field_type, enum_values FROM field_schema ORDER BY field_label');
        return $st->fetchAll() ?: [];
    }

    /** @param list<int> $ids @return list<array<string,mixed>> */
    public static function listContactsByIds(array $ids): array
    {
        $unique = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($n) => $n > 0)));
        if ($unique === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($unique), '?'));
        $st = self::pdo()->prepare("SELECT * FROM contacts WHERE id IN ($placeholders)");
        $st->execute($unique);
        $rows = $st->fetchAll() ?: [];
        return array_map([self::class, 'contactRowOut'], $rows);
    }

    /** @param list<int> $dealIds @return array<string,int> */
    public static function getDealUnreadBadges(string $email, array $dealIds): array
    {
        $email = strtolower(trim($email));
        $ids = array_values(array_unique(array_filter(array_map('intval', $dealIds), static fn ($n) => $n > 0)));
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $st = self::pdo()->prepare(
            "SELECT deal_id, unread_count FROM deal_unread_cache
             WHERE user_email = ? AND deal_id IN ($placeholders) AND unread_count > 0"
        );
        $st->execute(array_merge([$email], $ids));
        $out = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $out[(string) ($row['deal_id'] ?? '')] = (int) ($row['unread_count'] ?? 0);
        }
        return $out;
    }

    public static function countRecentBitrixErrors(int $minutes = 30, ?string $kind = null): int
    {
        $since = date('c', time() - ($minutes * 60));
        if ($kind !== null && $kind !== '') {
            $st = self::pdo()->prepare('SELECT COUNT(*) FROM bitrix_error_log WHERE created_at >= ? AND kind = ?');
            $st->execute([$since, $kind]);
        } else {
            $st = self::pdo()->prepare('SELECT COUNT(*) FROM bitrix_error_log WHERE created_at >= ?');
            $st->execute([$since]);
        }
        return (int) $st->fetchColumn();
    }

    /** @return list<array<string,mixed>> */
    public static function listSavedViews(string $email): array
    {
        $st = self::pdo()->prepare('SELECT * FROM saved_views WHERE user_email = ? ORDER BY id DESC');
        $st->execute([strtolower(trim($email))]);
        return $st->fetchAll() ?: [];
    }

    /** @param array<string,mixed> $query */
    public static function saveView(string $email, string $name, ?string $pipeline, array $query): int
    {
        $st = self::pdo()->prepare(
            'INSERT INTO saved_views (user_email, name, pipeline, query_json, created_at) VALUES (?,?,?,?,?)'
        );
        $st->execute([
            strtolower(trim($email)),
            $name,
            $pipeline,
            json_encode($query, JSON_UNESCAPED_UNICODE),
            date('c'),
        ]);
        return (int) self::pdo()->lastInsertId();
    }

    public static function deleteSavedView(int $id, string $email): void
    {
        $st = self::pdo()->prepare('DELETE FROM saved_views WHERE id = ? AND user_email = ?');
        $st->execute([$id, strtolower(trim($email))]);
    }

    public static function updateContactLocal(int $id, ?string $name = null, ?string $phone = null, ?string $email = null): void
    {
        $prev = self::getContact($id);
        if (!$prev) {
            return;
        }
        $st = self::pdo()->prepare('UPDATE contacts SET name = ?, phone = ?, email = ?, sync_time = ? WHERE id = ?');
        $phoneVal = $phone ?? (string) ($prev['phone'] ?? '');
        $emailVal = $email ?? (string) ($prev['email'] ?? '');
        $st->execute([
            $name ?? (string) ($prev['name'] ?? ''),
            AtRestCrypto::sealString($phoneVal),
            AtRestCrypto::sealString($emailVal),
            date('c'),
            $id,
        ]);
    }

    /** @param array<string,mixed> $fields */
    public static function updateLocalDealFields(int $id, array $fields): void
    {
        $deal = self::getDeal($id);
        if (!$deal) {
            return;
        }
        $existing = $deal['fields'] ?? [];
        $by = (string) (Auth::session()['email'] ?? 'system');
        foreach ($fields as $fieldId => $value) {
            $fieldId = (string) $fieldId;
            $old = isset($existing[$fieldId]) && is_scalar($existing[$fieldId]) ? (string) $existing[$fieldId] : null;
            $new = is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE);
            try {
                FieldHistory::record($id, $fieldId, $old, $new, $by);
            } catch (\Throwable) {
                /* ignore */
            }
        }
        $merged = array_merge($existing, $fields);
        $enc = self::encodeDealCustomFields($merged);
        $st = self::pdo()->prepare('UPDATE deals SET custom_fields = ?, pesel_hash = ?, date_modify = ? WHERE id = ?');
        $st->execute([$enc['json'], $enc['pesel_hash'], date('c'), $id]);
        Cache::bustDeals();
    }

    /** @return list<array<string,mixed>> */
    public static function listActivities(?string $userEmail = null, bool $seeAll = false): array
    {
        if ($seeAll || $userEmail === null || $userEmail === '') {
            return self::pdo()->query('SELECT * FROM user_activities ORDER BY updated_at DESC, id DESC')->fetchAll() ?: [];
        }
        $st = self::pdo()->prepare('SELECT * FROM user_activities WHERE user_email = ? ORDER BY updated_at DESC, id DESC');
        $st->execute([strtolower(trim($userEmail))]);
        return $st->fetchAll() ?: [];
    }

    /** @param array<string,mixed> $data */
    public static function insertActivity(array $data): int
    {
        $now = date('c');
        $st = self::pdo()->prepare(
            'INSERT INTO user_activities (
              user_email, client_name, start_date, nip, postal_code, city, address,
              contact_person, position, email, phone,
              first_contact_flag, meeting_flag, offer_flag, client_decision_flag,
              employee_display_name, created_at, updated_at
            ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        $st->execute([
            strtolower(trim((string) ($data['user_email'] ?? ''))),
            (string) ($data['client_name'] ?? ''),
            $data['start_date'] ?? null,
            (string) ($data['nip'] ?? ''),
            (string) ($data['postal_code'] ?? ''),
            (string) ($data['city'] ?? ''),
            $data['address'] ?? null,
            (string) ($data['contact_person'] ?? ''),
            (string) ($data['position'] ?? ''),
            (string) ($data['email'] ?? ''),
            (string) ($data['phone'] ?? ''),
            !empty($data['first_contact_flag']) ? 1 : 0,
            !empty($data['meeting_flag']) ? 1 : 0,
            !empty($data['offer_flag']) ? 1 : 0,
            !empty($data['client_decision_flag']) ? 1 : 0,
            (string) ($data['employee_display_name'] ?? ''),
            $now,
            $now,
        ]);
        return (int) self::pdo()->lastInsertId();
    }

    public static function deleteActivity(int $id, string $userEmail, bool $seeAll = false): void
    {
        if ($seeAll) {
            $st = self::pdo()->prepare('DELETE FROM user_activities WHERE id = ?');
            $st->execute([$id]);
            return;
        }
        $st = self::pdo()->prepare('DELETE FROM user_activities WHERE id = ? AND user_email = ?');
        $st->execute([$id, strtolower(trim($userEmail))]);
    }

    public static function nextTableId(string $table): int
    {
        if (!in_array($table, ['deals', 'contacts'], true)) {
            throw new \InvalidArgumentException('Invalid table');
        }
        $st = self::pdo()->query('SELECT COALESCE(MAX(id), 0) + 1 FROM ' . $table);
        return max(1, (int) $st->fetchColumn());
    }

    public static function createContactLocal(string $name, string $phone = '', string $email = ''): int
    {
        $id = self::nextTableId('contacts');
        $st = self::pdo()->prepare(
            'INSERT INTO contacts (id, name, phone, email, sync_time) VALUES (?,?,?,?,?)'
        );
        $st->execute([
            $id,
            $name,
            AtRestCrypto::sealString($phone),
            AtRestCrypto::sealString($email),
            date('c'),
        ]);
        return $id;
    }

    /** @param array<string,mixed> $data */
    public static function createDealLocal(array $data): int
    {
        $id = self::nextTableId('deals');
        $custom = $data['custom_fields'] ?? [];
        if (!is_array($custom)) {
            $custom = [];
        }
        $enc = self::encodeDealCustomFields($custom);
        $st = self::pdo()->prepare(
            'INSERT INTO deals (id, title, stage_id, opportunity, currency_id, contact_id, assigned_by_id, date_create, date_modify, partner_email, custom_fields, sync_time)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        $st->execute([
            $id,
            $data['title'] ?? null,
            $data['stage_id'] ?? 'NEW',
            $data['opportunity'] ?? null,
            $data['currency_id'] ?? null,
            $data['contact_id'] ?? null,
            $data['assigned_by_id'] ?? null,
            $data['date_create'] ?? date('c'),
            $data['date_modify'] ?? date('c'),
            isset($data['partner_email']) ? strtolower(trim((string) $data['partner_email'])) : null,
            $enc['json'],
            date('c'),
        ]);
        try {
            self::pdo()->prepare('UPDATE deals SET pesel_hash = ? WHERE id = ?')->execute([$enc['pesel_hash'], $id]);
        } catch (\Throwable) {
            /* kolumna doklejana w FeatureSchema */
        }
        Cache::bustDeals();
        return $id;
    }

    public static function touchDealModified(int $dealId): void
    {
        $st = self::pdo()->prepare('UPDATE deals SET date_modify = ? WHERE id = ?');
        $st->execute([date('c'), $dealId]);
        Cache::bustDeals();
    }

    public static function setNextContactAt(int $dealId, ?string $at, ?string $by = null): void
    {
        $deal = self::getDeal($dealId);
        $oldRaw = $deal['next_contact_at'] ?? null;
        $val = trim((string) $at);
        if ($val === '') {
            $val = null;
        } elseif (strtotime($val) === false) {
            throw new \InvalidArgumentException('Nieprawidłowa data kolejnego kontaktu');
        } else {
            $ts = strtotime($val);
            $val = $ts ? date('c', $ts) : $val;
        }
        $st = self::pdo()->prepare('UPDATE deals SET next_contact_at = ?, date_modify = ? WHERE id = ?');
        $st->execute([$val, date('c'), $dealId]);
        try {
            $actor = $by ?? (string) (Auth::session()['email'] ?? 'system');
            FieldHistory::record(
                $dealId,
                'next_contact_at',
                self::scalarString($oldRaw),
                self::scalarString($val),
                $actor
            );
        } catch (\Throwable) {
            /* ignore */
        }
        try {
            self::pdo()->prepare('DELETE FROM sla_reminders_sent WHERE deal_id = ? AND kind = ?')
                ->execute([$dealId, 'next_contact']);
        } catch (\Throwable) {
            /* ignore */
        }
        Cache::bustDeals();
    }

    public static function setOfferFields(int $dealId, ?string $price, ?string $power, ?string $terms, ?string $by = null): void
    {
        $deal = self::getDeal($dealId);
        if (!$deal) {
            return;
        }
        $actor = $by ?? (string) (Auth::session()['email'] ?? 'system');
        FieldHistory::recordScalarChanges($dealId, $deal, [
            'offer_price' => $price,
            'offer_power' => $power,
            'offer_terms' => $terms,
        ], $actor);
        $st = self::pdo()->prepare(
            'UPDATE deals SET offer_price = ?, offer_power = ?, offer_terms = ?, date_modify = ? WHERE id = ?'
        );
        $st->execute([$price, $power, $terms, date('c'), $dealId]);
        Cache::bustDeals();
    }

    private static function scalarString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $s = trim((string) $value);
        return $s === '' ? null : $s;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function listOverdueNextContacts(string $email, bool $seeAll, int $limit = 15): array
    {
        $now = date('c');
        $limit = max(1, min(50, $limit));
        if ($seeAll) {
            $st = self::pdo()->prepare(
                "SELECT id, title, partner_email, next_contact_at FROM deals
                 WHERE COALESCE(anonymized,0) = 0
                   AND next_contact_at IS NOT NULL AND trim(next_contact_at) != ''
                   AND next_contact_at <= ?
                 ORDER BY next_contact_at LIMIT ?"
            );
            $st->bindValue(1, $now);
            $st->bindValue(2, $limit, \PDO::PARAM_INT);
            $st->execute();
        } else {
            $st = self::pdo()->prepare(
                "SELECT id, title, partner_email, next_contact_at FROM deals
                 WHERE COALESCE(anonymized,0) = 0
                   AND lower(IFNULL(partner_email,'')) = lower(?)
                   AND next_contact_at IS NOT NULL AND trim(next_contact_at) != ''
                   AND next_contact_at <= ?
                 ORDER BY next_contact_at LIMIT ?"
            );
            $st->bindValue(1, $email);
            $st->bindValue(2, $now);
            $st->bindValue(3, $limit, \PDO::PARAM_INT);
            $st->execute();
        }
        return $st->fetchAll() ?: [];
    }

    /**
     * Terminy next_contact_at w zakresie (kalendarz).
     *
     * @return list<array<string,mixed>>
     */
    public static function listNextContactsInRange(string $email, bool $seeAll, string $from, string $to, int $limit = 500): array
    {
        $from = trim($from);
        $to = trim($to);
        $limit = max(1, min(1000, $limit));
        if ($from === '' || $to === '') {
            return [];
        }
        $fromTs = strtotime($from);
        $toTs = strtotime($to);
        if ($fromTs === false || $toTs === false) {
            return [];
        }
        $fromIso = date('c', $fromTs);
        $toIso = date('c', $toTs);
        if ($seeAll) {
            $st = self::pdo()->prepare(
                "SELECT d.id, d.title, d.partner_email, d.next_contact_at, d.stage_id, d.contact_id,
                        c.name AS contact_name
                 FROM deals d
                 LEFT JOIN contacts c ON c.id = d.contact_id
                 WHERE COALESCE(d.anonymized,0) = 0
                   AND d.next_contact_at IS NOT NULL AND trim(d.next_contact_at) != ''
                   AND d.next_contact_at >= ? AND d.next_contact_at <= ?
                 ORDER BY d.next_contact_at
                 LIMIT ?"
            );
            $st->bindValue(1, $fromIso);
            $st->bindValue(2, $toIso);
            $st->bindValue(3, $limit, \PDO::PARAM_INT);
            $st->execute();
        } else {
            $st = self::pdo()->prepare(
                "SELECT d.id, d.title, d.partner_email, d.next_contact_at, d.stage_id, d.contact_id,
                        c.name AS contact_name
                 FROM deals d
                 LEFT JOIN contacts c ON c.id = d.contact_id
                 WHERE COALESCE(d.anonymized,0) = 0
                   AND lower(IFNULL(d.partner_email,'')) = lower(?)
                   AND d.next_contact_at IS NOT NULL AND trim(d.next_contact_at) != ''
                   AND d.next_contact_at >= ? AND d.next_contact_at <= ?
                 ORDER BY d.next_contact_at
                 LIMIT ?"
            );
            $st->bindValue(1, $email);
            $st->bindValue(2, $fromIso);
            $st->bindValue(3, $toIso);
            $st->bindValue(4, $limit, \PDO::PARAM_INT);
            $st->execute();
        }
        return $st->fetchAll() ?: [];
    }

    public static function wwwClaimTtlMinutes(): int
    {
        return max(5, min(240, (int) Config::get('WWW_CLAIM_MIN', '20')));
    }

    /** @return array{by:string,at:string,active:bool}|null */
    public static function wwwClaimInfo(?array $deal): ?array
    {
        if (!$deal) {
            return null;
        }
        $by = strtolower(trim((string) ($deal['www_claim_by'] ?? '')));
        $at = trim((string) ($deal['www_claim_at'] ?? ''));
        if ($by === '' || $at === '') {
            return null;
        }
        $ts = strtotime($at);
        if ($ts === false) {
            return null;
        }
        $active = (time() - $ts) < (self::wwwClaimTtlMinutes() * 60);
        return ['by' => $by, 'at' => date('c', $ts), 'active' => $active];
    }

    public static function setWwwClaim(int $dealId, string $byEmail): void
    {
        $by = strtolower(trim($byEmail));
        if ($by === '' || $dealId <= 0) {
            return;
        }
        $st = self::pdo()->prepare(
            'UPDATE deals SET www_claim_by = ?, www_claim_at = ? WHERE id = ?'
        );
        $st->execute([$by, date('c'), $dealId]);
    }

    public static function clearWwwClaim(int $dealId): void
    {
        if ($dealId <= 0) {
            return;
        }
        $st = self::pdo()->prepare(
            'UPDATE deals SET www_claim_by = NULL, www_claim_at = NULL WHERE id = ?'
        );
        $st->execute([$dealId]);
    }

    public static function assignDealPartner(int $dealId, string $partnerEmail): void
    {
        $partnerEmail = strtolower(trim($partnerEmail));
        $deal = self::getDeal($dealId);
        if (!$deal) {
            throw new \RuntimeException('Lead not found');
        }
        $fields = $deal['fields'] ?? [];
        $fields[Config::partnerEmailField()] = $partnerEmail;
        $enc = self::encodeDealCustomFields(is_array($fields) ? $fields : []);
        $st = self::pdo()->prepare(
            'UPDATE deals SET partner_email = ?, custom_fields = ?, pesel_hash = ?, date_modify = ? WHERE id = ?'
        );
        $st->execute([
            $partnerEmail !== '' ? $partnerEmail : null,
            $enc['json'],
            $enc['pesel_hash'],
            date('c'),
            $dealId,
        ]);
        Cache::bustDeals();
    }

    public static function setDealStage(int $dealId, string $stageId): void
    {
        $st = self::pdo()->prepare('UPDATE deals SET stage_id = ?, date_modify = ? WHERE id = ?');
        $st->execute([$stageId, date('c'), $dealId]);
        Cache::bustDeals();
    }

    public static function setDealLose(int $dealId, string $stageId, ?string $reason): void
    {
        $reason = $reason !== null ? mb_substr(trim($reason), 0, 200) : null;
        if ($reason === '') {
            $reason = null;
        }
        $st = self::pdo()->prepare(
            'UPDATE deals SET stage_id = ?, lose_reason = ?, date_modify = ? WHERE id = ?'
        );
        $st->execute([$stageId, $reason, date('c'), $dealId]);
        Cache::bustDeals();
    }

    /** @return list<array<string,mixed>> */
    public static function listDealCommentsLocal(int $dealId): array
    {
        $st = self::pdo()->prepare(
            'SELECT * FROM deal_comments WHERE deal_id = ? ORDER BY id DESC LIMIT 200'
        );
        $st->execute([$dealId]);
        return $st->fetchAll() ?: [];
    }

    public static function addDealCommentLocal(
        int $dealId,
        string $authorEmail,
        string $authorName,
        string $body,
        bool $fromSales,
        ?int $replyTo = null
    ): int {
        $st = self::pdo()->prepare(
            'INSERT INTO deal_comments (deal_id, author_email, author_name, body, reply_to, from_sales, created_at)
             VALUES (?,?,?,?,?,?,?)'
        );
        $st->execute([
            $dealId,
            strtolower(trim($authorEmail)),
            $authorName !== '' ? $authorName : null,
            $body,
            $replyTo,
            $fromSales ? 1 : 0,
            date('c'),
        ]);
        return (int) self::pdo()->lastInsertId();
    }

    /**
     * Usuń pojedynczy komentarz. Zwraca true jeśli usunięto, false jeśli nie znaleziono.
     * Opcjonalnie ogranicza do konkretnego deal_id (bezpieczeństwo: nie można usunąć cudzego).
     */
    public static function deleteDealComment(int $commentId, ?int $dealId = null): bool
    {
        if ($dealId !== null) {
            $st = self::pdo()->prepare('DELETE FROM deal_comments WHERE id = ? AND deal_id = ?');
            $st->execute([$commentId, $dealId]);
        } else {
            $st = self::pdo()->prepare('DELETE FROM deal_comments WHERE id = ?');
            $st->execute([$commentId]);
        }
        return $st->rowCount() > 0;
    }

    /**
     * Pobierz pojedynczy komentarz (do weryfikacji autora przed usunięciem).
     * @return array<string,mixed>|null
     */
    public static function getDealComment(int $commentId): ?array
    {
        $st = self::pdo()->prepare('SELECT * FROM deal_comments WHERE id = ? LIMIT 1');
        $st->execute([$commentId]);
        $row = $st->fetch();
        return $row ?: null;
    }

    /**
     * Lista dealów dla panelu biura (paginacja).
     * @param ''|'none'|'assigned' $partnerFilter
     * @return array{rows:list<array<string,mixed>>,total:int}
     */
    public static function listDealsAdmin(
        int $limit = 50,
        int $offset = 0,
        string $q = '',
        string $stage = '',
        string $partnerFilter = '',
        string $pipeline = '',
        string $sourceHost = '',
        string $assignee = '',
        bool $excludeWww = false,
        bool $oldestFirst = false,
        string $wwwGroup = '',
        ?array $sourceHosts = null
    ): array {
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);
        $where = ' WHERE 1=1';
        $params = [];
        $q = trim($q);
        if ($q !== '') {
            $like = '%' . $q . '%';
            $search = [
                'CAST(d.id AS TEXT) LIKE ?',
                'IFNULL(d.title,\'\') LIKE ?',
                'IFNULL(d.partner_email,\'\') LIKE ?',
                'IFNULL(d.custom_fields,\'\') LIKE ?',
                'IFNULL(c.name,\'\') LIKE ?',
                'IFNULL(c.phone,\'\') LIKE ?',
                'IFNULL(c.email,\'\') LIKE ?',
            ];
            array_push($params, $like, $like, $like, $like, $like, $like, $like);
            $digits = preg_replace('/\D+/', '', $q) ?? '';
            if (strlen($digits) >= 4) {
                $search[] = "replace(replace(replace(IFNULL(c.phone,''),' ',''),'-',''),'+','') LIKE ?";
                $params[] = '%' . $digits . '%';
            }
            $cryptoIds = self::contactIdsMatchingPlainSearch($q);
            if ($cryptoIds !== []) {
                $search[] = 'd.contact_id IN (' . implode(',', array_fill(0, count($cryptoIds), '?')) . ')';
                array_push($params, ...$cryptoIds);
            }
            if (strlen($digits) === 11) {
                $peselHash = DealFields::peselHash($digits);
                if ($peselHash !== null) {
                    $search[] = 'IFNULL(d.pesel_hash,\'\') = ?';
                    $params[] = $peselHash;
                }
            }
            $where .= ' AND (' . implode(' OR ', $search) . ')';
        }
        if ($stage === 'NEW') {
            $where .= " AND (IFNULL(d.stage_id,'') = '' OR d.stage_id = 'NEW' OR d.stage_id LIKE '%:NEW')";
        } elseif ($stage !== '' && $stage !== 'all') {
            $where .= ' AND d.stage_id = ?';
            $params[] = $stage;
        }
        if ($partnerFilter === 'none') {
            $where .= ' AND (d.partner_email IS NULL OR TRIM(d.partner_email) = \'\')';
        } elseif ($partnerFilter === 'assigned') {
            $where .= ' AND d.partner_email IS NOT NULL AND TRIM(d.partner_email) != \'\'';
        }
        $assignee = strtolower(trim($assignee));
        if ($assignee !== '' && filter_var($assignee, FILTER_VALIDATE_EMAIL)) {
            $where .= ' AND LOWER(TRIM(IFNULL(d.partner_email,\'\'))) = ?';
            $params[] = $assignee;
        }
        if ($pipeline === 'www') {
            $where .= " AND (d.title LIKE 'WWW ·%' OR IFNULL(d.custom_fields,'') LIKE '%\"PUBLIC_FORM_KIND\":\"www\"%')";
        } elseif ($excludeWww) {
            $where .= " AND NOT (d.title LIKE 'WWW ·%' OR IFNULL(d.custom_fields,'') LIKE '%\"PUBLIC_FORM_KIND\":\"www\"%')";
        } elseif ($pipeline !== '' && Pipelines::exists($pipeline)) {
            $where .= Pipelines::sqlTitleClause('d.title', Pipelines::get($pipeline)['titles'] ?? [], $params);
        }
        $sourceHost = strtolower(trim($sourceHost));
        $sourceHost = preg_replace('/^www\./', '', $sourceHost) ?? $sourceHost;
        if ($sourceHost !== '' && preg_match('/^[a-z0-9.\-]+$/', $sourceHost)) {
            $where .= ' AND IFNULL(d.custom_fields,\'\') LIKE ?';
            $params[] = '%"PUBLIC_FORM_HOST":"' . $sourceHost . '"%';
        }
        $wwwGroup = preg_replace('/[^a-z]/', '', strtolower(trim($wwwGroup))) ?? '';
        if ($wwwGroup !== '' && in_array($wwwGroup, ['a', 'b'], true)) {
            $where .= ' AND IFNULL(d.custom_fields,\'\') LIKE ?';
            $params[] = '%"PUBLIC_FORM_GROUP":"' . $wwwGroup . '"%';
        }
        if (is_array($sourceHosts)) {
            $clean = [];
            foreach ($sourceHosts as $h) {
                $n = WwwSources::normalizeHost((string) $h);
                if ($n !== '') {
                    $clean[$n] = $n;
                }
            }
            $clean = array_values($clean);
            if ($clean === []) {
                $where .= ' AND 1=0';
            } else {
                $ors = [];
                foreach ($clean as $h) {
                    $ors[] = 'IFNULL(d.custom_fields,\'\') LIKE ?';
                    $params[] = '%"PUBLIC_FORM_HOST":"' . $h . '"%';
                }
                $where .= ' AND (' . implode(' OR ', $ors) . ')';
            }
        }
        $from = ' FROM deals d LEFT JOIN contacts c ON c.id = d.contact_id';
        $stCount = self::pdo()->prepare('SELECT COUNT(*)' . $from . $where);
        $stCount->execute($params);
        $total = (int) $stCount->fetchColumn();
        $order = ($pipeline === 'www' || ($pipeline !== '' && $oldestFirst))
            ? ($oldestFirst ? 'd.date_create ASC, d.id ASC' : 'd.date_create DESC, d.id DESC')
            : 'd.date_modify DESC';
        $st = self::pdo()->prepare(
            'SELECT d.*' . $from . $where . ' ORDER BY ' . $order . ' LIMIT ' . $limit . ' OFFSET ' . $offset
        );
        $st->execute($params);
        $rows = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $row['fields'] = json_decode((string) ($row['custom_fields'] ?? '{}'), true) ?: [];
            $rows[] = $row;
        }
        return ['rows' => $rows, 'total' => $total];
    }

    /** Fragment SQL: lead z publicznego formularza na stronie (legacy WWW + program AI/Energetyka). */
    private static function publicWebFormDealSql(string $alias = ''): string
    {
        $p = $alias !== '' ? $alias . '.' : '';
        $cf = "IFNULL({$p}custom_fields,'')";
        $title = "{$p}title";
        return "({$cf} LIKE '%\"PUBLIC_FORM_HOST\":%'
             OR {$cf} LIKE '%\"PUBLIC_FORM\":\"1\"%'
             OR {$title} LIKE 'WWW ·%'
             OR {$cf} LIKE '%\"PUBLIC_FORM_KIND\":\"www\"%')";
    }

    /** @return list<array{host:string,count:int}> */
    public static function listWwwLeadSources(?array $sourceHosts = null): array
    {
        $st = self::pdo()->query(
            'SELECT custom_fields FROM deals WHERE ' . self::publicWebFormDealSql()
        );
        $allow = null;
        if (is_array($sourceHosts)) {
            $allow = [];
            foreach ($sourceHosts as $h) {
                $n = WwwSources::normalizeHost((string) $h);
                if ($n !== '') {
                    $allow[$n] = true;
                }
            }
        }
        $counts = [];
        foreach ($st ? ($st->fetchAll() ?: []) : [] as $row) {
            $fields = json_decode((string) ($row['custom_fields'] ?? '{}'), true);
            if (!is_array($fields)) {
                continue;
            }
            $host = WwwSources::normalizeHost((string) ($fields['PUBLIC_FORM_HOST'] ?? ''));
            if ($host === '') {
                $host = '(nieznane)';
            }
            if (is_array($allow) && $host !== '(nieznane)' && !isset($allow[$host])) {
                continue;
            }
            $counts[$host] = ($counts[$host] ?? 0) + 1;
        }
        arsort($counts);
        $out = [];
        foreach ($counts as $host => $count) {
            $out[] = ['host' => $host, 'count' => $count];
        }
        return $out;
    }

    /** @return array<string,int> */
    public static function countProgramByStage(
        string $pipeline,
        ?array $sourceHosts = null,
        string $assignee = '',
        string $sourceHost = '',
        string $partnerFilter = ''
    ): array {
        if ($pipeline === '' || !Pipelines::exists($pipeline)) {
            return [];
        }
        $out = [];
        foreach (self::programDealsForAggregation($pipeline, $sourceHosts, $assignee, $sourceHost, $partnerFilter) as $d) {
            $sid = trim((string) ($d['stage_id'] ?? 'NEW'));
            if ($sid === '') {
                $sid = 'NEW';
            }
            $out[$sid] = ($out[$sid] ?? 0) + 1;
        }
        return $out;
    }

    /** @return list<array{host:string,count:int}> */
    public static function listProgramLeadSources(string $pipeline, ?array $sourceHosts = null, string $assignee = ''): array
    {
        if ($pipeline === '' || !Pipelines::exists($pipeline)) {
            return [];
        }
        $counts = [];
        foreach (self::programDealsForAggregation($pipeline, $sourceHosts, $assignee) as $d) {
            $fields = is_array($d['fields'] ?? null) ? $d['fields'] : [];
            $host = strtolower(trim((string) ($fields['PUBLIC_FORM_HOST'] ?? '')));
            if ($host === '') {
                continue;
            }
            $counts[$host] = ($counts[$host] ?? 0) + 1;
        }
        $out = [];
        foreach ($counts as $host => $count) {
            $out[] = ['host' => $host, 'count' => $count];
        }
        usort($out, static fn (array $a, array $b): int => ($b['count'] <=> $a['count']) ?: strcmp($a['host'], $b['host']));
        return $out;
    }

    /** Aggregate every page; listDealsAdmin deliberately caps a page at 200 rows. */
    private static function programDealsForAggregation(
        string $pipeline, ?array $sourceHosts, string $assignee = '',
        string $sourceHost = '', string $partnerFilter = ''
    ): \Generator {
        $offset = 0;
        do {
            $batch = self::listDealsAdmin(200, $offset, '', '', $partnerFilter, $pipeline,
                $sourceHost, $assignee, false, true, '', $sourceHosts);
            foreach ($batch['rows'] as $row) {
                yield $row;
            }
            $offset += count($batch['rows']);
        } while ($batch['rows'] !== [] && $offset < $batch['total']);
    }

    /** @return array<string,int> */
    public static function countWwwByStage(?array $sourceHosts = null): array
    {
        if (!is_array($sourceHosts)) {
            $st = self::pdo()->query(
                'SELECT IFNULL(stage_id, \'NEW\') AS stage_id, COUNT(*) AS c FROM deals
                 WHERE ' . self::publicWebFormDealSql() . '
                 GROUP BY stage_id'
            );
            $out = [];
            foreach ($st ? ($st->fetchAll() ?: []) : [] as $row) {
                $sid = trim((string) ($row['stage_id'] ?? 'NEW'));
                if ($sid === '') {
                    $sid = 'NEW';
                }
                $out[$sid] = (int) ($row['c'] ?? 0);
            }
            return $out;
        }
        $batch = self::listDealsAdmin(5000, 0, '', '', '', 'www', '', '', false, false, '', $sourceHosts);
        $out = [];
        foreach ($batch['rows'] as $d) {
            $sid = trim((string) ($d['stage_id'] ?? 'NEW'));
            if ($sid === '') {
                $sid = 'NEW';
            }
            $out[$sid] = ($out[$sid] ?? 0) + 1;
        }
        return $out;
    }

    /** @param array{deal_id:int,kind:string,original_name:string,stored_name:string,mime?:string,size?:int,uploaded_by?:string} $data */
    public static function insertDealFile(array $data): int
    {
        $st = self::pdo()->prepare(
            'INSERT INTO deal_files (deal_id, kind, original_name, stored_name, mime, size, uploaded_by, created_at)
             VALUES (?,?,?,?,?,?,?,?)'
        );
        $st->execute([
            (int) $data['deal_id'],
            (string) ($data['kind'] ?? 'inne'),
            (string) $data['original_name'],
            (string) $data['stored_name'],
            $data['mime'] ?? null,
            (int) ($data['size'] ?? 0),
            isset($data['uploaded_by']) ? strtolower(trim((string) $data['uploaded_by'])) : null,
            date('c'),
        ]);
        return (int) self::pdo()->lastInsertId();
    }

    /** @return list<array<string,mixed>> */
    public static function listDealFiles(int $dealId): array
    {
        $st = self::pdo()->prepare('SELECT * FROM deal_files WHERE deal_id = ? ORDER BY id DESC');
        $st->execute([$dealId]);
        return $st->fetchAll() ?: [];
    }

    public static function getDealFile(int $fileId): ?array
    {
        $st = self::pdo()->prepare('SELECT * FROM deal_files WHERE id = ?');
        $st->execute([$fileId]);
        $row = $st->fetch();
        return $row ?: null;
    }

    /** @param array<string,mixed> $data */
    public static function insertInstallJob(array $data): int
    {
        $now = date('c');
        $st = self::pdo()->prepare(
            'INSERT INTO install_jobs (deal_id, title, scheduled_at, status, crew, address, notes, created_by, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?)'
        );
        $st->execute([
            $data['deal_id'] ?? null,
            $data['title'],
            $data['scheduled_at'],
            $data['status'] ?? 'planned',
            $data['crew'] ?? '',
            $data['address'] ?? '',
            $data['notes'] ?? '',
            $data['created_by'] ?? null,
            $now,
            $now,
        ]);
        return (int) self::pdo()->lastInsertId();
    }

    /** @param array<string,mixed> $data */
    public static function updateInstallJob(int $id, array $data): void
    {
        $st = self::pdo()->prepare(
            'UPDATE install_jobs SET deal_id=?, title=?, scheduled_at=?, status=?, crew=?, address=?, notes=?, updated_at=? WHERE id=?'
        );
        $st->execute([
            $data['deal_id'] ?? null,
            $data['title'],
            $data['scheduled_at'],
            $data['status'],
            $data['crew'] ?? '',
            $data['address'] ?? '',
            $data['notes'] ?? '',
            date('c'),
            $id,
        ]);
    }

    public static function getInstallJob(int $id): ?array
    {
        $st = self::pdo()->prepare('SELECT * FROM install_jobs WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch();
        return $row ?: null;
    }

    public static function deleteInstallJob(int $id): void
    {
        $st = self::pdo()->prepare('DELETE FROM install_jobs WHERE id = ?');
        $st->execute([$id]);
    }

    /** @return list<array<string,mixed>> */
    public static function listInstallJobs(?string $from = null, ?string $to = null, string $status = ''): array
    {
        $where = ' WHERE 1=1';
        $params = [];
        if ($from) {
            $where .= ' AND scheduled_at >= ?';
            $params[] = $from;
        }
        if ($to) {
            $where .= ' AND scheduled_at <= ?';
            $params[] = $to;
        }
        if ($status !== '' && $status !== 'all') {
            $where .= ' AND status = ?';
            $params[] = $status;
        }
        $st = self::pdo()->prepare('SELECT * FROM install_jobs' . $where . ' ORDER BY scheduled_at ASC');
        $st->execute($params);
        return $st->fetchAll() ?: [];
    }

    /** @return list<array<string,mixed>> */
    public static function listInstallJobsForDeal(int $dealId): array
    {
        $st = self::pdo()->prepare('SELECT * FROM install_jobs WHERE deal_id = ? ORDER BY scheduled_at ASC');
        $st->execute([$dealId]);
        return $st->fetchAll() ?: [];
    }

    /** @param array<string,mixed> $row */
    private static function contactRowOut(array $row): array
    {
        if (!AtRestCrypto::enabled()) {
            return $row;
        }
        if (array_key_exists('phone', $row) && $row['phone'] !== null && $row['phone'] !== '') {
            $row['phone'] = AtRestCrypto::openString((string) $row['phone']);
        }
        if (array_key_exists('email', $row) && $row['email'] !== null && $row['email'] !== '') {
            $row['email'] = AtRestCrypto::openString((string) $row['email']);
        }
        return $row;
    }
}

