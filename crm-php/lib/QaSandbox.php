<?php
declare(strict_types=1);

namespace Crm;

use PDO;

/**
 * Pusta baza CRM do testów QA — bez leadów, jedno konto (domyślnie admin).
 */
final class QaSandbox
{
    private const ALLOWED_ROLES = ['admin', 'koordynator', 'handlowiec'];

    /**
     * @param array{
     *   password?:string,
     *   email?:string,
     *   name?:string,
     *   role?:string
     * } $options
     * @return array{
     *   ok:bool,
     *   account:array{email:string,role:string,password:string,name:string},
     *   stats:array{deals:int,contacts:int,users:int}
     * }
     */
    public static function create(string $dbFile, array $options = []): array
    {
        $password = (string) ($options['password'] ?? 'Test-CRM-2026!');
        if (strlen($password) < 8) {
            throw new \InvalidArgumentException('Hasło musi mieć min. 8 znaków.');
        }

        $email = strtolower(trim((string) ($options['email'] ?? 'tester@example.com')));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Nieprawidłowy e-mail testera.');
        }

        $name = trim((string) ($options['name'] ?? 'Tester QA'));
        if ($name === '') {
            $name = 'Tester QA';
        }

        $role = strtolower(trim((string) ($options['role'] ?? 'admin')));
        if (!in_array($role, self::ALLOWED_ROLES, true)) {
            throw new \InvalidArgumentException('Nieprawidłowa rola: ' . $role);
        }

        $dir = dirname($dbFile);
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        if (is_file($dbFile)) {
            throw new \RuntimeException('Plik już istnieje: ' . $dbFile . ' (użyj --force aby nadpisać)');
        }

        $pdo = Db::connectFile($dbFile);
        FeatureSchema::migrate();
        Rodo::ensureSchema();

        $hash = Password::hash($password);
        $pdo->prepare(
            'INSERT INTO users (email, display_name, role, login, password_hash, is_active, must_change_password,
             totp_enabled, totp_secret, totp_backup_hashes, session_version)
             VALUES (?,?,?,?,?,1,0,0,NULL,NULL,1)'
        )->execute([$email, $name, $role, $email, $hash]);

        self::stamp($pdo, $role);

        chmod($dbFile, 0600);

        return [
            'ok' => true,
            'account' => [
                'email' => $email,
                'role' => $role,
                'password' => $password,
                'name' => $name,
            ],
            'stats' => [
                'deals' => 0,
                'contacts' => 0,
                'users' => 1,
            ],
        ];
    }

    private static function stamp(PDO $pdo, string $role): void
    {
        try {
            $pdo->exec('CREATE TABLE IF NOT EXISTS app_meta (key TEXT PRIMARY KEY, value TEXT)');
            $st = $pdo->prepare('INSERT OR REPLACE INTO app_meta (key, value) VALUES (?, ?)');
            $st->execute(['sandbox_mode', 'empty']);
            $st->execute(['sandbox_role', $role]);
            $st->execute(['sandbox_created_at', date('c')]);
            $st->execute(['sandbox_warning', 'Środowisko QA — pusta baza, brak leadów produkcyjnych']);
        } catch (\Throwable) {
        }
    }
}
