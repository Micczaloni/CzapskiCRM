<?php
declare(strict_types=1);

/**
 * Lekki bootstrap dla skryptów CLI (bez Security, CSRF, ConfigValidator).
 */
define('CRM_ROOT', __DIR__);
define('CRM_CLI', true);
define('CRM_TEST_MODE', true);

@ini_set('default_charset', 'UTF-8');
if (function_exists('mb_internal_encoding')) {
    mb_internal_encoding('UTF-8');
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

Crm\Config::load();
date_default_timezone_set('Europe/Warsaw');
