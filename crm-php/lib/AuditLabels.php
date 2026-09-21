<?php
declare(strict_types=1);

namespace Crm;

final class AuditLabels
{
    private const ACTION_LABELS = [
        // ── Komentarze ──────────────────────────────────────────────────────
        'comment'              => 'Nowy komentarz',
        'comment_add'          => 'Nowy komentarz',
        'comment_reply'        => 'Odpowiedź na komentarz',
        'comment_delete'       => 'Usunięcie komentarza',
        'timeline'             => 'Wpis na osi czasu',
        'timeline_add'         => 'Wpis na osi czasu',
        'timeline_delete'      => 'Usunięcie wpisu osi czasu',
        // ── Lead / deal ─────────────────────────────────────────────────────
        'deal_create'          => 'Nowy lead',
        'deal_update'          => 'Edycja leadu',
        'deal_details_update'  => 'Edycja szczegółów',
        'deal_anonymize'       => 'Anonimizacja leadu',
        'deal_delete'          => 'Usunięcie leadu',
        'deal_restore'         => 'Przywrócenie leadu',
        'stage_change'         => 'Zmiana etapu',
        'admin_stage'          => 'Zmiana etapu (admin)',
        'admin_note'           => 'Notatka administratora',
        'lead_assign'          => 'Przypisanie leada',
        'lead_unassign'        => 'Odpięcie leada',
        'www_convert'          => 'Konwersja leada WWW',
        'www_convert_undo'     => 'Cofnięcie konwersji WWW',
        'www_sources_save'     => 'Zapis źródeł WWW',
        // ── Pola / checklista / pliki ───────────────────────────────────────
        'field_update'         => 'Zmiana pola',
        'checkbox_update'      => 'Zmiana checklisty',
        'ankieta_save'         => 'Zapis ankiety cz.2',
        'file_upload'          => 'Wgranie pliku',
        'offer_pdf'            => 'Generowanie oferty PDF',
        // ── Kontakt ─────────────────────────────────────────────────────────
        'contact_update'       => 'Aktualizacja kontaktu',
        'contact_merge'        => 'Scalenie kontaktów',
        'deal_merge'           => 'Scalenie leadów',
        // ── Użytkownicy / sesja ─────────────────────────────────────────────
        'login'                => 'Logowanie',
        'logout'               => 'Wylogowanie',
        'login_failed'         => 'Nieudane logowanie',
        'login_2fa'            => 'Logowanie 2FA',
        'user_create'          => 'Utworzenie konta',
        'user_update'          => 'Zmiana danych konta',
        'user_delete'          => 'Usunięcie konta',
        'user_password_set'    => 'Reset hasła (admin)',
        'user_password_reset_mail' => 'Wysłanie linku resetu hasła',
        'password_change'      => 'Zmiana hasła',
        'password_reset'       => 'Reset hasła',
        'user_role_change'     => 'Zmiana roli',
        'totp_enabled'         => 'Włączenie 2FA',
        'totp_disabled'        => 'Wyłączenie 2FA',
        'reauth_confirm'       => 'Potwierdzenie tożsamości',
        'session_rotate'       => 'Rotacja sesji',
        // ── RODO ────────────────────────────────────────────────────────────
        'rodo_consent'         => 'Zgoda RODO',
        'rodo_consent_revoke'  => 'Wycofanie zgody RODO',
        'rodo_erase'           => 'Żądanie usunięcia danych',
        'rodo_export'          => 'Eksport danych (RODO)',
        'rodo_purge'           => 'Automatyczna anonimizacja (retencja)',
        'rodo_retention'       => 'Retencja RODO',
        'rodo_breach'          => 'Zgłoszenie naruszenia RODO',
        // ── Eksport / backup / import ───────────────────────────────────────
        'export_csv'           => 'Eksport CSV',
        'export_audit'         => 'Eksport logu audytu',
        'csv_import'           => 'Import CSV',
        'backup_run'           => 'Tworzenie kopii zapasowej',
        'backup_download'      => 'Pobranie kopii zapasowej',
        'backup_restore'       => 'Przywrócenie kopii zapasowej',
        'backup_test_restore'  => 'Test odtworzenia kopii',
        // ── Instalacje / webhooki / mail ────────────────────────────────────
        'install_create'       => 'Utworzenie instalacji',
        'install_update'       => 'Aktualizacja instalacji',
        'install_delete'       => 'Usunięcie instalacji',
        'webhook_create'       => 'Utworzenie webhooka',
        'webhook_delete'       => 'Usunięcie webhooka',
        'email'                => 'Wiadomość e-mail',
        'email_client'         => 'E-mail do klienta',
        'mail_sent'            => 'Wysłanie e-maila',
        'autenti_send_request' => 'Wysłanie dokumentu (Autenti)',
        // ── System ───────────────────────────────────────────────────────────
        'cron_retention'       => 'Automatyczna retencja danych',
    ];

    private const FIELD_LABELS = [
        'STAGE_ID' => 'Etap',
        'stage_id' => 'Etap',
        'partner_email' => 'Partner',
        'round_robin' => 'Przypisanie automatyczne',
        'UF_CRM_1738748190' => 'Uwaga administratora',
        'UF_CRM_PARTNER_EMAIL' => 'E-mail partnera',
        'UF_CRM_1764064122' => 'Ankieta Techniczna cz.2',
    ];

