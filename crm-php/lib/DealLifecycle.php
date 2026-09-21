<?php
declare(strict_types=1);

namespace Crm;

final class DealLifecycle
{
    /**
     * Automatyczna retencja leadów wg art. 5(1)(e) RODO — zasada ograniczenia przechowywania.
     *
     * Podstawy prawne i domyślne okresy (konfigurowalne przez .env):
     *   RETENTION_DAYS_CLOSED   – leady zamknięte/odrzucone          (domyślnie 365 dni)
     *   RETENTION_DAYS_INACTIVE – leady bez zmiany przez X dni        (domyślnie 730 dni)
     *   RETENTION_DAYS_MAX      – absolutny max bez względu na status  (domyślnie 1825 = 5 lat)
     *
     * Akcja: anonimizacja danych (nie usunięcie rekordu — potrzebna historia biznesowa).
     * Usunięcie jest osobną operacją (RODO art. 17 – żądanie osoby).
     *
     * @return array{anonymized:int, checked:int, errors:int}
     */
    public static function purgeByRetention(bool $dryRun = false): array
    {
        $daysClosedCfg  = max(30,  min(3650, (int) Config::get('RETENTION_DAYS_CLOSED',   '365')));
        $daysInactiveCfg = max(90, min(3650, (int) Config::get('RETENTION_DAYS_INACTIVE', '730')));
        $daysMaxCfg      = max(180, min(9125, (int) Config::get('RETENTION_DAYS_MAX',     '1825')));

        $cutoffClosed   = date('c', time() - $daysClosedCfg  * 86400);
        $cutoffInactive = date('c', time() - $daysInactiveCfg * 86400);
        $cutoffMax      = date('c', time() - $daysMaxCfg      * 86400);

        // Stadia uznawane za zakończone (www + ogólne)
        $closedStages = ['LOSE', 'LOST', 'JUNK', 'WON', 'odrzucony', 'nieaktywny', 'anulowany', 'zrealizowany', 'odmowa', 'resigned', 'closed', 'won', 'lost'];
        $placeholders = implode(',', array_fill(0, count($closedStages), '?'));

        $sql = "SELECT id, partner_email FROM deals
                WHERE COALESCE(anonymized, 0) = 0 AND (
                    (stage_id IN ($placeholders) AND date_modify < ?)
                    OR (date_modify < ?)
                    OR (date_create < ?)
                )";
        $st = Db::pdo()->prepare($sql);
        $params = array_merge($closedStages, [$cutoffClosed, $cutoffInactive, $cutoffMax]);
        $st->execute($params);
        $rows = $st->fetchAll() ?: [];

        $anonymized = 0;
        $errors = 0;
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            if ($dryRun) {
                $anonymized++;
                continue;
            }
            try {
                self::anonymize($id, 'retention-cron');
                Rodo::logAccess('system', 'deal', (string) $id, 'auto_anonymize', 'retention policy');
                $anonymized++;
            } catch (\Throwable $e) {
                $errors++;
                ServerLog::error('rodo', 'Błąd anonimizacji retencyjnej', ['deal_id' => $id, 'error' => $e->getMessage()]);
            }
        }

        ServerLog::info('rodo', 'Cron retencja leadów', [
            'checked' => count($rows),
            'anonymized' => $anonymized,
            'errors' => $errors,
            'dry_run' => $dryRun,
            'cutoff_closed' => $cutoffClosed,
            'cutoff_inactive' => $cutoffInactive,
            'cutoff_max' => $cutoffMax,
        ]);

