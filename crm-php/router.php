<?php
/**
 * Router for `php -S` — extensions (offer.pdf) + block sensitive paths.
 * Production Apache uses .htaccess; this mirrors those denials for local dev.
 */
$uri = urldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
$uri = str_replace('\\', '/', $uri);

// Public widget must hit index.php (not be blocked as /forms/*)
$pathLowerEarly = strtolower($uri);
if ($pathLowerEarly === '/forms/widget.js') {
    require __DIR__ . '/index.php';
    return true;
}

// Never expose secrets / app internals as static files
$denyPrefixes = [
    '/data/',
    '/lib/',
    '/templates/',
    '/scripts/',
    '/client/',
    '/src/',
    '/node_modules/',
    '/forms/',
    '/vendor/',
    '/dist/',
    '/public/',
];
$denyExact = ['/.env', '/.env.local', '/.env.example', '/bootstrap.php', '/composer.json', '/composer.lock', '/package.json', '/package-lock.json'];
$denyFiles = ['/.gitignore', '/.gitattributes', '/.htaccess'];

$pathLower = strtolower($uri);
foreach ($denyPrefixes as $p) {
    if (str_starts_with($pathLower, $p) || $pathLower === rtrim($p, '/')) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Forbidden';
        return true;
    }
}
foreach (array_merge($denyExact, $denyFiles) as $p) {
    if ($pathLower === $p || str_starts_with($pathLower, $p . '/')) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Forbidden';
        return true;
    }
}
// Hidden / backup / sqlite anywhere under web root
if (preg_match('#(^|/)\.#', $uri) && $uri !== '/.well-known' && !str_starts_with($pathLower, '/.well-known/')) {
    // allow only well-known; block .env etc already handled — block other dotfiles
    if ($pathLower !== '/' && str_contains(basename($uri), '.')) {
        $base = basename($uri);
        if (str_starts_with($base, '.')) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Forbidden';
            return true;
        }
    }
}
if (preg_match('/\.(sqlite3?|db|bak|log|sql)$/i', $uri)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Forbidden';
    return true;
}

$file = __DIR__ . str_replace('/', DIRECTORY_SEPARATOR, $uri);

// Never treat /api/* as static files — built-in server 404s missing *.pdf before app otherwise.
if (str_starts_with($uri, '/api/')) {
    require __DIR__ . '/index.php';
    return true;
}

if ($uri !== '/' && is_file($file)) {
    return false;
}
require __DIR__ . '/index.php';
