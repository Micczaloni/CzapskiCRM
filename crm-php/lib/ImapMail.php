<?php
declare(strict_types=1);

namespace Crm;

/**
 * Minimalny klient IMAP (SSL) bez ext-imap — LIST/SELECT/FETCH nagłówków + body text.
 * Konfiguracja: IMAP_HOST, IMAP_PORT (993), IMAP_USER, IMAP_PASS, IMAP_MAILBOX (INBOX).
 */
final class ImapMail
{
    public static function enabled(): bool
    {
        return Config::get('IMAP_HOST', '') !== ''
            && Config::get('IMAP_USER', '') !== ''
            && Config::get('IMAP_PASS', '') !== '';
    }

    public static function status(): array
    {
        return [
            'enabled' => self::enabled(),
            'host' => Config::get('IMAP_HOST', ''),
            'port' => (int) Config::get('IMAP_PORT', '993'),
            'user' => Config::get('IMAP_USER', ''),
            'mailbox' => Config::get('IMAP_MAILBOX', 'INBOX'),
            'ext_imap' => function_exists('imap_open'),
        ];
    }

    /**
     * Pobiera ostatnie N wiadomości i zapisuje do mail_messages (dedupe po message_id).
     *
     * @return array{ok:bool,fetched:int,saved:int,error?:string}
     */
    public static function syncRecent(int $limit = 30): array
    {
        if (!self::enabled()) {
            return ['ok' => false, 'fetched' => 0, 'saved' => 0, 'error' => 'IMAP nie skonfigurowane (IMAP_HOST/USER/PASS)'];
        }
        $limit = max(1, min(100, $limit));
        try {
            $msgs = self::fetchRecent($limit);
        } catch (\Throwable $e) {
            return ['ok' => false, 'fetched' => 0, 'saved' => 0, 'error' => $e->getMessage()];
        }
        $saved = 0;
        foreach ($msgs as $m) {
            if (self::storeInbound($m)) {
                $saved++;
            }
        }
        return ['ok' => true, 'fetched' => count($msgs), 'saved' => $saved];
    }

    /**
     * @return list<array{message_id:string,from:string,to:string,subject:string,body:string,date:string}>
     */
    public static function fetchRecent(int $limit = 30): array
    {
        $host = Config::get('IMAP_HOST', '');
        $port = (int) Config::get('IMAP_PORT', '993');
        $user = Config::get('IMAP_USER', '');
        $pass = Config::get('IMAP_PASS', '');
        $mailbox = Config::get('IMAP_MAILBOX', 'INBOX');

        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client(
            "ssl://{$host}:{$port}",
            $errno,
            $errstr,
            20,
            STREAM_CLIENT_CONNECT
        );
        if ($fp === false) {
            throw new \RuntimeException($errstr !== '' ? $errstr : 'IMAP SSL connect failed');
        }
        stream_set_timeout($fp, 25);
        self::readLine($fp); // banner
        self::cmd($fp, 'a001 LOGIN ' . self::quote($user) . ' ' . self::quote($pass), 'a001');
        self::cmd($fp, 'a002 SELECT ' . self::quote($mailbox), 'a002');
        // SEARCH ALL — potem bierzemy ostatnie UID
        $search = self::cmd($fp, 'a003 SEARCH ALL', 'a003');
        $ids = [];
        foreach ($search as $line) {
            if (preg_match('/^\* SEARCH\s*(.*)$/i', $line, $m)) {
                foreach (preg_split('/\s+/', trim($m[1])) ?: [] as $id) {
                    if (ctype_digit($id)) {
                        $ids[] = (int) $id;
                    }
                }
            }
        }
        $ids = array_slice($ids, -$limit);
        $out = [];
        $n = 4;
        foreach ($ids as $id) {
            $tag = sprintf('a%03d', $n++);
            $lines = self::cmd(
                $fp,
                $tag . ' FETCH ' . $id . ' (BODY.PEEK[HEADER.FIELDS (FROM TO SUBJECT DATE MESSAGE-ID)] BODY.PEEK[TEXT])',
                $tag
            );
            $raw = implode("\n", $lines);
            $headers = '';
            $body = '';
            if (preg_match('/BODY\[HEADER\.FIELDS[^\]]*\]\s*\{(\d+)\}\r?\n/s', $raw, $hm, PREG_OFFSET_CAPTURE)) {
                $len = (int) $hm[1][0];
                $start = $hm[0][1] + strlen($hm[0][0]);
                $headers = substr($raw, $start, $len);
            }
            if (preg_match('/BODY\[TEXT\]\s*\{(\d+)\}\r?\n/s', $raw, $bm, PREG_OFFSET_CAPTURE)) {
                $len = (int) $bm[1][0];
                $start = $bm[0][1] + strlen($bm[0][0]);
                $body = substr($raw, $start, $len);
            }
            // Fallback: some servers inline without literal
            if ($headers === '' && preg_match('/\r?\n\r?\n/s', $raw)) {
                $headers = $raw;
            }
            $parsed = self::parseHeaders($headers);
            $out[] = [
                'message_id' => $parsed['message_id'] !== '' ? $parsed['message_id'] : ('imap-' . $id . '@' . $host),
                'from' => $parsed['from'],
                'to' => $parsed['to'],
                'subject' => $parsed['subject'],
                'body' => trim(mb_substr($body !== '' ? $body : $parsed['subject'], 0, 20000)),
                'date' => $parsed['date'] !== '' ? $parsed['date'] : date('c'),
            ];
        }
        self::cmd($fp, 'a999 LOGOUT', 'a999');
        fclose($fp);
        return $out;
    }

