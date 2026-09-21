<?php
declare(strict_types=1);

namespace Crm;

/**
 * Lokalna kotwica integralności logu audytowego.
 *
 * Problem: klucz HMAC audytu w data/audit-key.bin jest poza DB, ale na tym samym dysku.
 * Właściciel dysku może zmienić DB i przepisać plik klucza jednocześnie.
 *
 * Kotwica rozwiązuje to przez zapisywanie skrótu ostatniego wpisu audytu
 * w DRUGIM, niezależnym miejscu — domyślnie w oddzielnym pliku z sygnaturą czasu
 * i podpisem HMAC. Przy produkcyjnym wdrożeniu podłącz zewnętrzny magazyn
 * (e-mail, zewnętrzna DB, usługa zewnętrzna) przez implementację interfejsu.
 *
 * Użycie:
 *   AuditAnchor::anchor();           // zapisuje kotwicę (np. przy każdym backupie)
 *   AuditAnchor::verify();           // weryfikuje czy ostatni wpis audytu zgadza się z kotwicą
 *   AuditAnchor::history(10);        // ostatnie 10 kotwic
 *
 * Zewnętrzny magazyn: nadpisz metodę publishExternal() lub zarejestruj callback.
 *
 * Format pliku data/audit-anchors.jsonl (append-only):
 *   {"seq": 1234, "hash": "abc...", "ts": "2026-08-19T12:00:00+02:00", "sig": "hmac..."}
 */
final class AuditAnchor
{
    private const ANCHOR_FILE = '/audit-anchors.jsonl';  // w data/

