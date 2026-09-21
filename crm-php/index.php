<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use Crm\Ankieta;
use Crm\Analytics;
use Crm\Auth;
use Crm\AuditLabels;
use Crm\Backup;
use Crm\Bitrix;
use Crm\BitrixForms;
use Crm\Checklist;
use Crm\CompanyLookup;
use Crm\Config;
use Crm\Csrf;
use Crm\Dashboard;
use Crm\DealFields;
use Crm\DealFiles;
use Crm\DealProcess;
use Crm\Db;
use Crm\CsvImport;
use Crm\Export;
use Crm\ExportToken;
use Crm\FeatureRoutes;
use Crm\FieldHistory;
use Crm\InstallJobs;
use Crm\LocalCrm;
use Crm\Mail;
use Crm\News;
use Crm\Notifications;
use Crm\OfferPdf;
use Crm\Password;
use Crm\Pipelines;
use Crm\ProgramForms;
use Crm\PvChecklist;
use Crm\PublicLeadCapture;
use Crm\PvCommission;
use Crm\RateLimit;
use Crm\ReauthGuard;
use Crm\SecurityLog;
use Crm\ReplyTemplates;
use Crm\Rodo;
use Crm\Roles;
use Crm\SalesGoals;
use Crm\Security;
use Crm\ServerLog;
use Crm\SlaReminders;
use Crm\SpaApi;
use Crm\SpaFront;
use Crm\StageLabels;
use Crm\Sync;
use Crm\AuditAnchor;
use Crm\InputValidator;
use Crm\Totp;

// Headers + CSRF cookie issued in bootstrap via Security::boot / Csrf::ensureCookie

if (Config::isProduction() && (Config::sessionSecret() === '' || Config::sessionSecret() === 'crm-local-dev-secret')) {
    http_response_code(503);
    echo 'CRM misconfigured: set SESSION_SECRET in .env';
    exit;
}

$path = request_path();
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

set_exception_handler(static function (Throwable $e): void {
    try {
        crm_log_exception($e, 'uncaught');
    } catch (Throwable) {
        /* ignore */
    }
    if (headers_sent()) {
        return;
    }
    $isApi = str_starts_with(request_path(), '/api/');
    if ($isApi) {
        json_response(['ok' => false, 'error' => Security::publicError('Wystąpił błąd serwera', $e)], 500);
    }
    render_error_page(
        500,
        'Coś poszło nie tak',
        'Serwer napotkał nieoczekiwany błąd. Odśwież stronę - jeśli problem wraca, napisz do biura CRM.',
        '/login',
        'Przejdź do logowania'
    );
});


if (str_starts_with($path, '/api/')) {
    handle_api($path, $method);
}

if (SpaFront::try($path, $method)) {
    exit;
}

if ($path === '/login') {
    if (Auth::session()) {
        redirect('/');
    }
    if ($method === 'POST') {
        Csrf::requireValid();
        $ip = Security::clientIp();
        // Walidacja wejścia logowania — długość pól
        $emailRaw    = (string) ($_POST['email'] ?? '');
        $passwordRaw = (string) ($_POST['password'] ?? '');
        if (strlen($emailRaw) > 254 || strlen($passwordRaw) > 200 || strlen($passwordRaw) < 1) {
            render('login', ['error' => 'Nieprawidłowy e-mail lub hasło.', 'email' => '']);
            exit;
        }
        $email = Security::sanitizeEmail($emailRaw);
        // Limity tylko na nieudane próby (peek) — sukces nie zużywa puli biura za NAT
        $rlIpPeek = RateLimit::peek('login:fail:ip:' . $ip, 40, 900);
        if (!$rlIpPeek['ok']) {
            RateLimit::reject($rlIpPeek, false, 'login:ip');
        }
        $failCount = 0;
        if ($email !== '') {
            $rlEmailPeek = RateLimit::peek('login:fail:email:' . $email, 8, 900);
            if (!$rlEmailPeek['ok']) {
                RateLimit::reject($rlEmailPeek, false, 'login:email');
            }
            $failCount = (int) ($rlEmailPeek['count'] ?? 0);
        }
        $emailDelay = RateLimit::progressiveDelayUs($failCount);
        $password = $passwordRaw;
        $user = Auth::login($email, $password);
        if ($user) {
            if ($email !== '') {
                RateLimit::clear('login:fail:email:' . $email);
            }
            RateLimit::clear('login:fail:ip:' . $ip);
            if (!Config::twoFactorSuspended() && !\Crm\QaTestWindow::forUser($user) && (int) ($user['totp_enabled'] ?? 0) === 1 && trim((string) ($user['totp_secret'] ?? '')) !== '') {
                Auth::setPending2fa((string) $user['email']);
                ServerLog::info('auth', 'Logowanie - oczekiwanie na 2FA', null, $email, $ip);
                redirect('/login/2fa');
            }
            ServerLog::info('auth', 'Logowanie udane', null, $email, $ip);
            Auth::setCookie(Auth::rotateSession($user)); // rotacja tokenu + nowy jti
            Csrf::rotate();
            if ((int) ($user['must_change_password'] ?? 0) === 1) {
                redirect('/profil?force=1');
            }
            redirect('/');
        }
        ServerLog::warn('auth', 'Nieudane logowanie', ['email' => $email ?: '(empty)'], null, $ip);
        $rlIpFail = RateLimit::hit('login:fail:ip:' . $ip, 40, 900, 1200);
        if (!$rlIpFail['ok']) {
            RateLimit::reject($rlIpFail, false, 'login:ip');
        }
        if ($email !== '') {
            RateLimit::hit('login:fail:email:' . $email, 8, 900, 900);
        }
        $loginFailKey = 'login_fail_count:' . $email . ':' . $ip;
        $rlFail = RateLimit::hit($loginFailKey, 999, 3600, 0);
        SecurityLog::loginFailure($email ?: '(unknown)', $ip, (int) ($rlFail['count'] ?? 1));
        usleep(max(250000, $emailDelay));
        render('login', ['error' => 'Nieprawidłowy e-mail lub hasło.', 'email' => $email]);
        exit;
    }
    render('login', ['error' => null, 'email' => '']);
    exit;
}

if ($path === '/login/2fa') {
    if (Config::twoFactorSuspended()) {
        Auth::clearPending2fa();
        redirect('/login');
    }
    if (Auth::session()) {
        redirect('/');
    }
    $pendingEmail = Auth::pending2faEmail();
    if (!$pendingEmail) {
        redirect('/login');
    }
    $error = null;
    if ($method === 'POST') {
        Csrf::requireValid();
        $ip = Security::clientIp();
        $rl = RateLimit::hit('login2fa:' . $ip, 20, 900, 1200);
        if (!$rl['ok']) {
            RateLimit::reject($rl, false, 'login:2fa');
        }
        $code = (string) ($_POST['code'] ?? '');
        $dbUser = Db::findUserByEmail($pendingEmail);
        $ok = false;
        if ($dbUser && (int) ($dbUser['totp_enabled'] ?? 0) === 1) {
            if (Db::verifyUserTotp($pendingEmail, $code)) {
                $ok = true;
            } else {
                $consumed = Totp::consumeBackupCode((string) ($dbUser['totp_backup_hashes'] ?? '[]'), $code);
                if (!empty($consumed['ok'])) {
                    Db::updateTotpBackupHashes($pendingEmail, (string) $consumed['remaining']);
                    $ok = true;
                }
            }
        }
        if ($ok && $dbUser) {
            Auth::clearPending2fa();
            Auth::setCookie(Auth::rotateSession($dbUser)); // rotacja tokenu po 2FA
            Csrf::rotate();
            ServerLog::info('auth', 'Logowanie 2FA OK', null, $pendingEmail, $ip);
            Db::addAudit($pendingEmail, 'login_2fa', null, null, null, 'ok');
            if ((int) ($dbUser['must_change_password'] ?? 0) === 1) {
                redirect('/profil?force=1');
            }
            redirect('/');
        }
        ServerLog::warn('auth', 'Błędny kod 2FA', null, $pendingEmail, $ip);
        usleep(250000);
        $error = 'Nieprawidłowy kod. Spróbuj ponownie.';
    }
    render('login_2fa', ['error' => $error, 'email' => $pendingEmail]);
    exit;
}

if ($path === '/logout') {
    if ($method !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        echo 'Method Not Allowed';
        exit;
    }
    Csrf::requireValid();
    Auth::logout();
    redirect('/login');
}

if ($path === '/wspolpraca') {
    redirect('/login');
}

if ($path === '/polityka-prywatnosci' || $path === '/privacy') {
    $sessionUser = Auth::requireUser();
    render('polityka_prywatnosci', [
        'user' => $sessionUser,
        'nav' => '',
    ]);
    exit;
}

if ($path === '/reset-hasla') {
    if (Auth::session()) {
        redirect('/');
    }
    $token = trim((string) ($_GET['token'] ?? $_POST['token'] ?? ''));
    if ($method === 'POST') {
        Csrf::requireValid();
        $password = (string) ($_POST['password'] ?? '');
        $password2 = (string) ($_POST['password2'] ?? '');
        $pwdErr = Security::assertValidPassword($password);
        $emailHint = Db::peekPasswordResetToken($token) ?? '';
        if ($pwdErr) {
            render('reset_hasla', ['error' => $pwdErr, 'token' => $token, 'emailHint' => $emailHint]);
            exit;
        }
        if ($password !== $password2) {
            render('reset_hasla', ['error' => 'Hasła nie są takie same.', 'token' => $token, 'emailHint' => $emailHint]);
            exit;
        }
        $resetEmail = Db::consumePasswordResetToken($token);
        if (!$resetEmail) {
            render('reset_hasla', ['error' => 'Link wygasł lub jest nieprawidłowy. Poproś o nowy reset.', 'token' => '', 'emailHint' => '']);
            exit;
        }
        Db::setUserPassword($resetEmail, $password);
        Db::addAudit($resetEmail, 'password_reset', null, null, null, 'self');
        ServerLog::info('auth', 'Reset hasła zakończony', null, $resetEmail, Security::clientIp());
        render('reset_hasla', ['ok' => true, 'token' => '', 'emailHint' => $resetEmail]);
        exit;
    }
    $emailHint = $token !== '' ? (Db::peekPasswordResetToken($token) ?? '') : '';
    if ($token === '' || $emailHint === '') {
        render('reset_hasla', ['error' => 'Link resetu jest nieprawidłowy lub wygasł.', 'token' => '', 'emailHint' => '']);
        exit;
    }
    render('reset_hasla', ['error' => null, 'token' => $token, 'emailHint' => $emailHint]);
    exit;
}

// Publiczny audyt PV (bez logowania)
if ($path === '/f/audyt-pv' || $path === '/audyt-pv') {
    $flashOk = null;
    $flashErr = null;
    $ref = strtolower(trim((string) ($_GET['ref'] ?? $_POST['partner'] ?? '')));
    $partnerEmail = $ref;
    if ($partnerEmail === '' || !filter_var($partnerEmail, FILTER_VALIDATE_EMAIL)) {
        $partnerEmail = strtolower(trim(Config::get('PUBLIC_PV_PARTNER_EMAIL', '')));
    }
    // Tylko aktywny użytkownik CRM może być partnerem z ?ref= (anty-spam / IDOR partnera)
    if ($partnerEmail !== '' && filter_var($partnerEmail, FILTER_VALIDATE_EMAIL)) {
        $partnerUser = Db::findUserByEmail($partnerEmail);
        if (!$partnerUser || (int) ($partnerUser['is_active'] ?? 1) !== 1) {
            $partnerEmail = strtolower(trim(Config::get('PUBLIC_PV_PARTNER_EMAIL', '')));
        }
    }
    if ($partnerEmail === '' || !filter_var($partnerEmail, FILTER_VALIDATE_EMAIL)) {
        $admins = Config::adminEmails();
        $partnerEmail = $admins[0] ?? 'office@example.com';
    }
    $values = [];
    if ($method === 'POST') {
        Csrf::requireValid($_POST);
        $ip = Security::clientIp();
        $rl = RateLimit::hit('audyt-pv:' . $ip, 8, 3600, 3600);
        if (!$rl['ok']) {
            RateLimit::reject($rl, false, 'audyt-pv');
        }
        if (Turnstile::enabled() && !Turnstile::verify(Turnstile::tokenFromInput($_POST), $ip)) {
            $flashErr = 'Potwierdź, że nie jesteś botem (CAPTCHA).';
            $values = [
                'client_name' => trim((string) ($_POST['client_name'] ?? '')),
                'client_phone' => trim((string) ($_POST['client_phone'] ?? '')),
                'client_email' => trim((string) ($_POST['client_email'] ?? '')),
                'address' => trim((string) ($_POST['address'] ?? '')),
                'roof_type' => trim((string) ($_POST['roof_type'] ?? '')),
                'usage_kwh' => trim((string) ($_POST['usage_kwh'] ?? '')),
                'kwp' => trim((string) ($_POST['kwp'] ?? '')),
                'notes' => trim((string) ($_POST['notes'] ?? '')),
            ];
        } else {
        $values = [
            'client_name' => trim((string) ($_POST['client_name'] ?? '')),
            'client_phone' => trim((string) ($_POST['client_phone'] ?? '')),
            'client_email' => trim((string) ($_POST['client_email'] ?? '')),
            'address' => trim((string) ($_POST['address'] ?? '')),
            'roof_type' => trim((string) ($_POST['roof_type'] ?? '')),
            'usage_kwh' => trim((string) ($_POST['usage_kwh'] ?? '')),
            'kwp' => trim((string) ($_POST['kwp'] ?? '')),
            'notes' => trim((string) ($_POST['notes'] ?? '')),
        ];
        try {
            if ($values['client_name'] === '' || $values['client_phone'] === '' || $values['address'] === '') {
                throw new InvalidArgumentException('Uzupełnij imię, telefon i adres');
            }
            $fields = [
                'PV_CL_AUDIT' => '1',
                'UF_CRM_1762165581' => $values['address'],
                'PV_ROOF_TYPE' => $values['roof_type'],
                'PV_USAGE_KWH' => $values['usage_kwh'],
            ];
            if ($values['kwp'] !== '') {
                $fields[PvChecklist::KWP_FIELD] = str_replace(',', '.', $values['kwp']);
                $fields['PV_CL_KWP_SET'] = '1';
            }
            if ($values['usage_kwh'] !== '') {
                $fields['PV_CL_USAGE'] = '1';
            }
            $notes = implode("\n", array_filter([
                $values['notes'],
                $values['roof_type'] !== '' ? 'Dach: ' . $values['roof_type'] : '',
                $values['usage_kwh'] !== '' ? 'Zużycie kWh/rok: ' . $values['usage_kwh'] : '',
                'Źródło: publiczny formularz /f/audyt-pv',
            ]));
            $created = LocalCrm::createDeal([
                'pipeline' => 'moj-prad',
                'partner_email' => $partnerEmail,
                'client_name' => $values['client_name'],
                'client_phone' => $values['client_phone'],
                'client_email' => $values['client_email'],
                'client_address' => $values['address'],
                'notes' => $notes,
                'fields' => $fields,
            ]);
            $dealId = (int) $created['id'];
            $photoMap = [
                'photo_dach' => 'dach',
                'photo_licznik' => 'licznik',
                'photo_otoczenie' => 'otoczenie',
            ];
            foreach ($photoMap as $input => $kind) {
                if (!empty($_FILES[$input]) && (int) ($_FILES[$input]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                    try {
                        // Publiczny formularz: max 3 MB / plik (zamiast 12 MB w CRM)
                        DealFiles::storeUpload($dealId, $_FILES[$input], $kind, $partnerEmail, 3 * 1024 * 1024);
                    } catch (Throwable $upEx) {
                        crm_log_exception($upEx, 'audyt-pv-upload');
                    }
                }
            }
            Db::addAudit($partnerEmail, 'deal_create', $dealId, 'public_audyt_pv', null, $values['client_name']);
            $flashOk = 'Wiadomość została wysłana. Odezwiemy się wkrótce.';
            $values = [];
        } catch (Throwable $e) {
            $flashErr = $e->getMessage();
        }
        } // end else (turnstile ok)
    }
    render('public_audyt_pv', [
        'flashOk' => $flashOk,
        'flashErr' => $flashErr,
        'partnerEmail' => $partnerEmail,
        'values' => $values,
        'user' => null,
        'nav' => '',
    ]);
    exit;
}

if ($path === '/forms/widget.js') {
    $file = CRM_ROOT . '/assets/public-form-widget.js';
    if (!is_file($file)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Widget missing';
        exit;
    }
    header('Content-Type: application/javascript; charset=utf-8');
    header('Cache-Control: public, max-age=300');
    header('Access-Control-Allow-Origin: *');
    header('X-Content-Type-Options: nosniff');
    readfile($file);
    exit;
}

if ($path === '/f' || $path === '/f/') {
    $qs = (string) ($_SERVER['QUERY_STRING'] ?? '');
    redirect('/f/www' . ($qs !== '' ? '?' . $qs : ''));
}

if (preg_match('#^/f/([a-z0-9\-]+)(/embed)?$#', $path, $m) && $m[1] !== 'audyt-pv') {
    $slug = $m[1];
    $embed = (($m[2] ?? '') === '/embed') || (string) ($_GET['embed'] ?? '') === '1';
    if (!PublicLeadCapture::isAllowedSlug($slug)) {
        http_response_code(404);
        render('public_lead_form', [
            'slug' => $slug,
            'label' => 'Formularz',
            'partnerEmail' => '',
            'embed' => $embed,
            'flashOk' => null,
            'flashErr' => 'Ten formularz nie istnieje.',
            'values' => [],
            'pageUrl' => '',
            'accentColor' => PublicLeadCapture::DEFAULT_ACCENT,
        ]);
        exit;
    }
    $pipeline = Pipelines::get($slug);
    $explicitRef = trim((string) ($_GET['ref'] ?? $_POST['partner'] ?? ''));
    $partnerEmail = ($slug === 'www' && $explicitRef === '')
        ? ''
        : PublicLeadCapture::resolvePartner($explicitRef);
    $pageUrl = trim((string) ($_POST['page_url'] ?? $_GET['src'] ?? $_GET['page_url'] ?? ''));
    $accentColor = PublicLeadCapture::normalizeAccentColor(
        (string) ($_GET['accent'] ?? $_POST['accent'] ?? '')
    );
    $flashOk = null;
    $flashErr = null;
    $values = [];
    if ($method === 'POST') {
        // Embed na obcej stronie: cookie CSRF (SameSite=Strict) często nie dochodzi.
        // Zabezpieczenie: honeypot + limit 20/h/IP. Formularz JS i tak idzie na /api/public/leads.
        if (!$embed) {
            Csrf::requireValid($_POST);
        }
        PublicLeadCapture::enforceIpRateLimit();
        $values = [
            'client_name' => trim((string) ($_POST['client_name'] ?? '')),
            'client_phone' => trim((string) ($_POST['client_phone'] ?? '')),
            'client_email' => trim((string) ($_POST['client_email'] ?? '')),
            'message' => trim((string) ($_POST['message'] ?? '')),
            'company_nip' => trim((string) ($_POST['company_nip'] ?? '')),
            'company_name' => trim((string) ($_POST['company_name'] ?? '')),
            'company_industry' => trim((string) ($_POST['company_industry'] ?? '')),
            'referrer_name' => trim((string) ($_POST['referrer_name'] ?? '')),
            'referrer_email' => trim((string) ($_POST['referrer_email'] ?? '')),
        ];
        $result = PublicLeadCapture::create([
            'pipeline' => $slug,
            'partner' => $explicitRef,
            'client_name' => $values['client_name'],
            'client_phone' => $values['client_phone'],
            'client_email' => $values['client_email'],
            'message' => $values['message'],
            'company_nip' => $values['company_nip'],
            'company_name' => $values['company_name'],
            'company_industry' => $values['company_industry'],
            'referrer_name' => $values['referrer_name'],
            'referrer_email' => $values['referrer_email'],
            'website' => (string) ($_POST['website'] ?? ''),
            'rodo' => (string) ($_POST['rodo'] ?? ''),
            'page_url' => $pageUrl,
        ]);
        if (!empty($result['ok'])) {
            $flashOk = (string) ($result['message'] ?? 'Wiadomość została wysłana. Odezwiemy się wkrótce.');
            $values = [];
        } else {
            $flashErr = (string) ($result['error'] ?? 'Nie udało się zapisać zgłoszenia.');
        }
    }
    render('public_lead_form', [
        'slug' => $slug,
        'label' => $slug === 'www' ? 'Kontakt' : (string) ($pipeline['label'] ?? $slug),
        'partnerEmail' => $partnerEmail,
        'embed' => $embed,
        'flashOk' => $flashOk,
        'flashErr' => $flashErr,
        'values' => $values,
        'pageUrl' => $pageUrl,
        'accentColor' => $accentColor,
        'user' => null,
        'nav' => '',
    ]);
    exit;
}

$user = Auth::requireUser();
if (!$user) {
    if ($path === '/' || $path === '') {
        redirect('/login');
    }
    redirect('/login');
}

// Globalny rate limit per IP dla żądań API od zalogowanych użytkowników
// Chroni przed przypadkowym lub celowym zalewem zapytań w jednej sesji
if (str_starts_with($path, '/api/') && $method !== 'GET') {
    $globalIp = Security::clientIp();
    $rlGlobal = RateLimit::hit('api:global:write:' . $globalIp, 300, 60, 60);
    if (!$rlGlobal['ok']) {
        json_response(['ok' => false, 'error' => 'Zbyt wiele żądań. Spróbuj ponownie za chwilę.'], 429);
    }
}

// Bez crona hostingu: pierwsza osoba zalogowana danego dnia tworzy backup SQLite (max 1×/dzień).
// Pomijamy lekkie poll API, żeby nie blokować UI — wystarczy dowolna strona HTML.
if (!str_starts_with($path, '/api/')) {
    header('Cache-Control: private, no-store');
    try {
        Backup::maybeDailyOnActivity();
    } catch (Throwable) {
        /* nie blokuj portalu */
    }
}

$seeAll = Roles::canSeeAllDeals($user['role'] ?? null, $user['email'] ?? null);
$includeUnassigned = Roles::isAdmin($user['role'] ?? null, $user['email'] ?? null);
$email = (string) $user['email'];

// Wymuszenie zmiany hasła (po resecie admina)
$forcePwdPaths = ['/profil', '/logout', '/api/logout', '/api/me'];
if ((int) ($user['must_change_password'] ?? 0) === 1) {
    $allowedForce = $path === '/profil'
        || $path === '/logout'
        || str_starts_with($path, '/api/logout')
        || $path === '/api/me'
        || $path === '/api/notifications/count';
    if (!$allowedForce) {
        if (str_starts_with($path, '/api/')) {
            json_response(['ok' => false, 'error' => 'must_change_password', 'redirect' => '/profil?force=1'], 403);
        }
        redirect('/profil?force=1');
    }
}

// Zgoda RODO (jednorazowo na wersję polityki) — przed FORCE_2FA, żeby uniknąć pętli zgoda↔profil.
if (!Rodo::hasConsent($email) && (int) ($user['must_change_password'] ?? 0) !== 1) {
    $allowedRodo = $path === '/rodo/zgoda'
        || $path === '/logout'
        || $path === '/polityka-prywatnosci'
        || str_starts_with($path, '/api/logout')
        || $path === '/api/me'
        || $path === '/api/notifications/count';
    if (!$allowedRodo) {
        if (str_starts_with($path, '/api/')) {
            json_response(['ok' => false, 'error' => 'rodo_consent_required', 'redirect' => '/rodo/zgoda'], 403);
        }
        redirect('/rodo/zgoda');
    }
}

// Wymuszone 2FA (FORCE_2FA=admin|all). /rodo/zgoda musi być dozwolone — inaczej pętla z bramką RODO.
if (
    FeatureRoutes::force2faRequired($user)
    && (int) ($user['must_change_password'] ?? 0) !== 1
) {
    $allowed2fa = $path === '/profil'
        || $path === '/rodo/zgoda'
        || $path === '/logout'
        || $path === '/polityka-prywatnosci'
        || str_starts_with($path, '/api/logout')
        || $path === '/api/me'
        || $path === '/api/notifications/count';
    if (!$allowed2fa) {
        if (str_starts_with($path, '/api/')) {
            json_response(['ok' => false, 'error' => 'totp_required', 'redirect' => '/profil?setup2fa=1'], 403);
        }
        redirect('/profil?setup2fa=1');
    }
}

// SPA: nie ładuj martwych zapytań PHP pod ekrany React (GET/HEAD).
if (Config::spaEnabled() && in_array($method, ['GET', 'HEAD'], true) && !str_starts_with($path, '/api/')) {
    spa_handoff();
}

if ($path === '/rodo/zgoda') {
    $err = null;
    if ($method === 'POST') {
        Csrf::requireValid();
        if (empty($_POST['accept'])) {
            $err = 'Zaznacz zgodę, aby kontynuować.';
        } else {
            Rodo::acceptConsent($email);
            if (FeatureRoutes::force2faRequired($user)) {
                redirect('/profil?setup2fa=1');
            }
            redirect('/');
        }
    }
    render('rodo_consent', ['user' => $user, 'nav' => 'profil', 'err' => $err]);
    exit;
}

if ($path === '/rodo') {
    if (!Roles::isAdmin($user['role'] ?? null, $email)) {
        render_error_page(403, 'Brak dostępu', 'Panel RODO jest dostępny tylko dla administratora.', '/', 'Wróć');
    }
    $msg = null;
    $err = null;
    $purgeResult = null;
    if ($method === 'POST') {
        Csrf::requireValid();
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'retention') {
            Rodo::setRetentionDays((int) ($_POST['days'] ?? 365));
            $msg = 'Zapisano retencję.';
            Db::addAudit($email, 'rodo_retention', null, null, null, (string) Rodo::retentionDays());
        } elseif ($action === 'purge') {
            $purgeResult = Rodo::purgeExpired();
            $msg = 'Purge zakończony.';
            Db::addAudit($email, 'rodo_purge', null, null, null, json_encode($purgeResult));
        }
    }
    render('rodo', [
        'user' => $user,
        'nav' => 'rodo',
        'retentionDays' => Rodo::retentionDays(),
        'accessLog' => Rodo::recentAccess(100),
        'purgeResult' => $purgeResult,
        'msg' => $msg,
        'err' => $err,
    ]);
    exit;
}

