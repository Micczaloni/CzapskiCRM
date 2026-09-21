<?php
declare(strict_types=1);

namespace Crm;

final class StageLabels
{
    private const CZYSTE = [
        'C1:NEW' => 'Etap 1 - zgłoszenie',
        'C1:PREPARATION' => 'Etap 2 - zbieranie danych',
        'C1:PREPAYMENT_INVOICE' => 'Etap 3 - zaliczka DB',
        'C1:EXECUTING' => 'Etap 4 - dostarczenie dokumentów',
        'C1:FINAL_INVOICE' => 'Etap 5 - realizacja',
        'C1:WON' => 'Etap 6 - rozliczenie',
        'C1:LOSE' => 'Etap 7 - odrzucone',
        'C4:NEW' => 'Etap 1 - zgłoszenie',
        'C4:PREPARATION' => 'Etap 2 - zbieranie danych',
        'C4:PREPAYMENT_INVOICE' => 'Etap 3 - zaliczka DB',
        'C4:EXECUTING' => 'Etap 4 - dostarczenie dokumentów',
        'C4:FINAL_INVOICE' => 'Etap 5 - realizacja',
        'C4:WON' => 'Etap 6 - rozliczenie',
        'C4:LOSE' => 'Etap 7 - odrzucone',
    ];

    private const OBROT = [
        'C5:NEW' => 'Etap 1 - Wizyta i Formularz',
        'C5:PREPARATION' => 'Etap 2 - Oferta',
        'C5:PREPAYMENT_INVOICE' => 'Etap 3 - Umowa',
        'C5:EXECUTING' => 'Etap 4 - Rozliczenie',
        'C5:WON' => 'Zakończone pomyślnie',
        'C5:LOSE' => 'Odrzucone',
        'C8:NEW' => 'Etap 1 - Wizyta i Formularz',
        'C8:PREPARATION' => 'Etap 2 - Oferta',
        'C8:PREPAYMENT_INVOICE' => 'Etap 3 - Umowa',
        'C8:EXECUTING' => 'Etap 4 - Rozliczenie',
        'C8:WON' => 'Zakończone pomyślnie',
        'C8:LOSE' => 'Odrzucone',
    ];

    private const PROJEKTY = [
        'C3:NEW' => 'Etap 1 - Dokumenty i Formularz',
        'C3:PREPARATION' => 'Etap 2 - Oferta',
        'C3:PREPAYMENT_INVOICE' => 'Etap 3 - Umowa',
        'C3:EXECUTING' => 'Etap 4 - Rozliczenie',
        'C3:WON' => 'Zakończone pomyślnie',
        'C3:LOSE' => 'Odrzucone',
        'C6:NEW' => 'Etap 1 - Dokumenty i Formularz',
        'C6:PREPARATION' => 'Etap 2 - Oferta',
        'C6:PREPAYMENT_INVOICE' => 'Etap 3 - Umowa',
        'C6:EXECUTING' => 'Etap 4 - Rozliczenie',
        'C6:WON' => 'Zakończone pomyślnie',
        'C6:LOSE' => 'Odrzucone',
    ];

    private const MOJ_PRAD = [
        'C16:NEW' => 'Etap 1 - Zgłoszenie / audyt PV',
        'C16:PREPARATION' => 'Etap 2 - Oferta',
        'C16:UC_86HAC3' => 'Etap 3 - Umowa',
        'C16:PREPAYMENT_INVOICE' => 'Etap 4 - Montaż',
        'C16:PREPAYMENT_INVOIC' => 'Etap 4 - Montaż',
        'C16:EXECUTING' => 'Etap 5 - Rozliczenie',
        'C16:WON' => 'Zakończone pomyślnie',
        'C16:LOSE' => 'Odrzucone',
    ];

    private const GENERIC = [
        'NEW' => 'Nowy',
        'PREPARATION' => 'Przygotowanie',
        'PREPAYMENT_INVOICE' => 'Faktura zaliczkowa',
        'PREPAYMENT_INVOIC' => 'Faktura zaliczkowa',
        'EXECUTING' => 'W realizacji',
        'FINAL_INVOICE' => 'Faktura końcowa',
        'WON' => 'Wygrany',
        'LOSE' => 'Odrzucone',
        'LOST' => 'Odrzucone',
        'IN_PROCESS' => 'W toku',
        'PROCESSED' => 'Zrealizowany',
        'JUNK' => 'Nieudany',
    ];

