<?php
declare(strict_types=1);

/**
 * CzapskiCRM - PHP bootstrap (no Node).
 */
define('CRM_ROOT', __DIR__);

@ini_set('default_charset', 'UTF-8');
if (function_exists('mb_internal_encoding')) {
    mb_internal_encoding('UTF-8');
}
if (function_exists('mb_http_output')) {
    mb_http_output('UTF-8');
}

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'Crm\\')) {
        return;
    }
    $path = CRM_ROOT . '/lib/' . str_replace('Crm\\', '', $class) . '.php';
    $path = str_replace('\\', '/', $path);
    if (is_file($path)) {
        require_once $path;
    }
});

require_once CRM_ROOT . '/lib/helpers.php';

// Some shared hosts ship without mbstring — layout/templates use mb_*
if (!function_exists('mb_substr')) {
    function mb_substr(string $string, int $start, ?int $length = null, ?string $encoding = null): string
    {
        return $length === null ? substr($string, $start) : substr($string, $start, $length);
    }
}
if (!function_exists('mb_strlen')) {
    function mb_strlen(string $string, ?string $encoding = null): int
    {
        return strlen($string);
    }
}
if (!function_exists('mb_strtolower')) {
    function mb_strtolower(string $string, ?string $encoding = null): string
    {
        return strtolower($string);
    }
}
if (!function_exists('mb_strimwidth')) {
    function mb_strimwidth(string $string, int $start, int $width, string $trimmarker = '', ?string $encoding = null): string
    {
        $slice = $start !== 0 || $width < strlen($string) ? substr($string, $start, $width) : $string;
        if (strlen($string) > $start + $width && $trimmarker !== '') {
            $keep = max(0, $width - strlen($trimmarker));
            return substr($string, $start, $keep) . $trimmarker;
        }
        return $slice;
    }
}

/**
 * Append-only error log (data/ niedostępne z WWW).
 */
function crm_log_exception(Throwable $e, string $context = ''): void
{
    $dir = CRM_ROOT . '/data';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    $line = sprintf(
        "[%s] %s %s in %s:%d\n%s\n",
        date('c'),
        $context !== '' ? '[' . $context . ']' : '',
        $e->getMessage(),
        $e->getFile(),
        $e->getLine(),
        $e->getTraceAsString()
    );
    @file_put_contents($dir . '/php-errors.log', $line, FILE_APPEND | LOCK_EX);
}

Crm\Config::load();
try {
    Crm\Db::init();
} catch (Throwable $e) {
    crm_log_exception($e, 'db-init');
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo 'CRM database bootstrap failed.';
    if (!Crm\Config::isProduction() || Crm\Config::get('CRM_DEBUG') === '1') {
        echo "\n" . $e->getMessage();
    }
    exit;
}

// Walidacja konfiguracji (blokuje produkcję jeśli sekrety są słabe lub SESSION_IDLE=0)
try {
    \Crm\ConfigValidator::assertSafe();
} catch (Throwable $e) {
    crm_log_exception($e, 'config-validator');
    if (!headers_sent()) {
        http_response_code(503);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
    }
    $safe = htmlspecialchars($e->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo '<!DOCTYPE html><html lang="pl"><head><meta charset="UTF-8"><title>CRM — błąd konfiguracji</title></head><body>';
    echo '<h1>Błąd konfiguracji produkcyjnej</h1>';
    echo '<pre style="background:#fee;padding:1em;border-radius:4px;font-size:13px">' . $safe . '</pre>';
    echo '<p>Ustaw poprawne wartości w pliku <code>.env</code> i uruchom ponownie.</p>';
    echo '</body></html>';
    exit;
}

// Fail-loud: Security/Csrf muszą się załadować - inaczej HTML pada bez jasnej przyczyny
try {
    if (!class_exists(\Crm\Security::class, true)) {
        throw new RuntimeException('Crm\\Security class missing or failed to load (check lib/Security.php syntax)');
    }
    if (!class_exists(\Crm\Csrf::class, true)) {
        throw new RuntimeException('Crm\\Csrf class missing or failed to load');
    }
    \Crm\Security::boot();
    \Crm\Csrf::ensureCookie();
} catch (Throwable $e) {
    crm_log_exception($e, 'bootstrap');
    if (!headers_sent()) {
        http_response_code(503);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
    }
    $safe = htmlspecialchars($e->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo '<!DOCTYPE html><html lang="pl"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>CRM niedostępny</title><link rel="stylesheet" href="/assets/crm.css"></head><body class="font-sans">';
    echo '<main class="crm-shell py-16 max-w-lg mx-auto">';
    echo '<h1 class="text-2xl font-bold text-hub-ink">CRM chwilowo niedostępny</h1>';
    echo '<p class="mt-3 text-slate-600">Wystąpił błąd startu aplikacji. Spróbuj za chwilę lub skontaktuj się z administratorem.</p>';
    if (!\Crm\Config::isProduction() || \Crm\Config::get('CRM_DEBUG') === '1') {
        echo '<pre class="mt-4 overflow-auto rounded-xl bg-slate-100 p-3 text-xs text-slate-700">' . $safe . '</pre>';
    }
    echo '<p class="mt-6 text-sm"><a class="font-semibold text-hub" href="/login">Odśwież logowanie</a></p>';
    echo '</main></body></html>';
    exit;
}

date_default_timezone_set('Europe/Warsaw');
