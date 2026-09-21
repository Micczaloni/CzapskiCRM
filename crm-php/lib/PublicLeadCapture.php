<?php
declare(strict_types=1);

namespace Crm;

/**
 * Public lead capture for external websites (replaces Bitrix24 CRM forms).
 * Widget: /forms/widget.js  ·  Page: /f/{pipeline}  ·  API: POST /api/public/leads
 */
final class PublicLeadCapture
{
    /** @return list<array{slug:string,label:string,shortLabel:string}> */
    public static function availableForms(): array
    {
        $out = [];
        foreach (Pipelines::all() as $p) {
            if (empty($p['canPublicForm']) && ($p['slug'] ?? '') !== 'www') {
                continue;
            }
            $slug = (string) $p['slug'];
            if ($slug === 'www') {
                continue;
            }
            $out[] = [
                'slug' => $slug,
                'label' => (string) $p['label'],
                'shortLabel' => (string) ($p['shortLabel'] ?? $p['label']),
            ];
        }
        return $out;
    }

    /** Public config for widget / SPA (bez secretów). */
    public static function publicConfig(): array
    {
        return [
            'forms' => self::availableForms(),
            'turnstile' => [
                'enabled' => Turnstile::enabled(),
                'site_key' => Turnstile::enabled() ? Turnstile::siteKey() : '',
            ],
            'default_accent' => self::DEFAULT_ACCENT,
        ];
    }

    public const DEFAULT_ACCENT = '#00AB35';

