<?php
declare(strict_types=1);

namespace Crm;

/**
 * Prosty SMTP (Gmail / Google Workspace przez hasło aplikacji).
 * Wymaga w .env: SMTP_HOST, SMTP_PORT, SMTP_USER, SMTP_PASS, SMTP_FROM
 */
final class Mail
{
    public static function enabled(): bool
    {
        return Config::get('SMTP_HOST', '') !== ''
            && Config::get('SMTP_USER', '') !== ''
            && Config::get('SMTP_PASS', '') !== ''
            && Config::get('SMTP_FROM', '') !== '';
    }

    /** @param list<string> $to */
    public static function send(array $to, string $subject, string $bodyText): bool
    {
        $to = array_values(array_unique(array_filter(array_map(
            static fn ($e) => strtolower(trim((string) $e)),
            $to
        ), static fn ($e) => $e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL))));
        if ($to === [] || !self::enabled()) {
            return false;
        }

        $host = Config::get('SMTP_HOST', 'smtp.gmail.com');
        $port = (int) Config::get('SMTP_PORT', '587');
        $user = Config::get('SMTP_USER', '');
        $pass = Config::get('SMTP_PASS', '');
        $from = Config::get('SMTP_FROM', $user);
        $fromName = Config::get('SMTP_FROM_NAME', 'CzapskiCRM');

