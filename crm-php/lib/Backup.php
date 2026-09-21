<?php
declare(strict_types=1);

namespace Crm;

/**
 * Rotacyjne kopie zapasowe SQLite z opcjonalnym szyfrowaniem AES-256-GCM.
 *
 * Szyfrowanie (BACKUP_ENCRYPT=1):
 *   – klucz = BACKUP_ENCRYPT_KEY (hex 64 znaków = 32 B) — przechowywany POZA aplikacją
 *   – format (v2): [4B magic][1B ver=0x02][8B key_id][32B salt][12B nonce][N B ciphertext]
 *                  [16B GCM tag][32B HMAC-SHA256]
 *   – GCM tag uwierzytelnia ciphertext; HMAC-SHA256 obejmuje cały plik (bez ostatnich 32B)
 *     i używa OSOBNEGO klucza wyprowadzonego przez HKDF-SHA256 z inną etykietą info
 *   – nagłówek (magic+ver+key_id+salt+nonce) włączony w HMAC jako AAD-substitute
 *   – dwa klucze pochodne z master key przez HKDF RFC 5869:
 *       dk_enc  = HKDF(master, salt, info="crm-backup-enc-v2")   → 32 B → AES-256-GCM
 *       dk_mac  = HKDF(master, salt, info="crm-backup-mac-v2")   → 32 B → HMAC-SHA256
 *   – pliki szyfrowane mają rozszerzenie .sqlite.enc
 *
 * Uwaga: jeśli BACKUP_ENCRYPT_KEY nie jest ustawiony, a BACKUP_ENCRYPT=1,
 *        system generuje klucz z SESSION_SECRET (słabszy fallback, odnotowuje ostrzeżenie).
 *        W produkcji zawsze ustaw BACKUP_ENCRYPT_KEY osobno.
 */
final class Backup
{
    private const MAGIC        = 'CRMB';  // 4 bajty nagłówka
    private const FORMAT_VER   = "\x02";  // wersja formatu (1 bajt, 0x02 = HKDF-split keys)
    private const KEY_ID_LEN   = 8;       // 8 bajtów key_id (truncated SHA-256 klucza)
    private const HMAC_LEN     = 32;      // SHA-256 = 32 B
    private const SALT_LEN     = 32;
    private const NONCE_LEN    = 12;      // AES-GCM standard nonce
    // HKDF info labels — muszą być różne dla kluczy enc i mac
    private const HKDF_INFO_ENC = 'crm-backup-enc-v2';
    private const HKDF_INFO_MAC = 'crm-backup-mac-v2';

    public static function dir(): string
    {
        $dir = Config::dataDir() . '/backups';
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        @chmod($dir, 0700);
        return $dir;
    }

    /** Czy szyfrowanie jest włączone (BACKUP_ENCRYPT=1). */
    public static function encryptionEnabled(): bool
    {
        return Config::get('BACKUP_ENCRYPT', '0') === '1';
    }

    /**
     * Pobierz klucz szyfrowania (32 B). Najpierw BACKUP_ENCRYPT_KEY (hex 64),
     * fallback: HKDF z SESSION_SECRET (słabszy — odnotowuje w logu).
     */
    private static function encryptionKey(): string
    {
        $hex = Config::get('BACKUP_ENCRYPT_KEY', '');
        if (strlen($hex) === 64 && ctype_xdigit($hex)) {
            return hex2bin($hex) ?: random_bytes(32);
        }
        // Fallback — odnotuj ostrzeżenie
        try {
            ServerLog::warn('security', 'BACKUP_ENCRYPT_KEY nie ustawiony — klucz z SESSION_SECRET (fallback)', []);
        } catch (\Throwable) {}
        // HKDF-like: SHA-256(SESSION_SECRET || "backup-key" || salt)
        $secret = Config::sessionSecret();
        return hash('sha256', $secret . '|backup-key|v1', true);
    }

