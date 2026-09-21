<?php
declare(strict_types=1);

namespace Crm;

final class Roles
{
    public static function normalize(?string $role): string
    {
        $r = strtolower((string) $role);
        if ($r === 'admin' || $r === 'administrator') {
            return 'admin';
        }
        if ($r === 'koordynator' || $r === 'coordinator') {
            return 'koordynator';
        }
        return 'handlowiec';
    }

    /** Etykieta roli po polsku (do UI). */
    public static function label(?string $role): string
    {
        return match (self::normalize($role)) {
            'admin' => 'Administrator',
            'koordynator' => 'Koordynator',
            default => 'Handlowiec',
        };
    }

    public static function canSeeAllDeals(?string $role, ?string $email = null): bool
    {
        return self::isAdmin($role, $email) || self::normalize($role) === 'koordynator';
    }

    /**
     * Dostęp do pojedynczego leada.
     * Leady bez partner_email: tylko administrator (widok admina / przydział).
     */
    public static function canViewDeal(?string $role, ?string $email, ?string $partnerEmail): bool
    {
        $partner = strtolower(trim((string) $partnerEmail));
        if ($partner === '') {
            return self::isAdmin($role, $email);
        }
        if (self::canSeeAllDeals($role, $email)) {
            return true;
        }
        return $partner === strtolower(trim((string) $email));
    }

    public static function isAdmin(?string $role, ?string $email = null): bool
    {
        if (self::normalize($role) === 'admin') {
            return true;
        }
        if ($email && in_array(strtolower(trim($email)), Config::adminEmails(), true)) {
            return true;
        }
        return false;
    }

    public static function canManageDriveLinks(?string $role, ?string $email = null): bool
    {
        return self::isAdmin($role, $email) || self::normalize($role) === 'koordynator';
    }

    /** Skrzynka WWW, osadzanie formularzy, przydział leadów z WWW. */
    public static function canAccessWwwInbox(?string $role, ?string $email = null): bool
    {
        return self::canSeeAllDeals($role, $email);
    }

    /** Rejestr audytu (zawiera dane operacyjne i identyfikatory osób). */
    public static function canViewAuditLog(?string $role, ?string $email = null): bool
    {
        return self::isAdmin($role, $email);
    }

    /** Panel RODO: retencja, purge, rejestr dostępu. */
    public static function canAccessRodoPanel(?string $role, ?string $email = null): bool
    {
        return self::isAdmin($role, $email);
    }

    /** Eksport rejestru audytu — wyłącznie administrator. */
    public static function canExportAudit(?string $role, ?string $email = null): bool
    {
        return self::isAdmin($role, $email);
    }

    /** Zarządzanie kontami, backup, logi serwera. */
    public static function canManageUsers(?string $role, ?string $email = null): bool
    {
        return self::isAdmin($role, $email);
    }

    /** Krótki opis roli przy tworzeniu konta. */
    public static function hint(?string $role): string
    {
        return match (self::normalize($role)) {
            'admin' => 'Pełny dostęp: konta, backup, RODO, cała baza. Nadawaj oszczędnie.',
            'koordynator' => 'Biuro: skrzynka WWW, przydział, montaże. Bez użytkowników i backupu.',
            default => 'Tylko własne leady: lista, karta, komentarze do biura.',
        };
    }
}