        try {
            $errno = 0;
            $errstr = '';
            $fp = @stream_socket_client(
                "tcp://{$host}:{$port}",
                $errno,
                $errstr,
                12,
                STREAM_CLIENT_CONNECT
            );
            if ($fp === false) {
                throw new \RuntimeException($errstr !== '' ? $errstr : 'SMTP connect failed');
            }
            stream_set_timeout($fp, 15);
            self::expect($fp, 220);
            self::cmd($fp, 'EHLO crm.example.com', 250);
            self::cmd($fp, 'STARTTLS', 220);
            $crypto = stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if ($crypto !== true) {
                throw new \RuntimeException('STARTTLS failed');
            }
            self::cmd($fp, 'EHLO crm.example.com', 250);
            self::cmd($fp, 'AUTH LOGIN', 334);
            self::cmd($fp, base64_encode($user), 334);
            self::cmd($fp, base64_encode($pass), 235);
            self::cmd($fp, 'MAIL FROM:<' . $from . '>', 250);
            foreach ($to as $addr) {
                self::cmd($fp, 'RCPT TO:<' . $addr . '>', 250);
            }
            self::cmd($fp, 'DATA', 354);
            $headers = [
                'From: ' . self::encodeAddr($fromName, $from),
                'To: ' . implode(', ', $to),
                'Subject: ' . self::encodeHeader($subject),
                'MIME-Version: 1.0',
                'Content-Type: text/plain; charset=UTF-8',
                'Content-Transfer-Encoding: 8bit',
                'Date: ' . date('r'),
            ];
            $payload = implode("\r\n", $headers) . "\r\n\r\n" . str_replace("\n.", "\n..", $bodyText) . "\r\n.";
            fwrite($fp, $payload . "\r\n");
            self::expect($fp, 250);
            self::cmd($fp, 'QUIT', 221);
            fclose($fp);
            return true;
        } catch (\Throwable $e) {
            ServerLog::error('mail', 'SMTP send failed: ' . $e->getMessage(), [
                'to' => $to,
                'subject' => $subject,
            ]);
            return false;
        }
    }

    public static function sendPasswordReset(string $email, string $token): bool
    {
        $email = strtolower(trim($email));
        if ($email === '' || $token === '') {
            return false;
        }
        $link = Config::publicBaseUrl() . '/reset-hasla?token=' . rawurlencode($token);
        $body = "Cześć,\n\n"
            . "Otrzymaliśmy prośbę o reset hasła do CzapskiCRM.\n\n"
            . "Ustaw nowe hasło tutaj (link ważny 1 godzinę):\n"
            . $link . "\n\n"
            . "Jeśli to nie Ty - zignoruj tę wiadomość.\n\n"
            . "CzapskiCRM\n";
        return self::send([$email], 'Reset hasła · CzapskiCRM', $body);
    }

    /**
     * Mail TYLKO do handlowca (partner_email na leadzie).
     * Wysyłka Z skrzynki admina (SMTP_*). Komentarz handlowca = cisza (nic do admina).
     */
    public static function notifyDealComment(array $deal, array $author, string $text): void
    {
        if (!self::enabled()) {
            return;
        }
        $authorEmail = strtolower(trim((string) ($author['email'] ?? '')));
        // Tylko gdy pisze biuro / admin / koordynator
        if (!Roles::canSeeAllDeals($author['role'] ?? null, $authorEmail)) {
            return;
        }

        $partner = strtolower(trim((string) ($deal['partner_email'] ?? '')));
        if ($partner === '' || !filter_var($partner, FILTER_VALIDATE_EMAIL)) {
            ServerLog::info('mail', 'Brak partner_email - pomijam powiadomienie', [
                'lead' => (int) ($deal['id'] ?? 0),
            ]);
            return;
        }
        if ($partner === $authorEmail) {
            return;
        }

        $dealId = (int) ($deal['id'] ?? 0);
        $authorName = (string) ($author['display_name'] ?? $author['name'] ?? 'Biuro CzapskiCRM');
        $snippet = mb_substr(trim($text), 0, 400);
        $title = (string) ($deal['title'] ?? '');
        $slug = Pipelines::slugForTitle($title) ?: 'czyste-powietrze';
        $link = Config::publicBaseUrl() . '/deals/' . rawurlencode($slug)
            . '?deal=' . $dealId . '&comments=1';

        $subject = 'Nowa wiadomość w CRM · sprawa #' . $dealId;
        $body = "Cześć,\n\n"
            . "Masz nową wiadomość od biura w sprawie #{$dealId}"
            . ($title !== '' ? " ({$title})" : '') . ".\n\n"
            . "Od: {$authorName}\n\n"
            . "\"{$snippet}\"\n\n"
            . "Otwórz w CRM (komentarze):\n{$link}\n\n"
            . "- CzapskiCRM\n";

        $ok = self::send([$partner], $subject, $body);
        if ($ok) {
            ServerLog::info('mail', 'Powiadomienie do handlowca', [
                'lead' => $dealId,
                'to' => $partner,
                'from_smtp' => Config::get('SMTP_FROM', ''),
            ]);
        }
    }

    /** Potwierdzenie utworzenia leada dla handlowca (z CRM). */
    public static function notifyDealCreated(array $deal, array $user, string $clientName): void
    {
        if (!self::enabled()) {
            return;
        }
        $to = strtolower(trim((string) ($user['email'] ?? '')));
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        $dealId = (int) ($deal['id'] ?? $deal['ID'] ?? 0);
        $title = (string) ($deal['title'] ?? $deal['TITLE'] ?? '');
        $slug = Pipelines::slugForTitle($title) ?: 'czyste-powietrze';
        $link = Config::publicBaseUrl() . '/deals/' . rawurlencode($slug) . '?deal=' . $dealId;
        $body = "Cześć,\n\n"
            . "Utworzono sprawę #{$dealId} w CzapskiCRM.\n"
            . "Klient: {$clientName}\n"
            . ($title !== '' ? "Program: {$title}\n" : '')
            . "\nOtwórz lead:\n{$link}\n\n"
            . "- CzapskiCRM\n";
        self::send([$to], 'Nowy lead #' . $dealId . ' · CzapskiCRM', $body);
    }

    /** Powiadomienie o leadzie z publicznego formularza (WWW / program). */
    public static function notifyPublicLead(
        int $dealId,
        string $title,
        string $clientName,
        string $phone,
        string $emailAddr,
        string $sourceUrl,
        string $partner,
        bool $isWww,
        bool $duplicate
    ): void {
        if (!self::enabled() || $dealId <= 0) {
            return;
        }
        $to = [];
        $partner = strtolower(trim($partner));
        if ($partner !== '' && filter_var($partner, FILTER_VALIDATE_EMAIL)) {
            $to[] = $partner;
        } else {
            try {
                $to = Db::listStaffEmailsForNotify();
            } catch (\Throwable) {
                $to = [];
            }
        }
        $path = Pipelines::dealAppHref($title, $dealId, $partner !== '' ? $partner : null);
        $link = rtrim(Config::publicBaseUrl(), '/') . $path;
        $kind = $isWww ? 'WWW' : 'program';
        $body = "Nowy lead z formularza ({$kind}) #{$dealId}\n\n"
            . "Klient: {$clientName}\n"
            . ($phone !== '' ? "Telefon: {$phone}\n" : '')
            . ($emailAddr !== '' ? "E-mail: {$emailAddr}\n" : '')
            . ($sourceUrl !== '' ? "Strona: {$sourceUrl}\n" : '')
            . ($duplicate ? "Uwaga: możliwy duplikat istniejącego kontaktu.\n" : '')
            . "\nOtwórz w CRM:\n{$link}\n\n"
            . "- CzapskiCRM\n";
        $subject = ($isWww ? 'Nowy lead WWW #' : 'Nowy lead #') . $dealId
            . ($duplicate ? ' · duplikat?' : '')
            . ' · CzapskiCRM';
        self::send($to, $subject, $body);
    }

    /** Potwierdzenie dla klienta po wysłaniu publicznego formularza. */
    public static function notifyPublicLeadClient(string $clientName, string $clientEmail): void
    {
        if (!self::enabled()) {
            return;
        }
        $clientEmail = strtolower(trim($clientEmail));
        if ($clientEmail === '' || !filter_var($clientEmail, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        if (Config::get('PUBLIC_FORM_CLIENT_MAIL', '1') === '0') {
            return;
        }
        $hello = trim($clientName) !== '' ? trim($clientName) : 'Państwo';
        $body = "Cześć {$hello},\n\n"
            . "Dziękujemy za wiadomość. Zgłoszenie trafiło do CzapskiCRM — oddzwonimy wkrótce.\n\n"
            . "Jeśli to nie Ty wysyłałeś formularz, zignoruj tę wiadomość.\n\n"
            . "- CzapskiCRM\n";
        self::send([$clientEmail], 'Dziękujemy za kontakt · CzapskiCRM', $body);
    }

    private static function encodeAddr(string $name, string $email): string
    {
        $safe = trim(str_replace(["\r", "\n"], '', $name));
        return ($safe !== '' ? self::encodeHeader($safe) . ' ' : '') . '<' . $email . '>';
    }

    private static function encodeHeader(string $value): string
    {
        return '=?UTF-8?B?' . base64_encode($value) . '?=';
    }

    /** @param resource $fp */
    private static function cmd($fp, string $line, int $expectCode): void
    {
        fwrite($fp, $line . "\r\n");
        self::expect($fp, $expectCode);
    }

    /** @param resource $fp */
    private static function expect($fp, int $code): void
    {
        $buf = '';
        while (($line = fgets($fp, 512)) !== false) {
            $buf .= $line;
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }
        if (!str_starts_with($buf, (string) $code)) {
            throw new \RuntimeException('SMTP unexpected: ' . trim($buf));
        }
    }
}
