<?php
declare(strict_types=1);

namespace Crm;

final class Checklist
{
    /** @return array<int, array{label:string, fields:array<string,string>}> */
    public static function stages(): array
    {
        return [
            1 => [
                'label' => 'ETAP 1',
                'fields' => [
                    'UF_CRM_1764063823' => 'Ankieta część I',
                    'UF_CRM_1764063863' => 'Prognoza Dotacji wg Kalkulatora',
                    'UF_CRM_1764063924' => 'Umowa Audytowa',
                    'UF_CRM_1764063959' => 'Zaświadczenia o dochodach - GOPS',
                    'UF_CRM_1764064047' => 'Zostawianie Załączników (zgody)',
                    'UF_CRM_1764064089' => 'Wgranie na dysk',
                ],
            ],
            2 => [
                'label' => 'ETAP 2',
                'fields' => [
                    'UF_CRM_1764064106' => 'Zaświadczenie o dochodach z GOPS',
                    'UF_CRM_1764064122' => 'Ankieta Techniczna cz.2',
                    'UF_CRM_1764064137' => 'Pełnomocnictwo Notarialne',
                    'UF_CRM_1764064155' => 'Podpisanie Załączników',
                    'UF_CRM_1764064174' => 'Pełnomocnictwo do podpisywania umów',
                    'UF_CRM_1764064189' => 'Umowa Funduszowa',
                    'UF_CRM_1764064203' => 'Umowa Handlowa',
                    'UF_CRM_1764064216' => 'Wgranie na dysk',
                ],
            ],
            3 => [
                'label' => 'ZALICZKA DB',
                'fields' => [
                    'UF_CRM_1764064230' => 'ODEBRANA ZALICZKA DB',
                ],
            ],
            4 => [
                'label' => 'ETAP 3',
                'fields' => [
                    'UF_CRM_1764064246' => 'Dostarczenie Oryginału umów',
                    'UF_CRM_1764064260' => 'Dyspozycje zaliczki nr 1',
                    'UF_CRM_1764064273' => 'Dyspozycje zaliczki nr 2',
                ],
            ],
            5 => [
                'label' => 'REALIZACJA',
                'fields' => [
                    'UF_CRM_1764064287' => 'Realizacja',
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
        return in_array($value, ['1', 1, 'Y', 'y', 'true', 'yes', true], true);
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
                $isAnkieta = $fieldId === 'UF_CRM_1764064122';
                $items[] = [
                    'fieldId' => $fieldId,
                    'label' => $label,
                    'checked' => self::isTruthy($fields[$fieldId] ?? null),
                    'disabled' => !$unlocked || $isAnkieta,
                    'isAnkieta' => $isAnkieta,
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
        $statuses = [
            1 => 'C1:NEW',
            2 => 'C1:PREPARATION',
            3 => 'C1:PREPAYMENT_INVOICE',
            4 => 'C1:EXECUTING',
            5 => 'C1:FINAL_INVOICE',
        ];
        for ($stage = 5; $stage >= 1; $stage--) {
            $stageFields = array_keys(self::stages()[$stage]['fields'] ?? []);
            foreach ($stageFields as $f) {
                if (self::isTruthy($fields[$f] ?? null)) {
                    return $statuses[$stage];
                }
            }
        }
        return $statuses[1];
    }
}
