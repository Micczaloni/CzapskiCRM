<?php
declare(strict_types=1);

namespace Crm;

/**
 * Synchronizacja Bitrix - tylko odświeżanie zmian (DATE_MODIFY).
 * Pierwsze napełnienie pustej bazy = seed (paginacja wszystkich leadów), bez „pełnego syncu” po tytułach.
 * Użytkownik nigdy nie wybiera trybu - auto w tle + przycisk Odśwież.
 */
final class Sync
{
    private const JOB_TYPE = 'chunk_job';

    public static function run(bool $_ignored = false): array
    {
        if (Config::standalone()) {
            Db::setSyncStatus('auto_sync', 'success', 0, null);
            return [
                'ok' => true,
                'total' => 0,
                'errors' => [],
                'done' => true,
                'standalone' => true,
                'message' => 'Tryb lokalny - synchronizacja Bitrix wyłączona',
            ];
        }
        Db::setSyncStatus('auto_sync', 'running', 0, null);
        $seed = self::needsSeed();
        ServerLog::info('sync', 'Synchronizacja rozpoczęta', ['seed' => $seed]);
        try {
            $since = $seed ? null : self::sinceFor();
            $result = ['total' => 0, 'errors' => []];
            $start = 0;
            for ($guard = 0; $guard < 100; $guard++) {
                $page = Bitrix::syncDealsPage($since, $start, 2);
                $result['total'] += $page['total'];
                $result['errors'] = array_merge($result['errors'], $page['errors']);
                $start = $page['next_start'];
                if (!empty($page['done'])) {
                    break;
                }
            }
            $err = $result['errors'] ? implode('; ', $result['errors']) : null;
            Db::setSyncStatus('auto_sync', $err ? 'error' : 'success', $result['total'], $err);
            Cache::bustDeals();
            if ($err) {
                ServerLog::error('sync', 'Synchronizacja zakończona błędem', [
                    'total' => $result['total'],
                    'errors' => $result['errors'],
                ]);
            } else {
                ServerLog::info('sync', 'Synchronizacja zakończona', [
                    'total' => $result['total'],
                    'seed' => $seed,
                ]);
            }
            return [
                'ok' => !$err,
                'total' => $result['total'],
                'errors' => $result['errors'],
                'since' => $since,
                'done' => true,
                'message' => !$err
                    ? ('Odświeżono · ' . (int) $result['total'] . ' leadów')
                    : ('Błędy sync: ' . $err),
            ];
        } catch (\Throwable $e) {
            Db::setSyncStatus('auto_sync', 'error', 0, $e->getMessage());
            ServerLog::error('sync', 'Synchronizacja nieudana: ' . $e->getMessage());
            return ['ok' => false, 'error' => $e->getMessage(), 'done' => true];
        }
    }

    /**
     * Jedna porcja UI/tła - zawsze przyrost albo seed (pusta baza).
     * @return array<string,mixed>
     */
    public static function runChunk(bool $_ignored = false, bool $reset = false): array
    {
        if (Config::standalone()) {
            return self::run(false);
        }
        @set_time_limit(55);
        $job = $reset ? null : self::loadJob();
        $seed = self::needsSeed();
        $mode = $seed ? 'seed' : 'incr';
        $since = $seed ? null : self::sinceFor();

        if ($job === null || $reset || (($job['mode'] ?? '') !== $mode)) {
            $job = [
                'mode' => $mode,
                'index' => 0,
                'start' => 0,
                'total' => 0,
                'errors' => [],
                'since' => $since,
                'started_at' => date('c'),
            ];
            Db::setSyncStatus('auto_sync', 'running', 0, null);
            ServerLog::info('sync', 'Chunk sync start', ['mode' => $mode]);
        }

        return self::chunkPages($job);
    }

    /** @param array<string,mixed> $job */
    private static function chunkPages(array $job): array
    {
        $since = array_key_exists('since', $job) && is_string($job['since']) ? $job['since'] : null;
        if (($job['mode'] ?? '') === 'incr' && $since === null) {
            $since = self::sinceFor();
            $job['since'] = $since;
        }
        $start = (int) ($job['start'] ?? 0);
        try {
            $page = Bitrix::syncDealsPage($since, $start, 2);
        } catch (\Throwable $e) {
            $job['errors'][] = $e->getMessage();
            return self::finishJob($job);
        }
        $job['total'] = (int) $job['total'] + (int) $page['total'];
        $job['errors'] = array_merge($job['errors'], $page['errors']);
        $job['start'] = (int) $page['next_start'];
        $job['index'] = (int) ($job['index'] ?? 0) + (int) $page['pages'];
        Db::setSyncStatus('auto_sync', 'running', (int) $job['total'], null);

        if (!empty($page['done']) || (int) $page['pages'] === 0) {
            return self::finishJob($job);
        }
        self::saveJob($job);
        $mode = (string) ($job['mode'] ?? 'incr');
        $msg = $mode === 'seed'
            ? ('Ładowanie danych · ' . (int) $job['total'] . '…')
            : ('Odświeżanie · ' . (int) $job['total'] . ' zmian…');
        return [
            'ok' => true,
            'done' => false,
            'mode' => $mode,
            'progress' => (int) $job['index'],
            'of' => max((int) $job['index'] + 1, 1),
            'total' => (int) $job['total'],
            'errors' => $job['errors'],
            'message' => $msg,
            'updated' => (int) $page['total'] > 0,
        ];
    }

