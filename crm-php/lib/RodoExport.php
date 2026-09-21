<?php
declare(strict_types=1);

namespace Crm;

final class RodoExport
{
    /** @return array{contact:?array,deals:list<array>,comments:list<array>,files:list<array>,access:list<array>} */
    public static function packageForContact(int $contactId): array
    {
        $contact = Db::getContact($contactId);
        $deals = Db::listDealsByContact($contactId);
        $comments = [];
        $files = [];
        foreach ($deals as $d) {
            $id = (int) $d['id'];
            foreach (Db::listDealCommentsLocal($id) as $c) {
                $comments[] = $c;
            }
            foreach (DealFiles::listForDeal($id) as $f) {
                $files[] = [
                    'deal_id' => $id,
                    'id' => $f['id'] ?? null,
                    'name' => $f['original_name'] ?? $f['filename'] ?? null,
                    'created_at' => $f['created_at'] ?? null,
                ];
            }
        }
        Rodo::ensureSchema();
        $st = Db::pdo()->prepare(
            "SELECT * FROM rodo_access_log WHERE subject_type = 'contact' AND subject_id = ? ORDER BY id DESC LIMIT 200"
        );
        $st->execute([(string) $contactId]);
        return [
            'exported_at' => date('c'),
            'policy_version' => Rodo::POLICY_VERSION,
            'legal' => [
                'controller' => 'Administrator danych — operator CzapskiCRM',
                'rights' => ['access', 'rectification', 'erasure', 'restriction', 'portability', 'objection'],
                'activities' => Rodo::processingActivities(),
                'processors' => Rodo::processors(),
            ],
            'contact' => $contact,
            'deals' => $deals,
            'comments' => $comments,
            'files' => $files,
            'access' => $st->fetchAll() ?: [],
        ];
    }
}
