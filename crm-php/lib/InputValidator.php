<?php
declare(strict_types=1);

namespace Crm;

/**
 * Walidacja i sanityzacja wejść API.
 *
 * Użycie:
 *   $v = InputValidator::schema([
 *       'email'    => ['type' => 'email', 'required' => true],
 *       'role'     => ['type' => 'enum',  'values' => ['admin','handlowiec','koordynator','partner']],
 *       'limit'    => ['type' => 'int',   'min' => 1, 'max' => 500],
 *       'body'     => ['type' => 'string','maxlen' => 5000],
 *   ], $body);
 *   if (!$v['ok']) json_response(['ok' => false, 'error' => $v['error']], 400);
 *
 * @return array{ok:bool, data:array<string,mixed>, error?:string, field?:string}
 */
final class InputValidator
{
    /**
     * Waliduj tablicę wejściową według schematu.
     *
     * Typy pól:
     *   string  – tekstowy; opcje: required, minlen, maxlen, pattern (regex)
     *   int     – całkowity; opcje: required, min, max
     *   float   – zmiennoprzecinkowy; opcje: required, min, max
     *   bool    – boolean (true/false/1/0/"1"/"0")
     *   email   – adres e-mail (FILTER_VALIDATE_EMAIL)
     *   enum    – wartość z listy; wymaga: values (array<string>)
     *   array   – tablica; opcje: maxCount, itemType (string|int|email)
     *   url     – URL z https:// lub http://
     *   date    – data YYYY-MM-DD
     *   phone   – numer telefonu (E.164 lub lokalne PL)
     *   hex64   – 64-znakowy ciąg hex (klucze kryptograficzne)
     *
     * @param array<string, array<string, mixed>> $schema
     * @param array<string, mixed>                $input
     * @return array{ok:bool, data:array<string,mixed>, error?:string, field?:string}
     */
    public static function schema(array $schema, array $input): array
    {
        $data = [];
        foreach ($schema as $field => $rules) {
            $required = !empty($rules['required']);
            $raw      = $input[$field] ?? null;
            $type     = (string) ($rules['type'] ?? 'string');

            // Pola nieobowiązkowe — brak = null i skip
            if ($raw === null || $raw === '') {
                if ($required) {
                    return self::fail("Pole '{$field}' jest wymagane.", $field);
                }
                $data[$field] = $rules['default'] ?? null;
                continue;
            }

            $result = self::validateField($field, $raw, $type, $rules);
            if (!$result['ok']) {
                return $result;
            }
            $data[$field] = $result['value'];
        }

        // Odrzuć nieznane pola (strict mode opcjonalnie)
        return ['ok' => true, 'data' => $data];
    }

    /**
     * Skrócony helper — waliduje jeden parametr GET/POST.
     * @param array<string, mixed> $rules
     * @return array{ok:bool, value:mixed, error?:string}
     */
    public static function field(string $name, mixed $raw, array $rules): array
    {
        $type = (string) ($rules['type'] ?? 'string');
        $result = self::validateField($name, $raw, $type, $rules);
        if (!$result['ok']) {
            return ['ok' => false, 'value' => null, 'error' => $result['error'] ?? 'Nieprawidłowe dane'];
        }
        return ['ok' => true, 'value' => $result['value']];
    }

    /**
     * Sprawdź czy ciąg tekstowy nie przekracza limitu długości.
     * Używane do globalnych limitów na polach komentarzy / opisów.
     */
    public static function assertMaxLen(string $value, int $max, string $fieldName = 'pole'): ?string
    {
        if (mb_strlen($value) > $max) {
            return "Pole '{$fieldName}' przekracza maksymalną długość {$max} znaków (podano " . mb_strlen($value) . ").";
        }
        return null;
    }

    // ── Walidacja pliku / uploadu ────────────────────────────────────────────

