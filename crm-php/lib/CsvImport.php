<?php
declare(strict_types=1);

namespace Crm;

final class CsvImport
{
    /**
     * @return array{ok:list<array>,errors:list<string>,created:int}
     */
    public static function import(string $csv, string $actorEmail, bool $commit = false): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
        $lines = preg_split('/\r\n|\r|\n/', trim($csv)) ?: [];
        if ($lines === [] || trim($lines[0]) === '') {
            return ['ok' => [], 'errors' => ['Pusty plik CSV'], 'created' => 0];
        }
        $headerLine = $lines[0];
        $delim = substr_count($headerLine, ';') > substr_count($headerLine, ',') ? ';' : ',';
        $header = str_getcsv(array_shift($lines), $delim);
        $map = [];
        foreach ($header as $i => $h) {
            $map[strtolower(trim((string) $h))] = $i;
        }

        $ok = [];
        $errors = [];
        $created = 0;
        foreach ($lines as $n => $line) {
            if (trim($line) === '') {
                continue;
            }
            $row = str_getcsv($line, $delim);
            $get = static function (string ...$keys) use ($map, $row): string {
                foreach ($keys as $k) {
                    $i = $map[strtolower($k)] ?? null;
                    if ($i === null) {
                        continue;
                    }
                    $v = trim((string) ($row[$i] ?? ''));
                    if ($v !== '') {
                        return $v;
                    }
                }
                return '';
            };
            $lineNo = $n + 2;
            $pipeline = strtolower($get('pipeline', 'program', 'slug', 'category'));
            if ($pipeline === '') {
                $pipeline = 'www';
            }
            $client = $get('client_name', 'name', 'imie', 'nazwa', 'title', 'full_name');
            $phone = $get('phone', 'telefon', 'phone_mobile', 'mobile', 'phone_work');
            $email = $get('email', 'e-mail', 'mail', 'email_work');
            $notes = $get('notes', 'comments', 'wiadomosc', 'message', 'comment');
            $sourceUrl = $get('source_url', 'source', 'page_url', 'strona', 'source_description');
            $nextAt = $get('next_contact', 'next_contact_at', 'kolejny_kontakt');
            $partnerRaw = $get('partner_email', 'assigned_by', 'assigned_by_email', 'handlowiec', 'assigned_by_name');
            $partner = $partnerRaw !== '' ? Security::sanitizeEmail($partnerRaw) : '';
            if ($partner === '' && $pipeline !== 'www') {
                $partner = Security::sanitizeEmail($actorEmail);
            }

            if ($client === '') {
                $errors[] = "Wiersz {$lineNo}: brak imienia / client_name / TITLE";
                continue;
            }
            if (!Pipelines::exists($pipeline)) {
                $errors[] = "Wiersz {$lineNo}: nieznany pipeline \"{$pipeline}\"";
                continue;
            }
            if ($pipeline !== 'www' && $partner === '') {
                $errors[] = "Wiersz {$lineNo}: brak partner_email";
                continue;
            }

            $preview = [
                'line' => $lineNo,
                'pipeline' => $pipeline,
                'client_name' => $client,
                'phone' => $phone,
                'email' => $email,
                'partner_email' => $partner,
                'source_url' => $sourceUrl,
            ];
            $dups = LocalCrm::findDuplicates($phone !== '' ? $phone : null, $email !== '' ? $email : null);
            if ($dups !== []) {
                $preview['duplicates'] = array_map(static fn ($d) => '#' . $d['deal_id'] . ' (' . $d['match'] . ')', $dups);
            }
            if ($commit) {
                try {
                    $fields = [];
                    $title = '';
                    if ($pipeline === 'www') {
                        $src = PublicLeadCapture::parseSource($sourceUrl !== '' ? $sourceUrl : null);
                        $resolved = PublicLeadCapture::resolvePublicPipeline('www', $src['host'] ?? '');
                        $pipeline = $resolved['slug'];
                        $partner = PublicLeadCapture::partnerForPublicLead($pipeline, (string) ($src['host'] ?? ''), $partner);
                        $title = PublicLeadCapture::parseSource($sourceUrl !== '' ? $sourceUrl : null, $pipeline)['title'];
                        $fields = [
                            'PUBLIC_FORM' => '1',
                            'PUBLIC_FORM_KIND' => 'program',
                            'PUBLIC_FORM_SLUG' => $pipeline,
                            'PUBLIC_FORM_REQUEST_SLUG' => 'www',
                            'PUBLIC_FORM_PAGE' => $src['url'],
                            'PUBLIC_FORM_HOST' => $src['host'],
                            'PUBLIC_FORM_PATH' => $src['path'],
                            'PUBLIC_FORM_MESSAGE' => $notes,
                        ];
                    }
                    $createdRow = LocalCrm::createDeal([
                        'pipeline' => $pipeline,
                        'title' => $title,
                        'partner_email' => $partner,
                        'client_name' => $client,
                        'client_phone' => $phone,
                        'client_email' => $email,
                        'notes' => $notes,
                        'fields' => $fields,
                    ]);
                    $dealId = (int) $createdRow['id'];
                    $preview['deal_id'] = $dealId;
                    if ($nextAt !== '') {
                        try {
                            Db::setNextContactAt($dealId, $nextAt);
                        } catch (\Throwable) {
                            /* skip bad date */
                        }
                    }
                    $created++;
                    Db::addAudit($actorEmail, 'csv_import', $dealId, 'import', $pipeline, $client);
                } catch (\Throwable $e) {
                    $errors[] = "Wiersz {$lineNo}: " . $e->getMessage();
                    continue;
                }
            }
            $ok[] = $preview;
        }
        return ['ok' => $ok, 'errors' => $errors, 'created' => $created];
    }
}
