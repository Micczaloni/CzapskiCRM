<?php
declare(strict_types=1);

namespace Crm;

/**
 * Proces sprzedaży + montażu PV (Mój Prąd).
 * Checklisty lokalne (PV_CL_*) - bez zależności od Bitrix UF.
 */
final class PvChecklist
{
    public const KWP_FIELD = 'PV_KWP';
    public const COMMISSION_DONE = 'PV_CL_COMMISSION';

    /** @return array<int, array{label:string,fields:array<string,string>}> */
    public static function stages(): array
    {
        return [
            1 => [
                'label' => '1. ZGŁOSZENIE / AUDYT',
                'fields' => [
                    'PV_CL_AUDIT' => 'Audyt PV (dane nieruchomości)',
                    'PV_CL_PHOTO_ROOF' => 'Zdjęcia dachu',
                    'PV_CL_PHOTO_METER' => 'Zdjęcia licznika',
                    'PV_CL_PHOTO_AREA' => 'Zdjęcia otoczenia',
                    'PV_CL_USAGE' => 'Dane zużycia / taryfa',
                ],
            ],
            2 => [
                'label' => '2. OFERTA',
                'fields' => [
                    'PV_CL_OFFER_SENT' => 'Oferta wysłana',
                    'PV_CL_OFFER_OK' => 'Oferta zaakceptowana',
                    'PV_CL_KWP_SET' => 'Moc instalacji (kWp) ustalona',
                ],
            ],
            3 => [
                'label' => '3. UMOWA',
                'fields' => [
                    'PV_CL_CONTRACT' => 'Umowa podpisana',
                    'PV_CL_DEPOSIT' => 'Zaliczka / płatność startowa',
                ],
            ],
            4 => [
                'label' => '4. MONTAŻ',
                'fields' => [
                    'PV_CL_INSTALL_DATE' => 'Termin montażu ustalony',
                    'PV_CL_INSTALL_DONE' => 'Montaż wykonany',
                    'PV_CL_PROTOCOL' => 'Protokół odbioru',
                    'PV_CL_OSD' => 'Zgłoszenie / przyłączenie OSD',
                ],
            ],
            5 => [
                'label' => '5. ROZLICZENIE',
                'fields' => [
                    self::COMMISSION_DONE => 'Prowizja partnerska rozliczona',
                ],
            ],
        ];
    }

    /** @return list<string> */
    public static function allFieldIds(): array
    {
        $ids = [];
        foreach (self::stages() as $stage) {
            foreach (array_keys($stage['fields']) as $id) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    public static function isTruthy(mixed $value): bool
    {
        return Checklist::isTruthy($value);
    }

    /** @param array<string,mixed> $fields */
    public static function isStageComplete(int $stageNo, array $fields): bool
    {
        $stage = self::stages()[$stageNo] ?? null;
        if (!$stage) {
            return false;
        }
        foreach (array_keys($stage['fields']) as $fieldId) {
            if (!self::isTruthy($fields[$fieldId] ?? null)) {
                return false;
            }
        }
        return true;
    }

    /** @param array<string,mixed> $fields */
    public static function isStageUnlocked(int $stageNo, array $fields): bool
    {
        if ($stageNo <= 1) {
            return true;
        }
        for ($i = 1; $i < $stageNo; $i++) {
            if (!self::isStageComplete($i, $fields)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<string,mixed> $fields
     * @return list<array{n:int,label:string,unlocked:bool,complete:bool,items:list<array{fieldId:string,label:string,checked:bool,disabled:bool,isAnkieta:bool}>}>
     */
    public static function build(array $fields): array
    {
        $out = [];
        foreach (self::stages() as $n => $stage) {
            $unlocked = self::isStageUnlocked($n, $fields);
            $complete = self::isStageComplete($n, $fields);
            $items = [];
            foreach ($stage['fields'] as $fieldId => $label) {
                $items[] = [
                    'fieldId' => $fieldId,
                    'label' => $label,
                    'checked' => self::isTruthy($fields[$fieldId] ?? null),
                    'disabled' => !$unlocked,
                    'isAnkieta' => false,
                ];
            }
            $out[] = [
                'n' => $n,
                'label' => $stage['label'],
                'unlocked' => $unlocked,
                'complete' => $complete,
                'items' => $items,
            ];
        }
        return $out;
    }

    /** @param array<string,mixed> $fields */
    public static function determineStage(array $fields): string
    {
        $map = [
            1 => 'C16:NEW',
            2 => 'C16:PREPARATION',
            3 => 'C16:UC_86HAC3',
            4 => 'C16:PREPAYMENT_INVOIC',
            5 => 'C16:EXECUTING',
        ];
        for ($stage = 5; $stage >= 1; $stage--) {
            if (self::isStageComplete($stage, $fields)) {
                return $stage < 5 ? $map[$stage + 1] : $map[5];
            }
            foreach (array_keys(self::stages()[$stage]['fields'] ?? []) as $f) {
                if (self::isTruthy($fields[$f] ?? null)) {
                    return $map[$stage];
                }
            }
        }
        return $map[1];
    }

    /** @param array<string,mixed>|null $deal */
    public static function appliesToDeal(?array $deal): bool
    {
        if (!$deal) {
            return false;
        }
        $slug = Pipelines::slugForTitle($deal['title'] ?? null);
        return $slug === 'moj-prad';
    }
}
