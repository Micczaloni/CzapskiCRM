<?php
declare(strict_types=1);

namespace Crm;

/** Zamknięty katalog powodów odrzucenia leada WWW (analityka bez fragmentacji). */
final class WwwLoseReasons
{
    /** @var list<string> */
    public const ALL = [
        'Nie odbiera',
        'Nie zainteresowany',
        'Za drogo',
        'Konkurencja',
        'Błędny numer',
        'Spam / test',
        'Inne',
    ];

    /** @return list<string> */
    public static function all(): array
    {
        return self::ALL;
    }

    /**
     * Normalizuje powód: enum albo „Inne: …”.
     */
    public static function normalize(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return 'Inne';
        }
        foreach (self::ALL as $known) {
            if (strcasecmp($raw, $known) === 0) {
                return $known;
            }
        }
        if (preg_match('/^inne\s*:/iu', $raw) === 1) {
            return mb_substr($raw, 0, 200);
        }
        return 'Inne: ' . mb_substr($raw, 0, 190);
    }

    /** Klucz do agregacji (bez wariantów „Inne: …” → „Inne”). */
    public static function bucket(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '') {
            return '(bez powodu)';
        }
        foreach (self::ALL as $known) {
            if (strcasecmp($reason, $known) === 0) {
                return $known;
            }
        }
        if (preg_match('/^inne\b/iu', $reason) === 1) {
            return 'Inne';
        }
        return mb_substr($reason, 0, 80);
    }
}