    public static function actionLabel(string $action): string
    {
        $action = trim($action);
        if ($action === '') {
            return '—';
        }
        if (isset(self::ACTION_LABELS[$action])) {
            return self::ACTION_LABELS[$action];
        }
        // Ostatnia deska: czytelniej niż surowy snake_case po angielsku
        return str_replace('_', ' ', $action);
    }

    /** @param array<string,mixed> $ev */
    public static function describe(array $ev): array
    {
        $action = (string) ($ev['action'] ?? '');
        $actionLabel = self::actionLabel($action);
        $fieldId = isset($ev['field_id']) ? (string) $ev['field_id'] : null;
        $fieldTitle = self::fieldTitle($fieldId);
        $newVal = isset($ev['new_value']) ? (string) $ev['new_value'] : '';
        $oldVal = isset($ev['old_value']) ? (string) $ev['old_value'] : '';
        $pipeline = self::pipelineFromEvent($ev);

        $isStageAction = in_array($action, ['stage_change', 'admin_stage'], true)
            || in_array((string) $fieldId, ['STAGE_ID', 'stage_id'], true);

        $oldDisplay = $oldVal !== '' ? self::humanizeValue($oldVal, $pipeline) : '';
        $newDisplay = $newVal !== '' ? self::humanizeValue($newVal, $pipeline) : '';

        $summary = $fieldTitle ?: $actionLabel;
        if ($isStageAction && ($oldDisplay !== '' || $newDisplay !== '')) {
            $summary = self::joinTransition($oldDisplay, $newDisplay);
        } elseif ($action === 'lead_assign' || $action === 'lead_unassign') {
            $who = $newDisplay !== '' ? $newDisplay : $oldDisplay;
            $via = $fieldTitle ?: '';
            if ($who !== '' && $via !== '' && $via !== 'Partner') {
                $summary = $via . ': ' . $who;
            } elseif ($who !== '') {
                $summary = $who;
            } else {
                $summary = $actionLabel;
            }
        } elseif ($newVal !== '' && in_array($action, ['field_update', 'checkbox_update', 'deal_details_update'], true)) {
            $summary = ($fieldTitle ? $fieldTitle . ': ' : '') . ($newDisplay !== '' ? $newDisplay : self::formatValue($newVal));
        } elseif (in_array($action, ['comment', 'comment_add', 'comment_reply', 'timeline', 'timeline_add'], true) && $newVal !== '') {
            $summary = mb_strlen($newVal) > 140 ? mb_substr($newVal, 0, 137) . '…' : $newVal;
        } elseif ($action === 'contact_update' && $newVal !== '') {
            $summary = $newVal;
        } elseif ($oldDisplay !== '' || $newDisplay !== '') {
            $summary = self::joinTransition($oldDisplay, $newDisplay);
        }

        return [
            'actionLabel' => $actionLabel,
            'fieldTitle' => $fieldTitle,
            'summary' => $summary,
            'oldDisplay' => $oldDisplay !== '' ? $oldDisplay : null,
            'newDisplay' => $newDisplay !== '' ? $newDisplay : null,
        ];
    }

    /** @param array<string,mixed> $ev */
    private static function pipelineFromEvent(array $ev): ?string
    {
        $title = isset($ev['deal_title']) ? (string) $ev['deal_title'] : '';
        if ($title === '') {
            return null;
        }
        return Pipelines::slugForTitle($title);
    }

    private static function fieldTitle(?string $fieldId): ?string
    {
        if (!$fieldId) {
            return null;
        }
        if (isset(self::FIELD_LABELS[$fieldId])) {
            return self::FIELD_LABELS[$fieldId];
        }
        foreach (Checklist::stages() as $stage) {
            if (isset($stage['fields'][$fieldId])) {
                return (string) $stage['fields'][$fieldId];
            }
        }
        return null;
    }

    private static function joinTransition(string $oldFmt, string $newFmt): string
    {
        if ($oldFmt !== '' && $newFmt !== '') {
            return $oldFmt . ' → ' . $newFmt;
        }
        return $oldFmt !== '' ? $oldFmt : $newFmt;
    }

    /** Etapy Bitrix (C1:NEW) i kody statusów → polskie etykiety. */
    private static function humanizeValue(string $raw, ?string $pipeline = null): string
    {
        $v = trim($raw);
        if ($v === '') {
            return '';
        }
        if (self::looksLikeStageId($v)) {
            return StageLabels::format($v, $pipeline);
        }
        if (preg_match('/^(.+?)\s*→\s*(.+)$/u', $v, $m)) {
            return self::humanizeValue(trim($m[1]), $pipeline) . ' → ' . self::humanizeValue(trim($m[2]), $pipeline);
        }
        return self::formatValue($v);
    }

    private static function looksLikeStageId(string $v): bool
    {
        if (preg_match('/^[A-Za-z0-9]+:[A-Za-z0-9_]+$/', $v)) {
            return true;
        }
        $known = [
            'NEW', 'PREPARATION', 'PREPAYMENT_INVOICE', 'PREPAYMENT_INVOIC',
            'EXECUTING', 'FINAL_INVOICE', 'WON', 'LOSE', 'LOST',
            'IN_PROCESS', 'PROCESSED', 'JUNK',
        ];
        return in_array(strtoupper($v), $known, true);
    }

    private static function formatValue(string $raw): string
    {
        if (Checklist::isTruthy($raw)) {
            return 'Zaznaczone';
        }
        if (in_array($raw, ['0', 'N', 'n', 'false', ''], true)) {
            return 'Niezaznaczone';
        }
        return mb_strlen($raw) > 140 ? mb_substr($raw, 0, 137) . '…' : $raw;
    }
}