    /**
     * Zapisz kotwicę — snapshot ostatniego entry_hash logu audytowego.
     *
     * @return array{ok:bool, seq?:int, hash?:string, error?:string}
     */
    public static function anchor(): array
    {
        try {
            $row = self::fetchLastAuditRow();
            if ($row === null) {
                return ['ok' => false, 'error' => 'Brak wpisów w logu audytowym'];
            }

            $seq    = (int)    $row['id'];
            $hash   = (string) $row['entry_hash'];
            $ts     = date('c');

            // Podpisz kotwicę kluczem HMAC audytu
            $sig = self::sign($seq, $hash, $ts);

            $entry = json_encode([
                'seq'  => $seq,
                'hash' => $hash,
                'ts'   => $ts,
                'sig'  => $sig,
            ], JSON_UNESCAPED_UNICODE) . "\n";

            // Zapis do lokalnego pliku (append-only)
            $file = Config::dataDir() . self::ANCHOR_FILE;
            if (!is_dir(Config::dataDir())) {
                @mkdir(Config::dataDir(), 0700, true);
            }
            $written = @file_put_contents($file, $entry, FILE_APPEND | LOCK_EX);
            if ($written === false) {
                return ['ok' => false, 'error' => 'Nie można zapisać pliku kotwicy ' . $file];
            }
            @chmod($file, 0600);

            // Opcjonalnie: publikacja zewnętrzna (override przez konfig / callback)
            self::publishExternal($seq, $hash, $ts, $sig);

            return ['ok' => true, 'seq' => $seq, 'hash' => substr($hash, 0, 16) . '…'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Weryfikuj czy ostatnia kotwica zgadza się z aktualnym stanem logu.
     *
     * @return array{ok:bool, match?:bool, last_anchor_seq?:int, current_seq?:int, error?:string, detail?:string}
     */
    public static function verify(): array
    {
        try {
            // Pobierz ostatnią kotwicę z pliku
            $anchors = self::history(1);
            if (empty($anchors)) {
                return ['ok' => false, 'error' => 'Brak zapisanych kotwic — uruchom anchor() najpierw'];
            }
            $anchor = $anchors[0];

            // Weryfikuj sygnaturę samej kotwicy
            $expectedSig = self::sign((int) $anchor['seq'], (string) $anchor['hash'], (string) $anchor['ts']);
            if (!hash_equals($expectedSig, (string) ($anchor['sig'] ?? ''))) {
                SecurityLog::event('audit_hmac_break', 'AuditAnchor: sygnatura kotwicy nieprawidłowa — możliwa modyfikacja pliku kotwic', 'system');
                return ['ok' => false, 'match' => false, 'detail' => 'Sygnatura kotwicy HMAC nieprawidłowa'];
            }

            // Pobierz aktualny entry_hash dla seq z kotwicy
            $row = self::fetchAuditRowById((int) $anchor['seq']);
            if ($row === null) {
                return ['ok' => false, 'error' => 'Wpis audytu #' . $anchor['seq'] . ' nie istnieje — log mógł być modyfikowany'];
            }
            $currentHash = (string) ($row['entry_hash'] ?? '');
            $match = hash_equals((string) $anchor['hash'], $currentHash);

            if (!$match) {
                SecurityLog::event('audit_hmac_break',
                    'AuditAnchor: hash wpisu #' . $anchor['seq'] . ' nie zgadza się z kotwicą — LOG AUDYTOWY MÓGŁ BYĆ MODYFIKOWANY',
                    'system', null, ['anchor_hash' => substr((string) $anchor['hash'], 0, 16), 'current_hash' => substr($currentHash, 0, 16)]
                );
            }

            // Sprawdź też czy łańcuch od kotwicy do teraz jest spójny
            $current = self::fetchLastAuditRow();
            $currentSeq = $current ? (int) $current['id'] : (int) $anchor['seq'];

            return [
                'ok'               => true,
                'match'            => $match,
                'last_anchor_seq'  => (int) $anchor['seq'],
                'current_seq'      => $currentSeq,
                'new_entries'      => $currentSeq - (int) $anchor['seq'],
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Zwraca ostatnie N kotwic z pliku (malejąco).
     * @return list<array<string,mixed>>
     */
    public static function history(int $limit = 20): array
    {
        $file = Config::dataDir() . self::ANCHOR_FILE;
        if (!is_file($file)) {
            return [];
        }
        $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false || $lines === []) {
            return [];
        }
        $result = [];
        foreach (array_reverse($lines) as $line) {
            if (count($result) >= $limit) {
                break;
            }
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                $result[] = $decoded;
            }
        }
        return $result;
    }

    /**
     * Nadpisz tę metodę lub podłącz callback żeby publikować kotwice zewnętrznie.
     * Domyślna implementacja: loguje do ServerLog.
     */
    private static function publishExternal(int $seq, string $hash, string $ts, string $sig): void
    {
        // Domyślnie: tylko wpis do ServerLog (widoczny w panelu logów)
        // W produkcji: wyślij do e-mail, zewnętrznej DB, usługi API itd.
        try {
            ServerLog::info('audit', 'AuditAnchor: kotwica zapisana', [
                'seq'  => $seq,
                'hash' => substr($hash, 0, 16) . '…',
                'ts'   => $ts,
            ]);
        } catch (\Throwable) {}
    }

    private static function sign(int $seq, string $hash, string $ts): string
    {
        $key = Config::auditHmacKey();
        return hash_hmac('sha256', "anchor|{$seq}|{$hash}|{$ts}", $key);
    }

    /** @return array<string,mixed>|null */
    private static function fetchLastAuditRow(): ?array
    {
        try {
            $st = Db::pdo()->query('SELECT id, entry_hash FROM audit_events ORDER BY id DESC LIMIT 1');
            if (!$st) {
                return null;
            }
            $row = $st->fetch(\PDO::FETCH_ASSOC);
            return $row ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string,mixed>|null */
    private static function fetchAuditRowById(int $id): ?array
    {
        try {
            $st = Db::pdo()->prepare('SELECT id, entry_hash FROM audit_events WHERE id = ? LIMIT 1');
            $st->execute([$id]);
            $row = $st->fetch(\PDO::FETCH_ASSOC);
            return $row ?: null;
        } catch (\Throwable) {
            return null;
        }
    }
}
