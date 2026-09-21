<?php
declare(strict_types=1);

namespace Crm;

/**
 * Uniwersalny formularz WWW na wszystkich stronach.
 * Źródła (domeny) przypisujesz na stałe do kont biura — skrzynka filtruje po tych domenach.
 *
 * Domyślny katalog = kolumny stopki CzapskiCRM:
 * - TECHNOLOGIE AI  → office@example.com
 * - ENERGETYKA      → energy@example.com
 */
final class WwwSources
{
    public const CATEGORY_AI = 'ai';
    public const CATEGORY_ENERGY = 'energetyka';
    public const CATEGORY_STEP = 'step';

    public static function migrate(): void
    {
        $path = self::path();
        if (!is_file($path)) {
            $legacy = Config::dataDir() . '/www-groups.json';
            if (is_file($legacy)) {
                $raw = json_decode((string) file_get_contents($legacy), true);
                $hosts = [];
                if (is_array($raw) && isset($raw['groups']) && is_array($raw['groups'])) {
                    foreach ($raw['groups'] as $g) {
                        if (!is_array($g)) {
                            continue;
                        }
                        $owner = strtolower(trim((string) ($g['owner_email'] ?? '')));
                        if ($owner === '' || !filter_var($owner, FILTER_VALIDATE_EMAIL)) {
                            continue;
                        }
                        foreach ((array) ($g['hosts'] ?? []) as $h) {
                            $n = self::normalizeHost((string) $h);
                            if ($n !== '') {
                                $hosts[$n] = $owner;
                            }
                        }
                    }
                }
                self::save(['hosts' => $hosts]);
            } else {
                self::save(self::defaults());
            }
        }
        self::ensureCatalogSeeded();
    }

    /** E-mail biura AI (nadpisz WWW_OWNER_AI w .env). */
    public static function ownerAi(): string
    {
        $e = strtolower(trim(Config::get('WWW_OWNER_AI', 'office@example.com')));
        return filter_var($e, FILTER_VALIDATE_EMAIL) ? $e : 'office@example.com';
    }

    /** E-mail biura energetyki (nadpisz WWW_OWNER_ENERGY w .env). */
    public static function ownerEnergy(): string
    {
        $e = strtolower(trim(Config::get('WWW_OWNER_ENERGY', 'energy@example.com')));
        return filter_var($e, FILTER_VALIDATE_EMAIL) ? $e : 'energy@example.com';
    }

    /**
     * Katalog domen ze stopki CzapskiCRM (TECHNOLOGIE AI / ENERGETYKA).
     * @return array{ai: list<string>, energetyka: list<string>, step: list<string>}
     */
    public static function catalog(): array
    {
        return [
            self::CATEGORY_AI => [
                'sales.example.com',
                'academy.example.com',
                'tools.example.com',
                'consulting.example.com',
            ],
            self::CATEGORY_ENERGY => [
                'energy.example.com',
                'solar.example.com',
                'grants.example.com',
                'audit.example.com',
            ],
            self::CATEGORY_STEP => ['step.example.com'],
        ];
    }

    /** @return array{hosts: array<string, string>} */
    public static function defaults(): array
    {
        return ['hosts' => self::catalogHostMap()];
    }

    /** @return array<string, string> host → owner */
    public static function catalogHostMap(): array
    {
        $ai = self::ownerAi();
        $energy = self::ownerEnergy();
        $hosts = [];
        foreach (self::catalog()[self::CATEGORY_AI] as $h) {
            $n = self::normalizeHost($h);
            if ($n !== '') {
                $hosts[$n] = $ai;
            }
        }
        foreach (array_merge(self::catalog()[self::CATEGORY_ENERGY], self::catalog()[self::CATEGORY_STEP]) as $h) {
            $n = self::normalizeHost($h);
            if ($n !== '') {
                $hosts[$n] = $energy;
            }
        }
        ksort($hosts);
        return $hosts;
    }