        return ['anonymized' => $anonymized, 'checked' => count($rows), 'errors' => $errors];
    }

    /**
     * Głęboka anonimizacja wg art. 17 RODO — nieodwracalna, obejmuje wszystkie tabele powiązane.
     *
     * Zakres (EROD: anonimizacja musi być nieodwracalna i kompletna):
     *  - kontakt (name, phone, email, adres)
     *  - deal (tytuł, pola custom, cena, moc, warunki)
     *  - field_history (wartości historyczne → [redacted])
     *  - deal_comments (treść komentarzy → [zanonimizowany])
     *  - deal_files (usunięcie wpisów, fizyczne pliki NIE SĄ usuwane automatycznie — wymaga osobnego procesu)
     *  - deal_tasks (opis zadań → [redacted])
     *  - mail_messages (temat + treść → [redacted])
     *  - rodo_consents (zachowane dla dowodu — nie usuwa!)
     *  - flaga consent_withdrawn jeśli była aktywna
     *
     * @throws \RuntimeException gdy lead nie istnieje
     * @return array{contact_id:int,fields_redacted:int,comments_redacted:int,history_redacted:int,files_deleted:int,mails_redacted:int}
     */
    public static function anonymize(int $dealId, string $by): array
    {
        $deal = Db::getDeal($dealId);
        if (!$deal) {
            throw new \RuntimeException('Lead nie istnieje');
        }

        $pdo = Db::pdo();
        $pdo->beginTransaction();
        $stats = ['contact_id' => 0, 'fields_redacted' => 0, 'comments_redacted' => 0,
                  'history_redacted' => 0, 'files_deleted' => 0, 'mails_redacted' => 0];
        try {
            // 1. Kontakt — dane osobowe (tylko kolumny istniejące w contacts: name, phone, email, opcj. lat/lng)
            $cid = (int) ($deal['contact_id'] ?? 0);
            if ($cid > 0) {
                $pdo->prepare(
                    'UPDATE contacts SET name = ?, phone = NULL, email = NULL WHERE id = ?'
                )->execute(['[zanonimizowany #' . $cid . ']', $cid]);
                try {
                    $pdo->prepare('UPDATE contacts SET lat = NULL, lng = NULL WHERE id = ?')->execute([$cid]);
                } catch (\Throwable) {
                    /* lat/lng opcjonalne (FeatureSchema) */
                }
                $stats['contact_id'] = $cid;
            }

            // 2. Pola custom — wszystkie wartości tekstowe
            $fields = is_array($deal['fields'] ?? null) ? $deal['fields'] : [];
            $fieldsRedacted = 0;
            foreach ($fields as $k => $v) {
                if (is_string($v) && $v !== '') {
                    $fields[$k] = '[redacted]';
                    $fieldsRedacted++;
                }
            }
            $pdo->prepare(
                "UPDATE deals SET title = ?, custom_fields = ?, pesel_hash = NULL,
                 offer_price = NULL, offer_power = NULL, offer_terms = NULL,
                 anonymized = 1, date_modify = ? WHERE id = ?"
            )->execute([
                'Lead #' . $dealId . ' (zanonimizowany)',
                Db::encodeDealCustomFields($fields)['json'],
                date('c'),
                $dealId,
            ]);
            $stats['fields_redacted'] = $fieldsRedacted;

            // 3. Historia zmian pól — wartości old/new
            try {
                $st = $pdo->prepare(
                    "UPDATE field_history SET old_value = '[redacted]', new_value = '[redacted]'
                     WHERE deal_id = ? AND field_id IN
                     ('UF_CRM_CONTACT_NAME','UF_CRM_PHONE','UF_CRM_EMAIL','client_name','client_phone','client_email',
                      'contact.name','contact.phone','contact.email',
                      'COMMENTS','UF_CRM_1_COMMENTS')"
                );
                $st->execute([$dealId]);
                $stats['history_redacted'] = $st->rowCount();
            } catch (\Throwable) { /* tabela może nie istnieć */ }

            // 4. Komentarze — zastąpienie treści znacznikiem anonimizacji (zachowujemy datę/autora dla historii)
            $st = $pdo->prepare(
                "UPDATE deal_comments SET body = '[komentarz zanonimizowany - art.17 RODO]' WHERE deal_id = ?"
            );
            $st->execute([$dealId]);
            $stats['comments_redacted'] = $st->rowCount();

            // 5. Zadania — opis
            try {
                $pdo->prepare("UPDATE deal_tasks SET description = '[redacted]' WHERE deal_id = ?")->execute([$dealId]);
            } catch (\Throwable) { /* ignore */ }

            // 6. Pliki — usuń wpisy z bazy (fizyczne pliki oznaczone do usunięcia)
            try {
                $st = $pdo->prepare("SELECT id, file_path FROM deal_files WHERE deal_id = ?");
                $st->execute([$dealId]);
                $fileRows = $st->fetchAll() ?: [];
                $pdo->prepare('DELETE FROM deal_files WHERE deal_id = ?')->execute([$dealId]);
                $stats['files_deleted'] = count($fileRows);
                // Fizyczne usunięcie plików (best-effort, poza transakcją)
                foreach ($fileRows as $fr) {
                    $fp = (string) ($fr['file_path'] ?? '');
                    if ($fp !== '' && file_exists($fp)) {
                        @unlink($fp);
                    }
                }
            } catch (\Throwable) { /* ignore */ }

            // 7. Wiadomości e-mail — subject i body
            try {
                $pdo->prepare(
                    "UPDATE mail_messages SET subject = '[zanonimizowany]', body = '[redacted]'
                     WHERE deal_id = ?"
                )->execute([$dealId]);
                $stats['mails_redacted'] = 1;
            } catch (\Throwable) { /* ignore */ }

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        Db::addAudit($by, 'deal_anonymize', $dealId, null, null, 'rodo|deep|' . json_encode($stats));
        Rodo::logAccess($by, 'deal', (string) $dealId, 'anonymize', 'art17_gdpr deep');
        Cache::bustDeals();

        return $stats;
    }

    public static function delete(int $dealId, string $by): void
    {
        $deal = Db::getDeal($dealId);
        if (!$deal) {
            throw new \RuntimeException('Lead nie istnieje');
        }
        $cid = (int) ($deal['contact_id'] ?? 0);
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM deal_comments WHERE deal_id = ?')->execute([$dealId]);
            $pdo->prepare('DELETE FROM deal_files WHERE deal_id = ?')->execute([$dealId]);
            $pdo->prepare('DELETE FROM deal_tasks WHERE deal_id = ?')->execute([$dealId]);
            $pdo->prepare('DELETE FROM field_history WHERE deal_id = ?')->execute([$dealId]);
            $pdo->prepare('DELETE FROM mail_messages WHERE deal_id = ?')->execute([$dealId]);
            $pdo->prepare('DELETE FROM install_jobs WHERE deal_id = ?')->execute([$dealId]);
            $pdo->prepare('DELETE FROM deals WHERE id = ?')->execute([$dealId]);

            // Usunięcie leada nie może zostawiać kontaktu z PII bez żadnej drogi sprzątania.
            if ($cid > 0) {
                $st = $pdo->prepare('SELECT COUNT(*) FROM deals WHERE contact_id = ?');
                $st->execute([$cid]);
                $remaining = (int) $st->fetchColumn();
                if ($remaining === 0) {
                    $pdo->prepare(
                        'UPDATE contacts SET name = ?, phone = NULL, email = NULL WHERE id = ?'
                    )->execute(['[usunięty kontakt #' . $cid . ']', $cid]);
                    try {
                        $pdo->prepare('UPDATE contacts SET lat = NULL, lng = NULL WHERE id = ?')->execute([$cid]);
                    } catch (\Throwable) {
                        /* lat/lng opcjonalne */
                    }
                    $pdo->prepare('DELETE FROM contacts WHERE id = ?')->execute([$cid]);
                }
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        Db::addAudit($by, 'deal_delete', $dealId, null, null, 'rodo|contact_cascade');
        Cache::bustDeals();
    }

    /**
     * Usuwa kontakty bez żadnego leada (osierocone po starym „Usuń lead”).
     *
     * @return array{deleted:int,ids:list<int>}
     */
    public static function purgeOrphanContacts(string $by, int $limit = 500): array
    {
        $limit = max(1, min(5000, $limit));
        $st = Db::pdo()->query(
            'SELECT c.id FROM contacts c
             WHERE NOT EXISTS (SELECT 1 FROM deals d WHERE d.contact_id = c.id)
             ORDER BY c.id
             LIMIT ' . $limit
        );
        $ids = array_map(static fn ($r) => (int) ($r['id'] ?? 0), $st->fetchAll() ?: []);
        $ids = array_values(array_filter($ids, static fn (int $id): bool => $id > 0));
        if ($ids === []) {
            return ['deleted' => 0, 'ids' => []];
        }
        $pdo = Db::pdo();
        $del = $pdo->prepare('DELETE FROM contacts WHERE id = ?');
        foreach ($ids as $id) {
            $del->execute([$id]);
        }
        Db::addAudit($by, 'contacts_purge_orphans', null, null, null, 'count=' . count($ids));
        Rodo::logAccess($by, 'contact', 'orphans', 'delete', 'purge ' . count($ids));
        return ['deleted' => count($ids), 'ids' => $ids];
    }
}
