<?php
declare(strict_types=1);

namespace Crm;

final class Pipelines
{
    /** @return list<array{slug:string,label:string,shortLabel:string,titles:list<string>,kind:string,group:string,canCreate:bool,canPublicForm:bool}> */
    public static function all(): array
    {
        return [
            // Pierwszy tytuł = tytuł nowych leadów; kolejne zostają dla zgodności ze starszymi danymi (EN).
            self::p('consulting', 'Doradztwo', ['Doradztwo ·', 'Consulting inquiry ·', 'Consulting ·'], 'list', 'featured', 'Doradztwo', true, true),
            self::p('workshops', 'Szkolenia', ['Szkolenia ·', 'Workshop inquiry ·', 'Workshops ·'], 'list', 'featured', 'Szkolenia', true, true),
            self::p('www', 'Leady ze stron WWW', ['WWW ·'], 'list', 'www', 'WWW', false, true),
            // Legacy / optional pipelines kept for import compatibility (hidden from primary create UI).
            self::p('czyste-powietrze', 'Czyste Powietrze', ['Wypełniony formularz CRM "Czyste Powietrze GA"'], 'checklist', 'more', null, false, false),
            self::p('energetyka', 'Energetyka', ['Wypełniony formularz CRM "Energetyka"', 'Energetyka ·'], 'list', 'more', null, false, false),
            self::p('ai', 'AI', ['Wypełniony formularz CRM "AI GA"', 'AI ·'], 'list', 'more', 'AI', false, false),
            self::p('bse', 'BSE', ['Wypełniony formularz CRM "BSE"'], 'list', 'more', null, false, false),
            self::p('step', 'STEP', ['Wypełniony formularz CRM "STEP"', 'STEP ·'], 'list', 'more', 'STEP', false, false),
            self::p('inne', 'Inne', ['Inne ·', 'Other ·'], 'list', 'more', 'Inne', false, false),
            self::p('partnerstwo', 'Partnerstwo', ['Partnerstwo ·', 'Partnership inquiry ·'], 'list', 'more', 'Partnerstwo', false, false),
            self::p('lead-sms', 'Leady SMS', ['New SMS lead'], 'list', 'more', 'SMS', false, false),
            self::p('lead-mail', 'Leady e-mail', ['New email lead'], 'list', 'more', 'E-mail', false, false),
        ];
    }

    /** @param list<string> $titles */
    private static function p(
        string $slug,
        string $label,
        array $titles,
        string $kind = 'list',
        string $group = 'more',
        ?string $short = null,
        bool $canCreate = false,
        bool $canPublicForm = false
    ): array {
        return [
            'slug' => $slug,
            'label' => $label,
            'shortLabel' => $short ?? $label,
            'titles' => $titles,
            'kind' => $kind,
            'group' => $group,
            'canCreate' => $canCreate,
            'canPublicForm' => $canPublicForm,
            'createTitle' => $titles[0] ?? '',
        ];
    }

    public static function get(?string $slug): array
    {
        foreach (self::all() as $p) {
            if ($p['slug'] === $slug) {
                return $p;
            }
        }
        return self::all()[0];
    }

    public static function exists(string $slug): bool
    {
        foreach (self::all() as $p) {
            if ($p['slug'] === $slug) {
                return true;
            }
        }
        return false;
    }

    public static function isPublicFormSlug(string $slug): bool
    {
        if ($slug === 'www') {
            return true;
        }
        if (!self::exists($slug)) {
            return false;
        }
        return !empty(self::get($slug)['canPublicForm']);
    }

    /**
     * Pipeline widoczne w nawigacji — aktywne programy (canCreate).
     *
     * @return list<array{slug:string,label:string,shortLabel:string,titles:list<string>,kind:string,group:string,canCreate:bool,canPublicForm:bool}>
     */
    public static function forNav(): array
    {
        return array_values(array_filter(
            self::all(),
            static fn (array $p): bool => !empty($p['canCreate']) || ($p['group'] ?? '') === 'featured'
        ));
    }

    /** @return list<array> */
    public static function featured(): array
    {
        return array_values(array_filter(
            self::all(),
            static fn (array $p): bool => ($p['group'] ?? '') === 'featured'
        ));
    }

    /** @return list<string> */
    public static function allTitles(): array
    {
        $titles = [];
        foreach (self::all() as $p) {
            foreach ($p['titles'] as $t) {
                $titles[$t] = true;
            }
        }
        return array_keys($titles);
    }

    /**
     * Prefix titles end with " ·" so real WWW leads ("WWW · partner.example.com/oferta") match pipeline title "WWW ·".
     *
     * @param list<string>|null $titles
     * @param list<mixed> $params
     */
    public static function sqlTitleClause(string $column, ?array $titles, array &$params): string
    {
        if ($titles === null || $titles === []) {
            return '';
        }
        foreach (self::all() as $pipeline) {
            if ($titles === $pipeline['titles']) {
                return ' AND (' . self::sqlPipelinePredicate($column, $pipeline['slug'], $params) . ')';
            }
        }
        return ' AND (' . self::sqlRawTitles($column, $titles, $params) . ')';
    }