    /** @param array{message_id:string,from:string,to:string,subject:string,body:string,date:string} $m */
    public static function storeInbound(array $m): bool
    {
        $mid = trim($m['message_id']);
        if ($mid !== '') {
            $st = Db::pdo()->prepare('SELECT id FROM mail_messages WHERE message_id = ? LIMIT 1');
            $st->execute([$mid]);
            if ($st->fetch()) {
                return false;
            }
        }
        $dealId = self::matchDealId($m['from'], $m['subject'], $m['body']);
        $created = $m['date'];
        $ts = strtotime($created);
        if ($ts !== false) {
            $created = date('c', $ts);
        } else {
            $created = date('c');
        }
        Db::pdo()->prepare(
            'INSERT INTO mail_messages (deal_id, direction, from_addr, to_addr, subject, body, message_id, created_at)
             VALUES (?,?,?,?,?,?,?,?)'
        )->execute([
            $dealId,
            'in',
            mb_substr($m['from'], 0, 250),
            mb_substr($m['to'], 0, 250),
            mb_substr($m['subject'], 0, 500),
            $m['body'],
            $mid !== '' ? mb_substr($mid, 0, 250) : null,
            $created,
        ]);
        return true;
    }

    public static function matchDealId(string $from, string $subject, string $body): ?int
    {
        if (preg_match('/#(\d{1,9})\b/', $subject . ' ' . $body, $m)) {
            $id = (int) $m[1];
            if ($id > 0 && Db::getDeal($id)) {
                return $id;
            }
        }
        $email = '';
        if (preg_match('/[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}/i', $from, $m)) {
            $email = strtolower($m[0]);
        }
        if ($email === '') {
            return null;
        }
        try {
            $st = Db::pdo()->prepare(
                'SELECT d.id FROM deals d
                 INNER JOIN contacts c ON c.id = d.contact_id
                 WHERE lower(c.email) = ? ORDER BY d.id DESC LIMIT 1'
            );
            $st->execute([$email]);
            $id = (int) ($st->fetchColumn() ?: 0);
            return $id > 0 ? $id : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return list<array<string,mixed>> */
    public static function listMessages(?int $dealId, int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        if ($dealId !== null && $dealId > 0) {
            $st = Db::pdo()->prepare(
                'SELECT * FROM mail_messages WHERE deal_id = ? ORDER BY created_at DESC, id DESC LIMIT ?'
            );
            $st->bindValue(1, $dealId, \PDO::PARAM_INT);
            $st->bindValue(2, $limit, \PDO::PARAM_INT);
            $st->execute();
        } else {
            $st = Db::pdo()->prepare(
                'SELECT * FROM mail_messages ORDER BY created_at DESC, id DESC LIMIT ?'
            );
            $st->bindValue(1, $limit, \PDO::PARAM_INT);
            $st->execute();
        }
        return $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array{from:string,to:string,subject:string,date:string,message_id:string} */
    private static function parseHeaders(string $headers): array
    {
        $get = static function (string $name) use ($headers): string {
            if (preg_match('/^' . preg_quote($name, '/') . ':\s*(.+)$/im', $headers, $m)) {
                return trim(preg_replace('/\s+/', ' ', $m[1]) ?? '');
            }
            return '';
        };
        return [
            'from' => $get('From'),
            'to' => $get('To'),
            'subject' => self::decodeMime($get('Subject')),
            'date' => $get('Date'),
            'message_id' => trim($get('Message-ID'), '<> '),
        ];
    }

    private static function decodeMime(string $s): string
    {
        if ($s === '') {
            return '';
        }
        if (function_exists('iconv_mime_decode')) {
            $d = @iconv_mime_decode($s, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
            if (is_string($d) && $d !== '') {
                return $d;
            }
        }
        return $s;
    }

    private static function quote(string $s): string
    {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"';
    }

    /** @return list<string> */
    private static function cmd($fp, string $cmd, string $tag): array
    {
        fwrite($fp, $cmd . "\r\n");
        $lines = [];
        while (($line = self::readLine($fp)) !== null) {
            $lines[] = $line;
            if (str_starts_with($line, $tag . ' ')) {
                if (!preg_match('/^' . preg_quote($tag, '/') . ' OK/i', $line)) {
                    throw new \RuntimeException('IMAP: ' . $line);
                }
                break;
            }
        }
        return $lines;
    }

    private static function readLine($fp): ?string
    {
        $line = fgets($fp, 65536);
        if ($line === false) {
            return null;
        }
        return rtrim($line, "\r\n");
    }
}
