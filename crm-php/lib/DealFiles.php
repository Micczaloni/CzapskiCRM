<?php
declare(strict_types=1);

namespace Crm;

/** Lokalne załączniki dealu (zdjęcia z telefonu itd.). */
final class DealFiles
{
    public const KINDS = ['dach', 'licznik', 'otoczenie', 'dokument', 'inne'];

    public static function dirForDeal(int $dealId): string
    {
        $base = rtrim(Config::dataDir(), '/\\') . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . $dealId;
        if (!is_dir($base)) {
            mkdir($base, 0750, true);
        }
        return $base;
    }

    /**
     * @param array{deal_id:int,kind:string,original_name:string,stored_name:string,mime:string,size:int,uploaded_by:string} $row
     */
    public static function insert(array $row): int
    {
        return Db::insertDealFile($row);
    }

    /** @return list<array<string,mixed>> */
    public static function listForDeal(int $dealId): array
    {
        $rows = Db::listDealFiles($dealId);
        foreach ($rows as &$r) {
            $r['downloadUrl'] = '/api/deals/' . $dealId . '/files/' . (int) $r['id'];
            $r['label'] = self::kindLabel((string) ($r['kind'] ?? '')) . ': ' . (string) ($r['original_name'] ?? 'plik');
            $r['name'] = (string) ($r['original_name'] ?? 'plik');
        }
        unset($r);
        return $rows;
    }

    public static function kindLabel(string $kind): string
    {
        return match ($kind) {
            'dach' => 'Dach',
            'licznik' => 'Licznik',
            'otoczenie' => 'Otoczenie',
            'dokument' => 'Dokument',
            default => 'Inne',
        };
    }

    /**
     * @param array<string,mixed> $file $_FILES element
     * @return array{id:int,kind:string,name:string,downloadUrl:string}
     */
    public static function storeUpload(int $dealId, array $file, string $kind, string $uploadedBy, int $maxBytes = 12582912): array
    {
        $kind = in_array($kind, self::KINDS, true) ? $kind : 'inne';
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new \InvalidArgumentException('Upload nieudany');
        }
        $size = (int) ($file['size'] ?? 0);
        $maxBytes = max(1024, min(12 * 1024 * 1024, $maxBytes));
        if ($size <= 0 || $size > $maxBytes) {
            throw new \InvalidArgumentException('Plik za duży (max ' . (int) round($maxBytes / 1048576) . ' MB)');
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            throw new \InvalidArgumentException('Brak pliku tymczasowego');
        }
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) ($finfo->file($tmp) ?: 'application/octet-stream');
        $allowed = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/heic' => 'heic',
            'image/heif' => 'heif',
            'application/pdf' => 'pdf',
        ];
        if (!isset($allowed[$mime])) {
            throw new \InvalidArgumentException('Dozwolone: JPG, PNG, WEBP, HEIC, PDF');
        }
        $orig = basename((string) ($file['name'] ?? 'upload.' . $allowed[$mime]));
        $orig = preg_replace('/[^\w.\-\p{L} ]+/u', '_', $orig) ?: ('upload.' . $allowed[$mime]);
        $stored = bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
        $dest = self::dirForDeal($dealId) . DIRECTORY_SEPARATOR . $stored;
        if (!move_uploaded_file($tmp, $dest)) {
            throw new \RuntimeException('Nie zapisano pliku');
        }
        if (AtRestCrypto::enabled()) {
            $destEnc = AtRestCrypto::sealFile($dest);
            $stored = basename($destEnc);
        }
        $id = self::insert([
            'deal_id' => $dealId,
            'kind' => $kind,
            'original_name' => mb_substr($orig, 0, 190),
            'stored_name' => $stored,
            'mime' => $mime,
            'size' => $size,
            'uploaded_by' => strtolower(trim($uploadedBy)),
        ]);

        // Auto-tick checklist photo items for PV
        $deal = Db::getDeal($dealId);
        if ($deal && PvChecklist::appliesToDeal($deal)) {
            $map = [
                'dach' => 'PV_CL_PHOTO_ROOF',
                'licznik' => 'PV_CL_PHOTO_METER',
                'otoczenie' => 'PV_CL_PHOTO_AREA',
            ];
            if (isset($map[$kind])) {
                $fields = $deal['fields'] ?? [];
                $fields[$map[$kind]] = '1';
                $stage = PvChecklist::determineStage($fields);
                Db::updateLocalDealField($dealId, $map[$kind], '1', $stage);
            }
        }

        return [
            'id' => $id,
            'kind' => $kind,
            'name' => $orig,
            'downloadUrl' => '/api/deals/' . $dealId . '/files/' . $id,
        ];
    }

    public static function absolutePath(array $row): ?string
    {
        $dealId = (int) ($row['deal_id'] ?? 0);
        $stored = (string) ($row['stored_name'] ?? '');
        if ($dealId <= 0 || $stored === '' || str_contains($stored, '..') || str_contains($stored, '/') || str_contains($stored, '\\')) {
            return null;
        }
        $path = self::dirForDeal($dealId) . DIRECTORY_SEPARATOR . $stored;
        return is_file($path) ? $path : null;
    }
}
