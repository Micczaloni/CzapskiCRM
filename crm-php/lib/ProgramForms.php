<?php
declare(strict_types=1);

namespace Crm;

/**
 * Schematy formularzy Programy (odwzorowanie Bitrix24 CRM forms).
 * Pliki: data/program-forms/{slug}.json
 */
final class ProgramForms
{
    private const PARTNER_NAME = 'UF_CRM_1762166239';
    private const PARTNER_PHONE = 'UF_CRM_1762166257';
    private const PARTNER_EMAIL = 'UF_CRM_PARTNER_EMAIL';
    private const CLIENT_TYPE = 'UF_CRM_1762167733';
    private const CLIENT_TYPE_PRIVATE = '179';
    private const CLIENT_TYPE_COMPANY = '181';
    private const COMPANY_NAME = 'UF_CRM_1762165567';
    private const COMPANY_NIP = 'UF_CRM_1762165608';
    private const PESEL = 'UF_CRM_DEAL_1763562597019';

    /** Rok podatkowy dla etykiet CP (dochód za poprzedni pełny rok kalendarzowy). */
    public static function taxYearLabel(): int
    {
        return ((int) date('Y')) - 1;
    }

    /** @return array{slug:string,formId:string,title:string,buttonCaption:string,fields:list<array<string,mixed>>}|null */
    public static function get(string $slug): ?array
    {
        $slug = trim($slug);
        if ($slug === '' || !preg_match('/^[a-z0-9\-]+$/', $slug)) {
            return null;
        }
        $path = CRM_ROOT . '/forms/program-forms/' . $slug . '.json';
        if (!is_file($path)) {
            return null;
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['fields']) || !is_array($data['fields'])) {
            return null;
        }
        $taxYear = (string) self::taxYearLabel();
        foreach ($data['fields'] as &$field) {
            if (!is_array($field)) {
                continue;
            }
            $label = (string) ($field['label'] ?? '');
            if (preg_match('/^DOCH[ÓO]D ZA ROK\s+\d{4}$/iu', $label)) {
                $field['label'] = 'DOCHÓD ZA ROK ' . $taxYear;
            }
        }
        unset($field);
        return $data;
    }

    public static function has(string $slug): bool
    {
        return self::get($slug) !== null;
    }

    /**
     * Nazwa pola z formularza Bitrix → klucz w custom_fields dealu.
     * DEAL_UF_CRM_… → UF_CRM_…; CONTACT_* → null (kontakt osobno).
     */
    public static function storageKey(string $formName): ?string
    {
        $formName = trim($formName);
        if ($formName === '' || str_starts_with($formName, 'section_')) {
            return null;
        }
        if (str_starts_with($formName, 'CONTACT_')) {
            return null;
        }
        if (str_starts_with($formName, 'DEAL_')) {
            return substr($formName, 5);
        }
        if (str_starts_with($formName, 'UF_')) {
            return $formName;
        }
        return null;
    }

    public static function isTextarea(array $field): bool
    {
        if (($field['type'] ?? '') !== 'string') {
            return false;
        }
        $label = (string) ($field['label'] ?? '');
        return (bool) preg_match('/informacje|opis|uwagi|notatk|komentarz|dokładka|szczegóły|szczegoly/iu', $label);
    }

    public static function isPartnerEmailField(string $storageKey): bool
    {
        return $storageKey === self::PARTNER_EMAIL || $storageKey === Config::partnerEmailField();
    }

    /**
     * @param array<string,mixed> $post
     * @param array<string,mixed> $user
     * @return array{
     *   client_name:string,
     *   client_email:string,
     *   client_phone:string,
     *   fields:array<string,mixed>,
     *   errors:list<string>,
     *   fieldErrors:array<string,string>
     * }
     */
    public static function collectFromPost(array $post, array $schema, array $user): array
    {
        $errors = [];
        $fieldErrors = [];
        $fields = [];
        $first = trim((string) ($post['CONTACT_NAME'] ?? ''));
        $last = trim((string) ($post['CONTACT_LAST_NAME'] ?? ''));
        $clientName = trim($first . ' ' . $last);
        if ($clientName === '') {
            $clientName = trim((string) ($post['client_name'] ?? ''));
        }
        $clientEmail = trim((string) ($post['CONTACT_EMAIL'] ?? $post['client_email'] ?? ''));
        $clientPhone = trim((string) ($post['CONTACT_PHONE'] ?? $post['client_phone'] ?? ''));
        $partnerEmail = strtolower(trim((string) ($user['email'] ?? '')));
        $partnerName = trim((string) ($user['display_name'] ?? $user['name'] ?? ''));

        // Typ klienta (AI): osoba prywatna → PESEL; firma → nazwa + NIP.
        $clientTypeRaw = trim((string) ($post['DEAL_' . self::CLIENT_TYPE] ?? $post[self::CLIENT_TYPE] ?? ''));
        $isPrivate = $clientTypeRaw === self::CLIENT_TYPE_PRIVATE;
        $isCompany = $clientTypeRaw === self::CLIENT_TYPE_COMPANY;

        $addError = static function (string $name, string $message) use (&$errors, &$fieldErrors): void {
            if (!isset($fieldErrors[$name])) {
                $fieldErrors[$name] = $message;
                $errors[] = $message;
            }
        };

        foreach ($schema['fields'] as $field) {
            $type = (string) ($field['type'] ?? '');
            $name = (string) ($field['name'] ?? '');
            $label = (string) ($field['label'] ?? $name);
            if ($type === 'layout' || $name === '') {
                continue;
            }
            if (str_starts_with($name, 'CONTACT_')) {
                $val = match ($name) {
                    'CONTACT_NAME' => $first !== '' ? $first : $clientName,
                    'CONTACT_LAST_NAME' => $last,
                    'CONTACT_EMAIL' => $clientEmail,
                    'CONTACT_PHONE' => $clientPhone,
                    default => trim((string) ($post[$name] ?? '')),
                };
                // Gdy jest tylko pełne client_name (API), nazwisko może być puste
                if ($name === 'CONTACT_LAST_NAME' && $last === '' && $clientName !== '' && $first === '') {
                    continue;
                }
                if (!empty($field['required']) && $val === '') {
                    $addError($name, 'Uzupełnij: ' . $label);
                    continue;
                }
                if ($val === '') {
                    continue;
                }
                if ($name === 'CONTACT_EMAIL' || $type === 'email') {
                    if (!filter_var($val, FILTER_VALIDATE_EMAIL)) {
                        $addError($name, 'Podaj prawidłowy e-mail (' . $label . ')');
                    }
                }
                if ($name === 'CONTACT_PHONE' || $type === 'phone') {
                    $digits = preg_replace('/\D+/', '', $val) ?? '';
                    if (strlen($digits) < 9) {
                        $addError($name, 'Podaj prawidłowy telefon (min. 9 cyfr)');
                    }
                }
                continue;
            }

            $key = self::storageKey($name);
            if ($key === null) {
                continue;
            }

            if (self::isPartnerEmailField($key)) {
                $fields[$key] = $partnerEmail;
                continue;
            }
            if ($key === self::PARTNER_NAME && trim((string) ($post[$name] ?? '')) === '' && $partnerName !== '') {
                $fields[$key] = $partnerName;
                continue;
            }

            // Wymagalność zależna od typu klienta (Osoba prywatna / Firma).
            $required = !empty($field['required']);
            if ($clientTypeRaw !== '') {
                if ($key === self::PESEL) {
                    $required = $isPrivate;
                }
                if ($key === self::COMPANY_NAME || $key === self::COMPANY_NIP) {
                    $required = $isCompany;
                }
            }

            $multiple = !empty($field['multiple']) || $type === 'checkbox';
            if ($multiple) {
                $raw = $post[$name] ?? [];
                if (!is_array($raw)) {
                    $raw = $raw === '' || $raw === null ? [] : [$raw];
                }
                $vals = [];
                foreach ($raw as $v) {
                    $s = trim((string) $v);
                    if ($s !== '') {
                        $vals[] = $s;
                    }
                }
                if ($required && $vals === []) {
                    $addError($name, 'Wybierz: ' . $label);
                }
                if ($vals !== []) {
                    $fields[$key] = $vals;
                }
                continue;
            }

            $val = trim((string) ($post[$name] ?? ''));
            if ($required && $val === '') {
                $addError($name, 'Uzupełnij: ' . $label);
                continue;
            }
            if ($val === '') {
                continue;
            }

            $formatErr = self::validateFieldFormat($field, $val);
            if ($formatErr !== null) {
                $addError($name, $formatErr);
                continue;
            }
            $fields[$key] = $val;
        }

        if ($clientName === '') {
            $addError('CONTACT_NAME', 'Podaj imię i nazwisko klienta');
        }
        if ($partnerEmail === '') {
            $addError('_partner', 'Brak e-maila partnera w sesji');
        }

        // Zawsze e-mail partnera z sesji (filtrowanie dealów)
        $fields[Config::partnerEmailField()] = $partnerEmail;
        if ($partnerName !== '' && empty($fields[self::PARTNER_NAME])) {
            $fields[self::PARTNER_NAME] = $partnerName;
        }

        return [
            'client_name' => $clientName,
            'client_email' => $clientEmail,
            'client_phone' => $clientPhone,
            'fields' => $fields,
            'errors' => $errors,
            'fieldErrors' => $fieldErrors,
        ];
    }

    /**
     * @param array<string,mixed> $field
     */
    public static function validateFieldFormat(array $field, string $val): ?string
    {
        $type = (string) ($field['type'] ?? '');
        $label = (string) ($field['label'] ?? ($field['name'] ?? 'pole'));
        $labelLower = mb_strtolower($label);

        if ($type === 'email') {
            return filter_var($val, FILTER_VALIDATE_EMAIL) ? null : 'Podaj prawidłowy e-mail (' . $label . ')';
        }
        if ($type === 'phone') {
            $digits = preg_replace('/\D+/', '', $val) ?? '';
            return strlen($digits) >= 9 ? null : 'Podaj prawidłowy telefon (min. 9 cyfr)';
        }
        if ($type === 'integer') {
            return preg_match('/^-?\d+$/', $val) ? null : 'Podaj liczbę całkowitą (' . $label . ')';
        }
        if (str_contains($labelLower, 'pesel')) {
            $err = Validators::assertPesel($val);
            return $err;
        }
        if (str_contains($labelLower, 'kod poczt') || str_contains($labelLower, 'kod-poczt')) {
            if (!preg_match('/^\d{2}-?\d{3}$/', $val)) {
                return 'Kod pocztowy w formacie 00-000';
            }
        }
        if (str_contains($labelLower, 'nip') && !str_contains($labelLower, 'pesel')) {
            $digits = preg_replace('/\D+/', '', $val) ?? '';
            if (strlen($digits) !== 10) {
                return 'NIP musi mieć 10 cyfr';
            }
        }
        return null;
    }

    /**
     * Katalog etykiet/enumów z formularzy Programy (podgląd pól dealu bez Bitrix).
     *
     * @return array<string,array{label:string,enums:array<string,string>}>
     */
    public static function fieldCatalog(?string $slug = null): array
    {
        static $cache = [];
        $key = $slug ?? '*';
        if (isset($cache[$key])) {
            return $cache[$key];
        }
        $slugs = $slug ? [$slug] : [];
        if ($slugs === []) {
            $dir = CRM_ROOT . '/forms/program-forms';
            foreach (glob($dir . '/*.json') ?: [] as $file) {
                $base = basename($file, '.json');
                if ($base !== '' && $base[0] !== '_') {
                    $slugs[] = $base;
                }
            }
        }
        $out = [];
        foreach ($slugs as $s) {
            $schema = self::get($s);
            if (!$schema) {
                continue;
            }
            foreach ($schema['fields'] as $field) {
                $name = (string) ($field['name'] ?? '');
                $storage = self::storageKey($name);
                if ($storage === null) {
                    continue;
                }
                $enums = [];
                foreach ($field['items'] ?? [] as $it) {
                    $v = (string) ($it['value'] ?? '');
                    if ($v !== '') {
                        $enums[$v] = (string) ($it['label'] ?? $v);
                    }
                }
                $prev = $out[$storage] ?? ['label' => '', 'enums' => []];
                $out[$storage] = [
                    'label' => (string) ($field['label'] ?? $prev['label']),
                    'enums' => $enums !== [] ? $enums : $prev['enums'],
                ];
            }
        }
        $cache[$key] = $out;
        return $out;
    }

    /**
     * Wartości do sticky form / prefill partnera.
     *
     * @param array<string,mixed> $post
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    public static function valuesForRender(array $schema, array $post, array $user): array
    {
        $out = $post;
        $partnerEmailKey = null;
        $partnerNameKey = null;
        foreach ($schema['fields'] as $field) {
            $name = (string) ($field['name'] ?? '');
            $key = self::storageKey($name);
            if ($key !== null && self::isPartnerEmailField($key)) {
                $partnerEmailKey = $name;
            }
            if ($key === self::PARTNER_NAME) {
                $partnerNameKey = $name;
            }
        }
        if ($partnerEmailKey && empty($out[$partnerEmailKey])) {
            $out[$partnerEmailKey] = (string) ($user['email'] ?? '');
        }
        if ($partnerNameKey && empty($out[$partnerNameKey])) {
            $out[$partnerNameKey] = (string) ($user['display_name'] ?? $user['name'] ?? '');
        }
        return $out;
    }
}
