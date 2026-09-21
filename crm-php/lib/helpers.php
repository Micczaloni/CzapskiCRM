<?php
declare(strict_types=1);

function e(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $path): never
{
    $path = \Crm\Security::safeRedirectPath($path);
    header('Location: ' . $path, true, 302);
    exit;
}

function json_response(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $flags = JSON_UNESCAPED_UNICODE;
    if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
        $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
    }
    $json = json_encode($data, $flags);
    if ($json === false) {
        $json = '{"ok":false,"error":"json_encode_failed"}';
        if ($status < 400) {
            http_response_code(500);
        }
    }
    echo $json;
    exit;
}

function request_path(): string
{
    $uri = $_SERVER['REQUEST_URI'] ?? '/';
    $path = parse_url($uri, PHP_URL_PATH);
    $path = is_string($path) ? $path : '/';
    if ($path === '') {
        return '/';
    }
    // normalize // and encoded tricks
    $path = rawurldecode($path);
    $path = str_replace(["\0", '\\'], '', $path);
    if (str_contains($path, '..')) {
        return '/';
    }
    return rtrim($path, '/') ?: '/';
}

function body_json(int $maxBytes = 1_048_576): array
{
    static $cache = null;
    static $cacheMax = null;
    if ($cache !== null && $cacheMax !== null && $cacheMax >= $maxBytes) {
        return $cache;
    }
    $raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
    if ($raw === false || $raw === '') {
        $cache = [];
        $cacheMax = $maxBytes;
        return $cache;
    }
    if (strlen($raw) > $maxBytes) {
        json_response(['ok' => false, 'error' => 'payload_too_large'], 413);
    }
    $data = json_decode($raw, true);
    $cache = is_array($data) ? $data : [];
    $cacheMax = $maxBytes;
    return $cache;
}

/** Public PHP HTML only. CRM screens are the React SPA. */
function spa_handoff(): never
{
    $path = request_path();
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (in_array($method, ['GET', 'HEAD'], true)) {
        if (\Crm\SpaFront::try($path, $method)) {
            exit;
        }
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Brak UI React. Z katalogu web/ uruchom: npm run build (wynik: crm-php/ui/).';
        exit;
    }
    redirect($path);
}

function render(string $template, array $vars = []): void
{
    $public = ['polityka_prywatnosci', 'public_audyt_pv', 'public_lead_form'];
    if (!in_array($template, $public, true)) {
        spa_handoff();
    }
    if (!preg_match('/^[a-z0-9_]+$/i', $template)) {
        http_response_code(500);
        echo 'Invalid template';
        exit;
    }
    extract($vars, EXTR_SKIP);
    $templateFile = CRM_ROOT . '/templates/' . $template . '.php';
    $realRoot = realpath(CRM_ROOT . '/templates');
    $realFile = realpath($templateFile);
    if ($realRoot === false || $realFile === false || !templates_path_ok($realFile, $realRoot) || !is_file($realFile)) {
        http_response_code(500);
        echo 'Missing template';
        exit;
    }
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: private, no-store');
    }
    $contentTemplate = $template;
    $cspNonce = \Crm\Security::cspNonce();
    $csrfToken = \Crm\Csrf::token();
    require CRM_ROOT . '/templates/public_shell.php';
}

function csrf_field(): string
{
    return \Crm\Csrf::fieldHtml();
}

function safe_url(?string $url): string
{
    $url = trim((string) $url);
    if ($url === '') {
        return '#';
    }
    if (str_starts_with(strtolower($url), 'javascript:') || str_starts_with(strtolower($url), 'data:')) {
        return '#';
    }
    if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
        return $url;
    }
    if (preg_match('#^https?://#i', $url)) {
        return $url;
    }
    return '#';
}

function script_nonce_attr(): string
{
    return 'nonce="' . e(\Crm\Security::cspNonce()) . '"';
}

function render_error_page(int $status, string $title, string $message, ?string $actionHref = null, ?string $actionLabel = null): never
{
    http_response_code($status);
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: private, no-store');
    }
    $title = $title !== '' ? $title : ('Błąd ' . $status);
    $actionHref = $actionHref ?? '/';
    $actionLabel = $actionLabel ?? 'Wróć do pulpitu';
    $file = CRM_ROOT . '/templates/error.php';
    if (is_file($file)) {
        require $file;
        exit;
    }
    echo e($title) . ' - ' . e($message);
    exit;
}

function templates_path_ok(string $realFile, string $realRoot): bool
{
    $a = strtolower(str_replace('\\', '/', $realFile));
    $b = strtolower(str_replace('\\', '/', $realRoot));
    return str_starts_with($a, rtrim($b, '/') . '/') || $a === $b;
}

function format_pl_datetime(?string $iso): string
{
    if ($iso === null || $iso === '') {
        return '-';
    }
    $ts = strtotime($iso);
    return $ts ? date('j.m.Y, H:i:s', $ts) : $iso;
}

/**
 * JSON kart leadów dla frontendu React (web/).
 *
 * @param list<array<string,mixed>> $deals
 * @return list<array<string,mixed>>
 */
function serialize_deals_for_api(array $deals, string $slug, bool $showChecklist): array
{
    $contactIds = [];
    foreach ($deals as $d) {
        $cid = (int) ($d['contact_id'] ?? 0);
        if ($cid > 0) {
            $contactIds[] = $cid;
        }
    }
    $contactsById = $contactIds !== [] ? \Crm\Db::getContactsByIds($contactIds) : [];
    $stagesLen = count(\Crm\Checklist::stages());
    $out = [];
    foreach ($deals as $d) {
        $id = (int) ($d['id'] ?? 0);
        $fields = is_array($d['fields'] ?? null) ? $d['fields'] : [];
        $cid = (int) ($d['contact_id'] ?? 0);
        $contact = $cid > 0 ? ($contactsById[$cid] ?? null) : null;
        $completed = 0;
        if ($showChecklist) {
            foreach (\Crm\Checklist::stages() as $n => $_st) {
                if (\Crm\Checklist::isStageComplete($n, $fields)) {
                    $completed++;
                }
            }
        }
        $out[] = [
            'id' => $id,
            'title' => (string) ($d['title'] ?? ''),
            'stage_id' => $d['stage_id'] ?? null,
            'stage_label' => \Crm\StageLabels::format($d['stage_id'] ?? null, $slug),
            'opportunity' => $d['opportunity'] ?? null,
            'contact_id' => $cid ?: null,
            'partner_email' => $d['partner_email'] ?? null,
            'date_create' => $d['date_create'] ?? null,
            'date_modify' => $d['date_modify'] ?? null,
            'client_name' => (string) (($contact['name'] ?? null) ?: ($d['title'] ?? ('Lead #' . $id))),
            'phone' => $contact['phone'] ?? null,
            'email' => $contact['email'] ?? null,
            'checklist_done' => $completed,
            'checklist_total' => $showChecklist ? $stagesLen : 0,
            'ankieta_pending' => $showChecklist && !\Crm\Checklist::isTruthy($fields['UF_CRM_1764064122'] ?? null),
            'admin_note' => trim((string) ($fields['UF_CRM_1738748190'] ?? '')) !== '',
            'next_contact_at' => $d['next_contact_at'] ?? null,
        ];
    }
    return $out;
}