    public static function categoryForHost(?string $host): string
    {
        $host = self::normalizeHost((string) $host);
        if ($host === '') {
            return '';
        }
        $cat = self::catalog();
        // Exact match first (dłuższe domeny przed example.com)
        foreach ([self::CATEGORY_STEP, self::CATEGORY_AI, self::CATEGORY_ENERGY] as $key) {
            foreach ($cat[$key] as $h) {
                if ($host === self::normalizeHost($h)) {
                    return $key;
                }
            }
        }
        // Suffix tylko gdy wpis katalogu to nie „goły” apex example.com
        // (inaczej solar.example.com wpadałoby błędnie do AI).
        foreach ([self::CATEGORY_STEP, self::CATEGORY_ENERGY, self::CATEGORY_AI] as $key) {
            foreach ($cat[$key] as $h) {
                $n = self::normalizeHost($h);
                if ($n === '' || $n === 'example.com') {
                    continue;
                }
                if (str_ends_with($host, '.' . $n)) {
                    return $key;
                }
            }
        }
        if ($host === 'example.com' || str_ends_with($host, '.example.com')) {
            // Unknown example.com subdomain — leave empty (admin assigns manually)
            return '';
        }
        return '';
    }

    /**
     * Uzupełnia brakujące domeny z katalogu (nie nadpisuje ręcznych przypisań).
     * Usuwa stare wpisy przykładowe portal-a/b.
     */
    public static function ensureCatalogSeeded(): array
    {
        $all = self::all();
        $catalog = self::catalogHostMap();
        $changed = false;
        foreach (['portal-a.pl', 'portal-b.pl'] as $demo) {
            if (isset($all['hosts'][$demo])) {
                unset($all['hosts'][$demo]);
                $changed = true;
            }
        }
        foreach ($catalog as $host => $owner) {
            if (!isset($all['hosts'][$host])) {
                $all['hosts'][$host] = $owner;
                $changed = true;
            }
        }
        if ($changed || $all['hosts'] === []) {
            return self::save($all['hosts'] === [] ? ['hosts' => $catalog] : $all);
        }
        return $all;
    }

    public static function path(): string
    {
        return Config::dataDir() . '/www-sources.json';
    }

    /** @return array{hosts: array<string, string>} host → owner email */
    public static function all(): array
    {
        $path = self::path();
        if (!is_file($path)) {
            return self::defaults();
        }
        $raw = json_decode((string) file_get_contents($path), true);
        if (!is_array($raw) || !isset($raw['hosts']) || !is_array($raw['hosts'])) {
            return self::defaults();
        }
        $hosts = [];
        foreach ($raw['hosts'] as $host => $email) {
            $h = self::normalizeHost((string) $host);
            $e = strtolower(trim((string) $email));
            if ($h === '' || $e === '' || !filter_var($e, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            $hosts[$h] = $e;
        }
        ksort($hosts);
        return ['hosts' => $hosts];
    }

    /**
     * @param array{hosts?: mixed} $payload
     * @return array{hosts: array<string, string>}
     */
    public static function save(array $payload): array
    {
        $hosts = [];
        $in = is_array($payload['hosts'] ?? null) ? $payload['hosts'] : [];
        foreach ($in as $host => $email) {
            $h = self::normalizeHost((string) $host);
            $e = strtolower(trim((string) $email));
            if ($h === '') {
                continue;
            }
            if ($e === '') {
                continue; // puste = usuń przypisanie
            }
            if (!filter_var($e, FILTER_VALIDATE_EMAIL)) {
                throw new \InvalidArgumentException('Nieprawidłowy e-mail właściciela dla ' . $h);
            }
            $hosts[$h] = $e;
        }
        ksort($hosts);
        $out = ['hosts' => $hosts];
        $path = self::path();
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('Nie mogę zapisać mapowania źródeł WWW');
        }
        $json = json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false || file_put_contents($path, $json . "\n") === false) {
            throw new \RuntimeException('Zapis www-sources.json nieudany');
        }
        return $out;
    }