    private const FILTERS = [
        'czyste-powietrze' => [
            ['id' => 'C1:NEW', 'title' => 'Etap 1', 'subtitle' => 'zgłoszenie'],
            ['id' => 'C1:PREPARATION', 'title' => 'Etap 2', 'subtitle' => 'zbieranie danych'],
            ['id' => 'C1:PREPAYMENT_INVOICE', 'title' => 'Etap 3', 'subtitle' => 'zaliczka DB'],
            ['id' => 'C1:EXECUTING', 'title' => 'Etap 4', 'subtitle' => 'dokumenty'],
            ['id' => 'C1:FINAL_INVOICE', 'title' => 'Etap 5', 'subtitle' => 'realizacja'],
            ['id' => 'C1:WON', 'title' => 'Etap 6', 'subtitle' => 'rozliczenie'],
            ['id' => 'C1:LOSE', 'title' => 'Etap 7', 'subtitle' => 'odrzucone'],
        ],
        'obrot-energia' => [
            ['id' => 'C5:NEW', 'title' => 'Etap 1', 'subtitle' => 'wizyta i formularz'],
            ['id' => 'C5:PREPARATION', 'title' => 'Etap 2', 'subtitle' => 'oferta'],
            ['id' => 'C5:PREPAYMENT_INVOICE', 'title' => 'Etap 3', 'subtitle' => 'umowa'],
            ['id' => 'C5:EXECUTING', 'title' => 'Etap 4', 'subtitle' => 'rozliczenie'],
            ['id' => 'C5:WON', 'title' => 'Zakończone', 'subtitle' => 'pomyślnie'],
            ['id' => 'C5:LOSE', 'title' => 'Odrzucone', 'subtitle' => 'nieudane'],
        ],
        'projekty' => [
            ['id' => 'C3:NEW', 'title' => 'Etap 1', 'subtitle' => 'dokumenty'],
            ['id' => 'C3:PREPARATION', 'title' => 'Etap 2', 'subtitle' => 'oferta'],
            ['id' => 'C3:PREPAYMENT_INVOICE', 'title' => 'Etap 3', 'subtitle' => 'umowa'],
            ['id' => 'C3:EXECUTING', 'title' => 'Etap 4', 'subtitle' => 'rozliczenie'],
            ['id' => 'C3:WON', 'title' => 'Zakończone', 'subtitle' => 'pomyślnie'],
            ['id' => 'C3:LOSE', 'title' => 'Odrzucone', 'subtitle' => 'nieudane'],
        ],
        'moj-prad' => [
            ['id' => 'C16:NEW', 'title' => 'Etap 1', 'subtitle' => 'zgłoszenie / audyt'],
            ['id' => 'C16:PREPARATION', 'title' => 'Etap 2', 'subtitle' => 'oferta'],
            ['id' => 'C16:UC_86HAC3', 'title' => 'Etap 3', 'subtitle' => 'umowa'],
            ['id' => 'C16:PREPAYMENT_INVOIC', 'title' => 'Etap 4', 'subtitle' => 'montaż'],
            ['id' => 'C16:EXECUTING', 'title' => 'Etap 5', 'subtitle' => 'rozliczenie'],
            ['id' => 'C16:WON', 'title' => 'Zakończone', 'subtitle' => 'pomyślnie'],
            ['id' => 'C16:LOSE', 'title' => 'Odrzucone', 'subtitle' => 'nieudane'],
        ],
        'www' => [
            ['id' => 'NEW', 'title' => 'Nowe', 'subtitle' => 'wpłynęło'],
            ['id' => 'IN_PROCESS', 'title' => 'Kontakt', 'subtitle' => 'rozmowa'],
            ['id' => 'PREPARATION', 'title' => 'Oferta', 'subtitle' => 'wysłana'],
            ['id' => 'EXECUTING', 'title' => 'W toku', 'subtitle' => 'realizacja'],
            ['id' => 'WON', 'title' => 'Wygrane', 'subtitle' => 'sukces'],
            ['id' => 'LOSE', 'title' => 'Odrzucone', 'subtitle' => 'nieudane'],
        ],
        'ai' => [
            ['id' => 'NEW', 'title' => 'Nowe', 'subtitle' => 'wpłynęło'],
            ['id' => 'IN_PROCESS', 'title' => 'Kontakt', 'subtitle' => 'rozmowa'],
            ['id' => 'PREPARATION', 'title' => 'Oferta', 'subtitle' => 'wysłana'],
            ['id' => 'EXECUTING', 'title' => 'W toku', 'subtitle' => 'realizacja'],
            ['id' => 'WON', 'title' => 'Wygrane', 'subtitle' => 'sukces'],
            ['id' => 'LOSE', 'title' => 'Odrzucone', 'subtitle' => 'nieudane'],
        ],
        'consulting' => [
            ['id' => 'NEW', 'title' => 'Nowe', 'subtitle' => 'wpłynęło'],
            ['id' => 'IN_PROCESS', 'title' => 'Kontakt', 'subtitle' => 'rozmowa'],
            ['id' => 'PREPARATION', 'title' => 'Oferta', 'subtitle' => 'wysłana'],
            ['id' => 'EXECUTING', 'title' => 'W toku', 'subtitle' => 'realizacja'],
            ['id' => 'WON', 'title' => 'Wygrane', 'subtitle' => 'sukces'],
            ['id' => 'LOSE', 'title' => 'Odrzucone', 'subtitle' => 'nieudane'],
        ],
        'workshops' => [
            ['id' => 'NEW', 'title' => 'Nowe', 'subtitle' => 'wpłynęło'],
            ['id' => 'IN_PROCESS', 'title' => 'Kontakt', 'subtitle' => 'rozmowa'],
            ['id' => 'PREPARATION', 'title' => 'Oferta', 'subtitle' => 'wysłana'],
            ['id' => 'EXECUTING', 'title' => 'W toku', 'subtitle' => 'realizacja'],
            ['id' => 'WON', 'title' => 'Wygrane', 'subtitle' => 'sukces'],
            ['id' => 'LOSE', 'title' => 'Odrzucone', 'subtitle' => 'nieudane'],
        ],
        'energetyka' => [
            ['id' => 'NEW', 'title' => 'Nowe', 'subtitle' => 'wpłynęło'],
            ['id' => 'IN_PROCESS', 'title' => 'Kontakt', 'subtitle' => 'rozmowa'],
            ['id' => 'PREPARATION', 'title' => 'Oferta', 'subtitle' => 'wysłana'],
            ['id' => 'EXECUTING', 'title' => 'W toku', 'subtitle' => 'realizacja'],
            ['id' => 'WON', 'title' => 'Wygrane', 'subtitle' => 'sukces'],
            ['id' => 'LOSE', 'title' => 'Odrzucone', 'subtitle' => 'nieudane'],
        ],
        'bse' => [
            ['id' => 'NEW', 'title' => 'Nowe', 'subtitle' => 'wpłynęło'],
            ['id' => 'IN_PROCESS', 'title' => 'Kontakt', 'subtitle' => 'rozmowa'],
            ['id' => 'PREPARATION', 'title' => 'Oferta', 'subtitle' => 'wysłana'],
            ['id' => 'EXECUTING', 'title' => 'W toku', 'subtitle' => 'realizacja'],
            ['id' => 'WON', 'title' => 'Wygrane', 'subtitle' => 'sukces'],
            ['id' => 'LOSE', 'title' => 'Odrzucone', 'subtitle' => 'nieudane'],
        ],
    ];

