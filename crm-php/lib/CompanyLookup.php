<?php
declare(strict_types=1);

namespace Crm;

/**
 * Lookup firmy po NIP - najpierw biała lista VAT MF (bez klucza),
 * opcjonalnie CEiDG v3 gdy CEIDG_API_TOKEN w .env.
 */
final class CompanyLookup
{
    /**
     * @return array{
     *   ok:bool,
     *   source?:string,
     *   nip?:string,
     *   name?:string,
     *   regon?:string,
     *   status?:string,
     *   address?:string,
     *   city?:string,
     *   postal_code?:string,
     *   street?:string,
     *   error?:string
     * }
     */
    public static function byNip(string $nip): array
    {
        $nip = preg_replace('/\D+/', '', $nip) ?? '';
        if (strlen($nip) !== 10 || !self::validNipChecksum($nip)) {
            return ['ok' => false, 'error' => 'Nieprawidłowy NIP'];
        }

        $vat = self::fromVatWhitelist($nip);
        if (!empty($vat['ok'])) {
            return $vat;
        }

        $token = trim(Config::get('CEIDG_API_TOKEN', ''));
        if ($token !== '') {
            $ceidg = self::fromCeidg($nip, $token);
            if (!empty($ceidg['ok'])) {
                return $ceidg;
            }
            if (!empty($vat['error']) && empty($ceidg['ok'])) {
                return ['ok' => false, 'error' => (string) ($ceidg['error'] ?? $vat['error'] ?? 'Brak danych')];
            }
        }

        return ['ok' => false, 'error' => (string) ($vat['error'] ?? 'Nie znaleziono firmy dla tego NIP')];
    }

    public static function validNipChecksum(string $nip): bool
    {
        if (!preg_match('/^\d{10}$/', $nip)) {
            return false;
        }
        $w = [6, 5, 7, 2, 3, 4, 5, 6, 7];
        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $sum += $w[$i] * (int) $nip[$i];
        }
        return ($sum % 11) === (int) $nip[9];
    }

    /** @return array<string,mixed> */
    private static function fromVatWhitelist(string $nip): array
    {
        $date = date('Y-m-d');
        $url = 'https://wl-api.mf.gov.pl/api/search/nip/' . rawurlencode($nip) . '?date=' . rawurlencode($date);
        $raw = self::httpGet($url);
        if ($raw === null) {
            return ['ok' => false, 'error' => 'Biała lista VAT niedostępna'];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return ['ok' => false, 'error' => 'Niepoprawna odpowiedź VAT'];
        }
        $subject = $data['result']['subject'] ?? null;
        if (!is_array($subject)) {
            $code = (string) ($data['code'] ?? '');
            return ['ok' => false, 'error' => $code !== '' ? ('VAT: ' . $code) : 'Brak podmiotu w wykazie VAT'];
        }
        $name = trim((string) ($subject['name'] ?? ''));
        $working = (string) ($subject['workingAddress'] ?? '');
        $residence = (string) ($subject['residenceAddress'] ?? '');
        $address = $working !== '' ? $working : $residence;
        [$street, $postal, $city] = self::splitPlAddress($address);
        return [
            'ok' => true,
            'source' => 'vat_mf',
            'nip' => $nip,
            'name' => $name,
            'regon' => isset($subject['regon']) ? (string) $subject['regon'] : '',
            'status' => (string) ($subject['statusVat'] ?? ''),
            'address' => $address,
            'street' => $street,
            'postal_code' => $postal,
            'city' => $city,
        ];
    }

    /** @return array<string,mixed> */
    private static function fromCeidg(string $nip, string $token): array
    {
        $url = 'https://dane.biznes.gov.pl/api/ceidg/v3/firmy?nip=' . rawurlencode($nip) . '&limit=1';
        $raw = self::httpGet($url, [
            'Authorization: Bearer ' . $token,
            'Accept: application/json',
        ]);
        if ($raw === null) {
            return ['ok' => false, 'error' => 'CEiDG niedostępne'];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return ['ok' => false, 'error' => 'Niepoprawna odpowiedź CEiDG'];
        }
        $firmy = $data['firmy'] ?? $data['items'] ?? $data;
        if (!is_array($firmy) || $firmy === []) {
            return ['ok' => false, 'error' => 'Brak wpisu w CEiDG'];
        }
        $f = is_array($firmy[0] ?? null) ? $firmy[0] : $firmy;
        $name = trim((string) ($f['nazwa'] ?? $f['firma'] ?? $f['name'] ?? ''));
        $adres = $f['adresDzialanosci'] ?? $f['adres'] ?? [];
        if (!is_array($adres)) {
            $adres = [];
        }
        $street = trim(implode(' ', array_filter([
            (string) ($adres['ulica'] ?? ''),
            (string) ($adres['budynek'] ?? ''),
            !empty($adres['lokal']) ? ('/' . $adres['lokal']) : '',
        ])));
        $city = (string) ($adres['miasto'] ?? '');
        $postal = (string) ($adres['kod'] ?? $adres['kodPocztowy'] ?? '');
        $address = trim(implode(', ', array_filter([$street, trim($postal . ' ' . $city)])));
        return [
            'ok' => true,
            'source' => 'ceidg',
            'nip' => $nip,
            'name' => $name,
            'regon' => (string) ($f['regon'] ?? ''),
            'status' => (string) ($f['status'] ?? ''),
            'address' => $address,
            'street' => $street,
            'postal_code' => $postal,
            'city' => $city,
        ];
    }

    /** @return array{0:string,1:string,2:string} street, postal, city */
    private static function splitPlAddress(string $address): array
    {
        $address = trim($address);
        if ($address === '') {
            return ['', '', ''];
        }
        // "ul. X 1, 00-001 Warszawa" or "00-001 Warszawa, ul. X"
        if (preg_match('/(\d{2}-\d{3})\s+(.+)$/u', $address, $m)) {
            $postal = $m[1];
            $rest = trim($m[2]);
            $before = trim(str_replace($m[0], '', $address), " ,");
            // if rest looks like city only
            if ($before !== '' && !preg_match('/^\d{2}-\d{3}/', $before)) {
                return [$before, $postal, $rest];
            }
            $parts = array_map('trim', explode(',', $address));
            $city = $rest;
            $street = $parts[0] ?? '';
            if (str_contains($street, $postal)) {
                $street = trim(str_replace($m[0], '', $street), " ,");
            }
            return [$street, $postal, $city];
        }
        return [$address, '', ''];
    }

    /** @param list<string> $headers */
    private static function httpGet(string $url, array $headers = []): ?string
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch === false) {
                return null;
            }
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 12,
                CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers),
                CURLOPT_USERAGENT => 'CRM-CzapskiCRM/1.0',
            ]);
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if (!is_string($body) || $code >= 500) {
                return null;
            }
            return $body;
        }
        $ctx = stream_context_create([
            'http' => [
                'timeout' => 12,
                'header' => implode("\r\n", array_merge(['Accept: application/json'], $headers)),
            ],
        ]);
        $body = @file_get_contents($url, false, $ctx);
        return is_string($body) ? $body : null;
    }
}