    /** Ustaw lub usuń właściciela jednej domeny. */
    public static function setHostOwner(string $host, ?string $ownerEmail): array
    {
        $all = self::all();
        $h = self::normalizeHost($host);
        if ($h === '') {
            throw new \InvalidArgumentException('Nieprawidłowa domena.');
        }
        $e = strtolower(trim((string) $ownerEmail));
        if ($e === '') {
            unset($all['hosts'][$h]);
        } else {
            if (!filter_var($e, FILTER_VALIDATE_EMAIL)) {
                throw new \InvalidArgumentException('Nieprawidłowy e-mail.');
            }
            $all['hosts'][$h] = $e;
        }
        return self::save($all);
    }

    public static function normalizeHost(string $host): string
    {
        $host = strtolower(trim($host));
        $host = preg_replace('#^https?://#', '', $host) ?? $host;
        $host = explode('/', $host)[0] ?? $host;
        $host = explode(':', $host)[0] ?? $host;
        $host = preg_replace('/^www\./', '', $host) ?? $host;
        $host = trim($host, '.');
        if ($host === '' || !preg_match('/^[a-z0-9.\-]+$/', $host)) {
            return '';
        }
        return $host;
    }

    public static function ownerForHost(?string $host): string
    {
        $host = self::normalizeHost((string) $host);
        if ($host === '') {
            return '';
        }
        $map = self::all()['hosts'];
        if (isset($map[$host])) {
            return $map[$host];
        }
        foreach ($map as $h => $email) {
            if (str_ends_with($host, '.' . $h)) {
                return $email;
            }
        }
        // Fallback katalogu (gdy plik na serwerze jeszcze nie zaseedowany)
        $cat = self::categoryForHost($host);
        if ($cat === self::CATEGORY_AI) {
            return self::ownerAi();
        }
        if (in_array($cat, [self::CATEGORY_ENERGY, self::CATEGORY_STEP], true)) {
            return self::ownerEnergy();
        }
        return '';
    }

    /** @return list<string> */
    public static function hostsForOwner(string $email): array
    {
        $email = strtolower(trim($email));
        if ($email === '') {
            return [];
        }
        self::ensureCatalogSeeded();
        $out = [];
        foreach (self::all()['hosts'] as $host => $owner) {
            if ($owner === $email) {
                $out[] = $host;
            }
        }
        return $out;
    }

    /**
     * null = bez limitu (admin), lista domen = skrzynka tylko z tych źródeł.
     * @return list<string>|null
     */
    public static function scopedHostsForUser(?array $user): ?array
    {
        if (!$user) {
            return [];
        }
        if (Roles::isAdmin($user['role'] ?? null, (string) ($user['email'] ?? ''))) {
            return null;
        }
        return self::hostsForOwner((string) ($user['email'] ?? ''));
    }

    /**
     * Źródła z bazy + przypisania (dla UI admina).
     * @param list<array{host:string,count:int}> $discovered
     * @return list<array{host:string,count:int,owner_email:string,category:string}>
     */
    public static function forApi(array $discovered = []): array
    {
        self::ensureCatalogSeeded();
        $map = self::all()['hosts'];
        $byHost = [];
        foreach ($discovered as $row) {
            $h = self::normalizeHost((string) ($row['host'] ?? ''));
            if ($h === '' || $h === '(nieznane)') {
                $h = (string) ($row['host'] ?? '(nieznane)');
            }
            $byHost[$h] = [
                'host' => $h,
                'count' => (int) ($row['count'] ?? 0),
                'owner_email' => $map[$h] ?? self::ownerForHost($h),
                'category' => self::categoryForHost($h),
            ];
        }
        foreach ($map as $h => $email) {
            if (!isset($byHost[$h])) {
                $byHost[$h] = [
                    'host' => $h,
                    'count' => 0,
                    'owner_email' => $email,
                    'category' => self::categoryForHost($h),
                ];
            } else {
                $byHost[$h]['owner_email'] = $email;
                $byHost[$h]['category'] = self::categoryForHost($h);
            }
        }
        $rows = array_values($byHost);
        usort($rows, static function (array $a, array $b): int {
            $ca = (int) $b['count'] - (int) $a['count'];
            return $ca !== 0 ? $ca : strcmp($a['host'], $b['host']);
        });
        return $rows;
    }
}
