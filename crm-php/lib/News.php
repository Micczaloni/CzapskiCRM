<?php
declare(strict_types=1);

namespace Crm;

/** Aktualności CRM (JSON + odczyty w SQLite). */
final class News
{
    /** @return list<array{id:string,title:string,body:string,date:string}> */
    public static function all(): array
    {
        $path = Config::dataDir() . '/crm-news.json';
        if (!is_file($path)) {
            return [];
        }
        $raw = file_get_contents($path);
        if ($raw === false || $raw === '') {
            return [];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return [];
        }
        $out = [];
        foreach ($data as $row) {
            if (!is_array($row) || empty($row['id'])) {
                continue;
            }
            $out[] = [
                'id' => (string) $row['id'],
                'title' => (string) ($row['title'] ?? ''),
                'body' => (string) ($row['body'] ?? ''),
                'date' => (string) ($row['date'] ?? ''),
            ];
        }
        return $out;
    }

    /** @return list<array{id:string,title:string,body:string,date:string}> */
    public static function unreadFor(string $email): array
    {
        $read = array_fill_keys(Db::listNewsReads($email), true);
        return array_values(array_filter(self::all(), static fn (array $n) => empty($read[$n['id']])));
    }
}