    /**
     * Waliduje upload pliku: rozmiar + MIME + rozszerzenie.
     *
     * @param array{name:string,type:string,tmp_name:string,error:int,size:int} $file
     * @param array{maxBytes?:int, allowedMime?:string[], allowedExt?:string[]} $rules
     * @return array{ok:bool, error?:string}
     */
    public static function upload(array $file, array $rules = []): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $errors = [
                UPLOAD_ERR_INI_SIZE   => 'Plik przekracza limit serwera (upload_max_filesize)',
                UPLOAD_ERR_FORM_SIZE  => 'Plik przekracza limit formularza',
                UPLOAD_ERR_PARTIAL    => 'Plik wgrany częściowo',
                UPLOAD_ERR_NO_FILE    => 'Brak pliku',
                UPLOAD_ERR_NO_TMP_DIR => 'Brak katalogu tymczasowego',
                UPLOAD_ERR_CANT_WRITE => 'Nie można zapisać pliku',
                UPLOAD_ERR_EXTENSION  => 'Upload zablokowany przez rozszerzenie PHP',
            ];
            $code = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
            return self::fail($errors[$code] ?? "Błąd uploadu (kod {$code})");
        }

        // Weryfikacja rozmiaru
        $maxBytes = (int) ($rules['maxBytes'] ?? 20 * 1024 * 1024); // domyślnie 20 MB
        $size     = (int) ($file['size'] ?? 0);
        if ($size <= 0 || $size > $maxBytes) {
            return self::fail(sprintf('Plik jest zbyt duży (max %s MB)', round($maxBytes / 1024 / 1024, 1)));
        }

        // Weryfikacja MIME przez finfo (nie ufaj $_FILES['type'])
        $tmpName = (string) ($file['tmp_name'] ?? '');
        if (!is_uploaded_file($tmpName)) {
            return self::fail('Nieprawidłowy plik uploadu');
        }

        $allowedMime = $rules['allowedMime'] ?? self::defaultAllowedMime();
        $detectedMime = null;
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $detected = finfo_file($finfo, $tmpName);
                finfo_close($finfo);
                $detectedMime = $detected !== false ? $detected : null;
            }
        }
        if ($detectedMime !== null && !in_array($detectedMime, $allowedMime, true)) {
            return self::fail("Niedozwolony typ pliku: {$detectedMime}. Dozwolone: " . implode(', ', $allowedMime));
        }

        // Weryfikacja rozszerzenia
        $allowedExt = $rules['allowedExt'] ?? null;
        if ($allowedExt !== null) {
            $origName = strtolower((string) ($file['name'] ?? ''));
            $ext      = pathinfo($origName, PATHINFO_EXTENSION);
            if (!in_array($ext, $allowedExt, true)) {
                return self::fail("Niedozwolone rozszerzenie: .{$ext}. Dozwolone: " . implode(', ', $allowedExt));
            }
        }

        return ['ok' => true];
    }

    /** @return string[] */
    private static function defaultAllowedMime(): array
    {
        return [
            'application/pdf',
            'image/jpeg', 'image/png', 'image/gif', 'image/webp',
            'text/plain', 'text/csv',
            'application/vnd.ms-excel',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/zip',
        ];
    }

    // ── Prywatna logika walidacji ────────────────────────────────────────────

    /**
     * @param array<string, mixed> $rules
     * @return array{ok:bool, value?:mixed, error?:string, field?:string}
     */
    private static function validateField(string $field, mixed $raw, string $type, array $rules): array
    {
        return match ($type) {
            'string'  => self::vString($field, $raw, $rules),
            'int'     => self::vInt($field, $raw, $rules),
            'float'   => self::vFloat($field, $raw, $rules),
            'bool'    => self::vBool($field, $raw),
            'email'   => self::vEmail($field, $raw, $rules),
            'enum'    => self::vEnum($field, $raw, $rules),
            'array'   => self::vArray($field, $raw, $rules),
            'url'     => self::vUrl($field, $raw, $rules),
            'date'    => self::vDate($field, $raw),
            'phone'   => self::vPhone($field, $raw),
            'hex64'   => self::vHex64($field, $raw),
            default   => self::fail("Nieznany typ walidacji '{$type}' dla pola '{$field}'", $field),
        };
    }

    /** @param array<string,mixed> $rules */
    private static function vString(string $f, mixed $v, array $rules): array
    {
        $s     = is_string($v) ? $v : (string) $v;
        $minlen = isset($rules['minlen']) ? (int) $rules['minlen'] : 0;
        $maxlen = isset($rules['maxlen']) ? (int) $rules['maxlen'] : 65535;
        $len   = mb_strlen($s);
        if ($len < $minlen) {
            return self::fail("Pole '{$f}' jest za krótkie (min. {$minlen} znaków)", $f);
        }
        if ($len > $maxlen) {
            return self::fail("Pole '{$f}' jest za długie (max {$maxlen} znaków, podano {$len})", $f);
        }
        if (isset($rules['pattern']) && is_string($rules['pattern'])) {
            if (!preg_match($rules['pattern'], $s)) {
                $msg = isset($rules['pattern_msg']) ? (string) $rules['pattern_msg'] : "Pole '{$f}' ma nieprawidłowy format";
                return self::fail($msg, $f);
            }
        }
        return ['ok' => true, 'value' => $s];
    }

    /** @param array<string,mixed> $rules */
    private static function vInt(string $f, mixed $v, array $rules): array
    {
        if (!is_numeric($v) || strpos((string) $v, '.') !== false) {
            return self::fail("Pole '{$f}' musi być liczbą całkowitą", $f);
        }
        $i = (int) $v;
        if (isset($rules['min']) && $i < (int) $rules['min']) {
            return self::fail("Pole '{$f}' musi być ≥ {$rules['min']}", $f);
        }
        if (isset($rules['max']) && $i > (int) $rules['max']) {
            return self::fail("Pole '{$f}' musi być ≤ {$rules['max']}", $f);
        }
        return ['ok' => true, 'value' => $i];
    }

    /** @param array<string,mixed> $rules */
    private static function vFloat(string $f, mixed $v, array $rules): array
    {
        if (!is_numeric($v)) {
            return self::fail("Pole '{$f}' musi być liczbą", $f);
        }
        $fl = (float) $v;
        if (isset($rules['min']) && $fl < (float) $rules['min']) {
            return self::fail("Pole '{$f}' musi być ≥ {$rules['min']}", $f);
        }
        if (isset($rules['max']) && $fl > (float) $rules['max']) {
            return self::fail("Pole '{$f}' musi być ≤ {$rules['max']}", $f);
        }
        return ['ok' => true, 'value' => $fl];
    }

    private static function vBool(string $f, mixed $v): array
    {
        if (in_array($v, [true, false, 1, 0, '1', '0', 'true', 'false'], true)) {
            return ['ok' => true, 'value' => in_array($v, [true, 1, '1', 'true'], true)];
        }
        return self::fail("Pole '{$f}' musi być wartością logiczną (true/false/1/0)", $f);
    }

    /** @param array<string,mixed> $rules */
    private static function vEmail(string $f, mixed $v, array $rules): array
    {
        $s = strtolower(trim((string) $v));
        if (strlen($s) > 254 || !filter_var($s, FILTER_VALIDATE_EMAIL)) {
            return self::fail("Pole '{$f}' musi być prawidłowym adresem e-mail", $f);
        }
        $maxlen = isset($rules['maxlen']) ? (int) $rules['maxlen'] : 254;
        if (strlen($s) > $maxlen) {
            return self::fail("Pole '{$f}' jest za długie (max {$maxlen})", $f);
        }
        return ['ok' => true, 'value' => $s];
    }

    /** @param array<string,mixed> $rules */
    private static function vEnum(string $f, mixed $v, array $rules): array
    {
        $values = is_array($rules['values'] ?? null) ? $rules['values'] : [];
        $s      = (string) $v;
        if (!in_array($s, $values, true)) {
            return self::fail("Pole '{$f}' ma niedozwoloną wartość '{$s}'. Dozwolone: " . implode(', ', $values), $f);
        }
        return ['ok' => true, 'value' => $s];
    }

    /** @param array<string,mixed> $rules */
    private static function vArray(string $f, mixed $v, array $rules): array
    {
        if (!is_array($v)) {
            return self::fail("Pole '{$f}' musi być tablicą", $f);
        }
        $max = isset($rules['maxCount']) ? (int) $rules['maxCount'] : 500;
        if (count($v) > $max) {
            return self::fail("Pole '{$f}' zawiera zbyt wiele elementów (max {$max})", $f);
        }
        $itemType = (string) ($rules['itemType'] ?? 'string');
        $clean    = [];
        foreach ($v as $i => $item) {
            if ($itemType === 'int') {
                if (!is_numeric($item)) {
                    return self::fail("Element {$i} pola '{$f}' musi być liczbą całkowitą", $f);
                }
                $clean[] = (int) $item;
            } elseif ($itemType === 'email') {
                $s = strtolower(trim((string) $item));
                if (!filter_var($s, FILTER_VALIDATE_EMAIL)) {
                    return self::fail("Element {$i} pola '{$f}' musi być prawidłowym e-mailem", $f);
                }
                $clean[] = $s;
            } else {
                $clean[] = (string) $item;
            }
        }
        return ['ok' => true, 'value' => $clean];
    }

    /** @param array<string,mixed> $rules */
    private static function vUrl(string $f, mixed $v, array $rules): array
    {
        $s = trim((string) $v);
        $maxlen = isset($rules['maxlen']) ? (int) $rules['maxlen'] : 2048;
        if (strlen($s) > $maxlen) {
            return self::fail("Pole '{$f}' jest za długie (max {$maxlen})", $f);
        }
        if (!filter_var($s, FILTER_VALIDATE_URL) || !preg_match('/^https?:\/\//i', $s)) {
            return self::fail("Pole '{$f}' musi być prawidłowym URL (https:// lub http://)", $f);
        }
        return ['ok' => true, 'value' => $s];
    }

    private static function vDate(string $f, mixed $v): array
    {
        $s = trim((string) $v);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
            return self::fail("Pole '{$f}' musi być datą w formacie YYYY-MM-DD", $f);
        }
        $d = \DateTime::createFromFormat('Y-m-d', $s);
        if ($d === false || $d->format('Y-m-d') !== $s) {
            return self::fail("Pole '{$f}' zawiera nieprawidłową datę", $f);
        }
        return ['ok' => true, 'value' => $s];
    }

    private static function vPhone(string $f, mixed $v): array
    {
        $s = trim((string) $v);
        // E.164 lub polskie: 9 cyfr zaczynające się od +48 lub bez prefiksu
        if (!preg_match('/^\+?[0-9\s\-]{7,20}$/', $s) || !preg_match('/[0-9]{7,}/', $s)) {
            return self::fail("Pole '{$f}' musi być prawidłowym numerem telefonu", $f);
        }
        return ['ok' => true, 'value' => $s];
    }

    private static function vHex64(string $f, mixed $v): array
    {
        $s = trim((string) $v);
        if (strlen($s) !== 64 || !ctype_xdigit($s)) {
            return self::fail("Pole '{$f}' musi być 64-znakowym ciągiem hex (32 bajty)", $f);
        }
        return ['ok' => true, 'value' => $s];
    }

    /**
     * @return array{ok:false, data:array<string,mixed>, error:string, field?:string, value?:mixed}
     */
    private static function fail(string $msg, ?string $field = null): array
    {
        $r = ['ok' => false, 'data' => [], 'error' => $msg];
        if ($field !== null) {
            $r['field'] = $field;
        }
        return $r;
    }
}