    /**
     * HKDF-SHA256 RFC 5869 (uproszczony: Extract+Expand, L=32 B).
     * @param string $ikm   Input keying material (master key, 32 B)
     * @param string $salt  Random salt (32 B)
     * @param string $info  Context label — różna dla enc i mac
     * @return string       32 B klucza pochodnego
     */
    private static function hkdf(string $ikm, string $salt, string $info): string
    {
        // Extract: PRK = HMAC-SHA256(salt, IKM)
        $prk = hash_hmac('sha256', $ikm, $salt, true);
        // Expand: OKM = HMAC-SHA256(PRK, info || 0x01)  [L=32 B = dokładnie jeden blok]
        return hash_hmac('sha256', $info . "\x01", $prk, true);
    }

    /**
     * Szyfruje dane AES-256-GCM + HMAC-SHA256 (format v2: rozdzielone klucze HKDF).
     *
     * Układ pliku:
     *   [4B magic][1B ver=0x02][8B key_id][32B salt][12B nonce][N B ciphertext][16B GCM tag][32B HMAC]
     *
     * HMAC obejmuje wszystko poza ostatnimi 32B (czyli włącza nagłówek jako AAD-substitute).
     * Klucze: dk_enc = HKDF(master, salt, "crm-backup-enc-v2")
     *         dk_mac = HKDF(master, salt, "crm-backup-mac-v2")
     *
     * @throws \RuntimeException gdy openssl unavailable
     */
    private static function encrypt(string $plaintext): string
    {
        if (!function_exists('openssl_encrypt')) {
            throw new \RuntimeException('Brak openssl — nie można zaszyfrować backupu');
        }
        $master = self::encryptionKey();
        $salt   = random_bytes(self::SALT_LEN);
        $nonce  = random_bytes(self::NONCE_LEN);
        // key_id: pierwsze 8 bajtów SHA-256(master) — pozwala zidentyfikować klucz bez ujawnienia
        $keyId  = substr(hash('sha256', $master, true), 0, self::KEY_ID_LEN);

        $dkEnc  = self::hkdf($master, $salt, self::HKDF_INFO_ENC);
        $dkMac  = self::hkdf($master, $salt, self::HKDF_INFO_MAC);

        $tag        = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $dkEnc, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($ciphertext === false || $tag === '') {
            throw new \RuntimeException('Błąd szyfrowania AES-256-GCM');
        }

        // Nagłówek + dane zaszyfrowane (GCM tag chroni ciphertext, HMAC chroni całość)
        $body = self::MAGIC . self::FORMAT_VER . $keyId . $salt . $nonce . $ciphertext . $tag;
        $mac  = hash_hmac('sha256', $body, $dkMac, true);

        return $body . $mac;
    }

    /**
     * Deszyfruje backup (format v2 i v1 legacy).
     * Weryfikacja HMAC następuje PRZED odszyfrowaniem — dane odrzucane przy każdej zmianie.
     * @throws \RuntimeException gdy integralność naruszona lub błąd odszyfrowania
     */
    public static function decrypt(string $data): string
    {
        if (!function_exists('openssl_decrypt')) {
            throw new \RuntimeException('Brak openssl');
        }
        if (strlen($data) < 4 || substr($data, 0, 4) !== self::MAGIC) {
            throw new \RuntimeException('Nieprawidłowy nagłówek backupu (brak CRMB)');
        }

        // Wykryj wersję formatu
        $ver = (strlen($data) > 4) ? $data[4] : "\x01";

        if ($ver === self::FORMAT_VER) {
            return self::decryptV2($data);
        }
        // Fallback na stary format v1 (bez bajtu wersji, bez key_id)
        return self::decryptV1Legacy($data);
    }