    private static function finishJob(array $job): array
    {
        $errList = $job['errors'] ?? [];
        $err = $errList ? implode('; ', $errList) : null;
        $total = (int) ($job['total'] ?? 0);
        Db::setSyncStatus('auto_sync', $err ? 'error' : 'success', $total, $err);
        self::clearJob();
        Cache::bustDeals();
        if ($err) {
            ServerLog::error('sync', 'Chunk sync zakończony z błędami', ['total' => $total, 'errors' => $errList]);
        } else {
            ServerLog::info('sync', 'Chunk sync zakończony', ['total' => $total, 'mode' => $job['mode'] ?? '']);
        }
        $mode = $job['mode'] ?? 'incr';
        return [
            'ok' => !$err,
            'done' => true,
            'mode' => $mode,
            'progress' => (int) ($job['index'] ?? 0),
            'of' => max((int) ($job['index'] ?? 1), 1),
            'total' => $total,
            'errors' => $errList,
            'updated' => $total > 0,
            'message' => !$err
                ? ($total > 0 ? ('Odświeżono · ' . $total . ' leadów') : 'Dane aktualne')
                : ('Sync z błędami · ' . $total . ' leadów'),
            'error' => $err,
        ];
    }

    /** Tick tła - odświeża samo przy otwartej karcie. */
    public static function tick(): array
    {
        if (Config::standalone()) {
            return [
                'ok' => true,
                'done' => true,
                'skipped' => true,
                'standalone' => true,
                'mode' => 'standalone',
                'message' => 'Tryb lokalny',
            ];
        }
        @set_time_limit(40);
        $idleMin = max(5, (int) Config::get('SYNC_IDLE_MINUTES', '15'));
        $job = self::loadJob();
        if ($job !== null) {
            $out = self::runChunk(false, false);
            if (!empty($out['done'])) {
                $out['backup'] = Backup::run(false);
            }
            $out['mode'] = 'continue';
            return $out;
        }

        $auto = Db::getSyncStatus('auto_sync');
        $ageMin = null;
        if ($auto && !empty($auto['last_sync'])) {
            $ts = strtotime((string) $auto['last_sync']);
            if ($ts) {
                $ageMin = (time() - $ts) / 60;
            }
        }
        $fresh = $ageMin !== null
            && ($auto['status'] ?? '') === 'success'
            && $ageMin < $idleMin
            && !self::needsSeed();

        if ($fresh) {
            return [
                'ok' => true,
                'done' => true,
                'skipped' => true,
                'updated' => false,
                'mode' => 'fresh',
                'age_min' => round($ageMin, 1),
                'idle_min' => $idleMin,
                'message' => 'Dane aktualne',
                'backup' => Backup::run(false),
            ];
        }

        $out = self::runChunk(false, true);
        $out['background'] = true;
        return $out;
    }

    private static function needsSeed(): bool
    {
        return Db::countAllDeals() === 0;
    }

    private static function sinceFor(): string
    {
        $auto = Db::getSyncStatus('auto_sync');
        if ($auto && !empty($auto['last_sync']) && ($auto['status'] ?? '') === 'success') {
            return date('c', strtotime((string) $auto['last_sync']) - 120);
        }
        return date('c', time() - 36 * 3600);
    }

    /** @return array<string,mixed>|null */
    private static function loadJob(): ?array
    {
        $row = Db::getSyncStatus(self::JOB_TYPE);
        if (!$row || empty($row['error_message'])) {
            return null;
        }
        $data = json_decode((string) $row['error_message'], true);
        return is_array($data) && isset($data['mode']) ? $data : null;
    }

    /** @param array<string,mixed> $job */
    private static function saveJob(array $job): void
    {
        Db::setSyncStatus(self::JOB_TYPE, 'running', (int) ($job['total'] ?? 0), json_encode($job, JSON_UNESCAPED_UNICODE) ?: '{}');
    }

    private static function clearJob(): void
    {
        Db::setSyncStatus(self::JOB_TYPE, 'idle', 0, null);
    }
}
