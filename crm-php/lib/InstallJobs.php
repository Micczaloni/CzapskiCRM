<?php
declare(strict_types=1);

namespace Crm;

/** Harmonogram montażu / ekip (lokalny, bez Google Calendar). */
final class InstallJobs
{
    public const STATUSES = [
        'planned' => 'Zaplanowany',
        'confirmed' => 'Potwierdzony',
        'in_progress' => 'W trakcie',
        'done' => 'Wykonany',
        'cancelled' => 'Anulowany',
    ];

    /** @return list<string> */
    public static function statusIds(): array
    {
        return array_keys(self::STATUSES);
    }

    public static function statusLabel(string $status): string
    {
        return self::STATUSES[$status] ?? $status;
    }

    /**
     * @param array{
     *   deal_id?:int|null,
     *   title:string,
     *   scheduled_at:string,
     *   status?:string,
     *   crew?:string,
     *   address?:string,
     *   notes?:string,
     *   created_by?:string
     * } $data
     */
    public static function create(array $data): int
    {
        $status = (string) ($data['status'] ?? 'planned');
        if (!isset(self::STATUSES[$status])) {
            $status = 'planned';
        }
        $scheduled = self::normalizeDateTime((string) ($data['scheduled_at'] ?? ''));
        if ($scheduled === null) {
            throw new \InvalidArgumentException('Podaj datę i godzinę montażu');
        }
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            throw new \InvalidArgumentException('Podaj tytuł zlecenia');
        }
        return Db::insertInstallJob([
            'deal_id' => isset($data['deal_id']) && (int) $data['deal_id'] > 0 ? (int) $data['deal_id'] : null,
            'title' => mb_substr($title, 0, 190),
            'scheduled_at' => $scheduled,
            'status' => $status,
            'crew' => mb_substr(trim((string) ($data['crew'] ?? '')), 0, 120),
            'address' => mb_substr(trim((string) ($data['address'] ?? '')), 0, 300),
            'notes' => mb_substr(trim((string) ($data['notes'] ?? '')), 0, 4000),
            'created_by' => strtolower(trim((string) ($data['created_by'] ?? ''))),
        ]);
    }

    public static function update(int $id, array $data): void
    {
        $row = Db::getInstallJob($id);
        if (!$row) {
            throw new \RuntimeException('Nie znaleziono zlecenia');
        }
        $status = (string) ($data['status'] ?? $row['status']);
        if (!isset(self::STATUSES[$status])) {
            $status = (string) $row['status'];
        }
        $scheduled = self::normalizeDateTime((string) ($data['scheduled_at'] ?? $row['scheduled_at']));
        if ($scheduled === null) {
            throw new \InvalidArgumentException('Nieprawidłowa data');
        }
        Db::updateInstallJob($id, [
            'deal_id' => array_key_exists('deal_id', $data)
                ? (((int) $data['deal_id'] > 0) ? (int) $data['deal_id'] : null)
                : ($row['deal_id'] !== null ? (int) $row['deal_id'] : null),
            'title' => mb_substr(trim((string) ($data['title'] ?? $row['title'])), 0, 190),
            'scheduled_at' => $scheduled,
            'status' => $status,
            'crew' => mb_substr(trim((string) ($data['crew'] ?? $row['crew'] ?? '')), 0, 120),
            'address' => mb_substr(trim((string) ($data['address'] ?? $row['address'] ?? '')), 0, 300),
            'notes' => mb_substr(trim((string) ($data['notes'] ?? $row['notes'] ?? '')), 0, 4000),
        ]);

        // Sync checklist tick when done
        $dealId = (int) ($data['deal_id'] ?? $row['deal_id'] ?? 0);
        if ($status === 'done' && $dealId > 0) {
            $deal = Db::getDeal($dealId);
            if ($deal && PvChecklist::appliesToDeal($deal)) {
                $fields = $deal['fields'] ?? [];
                $fields['PV_CL_INSTALL_DONE'] = '1';
                $stage = PvChecklist::determineStage($fields);
                Db::updateLocalDealField($dealId, 'PV_CL_INSTALL_DONE', '1', $stage);
            }
        }
        if (in_array($status, ['planned', 'confirmed'], true) && $dealId > 0) {
            $deal = Db::getDeal($dealId);
            if ($deal && PvChecklist::appliesToDeal($deal)) {
                $fields = $deal['fields'] ?? [];
                if (empty($fields['PV_CL_INSTALL_DATE'])) {
                    $fields['PV_CL_INSTALL_DATE'] = '1';
                    $stage = PvChecklist::determineStage($fields);
                    Db::updateLocalDealField($dealId, 'PV_CL_INSTALL_DATE', '1', $stage);
                }
            }
        }
    }

    public static function normalizeDateTime(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        // datetime-local: 2026-08-06T10:30
        $raw = str_replace('T', ' ', $raw);
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $raw)) {
            $raw .= ':00';
        }
        $ts = strtotime($raw);
        return $ts ? date('Y-m-d H:i:s', $ts) : null;
    }

    /** @return list<array<string,mixed>> */
    public static function listRange(?string $from, ?string $to, string $status = ''): array
    {
        return Db::listInstallJobs($from, $to, $status);
    }

    /** @return list<array<string,mixed>> */
    public static function forDeal(int $dealId): array
    {
        return Db::listInstallJobsForDeal($dealId);
    }
}