    /**
     * Deszyfruje format v2 (HKDF, rozdzielone klucze, key_id).
     */
    private static function decryptV2(string $data): string
    {
        // Nagłówek v2: magic(4) + ver(1) + key_id(8) + salt(32) + nonce(12) + ... + tag(16) + hmac(32)
        $hdrLen = 4 + 1 + self::KEY_ID_LEN + self::SALT_LEN + self::NONCE_LEN;
        $minLen = $hdrLen + 16 + self::HMAC_LEN;
        if (strlen($data) < $minLen) {
            throw new \RuntimeException('Plik v2 zbyt krótki');
        }

        $mac         = substr($data, -self::HMAC_LEN);
        $body        = substr($data, 0, -self::HMAC_LEN);

        $offset      = 5; // po magic+ver
        $keyId       = substr($body, $offset, self::KEY_ID_LEN);
        $offset     += self::KEY_ID_LEN;
        $salt        = substr($body, $offset, self::SALT_LEN);
        $offset     += self::SALT_LEN;
        $nonce       = substr($body, $offset, self::NONCE_LEN);
        $offset     += self::NONCE_LEN;
        $tag         = substr($body, -16);
        $ciphertext  = substr($body, $offset, -16);

        $master      = self::encryptionKey();

        // Weryfikuj key_id — ostrzeżenie jeśli klucz nie pasuje
        $expectedKeyId = substr(hash('sha256', $master, true), 0, self::KEY_ID_LEN);
        if (!hash_equals($expectedKeyId, $keyId)) {
            throw new \RuntimeException('Niezgodność key_id — backup pochodzi z innego klucza');
        }

        $dkMac       = self::hkdf($master, $salt, self::HKDF_INFO_MAC);
        $expectedMac = hash_hmac('sha256', $body, $dkMac, true);
        if (!hash_equals($expectedMac, $mac)) {
            throw new \RuntimeException('Naruszenie integralności backupu v2 — HMAC nieprawidłowy');
        }

        $dkEnc = self::hkdf($master, $salt, self::HKDF_INFO_ENC);
        $plain = openssl_decrypt($ciphertext, 'aes-256-gcm', $dkEnc, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($plain === false) {
            throw new \RuntimeException('Błąd odszyfrowania AES-256-GCM v2 — dane uszkodzone lub zły klucz');
        }
        return $plain;
    }

    /**
     * Deszyfruje stary format v1 (bez bajtu wersji, bez key_id).
     * Używany tylko do migracji istniejących kopii zapasowych.
     */
    private static function decryptV1Legacy(string $data): string
    {
        $minLen = strlen(self::MAGIC) + self::SALT_LEN + self::NONCE_LEN + 16 + self::HMAC_LEN;
        if (strlen($data) < $minLen) {
            throw new \RuntimeException('Plik zbyt krótki (format v1 legacy)');
        }

        $mac          = substr($data, -self::HMAC_LEN);
        $body         = substr($data, 0, -self::HMAC_LEN);
        $salt         = substr($body, 4, self::SALT_LEN);
        $key          = self::encryptionKey();
        // v1: naiwna derywacja (kompatybilność wsteczna)
        $hmacKey      = hash('sha256', $key . $salt . '|mac', true);
        $expectedMac  = hash_hmac('sha256', $body, $hmacKey, true);

        if (!hash_equals($expectedMac, $mac)) {
            throw new \RuntimeException('Naruszenie integralności backupu v1 — HMAC nieprawidłowy');
        }

        $offset     = 4 + self::SALT_LEN;
        $nonce      = substr($body, $offset, self::NONCE_LEN);
        $offset    += self::NONCE_LEN;
        $tag        = substr($body, -16, 16);
        $ciphertext = substr($body, $offset, -16);
        $dk         = hash('sha256', $key . $salt . '|enc', true);

        $plain = openssl_decrypt($ciphertext, 'aes-256-gcm', $dk, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($plain === false) {
            throw new \RuntimeException('Błąd odszyfrowania AES-256-GCM v1 — dane uszkodzone lub zły klucz');
        }
        return $plain;
    }

    /**
     * @return array{ok:bool,file?:string,bytes?:int,kept?:int,error?:string,skipped?:bool,message?:string,encrypted?:bool,checksum?:string}
     */
    public static function run(bool $force = false): array
    {
        $src = Config::dataDir() . '/crm.sqlite';
        if (!is_file($src)) {
            return ['ok' => false, 'error' => 'Brak pliku crm.sqlite'];
        }

        $dir       = self::dir();
        $today     = date('Y-m-d');
        $encrypt   = self::encryptionEnabled();
        $ext       = $encrypt ? '.sqlite.enc' : '.sqlite';
        $pattern   = $dir . '/crm-' . $today . '-*' . $ext;

        if (!$force) {
            foreach (glob($pattern) ?: [] as $existing) {
                return [
                    'ok' => true,
                    'skipped' => true,
                    'file' => basename((string) $existing),
                    'bytes' => (int) @filesize((string) $existing),
                    'kept' => count(glob($dir . '/crm-*' . $ext) ?: []),
                    'encrypted' => $encrypt,
                    'message' => 'Backup już istnieje na dziś',
                ];
            }
        }

        $destName = 'crm-' . date('Y-m-d-His') . $ext;
        $dest     = $dir . '/' . $destName;
        $n = 0;
        while (is_file($dest)) {
            $n++;
            $destName = 'crm-' . date('Y-m-d-His') . '-' . $n . $ext;
            $dest     = $dir . '/' . $destName;
        }

        // Checkpoint WAL
        try {
            Db::pdo()->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        } catch (\Throwable) {}

        // Odczyt źródła
        $raw = @file_get_contents($src);
        if ($raw === false) {
            return ['ok' => false, 'error' => 'Nie można odczytać crm.sqlite'];
        }
        // Checksum plaintext (SHA-256 oryginalnych danych — weryfikacja po odszyfrowaniu)
        $checksum = hash('sha256', $raw);

        if ($encrypt) {
            try {
                $payload = self::encrypt($raw);
            } catch (\Throwable $e) {
                return ['ok' => false, 'error' => 'Błąd szyfrowania: ' . $e->getMessage()];
            }
            // Przechowaj checksum + key_id w pliku .chk (podpisany HMAC)
            // key_id pozwala na rotację klucza bez utraty dostępu do starych kopii
            $keyId = Config::backupKeyId();
            $chkContent = json_encode([
                'sha256'    => $checksum,
                'file'      => $destName,
                'created'   => date('c'),
                'bytes_src' => strlen($raw),
                'key_id'    => $keyId,
                'hmac'      => hash_hmac('sha256', $checksum . '|' . $destName . '|' . $keyId, Config::sessionSecret()),
            ], JSON_UNESCAPED_UNICODE);
            @file_put_contents($dest . '.chk', $chkContent);
            @chmod($dest . '.chk', 0600);
        } else {
            $payload = $raw;
        }

        if (@file_put_contents($dest, $payload) === false) {
            return ['ok' => false, 'error' => 'Nie można zapisać pliku backupu'];
        }
        @chmod($dest, 0600);

        $keep = max(7, min(90, (int) Config::get('BACKUP_KEEP_DAYS', '14')));
        $kept = self::rotate($keep, $ext);
        $bytes = (int) @filesize($dest);

        try {
            ServerLog::info('system', 'Backup SQLite utworzony', [
                'file'      => $destName,
                'bytes'     => $bytes,
                'kept'      => $kept,
                'encrypted' => $encrypt,
                'checksum'  => substr($checksum, 0, 16) . '…',
            ]);
        } catch (\Throwable) {}

        return [
            'ok'        => true,
            'file'      => $destName,
            'bytes'     => $bytes,
            'kept'      => $kept,
            'encrypted' => $encrypt,
            'checksum'  => $checksum,
            'message'   => 'Backup OK: ' . $destName . ($encrypt ? ' [AES-256-GCM]' : ''),
        ];
    }

    /**
     * Bez crona: pierwsza aktywność zalogowanego użytkownika w danym dniu
     * tworzy kopię (max 1× / dzień). Kolejne wejścia tylko sprawdzają flagę.
     *
     * @return array{ok:bool,skipped?:bool,file?:string,bytes?:int,kept?:int,error?:string,message?:string}
     */
    public static function maybeDailyOnActivity(): array
    {
        $today = date('Y-m-d');
        $out = ['ok' => true, 'skipped' => true, 'message' => 'Backup dzienny już oznaczony'];
        try {
            if (Db::getAppMeta('backup_auto_ymd') === $today) {
                // już było — dalej ewentualnie SLA
            } else {
                $hadFile = false;
                foreach (glob(self::dir() . '/crm-' . $today . '-*.sqlite') ?: [] as $existing) {
                    Db::setAppMeta('backup_auto_ymd', $today);
                    $out = [
                        'ok' => true,
                        'skipped' => true,
                        'file' => basename((string) $existing),
                        'message' => 'Backup już istnieje na dziś',
                    ];
                    $hadFile = true;
                    break;
                }
                if (!$hadFile) {
                    $r = self::run(false);
                    if (!empty($r['ok'])) {
                        Db::setAppMeta('backup_auto_ymd', $today);
                    }
                    $out = $r;
                }
            }
        } catch (\Throwable $e) {
            try {
                ServerLog::warn('system', 'Auto-backup dzienny nieudany', ['error' => $e->getMessage()]);
            } catch (\Throwable) {
                /* ignore */
            }
            $out = ['ok' => false, 'error' => $e->getMessage()];
        }
        self::maybeDailySla($today);
        return $out;
    }

    /** Raz dziennie: przypomnienia SLA (no-op bez SMTP). Bez crona hostingu. */
    private static function maybeDailySla(string $today): void
    {
        try {
            if (Db::getAppMeta('sla_auto_ymd') === $today) {
                return;
            }
            SlaReminders::run();
            Db::setAppMeta('sla_auto_ymd', $today);
        } catch (\Throwable $e) {
            try {
                ServerLog::warn('system', 'Auto-SLA dzienne nieudane', ['error' => $e->getMessage()]);
            } catch (\Throwable) {
                /* ignore */
            }
        }
    }

    /** Zostaw max $keep najnowszych plików backupu (plaintext lub enc). */
    public static function rotate(int $keep = 14, string $ext = '.sqlite'): int
    {
        $dir   = self::dir();
        // Zbierz pliki odpowiedniego formatu (wykluczamy .chk i side-car WAL/SHM)
        $files = array_filter(
            glob($dir . '/crm-*' . $ext) ?: [],
            static fn ($f) => !str_ends_with($f, '.chk')
        );
        usort($files, static fn ($a, $b) => (@filemtime($b) ?: 0) <=> (@filemtime($a) ?: 0));
        $i = 0;
        foreach ($files as $f) {
            $i++;
            if ($i > $keep) {
                @unlink($f);
                @unlink($f . '.chk');
                @unlink($f . '-wal');
                @unlink($f . '-shm');
            }
        }
        return min($keep, count($files));
    }

    /** @return list<array{file:string,bytes:int,mtime:int,encrypted:bool,checksum_ok:bool|null}> */
    public static function listFiles(): array
    {
        $dir   = self::dir();
        $plain = glob($dir . '/crm-*.sqlite') ?: [];
        $enc   = glob($dir . '/crm-*.sqlite.enc') ?: [];
        $files = array_merge($plain, $enc);
        usort($files, static fn ($a, $b) => (@filemtime($b) ?: 0) <=> (@filemtime($a) ?: 0));
        $out = [];
        foreach ($files as $f) {
            $encrypted = str_ends_with($f, '.enc');
            $chkOk     = null;
            if ($encrypted && is_file($f . '.chk')) {
                $chkOk = self::verifyChecksum(basename($f));
            }
            $out[] = [
                'file'         => basename($f),
                'bytes'        => (int) @filesize($f),
                'mtime'        => (int) @filemtime($f),
                'encrypted'    => $encrypted,
                'checksum_ok'  => $chkOk,
            ];
        }
        return $out;
    }

    /**
     * Szyfruje lub usuwa stare nieszyfrowane kopie .sqlite (RODO — nie trzymać plaintext obok .enc).
     *
     * @return array{encrypted:int,deleted:int,errors:list<string>}
     */
    public static function securePlaintextBackups(bool $deleteInsteadOfEncrypt = false): array
    {
        $dir = self::dir();
        $plain = glob($dir . '/crm-*.sqlite') ?: [];
        $encrypted = 0;
        $deleted = 0;
        $errors = [];
        foreach ($plain as $path) {
            $base = basename($path);
            if (str_ends_with($base, '.enc')) {
                continue;
            }
            if ($deleteInsteadOfEncrypt || !self::encryptionEnabled()) {
                if (@unlink($path)) {
                    $deleted++;
                    @unlink($path . '.chk');
                } else {
                    $errors[] = 'Nie usunięto: ' . $base;
                }
                continue;
            }
            $raw = @file_get_contents($path);
            if ($raw === false) {
                $errors[] = 'Nie odczytano: ' . $base;
                continue;
            }
            try {
                $payload = self::encrypt($raw);
                $dest = $path . '.enc';
                $destName = basename($dest);
                if (file_put_contents($dest, $payload, LOCK_EX) === false) {
                    $errors[] = 'Nie zapisano: ' . $destName;
                    continue;
                }
                @chmod($dest, 0600);
                $checksum = hash('sha256', $raw);
                $keyId = Config::backupKeyId();
                $chkContent = json_encode([
                    'sha256'    => $checksum,
                    'file'      => $destName,
                    'created'   => date('c'),
                    'bytes_src' => strlen($raw),
                    'key_id'    => $keyId,
                    'hmac'      => hash_hmac('sha256', $checksum . '|' . $destName . '|' . $keyId, Config::sessionSecret()),
                    'migrated_from' => $base,
                ], JSON_UNESCAPED_UNICODE);
                @file_put_contents($dest . '.chk', $chkContent);
                @chmod($dest . '.chk', 0600);
                @unlink($path);
                @unlink($path . '.chk');
                $encrypted++;
            } catch (\Throwable $e) {
                $errors[] = $base . ': ' . $e->getMessage();
            }
        }
        return ['encrypted' => $encrypted, 'deleted' => $deleted, 'errors' => $errors];
    }

    /**
     * Weryfikuje HMAC checksumu pliku .chk (bez odszyfrowania).
     * Zwraca null jeśli plik .chk nie istnieje, true/false jeśli HMAC się zgadza.
     */
    public static function verifyChecksum(string $basename): ?bool
    {
        $chkFile = self::dir() . '/' . $basename . '.chk';
        if (!is_file($chkFile)) {
            return null;
        }
        $raw = @file_get_contents($chkFile);
        if ($raw === false) {
            return false;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['sha256']) || empty($data['hmac'])) {
            return false;
        }
        // Obsługa nowego formatu z key_id (wersja >= 2) i starego bez key_id
        $keyId = isset($data['key_id']) ? (string) $data['key_id'] : null;
        if ($keyId !== null) {
            $expected = hash_hmac('sha256', $data['sha256'] . '|' . $basename . '|' . $keyId, Config::sessionSecret());
        } else {
            // Wsteczna kompatybilność ze starym formatem .chk
            $expected = hash_hmac('sha256', $data['sha256'] . '|' . $basename, Config::sessionSecret());
        }
        return hash_equals($expected, (string) $data['hmac']);
    }

    /** Bezpieczna ścieżka do pliku backupu (null = odrzuć). */
    public static function absolutePath(string $basename): ?string
    {
        $basename = basename($basename);
        // Akceptujemy .sqlite (plaintext) i .sqlite.enc (szyfrowany)
        if (!preg_match('/^crm-\d{4}-\d{2}-\d{2}-\d{6}(?:-\d+)?\.sqlite(?:\.enc)?$/', $basename)) {
            return null;
        }
        $path = self::dir() . '/' . $basename;
        if (!is_file($path)) {
            return null;
        }
        $real    = realpath($path);
        $dirReal = realpath(self::dir());
        if ($real === false || $dirReal === false || !str_starts_with($real, $dirReal . DIRECTORY_SEPARATOR)) {
            return null;
        }
        return $real;
    }

    /** @return array{ok:bool,error?:string,message?:string} */
    public static function restore(string $basename): array
    {
        $abs = self::absolutePath($basename);
        if ($abs === null) {
            $check = basename($basename);
            if (!preg_match('/^crm-\d{4}-\d{2}-\d{2}-\d{6}(?:-\d+)?\.sqlite(?:\.enc)?$/', $check)) {
                return ['ok' => false, 'error' => 'Nieprawidłowa nazwa pliku'];
            }
            return ['ok' => false, 'error' => 'Brak pliku backupu'];
        }
        $basename  = basename($abs);
        $encrypted = str_ends_with($basename, '.enc');

        // Weryfikacja checksumu przed przywróceniem
        if ($encrypted) {
            $chkOk = self::verifyChecksum($basename);
            if ($chkOk === false) {
                ServerLog::warn('security', 'Restore odrzucony — HMAC checksumu nieprawidłowy', ['file' => $basename]);
                return ['ok' => false, 'error' => 'Naruszenie integralności backupu — odmowa przywrócenia'];
            }
        }

        // Safety snapshot przed przywróceniem
        self::run(true);

        $dest = Config::dataDir() . '/crm.sqlite';
        try {
            Db::pdo()->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        } catch (\Throwable) {}

        $raw = @file_get_contents($abs);
        if ($raw === false) {
            return ['ok' => false, 'error' => 'Nie można odczytać pliku backupu'];
        }

        if ($encrypted) {
            try {
                $raw = self::decrypt($raw);
            } catch (\Throwable $e) {
                ServerLog::warn('security', 'Restore odrzucony — błąd odszyfrowania', [
                    'file'  => $basename,
                    'error' => $e->getMessage(),
                ]);
                return ['ok' => false, 'error' => 'Błąd odszyfrowania: ' . $e->getMessage()];
            }
        }

        if (@file_put_contents($dest, $raw) === false) {
            return ['ok' => false, 'error' => 'Nie można zapisać crm.sqlite'];
        }
        @unlink($dest . '-wal');
        @unlink($dest . '-shm');
        Db::resetConnection();
        ServerLog::warn('system', 'Przywrócono backup SQLite', [
            'file'      => $basename,
            'encrypted' => $encrypted,
        ]);
        return ['ok' => true, 'message' => 'Przywrócono ' . $basename . ' – odśwież stronę / zaloguj ponownie.'];
    }

    /**
     * Test odtworzenia (dry-run): odczytaj, zweryfikuj HMAC, opcjonalnie odszyfruj
     * i sprawdź czy wynik to poprawny plik SQLite (magic header).
     * Nie nadpisuje bazy produkcyjnej.
     *
     * @return array{ok:bool,message?:string,error?:string,bytes_plain?:int}
     */
    public static function testRestore(string $basename): array
    {
        $abs = self::absolutePath($basename);
        if ($abs === null) {
            return ['ok' => false, 'error' => 'Brak pliku backupu'];
        }
        $basename  = basename($abs);
        $encrypted = str_ends_with($basename, '.enc');

        if ($encrypted) {
            $chkOk = self::verifyChecksum($basename);
            if ($chkOk === false) {
                return ['ok' => false, 'error' => 'HMAC checksumu nieprawidłowy'];
            }
        }

        $raw = @file_get_contents($abs);
        if ($raw === false) {
            return ['ok' => false, 'error' => 'Nie można odczytać pliku'];
        }

        if ($encrypted) {
            try {
                $raw = self::decrypt($raw);
            } catch (\Throwable $e) {
                return ['ok' => false, 'error' => 'Błąd odszyfrowania: ' . $e->getMessage()];
            }
        }

        // SQLite magic: pierwsze 16 bajtów = "SQLite format 3\000"
        if (!str_starts_with($raw, 'SQLite format 3')) {
            return ['ok' => false, 'error' => 'Dane po odszyfrowaniu nie są poprawnym plikiem SQLite'];
        }

        ServerLog::info('system', 'Test-restore OK', [
            'file'       => $basename,
            'encrypted'  => $encrypted,
            'bytes_plain' => strlen($raw),
        ]);
        return ['ok' => true, 'message' => 'Test odtworzenia OK — plik poprawny', 'bytes_plain' => strlen($raw)];
    }
}

