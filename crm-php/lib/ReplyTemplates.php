<?php
declare(strict_types=1);

namespace Crm;

final class ReplyTemplates
{
    /** @return list<array<string,mixed>> */
    public static function all(): array
    {
        self::ensureDefaults();
        $st = Db::pdo()->query('SELECT * FROM reply_templates ORDER BY title COLLATE NOCASE');
        return $st->fetchAll() ?: [];
    }

    public static function create(string $title, string $body, string $by): int
    {
        $title = trim($title);
        $body = trim($body);
        if ($title === '' || $body === '') {
            throw new \InvalidArgumentException('Tytuł i treść są wymagane');
        }
        $now = date('c');
        $st = Db::pdo()->prepare(
            'INSERT INTO reply_templates (title, body, created_by, created_at, updated_at) VALUES (?,?,?,?,?)'
        );
        $st->execute([mb_substr($title, 0, 120), mb_substr($body, 0, 8000), strtolower(trim($by)), $now, $now]);
        return (int) Db::pdo()->lastInsertId();
    }

    public static function delete(int $id): void
    {
        Db::pdo()->prepare('DELETE FROM reply_templates WHERE id = ?')->execute([$id]);
    }

    /** Jednorazowo: kilka startowych szablonów gdy tabela pusta. */
    public static function ensureDefaults(): void
    {
        $n = (int) Db::pdo()->query('SELECT COUNT(*) FROM reply_templates')->fetchColumn();
        if ($n > 0) {
            return;
        }
        $defaults = [
            [
                'title' => 'Prośba o dokumenty',
                'body' => "Dzień dobry,\n\nproszę o przesłanie brakujących dokumentów do wniosku.\n\nPozdrawiam",
            ],
            [
                'title' => 'Potwierdzenie kontaktu',
                'body' => "Dzień dobry,\n\ndziękuję za rozmowę. Potwierdzam ustalenia i wrócę z kolejnymi krokami.\n\nPozdrawiam",
            ],
            [
                'title' => 'Termin montażu',
                'body' => "Dzień dobry,\n\nproszę o potwierdzenie proponowanego terminu montażu.\n\nPozdrawiam",
            ],
            [
                'title' => 'Brak odpowiedzi - follow-up',
                'body' => "Dzień dobry,\n\nwracam w sprawie wcześniejszej wiadomości. Czy możemy umówić krótki kontakt?\n\nPozdrawiam",
            ],
        ];
        foreach ($defaults as $row) {
            self::create($row['title'], $row['body'], 'system');
        }
    }
}
