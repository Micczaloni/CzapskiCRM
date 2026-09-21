<?php
declare(strict_types=1);

namespace Crm;

/** RODO: zgody, rejestr dostępu do danych, retencja. */
final class Rodo
{
    public const POLICY_VERSION = '2026-09';

    public static function ensureSchema(): void
    {
        Db::pdo()->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS rodo_consents (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_email TEXT NOT NULL,
  consent_type TEXT NOT NULL,
  policy_version TEXT NOT NULL,
  accepted_at TEXT NOT NULL,
  ip TEXT,
  user_agent TEXT,
  -- Rozszerzony zapis wg EROD (wersja klauzuli + cel + zakres + sposób uzyskania)
  legal_basis TEXT,
  purpose TEXT,
  scope TEXT,
  collection_method TEXT,
  clause_text_hash TEXT
);
CREATE INDEX IF NOT EXISTS idx_rodo_consents_email ON rodo_consents(user_email);
-- Blokada przetwarzania po wycofaniu zgody
CREATE TABLE IF NOT EXISTS rodo_processing_blocks (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  subject_key TEXT NOT NULL,
  block_reason TEXT NOT NULL DEFAULT 'consent_withdrawn',
  blocked_at TEXT NOT NULL,
  blocked_by TEXT NOT NULL,
  deal_ids TEXT,
  contact_ids TEXT,
  notes TEXT
);
CREATE INDEX IF NOT EXISTS idx_rodo_blocks_key ON rodo_processing_blocks(subject_key);
CREATE TABLE IF NOT EXISTS rodo_access_log (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  actor_email TEXT NOT NULL,
  subject_type TEXT NOT NULL,
  subject_id TEXT NOT NULL,
  action TEXT NOT NULL,
  detail TEXT,
  ip TEXT,
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_rodo_access_created ON rodo_access_log(created_at);
CREATE TABLE IF NOT EXISTS rodo_subject_requests (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  contact_id INTEGER,
  subject_email TEXT,
  subject_phone TEXT,
  request_type TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'open',
  actor_email TEXT NOT NULL,
  note TEXT,
  created_at TEXT NOT NULL,
  closed_at TEXT
);
CREATE INDEX IF NOT EXISTS idx_rodo_subject_created ON rodo_subject_requests(created_at);
CREATE TABLE IF NOT EXISTS rodo_breaches (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  discovered_at TEXT NOT NULL,
  description TEXT NOT NULL,
  categories TEXT,
  estimated_subjects INTEGER,
  notified_authority INTEGER NOT NULL DEFAULT 0,
  notified_subjects INTEGER NOT NULL DEFAULT 0,
  actor_email TEXT NOT NULL,
  created_at TEXT NOT NULL
);
SQL);
        Db::ensureColumnPublic('rodo_consents', 'withdrawn_at', 'TEXT');
        Db::ensureColumnPublic('rodo_consents', 'withdraw_method', 'TEXT');
        Db::ensureColumnPublic('rodo_consents', 'legal_basis', 'TEXT');
        Db::ensureColumnPublic('rodo_consents', 'purpose', 'TEXT');
        Db::ensureColumnPublic('rodo_consents', 'scope', 'TEXT');
        Db::ensureColumnPublic('rodo_consents', 'collection_method', 'TEXT');
        Db::ensureColumnPublic('rodo_consents', 'clause_text_hash', 'TEXT');
    }

    public static function hasConsent(string $email, string $type = 'privacy_policy'): bool
    {
        self::ensureSchema();
        $st = Db::pdo()->prepare(
            'SELECT 1 FROM rodo_consents WHERE user_email = ? AND consent_type = ? AND policy_version = ?
             AND withdrawn_at IS NULL LIMIT 1'
        );
        $st->execute([strtolower(trim($email)), $type, self::POLICY_VERSION]);
        return (bool) $st->fetchColumn();
    }