    private const WWW = [
        'NEW' => 'Nowe',
        'IN_PROCESS' => 'Kontakt',
        'PREPARATION' => 'Oferta',
        'EXECUTING' => 'W toku',
        'WON' => 'Wygrane',
        'LOSE' => 'Odrzucone',
        'LOST' => 'Odrzucone',
        'JUNK' => 'Odrzucone',
    ];

    public static function format(?string $stageId, ?string $pipelineSlug = null): string
    {
        if (!$stageId) {
            return '-';
        }
        $id = trim($stageId);
        $byPipe = [
            'czyste-powietrze' => self::CZYSTE,
            'obrot-energia' => self::OBROT,
            'projekty' => self::PROJEKTY,
            'moj-prad' => self::MOJ_PRAD,
            'www' => self::WWW,
            'ai' => self::WWW,
            'consulting' => self::WWW,
            'workshops' => self::WWW,
            'energetyka' => self::WWW,
            'bse' => self::WWW,
            'step' => self::WWW,
            'inne' => self::WWW,
        ];
        if ($pipelineSlug && isset($byPipe[$pipelineSlug][$id])) {
            return $byPipe[$pipelineSlug][$id];
        }
        if ($pipelineSlug && in_array($pipelineSlug, ['www', 'ai', 'consulting', 'workshops', 'energetyka', 'bse', 'step', 'inne'], true)) {
            $bareWww = str_contains($id, ':') ? explode(':', $id, 2)[1] : $id;
            if (isset(self::WWW[$bareWww])) {
                return self::WWW[$bareWww];
            }
        }
        $all = self::CZYSTE + self::OBROT + self::PROJEKTY + self::MOJ_PRAD;
        if (isset($all[$id])) {
            return $all[$id];
        }
        $bare = str_contains($id, ':') ? explode(':', $id, 2)[1] : $id;
        return self::GENERIC[$bare] ?? $bare;
    }

