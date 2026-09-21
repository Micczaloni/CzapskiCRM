<?php
declare(strict_types=1);

namespace Crm;

/**
 * Cloudflare Turnstile — opcjonalna CAPTCHA na publicznych formularzach.
 * Włącz: TURNSTILE_SITE_KEY + TURNSTILE_SECRET_KEY w .env.
 * Puste klucze = wyłączone (dev / bez konta CF).
 */
final class Turnstile
{
    public static function enabled(): bool
    {
        return self::siteKey() !== '' && self::secretKey() !== '';
    }

    public static function siteKey(): string
    {
        return trim(Config::get('TURNSTILE_SITE_KEY', ''));
    }

    public static function secretKey(): string
    {
        return trim(Config::get('TURNSTILE_SECRET_KEY', ''));
    }

    /**
     * @return true gdy wyłączone albo weryfikacja OK
     */
    public static function verify(?string $token, ?string $remoteIp = null): bool
    {
        if (!self::enabled()) {
            return true;
        }
        $token = trim((string) $token);
        if ($token === '' || strlen($token) > 2048) {
            return false;
        }
        if (!function_exists('curl_init')) {
            ServerLog::error('security', 'Turnstile: brak curl — odrzucam submit');
            return false;
        }
        $payload = [
            'secret' => self::secretKey(),
            'response' => $token,
        ];
        $ip = $remoteIp ?? Security::clientIp();
        if ($ip !== '' && $ip !== '0.0.0.0') {
            $payload['remoteip'] = $ip;
        }
        $ch = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($payload),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        ]);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            ServerLog::warn('security', 'Turnstile verify network error', ['error' => $err]);
            return false;
        }
        $data = json_decode($raw, true);
        return is_array($data) && !empty($data['success']);
    }

    /** Token z POST / JSON (widget CF). */
    public static function tokenFromInput(array $input): string
    {
        foreach (['cf-turnstile-response', 'cf_turnstile_response', 'turnstile_token'] as $k) {
            if (isset($input[$k]) && is_string($input[$k]) && trim($input[$k]) !== '') {
                return trim($input[$k]);
            }
        }
        return '';
    }
}