    /**
     * Bezpieczny kolor akcentu z ?accent= (tylko #RRGGBB). Inaczej domyślna zieleń CzapskiCRM.
     */
    public static function normalizeAccentColor(?string $raw): string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return self::DEFAULT_ACCENT;
        }
        if ($raw[0] !== '#') {
            $raw = '#' . $raw;
        }
        if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $raw)) {
            return self::DEFAULT_ACCENT;
        }
        return '#' . strtoupper(substr($raw, 1));
    }

    public static function isAllowedSlug(string $slug): bool
    {
        return Pipelines::isPublicFormSlug($slug);
    }

    /**
     * Legacy /f/www → program źródła; nierozpoznane domeny trafiają do Inne.
     *
     * @return array{slug:string,category:string}
     */
    public static function resolvePublicPipeline(string $requestSlug, string $host): array
    {
        if ($requestSlug !== 'www') {
            return ['slug' => $requestSlug, 'category' => ''];
        }
        $cat = WwwSources::categoryForHost($host);
        if ($cat === WwwSources::CATEGORY_STEP) {
            return ['slug' => 'step', 'category' => $cat];
        }
        if ($cat === WwwSources::CATEGORY_ENERGY) {
            return ['slug' => 'energetyka', 'category' => $cat];
        }
        if ($cat === WwwSources::CATEGORY_AI) {
            return ['slug' => 'ai', 'category' => $cat];
        }
        try {
            ServerLog::warn('api', 'Public lead /f/www: nieznana domena — przypisano do Inne', ['host' => $host], null, Security::clientIp());
        } catch (\Throwable) {
            /* ignore */
        }
        return ['slug' => 'inne', 'category' => 'inne'];
    }

    /**
     * @return array{host:string,path:string,label:string,title:string,url:string}
     */
    public static function parseSource(?string $url, string $pipelineSlug = ''): array
    {
        $url = trim((string) $url);
        if ($url !== '' && !preg_match('#^https?://#i', $url)) {
            $url = '';
        }
        if ($url === '') {
            $ref = trim((string) ($_SERVER['HTTP_REFERER'] ?? ''));
            if ($ref !== '' && preg_match('#^https?://#i', $ref)) {
                $url = $ref;
            }
        }
        if ($url !== '' && self::isOwnFormUrl($url)) {
            $url = '';
        }
        $host = '';
        $path = '/';
        if ($url !== '') {
            $parts = parse_url($url);
            $host = strtolower((string) ($parts['host'] ?? ''));
            $host = preg_replace('/^www\./', '', $host) ?? $host;
            $path = (string) ($parts['path'] ?? '/');
            if ($path === '') {
                $path = '/';
            }
            if (strlen($path) > 80) {
                $path = substr($path, 0, 77) . '...';
            }
        }
        $label = $host !== '' ? $host . ($path === '/' ? '' : $path) : 'nieznana-strona';
        $prefix = match ($pipelineSlug) {
            'energetyka' => 'Energetyka',
            'ai' => 'AI',
            'step' => 'STEP',
            'inne' => 'Inne',
            'czyste-powietrze' => 'Czyste Powietrze',
            default => 'WWW',
        };
        $title = $prefix . ' · ' . $label;
        if (function_exists('mb_strlen') && mb_strlen($title) > 140) {
            $title = mb_substr($title, 0, 137) . '...';
        } elseif (strlen($title) > 140) {
            $title = substr($title, 0, 137) . '...';
        }
        return ['host' => $host, 'path' => $path, 'label' => $label, 'title' => $title, 'url' => $url];
    }

    /**
     * UTM / klik-ID z adresu strony albo z pól widgetu.
     *
     * @param array<string,mixed> $input
     * @return array<string,string>
     */
    public static function parseTracking(?string $url, array $input = []): array
    {
        $q = [];
        $query = parse_url((string) $url, PHP_URL_QUERY);
        if (is_string($query) && $query !== '') {
            parse_str($query, $q);
        }
        $keys = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'gclid', 'fbclid'];
        $out = [];
        foreach ($keys as $k) {
            $v = trim((string) ($input[$k] ?? $q[$k] ?? ''));
            if ($v !== '') {
                $out[$k] = function_exists('mb_substr') ? mb_substr($v, 0, 160) : substr($v, 0, 160);
            }
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $fields
     * @return array{
     *   kind:string,source_url:string,host:string,path:string,
     *   duplicate:bool,duplicate_ids:list<int>,utm:array<string,string>
     * }
     */
    public static function captureMeta(array $fields): array
    {
        $utm = [];
        foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'gclid', 'fbclid'] as $k) {
            $v = trim((string) ($fields['PUBLIC_FORM_' . strtoupper($k)] ?? ''));
            if ($v !== '') {
                $utm[$k] = $v;
            }
        }
        $dupRaw = trim((string) ($fields['PUBLIC_FORM_DUP_IDS'] ?? ''));
        $dupIds = [];
        if ($dupRaw !== '') {
            foreach (explode(',', $dupRaw) as $part) {
                $n = (int) trim($part);
                if ($n > 0) {
                    $dupIds[] = $n;
                }
            }
        }
        return [
            'kind' => (string) ($fields['PUBLIC_FORM_KIND'] ?? ''),
            'source_url' => (string) ($fields['PUBLIC_FORM_PAGE'] ?? ''),
            'host' => (string) ($fields['PUBLIC_FORM_HOST'] ?? ''),
            'path' => (string) ($fields['PUBLIC_FORM_PATH'] ?? ''),
            'duplicate' => (string) ($fields['PUBLIC_FORM_DUP'] ?? '') === '1',
            'duplicate_ids' => $dupIds,
            'utm' => $utm,
            'company_nip' => trim((string) ($fields['PUBLIC_FORM_NIP'] ?? '')),
            'company_name' => trim((string) ($fields['PUBLIC_FORM_COMPANY'] ?? '')),
            'company_industry' => trim((string) ($fields['PUBLIC_FORM_INDUSTRY'] ?? '')),
            'referrer_name' => trim((string) ($fields['PUBLIC_FORM_REFERRER_NAME'] ?? '')),
            'referrer_email' => trim((string) ($fields['PUBLIC_FORM_REFERRER_EMAIL'] ?? '')),
            'www_converted_to' => trim((string) ($fields['WWW_CONVERTED_TO'] ?? '')),
            'www_origin_title' => trim((string) ($fields['WWW_ORIGIN_TITLE'] ?? '')),
        ];
    }

    public static function resolvePartner(?string $ref): string
    {
        $partnerEmail = strtolower(trim((string) $ref));
        if ($partnerEmail === '' || !filter_var($partnerEmail, FILTER_VALIDATE_EMAIL)) {
            $partnerEmail = strtolower(trim(Config::get('PUBLIC_FORM_PARTNER_EMAIL', Config::get('PUBLIC_PV_PARTNER_EMAIL', ''))));
        }
        if ($partnerEmail !== '' && filter_var($partnerEmail, FILTER_VALIDATE_EMAIL)) {
            $partnerUser = Db::findUserByEmail($partnerEmail);
            if (!$partnerUser || (int) ($partnerUser['is_active'] ?? 1) !== 1) {
                $partnerEmail = strtolower(trim(Config::get('PUBLIC_FORM_PARTNER_EMAIL', Config::get('PUBLIC_PV_PARTNER_EMAIL', ''))));
            }
        }
        if ($partnerEmail === '' || !filter_var($partnerEmail, FILTER_VALIDATE_EMAIL)) {
            $admins = Config::adminEmails();
            $partnerEmail = $admins[0] ?? 'office@example.com';
        }
        return $partnerEmail;
    }

    /**
     * Właściciel leada z publicznego formularza — zawsze przypisany.
     */
    public static function partnerForPublicLead(string $pipelineSlug, string $host, ?string $explicitRef): string
    {
        if ($pipelineSlug === 'czyste-powietrze') {
            return Config::cpDefaultOwner();
        }
        if ($pipelineSlug === 'ai') {
            return Config::aiDefaultOwner();
        }
        if (in_array($pipelineSlug, ['energetyka', 'step'], true)) {
            return Config::energetykaDefaultOwner();
        }
        if ($pipelineSlug === 'inne') {
            return Config::aiDefaultOwner();
        }
        return self::resolvePartner($explicitRef);
    }

    /** @return list<string> */
    public static function allowedOrigins(): array
    {
        $raw = trim(Config::get('PUBLIC_FORM_ORIGINS', ''));
        // Empty = no wildcard CORS (same-origin only). "*" only when set explicitly.
        if ($raw === '') {
            return [];
        }
        $out = [];
        foreach (preg_split('/[\s,]+/', $raw) ?: [] as $part) {
            $part = rtrim(trim($part), '/');
            if ($part !== '') {
                $out[] = $part;
            }
        }
        return $out;
    }

    public static function originAllowed(string $origin): bool
    {
        $origin = rtrim(trim($origin), '/');
        if ($origin === '') {
            return true;
        }
        // Fetch z iframe/formularza na crm.example.com zawsze ma Origin = sam CRM.
        $self = rtrim(Config::publicBaseUrl(), '/');
        if ($self !== '' && strcasecmp($origin, $self) === 0) {
            return true;
        }
        $allow = self::allowedOrigins();
        if ($allow === []) {
            // Dev: pozwól. Prod bez whitelisty: tylko same-origin CRM (powyżej).
            return !Config::isProduction();
        }
        if (in_array('*', $allow, true)) {
            if (Config::isProduction()) {
                try {
                    ServerLog::warn('security', 'PUBLIC_FORM_ORIGINS=* na produkcji — ustaw whitelistę domen', null, null, Security::clientIp());
                } catch (\Throwable) {
                    /* ignore */
                }
            }
            return true;
        }
        foreach ($allow as $item) {
            if (strcasecmp($item, $origin) === 0) {
                return true;
            }
            // np. https://*.example.com → https://sales.example.com
            if (str_contains($item, '://*.') && self::originMatchesWildcard($item, $origin)) {
                return true;
            }
        }
        return false;
    }

    private static function originMatchesWildcard(string $pattern, string $origin): bool
    {
        $pattern = rtrim(trim($pattern), '/');
        $origin = rtrim(trim($origin), '/');
        if (!preg_match('#^(https?)://\*\.([a-z0-9.\-]+)$#i', $pattern, $m)) {
            return false;
        }
        $scheme = strtolower($m[1]);
        $base = strtolower($m[2]);
        if (!preg_match('#^(https?)://([a-z0-9.\-]+)$#i', $origin, $o)) {
            return false;
        }
        if (strcasecmp($o[1], $scheme) !== 0) {
            return false;
        }
        $host = strtolower($o[2]);
        return $host === $base || str_ends_with($host, '.' . $base);
    }

    public static function sendCors(): void
    {
        if (headers_sent()) {
            return;
        }
        $origin = rtrim(trim((string) ($_SERVER['HTTP_ORIGIN'] ?? '')), '/');
        $allow = self::allowedOrigins();
        if (in_array('*', $allow, true) && !(Config::isProduction())) {
            header('Access-Control-Allow-Origin: *');
        } elseif (in_array('*', $allow, true) && Config::isProduction()) {
            // Prod + *: echo konkretnego Origin tylko gdy obecny (bez uniwersalnego *)
            if ($origin !== '') {
                header('Access-Control-Allow-Origin: ' . $origin);
                header('Vary: Origin');
            }
        } elseif ($origin !== '' && self::originAllowed($origin)) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Vary: Origin');
        }
        header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type');
        header('Access-Control-Max-Age: 86400');
    }

    /** CAPTCHA wymagana na prod (domyślnie tak — wyłącz tylko tymczasowo PUBLIC_LEADS_REQUIRE_TURNSTILE=0). */
    public static function mustUseTurnstile(): bool
    {
        $default = Config::isProduction() ? '1' : '0';
        return Config::get('PUBLIC_LEADS_REQUIRE_TURNSTILE', $default) === '1';
    }

    /** Limit zgłoszeń z jednego IP (przed create). Kończy żądanie przy przekroczeniu. */
    public static function enforceIpRateLimit(): void
    {
        if (QaTestWindow::skipLeadLimits()) return;
        $ip = Security::clientIp();
        $limit = max(3, min(30, (int) Config::get('PUBLIC_LEAD_IP_LIMIT', '8')));
        $window = max(300, min(86400, (int) Config::get('PUBLIC_LEAD_IP_WINDOW', '3600')));
        $rl = RateLimit::hit('public-lead:' . $ip, $limit, $window, $window);
        if (!$rl['ok']) {
            RateLimit::reject($rl, true, 'public-lead');
        }
    }

    /**
     * Limit powtórzeń tego samego numeru — ciche odrzucenie (boty nie dostają sygnału).
     *
     * @return array{ok:true,id:int,message:string}|null
     */
    private static function rejectPhoneSpam(string $phone): ?array
    {
        if (QaTestWindow::skipLeadLimits()) return null;
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (strlen($digits) < 8) {
            return null;
        }
        $limit = max(1, min(10, (int) Config::get('PUBLIC_LEAD_PHONE_LIMIT', '3')));
        $window = max(3600, min(604800, (int) Config::get('PUBLIC_LEAD_PHONE_WINDOW', '86400')));
        $rl = RateLimit::hit('public-lead-phone:' . $digits, $limit, $window, $window);
        if (!$rl['ok']) {
            return ['ok' => true, 'id' => 0, 'message' => 'Wiadomość została wysłana. Odezwiemy się wkrótce.'];
        }
        return null;
    }

    /**
     * @param array<string,mixed> $input
     * @return array{ok:true,id:int,message:string}|array{ok:false,error:string}
     */
    public static function create(array $input): array
    {
        $honeypot = trim((string) ($input['website'] ?? $input['fax'] ?? $input['company_url'] ?? ''));
        if ($honeypot !== '') {
            return ['ok' => true, 'id' => 0, 'message' => 'Wiadomość została wysłana. Odezwiemy się wkrótce.'];
        }

        if (self::mustUseTurnstile() && !Turnstile::enabled()) {
            try {
                ServerLog::warn('security', 'Public lead: Turnstile wymagane ale klucze puste', null, null, Security::clientIp());
            } catch (\Throwable) {
                /* ignore */
            }
            return ['ok' => false, 'error' => 'Formularz chwilowo niedostępny. Spróbuj później lub zadzwoń.'];
        }

        if (Turnstile::enabled()) {
            $tsToken = Turnstile::tokenFromInput($input);
            if (!Turnstile::verify($tsToken)) {
                return ['ok' => false, 'error' => 'Potwierdź, że nie jesteś botem (CAPTCHA).'];
            }
        }

        // Fast submissions must not appear successful without saving a lead.
        $started = (int) ($input['_t'] ?? $input['form_started'] ?? 0);
        $minSeconds = max(2, min(30, (int) Config::get('PUBLIC_LEAD_MIN_SECONDS', '3')));
        if ($started > 1_700_000_000) {
            $elapsed = time() - $started;
            if ($elapsed >= 0 && $elapsed < $minSeconds) {
                return ['ok' => false, 'error' => 'Formularz wysłano zbyt szybko. Odczekaj kilka sekund i spróbuj ponownie.'];
            }
        }
        $requestSlug = strtolower(trim((string) ($input['pipeline'] ?? $input['form'] ?? '')));
        if ($requestSlug === '' || $requestSlug === 'auto' || $requestSlug === 'embed') {
            $requestSlug = 'www';
        }
        if (!self::isAllowedSlug($requestSlug)) {
            return ['ok' => false, 'error' => 'Nieznany formularz.'];
        }

        $name = trim((string) ($input['client_name'] ?? $input['name'] ?? ''));
        $phone = trim((string) ($input['client_phone'] ?? $input['phone'] ?? ''));
        $email = trim((string) ($input['client_email'] ?? $input['email'] ?? ''));
        $message = trim((string) ($input['message'] ?? $input['notes'] ?? $input['city'] ?? ''));
        $pageUrl = trim((string) ($input['page_url'] ?? $input['source'] ?? $input['src'] ?? ''));
        $companyNip = trim((string) ($input['company_nip'] ?? $input['nip'] ?? ''));
        $companyName = trim((string) ($input['company_name'] ?? $input['company'] ?? ''));
        $companyIndustry = trim((string) ($input['company_industry'] ?? $input['industry'] ?? $input['branza'] ?? ''));
        $referrerName = trim((string) ($input['referrer_name'] ?? $input['referrer'] ?? ''));
        $referrerEmail = trim((string) ($input['referrer_email'] ?? ''));
        $bizForm = in_array($requestSlug, ['www', 'ai', 'energetyka'], true);

        if ($name === '' || mb_strlen($name) < 2) {
            return ['ok' => false, 'error' => 'Podaj imię i nazwisko.'];
        }
        if (mb_strlen($name) > 190) {
            return ['ok' => false, 'error' => 'Imię jest zbyt długie.'];
        }
        $phoneNorm = preg_replace('/\s+/', '', $phone) ?? '';
        if ($bizForm && $phoneNorm !== '' && !str_starts_with($phoneNorm, '+')) {
            $digitsOnly = preg_replace('/\D+/', '', $phoneNorm) ?? '';
            if (str_starts_with($digitsOnly, '48') && strlen($digitsOnly) >= 11) {
                $phone = '+' . $digitsOnly;
            } else {
                $phone = '+48' . ltrim($digitsOnly, '0');
            }
        }
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (strlen($digits) < 8) {
            return ['ok' => false, 'error' => 'Podaj prawidłowy telefon.'];
        }
        $phoneSpam = self::rejectPhoneSpam($phone);
        if ($phoneSpam !== null) {
            return $phoneSpam;
        }
        if ($bizForm) {
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return ['ok' => false, 'error' => 'Podaj prawidłowy e-mail.'];
            }
            if ($companyNip !== '') {
                $nipErr = Validators::assertNip($companyNip);
                if ($nipErr !== null) {
                    return ['ok' => false, 'error' => $nipErr];
                }
                $companyNip = preg_replace('/\D+/', '', $companyNip) ?? $companyNip;
            }
            if ($companyName !== '' && mb_strlen($companyName) < 2) {
                return ['ok' => false, 'error' => 'Nazwa firmy jest zbyt krótka.'];
            }
            if (mb_strlen($companyName) > 190) {
                return ['ok' => false, 'error' => 'Nazwa firmy jest zbyt długa.'];
            }
            if ($companyIndustry !== '' && mb_strlen($companyIndustry) < 2) {
                return ['ok' => false, 'error' => 'Branża jest zbyt krótka.'];
            }
            if (mb_strlen($companyIndustry) > 120) {
                return ['ok' => false, 'error' => 'Branża jest zbyt długa.'];
            }
            if ($message === '' || mb_strlen($message) < 5) {
                return ['ok' => false, 'error' => 'Opisz krótko cel biznesowy / potrzebę.'];
            }
            if ($referrerName !== '' && mb_strlen($referrerName) < 2) {
                return ['ok' => false, 'error' => 'Imię osoby polecającej jest zbyt krótkie.'];
            }
            if ($referrerName !== '' && mb_strlen($referrerName) > 190) {
                return ['ok' => false, 'error' => 'Imię osoby polecającej jest zbyt długie.'];
            }
            if ($referrerEmail !== '' && !filter_var($referrerEmail, FILTER_VALIDATE_EMAIL)) {
                return ['ok' => false, 'error' => 'Podaj prawidłowy e-mail osoby polecającej albo zostaw puste.'];
            }
        } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'Podaj prawidłowy e-mail albo zostaw pole puste.'];
        }
        if (empty($input['rodo']) && empty($input['consent'])) {
            return ['ok' => false, 'error' => 'Zaakceptuj politykę prywatności.'];
        }
        if (mb_strlen($message) > 4000) {
            $message = mb_substr($message, 0, 4000);
        }

        $explicitRef = trim((string) ($input['ref'] ?? $input['partner'] ?? ''));
        $tempSource = self::parseSource($pageUrl, '');
        $resolved = self::resolvePublicPipeline($requestSlug, $tempSource['host']);
        $slug = $resolved['slug'];
        $source = self::parseSource($pageUrl, $slug);
        $partner = self::partnerForPublicLead($slug, $source['host'], $explicitRef);

        $tracking = self::parseTracking($source['url'], $input);
        $dups = [];
        try {
            $dups = LocalCrm::findDuplicates($phone, $email !== '' ? $email : null);
        } catch (\Throwable) {
            $dups = [];
        }
        $dupIds = [];
        foreach ($dups as $dup) {
            $did = (int) ($dup['deal_id'] ?? 0);
            if ($did > 0) {
                $dupIds[] = $did;
            }
        }
        $dupIds = array_values(array_unique($dupIds));

        $sourceNote = $requestSlug === 'www'
            ? 'Źródło: formularz ze strony (legacy /f/www → ' . $slug . ')'
            : ('Źródło: publiczny formularz /f/' . $requestSlug);

        $notes = implode("\n", array_filter([
            $message !== '' ? ($bizForm ? ('Cel biznesowy: ' . $message) : $message) : '',
            $bizForm && $companyName !== '' ? 'Firma: ' . $companyName : '',
            $bizForm && $companyNip !== '' ? 'NIP: ' . $companyNip : '',
            $bizForm && $companyIndustry !== '' ? 'Branża: ' . $companyIndustry : '',
            $bizForm && ($referrerName !== '' || $referrerEmail !== '')
                ? ('Osoba polecająca: ' . trim($referrerName . ($referrerEmail !== '' ? ' <' . $referrerEmail . '>' : '')))
                : '',
            $sourceNote,
            $source['url'] !== '' ? 'Strona: ' . $source['url'] : '',
            $dupIds !== [] ? 'Możliwy duplikat leadów: #' . implode(', #', $dupIds) : '',
        ]));

        $title = $source['label'] === 'nieznana-strona'
            ? ((string) (Pipelines::get($slug)['label'] ?? $slug)) . ' · ' . $name
            : $source['title'];

        $fields = [
            'PUBLIC_FORM' => '1',
            'PUBLIC_FORM_KIND' => 'program',
            'PUBLIC_FORM_SLUG' => $slug,
            'PUBLIC_FORM_REQUEST_SLUG' => $requestSlug,
            'PUBLIC_FORM_PAGE' => $source['url'],
            'PUBLIC_FORM_HOST' => $source['host'],
            'PUBLIC_FORM_PATH' => $source['path'],
            'PUBLIC_FORM_MESSAGE' => $message,
        ];
        if ($bizForm) {
            $fields['PUBLIC_FORM_NIP'] = $companyNip;
            $fields['PUBLIC_FORM_COMPANY'] = $companyName;
            $fields['PUBLIC_FORM_INDUSTRY'] = $companyIndustry;
            if ($referrerName !== '') {
                $fields['PUBLIC_FORM_REFERRER_NAME'] = $referrerName;
            }
            if ($referrerEmail !== '') {
                $fields['PUBLIC_FORM_REFERRER_EMAIL'] = $referrerEmail;
            }
        }
        if ($dupIds !== []) {
            $fields['PUBLIC_FORM_DUP'] = '1';
            $fields['PUBLIC_FORM_DUP_IDS'] = implode(',', array_slice($dupIds, 0, 12));
        }
        foreach ($tracking as $k => $v) {
            $fields['PUBLIC_FORM_' . strtoupper($k)] = $v;
        }

        // Zapis leada + zgody RODO w transakcji — administrator może wykazać zgodę
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            $created = LocalCrm::createDeal([
                'pipeline' => $slug,
                'title' => $title,
                'partner_email' => $partner,
                'client_name' => $name,
                'client_phone' => $phone,
                'client_email' => $email,
                'notes' => $notes,
                'fields' => $fields,
            ]);
            $dealId = (int) $created['id'];

            // Zgoda zapisana w tej samej transakcji — lead i zgoda są nierozłączne
            $who = $email !== '' ? $email : $phone;
            Rodo::recordPublicConsentInTx($who, $source['url'] !== '' ? $source['url'] : $slug, $dealId);

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            ServerLog::error('api', 'Błąd zapisu publicznego leada', ['error' => $e->getMessage()], null, Security::clientIp());
            return ['ok' => false, 'error' => 'Błąd serwera. Spróbuj ponownie.'];
        }

        $auditUser = $partner !== '' ? $partner : 'public-form';
        Db::addAudit($auditUser, 'deal_create', $dealId, 'public_form', $slug, $name . ($source['label'] !== '' ? ' · ' . $source['label'] : ''));
        try {
            Db::setDealUnread($partner, $dealId, 1);
        } catch (\Throwable) {
            /* ignore */
        }
        try {
            Mail::notifyPublicLead(
                $dealId,
                $title !== '' ? $title : (string) ($created['title'] ?? ''),
                $name,
                $phone,
                $email,
                $source['url'],
                $partner,
                false,
                $dupIds !== []
            );
        } catch (\Throwable) {
            /* ignore */
        }
        try {
            if ($email !== '') {
                Mail::notifyPublicLeadClient($name, $email);
            }
        } catch (\Throwable) {
            /* ignore */
        }
        try {
            ServerLog::info('api', 'Publiczny lead z formularza', [
                'pipeline' => $slug,
                'request_slug' => $requestSlug,
                'deal_id' => $dealId,
                'source' => $source['label'],
                'duplicate' => $dupIds !== [],
            ], $partner, Security::clientIp());
        } catch (\Throwable) {
            /* ignore */
        }
        try {
            Webhooks::dispatch('lead.created', [
                'deal_id' => $dealId,
                'pipeline' => $slug,
                'www' => false,
                'source' => $source['label'] ?? '',
                'partner_email' => $partner,
            ]);
        } catch (\Throwable) {
            /* ignore */
        }

        return [
            'ok' => true,
            'id' => $dealId,
            'message' => 'Wiadomość została wysłana. Odezwiemy się wkrótce.',
        ];
    }

    public static function isWwwDeal(array $deal): bool
    {
        $title = (string) ($deal['title'] ?? '');
        if (str_starts_with($title, 'WWW ·') || str_starts_with($title, 'WWW:')) {
            return true;
        }
        $fields = is_array($deal['fields'] ?? null) ? $deal['fields'] : [];
        if (($fields['PUBLIC_FORM_KIND'] ?? '') === 'www') {
            return true;
        }
        return str_contains((string) ($deal['custom_fields'] ?? ''), '"PUBLIC_FORM_KIND":"www"');
    }

    /** @param array<string,mixed> $fields */
    public static function messageFromFields(array $fields): string
    {
        $msg = trim((string) ($fields['PUBLIC_FORM_MESSAGE'] ?? ''));
        if ($msg !== '') {
            return $msg;
        }
        $comments = (string) ($fields['COMMENTS'] ?? '');
        $block = $comments;
        if (preg_match('/^Uwagi:\s*(.*)$/s', $comments, $m)) {
            $block = trim((string) $m[1]);
        }
        $keep = [];
        foreach (preg_split('/\R/u', $block) ?: [] as $line) {
            $t = trim((string) $line);
            if ($t === '') {
                continue;
            }
            if (preg_match('/^(Źródło|Strona|Możliwy duplikat)\b/u', $t)) {
                continue;
            }
            $keep[] = $t;
        }
        return implode("\n", $keep);
    }

    private static function isOwnFormUrl(string $url): bool
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        return (bool) preg_match('#^/f(/|$)#', $path);
    }
}
