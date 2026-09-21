<?php
declare(strict_types=1);

namespace Crm;

/**
 * Serves the built React SPA (crm-php/ui/index.html) for HTML GET routes.
 * Enable with CRM_SPA=1 (default) after `npm run build`.
 * /api/*, static files, and public PHP forms stay on the PHP stack.
 */
final class SpaFront
{
    public static function enabled(): bool
    {
        return Config::spaEnabled() && is_file(self::indexFile());
    }

    public static function indexFile(): string
    {
        return CRM_ROOT . '/ui/index.html';
    }

    /** @return bool true = response sent */
    public static function try(string $path, string $method): bool
    {
        if (!self::enabled()) {
            return false;
        }
        if (!in_array(strtoupper($method), ['GET', 'HEAD'], true)) {
            return false;
        }
        if (self::isPhpOwned($path)) {
            return false;
        }
        if (!Auth::session() && !self::isPublicHtml($path)) {
            header('Location: /login', true, 302);
            return true;
        }
        $html = file_get_contents(self::indexFile());
        if ($html === false || $html === '') {
            return false;
        }
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        echo $html;
        return true;
    }

    private static function isPublicHtml(string $path): bool
    {
        $exact = [
            '/login',
            '/login/2fa',
            '/register',
            '/reset-hasla',
        ];
        return in_array($path, $exact, true);
    }

    private static function isPhpOwned(string $path): bool
    {
        $prefixes = [
            '/api',
            '/assets',
            '/ui',
            '/downloads',
            '/backup/download',
            '/f',
            '/forms',
            '/cron',
        ];
        foreach ($prefixes as $p) {
            if ($path === $p || str_starts_with($path, $p . '/')) {
                return true;
            }
        }
        $exact = [
            '/audyt-pv',
            '/polityka-prywatnosci',
            '/privacy',
            '/sw.js',
            '/manifest.webmanifest',
            '/favicon.svg',
        ];
        return in_array($path, $exact, true);
    }
}
