<?php
declare(strict_types=1);

namespace Crm;

final class DealFields
{
    private const ADMIN_NOTE = 'UF_CRM_1738748190';
    private const PARTNER_EMAIL = 'UF_CRM_PARTNER_EMAIL';
    private const NEW_MSG = 'UF_CRM_1764076685';

    /** @return list<string> */
    private static function excludedIds(): array
    {
        return array_values(array_unique(array_merge(
            Checklist::allFieldIds(),
            [self::ADMIN_NOTE, self::NEW_MSG, self::PARTNER_EMAIL, 'UF_CRM_1751465677', 'UF_CRM_1751466143', 'UF_CRM_1751530854']
        )));
    }

    /** @param array<string,mixed> $fields @param list<array<string,mixed>> $schema */
    public static function formatUf(array $fields, array $schema, bool $includeEmpty = false): array
    {
        $schemaMap = [];
        foreach ($schema as $row) {
            $fid = (string) ($row['field_id'] ?? '');
            if ($fid !== '') {
                $schemaMap[$fid] = $row;
            }
        }
        $excluded = array_flip(self::excludedIds());
        $catalog = ProgramForms::fieldCatalog();
        $out = [];
        foreach ($fields as $id => $raw) {
            if (!is_string($id)) {
                continue;
            }
            $isPvMeta = $id === PvChecklist::KWP_FIELD
                || in_array($id, ['COMPANY_NIP', 'COMPANY_NAME', 'COMPANY_REGON', 'COMPANY_ADDRESS'], true);
            if (!$isPvMeta && !str_starts_with($id, 'UF_')) {
                continue;
            }
            if (str_starts_with($id, 'PV_CL_')) {
                continue;
            }
            if (isset($excluded[$id]) || self::isFileLike($raw)) {
                continue;
            }
            if (!$includeEmpty && self::isEmpty($raw)) {
                continue;
            }
            $meta = $schemaMap[$id] ?? null;
            $cat = $catalog[$id] ?? null;
            $label = ($meta['field_label'] ?? '') !== '' && ($meta['field_label'] ?? '') !== $id
                ? (string) $meta['field_label']
                : (($cat['label'] ?? '') !== '' ? (string) $cat['label'] : self::humanize($id));
            if ($id === PvChecklist::KWP_FIELD) {
                $label = 'Moc instalacji (kWp)';
            }
            $label = match ($id) {
                'COMPANY_NIP' => 'NIP firmy',
                'COMPANY_NAME' => 'Nazwa firmy',
                'COMPANY_REGON' => 'REGON',
                'COMPANY_ADDRESS' => 'Adres firmy (CEIDG/VAT)',
                default => $label,
            };
            $enumMap = self::parseEnumMap(isset($meta['enum_values']) ? (string) $meta['enum_values'] : null);
            if ($enumMap === [] && !empty($cat['enums'])) {
                $enumMap = $cat['enums'];
            }
            if ($enumMap !== []) {
                $display = self::mapEnum($raw, $enumMap);
            } elseif (is_array($raw)) {
                $display = implode(', ', array_map(static fn ($v) => is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE), $raw));
            } elseif (str_contains($id, 'DATE') || (is_string($raw) && preg_match('/^\d{4}-\d{2}-\d{2}/', $raw))) {
                $display = self::formatDateish($raw);
            } else {
                $display = (string) $raw;
            }
            $out[] = ['id' => $id, 'label' => $label, 'value' => $display, 'raw' => $raw];
        }
        usort($out, static fn ($a, $b) => strcoll((string) $a['label'], (string) $b['label']));
        return $out;
    }

    /** @param array<string,mixed> $fields @param list<array<string,mixed>> $schema */
    public static function buildEditable(array $fields, array $schema, bool $includeAdminNote = false): array
    {
        $schemaMap = [];
        foreach ($schema as $row) {
            $fid = (string) ($row['field_id'] ?? '');
            if ($fid !== '') {
                $schemaMap[$fid] = $row;
            }
        }
        $out = [];
        foreach (self::formatUf($fields, $schema) as $u) {
            if ($includeAdminNote && $u['id'] === self::ADMIN_NOTE) {
                continue;
            }
            $meta = $schemaMap[$u['id']] ?? null;
            $enumMap = self::parseEnumMap(isset($meta['enum_values']) ? (string) $meta['enum_values'] : null);
            if ($enumMap !== []) {
                $raw = $u['raw'];
                $value = is_array($raw) ? (string) ($raw[0] ?? '') : (string) ($raw ?? '');
                $options = [['value' => '', 'label' => '-']];
                foreach ($enumMap as $val => $lab) {
                    $options[] = ['value' => (string) $val, 'label' => (string) $lab];
                }
                $out[] = ['name' => $u['id'], 'label' => $u['label'], 'type' => 'select', 'value' => $value, 'options' => $options];
                continue;
            }
            if (is_array($u['raw']) || (is_object($u['raw']) && $u['raw'] !== null)) {
                continue;
            }
            $str = $u['raw'] === null ? '' : (string) $u['raw'];
            $out[] = [
                'name' => $u['id'],
                'label' => $u['label'],
                'type' => mb_strlen($str) > 90 ? 'textarea' : 'text',
                'value' => $str,
            ];
        }
        $out[] = [
            'name' => 'COMMENTS',
            'label' => 'Uwagi do leada',
            'type' => 'textarea',
            'value' => $fields['COMMENTS'] ?? '',
            'placeholder' => 'Notatki…',
        ];
        if ($includeAdminNote) {
            $out[] = [
                'name' => self::ADMIN_NOTE,
                'label' => 'Uwaga administratora',
                'type' => 'textarea',
                'value' => $fields[self::ADMIN_NOTE] ?? '',
            ];
        }
        return $out;
    }

    /** @param array<string,true> $blocked */
    public static function isEditableKey(string $key, array $blocked): bool
    {
        if ($key === 'COMMENTS' || $key === PvChecklist::KWP_FIELD) {
            return true;
        }
        if (in_array($key, ['COMPANY_NIP', 'COMPANY_NAME', 'COMPANY_REGON', 'COMPANY_ADDRESS'], true)) {
            return true;
        }
        if (str_starts_with($key, 'PV_CL_')) {
            return false;
        }
        if (!str_starts_with($key, 'UF_')) {
            return false;
        }
        return !isset($blocked[$key]);
    }

    /** @return array<string,true> */
    public static function defaultBlocked(bool $allowAdminNote = false): array
    {
        $blocked = array_merge(
            Checklist::allFieldIds(),
            PvChecklist::allFieldIds(),
            [self::PARTNER_EMAIL, 'TITLE', 'STAGE_ID', 'CATEGORY_ID']
        );
        if (!$allowAdminNote) {
            $blocked[] = self::ADMIN_NOTE;
        }
        return array_fill_keys($blocked, true);
    }

    private static function isEmpty(mixed $value): bool
    {
        if ($value === null || $value === false) {
            return true;
        }
        if ($value === 0 || $value === '0') {
            return false;
        }
        if (is_string($value) && trim($value) === '') {
            return true;
        }
        return is_array($value) && $value === [];
    }

    private static function isFileLike(mixed $raw): bool
    {
        if (!is_array($raw) || $raw === []) {
            return false;
        }
        $first = $raw[0] ?? null;
        return is_array($first) && (isset($first['downloadUrl']) || isset($first['showUrl']));
    }

    /** @return array<string,string> */
    private static function parseEnumMap(?string $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        $parsed = json_decode($raw, true);
        if (!is_array($parsed)) {
            return [];
        }
        $out = [];
        if (array_is_list($parsed)) {
            foreach ($parsed as $item) {
                if (!is_array($item) || !isset($item['ID'])) {
                    continue;
                }
                $out[(string) $item['ID']] = (string) ($item['VALUE'] ?? $item['ID']);
            }
            return $out;
        }
        foreach ($parsed as $k => $v) {
            if (is_string($v)) {
                $out[(string) $k] = $v;
            } elseif (is_array($v) && isset($v['VALUE'])) {
                $out[(string) $k] = (string) $v['VALUE'];
            }
        }
        return $out;
    }

    /** @param array<string,string> $enumMap */
    private static function mapEnum(mixed $value, array $enumMap): string
    {
        if (is_array($value)) {
            return implode(', ', array_map(static function ($v) use ($enumMap) {
                $key = (string) $v;
                return $enumMap[$key] ?? $enumMap[(string) (int) $key] ?? $key;
            }, $value));
        }
        $key = (string) $value;
        return $enumMap[$key] ?? $enumMap[(string) (int) $key] ?? $key;
    }

    private static function formatDateish(mixed $value): string
    {
        $s = (string) $value;
        $ts = strtotime($s);
        if ($ts !== false && (str_contains($s, 'T') || preg_match('/^\d{4}-\d{2}-\d{2}/', $s))) {
            return date('d.m.Y', $ts);
        }
        return $s;
    }

    private static function formatDateTimeish(mixed $value): string
    {
        $s = (string) $value;
        $ts = strtotime($s);
        if ($ts === false) {
            return $s;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/', $s) || str_contains($s, 'T')) {
            return date('d.m.Y H:i', $ts);
        }
        return date('d.m.Y', $ts);
    }

    private static function humanize(string $id): string
    {
        return preg_replace('/^UF_CRM_(LEAD_)?/', 'Pole ', $id) ?? $id;
    }

    /** @return array<string,string> */
    public static function allKnownFieldLabels(): array
    {
        static $map = null;
        if ($map !== null) {
            return $map;
        }
        $map = [
            'COMPANY_NIP' => 'NIP firmy',
            'COMPANY_NAME' => 'Nazwa firmy',
            'COMPANY_REGON' => 'REGON',
            'COMPANY_ADDRESS' => 'Adres firmy (CEIDG/VAT)',
            'COMMENTS' => 'Uwagi do leada',
            'contact.name' => 'Imię i nazwisko klienta',
            'contact.phone' => 'Telefon klienta',
            'contact.email' => 'E-mail klienta',
            'stage_id' => 'Etap',
            'title' => 'Tytuł leada',
            'lose_reason' => 'Powód odrzucenia',
            'offer_price' => 'Cena oferty',
            'offer_power' => 'Moc instalacji (kWp)',
            'offer_terms' => 'Warunki oferty',
            'next_contact_at' => 'Kolejny kontakt',
            'task.created' => 'Zadanie (dodane)',
            'task.status' => 'Zadanie (status)',
            'task.deleted' => 'Zadanie (usunięte)',
            'timeline.add' => 'Aktywność (dodana)',
            'timeline.deleted' => 'Aktywność (usunięta)',
            PvChecklist::KWP_FIELD => 'Moc instalacji (kWp)',
        ];
        foreach (Checklist::stages() as $stage) {
            foreach ($stage['fields'] as $id => $label) {
                $map[$id] = $label;
            }
        }
        foreach (PvChecklist::stages() as $stage) {
            foreach ($stage['fields'] as $id => $label) {
                $map[$id] = $label;
            }
        }
        return $map;
    }

    /** Klucze pól z danymi wrażliwymi (PESEL itd.) — szyfrowane w custom_fields. */
    public static function sensitiveFieldIds(): array
    {
        return [
            'UF_CRM_DEAL_1763562597019', // Pesel (formularz AI / programy)
        ];
    }

    public static function isSensitiveFieldId(string $fieldId): bool
    {
        if (in_array($fieldId, self::sensitiveFieldIds(), true)) {
            return true;
        }
        $cat = ProgramForms::fieldCatalog()[$fieldId] ?? null;
        $label = mb_strtolower((string) ($cat['label'] ?? ''));
        return str_contains($label, 'pesel') || str_contains(mb_strtolower($fieldId), 'pesel');
    }

    /**
     * Szyfruj wartości wrażliwe przed zapisem do SQLite (CRMD…).
     *
     * @param array<string,mixed> $fields
     * @return array<string,mixed>
     */
    public static function sealSensitiveFields(array $fields): array
    {
        if (!AtRestCrypto::enabled()) {
            return $fields;
        }
        foreach ($fields as $k => $v) {
            if (!is_string($k) || !self::isSensitiveFieldId($k)) {
                continue;
            }
            if (!is_string($v) || $v === '' || str_starts_with($v, 'CRMD')) {
                continue;
            }
            $fields[$k] = AtRestCrypto::sealString($v);
        }
        return $fields;
    }

    /**
     * Odszyfruj wartości wrażliwe przy odczycie (legacy plaintext przechodzi bez zmian).
     *
     * @param array<string,mixed> $fields
     * @return array<string,mixed>
     */
    public static function openSensitiveFields(array $fields): array
    {
        foreach ($fields as $k => $v) {
            if (!is_string($v) || $v === '') {
                continue;
            }
            if (str_starts_with($v, 'CRMD') || (is_string($k) && self::isSensitiveFieldId($k))) {
                $fields[$k] = AtRestCrypto::openString($v);
            }
        }
        return $fields;
    }

    /** HMAC PESEL do wyszukiwania duplikatów bez LIKE na plaintext. */
    public static function peselHash(?string $pesel): ?string
    {
        $norm = preg_replace('/\D+/', '', (string) $pesel) ?? '';
        if (strlen($norm) !== 11) {
            return null;
        }
        return hash_hmac('sha256', $norm, Config::sessionSecret() . '|pesel-v1');
    }

    /** Wyciągnij PESEL z pól (już odszyfrowanych lub plaintext). */
    public static function extractPesel(array $fields): ?string
    {
        foreach ($fields as $k => $v) {
            if (!is_string($k) || !self::isSensitiveFieldId($k)) {
                continue;
            }
            if (!is_string($v) || $v === '') {
                continue;
            }
            $plain = str_starts_with($v, 'CRMD') ? AtRestCrypto::openString($v) : $v;
            $digits = preg_replace('/\D+/', '', $plain) ?? '';
            if (strlen($digits) === 11) {
                return $digits;
            }
        }
        return null;
    }

    /** @param array<string,array<string,mixed>> $schemaMap */
    public static function historyFieldLabel(string $fieldId, array $schemaMap = []): string
    {
        if ($fieldId === '_created' || $fieldId === 'deal_created') {
            return 'Utworzenie leada';
        }
        if ($fieldId === 'partner_email' || $fieldId === Config::partnerEmailField()) {
            return 'Przypisanie (partner)';
        }
        $known = self::allKnownFieldLabels();
        if (isset($known[$fieldId])) {
            return $known[$fieldId];
        }
        $meta = $schemaMap[$fieldId] ?? null;
        $schemaLabel = trim((string) ($meta['field_label'] ?? ''));
        if ($schemaLabel !== '' && $schemaLabel !== $fieldId) {
            return $schemaLabel;
        }
        $cat = ProgramForms::fieldCatalog()[$fieldId] ?? null;
        if (is_array($cat) && ($cat['label'] ?? '') !== '') {
            return (string) $cat['label'];
        }
        return self::humanize($fieldId);
    }

    /** @param array<string,array<string,mixed>> $schemaMap */
    public static function historyValueDisplay(string $fieldId, ?string $value, ?string $pipeline = null, array $schemaMap = []): string
    {
        if ($value === null || trim($value) === '') {
            return '—';
        }
        if ($fieldId === 'stage_id' || $fieldId === 'STAGE_ID') {
            return StageLabels::format($value, $pipeline);
        }
        if ($fieldId === 'next_contact_at') {
            return self::formatDateTimeish($value);
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $value)) {
            return self::formatDateish($value);
        }
        if (in_array($fieldId, Checklist::allFieldIds(), true) || str_starts_with($fieldId, 'PV_CL_')) {
            return Checklist::isTruthy($value) ? 'Tak' : 'Nie';
        }
        $meta = $schemaMap[$fieldId] ?? null;
        $enumMap = self::parseEnumMap(isset($meta['enum_values']) ? (string) $meta['enum_values'] : null);
        if ($enumMap === []) {
            $cat = ProgramForms::fieldCatalog()[$fieldId] ?? null;
            if (is_array($cat) && !empty($cat['enums'])) {
                $enumMap = $cat['enums'];
            }
        }
        if ($enumMap !== []) {
            $key = (string) $value;
            return $enumMap[$key] ?? $enumMap[(string) (int) $key] ?? $key;
        }
        if (str_contains($fieldId, 'DATE') && !preg_match('/^\d{4}-\d{2}-\d{2}/', $value)) {
            return self::formatDateish($value);
        }
        return $value;
    }
}
