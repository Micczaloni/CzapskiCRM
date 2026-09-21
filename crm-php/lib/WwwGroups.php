<?php
declare(strict_types=1);

/**
 * @deprecated Używaj WwwSources — kategorie A/B zastąpione mapowaniem źródło→użytkownik.
 */
namespace Crm;

final class WwwGroups
{
    public static function migrate(): void
    {
        WwwSources::migrate();
    }

    public static function normalizeId(?string $id): string
    {
        $id = strtolower(trim((string) $id));
        return in_array($id, ['a', 'b'], true) ? $id : '';
    }
}