    /** @param list<string|null> $stageIds @return list<array{id:string,title:string,subtitle:string}> */
    public static function filtersFromDeals(array $stageIds, ?string $pipelineSlug = null): array
    {
        $present = array_values(array_unique(array_filter(array_map(
            static fn ($x) => $x ? (string) $x : null,
            $stageIds
        ))));
        $bare = static fn (string $id): string => str_contains($id, ':') ? explode(':', $id, 2)[1] : $id;
        $predefined = $pipelineSlug ? (self::FILTERS[in_array($pipelineSlug, ['step', 'inne'], true) ? 'ai' : $pipelineSlug] ?? []) : [];
        $chips = [];
        $used = [];
        foreach ($predefined as $chip) {
            $match = null;
            foreach ($present as $id) {
                if ($id === $chip['id'] || $bare($id) === $bare($chip['id'])) {
                    $match = $id;
                    break;
                }
            }
            $id = $match ?? $chip['id'];
            $chips[] = ['id' => $id, 'title' => $chip['title'], 'subtitle' => $chip['subtitle']];
            $used[$id] = true;
        }
        foreach ($present as $id) {
            if (isset($used[$id])) {
                continue;
            }
            $label = self::format($id, $pipelineSlug);
            $parts = explode(' - ', $label, 2);
            $chips[] = ['id' => $id, 'title' => $parts[0] ?: $label, 'subtitle' => $parts[1] ?? ''];
        }
        return $chips;
    }

    /** @return list<array{id:string,title:string,subtitle:string}> */
    public static function columnsForPipeline(string $slug): array
    {
        if (in_array($slug, ['step', 'inne'], true)) {
            return self::FILTERS['ai'];
        }
        if (isset(self::FILTERS[$slug])) {
            return self::FILTERS[$slug];
        }
        return [
            ['id' => 'NEW', 'title' => 'Nowy', 'subtitle' => ''],
            ['id' => 'PREPARATION', 'title' => 'Przygotowanie', 'subtitle' => ''],
            ['id' => 'PREPAYMENT_INVOICE', 'title' => 'Oferta / zaliczka', 'subtitle' => ''],
            ['id' => 'EXECUTING', 'title' => 'W realizacji', 'subtitle' => ''],
            ['id' => 'WON', 'title' => 'Wygrany', 'subtitle' => ''],
            ['id' => 'LOSE', 'title' => 'Odrzucone', 'subtitle' => ''],
        ];
    }

    /** Whitelist stage_id dla kanban / API (dokładny id kolumny albo ten sam „bare” STAGE). */
    public static function isAllowedStage(string $stageId, string $pipelineSlug): bool
    {
        $stageId = trim($stageId);
        if ($stageId === '' || strlen($stageId) > 64) {
            return false;
        }
        if (!preg_match('/^[A-Za-z0-9:_-]+$/', $stageId)) {
            return false;
        }
        $bare = static fn (string $id): string => str_contains($id, ':') ? explode(':', $id, 2)[1] : $id;
        $stageBare = $bare($stageId);
        foreach (self::columnsForPipeline($pipelineSlug) as $col) {
            $cid = (string) ($col['id'] ?? '');
            if ($cid === $stageId || $bare($cid) === $stageBare) {
                return true;
            }
        }
        $maps = [
            'czyste-powietrze' => self::CZYSTE,
            'obrot-energia' => self::OBROT,
            'projekty' => self::PROJEKTY,
            'moj-prad' => self::MOJ_PRAD,
            'www' => self::WWW,
        ];
        if (isset($maps[$pipelineSlug][$stageId])) {
            return true;
        }
        return isset(self::GENERIC[$stageBare]);
    }
}