if (FeatureRoutes::tryPage($path, $method, $user, $email, $seeAll)) {
    exit;
}

// Pulpit
if ($path === '/') {
    try {
        $dash = Dashboard::build($email, $seeAll, $includeUnassigned);
    } catch (Throwable $e) {
        crm_log_exception($e, 'dashboard');
        render_error_page(500, 'Błąd pulpitu', 'Nie udało się zbudować pulpitu. Spróbuj „Odśwież dane” na liście leadów.', '/deals/czyste-powietrze', 'Przejdź do leadów');
    }
    $sync = Db::getSyncStatus('auto_sync');
    render('dashboard', [
        'user' => $user,
        'nav' => 'home',
        'todos' => $dash['todos'],
        'stats' => $dash['stats'],
        'installs' => $dash['installs'] ?? [],
        'unread' => Db::getTotalUnreadCached($email),
        'featured' => Pipelines::featured(),
        'sync' => $sync,
    ]);
    exit;
}

// Lista leadów wg pipeline
if (preg_match('#^/deals/([a-z0-9\-]+)$#', $path, $m) && !ctype_digit($m[1])) {
    $slug = $m[1];
    if (!Pipelines::exists($slug)) {
        redirect('/deals/czyste-powietrze');
    }
    $pipeline = Pipelines::get($slug);
    $q = trim((string) ($_GET['q'] ?? ''));
    $stageFilter = trim((string) ($_GET['stage'] ?? ''));
    $pageSize = 40;
    $stageId = $stageFilter !== '' ? $stageFilter : null;
    $totalDeals = Db::countDealsForUser(
        $email,
        $seeAll,
        $q !== '' ? $q : null,
        $pipeline['titles'],
        $includeUnassigned,
        $stageId
    );
    $deals = Db::listDealsForUser(
        $email,
        $seeAll,
        $q !== '' ? $q : null,
        $pipeline['titles'],
        $includeUnassigned,
        $pageSize,
        0,
        $stageId
    );
    $byStage = Db::countDealsGroupedByStage(
        $email,
        $seeAll,
        $pipeline['titles'],
        $includeUnassigned,
        $q !== '' ? $q : null
    );
    $openDealId = (int) ($_GET['deal'] ?? $_GET['lead'] ?? 0);
    if ($openDealId > 0) {
        $extra = accessible_deal($openDealId, $user);
        if ($extra) {
            $rightSlug = Pipelines::slugForTitle((string) ($extra['title'] ?? '')) ?: $slug;
            if ($rightSlug !== $slug && Pipelines::exists($rightSlug)) {
                $qs = $_GET;
                $qs['deal'] = (string) $openDealId;
                unset($qs['lead']);
                redirect('/deals/' . $rightSlug . '?' . http_build_query($qs));
            }
            // Przypnij deep-link na górę listy (nawet gdy był już w pierwszej stronie)
            $deals = array_values(array_filter(
                $deals,
                static fn ($d) => (int) ($d['id'] ?? 0) !== $openDealId
            ));
            array_unshift($deals, $extra);
        }
    }
        $titleCounts = Db::countDealsGroupedByTitle($email, $seeAll, $includeUnassigned);
        $counts = Pipelines::countsBySlugFromTitles($titleCounts);
    $sync = Db::getSyncStatus('auto_sync');
    $listOffset = $pageSize; // kolejna strona API niezależnie od prepend openDeal
    render('deals', [
        'user' => $user,
        'nav' => 'deals',
        'pipeline' => $pipeline,
        'pipelines' => Pipelines::all(),
        'counts' => $counts,
        'deals' => $deals,
        'totalDeals' => $totalDeals,
        'dealsPageSize' => $pageSize,
        'listOffset' => $listOffset,
        'stageCountsDb' => $byStage,
        'q' => $q,
        'stageFilter' => $stageFilter,
        'seeAll' => $seeAll,
        'sync' => $sync,
        'openDealId' => $openDealId,
        'showChecklist' => in_array(($pipeline['kind'] ?? ''), ['checklist', 'pv-checklist'], true),
        'standalone' => Config::standalone(),
    ]);
    exit;
}

if ($path === '/deals' || $path === '/deals/lista') {
    redirect('/deals/czyste-powietrze');
}

if (preg_match('#^/deals/(\d+)$#', $path, $m)) {
    $deal = Db::getDeal((int) $m[1]);
    if (!$deal) {
        render_error_page(404, 'Nie znaleziono leada', 'Ten lead nie istnieje albo został usunięty.', '/deals/czyste-powietrze', 'Wróć do leadów');
    }
    if (!Roles::canViewDeal($user['role'] ?? null, $email, $deal['partner_email'] ?? null)) {
        render_error_page(403, 'Brak dostępu', 'Nie masz uprawnień do tego leada.', '/deals/czyste-powietrze', 'Wróć do leadów');
    }
    $comments = [];
    try {
        if (Config::standalone()) {
            $mapped = LocalCrm::mapCommentsForUi(LocalCrm::listComments((int) $deal['id']));
            // deal.php expects Bitrix-shaped rows for SSR list
            foreach ($mapped as $c) {
                $comments[] = [
                    'ID' => $c['id'],
                    'CREATED' => $c['created'] ?? $c['date'],
                    'COMMENT' => $c['text'],
                ];
            }
            Db::setDealUnread($email, (int) $deal['id'], 0);
        } else {
            $comments = Bitrix::listDealComments((int) $deal['id']);
            Db::setDealUnread($email, (int) $deal['id'], 0);
        }
    } catch (Throwable $e) {
        $comments = [];
    }
    $isCzyste = str_contains((string) ($deal['title'] ?? ''), 'Czyste Powietrze');
    render('deal', [
        'user' => $user,
        'deal' => $deal,
        'comments' => $comments,
        'checklist' => $isCzyste ? Checklist::build($deal['fields'] ?? []) : [],
        'nav' => 'deals',
        'flash' => $_GET['ok'] ?? null,
        'pipelineSlug' => Pipelines::slugForTitle($deal['title'] ?? null),
        'stageLabel' => StageLabels::format($deal['stage_id'] ?? null, Pipelines::slugForTitle($deal['title'] ?? null)),
    ]);
    exit;
}

if ($path === '/kontakty') {
    redirect('/contacts');
}
if ($path === '/contacts') {
    $q = trim((string) ($_GET['q'] ?? ''));
    render('contacts', [
        'user' => $user,
        'contacts' => Db::listContactsForUser($email, $seeAll, $q !== '' ? $q : null),
        'q' => $q,
        'nav' => 'contacts',
    ]);
    exit;
}

if (preg_match('#^/contacts/(\d+)$#', $path, $m)) {
    $contactId = (int) $m[1];
    if (!$seeAll) {
        $allowed = Db::filterAccessibleContactIds([$contactId], $email, false);
        if ($allowed === []) {
            render_error_page(403, 'Brak dostępu', 'Nie masz uprawnień do tego kontaktu.', '/contacts', 'Wróć do kontaktów');
        }
    }
    $c = Db::getContact($contactId);
    if (!$c) {
        render_error_page(404, 'Nie znaleziono kontaktu', 'Ten kontakt nie istnieje w CRM.', '/contacts', 'Wróć do kontaktów');
    }
    $contactDeals = Db::listDealsByContact($contactId);
    if (!$seeAll) {
        $contactDeals = array_values(array_filter(
            $contactDeals,
            static fn ($d) => strtolower((string) ($d['partner_email'] ?? '')) === strtolower($email)
        ));
    } elseif (!$includeUnassigned) {
        $contactDeals = array_values(array_filter(
            $contactDeals,
            static fn ($d) => trim((string) ($d['partner_email'] ?? '')) !== ''
        ));
    }
    $recentAudit = [];
    foreach (array_slice($contactDeals, 0, 3) as $d) {
        foreach (Db::listAuditForDeal((int) $d['id'], 5) as $a) {
            $recentAudit[] = array_merge($a, [
                'dealTitle' => $d['title'] ?? '',
                'display' => AuditLabels::describe($a),
            ]);
        }
    }
    usort($recentAudit, static fn ($a, $b) => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));
    $recentAudit = array_slice($recentAudit, 0, 15);
    Rodo::logAccess($email, 'contact', (string) (int) $m[1], 'view', (string) ($c['name'] ?? ''));
    render('contact', [
        'user' => $user,
        'contact' => $c,
        'deals' => $contactDeals,
        'recentAudit' => $recentAudit,
        'nav' => 'contacts',
    ]);
    exit;
}

