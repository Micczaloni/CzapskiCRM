<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
    exit;
}
$php = PHP_BINARY ?: 'php';
$dir = __DIR__;
chdir(dirname($dir));

@mkdir(dirname($dir) . '/data/ratelimit', 0700, true);
foreach (glob(dirname($dir) . '/data/ratelimit/*.json') ?: [] as $f) {
    @unlink($f);
}

$scripts = [
    '_qa-prod-ready.php',
    '_qa-full.php',
    '_qa-roles-audit.php',
    '_qa-suite.php',
    '_qa-clickthrough.php',
];
$exit = 0;
foreach ($scripts as $s) {
    echo "\n========== $s ==========\n";
    $cmd = escapeshellarg($php) . ' ' . escapeshellarg($dir . DIRECTORY_SEPARATOR . $s);
    passthru($cmd, $code);
    if ($code !== 0) {
        $exit = 1;
        echo ">>> EXIT $code from $s\n";
    }
}
echo "\n========== OVERALL: " . ($exit === 0 ? 'ALL GREEN' : 'HAS FAILURES') . " ==========\n";
exit($exit);
