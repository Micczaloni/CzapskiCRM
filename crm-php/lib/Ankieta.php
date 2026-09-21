<?php
declare(strict_types=1);

namespace Crm;

final class Ankieta
{
    /** @var list<string>|null */
    private static ?array $allowed = null;

    private const ARRAY_FIELDS = [
        'UF_CRM_1764081843',
        'UF_CRM_1764083497',
        'UF_CRM_1764086835',
        'UF_CRM_1764086848',
        'UF_CRM_1764086886',
        'UF_CRM_1764086895',
        'UF_CRM_1764086920',
        'UF_CRM_1764086949',
        'UF_CRM_1764086954',
        'UF_CRM_1764083837',
        'UF_CRM_1764083971',
        'UF_CRM_1764085271',
    ];

    /** @return list<string> */
    public static function allowedFields(): array
    {
        if (self::$allowed !== null) {
            return self::$allowed;
        }
        $file = CRM_ROOT . '/assets/ankieta/allowed-fields.json';
        if (is_file($file)) {
            $data = json_decode((string) file_get_contents($file), true);
            if (is_array($data)) {
                self::$allowed = array_values(array_unique(array_merge(
                    array_map('strval', $data),
                    ['UF_CRM_1764064122']
                )));
                return self::$allowed;
            }
        }
        // fallback: checkbox ankiety + kilka pól
        self::$allowed = ['UF_CRM_1764064122'];
        return self::$allowed;
    }

    public static function isAllowed(string $field): bool
    {
        return in_array($field, self::allowedFields(), true);
    }

    public static function isArrayField(string $field): bool
    {
        return in_array($field, self::ARRAY_FIELDS, true);
    }

    /**
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public static function sanitizePayload(array $body): array
    {
        $fields = [];
        foreach ($body as $k => $v) {
            $key = is_string($k) && str_ends_with($k, '[]') ? substr($k, 0, -2) : (string) $k;
            if (!self::isAllowed($key)) {
                continue;
            }
            if ($v === null || $v === '') {
                continue;
            }
            if (self::isArrayField($key)) {
                $fields[$key] = is_array($v) ? array_map('strval', $v) : [strval($v)];
            } else {
                $fields[$key] = is_array($v) ? implode(', ', array_map('strval', $v)) : strval($v);
            }
        }
        $fields['UF_CRM_1764064122'] = '1';
        return $fields;
    }

    public static function formHtml(): string
    {
        $file = CRM_ROOT . '/assets/ankieta/form.html';
        return is_file($file) ? (string) file_get_contents($file) : '<p>Brak formularza ankiety.</p>';
    }
}