    private static function sqlRawTitles(string $column, array $titles, array &$params): string
    {
        $parts = [];
        foreach ($titles as $t) {
            $t = (string) $t;
            if ($t === '') {
                continue;
            }
            if (str_ends_with($t, ' ·')) {
                $parts[] = 'substr(COALESCE(' . $column . ", ''), 1, ?) = ?";
                $params[] = mb_strlen($t);
                $params[] = $t;
            } else {
                $parts[] = 'COALESCE(' . $column . ", '') = ?";
                $params[] = $t;
            }
        }
        if ($parts === []) {
            return '0=1';
        }
        return '(' . implode(' OR ', $parts) . ')';
    }

    /** Match old STEP captures without rewriting lead IDs, history or ownership. */
    private static function legacyStepTitles(): array
    {
        return ['Energetyka · step.example.com', 'AI · step.example.com', 'WWW · step.example.com'];
    }

    private static function sqlLegacyStep(string $column, array &$params): string
    {
        $parts = [];
        foreach (self::legacyStepTitles() as $title) {
            $parts[] = '(COALESCE(' . $column . ", '') = ? OR substr(COALESCE(" . $column . ", ''), 1, ?) = ?)";
            array_push($params, $title, mb_strlen($title . '/'), $title . '/');
        }
        return '(' . implode(' OR ', $parts) . ')';
    }

    private static function sqlPipelinePredicate(string $column, string $slug, array &$params): string
    {
        if ($slug === 'inne') {
            $known = [];
            foreach (self::all() as $pipeline) {
                if ($pipeline['slug'] !== 'inne') {
                    $known[] = self::sqlPipelinePredicate($column, $pipeline['slug'], $params);
                }
            }
            return 'NOT (' . implode(' OR ', $known) . ')';
        }
        $match = self::sqlRawTitles($column, self::get($slug)['titles'], $params);
        if ($slug === 'step') {
            $match = '(' . $match . ' OR ' . self::sqlLegacyStep($column, $params) . ')';
        } elseif (in_array($slug, ['ai', 'energetyka', 'www'], true)) {
            $match = '(' . $match . ' AND NOT ' . self::sqlLegacyStep($column, $params) . ')';
        }
        return $match;
    }

    public static function titleMatches(?string $title, array $pipeline): bool
    {
        return self::slugForTitle($title) === ($pipeline['slug'] ?? '');
    }

    private static function rawTitleMatches(?string $title, array $pipeline): bool
    {
        $title = (string) $title;
        foreach ($pipeline['titles'] ?? [] as $t) {
            $t = (string) $t;
            if ($t === '') {
                continue;
            }
            if ($title === $t) {
                return true;
            }
            if (str_ends_with($t, ' ·') && str_starts_with($title, $t)) {
                return true;
            }
        }
        return false;
    }

    public static function slugForTitleOrNull(?string $title): ?string
    {
        $title = (string) $title;
        foreach (self::legacyStepTitles() as $legacy) {
            if ($title === $legacy || str_starts_with($title, $legacy . '/')) {
                return 'step';
            }
        }
        foreach (self::all() as $p) {
            if (self::rawTitleMatches($title, $p)) {
                return $p['slug'];
            }
        }
        return null;
    }

    public static function slugForTitle(?string $title): string
    {
        return self::slugForTitleOrNull($title) ?? 'inne';
    }

    /**
     * @param array<string,int> $titleCounts
     * @return array<string,int> slug => count
     */
    public static function countsBySlugFromTitles(array $titleCounts): array
    {
        $counts = [];
        foreach (self::all() as $p) {
            $counts[$p['slug']] = 0;
        }
        foreach ($titleCounts as $title => $c) {
            $slug = self::slugForTitle((string) $title);
            $counts[$slug] = ($counts[$slug] ?? 0) + (int) $c;
        }
        return $counts;
    }

    public static function dealAppHref(
        ?string $title,
        int $dealId,
        ?string $partnerEmail = null,
        bool $comments = false
    ): string {
        $slug = self::slugForTitle($title);
        $href = '/deals/' . $slug . '?deal=' . $dealId;
        if ($comments) {
            $href .= '&comments=1';
        }
        return $href;
    }

    public static function displayFormName(?string $title): string
    {
        $title = (string) $title;
        $title = preg_replace('/^Wypełniony formularz CRM "/', '', $title) ?? $title;
        $title = preg_replace('/"$/', '', $title) ?? $title;
        $title = preg_replace('/ GA$/', '', $title) ?? $title;
        return trim($title);
    }
}
