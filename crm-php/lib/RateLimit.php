<?php
declare(strict_types=1);

namespace Crm;

/**
 * File-backed rate limit + lockout (shared across PHP-FPM workers).
 */
final class RateLimit
{
    /**
     * @return array{ok:bool,retryAfterSec:int,remaining:int,count:int}
     */
    public static function hit(string $key, int $limit = 8, int $windowSec = 900, int $lockSec = 900): array
    {
        return self::mutate($key, $limit, $windowSec, $lockSec, true);
    }

    /**
     * Odczyt licznika bez inkrementacji (np. progressive delay przed Auth::login).
     *
     * @return array{ok:bool,retryAfterSec:int,remaining:int,count:int}
     */
    public static function peek(string $key, int $limit = 8, int $windowSec = 900): array
    {
        return self::mutate($key, $limit, $windowSec, 0, false);
    }

    /** Zeruje plik limitu (np. po udanym logowaniu). */
    public static function clear(string $key): void
    {
        $key = self::safeKey($key);
        $file = self::fileFor($key);
        if (is_file($file)) {
            @unlink($file);
        }
    }

    /**
     * @return array{ok:bool,retryAfterSec:int,remaining:int,count:int}
     */
    private static function mutate(
        string $key,
        int $limit,
        int $windowSec,
        int $lockSec,
        bool $increment
    ): array {
        $key = self::safeKey($key);
        $file = self::fileFor($key);
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $now = time();
        $fp = @fopen($file, 'c+');
        if ($fp === false) {
            // Produkcja: fail-closed (brak limitu = ryzyko brute-force). Dev: fail-open.
            if (Config::isProduction()) {
                try {
                    ServerLog::error('security', 'RateLimit: nie można otworzyć pliku limitu', [
                        'key' => $key,
                        'file' => basename($file),
                    ], null, Security::clientIp());
                } catch (\Throwable) {
                    /* ignore */
                }
                return ['ok' => false, 'retryAfterSec' => 60, 'remaining' => 0, 'count' => 0];
            }
            return ['ok' => true, 'retryAfterSec' => 0, 'remaining' => $limit, 'count' => 0];
        }
        try {
            flock($fp, LOCK_EX);
            $raw = stream_get_contents($fp);
            $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            if (!is_array($data)) {
                $data = ['count' => 0, 'resetAt' => $now + $windowSec, 'lockUntil' => 0];
            }
            $lockUntil = (int) ($data['lockUntil'] ?? 0);
            if ($lockUntil > $now) {
                return [
                    'ok' => false,
                    'retryAfterSec' => $lockUntil - $now,
                    'remaining' => 0,
                    'count' => (int) ($data['count'] ?? 0),
                ];
            }
            $resetAt = (int) ($data['resetAt'] ?? 0);
            if ($resetAt <= $now) {
                $data = ['count' => 0, 'resetAt' => $now + $windowSec, 'lockUntil' => 0];
            }
            if ($increment) {
                $data['count'] = (int) ($data['count'] ?? 0) + 1;
                // lockSec=0 = odrzuć bez „lockoutu”, ale nadal egzekwuj limit (wcześniej było no-op).
                if ($data['count'] > $limit) {
                    if ($lockSec > 0) {
                        $data['lockUntil'] = $now + $lockSec;
                    }
                    self::write($fp, $data);
                    $retry = $lockSec > 0
                        ? $lockSec
                        : max(1, (int) ($data['resetAt'] ?? ($now + $windowSec)) - $now);
                    return [
                        'ok' => false,
                        'retryAfterSec' => $retry,
                        'remaining' => 0,
                        'count' => (int) $data['count'],
                    ];
                }
                self::write($fp, $data);
            }
            $count = (int) ($data['count'] ?? 0);
            return [
                'ok' => true,
                'retryAfterSec' => 0,
                'remaining' => max(0, $limit - $count),
                'count' => $count,
            ];
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    private static function safeKey(string $key): string
    {
        return substr(preg_replace('/[^a-zA-Z0-9:._@\-]/', '_', $key) ?? 'k', 0, 180);
    }

    private static function fileFor(string $key): string
    {
        return Config::dataDir() . '/ratelimit/' . hash('sha256', $key) . '.json';
    }

    /** @param array<string,mixed> $data */
    private static function write($fp, array $data): void
    {
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($data) ?: '{}');
        fflush($fp);
    }

    public static function reject(array $result, bool $json = true, ?string $logKey = null): never
    {
        if ($logKey !== null && $logKey !== '') {
            try {
                ServerLog::warn('security', 'Przekroczono limit żądań', [
                    'key' => $logKey,
                    'retry_after' => max(1, (int) ($result['retryAfterSec'] ?? 60)),
                ], null, Security::clientIp());
            } catch (\Throwable) {
                /* ignore */
            }
        }
        $sec = max(1, (int) ($result['retryAfterSec'] ?? 60));
        http_response_code(429);
        header('Retry-After: ' . $sec);
        $mins = max(1, (int) ceil($sec / 60));
        $human = $mins === 1
            ? 'Zbyt wiele zgłoszeń. Spróbuj ponownie za minutę.'
            : ('Zbyt wiele zgłoszeń z tej sieci. Spróbuj ponownie za ok. ' . $mins . ' min.');
        if ($json) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'ok' => false,
                'error' => $human,
                'code' => 'rate_limited',
                'retry_after' => $sec,
            ], JSON_UNESCAPED_UNICODE);
        } else {
            header('Content-Type: text/plain; charset=utf-8');
            echo $human;
        }
        exit;
    }

    /** Mikrosekundy progressive delay na podstawie liczby nieudanych prób. */
    public static function progressiveDelayUs(int $failCount): int
    {
        if ($failCount >= 10) {
            return 5_000_000;
        }
        if ($failCount >= 7) {
            return 3_000_000;
        }
        if ($failCount >= 4) {
            return 1_000_000;
        }
        if ($failCount >= 1) {
            return 250_000;
        }
        return 250_000;
    }
}