if ($path === '/audit') {
    if (!Roles::canViewAuditLog($user['role'] ?? null, $email)) {
        render_error_page(403, 'Brak dostępu', 'Rejestr audytu jest dostępny tylko dla administratora (RODO).', '/', 'Wróć do pulpitu');
    }
    $filters = array_filter([
        'user' => strtolower(trim((string) ($_GET['user'] ?? ''))),
        'action' => trim((string) ($_GET['action'] ?? '')),
        'q' => trim((string) ($_GET['q'] ?? '')),
        'date' => trim((string) ($_GET['date'] ?? '')),
    ], static fn ($v) => $v !== '');
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $perPage = 80;
    $total = Db::countAudit($filters);
    $totalPages = max(1, (int) ceil($total / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $auditEvents = Db::listAudit($perPage, null, $filters, ($page - 1) * $perPage);
    $actionOpts = [];
    foreach (Db::distinctAuditActions() as $code) {
        $code = (string) $code;
        if ($code === '') {
            continue;
        }
        $actionOpts[] = [
            'value' => $code,
            'label' => AuditLabels::actionLabel($code),
        ];
    }
    usort($actionOpts, static fn ($a, $b) => strcmp((string) $a['label'], (string) $b['label']));
    render('audit', [
        'user' => $user,
        'nav' => 'audit',
        'events' => $auditEvents,
        'total' => $total,
        'filters' => $filters,
        'actions' => $actionOpts,
        'page' => $page,
        'totalPages' => $totalPages,
    ]);
    exit;
}

if ($path === '/logs' || $path === '/admin/logs') {
    if (!Roles::isAdmin($user['role'] ?? null, $email)) {
        render_error_page(403, 'Brak dostępu', 'Logi serwera są dostępne tylko dla administratorów.', '/', 'Wróć do pulpitu');
    }
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $perPage = 50;
    $filters = array_filter([
        'level' => trim((string) ($_GET['level'] ?? '')),
        'category' => trim((string) ($_GET['category'] ?? '')),
        'q' => trim((string) ($_GET['q'] ?? '')),
        'date' => trim((string) ($_GET['date'] ?? '')),
    ], static fn ($v) => $v !== '');
    $total = Db::countServerEvents($filters);
    $totalPages = max(1, (int) ceil($total / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    render('server_logs', [
        'user' => $user,
        'nav' => 'logs',
        'events' => Db::listServerEvents($perPage, ($page - 1) * $perPage, $filters),
        'filters' => $filters,
        'page' => $page,
        'totalPages' => $totalPages,
        'total' => $total,
        'perPage' => $perPage,
    ]);
    exit;
}

if ($path === '/uzytkownicy' || $path === '/admin/users') {
    if (!Roles::isAdmin($user['role'] ?? null, $email)) {
        render_error_page(403, 'Brak dostępu', 'Lista użytkowników jest dostępna tylko dla administratorów.', '/', 'Wróć do pulpitu');
    }

    if ($method === 'POST') {
        Csrf::requireValid();
        $action = trim((string) ($_POST['action'] ?? ''));
        $targetEmail = Security::sanitizeEmail((string) ($_POST['email'] ?? ''));
        $flashOk = null;
        $flashErr = null;

        if ($action === 'create' || $action === 'create_orphan') {
            if ($targetEmail === '') {
                $flashErr = 'Podaj prawidłowy e-mail.';
            } elseif (Db::findUserByEmail($targetEmail)) {
                $flashErr = 'Konto z tym e-mailem już istnieje.';
            } else {
                $role = Roles::normalize((string) ($_POST['role'] ?? 'handlowiec'));
                $display = trim((string) ($_POST['display_name'] ?? ''));
                $newPass = (string) ($_POST['password'] ?? '');
                $pwdErr = Security::assertValidPassword($newPass);
                if ($pwdErr) {
                    $flashErr = $pwdErr;
                } else {
                    Db::upsertUser([
                        'email' => $targetEmail,
                        'display_name' => $display !== '' ? $display : null,
                        'role' => $role,
                        'password_hash' => Password::hash($newPass),
                        'is_active' => 1,
                    ]);
                    Db::setUserPassword($targetEmail, $newPass, true);
                    Db::addAudit($email, 'user_create', null, 'email', null, $targetEmail);
                    $flashOk = 'Utworzono konto ' . $targetEmail;
                }
            }
        } elseif ($action === 'update' && $targetEmail !== '') {
            $target = Db::findUserByEmail($targetEmail);
            if (!$target) {
                $flashErr = 'Nie znaleziono użytkownika.';
            } else {
                $role = Roles::normalize((string) ($_POST['role'] ?? $target['role'] ?? 'handlowiec'));
                $display = trim((string) ($_POST['display_name'] ?? ''));
                $active = isset($_POST['is_active']) ? 1 : 0;
                if ($targetEmail === strtolower($email) && $active === 0) {
                    $flashErr = 'Nie możesz dezaktywować własnego konta.';
                } else {
                    Db::upsertUser([
                        'email' => $targetEmail,
                        'display_name' => $display !== '' ? $display : null,
                        'role' => $role,
                        'is_active' => $active,
                    ]);
                    $newPass = (string) ($_POST['password'] ?? '');
                    if ($newPass !== '') {
                        $pwdErr = Security::assertValidPassword($newPass);
                        if ($pwdErr) {
                            $flashErr = $pwdErr;
                        } else {
                            Db::setUserPassword($targetEmail, $newPass, true);
                            Db::addAudit($email, 'user_password_set', null, 'email', null, $targetEmail);
                        }
                    }
                    if ($flashErr === null) {
                        Db::addAudit($email, 'user_update', null, 'email', null, $targetEmail);
                        $flashOk = 'Zapisano zmiany dla ' . $targetEmail;
                    }
                }
            }
        } elseif ($action === 'send_reset' && $targetEmail !== '') {
            $token = Db::createPasswordResetToken($targetEmail);
            if (!$token) {
                $flashErr = 'Nie znaleziono użytkownika.';
            } elseif (!\Crm\Mail::enabled()) {
                $flashErr = 'SMTP nie jest skonfigurowane - nie można wysłać maila.';
            } elseif (!\Crm\Mail::sendPasswordReset($targetEmail, $token)) {
                $flashErr = 'Wysyłka maila nie powiodła się.';
            } else {
                Db::addAudit($email, 'user_password_reset_mail', null, 'email', null, $targetEmail);
                $flashOk = 'Wysłano link resetu do ' . $targetEmail;
            }
        } else {
            $flashErr = 'Nieznana akcja.';
        }

        $redir = '/uzytkownicy';
        if ($targetEmail !== '') {
            $redir .= '?' . http_build_query(['email' => $targetEmail]);
        }
        if ($flashOk) {
            $redir .= (str_contains($redir, '?') ? '&' : '?') . 'ok=' . rawurlencode($flashOk);
        }
        if ($flashErr) {
            $redir .= (str_contains($redir, '?') ? '&' : '?') . 'err=' . rawurlencode($flashErr);
        }
        redirect($redir);
    }

    $q = trim((string) ($_GET['q'] ?? ''));
    $roleFilter = strtolower(trim((string) ($_GET['role'] ?? '')));
    if (!in_array($roleFilter, ['admin', 'koordynator', 'handlowiec'], true)) {
        $roleFilter = '';
    }
    $detailEmail = strtolower(trim((string) ($_GET['email'] ?? '')));
    $flashOk = trim((string) ($_GET['ok'] ?? ''));
    $flashErr = trim((string) ($_GET['err'] ?? ''));
    $createEmail = Security::sanitizeEmail((string) ($_GET['create'] ?? ''));

    $dealByPartner = Db::countDealsGroupedByPartnerAndTitle();
    $unreadByUser = Db::unreadTotalsByUser();
    $auditByUser = Db::auditStatsByUser(30);
    $pipelines = Pipelines::all();

    $pipelineCountsFor = static function (string $partnerEmail) use ($dealByPartner, $pipelines): array {
        $byTitle = $dealByPartner[$partnerEmail] ?? [];
        $bySlug = Pipelines::countsBySlugFromTitles($byTitle);
        $out = [];
        $total = 0;
        foreach ($pipelines as $p) {
            $c = (int) ($bySlug[$p['slug']] ?? 0);
            $total += $c;
            $out[] = [
                'slug' => $p['slug'],
                'label' => $p['shortLabel'] ?? $p['label'],
                'count' => $c,
            ];
        }
        return ['total' => $total, 'pipelines' => $out];
    };

    if ($detailEmail !== '') {
        $detailUser = Db::findUserByEmail($detailEmail);
        if (!$detailUser) {
            render_error_page(404, 'Nie znaleziono użytkownika', 'Brak konta o podanym e-mailu.', '/uzytkownicy', 'Wróć do listy');
        }
        $pc = $pipelineCountsFor($detailEmail);
        $detailUser['role_label'] = Roles::normalize($detailUser['role'] ?? null);
        $detailUser['deals_total'] = $pc['total'];
        $detailUser['pipeline_counts'] = $pc['pipelines'];
        $detailUser['unread'] = (int) ($unreadByUser[$detailEmail] ?? 0);
        $detailUser['audit_events'] = (int) ($auditByUser[$detailEmail]['events'] ?? 0);
        $detailUser['audit_last'] = $auditByUser[$detailEmail]['last_at'] ?? null;

        render('uzytkownicy', [
            'user' => $user,
            'nav' => 'users',
            'rows' => [],
            'q' => $q,
            'roleFilter' => $roleFilter,
            'detail' => $detailUser,
            'detailDeals' => Db::listDealsByPartner($detailEmail, 50),
            'detailAudit' => Db::listAuditForUser($detailEmail, 40),
            'orphans' => [],
            'orphanCounts' => [],
            'flashOk' => $flashOk,
            'flashErr' => $flashErr,
            'createEmail' => '',
        ]);
        exit;
    }

    $rows = [];
    foreach (Db::listUsers() as $uRow) {
        $uEmail = strtolower(trim((string) ($uRow['email'] ?? '')));
        if ($uEmail === '') {
            continue;
        }
        $roleLabel = Roles::normalize($uRow['role'] ?? null);
        if ($roleFilter !== '' && $roleLabel !== $roleFilter) {
            continue;
        }
        if ($q !== '') {
            $hay = strtolower(($uRow['display_name'] ?? '') . ' ' . $uEmail . ' ' . ($uRow['login'] ?? ''));
            if (!str_contains($hay, strtolower($q))) {
                continue;
            }
        }
        $pc = $pipelineCountsFor($uEmail);
        $rows[] = array_merge($uRow, [
            'role_label' => $roleLabel,
            'deals_total' => $pc['total'],
            'pipeline_counts' => $pc['pipelines'],
            'unread' => (int) ($unreadByUser[$uEmail] ?? 0),
            'audit_events' => (int) ($auditByUser[$uEmail]['events'] ?? 0),
            'audit_last' => $auditByUser[$uEmail]['last_at'] ?? null,
        ]);
    }

    $orphanEmails = Db::listPartnerEmailsWithoutAccount();
    $orphanCounts = [];
    foreach ($orphanEmails as $oEmail) {
        $sum = 0;
        foreach ($dealByPartner[$oEmail] ?? [] as $c) {
            $sum += (int) $c;
        }
        $orphanCounts[$oEmail] = $sum;
    }

    render('uzytkownicy', [
        'user' => $user,
        'nav' => 'users',
        'rows' => $rows,
        'q' => $q,
        'roleFilter' => $roleFilter,
        'detail' => null,
        'detailDeals' => [],
        'detailAudit' => [],
        'orphans' => $orphanEmails,
        'orphanCounts' => $orphanCounts,
        'flashOk' => $flashOk,
        'flashErr' => $flashErr,
        'createEmail' => $createEmail,
    ]);
    exit;
}

if ($path === '/export') {
    render('export', [
        'user' => $user,
        'nav' => 'export',
        'deals' => Db::listDealsForUser($email, $seeAll, null, null, $includeUnassigned),
    ]);
    exit;
}

if ($path === '/analytics') {
    $periodParam = (string) ($_GET['period'] ?? '30');
    $program = (string) ($_GET['program'] ?? 'all');
    if ($program !== 'all' && !Pipelines::exists($program)) {
        $program = 'all';
    }
    $payload = Analytics::build($email, $seeAll, $periodParam, $program, $includeUnassigned);
    $payload['compare'] = Analytics::compare($email, $seeAll, $periodParam, $program, $includeUnassigned);
    $ym = SalesGoals::yearMonth();
    $goal = SalesGoals::get($email, $ym);
    $progress = SalesGoals::progressForUser($email, $ym);
    $payload['goal'] = $goal;
    $payload['goalProgress'] = $progress;
    $payload['goalMonth'] = $ym;
    if ($seeAll) {
        $days = $periodParam === 'all' ? 0 : max(1, (int) $periodParam ?: 30);
        $payload['ranking'] = SalesGoals::ranking($days);
    } else {
        $payload['ranking'] = [];
    }
    render('analytics', array_merge(
        ['user' => $user, 'nav' => 'analytics'],
        $payload
    ));
    exit;
}

if ($path === '/biuro' || $path === '/admin/deale' || $path === '/api/biuro') {
    if (!Roles::canSeeAllDeals($user['role'] ?? null, $email)) {
        render_error_page(403, 'Brak dostępu', 'Przydział programów jest dla koordynatora i administratora.', '/', 'Pulpit');
    }
    $flashOk = null;
    $flashErr = null;
    if ($method === 'POST') {
        $body = body_json() ?: $_POST;
        Csrf::requireValid($body);
        $action = (string) ($body['action'] ?? 'save');
        try {
            if ($action === 'unassign') {
                $dealId = (int) ($body['deal_id'] ?? 0);
                if ($dealId <= 0 || !Db::getDeal($dealId)) {
                    throw new RuntimeException('Nie znaleziono leada');
                }
                Db::assignDealPartner($dealId, '');
                Db::addAudit($email, 'lead_unassign', $dealId, 'partner_email', null, '');
                $flashOk = 'Odpięto partnera od leada #' . $dealId;
            } elseif ($action === 'assign' || $action === 'take' || $action === 'round_robin') {
                if (!$includeUnassigned && $action !== 'take') {
                    // koordynator może take/assign assigned only via take on self; assign to others needs admin for unassigned
                }
                $ids = [];
                if (!empty($body['deal_ids']) && is_array($body['deal_ids'])) {
                    $ids = array_values(array_filter(array_map('intval', $body['deal_ids']), static fn ($n) => $n > 0));
                }
                $single = (int) ($body['deal_id'] ?? 0);
                if ($single > 0) {
                    $ids[] = $single;
                }
                $ids = array_values(array_unique($ids));
                if ($ids === []) {
                    throw new RuntimeException('Zaznacz co najmniej jeden lead');
                }
                $target = '';
                if ($action === 'take') {
                    $target = strtolower($email);
                } elseif ($action === 'round_robin') {
                    if (!$includeUnassigned) {
                        throw new RuntimeException('Round-robin tylko dla administratora');
                    }
                    $target = ''; // per-lead
                } else {
                    $target = Security::sanitizeEmail((string) ($body['assign_email'] ?? ''));
                    if ($target === '' || !Db::findUserByEmail($target)) {
                        throw new RuntimeException('Wybierz aktywnego handlowca');
                    }
                }
                $n = 0;
                foreach ($ids as $did) {
                    if (!Db::getDeal($did)) {
                        continue;
                    }
                    $partner = $action === 'round_robin' ? LocalCrm::nextRoundRobinPartner() : $target;
                    LocalCrm::assignPartner($did, $partner);
                    Db::addAudit($email, 'lead_assign', $did, 'partner_email', null, $partner);
                    $n++;
                }
                $flashOk = 'Przypisano ' . $n . ' lead(ów)';
            } else {
                $dealId = (int) ($body['deal_id'] ?? 0);
                if ($dealId <= 0 || !Db::getDeal($dealId)) {
                    throw new RuntimeException('Nie znaleziono leada');
                }
                if ($action === 'save') {
                    $stageId = trim((string) ($body['stage_id'] ?? ''));
                    $note = trim(strip_tags((string) ($body['admin_note'] ?? '')));
                    if ($stageId !== '') {
                        $dealRow = Db::getDeal($dealId);
                        $slug = Pipelines::slugForTitle((string) ($dealRow['title'] ?? ''));
                        if (!StageLabels::isAllowedStage($stageId, $slug)) {
                            throw new RuntimeException('Nieprawidłowy etap (stage_id)');
                        }
                        LocalCrm::setStage($dealId, $stageId);
                        Db::addAudit($email, 'admin_stage', $dealId, 'STAGE_ID', null, $stageId);
                    }
                    LocalCrm::setAdminNote($dealId, $note);
                    Db::addAudit($email, 'admin_note', $dealId, 'UF_CRM_1738748190', null, mb_substr($note, 0, 500));
                    $flashOk = 'Zapisano lead #' . $dealId;
                }
            }
        } catch (Throwable $e) {
            $flashErr = $e->getMessage();
        }
        // React wysyła Accept: application/json — odpowiedz JSON zamiast HTML
        if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
            if ($flashErr) {
                http_response_code(400);
                json_response(['ok' => false, 'error' => $flashErr]);
            } else {
                json_response(['ok' => true, 'message' => $flashOk ?? 'OK']);
            }
            exit;
        }
    }
    $q = trim((string) ($_GET['q'] ?? $_POST['q'] ?? ''));
    $stageFilter = trim((string) ($_GET['stage'] ?? $_POST['stage_filter'] ?? ''));
    $partnerFilter = trim((string) ($_GET['partner'] ?? $_POST['partner'] ?? ''));
    if (!in_array($partnerFilter, ['', 'none', 'assigned'], true)) {
        $partnerFilter = '';
    }
    if (!$includeUnassigned) {
        $partnerFilter = 'assigned';
    }
    $page = max(1, (int) ($_GET['page'] ?? $_POST['page'] ?? 1));
    $perPage = 40;
    $result = Db::listDealsAdmin($perPage, ($page - 1) * $perPage, $q, $stageFilter, $partnerFilter);
    $stageOptions = [];
    foreach (['C1:NEW', 'C1:PREPARATION', 'C1:PREPAYMENT_INVOICE', 'C1:EXECUTING', 'C1:FINAL_INVOICE', 'C1:WON', 'C1:LOSE', 'NEW', 'PREPARATION', 'EXECUTING', 'WON', 'LOSE'] as $s) {
        $stageOptions[] = $s;
    }
    // React API — odpowiedz JSON dla /api/biuro lub Accept: application/json
    if ($path === '/api/biuro' || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
        json_response([
            'ok' => true,
            'rows' => $result['rows'],
            'total' => $result['total'],
            'unassignedCount' => $includeUnassigned ? Db::countDealsWithoutPartner() : 0,
            'salesUsers' => Db::listActiveSalesUsers(),
            'page' => $page,
            'pages' => max(1, (int) ceil($result['total'] / $perPage)),
        ]);
        exit;
    }
    render('biuro', [
        'user' => $user,
        'nav' => 'biuro',
        'rows' => $result['rows'],
        'total' => $result['total'],
        'q' => $q,
        'stage' => $stageFilter,
        'partner' => $includeUnassigned ? $partnerFilter : '',
        'unassignedCount' => $includeUnassigned ? Db::countDealsWithoutPartner() : 0,
        'canSeeUnassigned' => $includeUnassigned,
        'salesUsers' => Db::listActiveSalesUsers(),
        'page' => $page,
        'perPage' => $perPage,
        'flashOk' => $flashOk,
        'flashErr' => $flashErr,
        'stageOptions' => $stageOptions,
    ]);
    exit;
}

if ($path === '/cele') {
    if (!Roles::isAdmin($user['role'] ?? null, $email)) {
        render_error_page(403, 'Brak dostępu', 'Cele sprzedaży ustawia tylko administrator.', '/', 'Pulpit');
    }
    $ym = SalesGoals::yearMonth((string) ($_GET['ym'] ?? $_POST['ym'] ?? ''));
    $flashOk = null;
    $flashErr = null;
    if ($method === 'POST') {
        Csrf::requireValid($_POST);
        try {
            $targetEmail = Security::sanitizeEmail((string) ($_POST['user_email'] ?? ''));
            if ($targetEmail === '' || !Db::findUserByEmail($targetEmail)) {
                throw new RuntimeException('Wybierz użytkownika');
            }
            SalesGoals::upsert(
                $targetEmail,
                $ym,
                (int) ($_POST['target_leads'] ?? 0),
                (int) ($_POST['target_won'] ?? 0)
            );
            $flashOk = 'Zapisano cel dla ' . $targetEmail;
        } catch (Throwable $e) {
            $flashErr = $e->getMessage();
        }
    }
    render('cele', [
        'user' => $user,
        'nav' => 'cele',
        'ym' => $ym,
        'goals' => SalesGoals::listForMonth($ym),
        'salesUsers' => Db::listActiveSalesUsers(),
        'flashOk' => $flashOk,
        'flashErr' => $flashErr,
    ]);
    exit;
}

if ($path === '/import') {
    if (!Roles::canSeeAllDeals($user['role'] ?? null, $email)) {
        render_error_page(403, 'Brak dostępu', 'Import CSV jest dla biura / admina.', '/', 'Pulpit');
    }
    $result = null;
    $flashErr = null;
    if ($method === 'POST') {
        Csrf::requireValid($_POST);
        $commit = (string) ($_POST['mode'] ?? '') === 'commit';
        $csv = (string) ($_POST['csv'] ?? '');
        if ($csv === '' && !empty($_FILES['file']['tmp_name'])) {
            // Walidacja pliku CSV przed wczytaniem
            $csvUploadCheck = InputValidator::upload($_FILES['file'], [
                'maxBytes'    => 5 * 1024 * 1024,
                'allowedMime' => ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'],
                'allowedExt'  => ['csv', 'txt'],
            ]);
            if (!$csvUploadCheck['ok']) {
                $flashErr = $csvUploadCheck['error'];
            } else {
                $csv = (string) file_get_contents((string) $_FILES['file']['tmp_name']);
            }
        }
        try {
            $result = CsvImport::import($csv, $email, $commit);
        } catch (Throwable $e) {
            $flashErr = $e->getMessage();
        }
    }
    render('import', [
        'user' => $user,
        'nav' => 'import',
        'result' => $result,
        'flashErr' => $flashErr,
    ]);
    exit;
}

if ($path === '/szablony') {
    if (!Roles::canSeeAllDeals($user['role'] ?? null, $email)) {
        render_error_page(403, 'Brak dostępu', 'Szablony odpowiedzi ustawia biuro / admin.', '/', 'Pulpit');
    }
    $flashOk = null;
    $flashErr = null;
    if ($method === 'POST') {
        Csrf::requireValid($_POST);
        $action = (string) ($_POST['action'] ?? '');
        try {
            if ($action === 'create') {
                ReplyTemplates::create((string) ($_POST['title'] ?? ''), (string) ($_POST['body'] ?? ''), $email);
                $flashOk = 'Dodano szablon';
            } elseif ($action === 'delete') {
                ReplyTemplates::delete((int) ($_POST['id'] ?? 0));
                $flashOk = 'Usunięto szablon';
            }
        } catch (Throwable $e) {
            $flashErr = $e->getMessage();
        }
    }
    render('szablony', [
        'user' => $user,
        'nav' => 'szablony',
        'templates' => ReplyTemplates::all(),
        'flashOk' => $flashOk,
        'flashErr' => $flashErr,
    ]);
    exit;
}

if ($path === '/montaze') {
    if (!Roles::canSeeAllDeals($user['role'] ?? null, $email)) {
        render_error_page(403, 'Brak dostępu', 'Harmonogram montaży jest dla koordynatora i administratora.', '/', 'Pulpit');
    }
    $flashOk = null;
    $flashErr = null;
    if ($method === 'POST') {
        Csrf::requireValid($_POST);
        $action = (string) ($_POST['action'] ?? '');
        try {
            if ($action === 'create') {
                $linkDealId = (int) ($_POST['deal_id'] ?? 0);
                if ($linkDealId > 0 && !Db::getDeal($linkDealId)) {
                    throw new RuntimeException('Lead #' . $linkDealId . ' nie istnieje');
                }
                $id = InstallJobs::create([
                    'deal_id' => $linkDealId > 0 ? $linkDealId : null,
                    'title' => (string) ($_POST['title'] ?? ''),
                    'scheduled_at' => (string) ($_POST['scheduled_at'] ?? ''),
                    'status' => (string) ($_POST['status'] ?? 'planned'),
                    'crew' => (string) ($_POST['crew'] ?? ''),
                    'address' => (string) ($_POST['address'] ?? ''),
                    'notes' => (string) ($_POST['notes'] ?? ''),
                    'created_by' => $email,
                ]);
                Db::addAudit($email, 'install_create', $id, 'montaze', null, (string) ($_POST['title'] ?? ''));
                $flashOk = 'Dodano zlecenie #' . $id;
            } elseif ($action === 'update') {
                $id = (int) ($_POST['id'] ?? 0);
                $linkDealId = (int) ($_POST['deal_id'] ?? 0);
                if ($linkDealId > 0 && !Db::getDeal($linkDealId)) {
                    throw new RuntimeException('Lead #' . $linkDealId . ' nie istnieje');
                }
                InstallJobs::update($id, [
                    'deal_id' => $linkDealId > 0 ? $linkDealId : null,
                    'title' => (string) ($_POST['title'] ?? ''),
                    'scheduled_at' => (string) ($_POST['scheduled_at'] ?? ''),
                    'status' => (string) ($_POST['status'] ?? 'planned'),
                    'crew' => (string) ($_POST['crew'] ?? ''),
                    'address' => (string) ($_POST['address'] ?? ''),
                    'notes' => (string) ($_POST['notes'] ?? ''),
                ]);
                Db::addAudit($email, 'install_update', $id, 'montaze', null, (string) ($_POST['status'] ?? ''));
                $flashOk = 'Zapisano zlecenie #' . $id;
            } elseif ($action === 'delete') {
                $id = (int) ($_POST['id'] ?? 0);
                Db::deleteInstallJob($id);
                Db::addAudit($email, 'install_delete', $id, 'montaze', null, null);
                $flashOk = 'Usunięto zlecenie #' . $id;
            }
        } catch (Throwable $e) {
            $flashErr = $e->getMessage();
        }
    }
    $from = trim((string) ($_GET['from'] ?? date('Y-m-d')));
    $to = trim((string) ($_GET['to'] ?? date('Y-m-d', strtotime('+21 days'))));
    $statusFilter = trim((string) ($_GET['status'] ?? ''));
    $jobs = InstallJobs::listRange($from . ' 00:00:00', $to . ' 23:59:59', $statusFilter);
    $editId = (int) ($_GET['edit'] ?? 0);
    $edit = $editId > 0 ? Db::getInstallJob($editId) : null;
    render('montaze', [
        'user' => $user,
        'nav' => 'montaze',
        'jobs' => $jobs,
        'from' => $from,
        'to' => $to,
        'status' => $statusFilter,
        'flashOk' => $flashOk,
        'flashErr' => $flashErr,
        'edit' => $edit,
    ]);
    exit;
}

if ($path === '/prowizje') {
    if (!Roles::canSeeAllDeals($user['role'] ?? null, $email)) {
        render_error_page(403, 'Brak dostępu', 'Prowizje kWp są dla koordynatora i administratora.', '/', 'Pulpit');
    }
    $rows = PvCommission::reportRows($email, true, $includeUnassigned);
    $rate = PvCommission::ratePerKwp();
    $totalAmount = 0.0;
    $totalKwp = 0.0;
    foreach ($rows as $r) {
        $totalAmount += (float) $r['amount'];
        $totalKwp += (float) $r['kwp'];
    }
    render('prowizje', [
        'user' => $user,
        'nav' => 'prowizje',
        'rows' => $rows,
        'rate' => $rate,
        'totalAmount' => $totalAmount,
        'totalKwp' => $totalKwp,
    ]);
    exit;
}

if ($path === '/programy') {
    $programs = [];
    if (Config::standalone()) {
        foreach (Pipelines::all() as $p) {
            if (empty($p['canCreate'])) {
                continue;
            }
            $programs[] = [
                'slug' => $p['slug'],
                'label' => $p['label'],
                'formId' => 'local',
                'shortLabel' => $p['shortLabel'] ?? $p['label'],
            ];
        }
    } else {
        foreach (BitrixForms::all() as $f) {
            $p = Pipelines::get($f['slug']);
            $programs[] = array_merge($f, [
                'label' => $p['label'],
                'shortLabel' => $p['shortLabel'] ?? $p['label'],
            ]);
        }
    }
    render('programy', [
        'user' => $user,
        'nav' => 'programy',
        'programs' => $programs,
    ]);
    exit;
}

if (preg_match('#^/programy/([a-z0-9\-]+)/embed$#', $path, $m)) {
    redirect('/f/' . $m[1] . '?embed=1');
}

if (preg_match('#^/programy/([a-z0-9\-]+)$#', $path, $m)) {
    $slug = $m[1];
    if (!Pipelines::exists($slug)) {
        redirect('/programy');
    }
    $pipeline = Pipelines::get($slug);
    $form = BitrixForms::get($slug) ?? ['slug' => $slug];
    $flashOk = null;
    $flashErr = null;
    $fieldErrors = [];
    $formSchema = ProgramForms::get($slug);
    if ($method === 'POST' && Config::standalone()) {
        Csrf::requireValid($_POST);
        try {
            if (empty($pipeline['canCreate'])) {
                throw new RuntimeException('Ten program nie pozwala na tworzenie');
            }
            if (!$formSchema) {
                throw new RuntimeException('Brak schematu formularza');
            }
            $parsed = ProgramForms::collectFromPost($_POST, $formSchema, $user);
            $fieldErrors = $parsed['fieldErrors'] ?? [];
            if ($parsed['errors'] !== []) {
                $flashErr = 'Popraw zaznaczone pola (' . count($parsed['errors']) . ').';
            } else {
                $dups = LocalCrm::findDuplicates($parsed['client_phone'], $parsed['client_email']);
                if ($dups !== [] && (string) ($_POST['force_duplicate'] ?? '') !== '1') {
                    $flashErr = 'Możliwy duplikat: '
                        . implode(', ', array_map(static fn ($d) => '#' . $d['deal_id'] . ' (' . $d['match'] . ')', $dups))
                        . '. Zaznacz potwierdzenie poniżej, aby utworzyć mimo to.';
                    $fieldErrors['_duplicate'] = 'confirm';
                } else {
                    $partner = LocalCrm::partnerForProgramCreate($slug, $email);
                    $createInput = [
                        'pipeline' => $slug,
                        'partner_email' => $partner,
                        'client_name' => $parsed['client_name'],
                        'client_email' => $parsed['client_email'],
                        'client_phone' => $parsed['client_phone'],
                        'fields' => $parsed['fields'],
                    ];
                    if ($partner === '') {
                        $createInput['allow_unassigned'] = true;
                    }
                    $created = LocalCrm::createDeal($createInput);
                    Db::addAudit($email, 'deal_create', $created['id'], 'programy', null, $parsed['client_name']);
                    redirect('/deals/' . $slug . '?deal=' . $created['id'] . '&created=1');
                }
            }
        } catch (Throwable $e) {
            $flashErr = $e->getMessage();
        }
    }
    render('programy_form', [
        'user' => $user,
        'nav' => 'programy',
        'form' => $form,
        'formSchema' => $formSchema,
        'pipeline' => $pipeline,
        'standalone' => Config::standalone(),
        'flashOk' => $flashOk,
        'flashErr' => $flashErr,
        'fieldErrors' => $fieldErrors,
    ]);
    exit;
}

if ($path === '/powiadomienia') {
    redirect('/notifications');
}
if ($path === '/notifications') {
    render('notifications', [
        'user' => $user,
        'nav' => 'notifications',
    ]);
    exit;
}

if ($path === '/profil') {
    $msg = null;
    $err = null;
    $totpSetup = null;
    $backupCodes = null;
    $dbUser = Db::findUserByEmail($email);
    if ($method === 'POST') {
        Csrf::requireValid();
        $action = (string) ($_POST['action'] ?? '');
        $dbUser = Db::findUserByEmail($email);
        if ($action === 'profile' && $dbUser) {
            Db::upsertUser([
                'email' => $email,
                'display_name' => trim((string) ($_POST['display_name'] ?? '')),
            ]);
            $user = Db::findUserByEmail($email) ?: $user;
            $msg = 'Zapisano profil.';
        }
        if ($action === 'password' && $dbUser) {
            $current = (string) ($_POST['current'] ?? '');
            $next = (string) ($_POST['next'] ?? '');
            $forceMode = (int) ($dbUser['must_change_password'] ?? 0) === 1;
            if (!$forceMode && !Password::verify($current, $dbUser['password_hash'] ?? null)) {
                $err = 'Błędne obecne hasło.';
            } else {
                $policyErr = Security::assertValidPassword($next);
                if ($policyErr !== null) {
                    $err = $policyErr;
                } else {
                    Db::setUserPassword($email, $next, false);
                    $user = Db::findUserByEmail($email) ?: $user;
                    Auth::setCookie(Auth::createToken($user));
                    Csrf::rotate();
                    $msg = 'Hasło zmienione.';
                    if ($forceMode) {
                        redirect('/');
                    }
                }
            }
        }
        if (Config::twoFactorSuspended() && str_starts_with($action, 'totp_')) {
            redirect('/profil');
        }
        if ($action === 'totp_start' && $dbUser && (int) ($dbUser['must_change_password'] ?? 0) !== 1) {
            $secret = Totp::generateSecret();
            Db::setTotpPending($email, $secret);
            $totpSetup = [
                'secret' => $secret,
                'uri' => Totp::provisioningUri($secret, $email),
            ];
            $msg = 'Dodaj konto w Authenticatorze, potem wpisz kod poniżej.';
        }
        if ($action === 'totp_confirm' && $dbUser) {
            $secret = (string) ($dbUser['totp_secret'] ?? '');
            $code = (string) ($_POST['code'] ?? '');
            if ($secret === '' || !Totp::verify($secret, $code)) {
                $err = 'Nieprawidłowy kod - spróbuj ponownie lub zacznij setup od nowa.';
                if ($secret !== '' && (int) ($dbUser['totp_enabled'] ?? 0) !== 1) {
                    $totpSetup = [
                        'secret' => $secret,
                        'uri' => Totp::provisioningUri($secret, $email),
                    ];
                }
            } else {
                $backupCodes = Totp::generateBackupCodes(8);
                Db::enableTotp($email, $secret, $backupCodes);
                Db::addAudit($email, 'totp_enabled', null, null, null, 'self');
                $msg = '2FA włączone. Zapisz kody zapasowe w bezpiecznym miejscu.';
            }
        }
        if ($action === 'totp_disable' && $dbUser) {
            $code = (string) ($_POST['code'] ?? '');
            $password = (string) ($_POST['password'] ?? '');
            $pwdOk = Password::verify($password, $dbUser['password_hash'] ?? null);
            $codeOk = Db::verifyUserTotp($email, $code);
            if (!$pwdOk || !$codeOk) {
                $err = 'Aby wyłączyć 2FA, podaj hasło i aktualny kod z aplikacji.';
            } else {
                Db::disableTotp($email);
                $user = Db::findUserByEmail($email) ?: $user;
                Auth::setCookie(Auth::createToken($user));
                Csrf::rotate();
                Db::addAudit($email, 'totp_disabled', null, null, null, 'self');
                $msg = '2FA wyłączone.';
            }
        }
    }
    $dbUser = Db::findUserByEmail($email) ?: $user;
    render('profil', [
        'user' => $user,
        'dbUser' => $dbUser,
        'nav' => 'profil',
        'msg' => $msg,
        'err' => $err,
        'totpSetup' => $totpSetup,
        'backupCodes' => $backupCodes,
        'forcePassword' => (int) ($dbUser['must_change_password'] ?? 0) === 1
            || (string) ($_GET['force'] ?? '') === '1',
    ]);
    exit;
}

if ($path === '/szybki-start') {
    render('szybki_start', [
        'user' => $user,
        'nav' => 'szybki-start',
    ]);
    exit;
}

if ($path === '/raport') {
    $msg = null;
    $err = null;
    if ($method === 'POST') {
        Csrf::requireValid();
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'add') {
            $clientName = trim((string) ($_POST['client_name'] ?? ''));
            if ($clientName === '') {
                $err = 'Podaj nazwę klienta.';
            } else {
                Db::insertActivity([
                    'user_email' => $email,
                    'client_name' => $clientName,
                    'city' => trim((string) ($_POST['city'] ?? '')),
                    'nip' => trim((string) ($_POST['nip'] ?? '')),
                    'phone' => trim((string) ($_POST['phone'] ?? '')),
                    'email' => trim((string) ($_POST['email'] ?? '')),
                    'start_date' => trim((string) ($_POST['start_date'] ?? '')) ?: null,
                    'first_contact_flag' => !empty($_POST['first_contact_flag']),
                    'meeting_flag' => !empty($_POST['meeting_flag']),
                    'offer_flag' => !empty($_POST['offer_flag']),
                    'employee_display_name' => (string) ($user['display_name'] ?? $user['name'] ?? ''),
                ]);
                redirect('/raport');
            }
        }
        if ($action === 'delete') {
            Db::deleteActivity((int) ($_POST['id'] ?? 0), $email, $seeAll);
            redirect('/raport');
        }
    }
    render('raport', [
        'user' => $user,
        'nav' => 'raport',
        'rows' => Db::listActivities($email, $seeAll),
        'msg' => $msg,
        'err' => $err,
    ]);
    exit;
}

$simple = [
    '/dysk' => ['drive', 'Dysk', 'dysk', 'dysk'],
    '/wiedza' => ['drive', 'Baza wiedzy', 'wiedza', 'wiedza'],
    '/umowy' => ['drive', 'Umowy', 'umowy', 'umowy'],
    '/kalkulator' => ['simple', 'Kalkulator', null, 'kalkulator'],
];

if ($path === '/poczta') {
    redirect('/notifications');
}

if (isset($simple[$path])) {
    [$tpl, $pageTitle, $driveCat, $navKey] = $simple[$path];
    $err = null;
    if ($tpl === 'drive' && $method === 'POST') {
        Csrf::requireValid();
        $canEdit = Roles::canManageDriveLinks($user['role'] ?? null, $email);
        $action = (string) ($_POST['action'] ?? '');
        if (!$canEdit) {
            http_response_code(403);
            echo 'Brak dostępu';
            exit;
        }
        if ($action === 'add') {
            $url = trim((string) ($_POST['url'] ?? ''));
            if ($url === '' || !preg_match('#^https://#i', $url)) {
                $err = 'Podaj poprawny URL https://';
            } else {
                Db::insertDriveLink([
                    'title' => trim((string) ($_POST['title'] ?? 'Bez nazwy')),
                    'url' => $url,
                    'category' => (string) $driveCat,
                    'program' => trim((string) ($_POST['program'] ?? '')) ?: null,
                    'description' => trim((string) ($_POST['description'] ?? '')) ?: null,
                    'created_by' => $email,
                ]);
                redirect($path);
            }
        }
        if ($action === 'delete') {
            Db::deleteDriveLink((int) ($_POST['id'] ?? 0));
            redirect($path);
        }
    }
    $links = $driveCat ? Db::listDriveLinks($driveCat) : [];
    if ($navKey === 'kalkulator') {
        $links = Db::listDriveLinks('kalkulator');
    }
    render($tpl, [
        'user' => $user,
        'nav' => $navKey,
        'title' => $pageTitle,
        'links' => $links,
        'calculatorUrl' => Config::calculatorDriveUrl(),
        'page' => $navKey,
        'driveCat' => $driveCat,
        'canEdit' => Roles::canManageDriveLinks($user['role'] ?? null, $email),
        'msg' => null,
        'err' => $err,
    ]);
    exit;
}

http_response_code(404);
render_error_page(404, 'Nie znaleziono strony', 'Ten adres nie istnieje w CzapskiCRM. Sprawdź link lub wróć do pulpitu.', '/', 'Wróć do pulpitu');

function accessible_deal(int $dealId, array $user): ?array
{
    $deal = Db::getDeal($dealId);
    if (!$deal) {
        return null;
    }
    if (!Roles::canViewDeal($user['role'] ?? null, $user['email'] ?? null, $deal['partner_email'] ?? null)) {
        return null;
    }
    return $deal;
}

/** Cron: tylko nagłówek X-Cron-Secret (bez ?secret= w URL / logach). */
function require_cron_auth(): void
{
    $secret = Config::cronSecret();
    $got = (string) ($_SERVER['HTTP_X_CRON_SECRET'] ?? '');
    if ($secret === '' || strlen($secret) < 16 || !hash_equals($secret, $got)) {
        json_response(['ok' => false, 'error' => 'unauthorized'], 401);
    }
}

function handle_api(string $path, string $method): never
{
    // Public endpoints (limited)
    if ($path === '/api/csrf' && $method === 'GET') {
        json_response(['ok' => true, 'csrf' => Csrf::token()]);
    }

    if ($path === '/api/public/forms' && $method === 'GET') {
        PublicLeadCapture::sendCors();
        $rl = RateLimit::hit('public-forms:' . Security::clientIp(), 60, 60, 60);
        if (!$rl['ok']) {
            RateLimit::reject($rl, true, 'public-forms');
        }
        json_response(['ok' => true] + PublicLeadCapture::publicConfig());
    }

    if ($path === '/api/public/leads' && $method === 'OPTIONS') {
        PublicLeadCapture::sendCors();
        http_response_code(204);
        exit;
    }

    if ($path === '/api/public/leads' && $method === 'POST') {
        PublicLeadCapture::sendCors();
        $origin = rtrim(trim((string) ($_SERVER['HTTP_ORIGIN'] ?? '')), '/');
        if ($origin !== '' && !PublicLeadCapture::originAllowed($origin)) {
            json_response(['ok' => false, 'error' => 'origin_denied'], 403);
        }
        PublicLeadCapture::enforceIpRateLimit();
        $body = body_json() ?: $_POST;
        $result = PublicLeadCapture::create(is_array($body) ? $body : []);
        json_response($result, !empty($result['ok']) ? 200 : 400);
    }

    if ($path === '/api/system/health') {
        $securityOk = class_exists(Security::class, false);
        $payload = [
            'ok' => $securityOk,
            'engine' => 'php',
            'time' => date('c'),
            'security' => $securityOk ? 'ok' : 'missing',
        ];
        if (!Config::isProduction() || Config::get('CRM_DEBUG') === '1') {
            $payload['php'] = PHP_VERSION;
            $payload['sqlite'] = is_file(Config::dataDir() . '/crm.sqlite');
        }
        json_response($payload, $securityOk ? 200 : 503);
    }

    if ($path === '/api/cron/sync') {
        require_cron_auth();
        $rl = RateLimit::hit('cron:sync:' . Security::clientIp(), 30, 3600, 3600);
        if (!$rl['ok']) {
            RateLimit::reject($rl, true, 'cron:sync');
        }
        try {
            $sync = Sync::run(false);
            $backup = Backup::run(false);
            json_response(['ok' => !empty($sync['ok']), 'sync' => $sync, 'backup' => $backup]);
        } catch (Throwable $e) {
            crm_log_exception($e, 'cron:sync');
            json_response(['ok' => false, 'error' => Security::publicError('Sync cron failed', $e)], 500);
        }
    }

    if ($path === '/api/cron/backup') {
        require_cron_auth();
        $rl = RateLimit::hit('cron:backup:' . Security::clientIp(), 10, 3600, 3600);
        if (!$rl['ok']) {
            RateLimit::reject($rl, true, 'cron:backup');
        }
        json_response(Backup::run(!empty($_GET['force'])));
    }

    if ($path === '/api/cron/sla') {
        require_cron_auth();
        json_response(SlaReminders::run());
    }

    if ($path === '/api/cron/backup-test') {
        require_cron_auth();
        $rl = RateLimit::hit('cron:backup-test:' . Security::clientIp(), 4, 3600, 3600);
        if (!$rl['ok']) {
            RateLimit::reject($rl, true, 'cron:backup-test');
        }
        // Automatyczny test backup-restore:
        // 1. Znajdź najnowszy plik backupu
        // 2. Wykonaj testRestore() (HMAC + odszyfruj + waliduj SQLite header)
        // 3. Zapisz wynik do SecurityLog
        $files = Backup::listFiles();
        if (empty($files)) {
            SecurityLog::event('backup_failure', 'Cron backup-test: brak plików backupu do przetestowania', 'cron');
            json_response(['ok' => false, 'error' => 'Brak plików backupu']);
        }
        $latest = $files[0]; // posortowane malejąco po dacie
        $result = Backup::testRestore((string) ($latest['file'] ?? ''));
        $passed = !empty($result['ok']);
        if ($passed) {
            SecurityLog::event(
                'backup_test_ok',
                sprintf('Cron backup-test: OK — %s (%s)', $latest['file'] ?? '-', $latest['size_human'] ?? '-'),
                'cron',
                null,
                ['file' => $latest['file'] ?? '', 'encrypted' => $latest['encrypted'] ?? false]
            );
        } else {
            $errMsg = (string) ($result['error'] ?? 'nieznany błąd');
            SecurityLog::backupFailure('Cron backup-test NIEUDANY: ' . $errMsg . ' | plik: ' . ($latest['file'] ?? '-'));
        }
        json_response(['ok' => $passed, 'file' => $latest['file'] ?? null, 'result' => $result]);
    }

    if ($path === '/api/cron/seed-program-demo') {
        require_cron_auth();
        $rl = RateLimit::hit('cron:seed-program:' . Security::clientIp(), 6, 3600, 3600);
        if (!$rl['ok']) {
            RateLimit::reject($rl, true, 'cron:seed-program');
        }
        try {
            $result = \Crm\ProgramInboxSeed::run((string) ($_GET['by'] ?? 'office@example.com'));
            json_response($result);
        } catch (\Throwable $e) {
            crm_log_exception($e, 'cron:seed-program');
            json_response(['ok' => false, 'error' => Security::publicError('Seed failed', $e)], 500);
        }
    }

    if ($path === '/api/cron/retention') {
        require_cron_auth();
        $rl = RateLimit::hit('cron:retention:' . Security::clientIp(), 4, 3600, 3600);
        if (!$rl['ok']) {
            RateLimit::reject($rl, true, 'cron:retention');
        }
        $dryRun = !empty($_GET['dry']);
        json_response(['ok' => true, 'dry_run' => $dryRun, ...\Crm\DealLifecycle::purgeByRetention($dryRun)]);
    }

    if ($path === '/api/cron/rodo-purge') {
        require_cron_auth();
        $rl = RateLimit::hit('cron:rodo-purge:' . Security::clientIp(), 4, 3600, 3600);
        if (!$rl['ok']) {
            RateLimit::reject($rl, true, 'cron:rodo-purge');
        }
        json_response(['ok' => true, ...\Crm\Rodo::purgeExpired()]);
    }

    if ($path === '/api/cron/audit-prune') {
        require_cron_auth();
        $rl = RateLimit::hit('cron:audit-prune:' . Security::clientIp(), 2, 3600, 3600);
        if (!$rl['ok']) {
            RateLimit::reject($rl, true, 'cron:audit-prune');
        }
        // Przed przycięciem zapisz kotwicę aktualnego końca łańcucha
        $anchor = \Crm\AuditAnchor::anchor();
        // Przytnij stare wpisy audytu (domyślnie > 365 dni, konfigurowalne)
        $keepDays = max(90, (int) (Config::get('AUDIT_KEEP_DAYS', '365')));
        $deleted  = \Crm\Db::pruneAuditEvents($keepDays);
        json_response(['ok' => true, 'deleted' => $deleted, 'keep_days' => $keepDays, 'anchor' => $anchor]);
    }

    if ($path === '/api/cron/audit-anchor') {
        require_cron_auth();
        $rl = RateLimit::hit('cron:audit-anchor:' . Security::clientIp(), 6, 3600, 3600);
        if (!$rl['ok']) {
            RateLimit::reject($rl, true, 'cron:audit-anchor');
        }
        // Zapisz kotwicę bieżącego stanu logu audytowego
        $anchor = \Crm\AuditAnchor::anchor();
        json_response(['ok' => $anchor['ok'], 'anchor' => $anchor]);
    }

    if ($path === '/api/setup/status' && $method === 'GET') {
        $count = (int) Db::pdo()->query('SELECT COUNT(*) FROM users')->fetchColumn();
        json_response([
            'ok' => true,
            'needs_setup' => $count === 0,
            'registration_open' => Config::publicRegisterEnabled(),
            'demo' => !Config::isProduction(),
        ]);
    }

    if ($path === '/api/register' && $method === 'POST') {
        if (!Config::publicRegisterEnabled()) {
            json_response(['ok' => false, 'error' => 'Rejestracja jest wyłączona.'], 403);
        }
        $body = body_json() ?: $_POST;
        Csrf::requireValid($body);
        $ip = Security::clientIp();
        $rl = RateLimit::hit('register:ip:' . $ip, 20, 3600, 3600);
        if (!$rl['ok']) {
            RateLimit::reject($rl, true, 'register');
        }
        $count = (int) Db::pdo()->query('SELECT COUNT(*) FROM users')->fetchColumn();
        $isFirst = $count === 0;
        $email = Security::sanitizeEmail((string) ($body['email'] ?? ''));
        $password = (string) ($body['password'] ?? '');
        $name = trim((string) ($body['name'] ?? ''));
        $name = preg_replace('/[\x00-\x1F\x7F]/', '', $name) ?? '';
        $name = mb_substr($name, 0, 120);
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            json_response(['ok' => false, 'error' => 'Podaj poprawny adres e-mail.'], 422);
        }
        if (strlen($password) < 8) {
            json_response(['ok' => false, 'error' => 'Hasło musi mieć co najmniej 8 znaków.'], 422);
        }
        if (Db::findUserByEmail($email)) {
            json_response(['ok' => false, 'error' => 'Ten e-mail jest już zajęty. Zaloguj się albo użyj innego adresu.'], 409);
        }
        if ($name === '') {
            $name = 'Administrator';
        }
        /* Demo / portfolio: każde konto = admin (lokalne testy bez ról). */
        $role = 'admin';
        Db::upsertUser([
            'email' => $email,
            'display_name' => $name,
            'role' => $role,
            'is_active' => 1,
        ]);
        Db::setUserPassword($email, $password, false);
        try {
            Rodo::acceptConsent($email);
        } catch (\Throwable) {
            /* best-effort — bramka RODO i tak przepuści po odświeżeniu */
        }
        $user = Db::findUserByEmail($email);
        if (!$user) {
            json_response(['ok' => false, 'error' => 'Nie udało się utworzyć konta.'], 500);
        }
        ServerLog::info('auth', $isFirst ? 'Pierwszy admin (demo register)' : 'Nowe konto admin (demo self-register)', null, $email, $ip);
        Auth::setCookie(Auth::rotateSession($user));
        $csrf = Csrf::rotate();
        $seeded = 0;
        if (!empty($body['seed_demo'])) {
            try {
                $seed = \Crm\ProgramInboxSeed::run($email);
                $seeded = is_array($seed['created'] ?? null) ? count($seed['created']) : (int) ($seed['count'] ?? 0);
            } catch (\Throwable $e) {
                ServerLog::warn('auth', 'Seed demo po rejestracji nieudany: ' . $e->getMessage(), null, $email, $ip);
            }
        }
        json_response([
            'ok' => true,
            'csrf' => $csrf,
            'seeded' => $seeded,
            'first_admin' => $isFirst,
            'user' => [
                'email' => $user['email'],
                'name' => $user['display_name'] ?? $name,
                'role' => $role,
            ],
        ]);
    }

    if ($path === '/api/login' && $method === 'POST') {
        $body = body_json() ?: $_POST;
        Csrf::requireValid($body);
        $ip = Security::clientIp();
        $email = Security::sanitizeEmail((string) ($body['email'] ?? ''));
        $rlIpPeek = RateLimit::peek('login:fail:ip:' . $ip, 40, 900);
        if (!$rlIpPeek['ok']) {
            RateLimit::reject($rlIpPeek, true, 'login:ip');
        }
        $failCount = 0;
        if ($email !== '') {
            $rlEmailPeek = RateLimit::peek('login:fail:email:' . $email, 8, 900);
            if (!$rlEmailPeek['ok']) {
                RateLimit::reject($rlEmailPeek, true, 'login:email');
            }
            $failCount = (int) ($rlEmailPeek['count'] ?? 0);
        }
        $apiEmailDelay = RateLimit::progressiveDelayUs($failCount);
        $user = Auth::login($email, (string) ($body['password'] ?? ''));
        if (!$user) {
            ServerLog::warn('auth', 'Nieudane logowanie (API)', ['email' => $email ?: '(empty)'], null, $ip);
            $rlIpFail = RateLimit::hit('login:fail:ip:' . $ip, 40, 900, 1200);
            if (!$rlIpFail['ok']) {
                RateLimit::reject($rlIpFail, true, 'login:ip');
            }
            if ($email !== '') {
                RateLimit::hit('login:fail:email:' . $email, 8, 900, 900);
            }
            usleep(max(250000, $apiEmailDelay));
            json_response(['ok' => false, 'error' => 'Nieprawidłowy e-mail lub hasło.'], 401);
        }
        if ($email !== '') {
            RateLimit::clear('login:fail:email:' . $email);
        }
        RateLimit::clear('login:fail:ip:' . $ip);
        if (!Config::twoFactorSuspended() && !\Crm\QaTestWindow::forUser($user) && (int) ($user['totp_enabled'] ?? 0) === 1 && trim((string) ($user['totp_secret'] ?? '')) !== '') {
            Auth::setPending2fa((string) $user['email']);
            ServerLog::info('auth', 'Logowanie API - oczekiwanie na 2FA', null, $email, $ip);
            json_response(['ok' => true, 'need_2fa' => true, 'redirect' => '/login/2fa']);
        }
        ServerLog::info('auth', 'Logowanie udane (API)', null, $email, $ip);
        Auth::setCookie(Auth::rotateSession($user));
        $csrf = Csrf::rotate();
        if ((int) ($user['must_change_password'] ?? 0) === 1) {
            json_response(['ok' => true, 'csrf' => $csrf, 'must_change_password' => true, 'redirect' => '/profil?force=1', 'user' => [
                'email' => $user['email'],
                'name' => $user['display_name'] ?? '',
                'role' => $user['role'] ?? 'handlowiec',
            ]]);
        }
        json_response(['ok' => true, 'csrf' => $csrf, 'user' => [
            'email' => $user['email'],
            'name' => $user['display_name'] ?? '',
            'role' => $user['role'] ?? 'handlowiec',
        ]]);
    }

    if ($path === '/api/login/2fa' && $method === 'POST') {
        if (Config::twoFactorSuspended()) {
            Auth::clearPending2fa();
            json_response(['ok' => false, 'error' => '2FA jest tymczasowo wyłączone. Zaloguj się ponownie hasłem.', 'redirect' => '/login'], 409);
        }
        $body = body_json() ?: $_POST;
        Csrf::requireValid($body);
        $ip = Security::clientIp();
        $pendingEmail = Auth::pending2faEmail();
        if (!$pendingEmail) {
            json_response(['ok' => false, 'error' => 'Sesja 2FA wygasła. Zaloguj się ponownie.', 'redirect' => '/login'], 401);
        }
        $rl = RateLimit::hit('login2fa:' . $ip, 20, 900, 1200);
        if (!$rl['ok']) {
            RateLimit::reject($rl, true, 'login:2fa');
        }
        $code = (string) ($body['code'] ?? '');
        $dbUser = Db::findUserByEmail($pendingEmail);
        $ok = false;
        if ($dbUser && (int) ($dbUser['totp_enabled'] ?? 0) === 1) {
            if (Db::verifyUserTotp($pendingEmail, $code)) {
                $ok = true;
            } else {
                $consumed = Totp::consumeBackupCode((string) ($dbUser['totp_backup_hashes'] ?? '[]'), $code);
                if (!empty($consumed['ok'])) {
                    Db::updateTotpBackupHashes($pendingEmail, (string) $consumed['remaining']);
                    $ok = true;
                }
            }
        }
        if (!$ok || !$dbUser) {
            usleep(250000);
            json_response(['ok' => false, 'error' => 'Nieprawidłowy kod.'], 401);
        }
        Auth::clearPending2fa();
        Auth::setCookie(Auth::rotateSession($dbUser)); // rotacja tokenu po 2FA
        ServerLog::info('auth', 'Logowanie 2FA OK (API)', null, $pendingEmail, $ip);
        $redirect = (int) ($dbUser['must_change_password'] ?? 0) === 1 ? '/profil?force=1' : '/';
        json_response(['ok' => true, 'csrf' => Csrf::rotate(), 'redirect' => $redirect, 'user' => [
            'email' => $dbUser['email'],
            'name' => $dbUser['display_name'] ?? '',
            'role' => $dbUser['role'] ?? 'handlowiec',
        ]]);
    }

    // Reautentykacja dla operacji wysokiego ryzyka (OWASP ASVS L2 req. 3.7.1)
    if ($path === '/api/reauth' && $method === 'POST') {
        $body = body_json() ?: $_POST;
        Csrf::requireValid($body);
        $reauthUser = Auth::requireUser();
        if (!$reauthUser) {
            json_response(['ok' => false, 'error' => 'unauthorized'], 401);
        }
        $reauthEmail = strtolower(trim((string) $reauthUser['email']));
        $ip = Security::clientIp();
        $rl = RateLimit::hit('reauth:' . $reauthEmail, 6, 300, 300);
        if (!$rl['ok']) {
            RateLimit::reject($rl, true, 'reauth');
        }
        $password = (string) ($body['password'] ?? '');
        $action   = trim((string) ($body['action'] ?? ''));
        if ($password === '' || strlen($password) > 200) {
            json_response(['ok' => false, 'error' => 'Podaj hasło.'], 400);
        }
        $ops = ReauthGuard::highRiskOps();
        if ($action === '' || $action === '*' || !isset($ops[$action])) {
            json_response(['ok' => false, 'error' => 'action_required'], 400);
        }
        $dbUser = Db::findUserByEmail($reauthEmail);
        if (!$dbUser || !Password::verify($password, $dbUser['password_hash'] ?? null)) {
            ServerLog::warn('auth', 'Nieudana reautentykacja', ['action' => $action], $reauthEmail, $ip);
            usleep(300000);
            json_response(['ok' => false, 'error' => 'Nieprawidłowe hasło.'], 403);
        }
        ReauthGuard::confirm($reauthEmail, $action);
        ServerLog::info('auth', 'Reautentykacja potwierdzona', ['action' => $action], $reauthEmail, $ip);
        json_response(['ok' => true, 'ttl' => ReauthGuard::ttl(), 'action' => $action]);
    }

    if ($path === '/api/password-reset/request' && $method === 'POST') {
        $body = body_json() ?: $_POST;
        Csrf::requireValid($body);
        $ip = Security::clientIp();
        $rl = RateLimit::hit('pwdreset:ip:' . $ip, 8, 3600, 3600);
        if (!$rl['ok']) {
            RateLimit::reject($rl, true, 'password-reset');
        }
        $reqEmail = Security::sanitizeEmail((string) ($body['email'] ?? ''));
        $msg = 'Jeśli konto istnieje i poczta jest skonfigurowana, wyślemy link do resetu hasła.';
        if ($reqEmail !== '') {
            $rlU = RateLimit::hit('pwdreset:email:' . $reqEmail, 4, 3600, 3600);
            if ($rlU['ok']) {
                $token = Db::createPasswordResetToken($reqEmail);
                if ($token && \Crm\Mail::enabled()) {
                    $sent = \Crm\Mail::sendPasswordReset($reqEmail, $token);
                    ServerLog::info('auth', $sent ? 'Wysłano link resetu hasła' : 'Nie udało się wysłać resetu', null, $reqEmail, $ip);
                    if (!$sent) {
                        $msg = 'Nie udało się wysłać maila. Napisz do administratora CRM.';
                    }
                } elseif ($token && !\Crm\Mail::enabled()) {
                    ServerLog::warn('auth', 'Reset hasła bez SMTP - powiadom admina', ['email' => $reqEmail], $reqEmail, $ip);
                    $msg = 'Reset hasła wymaga skonfigurowanego SMTP. Napisz do administratora CRM.';
                }
            }
        }
        json_response(['ok' => true, 'message' => $msg]);
    }

    if ($path === '/api/password-reset/confirm' && $method === 'POST') {
        $body = body_json() ?: $_POST;
        Csrf::requireValid($body);
        $token = trim((string) ($body['token'] ?? ''));
        $password = (string) ($body['password'] ?? '');
        $password2 = (string) ($body['password2'] ?? '');
        $pwdErr = Security::assertValidPassword($password);
        if ($pwdErr) {
            json_response(['ok' => false, 'error' => $pwdErr], 400);
        }
        if ($password !== $password2) {
            json_response(['ok' => false, 'error' => 'Hasła nie są takie same.'], 400);
        }
        $resetEmail = Db::consumePasswordResetToken($token);
        if (!$resetEmail) {
            json_response(['ok' => false, 'error' => 'Link wygasł lub jest nieprawidłowy. Poproś o nowy reset.'], 400);
        }
        Db::setUserPassword($resetEmail, $password);
        Db::addAudit($resetEmail, 'password_reset', null, null, null, 'self');
        ServerLog::info('auth', 'Reset hasła zakończony', null, $resetEmail, Security::clientIp());
        json_response(['ok' => true, 'message' => 'Hasło zmienione. Zaloguj się nowym hasłem.']);
    }

    if ($path === '/api/logout') {
        if ($method !== 'POST') {
            json_response(['ok' => false, 'error' => 'method_not_allowed'], 405);
        }
        Csrf::requireValid(body_json() ?: null);
        Auth::logout();
        json_response(['ok' => true]);
    }

    // Mutating methods require CSRF + same-origin
    if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        Csrf::requireValid($method === 'POST' ? body_json() : null);
    }

    $user = Auth::requireUser();
    if (!$user) {
        json_response(['ok' => false, 'error' => 'unauthorized'], 401);
    }

    $emailGate = (string) $user['email'];
    $mustPwd = (int) ($user['must_change_password'] ?? 0) === 1;
    $apiOkPwd = in_array($path, ['/api/me', '/api/logout', '/api/notifications/count', '/api/profile'], true);
    $apiOkRodo = in_array($path, ['/api/me', '/api/logout', '/api/notifications/count', '/api/rodo/consent'], true);
    $apiOk2fa = in_array($path, ['/api/me', '/api/logout', '/api/notifications/count', '/api/rodo/consent', '/api/profile'], true);
    if ($mustPwd && !$apiOkPwd) {
        json_response(['ok' => false, 'error' => 'must_change_password', 'redirect' => '/profil?force=1'], 403);
    }
    if (!$mustPwd && !Rodo::hasConsent($emailGate) && !$apiOkRodo) {
        json_response(['ok' => false, 'error' => 'rodo_consent_required', 'redirect' => '/rodo/zgoda'], 403);
    }
    if (!$mustPwd && FeatureRoutes::force2faRequired($user) && !$apiOk2fa) {
        json_response(['ok' => false, 'error' => 'totp_required', 'redirect' => '/profil?setup2fa=1'], 403);
    }

    if (FeatureRoutes::tryApi($path, $method, $user)) {
        // tryApi kończy przez json_response / exit; tu tylko gdy false
    }
    if (SpaApi::tryApi($path, $method, $user)) {
    }
    if (SpaApi::trySecurityAlerts($path, $method, $user)) {
    }

    if ($path === '/api/company/lookup' && $method === 'GET') {
        $rl = RateLimit::hit('company-lookup:' . strtolower((string) $user['email']), 40, 3600, 600);
        if (!$rl['ok']) {
            RateLimit::reject($rl, true, 'company-lookup');
        }
        $result = CompanyLookup::byNip((string) ($_GET['nip'] ?? ''));
        json_response($result, !empty($result['ok']) ? 200 : 400);
    }

    if ($path === '/api/sync' && $method === 'POST') {
        $rl = RateLimit::hit('sync:' . strtolower((string) $user['email']), 40, 3600, 600);
        if (!$rl['ok']) {
            RateLimit::reject($rl, true, 'sync:user');
        }
        $body = body_json();
        // Pełny sync wyłączony z UI - zawsze odświeżanie (lub seed pustej bazy po stronie Sync)
        $useChunk = !empty($body['chunk']) || !empty($_GET['chunk']) || array_key_exists('reset', $body);
        if ($useChunk) {
            $reset = !empty($body['reset']) || !empty($_GET['reset']);
            if ($reset && !Roles::isAdmin($user['role'] ?? null, (string) $user['email'])) {
                json_response(['ok' => false, 'error' => 'admin_only'], 403);
            }
            json_response(Sync::runChunk(false, $reset));
        }
        @set_time_limit(180);
        json_response(Sync::run(false));
    }

    // Auto-odświeżanie przy korzystaniu z portalu (bez crona / GitHub Actions)
    if ($path === '/api/sync/tick' && $method === 'POST') {
        $rl = RateLimit::hit('sync-tick:' . strtolower((string) $user['email']), 60, 3600, 300);
        if (!$rl['ok']) {
            RateLimit::reject($rl, true, 'sync:tick');
        }
        try {
            json_response(Sync::tick());
        } catch (Throwable $e) {
            crm_log_exception($e, 'sync:tick');
            json_response(['ok' => false, 'done' => true, 'error' => Security::publicError('Sync tick failed', $e)], 500);
        }
    }

    if ($path === '/api/sync/status') {
        json_response(['ok' => true, 'sync' => Db::getSyncStatus('auto_sync')]);
    }

    if ($path === '/api/me') {
        $emailMe = (string) $user['email'];
        $roleMe = (string) ($user['role'] ?? 'handlowiec');
        $mustPwd = (int) ($user['must_change_password'] ?? 0) === 1;
        json_response([
            'ok' => true,
            'csrf' => Csrf::token(),
            'user' => [
                'email' => $emailMe,
                'name' => $user['display_name'] ?? '',
                'role' => $roleMe,
                'role_label' => Roles::label($roleMe),
                'is_admin' => Roles::isAdmin($roleMe, $emailMe),
                'can_see_all' => Roles::canSeeAllDeals($roleMe, $emailMe),
            ],
            'unread' => Db::getTotalUnreadCached($emailMe),
            'gates' => [
                'must_change_password' => $mustPwd,
                'rodo_consent_required' => !$mustPwd && !Rodo::hasConsent($emailMe),
                'totp_required' => !$mustPwd && FeatureRoutes::force2faRequired($user),
            ],
            'pipelines' => array_map(static function (array $p): array {
                return [
                    'slug' => $p['slug'],
                    'label' => $p['label'],
                    'shortLabel' => $p['shortLabel'],
                    'kind' => $p['kind'],
                    'group' => $p['group'],
                    'canCreate' => !empty($p['canCreate']) && ($p['slug'] ?? '') !== 'www',
                ];
            }, Pipelines::forNav()),
        ]);
    }

    if ($path === '/api/dashboard' && $method === 'GET') {
        $emailDash = (string) $user['email'];
        $seeAllDash = Roles::canSeeAllDeals($user['role'] ?? null, $emailDash);
        $includeUnassignedDash = Roles::isAdmin($user['role'] ?? null, $emailDash);
        try {
            $dash = Dashboard::build($emailDash, $seeAllDash, $includeUnassignedDash);
        } catch (Throwable $e) {
            crm_log_exception($e, 'api:dashboard');
            json_response(['ok' => false, 'error' => Security::publicError('Nie udało się zbudować pulpitu', $e)], 500);
        }
        json_response([
            'ok' => true,
            'mode' => $dash['mode'] ?? ($seeAllDash ? 'office' : 'sales'),
            'stats' => $dash['stats'],
            'todos' => $dash['todos'],
            'tasks' => $dash['tasks'] ?? [],
            'installs' => $dash['installs'] ?? [],
            'ops' => $dash['ops'] ?? null,
            'unread' => Db::getTotalUnreadCached($emailDash),
            'featured' => Pipelines::featured(),
        ]);
    }

    if ($path === '/api/search' && $method === 'GET') {
        $qSearch = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 200);
        $scope = strtolower(trim((string) ($_GET['scope'] ?? '')));
        if (!in_array($scope, ['', 'recent', 'mine', 'today'], true)) {
            $scope = '';
        }
        $searchLimit = min(max(1, (int) ($_GET['limit'] ?? 8)), 50);
        $emailSearch = (string) $user['email'];
        $seeAllSearch = Roles::canSeeAllDeals($user['role'] ?? null, $emailSearch);
        $seeAllForQuery = $seeAllSearch && $scope !== 'mine';

        if (preg_match('/^#?\d+$/', $qSearch) || mb_strlen($qSearch) >= 2) {
            $found = Db::quickSearch($emailSearch, $seeAllForQuery, $qSearch, $searchLimit);
        } else {
            $useScope = $scope !== '' ? $scope : 'recent';
            if (!$seeAllSearch && $useScope === 'recent') {
                $useScope = 'mine';
            }
            $found = [
                'deals' => Db::recentDealsForSearch($emailSearch, $seeAllSearch, $searchLimit, $useScope),
                'contacts' => [],
            ];
        }
        json_response([
            'ok' => true,
            'q' => $qSearch,
            'scope' => $scope,
            'deals' => $found['deals'],
            'contacts' => $found['contacts'],
        ]);
    }

    if ($path === '/api/notifications/poll') {
        $total = Db::getTotalUnreadCached((string) $user['email']);
        $since = (int) ($_GET['since'] ?? 0);
        json_response(['ok' => true, 'total' => $total, 'changed' => $since !== $total]);
    }

    if ($path === '/api/notifications/count') {
        json_response(['ok' => true, 'total' => Db::getTotalUnreadCached((string) $user['email'])]);
    }

    if ($path === '/api/notifications/unread') {
        $seeAll = Roles::canSeeAllDeals($user['role'] ?? null, (string) $user['email']);
        $items = Notifications::unreadFromCache((string) $user['email'], 25, $seeAll);
        $total = Db::getTotalUnreadCached((string) $user['email']);
        json_response([
            'ok' => true,
            'items' => $items,
            'total' => $total,
            'cached' => true,
        ]);
    }

    if ($path === '/api/notifications/history') {
        $seeAll = Roles::canSeeAllDeals($user['role'] ?? null, (string) $user['email']);
        $includeUnassigned = Roles::isAdmin($user['role'] ?? null, (string) $user['email']);
        $limit = min(100, max(10, (int) ($_GET['limit'] ?? 60)));
        $items = Notifications::historyFromCache((string) $user['email'], $seeAll, $limit, $includeUnassigned);
        $unread = count(array_filter($items, static fn ($x) => empty($x['read']) && ($x['type'] ?? '') !== 'new_deal'));
        json_response([
            'ok' => true,
            'items' => $items,
            'unread' => $unread,
            'total' => count($items),
            'cached' => true,
        ]);
    }

    if ($path === '/api/notifications/mark' && $method === 'POST') {
        $body = body_json();
        if (!empty($body['all'])) {
            $n = Db::clearAllUnread((string) $user['email']);
            json_response(['ok' => true, 'cleared' => $n]);
        }
        $dealId = (int) ($body['dealId'] ?? $body['deal_id'] ?? 0);
        if ($dealId > 0) {
            $deal = accessible_deal($dealId, $user);
            if ($deal) {
                Db::setDealUnread((string) $user['email'], $dealId, 0);
            }
        }
        json_response(['ok' => true]);
    }

    if ($path === '/api/export/token' && $method === 'POST') {
        $body = body_json();
        $vExp = InputValidator::schema([
            'path'   => ['type' => 'string', 'required' => true, 'maxlen' => 200, 'pattern' => '/^\/[a-z0-9\/_-]+$/', 'pattern_msg' => 'Nieprawidłowa ścieżka eksportu'],
            'params' => ['type' => 'array',  'maxCount' => 20],
        ], $body);
        if (!$vExp['ok']) {
            json_response(['ok' => false, 'error' => $vExp['error']], 400);
        }
        $exportPath = trim((string) ($body['path'] ?? ''));
        if ($exportPath === '' || !ExportToken::isAllowedPath($exportPath)) {
            json_response(['ok' => false, 'error' => 'invalid_export_path'], 400);
        }
        $params = is_array($body['params'] ?? null) ? $body['params'] : [];
        $isAuditExport = ($exportPath === '/api/export/audit');
        $isRodoExport  = str_ends_with($exportPath, '/rodo-export');
        if (($isAuditExport || $isRodoExport) && !Roles::isAdmin($user['role'] ?? null, (string) $user['email'])) {
            json_response(['ok' => false, 'error' => 'admin_only'], 403);
        }
        // Re-auth wymagany dla eksportu audytu i RODO (wrażliwe dane osobowe)
        if ($isAuditExport) {
            ReauthGuard::requireFor((string) $user['email'], 'export_audit');
        } elseif ($isRodoExport) {
            ReauthGuard::requireFor((string) $user['email'], 'rodo_erase');
        } else {
            // Masowy eksport CSV — re-auth wymagany
            ReauthGuard::requireFor((string) $user['email'], 'bulk_export');
        }
        $rl = RateLimit::hit('export-token:' . strtolower((string) $user['email']), 30, 3600, 600);
        if (!$rl['ok']) {
            RateLimit::reject($rl, true, 'export-token');
        }
        $token = ExportToken::issue((string) $user['email'], $exportPath, $params);
        Rodo::logAccess((string) $user['email'], 'export', $exportPath, 'prepare', json_encode($params, JSON_UNESCAPED_UNICODE) ?: '');
        json_response([
            'ok' => true,
            'url' => ExportToken::downloadUrl($exportPath, ExportToken::normalizeParamsPublic($params), $token),
            'expires_in' => 120,
        ]);
    }

    if ($path === '/api/export/csv') {
        ExportToken::assertValid((string) $user['email'], '/api/export/csv', ExportToken::queryFromRequest());
        Rodo::logAccess((string) $user['email'], 'export', '/api/export/csv', 'download', json_encode(ExportToken::queryFromRequest(), JSON_UNESCAPED_UNICODE) ?: '');
        SecurityLog::bulkExport((string) $user['email'], 'CSV leads');
        $seeAll = Roles::canSeeAllDeals($user['role'] ?? null, (string) $user['email']);
        $includeUnassigned = Roles::isAdmin($user['role'] ?? null, (string) $user['email']);
        $pipelineSlug = trim((string) ($_GET['pipeline'] ?? ''));
        $idsParam = trim((string) ($_GET['ids'] ?? ''));
        $incomplete = ($_GET['incomplete'] ?? '') === '1';
        $ankietaPending = ($_GET['ankieta_pending'] ?? '') === '1';

        if ($idsParam !== '') {
            $ids = array_slice(array_values(array_filter(array_map('intval', preg_split('/\s*,\s*/', $idsParam) ?: []), static fn ($n) => $n > 0)), 0, 500);
            $deals = [];
            foreach ($ids as $id) {
                $deal = Db::getDeal($id);
                if (!$deal) {
                    continue;
                }
                if (!Roles::canViewDeal($user['role'] ?? null, (string) $user['email'], $deal['partner_email'] ?? null)) {
                    continue;
                }
                $deals[] = $deal;
            }
        } else {
            $titles = ($pipelineSlug !== '' && Pipelines::exists($pipelineSlug))
                ? Pipelines::get($pipelineSlug)['titles']
                : null;
            $deals = Db::listDealsForUser((string) $user['email'], $seeAll, null, $titles, $includeUnassigned);
        }

        $deals = Export::filterDeals($deals, [
            'incomplete' => $incomplete,
            'ankieta_pending' => $ankietaPending,
        ]);
        Export::streamCsv($deals, $pipelineSlug !== '' ? $pipelineSlug : null);
    }

    if ($path === '/api/export/analytics' && $method === 'GET') {
        ExportToken::assertValid((string) $user['email'], '/api/export/analytics', ExportToken::queryFromRequest());
        Rodo::logAccess((string) $user['email'], 'export', '/api/export/analytics', 'download', json_encode(ExportToken::queryFromRequest(), JSON_UNESCAPED_UNICODE) ?: '');
        $periodParam = (string) ($_GET['period'] ?? '30');
        $program = (string) ($_GET['program'] ?? 'all');
        if ($program !== 'all' && !Pipelines::exists($program)) {
            $program = 'all';
        }
        $data = Analytics::build(
            (string) $user['email'],
            Roles::canSeeAllDeals($user['role'] ?? null, (string) $user['email']),
            $periodParam,
            $program,
            Roles::isAdmin($user['role'] ?? null, (string) $user['email'])
        );
        $filename = 'analityka-' . preg_replace('/[^a-z0-9\-]+/i', '', $periodParam) . '-' . date('Y-m-d') . '.csv';
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'w');
        if ($out === false) {
            json_response(['ok' => false, 'error' => 'export_failed'], 500);
        }
        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($out, ['Metryka', 'Wartosc'], ';');
        fputcsv($out, ['Okres', $periodParam], ';');
        fputcsv($out, ['Program', $program], ';');
        fputcsv($out, ['Leady', count($data['deals'] ?? [])], ';');
        fputcsv($out, ['Wygrane', $data['wonTotal'] ?? 0], ';');
        fputcsv($out, ['Odrzucone', $data['lostTotal'] ?? 0], ';');
        fputcsv($out, ['Otwarte', $data['openTotal'] ?? 0], ';');
        fputcsv($out, ['Konwersja %', $data['conversion'] ?? 0], ';');
        fputcsv($out, [], ';');
        fputcsv($out, ['Program', 'Liczba', 'Wygrane', 'Odrzucone', 'Konwersja %'], ';');
        foreach ($data['byProgram'] ?? [] as $r) {
            fputcsv($out, [$r['label'], $r['count'], $r['won'], $r['lost'], $r['conversion']], ';');
        }
        fputcsv($out, [], ';');
        fputcsv($out, ['Etap', 'Liczba'], ';');
        foreach ($data['byStage'] ?? [] as $r) {
            fputcsv($out, [$r['label'], $r['count']], ';');
        }
        fclose($out);
        exit;
    }

    if ($path === '/api/deals/page' && $method === 'GET') {
        $slug = trim((string) ($_GET['pipeline'] ?? ''));
        if ($slug === '' || !Pipelines::exists($slug)) {
            json_response(['ok' => false, 'error' => 'invalid_pipeline'], 400);
        }
        $pipeline = Pipelines::get($slug);
        $q = trim((string) ($_GET['q'] ?? ''));
        $stageFilter = trim((string) ($_GET['stage'] ?? ''));
        $limit = min(80, max(10, (int) ($_GET['limit'] ?? 40)));
        $offset = max(0, (int) ($_GET['offset'] ?? 0));
        $seeAllApi = Roles::canSeeAllDeals($user['role'] ?? null, (string) $user['email']);
        $includeUnassignedApi = Roles::isAdmin($user['role'] ?? null, (string) $user['email']);
        $emailApi = (string) $user['email'];
        $stageId = $stageFilter !== '' ? $stageFilter : null;
        $total = Db::countDealsForUser(
            $emailApi,
            $seeAllApi,
            $q !== '' ? $q : null,
            $pipeline['titles'],
            $includeUnassignedApi,
            $stageId
        );
        $rows = Db::listDealsForUser(
            $emailApi,
            $seeAllApi,
            $q !== '' ? $q : null,
            $pipeline['titles'],
            $includeUnassignedApi,
            $limit,
            $offset,
            $stageId
        );
        $showChecklist = in_array(($pipeline['kind'] ?? ''), ['checklist', 'pv-checklist'], true);
        $next = $offset + count($rows);
        $payload = [
            'ok' => true,
            'count' => count($rows),
            'offset' => $offset,
            'nextOffset' => $next,
            'hasMore' => $next < $total,
            'total' => $total,
            'remaining' => max(0, $total - $next),
            'pipeline' => [
                'slug' => $pipeline['slug'],
                'label' => $pipeline['label'],
                'kind' => $pipeline['kind'] ?? 'list',
                'canCreate' => ($pipeline['canCreate'] ?? true) !== false && $slug !== 'www',
            ],
            'seeAll' => $seeAllApi,
        ];
        $titleCounts = Db::countDealsGroupedByTitle($emailApi, $seeAllApi, $includeUnassignedApi);
        $payload['counts'] = Pipelines::countsBySlugFromTitles($titleCounts);
        $payload['stageCounts'] = Db::countDealsGroupedByStage(
            $emailApi,
            $seeAllApi,
            $pipeline['titles'],
            $includeUnassignedApi,
            $q !== '' ? $q : null
        );
        $payload['deals'] = serialize_deals_for_api($rows, $slug, $showChecklist);
        json_response($payload);
    }

    if ($path === '/api/deals/create' && $method === 'POST') {
        $body = body_json();
        // Walidacja schematu tworzenia leada
        $vCreate = InputValidator::schema([
            'pipeline'       => ['type' => 'string', 'required' => true, 'maxlen' => 100, 'pattern' => '/^[a-z0-9_-]+$/', 'pattern_msg' => 'Nieprawidłowy identyfikator programu'],
            'client_name'    => ['type' => 'string', 'required' => true, 'minlen' => 2, 'maxlen' => 200],
            'client_email'   => ['type' => 'email'],
            'client_phone'   => ['type' => 'phone'],
            'client_address' => ['type' => 'string', 'maxlen' => 300],
            'notes'          => ['type' => 'string', 'maxlen' => 2000],
            'opportunity'    => ['type' => 'float', 'min' => 0, 'max' => 999999999],
        ], $body);
        if (!$vCreate['ok']) {
            json_response(['ok' => false, 'error' => $vCreate['error']], 400);
        }
        $slug = trim((string) ($body['pipeline'] ?? ''));
        if ($slug === '' || !Pipelines::exists($slug)) {
            json_response(['ok' => false, 'error' => 'Nieznany program'], 400);
        }
        $pipeline = Pipelines::get($slug);
        if ($slug === 'www') {
            json_response(['ok' => false, 'error' => 'Leady ze stron WWW powstają z publicznego formularza'], 400);
        }
        if (empty($pipeline['canCreate']) || ($pipeline['createTitle'] ?? '') === '') {
            json_response(['ok' => false, 'error' => 'Ten program nie pozwala na szybkie tworzenie'], 400);
        }
        $clientName = trim((string) ($body['client_name'] ?? ''));
        if ($clientName === '') {
            json_response(['ok' => false, 'error' => 'Podaj imię i nazwisko klienta'], 400);
        }
        $partnerEmail = strtolower(trim((string) $user['email']));
        $comments = implode("\n", array_filter([
            'Klient: ' . $clientName,
            trim((string) ($body['client_address'] ?? '')) !== '' ? 'Adres: ' . trim((string) $body['client_address']) : '',
            trim((string) ($body['notes'] ?? '')) !== '' ? 'Uwagi: ' . trim((string) $body['notes']) : '',
            'Utworzono z CzapskiCRM przez ' . $partnerEmail,
        ]));
        $fields = [
            'TITLE' => $pipeline['createTitle'],
            Config::partnerEmailField() => $partnerEmail,
            'COMMENTS' => $comments,
        ];
        $opp = (float) ($body['opportunity'] ?? 0);
        if ($opp > 0) {
            $fields['OPPORTUNITY'] = $opp;
            $fields['CURRENCY_ID'] = 'PLN';
        }
        try {
            if (Config::standalone()) {
                $phone = trim((string) ($body['client_phone'] ?? ''));
                $clientEmail = trim((string) ($body['client_email'] ?? ''));
                $dups = LocalCrm::findDuplicates($phone, $clientEmail);
                if ($dups !== [] && empty($body['force'])) {
                    json_response([
                        'ok' => false,
                        'error' => 'possible_duplicate',
                        'message' => 'Możliwy duplikat klienta - potwierdź force=1 aby utworzyć mimo to',
                        'duplicates' => $dups,
                    ], 409);
                }
                $created = LocalCrm::createDeal([
                    'pipeline' => $slug,
                    'partner_email' => $partnerEmail,
                    'client_name' => $clientName,
                    'client_email' => $clientEmail,
                    'client_phone' => $phone,
                    'client_address' => trim((string) ($body['client_address'] ?? '')),
                    'notes' => trim((string) ($body['notes'] ?? '')),
                    'opportunity' => (float) ($body['opportunity'] ?? 0),
                ]);
                $id = $created['id'];
                Db::addAudit($partnerEmail, 'deal_create', $id, 'client', null, $clientName);
                $dealRow = Db::getDeal($id) ?: ['id' => $id, 'title' => $pipeline['createTitle']];
                try {
                    Mail::notifyDealCreated($dealRow, $user, $clientName);
                } catch (Throwable $mailEx) {
                    crm_log_exception($mailEx, 'mail:deal_create');
                }
                json_response([
                    'ok' => true,
                    'id' => $id,
                    'pipeline' => $slug,
                    'standalone' => true,
                    'duplicates' => $dups,
                ]);
            }
            $id = Bitrix::addDeal($fields);
            Db::addAudit($partnerEmail, 'deal_create', $id, 'client', null, $clientName);
            try {
                $remote = Bitrix::getDeal($id);
                if ($remote) {
                    Db::upsertDeal($remote);
                } else {
                    Db::upsertDeal([
                        'ID' => $id,
                        'TITLE' => $pipeline['createTitle'],
                        Config::partnerEmailField() => $partnerEmail,
                        'DATE_CREATE' => date('c'),
                    ]);
                }
            } catch (Throwable $e) {
                Db::upsertDeal([
                    'ID' => $id,
                    'TITLE' => $pipeline['createTitle'],
                    Config::partnerEmailField() => $partnerEmail,
                    'DATE_CREATE' => date('c'),
                ]);
            }
            $dealRow = Db::getDeal($id) ?: ['id' => $id, 'title' => $pipeline['createTitle']];
            try {
                Mail::notifyDealCreated($dealRow, $user, $clientName);
            } catch (Throwable $mailEx) {
                crm_log_exception($mailEx, 'mail:deal_create');
            }
            json_response(['ok' => true, 'id' => $id, 'pipeline' => $slug]);
        } catch (Throwable $e) {
            json_response(['ok' => false, 'error' => Security::publicError('Nie udało się utworzyć leada', $e)], 500);
        }
    }

    if ($path === '/api/export/activities') {
        ExportToken::assertValid((string) $user['email'], '/api/export/activities', ExportToken::queryFromRequest());
        Rodo::logAccess((string) $user['email'], 'export', '/api/export/activities', 'download', '');
        $seeAllActs = Roles::canSeeAllDeals($user['role'] ?? null, (string) $user['email']);
        $rows = Db::listActivities((string) $user['email'], $seeAllActs);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="aktywnosci.csv"');
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'w');
        if ($out === false) {
            json_response(['ok' => false, 'error' => 'export_failed'], 500);
        }
        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($out, [
            'id', 'user_email', 'client_name', 'city', 'nip', 'phone', 'email',
            'first_contact', 'meeting', 'offer', 'updated_at',
        ], ';');
        foreach ($rows as $r) {
            fputcsv($out, [
                Export::csvCell($r['id'] ?? ''),
                Export::csvCell($r['user_email'] ?? ''),
                Export::csvCell($r['client_name'] ?? ''),
                Export::csvCell($r['city'] ?? ''),
                Export::csvCell($r['nip'] ?? ''),
                Export::csvCell($r['phone'] ?? ''),
                Export::csvCell($r['email'] ?? ''),
                $r['first_contact_flag'] ?? 0,
                $r['meeting_flag'] ?? 0,
                $r['offer_flag'] ?? 0,
                Export::csvCell($r['updated_at'] ?? ''),
            ], ';');
        }
        fclose($out);
        exit;
    }

    if ($path === '/api/export/audit') {
        if (!Roles::canExportAudit($user['role'] ?? null, (string) $user['email'])) {
            json_response(['ok' => false, 'error' => 'admin_only'], 403);
        }
        ExportToken::assertValid((string) $user['email'], '/api/export/audit', ExportToken::queryFromRequest());
        Rodo::logAccess((string) $user['email'], 'export', '/api/export/audit', 'download', 'audit_csv');
        $events = Db::listAudit(2000);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="crm-audit-' . date('Y-m-d') . '.csv"');
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'w');
        if ($out === false) {
            json_response(['ok' => false, 'error' => 'export_failed'], 500);
        }
        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($out, [
            'id', 'created_at', 'user_email', 'action', 'action_label', 'deal_id',
            'field', 'field_label', 'old_value', 'new_value', 'old_label', 'new_label', 'summary',
        ], ';');
        foreach ($events as $ev) {
            $d = AuditLabels::describe($ev);
            fputcsv($out, [
                $ev['id'] ?? '',
                format_pl_datetime($ev['created_at'] ?? null),
                $ev['user_email'] ?? '',
                $ev['action'] ?? '',
                $d['actionLabel'] ?? '',
                $ev['deal_id'] ?? '',
                $ev['field_id'] ?? '',
                $d['fieldTitle'] ?? '',
                $ev['old_value'] ?? '',
                $ev['new_value'] ?? '',
                $d['oldDisplay'] ?? '',
                $d['newDisplay'] ?? '',
                $d['summary'] ?? '',
            ], ';');
        }
        fclose($out);
        exit;
    }

    if ($path === '/api/news') {
        if ($method === 'GET') {
            json_response([
                'ok' => true,
                'unread' => News::unreadFor((string) $user['email']),
                'all' => News::all(),
            ]);
        }
        if ($method === 'POST') {
            $body = body_json();
            $newsId = trim((string) ($body['news_id'] ?? ''));
            if ($newsId === '' || strlen($newsId) > 120 || !preg_match('/^[a-zA-Z0-9_\-]+$/', $newsId)) {
                json_response(['ok' => false, 'error' => 'Brak news_id'], 400);
            }
            Db::markNewsRead((string) $user['email'], $newsId);
            json_response(['ok' => true]);
        }
        json_response(['ok' => false, 'error' => 'method_not_allowed'], 405);
    }

    if ($path === '/api/notifications/deal-badges') {
        $raw = (string) ($_GET['ids'] ?? '');
        $ids = array_slice(array_values(array_filter(array_map('intval', preg_split('/\s*,\s*/', $raw) ?: []), static fn ($n) => $n > 0)), 0, 50);
        json_response(['ok' => true, 'badges' => Db::getDealUnreadBadges((string) $user['email'], $ids)]);
    }

    if ($path === '/api/system/sync-status' || $path === '/api/system/bitrix-status') {
        if (Config::standalone()) {
            json_response([
                'ok' => true,
                'warn' => false,
                'standalone' => true,
                'message' => null,
                'queryLimit30' => 0,
                'errors30' => 0,
                'writePending' => 0,
                'queue' => ['pending' => 0, 'stuck' => 0],
                'syncStale' => false,
            ]);
        }
        $sync = Db::getSyncStatus('auto_sync');
        $lastSync = isset($sync['last_sync']) ? strtotime((string) $sync['last_sync']) : false;
        $syncStale = $lastSync === false || (time() - $lastSync) > 6 * 3600 || (($sync['status'] ?? '') === 'error');
        $errors30 = Db::countRecentBitrixErrors(30);
        $queryLimit30 = Db::countRecentBitrixErrors(30, 'query_limit');
        $warn = $queryLimit30 > 0 || $errors30 >= 3 || $syncStale;
        $message = null;
        if ($queryLimit30 > 0) {
            $message = 'System jest przeciążony (limit zapytań). Zapis trafi do kolejki — poczekaj chwilę.';
        } elseif ($syncStale) {
            $message = (($sync['status'] ?? '') === 'error')
                ? 'Ostatnia synchronizacja zakończyła się błędem. Użyj Odśwież lub poczekaj na automatyczne odświeżenie.'
                : 'Brak świeżej synchronizacji (powyżej 6 h). Sprawdź harmonogram lub kliknij Odśwież.';
        } elseif ($errors30 >= 3) {
            $message = 'Wystąpiły błędy połączenia. Spróbuj później.';
        }
        $payload = [
            'ok' => true,
            'warn' => $warn,
            'queryLimit30' => $queryLimit30,
            'errors30' => $errors30,
            'writePending' => 0,
            'queue' => ['pending' => 0, 'stuck' => 0],
            'syncStale' => $syncStale,
            'message' => $message,
        ];
        if (Roles::isAdmin($user['role'] ?? null, (string) $user['email'])) {
            $payload['detail'] = ['sync' => $sync, 'writePending' => 0];
        }
        json_response($payload);
    }

    if ($path === '/api/views') {
        $userEmail = (string) $user['email'];
        if ($method === 'GET') {
            $views = array_map(static function (array $v): array {
                $query = json_decode((string) ($v['query_json'] ?? '{}'), true);
                return [
                    'id' => (int) ($v['id'] ?? 0),
                    'user_email' => (string) ($v['user_email'] ?? ''),
                    'name' => (string) ($v['name'] ?? ''),
                    'pipeline' => $v['pipeline'] ?? null,
                    'query_json' => (string) ($v['query_json'] ?? '{}'),
                    'created_at' => (string) ($v['created_at'] ?? ''),
                    'query' => is_array($query) ? $query : [],
                ];
            }, Db::listSavedViews($userEmail));
            json_response(['ok' => true, 'views' => $views]);
        }
        if ($method === 'POST') {
            $body = body_json();
            $id = Db::saveView(
                $userEmail,
                trim((string) ($body['name'] ?? 'Widok')) ?: 'Widok',
                isset($body['pipeline']) ? (string) $body['pipeline'] : null,
                is_array($body['query'] ?? null) ? $body['query'] : []
            );
            json_response(['ok' => true, 'id' => $id]);
        }
        if ($method === 'DELETE') {
            $viewId = (int) ($_GET['id'] ?? 0);
            if ($viewId > 0) {
                Db::deleteSavedView($viewId, $userEmail);
            }
            json_response(['ok' => true]);
        }
        json_response(['ok' => false, 'error' => 'method_not_allowed'], 405);
    }

    if ($path === '/api/contacts/batch' && $method === 'POST') {
        $body = body_json();
        $ids = is_array($body['ids'] ?? null)
            ? array_slice(array_values(array_unique(array_filter(array_map('intval', $body['ids']), static fn ($n) => $n > 0))), 0, 80)
            : [];
        if ($ids === []) {
            json_response(['ok' => true, 'contacts' => []]);
        }
        $seeAllBatch = Roles::canSeeAllDeals($user['role'] ?? null, (string) $user['email']);
        $allowedIds = Db::filterAccessibleContactIds($ids, (string) $user['email'], $seeAllBatch);
        $cached = $allowedIds !== [] ? Db::listContactsByIds($allowedIds) : [];
        $cachedMap = [];
        foreach ($cached as $c) {
            $cachedMap[(int) ($c['id'] ?? 0)] = $c;
        }
        $contacts = [];
        foreach ($ids as $id) {
            if (!in_array($id, $allowedIds, true)) {
                $contacts[] = ['id' => $id, 'name' => '', 'phone' => null, 'email' => null, 'forbidden' => true];
                continue;
            }
            $c = $cachedMap[$id] ?? null;
            $contacts[] = $c
                ? ['id' => (int) $c['id'], 'name' => (string) ($c['name'] ?? ''), 'phone' => $c['phone'] ?? null, 'email' => $c['email'] ?? null]
                : ['id' => $id, 'name' => '', 'phone' => null, 'email' => null];
        }
        json_response(['ok' => true, 'contacts' => $contacts]);
    }

    if ($path === '/api/autenti') {
        $configured = Config::get('AUTENTI_CLIENT_ID') !== '' && Config::get('AUTENTI_CLIENT_SECRET') !== '';
        if ($method === 'GET') {
            $dealId = (int) ($_GET['deal_id'] ?? 0);
            json_response([
                'ok' => true,
                'configured' => $configured,
                'deal_id' => $dealId > 0 ? $dealId : null,
                'message' => $configured
                    ? 'Autenti credentials present - wyślij dokument z linkiem Drive'
                    : 'Ustaw AUTENTI_CLIENT_ID / AUTENTI_CLIENT_SECRET w .env',
                'documents' => [],
            ]);
        }
        if ($method === 'POST') {
            $body = body_json();
            $dealId = (int) ($body['deal_id'] ?? 0);
            $docUrl = trim((string) ($body['document_url'] ?? ''));
            $recipientEmail = Security::sanitizeEmail((string) ($body['recipient_email'] ?? ''));
            if ($dealId <= 0 || !accessible_deal($dealId, $user)) {
                json_response(['ok' => false, 'error' => 'not_found'], 404);
            }
            if ($docUrl === '' || $recipientEmail === '') {
                json_response(['ok' => false, 'error' => 'Wymagane: document_url (Drive) oraz recipient_email'], 400);
            }
            if (!preg_match('#^https://#i', $docUrl) || preg_match('#\s#', $docUrl)) {
                json_response(['ok' => false, 'error' => 'document_url musi być bezpiecznym linkiem https://'], 400);
            }
            $docHost = strtolower((string) (parse_url($docUrl, PHP_URL_HOST) ?: ''));
            $driveHosts = ['drive.google.com', 'docs.google.com', 'www.googleapis.com'];
            if ($docHost === '' || !in_array($docHost, $driveHosts, true)) {
                json_response(['ok' => false, 'error' => 'document_url tylko z Google Drive / Docs'], 400);
            }
            Db::addAudit(
                (string) $user['email'],
                'autenti_send_request',
                $dealId > 0 ? $dealId : null,
                null,
                null,
                $docUrl . ' → ' . $recipientEmail
            );
            try {
                ServerLog::info('autenti', 'Zarejestrowano żądanie Autenti', [
                    'deal_id' => $dealId,
                    'recipient' => $recipientEmail,
                    'configured' => $configured,
                ], (string) $user['email']);
            } catch (Throwable) {
                /* ignore */
            }
            json_response([
                'ok' => true,
                'queued' => true,
                'configured' => $configured,
                'message' => $configured
                    ? 'Żądanie Autenti zarejestrowane (Drive URL). Biuro przetworzy wysyłkę.'
                    : 'Żądanie zapisane w audycie. Administrator musi uzupełnić AUTENTI_* w .env, aby uruchomić pełną wysyłkę.',
            ]);
        }
        json_response(['ok' => false, 'error' => 'method_not_allowed'], 405);
    }

    if (preg_match('#^/api/deals/(\d+)/offer(\.pdf)?$#', $path, $m) && $method === 'GET') {
        $deal = accessible_deal((int) $m[1], $user);
        if (!$deal) {
            json_response(['ok' => false, 'error' => 'forbidden'], 403);
        }
        $contact = null;
        $cid = (int) ($deal['contact_id'] ?? 0);
        if ($cid > 0) {
            $contact = Db::getContact($cid);
        }
        $asPdf = isset($m[2]) && $m[2] === '.pdf';
        Db::addAudit((string) $user['email'], 'offer_pdf', (int) $deal['id'], null, null, $asPdf ? 'pdf' : 'html');
        header('Cache-Control: private, no-store');
        if ($asPdf) {
            $bin = OfferPdf::renderPdf($deal, $contact);
            $filename = 'oferta-lead-' . (int) $deal['id'] . '.pdf';
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Content-Length: ' . (string) strlen($bin));
            echo $bin;
            exit;
        }
        header('Content-Type: text/html; charset=utf-8');
        echo OfferPdf::renderHtml($deal, $contact);
        exit;
    }

    if ($path === '/api/reply-templates' && $method === 'GET') {
        json_response(['ok' => true, 'templates' => ReplyTemplates::all()]);
    }

    if (preg_match('#^/api/deals/(\d+)/checklist$#', $path, $m) && $method === 'GET') {
        $deal = accessible_deal((int) $m[1], $user);
        if (!$deal) {
            json_response(['ok' => false, 'error' => 'not_found'], 404);
        }
        $stages = DealProcess::build($deal, $deal['fields'] ?? []);
        $done = count(array_filter($stages, static fn ($s) => !empty($s['complete'])));
        json_response([
            'ok' => true,
            'dealId' => (int) $m[1],
            'kind' => DealProcess::kind($deal),
            'stages' => $stages,
            'checklist' => ['done' => $done, 'total' => count($stages)],
        ]);
    }

    if (preg_match('#^/api/deals/(\d+)/details$#', $path, $m) && $method === 'POST') {
        $dealId = (int) $m[1];
        $deal = accessible_deal($dealId, $user);
        if (!$deal) {
            json_response(['ok' => false, 'error' => 'not_found'], 404);
        }
        $body = body_json();
        $contactIn = is_array($body['contact'] ?? null) ? $body['contact'] : [];
        $fieldsIn = is_array($body['fields'] ?? null) ? $body['fields'] : [];
        $allowAdminNote = Roles::isAdmin($user['role'] ?? null, (string) $user['email']);
        $blocked = DealFields::defaultBlocked($allowAdminNote);
        $dealFields = [];
        foreach ($fieldsIn as $key => $raw) {
            $key = (string) $key;
            if (!DealFields::isEditableKey($key, $blocked)) {
                continue;
            }
            $next = $raw === null ? '' : (string) $raw;
            $prev = (string) (($deal['fields'] ?? [])[$key] ?? '');
            if ($next === $prev) {
                continue;
            }
            $dealFields[$key] = $next;
        }
        $contactUpdated = false;
        $contactId = (int) ($deal['contact_id'] ?? 0);
        if ($contactId > 0 && (
            array_key_exists('name', $contactIn)
            || array_key_exists('phone', $contactIn)
            || array_key_exists('email', $contactIn)
        )) {
            $prevContact = Db::getContact($contactId);
            $name = array_key_exists('name', $contactIn) ? trim((string) $contactIn['name']) : null;
            $phone = array_key_exists('phone', $contactIn) ? trim((string) $contactIn['phone']) : null;
            $emailVal = array_key_exists('email', $contactIn) ? trim((string) $contactIn['email']) : null;

            if ($name !== null) {
                $vName = InputValidator::field('name', $name, ['type' => 'string', 'minlen' => 2, 'maxlen' => 190]);
                if (!$vName['ok']) {
                    json_response(['ok' => false, 'error' => (string) $vName['error'], 'field' => 'contact.name'], 400);
                }
                $name = trim((string) $vName['value']);
            }
            if ($phone !== null) {
                if ($phone === '') {
                    json_response(['ok' => false, 'error' => 'Telefon klienta nie może być pusty.', 'field' => 'contact.phone'], 400);
                }
                $vPhone = InputValidator::field('phone', $phone, ['type' => 'phone']);
                if (!$vPhone['ok']) {
                    json_response(['ok' => false, 'error' => (string) $vPhone['error'], 'field' => 'contact.phone'], 400);
                }
                $phone = trim((string) $vPhone['value']);
            }
            if ($emailVal !== null && $emailVal !== '') {
                $vEmail = InputValidator::field('email', $emailVal, ['type' => 'email']);
                if (!$vEmail['ok']) {
                    json_response(['ok' => false, 'error' => (string) $vEmail['error'], 'field' => 'contact.email'], 400);
                }
                $emailVal = (string) $vEmail['value'];
            } elseif ($emailVal === '') {
                $emailVal = '';
            }

            $nameChanged = $name !== null && $name !== (string) ($prevContact['name'] ?? '');
            $phoneChanged = $phone !== null && $phone !== (string) ($prevContact['phone'] ?? '');
            $emailChanged = $emailVal !== null && $emailVal !== (string) ($prevContact['email'] ?? '');
            if ($nameChanged || $phoneChanged || $emailChanged) {
                if (!Config::standalone()) {
                    try {
                        Bitrix::updateContactFields($contactId, [
                            'name' => $name,
                            'phone' => $phone,
                            'email' => $emailVal,
                        ]);
                    } catch (Throwable $e) {
                        // local-only fallback
                    }
                }
                Db::updateContactLocal($contactId, $name, $phone, $emailVal);
                $contactUpdated = true;
                $byEmail = (string) $user['email'];
                if ($nameChanged) {
                    FieldHistory::record($dealId, 'contact.name', (string) ($prevContact['name'] ?? ''), (string) $name, $byEmail);
                }
                if ($phoneChanged) {
                    FieldHistory::record($dealId, 'contact.phone', (string) ($prevContact['phone'] ?? ''), (string) $phone, $byEmail);
                }
                if ($emailChanged) {
                    FieldHistory::record($dealId, 'contact.email', (string) ($prevContact['email'] ?? ''), (string) $emailVal, $byEmail);
                }
                Db::addAudit((string) $user['email'], 'contact_update', $dealId, 'contact', null, $name);
            }
        }
        if ($dealFields === [] && !$contactUpdated) {
            json_response(['ok' => true, 'deal_id' => $dealId, 'unchanged' => true]);
        }
        if ($dealFields !== []) {
            if (!Config::standalone()) {
                try {
                    Bitrix::updateDealFields($dealId, $dealFields);
                } catch (Throwable $e) {
                    // continue with local update
                }
            }
            Db::updateLocalDealFields($dealId, $dealFields);
            foreach ($dealFields as $fieldId => $value) {
                Db::addAudit((string) $user['email'], 'deal_details_update', $dealId, $fieldId, null, $value);
            }
        }
        $updated = Db::getDeal($dealId) ?? $deal;
        json_response([
            'ok' => true,
            'deal_id' => $dealId,
            'contact_updated' => $contactUpdated,
            'fields_updated' => array_keys($dealFields),
            'contact' => $contactId > 0 ? [
                'id' => $contactId,
                'name' => $contactIn['name'] ?? null,
                'phone' => $contactIn['phone'] ?? null,
                'email' => $contactIn['email'] ?? null,
            ] : null,
            'fields' => $updated['fields'] ?? [],
        ]);
    }

    if (preg_match('#^/api/deals/(\d+)$#', $path, $m) && $method === 'GET') {
        $dealId = (int) $m[1];
        $deal = accessible_deal($dealId, $user);
        if (!$deal) {
            json_response(['ok' => false, 'error' => 'not_found'], 404);
        }
        Rodo::logAccess((string) $user['email'], 'deal', (string) $dealId, 'view', (string) ($deal['title'] ?? ''));
        $source = $deal['fields'] ?? [];
        if (!Config::standalone()) {
            try {
                $remote = Bitrix::getDealRemote($dealId);
                if ($remote) {
                    Db::upsertDeal($remote);
                    $deal = Db::getDeal($dealId) ?? $deal;
                    $source = array_merge($source, $remote);
                    foreach ($remote as $k => $v) {
                        if (is_string($k) && str_starts_with($k, 'UF_')) {
                            $source[$k] = $v;
                        }
                    }
                }
            } catch (Throwable $e) {
                // keep local
            }
        }
        $contact = null;
        $contactId = (int) ($deal['contact_id'] ?? 0);
        if ($contactId > 0) {
            $c = Db::getContact($contactId);
            if ($c) {
                $contact = [
                    'id' => (int) $c['id'],
                    'name' => (string) ($c['name'] ?? ''),
                    'phone' => $c['phone'] ?? null,
                    'email' => $c['email'] ?? null,
                ];
            }
        }
        $pipelineSlug = trim((string) ($_GET['pipeline'] ?? ''));
        if ($pipelineSlug === '') {
            $pipelineSlug = Pipelines::slugForTitle($deal['title'] ?? null) ?? '';
        }
        $schema = Db::listFieldSchema();
        $schemaMap = [];
        foreach ($schema as $row) {
            $schemaMap[(string) ($row['field_id'] ?? '')] = $row;
        }
        $includeAdminNote = Roles::isAdmin($user['role'] ?? null, (string) $user['email']);
        $uf = DealFields::formatUf($source, $schema);
        $ufForClient = array_map(static fn ($u) => ['label' => $u['label'], 'value' => $u['value']], $uf);
        $checklist = array_map(static function (string $id) use ($source, $schemaMap): array {
            return [
                'id' => $id,
                'label' => (string) (($schemaMap[$id]['field_label'] ?? '') ?: $id),
                'value' => $source[$id] ?? null,
            ];
        }, DealProcess::allFieldIds($deal));
        $editableFields = DealFields::buildEditable($source, $schema, $includeAdminNote);
        $ensureField = static function (array &$list, string $name, string $label, string $value, string $type = 'text', string $placeholder = '') {
            foreach ($list as $ef) {
                if (($ef['name'] ?? '') === $name) {
                    return;
                }
            }
            array_unshift($list, [
                'name' => $name,
                'label' => $label,
                'type' => $type,
                'value' => $value,
                'placeholder' => $placeholder,
            ]);
        };
        $ensureField($editableFields, 'COMPANY_ADDRESS', 'Adres firmy', (string) ($source['COMPANY_ADDRESS'] ?? ''));
        $ensureField($editableFields, 'COMPANY_REGON', 'REGON', (string) ($source['COMPANY_REGON'] ?? ''));
        $ensureField($editableFields, 'COMPANY_NAME', 'Nazwa firmy', (string) ($source['COMPANY_NAME'] ?? ''));
        $ensureField($editableFields, 'COMPANY_NIP', 'NIP firmy', (string) ($source['COMPANY_NIP'] ?? ''), 'text', '10 cyfr');
        if (PvChecklist::appliesToDeal($deal)) {
            $ensureField($editableFields, PvChecklist::KWP_FIELD, 'Moc instalacji (kWp)', (string) ($source[PvChecklist::KWP_FIELD] ?? ''), 'text', 'np. 8.5');
        }
        json_response([
            'ok' => true,
            'deal' => [
                'id' => (int) $deal['id'],
                'title' => $deal['title'] ?? '',
                'pipeline' => $pipelineSlug !== '' ? $pipelineSlug : 'czyste-powietrze',
                'stage_id' => $deal['stage_id'] ?? '',
                'stage_label' => StageLabels::format($deal['stage_id'] ?? null, $pipelineSlug !== '' ? $pipelineSlug : null),
                'date_create' => $deal['date_create'] ?? null,
                'date_modify' => $deal['date_modify'] ?? null,
                'partner_email' => $deal['partner_email'] ?? '',
                'comments' => $source['COMMENTS'] ?? null,
                'adminNote' => $source['UF_CRM_1738748190'] ?? null,
                'fields' => $deal['fields'] ?? [],
                'uf' => $ufForClient,
                'checklist' => $checklist,
                'kwp' => PvChecklist::appliesToDeal($deal) ? PvCommission::kwpFromDeal($deal) : null,
                'commission' => PvChecklist::appliesToDeal($deal)
                    ? PvCommission::amount(PvCommission::kwpFromDeal($deal))
                    : null,
                'install_jobs' => InstallJobs::forDeal((int) $deal['id']),
                'offer_price' => $deal['offer_price'] ?? '',
                'offer_power' => $deal['offer_power'] ?? '',
                'offer_terms' => $deal['offer_terms'] ?? '',
                'capture' => PublicLeadCapture::captureMeta(is_array($deal['fields'] ?? null) ? $deal['fields'] : []),
                'next_contact_at' => $deal['next_contact_at'] ?? null,
            ],
            'contact' => $contact,
            'editable' => [
                'contact' => [
                    'id' => $contactId > 0 ? $contactId : null,
                    'name' => is_array($contact) ? (string) ($contact['name'] ?? '') : '',
                    'phone' => is_array($contact) ? ($contact['phone'] ?? '') : '',
                    'email' => is_array($contact) ? ($contact['email'] ?? '') : '',
                ],
                'fields' => $editableFields,
            ],
            'files' => DealFiles::listForDeal((int) $deal['id']),
            'write_queue' => [],
            'schemaCount' => count($schema),
        ]);
    }

    if (preg_match('#^/api/deals/(\d+)/files$#', $path, $m)) {
        $dealId = (int) $m[1];
        $deal = accessible_deal($dealId, $user);
        if (!$deal) {
            json_response(['ok' => false, 'error' => 'forbidden'], 403);
        }
        if ($method === 'GET') {
            json_response(['ok' => true, 'files' => DealFiles::listForDeal($dealId)]);
        }
        if ($method === 'POST') {
            Csrf::requireValid($_POST);
            $kind = trim((string) ($_POST['kind'] ?? 'inne'));
            if (empty($_FILES['file'])) {
                json_response(['ok' => false, 'error' => 'Brak pliku'], 400);
            }
            // Walidacja uploadu: MIME + rozmiar (max 20 MB, lista dozwolonych typów)
            $uploadCheck = InputValidator::upload($_FILES['file'], [
                'maxBytes'    => 20 * 1024 * 1024,
                'allowedMime' => [
                    'application/pdf',
                    'image/jpeg', 'image/png', 'image/gif', 'image/webp',
                    'text/plain', 'text/csv',
                    'application/vnd.ms-excel',
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'application/msword',
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'application/zip', 'application/x-zip-compressed',
                    'application/octet-stream', // ogólny binarny — DealFiles może zawęzić
                ],
            ]);
            if (!$uploadCheck['ok']) {
                json_response(['ok' => false, 'error' => $uploadCheck['error']], 400);
            }
            try {
                $saved = DealFiles::storeUpload($dealId, $_FILES['file'], $kind, (string) $user['email']);
                Db::addAudit((string) $user['email'], 'file_upload', $dealId, $kind, null, $saved['name']);
                json_response(['ok' => true, 'file' => $saved, 'files' => DealFiles::listForDeal($dealId)]);
            } catch (Throwable $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 400);
            }
        }
        json_response(['ok' => false, 'error' => 'method_not_allowed'], 405);
    }

    if (preg_match('#^/api/deals/(\d+)/files/(\d+)$#', $path, $m) && $method === 'GET') {
        $dealId = (int) $m[1];
        $fileId = (int) $m[2];
        $deal = accessible_deal($dealId, $user);
        if (!$deal) {
            json_response(['ok' => false, 'error' => 'forbidden'], 403);
        }
        $row = Db::getDealFile($fileId);
        if (!$row || (int) ($row['deal_id'] ?? 0) !== $dealId) {
            json_response(['ok' => false, 'error' => 'not_found'], 404);
        }
        $abs = DealFiles::absolutePath($row);
        if (!$abs) {
            json_response(['ok' => false, 'error' => 'missing_file'], 404);
        }
        $mime = (string) ($row['mime'] ?? 'application/octet-stream');
        $allowedMime = [
            'image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif', 'application/pdf',
        ];
        if (!in_array($mime, $allowedMime, true)) {
            $mime = 'application/octet-stream';
        }
        $name = (string) ($row['original_name'] ?? 'file');
        $name = preg_replace('/[\r\n\x00\"\\\\]+/', '', $name) ?: 'file';
        $name = basename($name);
        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: inline; filename="' . $name . '"');
        header('Cache-Control: private, max-age=3600');
        if (AtRestCrypto::enabled() && AtRestCrypto::isEncryptedFile((string) ($row['stored_name'] ?? ''))) {
            $plain = AtRestCrypto::readFile($abs);
            header('Content-Length: ' . (string) strlen($plain));
            echo $plain;
            exit;
        }
        header('Content-Length: ' . (string) filesize($abs));
        readfile($abs);
        exit;
    }

    if (preg_match('#^/api/deals/(\d+)/comments$#', $path, $m)) {
        $deal = accessible_deal((int) $m[1], $user);
        if (!$deal) {
            json_response(['ok' => false, 'error' => 'forbidden'], 403);
        }
        if ($method === 'GET') {
            try {
                if (Config::standalone()) {
                    $comments = LocalCrm::mapCommentsForUi(LocalCrm::listComments((int) $m[1]));
                    json_response(['ok' => true, 'comments' => $comments, 'standalone' => true]);
                }
                $comments = Bitrix::mapDealComments(Bitrix::listDealComments((int) $m[1]));
                json_response(['ok' => true, 'comments' => $comments]);
            } catch (Throwable $e) {
                json_response(['ok' => false, 'error' => Security::publicError('Nie udało się pobrać komentarzy', $e)], 500);
            }
        }
        if ($method === 'POST') {
            $body = body_json();
            $dealId = (int) $m[1];
            $userEmail = (string) ($user['email'] ?? '');
            $isAdmin = Roles::isAdmin($user['role'] ?? null, $userEmail);

            // Obsługa usuwania komentarza
            if ((string) ($body['action'] ?? '') === 'comment' && (string) ($body['sub'] ?? '') === 'delete') {
                $commentId = (int) ($body['id'] ?? 0);
                if ($commentId <= 0) {
                    json_response(['ok' => false, 'error' => 'Brak id komentarza'], 400);
                }
                $existing = Db::getDealComment($commentId);
                if (!$existing || (int) ($existing['deal_id'] ?? 0) !== $dealId) {
                    json_response(['ok' => false, 'error' => 'Komentarz nie istnieje'], 404);
                }
                $authorEmail = strtolower(trim((string) ($existing['author_email'] ?? '')));
                if (!$isAdmin && $authorEmail !== strtolower($userEmail)) {
                    json_response(['ok' => false, 'error' => 'Możesz usuwać tylko własne komentarze'], 403);
                }
                $preview = mb_substr((string) ($existing['body'] ?? ''), 0, 200);
                Db::deleteDealComment($commentId, $dealId);
                Db::addAudit($userEmail, 'comment_delete', $dealId, null, $preview, null);
                $comments = LocalCrm::mapCommentsForUi(LocalCrm::listComments($dealId));
                json_response(['ok' => true, 'comments' => $comments, 'message' => 'Komentarz usunięty']);
            }

            $text = trim((string) ($body['text'] ?? $body['comment'] ?? ''));
            if ($text === '' || mb_strlen($text) > 8000) {
                json_response(['ok' => false, 'error' => 'Nieprawidłowy komentarz'], 400);
            }
            try {
                $replyTo = (int) ($body['reply_to'] ?? 0);
                if (Config::standalone()) {
                    $comments = LocalCrm::addComment($dealId, $user, $text, $replyTo);
                    Db::addAudit($userEmail, 'comment', $dealId, null, null, mb_substr($text, 0, 500));
                    try {
                        Mail::notifyDealComment($deal, $user, $text);
                    } catch (Throwable $mailEx) {
                        crm_log_exception($mailEx, 'mail:comment');
                    }
                    json_response(['ok' => true, 'comments' => $comments, 'standalone' => true]);
                }
                $toBitrix = $text;
                if ($replyTo > 0) {
                    $toBitrix = '[odp. #' . $replyTo . '] ' . $toBitrix;
                }
                $isStaff = Roles::canSeeAllDeals($user['role'] ?? null, (string) ($user['email'] ?? ''));
                if (!$isStaff && !preg_match('/^HANDLOWIEC:\s*/i', $toBitrix)) {
                    $toBitrix = 'HANDLOWIEC: ' . $toBitrix;
                }
                Bitrix::addDealComment($dealId, $toBitrix);
                Db::addAudit((string) $user['email'], 'comment', $dealId, null, null, mb_substr($text, 0, 500));
                try {
                    Mail::notifyDealComment($deal, $user, $text);
                } catch (Throwable $mailEx) {
                    crm_log_exception($mailEx, 'mail:comment');
                }
                $comments = [];
                try {
                    usleep(250000);
                    $comments = Bitrix::mapDealComments(Bitrix::listDealComments($dealId));
                } catch (Throwable $listEx) {
                    crm_log_exception($listEx, 'comments:list-after-post');
                }
                json_response(['ok' => true, 'comments' => $comments]);
            } catch (Throwable $e) {
                json_response(['ok' => false, 'error' => Security::publicError('Nie udało się wysłać komentarza', $e)], 500);
            }
        }
        json_response(['ok' => false, 'error' => 'method_not_allowed'], 405);
    }

    if (preg_match('#^/api/deals/(\d+)/field$#', $path, $m) && $method === 'POST') {
        $deal = accessible_deal((int) $m[1], $user);
        if (!$deal) {
            json_response(['ok' => false, 'error' => 'forbidden'], 403);
        }
        $body = body_json();
        $field = (string) ($body['field'] ?? $body['field_id'] ?? '');
        $value = $body['value'] ?? null;
        $allowedFields = DealProcess::allFieldIds($deal);
        if ($field === '' || !in_array($field, $allowedFields, true)) {
            json_response(['ok' => false, 'error' => 'Niedozwolone pole'], 400);
        }
        if ($field === 'UF_CRM_1764064122') {
            json_response(['ok' => false, 'error' => 'Ankieta tylko przez formularz'], 400);
        }
        if (is_bool($value)) {
            $value = $value ? '1' : '0';
        }
        if (in_array($value, [true, 'true', 1, '1', 'Y'], true)) {
            $value = '1';
        } elseif (in_array($value, [false, 'false', 0, '0', 'N'], true)) {
            $value = '0';
        } else {
            json_response(['ok' => false, 'error' => 'Nieprawidłowa wartość'], 400);
        }
        $fields = $deal['fields'] ?? [];
        $stageNo = null;
        foreach (DealProcess::stages($deal) as $n => $stage) {
            if (isset($stage['fields'][$field])) {
                $stageNo = $n;
                break;
            }
        }
        if ($stageNo !== null && !DealProcess::isStageUnlocked($deal, $stageNo, $fields)) {
            json_response(['ok' => false, 'error' => 'Etap zablokowany'], 400);
        }
        $dealId = (int) $m[1];
        $merged = $fields;
        $merged[$field] = $value;
        $stageId = DealProcess::determineStage($deal, $merged);
        Db::updateLocalDealField($dealId, $field, (string) $value, $stageId);
        Db::addAudit((string) $user['email'], 'field_update', $dealId, $field, null, (string) $value);
        $syncStatus = 'local';
        $syncError = null;
        if (!Config::standalone()) {
            $syncStatus = 'pending';
            try {
                Bitrix::updateDealFields($dealId, [$field => $value, 'STAGE_ID' => $stageId]);
                $syncStatus = 'synced';
            } catch (Throwable $e) {
                $syncStatus = 'error';
                $syncError = Security::publicError('Synchronizacja niedostępna — zapis w CRM OK', $e);
            }
        }
        $stages = DealProcess::build($deal, $merged);
        $done = count(array_filter($stages, static fn ($s) => !empty($s['complete'])));
        json_response([
            'ok' => true,
            'field_id' => $field,
            'value' => $value === '1',
            'stage_id' => $stageId,
            'stages' => $stages,
            'checklist' => ['done' => $done, 'total' => count($stages)],
            'sync' => ['status' => $syncStatus, 'error' => $syncError],
        ]);
    }

    if (preg_match('#^/api/deals/(\d+)/ankieta$#', $path, $m)) {
        $dealId = (int) $m[1];
        $deal = accessible_deal($dealId, $user);
        if (!$deal) {
            json_response(['ok' => false, 'error' => 'forbidden'], 403);
        }
        if ($method === 'GET') {
            $fields = $deal['fields'] ?? [];
            if (!Config::standalone()) {
                try {
                    $remote = Bitrix::getDealRemote($dealId);
                    if ($remote) {
                        foreach ($remote as $k => $v) {
                            if (is_string($k) && str_starts_with($k, 'UF_')) {
                                $fields[$k] = $v;
                            }
                        }
                    }
                } catch (Throwable $e) {
                    // keep local
                }
            }
            json_response(['ok' => true, 'fields' => $fields]);
        }
        if ($method === 'POST') {
            $payload = Ankieta::sanitizePayload(body_json(1_500_000));
            if (count($payload) <= 1) {
                json_response(['ok' => false, 'error' => 'Brak danych do aktualizacji'], 400);
            }
            try {
                if (Config::standalone()) {
                    $result = LocalCrm::saveAnkieta($dealId, $payload);
                    Db::addAudit((string) $user['email'], 'ankieta_save', $dealId, 'UF_CRM_1764064122', null, 'Y');
                    json_response([
                        'ok' => true,
                        'saved' => $result['saved'],
                        'stage_id' => $result['stage_id'],
                        'field_id' => 'UF_CRM_1764064122',
                        'value' => true,
                        'stages' => $result['stages'],
                        'checklist' => $result['checklist'],
                        'sync' => ['status' => 'local'],
                    ]);
                }
                $merged = array_merge($deal['fields'] ?? [], $payload);
                $stageId = Checklist::determineStage($merged);
                Bitrix::updateDealFields($dealId, array_merge($payload, ['STAGE_ID' => $stageId]));
                foreach ($payload as $k => $v) {
                    Db::updateLocalDealField(
                        $dealId,
                        $k,
                        is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string) $v,
                        $k === 'UF_CRM_1764064122' ? $stageId : null
                    );
                }
                $remote = Bitrix::getDealRemote($dealId);
                if ($remote) {
                    Db::upsertDeal($remote);
                }
                Db::addAudit((string) $user['email'], 'ankieta_save', $dealId, 'UF_CRM_1764064122', null, 'Y');
                $stages = Checklist::build($merged);
                $done = count(array_filter($stages, static fn ($s) => !empty($s['complete'])));
                json_response([
                    'ok' => true,
                    'saved' => count($payload),
                    'stage_id' => $stageId,
                    'field_id' => 'UF_CRM_1764064122',
                    'value' => true,
                    'stages' => $stages,
                    'checklist' => ['done' => $done, 'total' => count($stages)],
                    'sync' => ['status' => 'synced'],
                ]);
            } catch (Throwable $e) {
                json_response(['ok' => false, 'error' => Security::publicError('Nie udało się zapisać ankiety', $e)], 500);
            }
        }
    }

    // -----------------------------------------------------------------------
    // /api/biuro — przydział programów (JSON API dla React)
    // -----------------------------------------------------------------------
    if ($path === '/api/biuro') {
        $apiUser = Auth::session();
        if (!$apiUser) {
            json_response(['ok' => false, 'error' => 'unauthorized'], 401);
        }
        $apiEmail = strtolower((string) ($apiUser['email'] ?? ''));
        if (!Roles::canSeeAllDeals($apiUser['role'] ?? null, $apiEmail)) {
            json_response(['ok' => false, 'error' => 'forbidden'], 403);
        }
        $apiIncludeUnassigned = Roles::isAdmin($apiUser['role'] ?? null, $apiEmail);

        if ($method === 'POST') {
            $body = body_json() ?: [];
            Csrf::requireValid($body);
            $action = (string) ($body['action'] ?? '');
            try {
                if ($action === 'unassign') {
                    $dealId = (int) ($body['deal_id'] ?? 0);
                    if ($dealId <= 0 || !Db::getDeal($dealId)) {
                        throw new \RuntimeException('Nie znaleziono leada');
                    }
                    Db::assignDealPartner($dealId, '');
                    Db::addAudit($apiEmail, 'lead_unassign', $dealId, 'partner_email', null, '');
                    json_response(['ok' => true, 'message' => 'Odpięto partnera od leada #' . $dealId]);
                } elseif ($action === 'assign') {
                    $dealId = (int) ($body['deal_id'] ?? 0);
                    $target = Security::sanitizeEmail((string) ($body['assign_email'] ?? ''));
                    if ($dealId <= 0 || !Db::getDeal($dealId)) {
                        throw new \RuntimeException('Nie znaleziono leada');
                    }
                    if ($target === '' || !Db::findUserByEmail($target)) {
                        throw new \RuntimeException('Wybierz aktywnego handlowca');
                    }
                    LocalCrm::assignPartner($dealId, $target);
                    Db::addAudit($apiEmail, 'lead_assign', $dealId, 'partner_email', null, $target);
                    json_response(['ok' => true, 'message' => 'Przypisano #' . $dealId . ' → ' . $target]);
                } elseif ($action === 'take') {
                    $dealId = (int) ($body['deal_id'] ?? 0);
                    if ($dealId <= 0 || !Db::getDeal($dealId)) {
                        throw new \RuntimeException('Nie znaleziono leada');
                    }
                    LocalCrm::assignPartner($dealId, $apiEmail);
                    Db::addAudit($apiEmail, 'lead_assign', $dealId, 'partner_email', null, $apiEmail);
                    json_response(['ok' => true, 'message' => 'Przypisano #' . $dealId . ' do Ciebie']);
                } elseif ($action === 'round_robin') {
                    if (!$apiIncludeUnassigned) {
                        throw new \RuntimeException('Round-robin tylko dla administratora');
                    }
                    $ids = array_values(array_filter(
                        array_map('intval', (array) ($body['deal_ids'] ?? [])),
                        static fn ($n) => $n > 0
                    ));
                    if ($ids === []) {
                        throw new \RuntimeException('Brak leadów do przypisania');
                    }
                    $n = 0;
                    foreach ($ids as $did) {
                        if (!Db::getDeal($did)) continue;
                        $partner = LocalCrm::nextRoundRobinPartner();
                        LocalCrm::assignPartner($did, $partner);
                        Db::addAudit($apiEmail, 'lead_assign', $did, 'partner_email', null, $partner);
                        $n++;
                    }
                    json_response(['ok' => true, 'message' => 'Przypisano ' . $n . ' lead(ów)']);
                } else {
                    json_response(['ok' => false, 'error' => 'Nieznana akcja'], 400);
                }
            } catch (\Throwable $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 400);
            }
        }

        // GET — lista leadów
        $q            = trim((string) ($_GET['q'] ?? ''));
        $stageFilter  = trim((string) ($_GET['stage'] ?? ''));
        $partnerFilter = trim((string) ($_GET['partner'] ?? ''));
        if (!in_array($partnerFilter, ['', 'none', 'assigned'], true)) {
            $partnerFilter = '';
        }
        if (!$apiIncludeUnassigned) {
            $partnerFilter = 'assigned';
        }
        $page    = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = 40;
        $result  = Db::listDealsAdmin($perPage, ($page - 1) * $perPage, $q, $stageFilter, $partnerFilter);
        json_response([
            'ok'             => true,
            'rows'           => $result['rows'],
            'total'          => $result['total'],
            'unassignedCount'=> $apiIncludeUnassigned ? Db::countDealsWithoutPartner() : 0,
            'salesUsers'     => Db::listActiveSalesUsers(),
            'page'           => $page,
            'pages'          => max(1, (int) ceil($result['total'] / $perPage)),
        ]);
    }

    json_response(['ok' => false, 'error' => 'not_found'], 404);
}
