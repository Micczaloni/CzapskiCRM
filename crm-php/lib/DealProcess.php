<?php
declare(strict_types=1);

namespace Crm;

/** Routing checklisty CP vs PV wg dealu. */
final class DealProcess
{
    public static function kind(?array $deal): string
    {
        if (!$deal) {
            return 'none';
        }
        if (PvChecklist::appliesToDeal($deal)) {
            return 'pv';
        }
        $slug = Pipelines::slugForTitle($deal['title'] ?? null);
        if ($slug === 'czyste-powietrze') {
            return 'cp';
        }
        return 'none';
    }

    /** @return list<string> */
    public static function allFieldIds(?array $deal): array
    {
        return match (self::kind($deal)) {
            'pv' => PvChecklist::allFieldIds(),
            'cp' => Checklist::allFieldIds(),
            default => [],
        };
    }

    /**
     * @param array<string,mixed> $fields
     * @return list<array<string,mixed>>
     */
    public static function build(?array $deal, array $fields): array
    {
        return match (self::kind($deal)) {
            'pv' => PvChecklist::build($fields),
            'cp' => Checklist::build($fields),
            default => [],
        };
    }

    /** @param array<string,mixed> $fields */
    public static function determineStage(?array $deal, array $fields): string
    {
        return match (self::kind($deal)) {
            'pv' => PvChecklist::determineStage($fields),
            'cp' => Checklist::determineStage($fields),
            default => (string) ($deal['stage_id'] ?? 'NEW'),
        };
    }

    public static function isStageUnlocked(?array $deal, int $stageNo, array $fields): bool
    {
        return match (self::kind($deal)) {
            'pv' => PvChecklist::isStageUnlocked($stageNo, $fields),
            'cp' => Checklist::isStageUnlocked($stageNo, $fields),
            default => true,
        };
    }

    /** @return array<int, array{label:string,fields:array<string,string>}> */
    public static function stages(?array $deal): array
    {
        return match (self::kind($deal)) {
            'pv' => PvChecklist::stages(),
            'cp' => Checklist::stages(),
            default => [],
        };
    }
}