    public static function acceptConsent(string $email, string $type = 'privacy_policy'): void
    {
        self::ensureSchema();
        $st = Db::pdo()->prepare(
            'INSERT INTO rodo_consents (user_email, consent_type, policy_version, accepted_at, ip, user_agent) VALUES (?,?,?,?,?,?)'
        );
        $st->execute([
            strtolower(trim($email)),
            $type,
            self::POLICY_VERSION,
            date('c'),
            Security::clientIp(),
            mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250),
        ]);
        Db::addAudit($email, 'rodo_consent', null, $type, null, self::POLICY_VERSION);
    }

    public static function logAccess(
        string $actorEmail,
        string $subjectType,
        string $subjectId,
        string $action,
        ?string $detail = null
    ): void {
        self::ensureSchema();
        $st = Db::pdo()->prepare(
            'INSERT INTO rodo_access_log (actor_email, subject_type, subject_id, action, detail, ip, created_at)
             VALUES (?,?,?,?,?,?,?)'
        );
        $st->execute([
            strtolower(trim($actorEmail)),
            $subjectType,
            (string) $subjectId,
            $action,
            $detail !== null ? mb_substr($detail, 0, 500) : null,
            Security::clientIp(),
            date('c'),
        ]);
    }

    /** Dni przechowywania logów dostępu (domyślnie 365). */
    public static function retentionDays(): int
    {
        $v = Db::getAppMeta('rodo_retention_days', '365');
        $n = (int) ($v !== '' ? $v : 365);
        return max(30, min(2555, $n));
    }

    public static function setRetentionDays(int $days): void
    {
        Db::setAppMeta('rodo_retention_days', (string) max(30, min(2555, $days)));
    }

    /** Usuwa stare wpisy access log + opcjonalnie stare audit (tylko admin). */
    public static function purgeExpired(): array
    {
        self::ensureSchema();
        $days = self::retentionDays();
        $cutoff = date('c', time() - $days * 86400);
        $st = Db::pdo()->prepare('DELETE FROM rodo_access_log WHERE created_at < ?');
        $st->execute([$cutoff]);
        $access = $st->rowCount();
        return ['access_log' => $access, 'cutoff' => $cutoff, 'days' => $days];
    }

    /** @return list<array<string,mixed>> */
    public static function recentAccess(int $limit = 100): array
    {
        self::ensureSchema();
        $st = Db::pdo()->prepare('SELECT * FROM rodo_access_log ORDER BY id DESC LIMIT ?');
        $st->bindValue(1, max(1, min(500, $limit)), \PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll() ?: [];
    }

    /** @return list<array<string,mixed>> */
    public static function consentsForUser(string $email): array
    {
        self::ensureSchema();
        $st = Db::pdo()->prepare('SELECT * FROM rodo_consents WHERE user_email = ? ORDER BY id DESC');
        $st->execute([strtolower(trim($email))]);
        return $st->fetchAll() ?: [];
    }

    /**
     * Wycofanie zgody wg EROD: równie łatwe jak udzielenie + natychmiastowa blokada przetwarzania.
     *
     * Zgodnie z EROD wytyczne 05/2020 pkt 3.3:
     *  – wycofanie musi być równie łatwe jak udzielenie
     *  – przetwarzanie oparte WYŁĄCZNIE na zgodzie musi zatrzymać się natychmiast
     *  – dane bez innej podstawy prawnej muszą być usunięte/zanonimizowane
     *
     * @param string $email        adres e-mail lub klucz podmiotu
     * @param string $type         typ zgody do wycofania
     * @param string $revokedBy    kto wycofuje (email admina lub 'self')
     * @param string $method       sposób wycofania (e.g. 'portal', 'email', 'phone', 'form')
     * @param bool   $blockProcessing  czy natychmiast zablokować przetwarzanie
     * @return array{revoked:int, block_id:int|null}
     */
    public static function revokeConsent(
        string $email,
        string $type = 'privacy_policy',
        string $revokedBy = 'self',
        string $method = 'portal',
        bool $blockProcessing = true
    ): array {
        self::ensureSchema();
        $now = date('c');
        $key = strtolower(trim($email));

        $st = Db::pdo()->prepare(
            'UPDATE rodo_consents SET withdrawn_at = ?, withdraw_method = ?
             WHERE user_email = ? AND consent_type = ? AND withdrawn_at IS NULL'
        );
        $st->execute([$now, $method, $key, $type]);
        $revoked = $st->rowCount();

        Db::addAudit($revokedBy, 'rodo_consent_revoke', null, $type, $method, self::POLICY_VERSION . ' | key:' . $key);
        self::logAccess($revokedBy, 'consent', $key, 'revoke', $type . ' via ' . $method);

        $blockId = null;
        if ($blockProcessing && $revoked > 0) {
            // Znajdź leady powiązane z tym podmiotem (do zablokowania)
            $dealIds = self::findDealIdsForSubject($key);
            $contactIds = self::findContactIdsForSubject($key);

            $st2 = Db::pdo()->prepare(
                'INSERT INTO rodo_processing_blocks
                 (subject_key, block_reason, blocked_at, blocked_by, deal_ids, contact_ids, notes)
                 VALUES (?,?,?,?,?,?,?)'
            );
            $st2->execute([
                $key,
                'consent_withdrawn:' . $type,
                $now,
                $revokedBy,
                $dealIds !== [] ? implode(',', $dealIds) : null,
                $contactIds !== [] ? implode(',', $contactIds) : null,
                'Wycofanie zgody ' . $type . ' metodą ' . $method . '. Przetwarzanie zablokowane.',
            ]);
            $blockId = (int) Db::pdo()->lastInsertId();

            // Oznacz leady flagą consent_withdrawn jeśli kolumna istnieje
            if ($dealIds !== []) {
                try {
                    Db::ensureColumnPublic('deals', 'consent_withdrawn', 'INTEGER NOT NULL DEFAULT 0');
                    $placeholders = implode(',', array_fill(0, count($dealIds), '?'));
                    Db::pdo()->prepare("UPDATE deals SET consent_withdrawn = 1 WHERE id IN ($placeholders)")
                        ->execute($dealIds);
                } catch (\Throwable) { /* nieblokujące */ }
            }
        }

        return ['revoked' => $revoked, 'block_id' => $blockId];
    }

    /** @return list<int> */
    private static function findDealIdsForSubject(string $key): array
    {
        $ids = [];
        // szukaj po emailu kontaktu
        $emailKey = filter_var($key, FILTER_VALIDATE_EMAIL) ? $key : null;
        $phoneKey = str_starts_with($key, 'tel:') ? substr($key, 4) : null;
        if ($emailKey !== null) {
            $st = Db::pdo()->prepare(
                'SELECT d.id FROM deals d
                 JOIN contacts c ON c.id = d.contact_id
                 WHERE lower(trim(c.email)) = ? LIMIT 200'
            );
            $st->execute([$emailKey]);
        } elseif ($phoneKey !== null) {
            $digits = preg_replace('/\D+/', '', $phoneKey) ?? '';
            $st = Db::pdo()->prepare(
                'SELECT d.id FROM deals d
                 JOIN contacts c ON c.id = d.contact_id
                 WHERE replace(replace(replace(c.phone," ",""),"-",""),"+","") LIKE ? LIMIT 200'
            );
            $st->execute(['%' . $digits . '%']);
        } else {
            return [];
        }
        foreach ($st->fetchAll() ?: [] as $row) {
            $ids[] = (int) $row['id'];
        }
        return $ids;
    }

    /** @return list<int> */
    private static function findContactIdsForSubject(string $key): array
    {
        $emailKey = filter_var($key, FILTER_VALIDATE_EMAIL) ? $key : null;
        if ($emailKey === null) {
            return [];
        }
        $st = Db::pdo()->prepare('SELECT id FROM contacts WHERE lower(trim(email)) = ? LIMIT 50');
        $st->execute([$emailKey]);
        $ids = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $ids[] = (int) $row['id'];
        }
        return $ids;
    }

    /**
     * Sprawdza czy podmiot ma aktywną blokadę przetwarzania.
     * Używać przed wysyłką maili marketingowych, eksportami, automatycznym przetwarzaniem.
     */
    public static function isProcessingBlocked(string $subjectKey): bool
    {
        self::ensureSchema();
        $st = Db::pdo()->prepare(
            'SELECT 1 FROM rodo_processing_blocks WHERE subject_key = ? LIMIT 1'
        );
        $st->execute([strtolower(trim($subjectKey))]);
        return (bool) $st->fetchColumn();
    }

    /** @return list<array<string,mixed>> */
    public static function processingBlocksForSubject(string $subjectKey): array
    {
        self::ensureSchema();
        $st = Db::pdo()->prepare(
            'SELECT * FROM rodo_processing_blocks WHERE subject_key = ? ORDER BY id DESC'
        );
        $st->execute([strtolower(trim($subjectKey))]);
        return $st->fetchAll() ?: [];
    }

    /**
     * Tekst klauzuli zgody wyświetlanej w formularzu publicznym.
     * SHA-256 tego tekstu jest przechowywany jako clause_text_hash.
     */
    public static function publicFormConsentClause(): string
    {
        return 'Wyrażam zgodę na przetwarzanie moich danych osobowych (imię, nazwisko, telefon, e-mail) '
             . 'przez [NAZWA FIRMY] w celu odpowiedzi na zapytanie i kontaktu handlowego. '
             . 'Dane będą przechowywane do czasu wycofania zgody lub zakończenia sprawy. '
             . 'Mam prawo dostępu, sprostowania, usunięcia, ograniczenia przetwarzania, '
             . 'wniesienia sprzeciwu oraz przenoszenia danych. Zgoda może być wycofana w każdej chwili. '
             . 'Wersja klauzuli: ' . self::POLICY_VERSION;
    }

    /**
     * Wersja do wywołania wewnątrz istniejącej transakcji PDO.
     * Nie otwiera własnej transakcji — pozwala atomowo powiązać lead + zgodę.
     * Zapisuje pełny zapis zgodny z EROD: wersja klauzuli, cel, zakres, sposób uzyskania.
     */
    public static function recordPublicConsentInTx(string $emailOrPhone, string $source, int $dealId = 0): void
    {
        $key = Security::sanitizeEmail($emailOrPhone);
        if ($key === '') {
            $digits = preg_replace('/\D+/', '', $emailOrPhone) ?? '';
            $key = $digits !== '' ? 'tel:' . $digits : '';
        }
        if ($key === '') {
            return;
        }
        self::ensureSchema();
        $detail = $source . ($dealId > 0 ? ' | deal:' . $dealId : '');
        $clauseHash = hash('sha256', self::publicFormConsentClause());

        $st = Db::pdo()->prepare(
            'INSERT INTO rodo_consents
             (user_email, consent_type, policy_version, accepted_at, ip, user_agent,
              legal_basis, purpose, scope, collection_method, clause_text_hash)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)'
        );
        $st->execute([
            $key,
            'public_form',
            self::POLICY_VERSION,
            date('c'),
            Security::clientIp(),
            mb_substr($detail . ' | ' . (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250),
            'consent_art6_1a',                               // podstawa: zgoda art. 6(1)(a) RODO
            'lead_capture_marketing_contact',                // cel: pozyskanie leada + kontakt handlowy
            'name,phone,email,message',                      // zakres: jakie dane
            'public_web_form',                               // sposób: formularz na stronie
            $clauseHash,                                     // hash treści klauzuli
        ]);
    }

    public static function recordPublicConsent(string $emailOrPhone, string $source): void
    {
        $key = Security::sanitizeEmail($emailOrPhone);
        if ($key === '') {
            $digits = preg_replace('/\D+/', '', $emailOrPhone) ?? '';
            $key = $digits !== '' ? 'tel:' . $digits : '';
        }
        if ($key === '') {
            return;
        }
        self::ensureSchema();
        $st = Db::pdo()->prepare(
            'INSERT INTO rodo_consents (user_email, consent_type, policy_version, accepted_at, ip, user_agent) VALUES (?,?,?,?,?,?)'
        );
        $st->execute([
            $key,
            'public_form',
            self::POLICY_VERSION,
            date('c'),
            Security::clientIp(),
            mb_substr($source . ' | ' . (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250),
        ]);
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function findContacts(string $q): array
    {
        $q = trim($q);
        if ($q === '' || mb_strlen($q) < 3) {
            return [];
        }
        $like = '%' . $q . '%';
        $st = Db::pdo()->prepare(
            'SELECT id, name, phone, email FROM contacts
             WHERE name LIKE ? OR email LIKE ? OR phone LIKE ?
             ORDER BY id DESC LIMIT 20'
        );
        $st->execute([$like, $like, $like]);
        return $st->fetchAll() ?: [];
    }

    /**
     * Prawo do usunięcia (art. 17) — anonimizacja kontaktu i powiązanych leadów.
     *
     * @return array{contact_id:int,deals:int}
     */
    public static function eraseContact(int $contactId, string $by): array
    {
        $contact = Db::getContact($contactId);
        if (!$contact) {
            throw new \RuntimeException('Nie znaleziono kontaktu.');
        }
        $deals = Db::listDealsByContact($contactId);
        $n = 0;
        foreach ($deals as $d) {
            $id = (int) ($d['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            DealLifecycle::anonymize($id, $by);
            $n++;
        }
        $st = Db::pdo()->prepare('UPDATE contacts SET name = ?, phone = NULL, email = NULL WHERE id = ?');
        $st->execute(['[zanonimizowany #' . $contactId . ']', $contactId]);
        self::addSubjectRequest($contactId, (string) ($contact['email'] ?? ''), (string) ($contact['phone'] ?? ''), 'erasure', $by, 'anonimizacja ' . $n . ' leadów');
        self::logAccess($by, 'contact', (string) $contactId, 'erase', (string) ($contact['name'] ?? ''));
        return ['contact_id' => $contactId, 'deals' => $n];
    }

    public static function addSubjectRequest(
        ?int $contactId,
        string $subjectEmail,
        string $subjectPhone,
        string $type,
        string $actor,
        ?string $note = null
    ): int {
        self::ensureSchema();
        $allowed = ['access', 'erasure', 'rectification', 'portability', 'restriction'];
        if (!in_array($type, $allowed, true)) {
            $type = 'access';
        }
        $st = Db::pdo()->prepare(
            'INSERT INTO rodo_subject_requests (contact_id, subject_email, subject_phone, request_type, status, actor_email, note, created_at)
             VALUES (?,?,?,?,?,?,?,?)'
        );
        $st->execute([
            $contactId,
            self::hashSubjectIdentifier($subjectEmail, 'email'),
            self::hashSubjectIdentifier($subjectPhone, 'phone'),
            $type,
            'done',
            strtolower(trim($actor)),
            $note !== null ? mb_substr($note, 0, 500) : null,
            date('c'),
        ]);
        return (int) Db::pdo()->lastInsertId();
    }

    /** Hash identyfikatora osoby — dowód żądania bez przechowywania PII w jawnej postaci. */
    private static function hashSubjectIdentifier(string $value, string $kind): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if ($kind === 'email') {
            $value = strtolower($value);
        } elseif ($kind === 'phone') {
            $value = preg_replace('/\D+/', '', $value) ?? '';
            if ($value === '') {
                return null;
            }
        }
        $pepper = Config::get('AUDIT_HMAC_KEY', '') ?: Config::sessionSecret();
        return 'sha256:' . hash('sha256', $kind . '|' . $value . '|' . $pepper);
    }

    /** @return list<array<string,mixed>> */
    public static function recentSubjectRequests(int $limit = 50): array
    {
        self::ensureSchema();
        $st = Db::pdo()->prepare('SELECT * FROM rodo_subject_requests ORDER BY id DESC LIMIT ?');
        $st->bindValue(1, max(1, min(200, $limit)), \PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll() ?: [];
    }

    public static function addBreach(string $actor, string $description, string $categories, int $estimated, bool $uo, bool $subjects): int
    {
        self::ensureSchema();
        $desc = trim($description);
        if ($desc === '' || mb_strlen($desc) < 8) {
            throw new \RuntimeException('Opisz naruszenie (min. 8 znaków).');
        }
        $st = Db::pdo()->prepare(
            'INSERT INTO rodo_breaches (discovered_at, description, categories, estimated_subjects, notified_authority, notified_subjects, actor_email, created_at)
             VALUES (?,?,?,?,?,?,?,?)'
        );
        $st->execute([
            date('c'),
            mb_substr($desc, 0, 2000),
            mb_substr(trim($categories), 0, 250),
            max(0, min(1000000, $estimated)),
            $uo ? 1 : 0,
            $subjects ? 1 : 0,
            strtolower(trim($actor)),
            date('c'),
        ]);
        Db::addAudit($actor, 'rodo_breach', null, null, null, 'zarejestrowano');
        return (int) Db::pdo()->lastInsertId();
    }

    /** @return list<array<string,mixed>> */
    public static function recentBreaches(int $limit = 50): array
    {
        self::ensureSchema();
        $st = Db::pdo()->prepare('SELECT * FROM rodo_breaches ORDER BY id DESC LIMIT ?');
        $st->bindValue(1, max(1, min(200, $limit)), \PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll() ?: [];
    }

    /**
     * Rejestr czynności przetwarzania (art. 30) — dokumentacja, nie zmienia danych.
     *
     * @return list<array{name:string,purpose:string,data:string,legal:string,retention:string}>
     */
    public static function processingActivities(): array
    {
        return [
            [
                'name' => 'Leady i kontakty CRM',
                'purpose' => 'Obsługa zapytań, sprzedaż programów, kontakt z klientem',
                'data' => 'imię, telefon, e-mail, adres, NIP, notatki, pliki oferty',
                'legal' => 'prawnie uzasadniony interes / wykonanie umowy / zgoda (formularz WWW)',
                'retention' => 'do zakończenia współpracy + okres przedawnienia roszczeń; anonimizacja na żądanie',
            ],
            [
                'name' => 'Konta użytkowników CRM',
                'purpose' => 'Logowanie, RBAC, rozliczenie pracy',
                'data' => 'e-mail służbowy, imię, rola, 2FA, logi logowania',
                'legal' => 'umowa / obowiązek prawny',
                'retention' => 'okres zatrudnienia/współpracy + 3 lata logów',
            ],
            [
                'name' => 'Formularze WWW',
                'purpose' => 'Pozyskanie zapytania ze strony',
                'data' => 'imię, telefon, e-mail (opcjonalnie), treść, URL źródła, UTM',
                'legal' => 'zgoda (checkbox RODO)',
                'retention' => 'jak leady; zgoda zapisana w rodo_consents',
            ],
            [
                'name' => 'Logi dostępu i audyt',
                'purpose' => 'Rozliczalność (art. 5 ust. 2), bezpieczeństwo',
                'data' => 'kto, kiedy, jakiego rekordu, IP',
                'legal' => 'obowiązek prawny / uzasadniony interes',
                'retention' => (string) self::retentionDays() . ' dni (konfigurowalne)',
            ],
        ];
    }

    /**
     * @return list<array{name:string,role:string,location:string,active:bool}>
     */
    public static function processors(): array
    {
        $smtp = Config::get('SMTP_HOST', '');
        $ceidg = Config::get('CEIDG_API_TOKEN', '') !== '';
        $autenti = Config::get('AUTENTI_CLIENT_ID', '') !== '';
        $bitrix = !Config::standalone() && Config::get('BITRIX_DOMAIN', '') !== '';
        return [
            ['name' => 'Hosting (baza SQLite)', 'role' => 'powierzający — infrastruktura UE', 'location' => 'PL/UE', 'active' => true],
            ['name' => 'SMTP (' . ($smtp !== '' ? $smtp : 'wyłączone') . ')', 'role' => 'procesor — poczta transakcyjna', 'location' => 'zależnie od operatora', 'active' => $smtp !== ''],
            ['name' => 'CEIDG / GUS (NIP)', 'role' => 'odbiorca — lookup firmy', 'location' => 'PL', 'active' => $ceidg],
            ['name' => 'Autenti', 'role' => 'procesor — podpisy', 'location' => 'PL/UE', 'active' => $autenti],
            ['name' => 'Bitrix24', 'role' => 'procesor — legacy sync (wyłączony w standalone)', 'location' => 'UE', 'active' => $bitrix],
        ];
    }

    /**
     * Checklista zgodności (nie blokuje aplikacji — tylko status dla admina).
     *
     * @return array{score:int,items:list<array{id:string,ok:bool,label:string,hint:string}>}
     */
    public static function checklist(): array
    {
        $secret = Config::get('SESSION_SECRET', '');
        $origins = Config::get('PUBLIC_FORM_ORIGINS', '*');
        $force2fa = strtolower(Config::get('FORCE_2FA', 'off'));
        $https = Security::isHttps() || !Config::isProduction();
        $items = [
            ['id' => 'secret', 'ok' => strlen($secret) >= 24 && $secret !== 'change-me-to-random-string-min-24-chars' && $secret !== 'crm-local-dev-secret', 'label' => 'Silny SESSION_SECRET', 'hint' => 'Min. 24 znaki, unikalny na środowisko.'],
            ['id' => 'https', 'ok' => $https, 'label' => 'TLS / HTTPS (produkcja)', 'hint' => 'Szyfrowanie w tranzycie. Lokalnie HTTP jest OK.'],
            ['id' => 'csrf', 'ok' => class_exists(Csrf::class, false) || class_exists(Csrf::class, true), 'label' => 'Tokeny CSRF', 'hint' => 'Mutacje API wymagają X-CSRF-Token.'],
            ['id' => 'export_token', 'ok' => Config::get('EXPORT_REQUIRE_TOKEN', '1') === '1', 'label' => 'Tokeny eksportu CSV', 'hint' => 'EXPORT_REQUIRE_TOKEN=1.'],
            ['id' => 'roles', 'ok' => true, 'label' => 'RBAC (handlowiec / koordynator / admin)', 'hint' => 'Minimalizacja dostępu do danych.'],
            ['id' => 'consent_staff', 'ok' => true, 'label' => 'Zgoda / akceptacja polityki (użytkownicy CRM)', 'hint' => 'Brama /rodo/zgoda.'],
            ['id' => 'consent_public', 'ok' => true, 'label' => 'Zgoda na formularzu WWW', 'hint' => 'Checkbox wymagany przed zapisem leada.'],
            ['id' => 'privacy', 'ok' => true, 'label' => 'Polityka prywatności', 'hint' => '/polityka-prywatnosci'],
            ['id' => 'origins', 'ok' => ($origins !== '*' && $origins !== '') || !Config::isProduction(), 'label' => 'Whitelist originów formularza', 'hint' => 'Na produkcji ustaw PUBLIC_FORM_ORIGINS na konkretne domeny (nie * i nie puste przy embedach).'],
            ['id' => 'turnstile', 'ok' => Turnstile::enabled() || !Config::isProduction(), 'label' => 'CAPTCHA Turnstile (prod)', 'hint' => 'TURNSTILE_SITE_KEY + TURNSTILE_SECRET_KEY z Cloudflare.'],
            ['id' => '2fa', 'ok' => $force2fa === 'all' || (!Config::isProduction() && in_array($force2fa, ['admin', 'all'], true)), 'label' => '2FA dla wszystkich użytkowników', 'hint' => 'FORCE_2FA=all (produkcja).'],
            ['id' => 'at_rest', 'ok' => Config::get('DATA_AT_REST', '0') === '1' || !Config::isProduction(), 'label' => 'Szyfrowanie PII w spoczynku', 'hint' => 'DATA_AT_REST=1 + klucz AES-256 (contacts + PESEL w custom_fields).'],
            ['id' => 'backup_plain', 'ok' => self::noPlaintextBackups(), 'label' => 'Brak nieszyfrowanych kopii SQLite', 'hint' => 'Stare pliki .sqlite zaszyfruj lub usuń (panel kopii → secure_plaintext).'],
            ['id' => 'access_log', 'ok' => true, 'label' => 'Rejestr dostępu do danych', 'hint' => 'rodo_access_log.'],
            ['id' => 'erasure', 'ok' => true, 'label' => 'Prawo do usunięcia (anonimizacja)', 'hint' => 'Panel RODO + karta leada.'],
            ['id' => 'portability', 'ok' => true, 'label' => 'Prawo dostępu / przenoszenia (eksport JSON)', 'hint' => 'Eksport RODO na karcie kontaktu.'],
            ['id' => 'breach', 'ok' => true, 'label' => 'Rejestr naruszeń (art. 33/34)', 'hint' => 'Zgłoszenie w panelu RODO w 72h do UODO.'],
            ['id' => 'sqlite', 'ok' => true, 'label' => 'Baza poza WWW (data/, chmod 0600)', 'hint' => 'Plik SQLite niedostępny z przeglądarki.'],
        ];
        $ok = 0;
        foreach ($items as $it) {
            if (!empty($it['ok'])) {
                $ok++;
            }
        }
        return ['score' => (int) round(100 * $ok / max(1, count($items))), 'items' => $items];
    }

    private static function noPlaintextBackups(): bool
    {
        try {
            foreach (Backup::listFiles() as $f) {
                if (empty($f['encrypted'])) {
                    return false;
                }
            }
        } catch (\Throwable) {
            return !Config::isProduction();
        }
        return true;
    }
}
