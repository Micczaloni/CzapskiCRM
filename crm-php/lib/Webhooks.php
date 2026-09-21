<?php
declare(strict_types=1);

namespace Crm;

/**
 * Wychodzące webhooks (HMAC) — lead.created / www.converted / www.lost.
 */
final class Webhooks
{
    public const EVENTS = [
        'lead.created',
        'www.converted',
        'www.lost',
        'stage.changed',
        'deal.assigned',
    ];

    public static function migrate(): void
    {
        Db::pdo()->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS webhooks (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT NOT NULL,
  url TEXT NOT NULL,
  secret TEXT NOT NULL,
  events_json TEXT NOT NULL DEFAULT '[]',
  enabled INTEGER NOT NULL DEFAULT 1,
  created_by TEXT,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL,
  last_status INTEGER,
  last_error TEXT,
  last_sent_at TEXT
);
SQL);
    }

    /** @return list<array<string,mixed>> */
    public static function listAll(): array
    {
        self::migrate();
        $st = Db::pdo()->query('SELECT id, name, url, events_json, enabled, created_by, created_at, updated_at, last_status, last_error, last_sent_at FROM webhooks ORDER BY id DESC');
        $rows = $st ? ($st->fetchAll(\PDO::FETCH_ASSOC) ?: []) : [];
        foreach ($rows as &$r) {
            $r['events'] = json_decode((string) ($r['events_json'] ?? '[]'), true) ?: [];
            unset($r['events_json']);
            $r['enabled'] = (int) ($r['enabled'] ?? 0) === 1;
        }
        return $rows;
    }

    /**
     * @param list<string> $events
     */
    public static function create(string $name, string $url, array $events, string $by): array
    {
        self::migrate();
        $name = mb_substr(trim($name), 0, 120);
        $url = trim($url);
        if ($name === '') {
            throw new \InvalidArgumentException('Podaj nazwę i prawidłowy URL http(s)');
        }
        self::assertSafeUrl($url);
        $events = array_values(array_intersect($events, self::EVENTS));
        if ($events === []) {
            throw new \InvalidArgumentException('Wybierz co najmniej jedno zdarzenie');
        }
        $secret = bin2hex(random_bytes(24));
        $now = date('c');
        $st = Db::pdo()->prepare(
            'INSERT INTO webhooks (name, url, secret, events_json, enabled, created_by, created_at, updated_at)
             VALUES (?,?,?,?,1,?,?,?)'
        );
        $st->execute([$name, $url, $secret, json_encode($events, JSON_UNESCAPED_UNICODE), strtolower($by), $now, $now]);
        $id = (int) Db::pdo()->lastInsertId();
        return ['id' => $id, 'secret' => $secret, 'events' => $events];
    }

    /** Blokuj SSRF: tylko http(s), port 80/443, bez IP prywatnych / loopback / link-local. */
    public static function assertSafeUrl(string $url): void
    {
        if (!filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $url)) {
            throw new \InvalidArgumentException('Podaj nazwę i prawidłowy URL http(s)');
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if ($host === '' || ($scheme !== 'http' && $scheme !== 'https')) {
            throw new \InvalidArgumentException('URL webhooka musi być http(s)');
        }
        if ($port !== 80 && $port !== 443) {
            throw new \InvalidArgumentException('Webhook: dozwolone tylko porty 80 i 443');
        }
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) {
            throw new \InvalidArgumentException('Webhook: host lokalny niedozwolony');
        }
        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips[] = $host;
        } else {
            $resolved = @gethostbynamel($host) ?: [];
            $ips = array_values(array_unique($resolved));
            if ($ips === []) {
                throw new \InvalidArgumentException('Webhook: nie udało się rozwiązać hosta');
            }
        }
        foreach ($ips as $ip) {
            if (self::isPrivateOrReservedIp($ip)) {
                throw new \InvalidArgumentException('Webhook: adres wewnętrzny / prywatny niedozwolony');
            }
        }
    }

    private static function isPrivateOrReservedIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($ip);
            if ($long === false) {
                return true;
            }
            // 10/8, 127/8, 169.254/16, 172.16/12, 192.168/16, 0/8
            $ranges = [
                ['0.0.0.0', '0.255.255.255'],
                ['10.0.0.0', '10.255.255.255'],
                ['127.0.0.0', '127.255.255.255'],
                ['169.254.0.0', '169.254.255.255'],
                ['172.16.0.0', '172.31.255.255'],
                ['192.168.0.0', '192.168.255.255'],
            ];
            foreach ($ranges as [$a, $b]) {
                if ($long >= ip2long($a) && $long <= ip2long($b)) {
                    return true;
                }
            }
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $norm = strtolower($ip);
            return $norm === '::1'
                || str_starts_with($norm, 'fc')
                || str_starts_with($norm, 'fd')
                || str_starts_with($norm, 'fe80');
        }
        return true;
    }

    public static function setEnabled(int $id, bool $enabled): void
    {
        self::migrate();
        Db::pdo()->prepare('UPDATE webhooks SET enabled = ?, updated_at = ? WHERE id = ?')
            ->execute([$enabled ? 1 : 0, date('c'), $id]);
    }

    public static function delete(int $id): void
    {
        self::migrate();
        Db::pdo()->prepare('DELETE FROM webhooks WHERE id = ?')->execute([$id]);
    }

    /** @param array<string,mixed> $payload */
    public static function dispatch(string $event, array $payload): void
    {
        if (!in_array($event, self::EVENTS, true)) {
            return;
        }
        try {
            self::migrate();
        } catch (\Throwable) {
            return;
        }
        $st = Db::pdo()->query('SELECT * FROM webhooks WHERE enabled = 1');
        $hooks = $st ? ($st->fetchAll(\PDO::FETCH_ASSOC) ?: []) : [];
        if ($hooks === []) {
            return;
        }
        $body = json_encode([
            'event' => $event,
            'at' => date('c'),
            'data' => $payload,
        ], JSON_UNESCAPED_UNICODE);
        if ($body === false) {
            return;
        }
        foreach ($hooks as $hook) {
            $events = json_decode((string) ($hook['events_json'] ?? '[]'), true) ?: [];
            if (!in_array($event, $events, true) && !in_array('*', $events, true)) {
                continue;
            }
            self::deliver((int) $hook['id'], (string) $hook['url'], (string) $hook['secret'], $body);
        }
    }

    private static function deliver(int $id, string $url, string $secret, string $body): void
    {
        $sig = hash_hmac('sha256', $body, $secret);
        $status = 0;
        $err = null;
        try {
            // Ponowna walidacja DNS tuż przed wysyłką — ochrona przed DNS rebinding.
            self::assertSafeUrl($url);
            if (!function_exists('curl_init')) {
                throw new \RuntimeException('curl niedostępny');
            }
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'X-Crm-Event-Signature: sha256=' . $sig,
                    'User-Agent: CzapskiCRM-CRM-Webhooks/1.0',
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            ]);
            $resp = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($resp === false) {
                $err = curl_error($ch) ?: 'curl_error';
            } elseif ($status < 200 || $status >= 300) {
                $err = 'HTTP ' . $status;
            }
            curl_close($ch);
        } catch (\Throwable $e) {
            $err = $e->getMessage();
        }
        try {
            Db::pdo()->prepare(
                'UPDATE webhooks SET last_status = ?, last_error = ?, last_sent_at = ?, updated_at = ? WHERE id = ?'
            )->execute([$status, $err, date('c'), date('c'), $id]);
        } catch (\Throwable) {
            /* ignore */
        }
    }
}
