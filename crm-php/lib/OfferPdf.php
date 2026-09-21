<?php
declare(strict_types=1);

namespace Crm;

/**
 * Oferta HTML (podgląd/druk) + binarny PDF.
 *
 * Pola na ofercie = wyłącznie whitelist w {@see OfferPdf::FIELD_KEYS}.
 * Później ustalimy dokładną listę - tu łatwo dodać/usunąć wpisy.
 */
final class OfferPdf
{
    /**
     * Wybrane pola oferty (kolejność = kolejność na dokumencie).
     * Klucze wbudowane: client, phone, email, program, address
     * Albo ID pola z deal.fields / custom_fields, np. COMPANY_NIP, UF_CRM_…
     *
     * Na razie minimum pod klienta - bez etapu / partnera (wewnętrzne).
     *
     * @var list<array{key:string,label:string}>
     */
    public const FIELD_KEYS = [
        ['key' => 'client', 'label' => 'Klient'],
        ['key' => 'phone', 'label' => 'Telefon'],
        ['key' => 'email', 'label' => 'E-mail'],
        ['key' => 'program', 'label' => 'Program'],
        ['key' => 'offer_price', 'label' => 'Cena'],
        ['key' => 'offer_power', 'label' => 'Moc'],
        ['key' => 'offer_terms', 'label' => 'Warunki'],
    ];

    /** @param array<string,mixed> $deal */
    public static function renderHtml(array $deal, ?array $contact): string
    {
        $meta = self::meta($deal, $contact);
        $rows = self::selectedRows($deal, $contact, $meta);
        $esc = static fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $nonce = Security::cspNonce();
        $pdfUrl = '/api/deals/' . $meta['id'] . '/offer.pdf';

        $rowsHtml = '';
        foreach ($rows as $row) {
            $rowsHtml .= '<div class="row"><span class="label">' . $esc($row['label'])
                . '</span><span class="val">' . $esc($row['value']) . '</span></div>';
        }
        if ($rowsHtml === '') {
            $rowsHtml = '<p class="muted">Brak wybranych pól do oferty.</p>';
        }

        return '<!DOCTYPE html><html lang="pl"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>Oferta · Lead #' . $meta['id'] . '</title>'
            . '<style>
                body{font-family:Georgia,serif;color:#0f172a;max-width:720px;margin:2rem auto;padding:0 1rem;line-height:1.45}
                h1{font-size:1.6rem;margin:0 0 .25rem}
                .muted{color:#64748b;font-size:.9rem}
                .box{border:1px solid #e2e8f0;border-radius:12px;padding:1.25rem;margin:1.25rem 0}
                .row{display:flex;justify-content:space-between;gap:1rem;padding:.35rem 0;border-bottom:1px solid #f1f5f9}
                .row:last-child{border-bottom:0}
                .label{color:#64748b;font-size:.85rem}
                .val{font-weight:600;text-align:right}
                .actions{display:flex;flex-wrap:wrap;gap:.75rem;margin-top:1.25rem}
                .btn{display:inline-flex;align-items:center;justify-content:center;padding:.7rem 1.2rem;border-radius:10px;font-weight:600;font-family:system-ui,sans-serif;font-size:.95rem;text-decoration:none;border:0;cursor:pointer}
                .btn-primary{background:#00AB35;color:#fff}
                .btn-ghost{background:#f1f5f9;color:#0f172a}
                @media print{.actions{display:none} body{margin:0}}
              </style></head><body>'
            . '<p class="muted">CzapskiCRM · Oferta</p>'
            . '<h1>Oferta · ' . $esc($meta['program']) . '</h1>'
            . '<p class="muted">Lead #' . $meta['id'] . ' · ' . $esc($meta['date']) . '</p>'
            . '<div class="box">' . $rowsHtml . '</div>'
            . '<p class="muted">Wygenerowano z CzapskiCRM.</p>'
            . '<div class="actions">'
            . '<a class="btn btn-primary" href="' . $esc($pdfUrl) . '">Pobierz PDF</a>'
            . '<button type="button" class="btn btn-ghost" id="btn-print">Drukuj</button>'
            . '</div>'
            . '<script nonce="' . $esc($nonce) . '">'
            . 'document.getElementById("btn-print")?.addEventListener("click",function(){window.print();});'
            . '</script>'
            . '</body></html>';
    }

    /** @param array<string,mixed> $deal */
    public static function renderPdf(array $deal, ?array $contact): string
    {
        $meta = self::meta($deal, $contact);
        $rows = self::selectedRows($deal, $contact, $meta);
        $pdf = new SimplePdf();
        $pdf->muted('CzapskiCRM - Oferta');
        $pdf->title('Oferta - ' . $meta['program']);
        $pdf->muted('Lead #' . $meta['id'] . ' - ' . $meta['date']);
        $pdf->spacer(10);
        foreach ($rows as $row) {
            $pdf->keyValue($row['label'], $row['value']);
        }
        $pdf->spacer(8);
        $pdf->paragraph('Dokument wygenerowany z CzapskiCRM.');
        return $pdf->output();
    }

    /**
     * @param array<string,mixed> $deal
     * @param array{id:int,program:string,date:string} $meta
     * @return list<array{label:string,value:string}>
     */
    public static function selectedRows(array $deal, ?array $contact, ?array $meta = null): array
    {
        $meta ??= self::meta($deal, $contact);
        $fields = is_array($deal['fields'] ?? null) ? $deal['fields'] : [];
        $builtIn = [
            'client' => (string) ($contact['name'] ?? ('Klient #' . $meta['id'])),
            'phone' => (string) ($contact['phone'] ?? ''),
            'email' => (string) ($contact['email'] ?? ''),
            'program' => $meta['program'],
            'address' => self::resolveAddress($fields, $contact),
            'offer_price' => (string) ($deal['offer_price'] ?? $fields['offer_price'] ?? ''),
            'offer_power' => (string) ($deal['offer_power'] ?? $fields['offer_power'] ?? ''),
            'offer_terms' => (string) ($deal['offer_terms'] ?? $fields['offer_terms'] ?? ''),
        ];

        $rows = [];
        foreach (self::FIELD_KEYS as $def) {
            $key = $def['key'];
            $label = $def['label'];
            if (array_key_exists($key, $builtIn)) {
                $value = trim($builtIn[$key]);
            } else {
                $raw = $fields[$key] ?? null;
                $value = is_scalar($raw) ? trim((string) $raw) : '';
            }
            if ($value === '') {
                continue; // puste nie zaśmiecają oferty
            }
            $rows[] = ['label' => $label, 'value' => $value];
        }
        return $rows;
    }

    /**
     * @param array<string,mixed> $deal
     * @return array{id:int,program:string,date:string}
     */
    private static function meta(array $deal, ?array $contact): array
    {
        $id = (int) ($deal['id'] ?? 0);
        $title = (string) ($deal['title'] ?? 'Lead');
        return [
            'id' => $id,
            'program' => Pipelines::displayFormName($title),
            'date' => date('d.m.Y'),
        ];
    }

    /** @param array<string,mixed> $fields */
    private static function resolveAddress(array $fields, ?array $contact): string
    {
        $parts = array_filter([
            trim((string) ($fields['UF_CRM_1762165581'] ?? $fields['COMPANY_ADDRESS'] ?? '')),
            trim((string) ($fields['UF_CRM_1762165600'] ?? '')),
            trim((string) ($fields['UF_CRM_1762165592'] ?? '')),
        ], static fn ($p) => $p !== '');
        if ($parts) {
            return implode(', ', $parts);
        }
        return trim((string) ($contact['address'] ?? ''));
    }
}
