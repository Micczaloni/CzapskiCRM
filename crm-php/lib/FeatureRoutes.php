<?php
declare(strict_types=1);

namespace Crm;

/**
 * Trasy nowych funkcji (kanban, RODO export, backup, merge, szablony…).
 * Wywoływane z index.php po autoryzacji.
 */
final class FeatureRoutes
{
    /** @return bool true = obsłużono (caller should exit) */
    public static function tryPage(string $path, string $method, array $user, string $email, bool $seeAll): bool
    {
        if ($path === '/kanban') {
            $slug = (string) ($_GET['pipeline'] ?? 'czyste-powietrze');
            if (!Pipelines::exists($slug)) {
                $slug = 'czyste-powietrze';
            }
            $pipe = Pipelines::get($slug);
            $deals = Db::listDealsForUser(
                $email,
                $seeAll,
                null,
                $pipe['titles'] ?? null,
                Roles::isAdmin($user['role'] ?? null, $email)
            );
            $cols = StageLabels::columnsForPipeline($slug);
            $contactIds = [];
            foreach ($deals as $d) {
                $cid = (int) ($d['contact_id'] ?? 0);
                if ($cid > 0) {
                    $contactIds[] = $cid;
                }
            }
            $contactsById = $contactIds !== [] ? Db::getContactsByIds($contactIds) : [];
            render('kanban', [
                'user' => $user,
                'nav' => 'kanban',
                'pipeline' => $slug,
                'columns' => $cols,
                'deals' => $deals,
                'pipelines' => Pipelines::forNav(),
                'contactsById' => $contactsById,
            ]);
            return true;
        }

        if ($path === '/mapa') {
            $installs = Db::listInstallJobs(date('Y-m-d', strtotime('-30 days')), date('Y-m-d', strtotime('+60 days')), '');
            $deals = Db::listDealsForUser($email, $seeAll, null, null, Roles::isAdmin($user['role'] ?? null, $email));
            // Handlowiec: tylko montaże powiązane z jego leadami (bez adresów/ekip cudzych zleceń)
            if (!$seeAll) {
                $ownDealIds = [];
                foreach ($deals as $d) {
                    $ownDealIds[(int) ($d['id'] ?? 0)] = true;
                }
                $installs = array_values(array_filter(
                    $installs,
                    static function (array $job) use ($ownDealIds): bool {
                        $did = (int) ($job['deal_id'] ?? 0);
                        return $did > 0 && isset($ownDealIds[$did]);
                    }
                ));
            }
            $slice = array_slice($deals, 0, 200);
            $contactIds = [];
            foreach ($slice as $d) {
                $cid = (int) ($d['contact_id'] ?? 0);
                if ($cid > 0) {
                    $contactIds[$cid] = true;
                }
            }
            $contactsById = $contactIds !== []
                ? Db::listContactsByIds(array_keys($contactIds))
                : [];
            $cmap = [];
            foreach ($contactsById as $c) {
                $cmap[(int) ($c['id'] ?? 0)] = $c;
            }
            $points = [];
            foreach ($slice as $d) {
                $cid = (int) ($d['contact_id'] ?? 0);
                $c = $cid > 0 ? ($cmap[$cid] ?? null) : null;
                $q = trim((string) ($c['name'] ?? '')) . ' ' . trim((string) ($d['title'] ?? ''));
                $points[] = [
                    'deal_id' => (int) $d['id'],
                    'label' => (string) ($c['name'] ?? ('Lead #' . $d['id'])),
                    'osm' => 'https://www.openstreetmap.org/search?query=' . rawurlencode($q !== ' ' ? $q : ('Lead ' . $d['id'])),
                    'lat' => $c['lat'] ?? null,
                    'lng' => $c['lng'] ?? null,
                ];
            }
            render('mapa', [
                'user' => $user,
                'nav' => 'mapa',
                'points' => $points,
                'installs' => $installs,
            ]);
            return true;
        }

        if ($path === '/backup/download' && $method === 'GET') {
            if (!Roles::isAdmin($user['role'] ?? null, $email)) {
                render_error_page(403, 'Brak dostępu', 'Pobieranie backupu tylko dla admina.', '/backup', 'Wróć');
            }
            if (!ReauthGuard::isConfirmed($email, 'backup_download')) {
                render_error_page(
                    403,
                    'Wymagane potwierdzenie',
                    'Potwierdź hasło w panelu kopii zapasowej, potem pobierz ponownie.',
                    '/backup',
                    'Wróć'
                );
            }
            $rl = RateLimit::hit('backup:download:' . strtolower($email), 20, 3600, 3600);
            if (!$rl['ok']) {
                render_error_page(429, 'Zbyt wiele pobrań', 'Spróbuj ponownie za chwilę.', '/backup', 'Wróć');
            }
            $basename = basename((string) ($_GET['file'] ?? ''));
            $abs = Backup::absolutePath($basename);
            if ($abs === null) {
                render_error_page(404, 'Brak pliku', 'Nie znaleziono tej kopii zapasowej.', '/backup', 'Wróć');
            }
            Db::addAudit($email, 'backup_download', null, null, null, $basename);
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $basename) . '"');
            header('Content-Length: ' . (string) filesize($abs));
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, no-store');
            readfile($abs);
            exit;
        }

        if ($path === '/backup') {
            if (!Roles::isAdmin($user['role'] ?? null, $email)) {
                render_error_page(403, 'Brak dostępu', 'Backup tylko dla admina.', '/', 'Wróć');
            }
            $msg = null;
            $err = null;
            if ($method === 'POST') {
                Csrf::requireValid();
                $action = (string) ($_POST['action'] ?? '');
                if ($action === 'run') {
                    $r = Backup::run(true);
                    $msg = $r['message'] ?? ($r['ok'] ? 'OK' : 'Błąd');
                    if (empty($r['ok'])) {
                        $err = $r['error'] ?? $msg;
                        $msg = null;
                    }
                } elseif ($action === 'restore') {
                    $r = Backup::restore((string) ($_POST['file'] ?? ''));
                    if (!empty($r['ok'])) {
                        $msg = $r['message'] ?? 'Przywrócono';
                        Db::addAudit($email, 'backup_restore', null, null, null, (string) ($_POST['file'] ?? ''));
                    } else {
                        $err = $r['error'] ?? 'Błąd restore';
                    }
                }
            }
            render('backup', [
                'user' => $user,
                'nav' => 'backup',
                'files' => Backup::listFiles(),
                'msg' => $msg,
                'err' => $err,
            ]);
            return true;
        }

        if ($path === '/merge') {
            if (!Roles::canSeeAllDeals($user['role'] ?? null, $email)) {
                render_error_page(403, 'Brak dostępu', 'Merge tylko dla biura/admina.', '/', 'Wróć');
            }
            $msg = null;
            $err = null;
            if ($method === 'POST') {
                Csrf::requireValid();
                try {
                    $kind = (string) ($_POST['kind'] ?? 'contact');
                    $keep = (int) ($_POST['keep_id'] ?? 0);
                    $drop = (int) ($_POST['drop_id'] ?? 0);
                    if ($kind === 'deal') {
                        ContactMerge::mergeDeals($keep, $drop, $email);
                        $msg = "Połączono leady → #{$keep}";
                    } else {
                        ContactMerge::mergeContacts($keep, $drop, $email);
                        $msg = "Połączono kontakty → #{$keep}";
                    }
                } catch (\Throwable $e) {
                    $err = $e->getMessage();
                }
            }
            render('merge', ['user' => $user, 'nav' => 'merge', 'msg' => $msg, 'err' => $err]);
            return true;
        }

        if ($path === '/szablony-ofert') {
            if (!Roles::canSeeAllDeals($user['role'] ?? null, $email)) {
                render_error_page(403, 'Brak dostępu', 'Szablony ofert - biuro/admin.', '/', 'Wróć');
            }
            $msg = null;
            $err = null;
            if ($method === 'POST') {
                Csrf::requireValid();
                $action = (string) ($_POST['action'] ?? '');
                try {
                    if ($action === 'save') {
                        $keys = preg_split('/\s*,\s*/', (string) ($_POST['field_keys'] ?? '')) ?: [];
                        OfferTemplates::save(
                            (string) ($_POST['name'] ?? ''),
                            array_values(array_filter($keys)),
                            (string) ($_POST['body_html'] ?? ''),
                            (string) ($_POST['price_note'] ?? ''),
                            (string) ($_POST['power_note'] ?? ''),
                            (string) ($_POST['terms_note'] ?? ''),
                            $email,
                            ((int) ($_POST['id'] ?? 0)) ?: null
                        );
                        $msg = 'Zapisano szablon oferty.';
                    } elseif ($action === 'delete') {
                        OfferTemplates::delete((int) ($_POST['id'] ?? 0));
                        $msg = 'Usunięto.';
                    }
                } catch (\Throwable $e) {
                    $err = $e->getMessage();
                }
            }
            render('szablony_ofert', [
                'user' => $user,
                'nav' => 'szablony-ofert',
                'templates' => OfferTemplates::all(),
                'msg' => $msg,
                'err' => $err,
            ]);
            return true;
        }

        if ($path === '/szablony-email') {
            if (!Roles::canSeeAllDeals($user['role'] ?? null, $email)) {
                render_error_page(403, 'Brak dostępu', 'Szablony e-mail - biuro/admin.', '/', 'Wróć');
            }
            $msg = null;
            $err = null;
            if ($method === 'POST') {
                Csrf::requireValid();
                $action = (string) ($_POST['action'] ?? '');
                try {
                    if ($action === 'create') {
                        EmailTemplates::create(
                            (string) ($_POST['name'] ?? ''),
                            (string) ($_POST['subject'] ?? ''),
                            (string) ($_POST['body'] ?? ''),
                            $email
                        );
                        $msg = 'Dodano szablon.';
                    } elseif ($action === 'delete') {
                        EmailTemplates::delete((int) ($_POST['id'] ?? 0));
                        $msg = 'Usunięto.';
                    }
                } catch (\Throwable $e) {
                    $err = $e->getMessage();
                }
            }
            render('szablony_email', [
                'user' => $user,
                'nav' => 'szablony-email',
                'templates' => EmailTemplates::all(),
                'msg' => $msg,
                'err' => $err,
            ]);
            return true;
        }

        return false;
    }

    /** API handlers after auth. @return bool */
    public static function tryApi(string $path, string $method, array $user): bool
    {
        $email = (string) $user['email'];

        if (preg_match('#^/api/deals/(\d+)/tasks$#', $path, $m)) {
            $deal = accessible_deal((int) $m[1], $user);
            if (!$deal) {
                json_response(['ok' => false, 'error' => 'forbidden'], 403);
            }
            if ($method === 'GET') {
                json_response(['ok' => true, 'tasks' => DealTasks::forDeal((int) $m[1])]);
            }
            if ($method === 'POST') {
                $body = body_json() ?: [];
                $vTask = InputValidator::schema([
                    'title'          => ['type' => 'string', 'required' => true, 'minlen' => 1, 'maxlen' => 500],
                    'due_at'         => ['type' => 'string', 'maxlen' => 30],
                    'assigned_email' => ['type' => 'email'],
                ], $body);
                if (!$vTask['ok']) {
                    json_response(['ok' => false, 'error' => $vTask['error']], 400);
                }
                $title = trim(strip_tags((string) ($body['title'] ?? '')));
                $dueRaw = isset($body['due_at']) ? trim((string) $body['due_at']) : '';
                $id = DealTasks::create(
                    (int) $m[1],
                    $title,
                    $dueRaw !== '' ? $dueRaw : null,
                    $email,
                    isset($body['assigned_email']) ? (string) $body['assigned_email'] : null
                );
                $taskLabel = $title . ($dueRaw !== '' ? ' (termin: ' . $dueRaw . ')' : '');
                FieldHistory::record((int) $m[1], 'task.created', null, $taskLabel, $email);
                json_response(['ok' => true, 'id' => $id, 'tasks' => DealTasks::forDeal((int) $m[1])]);
            }
            json_response(['ok' => false, 'error' => 'method'], 405);
        }

        if (preg_match('#^/api/deals/(\d+)/timeline$#', $path, $m)) {
            $deal = accessible_deal((int) $m[1], $user);
            if (!$deal) {
                json_response(['ok' => false, 'error' => 'forbidden'], 403);
            }
            $dealId = (int) $m[1];
            if ($method === 'GET') {
                json_response(['ok' => true, 'timeline' => DealTimeline::forDeal($dealId)]);
            }
            if ($method === 'POST') {
                $body = body_json() ?: [];
                $action = (string) ($body['action'] ?? 'add');
                if ($action === 'delete') {
                    $timelineId = (int) ($body['id'] ?? 0);
                    $item = DealTimeline::deleteOwned($timelineId, $dealId);
                    if (!$item) {
                        json_response(['ok' => false, 'error' => 'not_found'], 404);
                    }
                    $note = trim((string) ($item['note'] ?? ''));
                    $kindLabel = DealTimeline::kindLabel((string) ($item['kind'] ?? 'note'));
                    $deletedLabel = $kindLabel . ($note !== '' ? ': ' . $note : '');
                    FieldHistory::record($dealId, 'timeline.deleted', $deletedLabel, null, $email);
                    json_response(['ok' => true, 'timeline' => DealTimeline::forDeal($dealId)]);
                }
                $kind = (string) ($body['kind'] ?? 'note');
                $note = trim((string) ($body['note'] ?? ''));
                $row = DealTimeline::add(
                    $dealId,
                    $kind,
                    $email,
                    isset($body['happened_at']) ? (string) $body['happened_at'] : null,
                    $note,
                    isset($body['duration_min']) ? (int) $body['duration_min'] : null
                );
                $timelineLabel = DealTimeline::kindLabel($kind) . ($note !== '' ? ': ' . $note : '');
                FieldHistory::record($dealId, 'timeline.add', null, $timelineLabel, $email);
                Db::addAudit($email, 'timeline', $dealId, $kind, null, mb_substr($note, 0, 200));
                json_response(['ok' => true, 'item' => $row, 'timeline' => DealTimeline::forDeal($dealId)]);
            }
            json_response(['ok' => false, 'error' => 'method'], 405);
        }

        if (preg_match('#^/api/deals/(\d+)/activity$#', $path, $m) && $method === 'GET') {
            $deal = accessible_deal((int) $m[1], $user);
            if (!$deal) {
                json_response(['ok' => false, 'error' => 'forbidden'], 403);
            }
            json_response([
                'ok' => true,
                'items' => DealActivityFeed::forDeal((int) $m[1], 100),
            ]);
        }

        if (preg_match('#^/api/deals/(\d+)/next-contact$#', $path, $m) && $method === 'POST') {
            $deal = accessible_deal((int) $m[1], $user);
            if (!$deal) {
                json_response(['ok' => false, 'error' => 'forbidden'], 403);
            }
            $body = body_json() ?: [];
            $at = trim((string) ($body['next_contact_at'] ?? ''));
            Db::setNextContactAt((int) $m[1], $at !== '' ? $at : null);
            json_response(['ok' => true, 'next_contact_at' => $at !== '' ? $at : null, 'message' => 'Zapisano kolejny kontakt']);
        }

        if (preg_match('#^/api/tasks/(\d+)$#', $path, $m) && $method === 'POST') {
            $task = DealTasks::find((int) $m[1]);
            if (!$task) {
                json_response(['ok' => false, 'error' => 'not_found'], 404);
            }
            $deal = accessible_deal((int) ($task['deal_id'] ?? 0), $user);
            if (!$deal) {
                json_response(['ok' => false, 'error' => 'forbidden'], 403);
            }
            $body = body_json() ?: [];
            $action = (string) ($body['action'] ?? 'status');
            $dealId = (int) ($task['deal_id'] ?? 0);
            $taskTitle = trim((string) ($task['title'] ?? ''));
            if ($action === 'delete') {
                FieldHistory::record($dealId, 'task.deleted', $taskTitle !== '' ? $taskTitle : null, null, $email);
                DealTasks::delete((int) $m[1]);
            } else {
                $oldStatus = (($task['status'] ?? 'open') === 'done') ? 'Ukończone' : 'Otwarte';
                $newStatus = ((string) ($body['status'] ?? 'done') === 'done') ? 'Ukończone' : 'Otwarte';
                $statusLine = ($taskTitle !== '' ? $taskTitle . ' · ' : '') . $oldStatus;
                $statusNew = ($taskTitle !== '' ? $taskTitle . ' · ' : '') . $newStatus;
                FieldHistory::record($dealId, 'task.status', $statusLine, $statusNew, $email);
                DealTasks::setStatus((int) $m[1], (string) ($body['status'] ?? 'done'));
            }
            json_response(['ok' => true]);
        }

        if (preg_match('#^/api/deals/(\d+)/stage$#', $path, $m) && $method === 'POST') {
            $deal = accessible_deal((int) $m[1], $user);
            if (!$deal) {
                json_response(['ok' => false, 'error' => 'forbidden'], 403);
            }
            $body = body_json() ?: [];
            $stage = trim((string) ($body['stage_id'] ?? ''));
            if ($stage === '') {
                json_response(['ok' => false, 'error' => 'stage_id required'], 400);
            }
            $slug = Pipelines::slugForTitle((string) ($deal['title'] ?? '')) ?: 'czyste-powietrze';
            if (!StageLabels::isAllowedStage($stage, $slug)) {
                json_response(['ok' => false, 'error' => 'invalid_stage'], 400);
            }
            $old = (string) ($deal['stage_id'] ?? '');
            try {
                Forecast::assertOfferValueForStage($deal, $stage);
            } catch (\InvalidArgumentException $e) {
                json_response(['ok' => false, 'error' => $e->getMessage(), 'code' => 'offer_price_required'], 400);
            }
            Db::setDealStage((int) $m[1], $stage);
            FieldHistory::record((int) $m[1], 'stage_id', $old, $stage, $email);
            Db::addAudit($email, 'stage_change', (int) $m[1], 'stage_id', $old, $stage);
            $fresh = Db::getDeal((int) $m[1]) ?: $deal;
            StageAutomations::onStageChanged($fresh, $old, $stage, $email);
            try {
                Webhooks::dispatch('stage.changed', [
                    'deal_id' => (int) $m[1],
                    'from' => $old,
                    'to' => $stage,
                    'by' => $email,
                ]);
            } catch (\Throwable) {
                /* ignore */
            }
            json_response(['ok' => true, 'stage_id' => $stage]);
        }

        if (preg_match('#^/api/deals/(\d+)/history$#', $path, $m) && $method === 'GET') {
            $deal = accessible_deal((int) $m[1], $user);
            if (!$deal) {
                json_response(['ok' => false, 'error' => 'forbidden'], 403);
            }
            json_response(['ok' => true, 'history' => FieldHistory::forDealUi((int) $m[1], $deal)]);
        }

        if (preg_match('#^/api/deals/(\d+)/anonymize$#', $path, $m) && $method === 'POST') {
            if (!Roles::isAdmin($user['role'] ?? null, $email)) {
                json_response(['ok' => false, 'error' => 'admin_only'], 403);
            }
            ReauthGuard::requireFor($email, 'deal_anonymize');
            $stats = DealLifecycle::anonymize((int) $m[1], $email);
            ReauthGuard::revoke(); // jednorazowe potwierdzenie = zużyte
            SecurityLog::bulkDelete($email, 1, 'deal_anonymize');
            json_response(['ok' => true, 'stats' => $stats]);
        }

        if (preg_match('#^/api/deals/(\d+)/delete$#', $path, $m) && $method === 'POST') {
            if (!Roles::isAdmin($user['role'] ?? null, $email)) {
                json_response(['ok' => false, 'error' => 'admin_only'], 403);
            }
            ReauthGuard::requireFor($email, 'deal_delete');
            DealLifecycle::delete((int) $m[1], $email);
            ReauthGuard::revoke();
            SecurityLog::bulkDelete($email, 1, 'deal_delete');
            json_response(['ok' => true]);
        }

        if (preg_match('#^/api/deals/(\d+)/offer-fields$#', $path, $m) && $method === 'POST') {
            $deal = accessible_deal((int) $m[1], $user);
            if (!$deal) {
                json_response(['ok' => false, 'error' => 'forbidden'], 403);
            }
            $body = body_json() ?: [];
            Db::setOfferFields(
                (int) $m[1],
                trim((string) ($body['offer_price'] ?? '')) ?: null,
                trim((string) ($body['offer_power'] ?? '')) ?: null,
                trim((string) ($body['offer_terms'] ?? '')) ?: null,
                $email
            );
            json_response(['ok' => true]);
        }

        if (preg_match('#^/api/deals/(\d+)/email-client$#', $path, $m) && $method === 'POST') {
            $deal = accessible_deal((int) $m[1], $user);
            if (!$deal) {
                json_response(['ok' => false, 'error' => 'forbidden'], 403);
            }
            if (!Mail::enabled()) {
                json_response(['ok' => false, 'error' => 'SMTP wyłączone'], 400);
            }
            $body = body_json() ?: [];
            try {
                $ok = EmailTemplates::sendToClient((int) $m[1], (int) ($body['template_id'] ?? 0), $email);
                json_response(['ok' => $ok]);
            } catch (\Throwable $e) {
                json_response(['ok' => false, 'error' => Security::publicError('Nie udało się wysłać maila', $e)], 400);
            }
        }

        if (preg_match('#^/api/deals/(\d+)/ai$#', $path, $m) && $method === 'GET') {
            $deal = accessible_deal((int) $m[1], $user);
            if (!$deal) {
                json_response(['ok' => false, 'error' => 'forbidden'], 403);
            }
            $c = null;
            $cid = (int) ($deal['contact_id'] ?? 0);
            if ($cid > 0) {
                $c = Db::getContact($cid);
            }
            json_response(AiAssist::summarizeDeal($deal, $c));
        }

        if (preg_match('#^/api/contacts/(\d+)/rodo-export$#', $path, $m) && $method === 'GET') {
            if (!Roles::isAdmin($user['role'] ?? null, $email)) {
                json_response(['ok' => false, 'error' => 'admin_only'], 403);
            }
            ExportToken::assertValid($email, $path, ExportToken::queryFromRequest());
            $pkg = RodoExport::packageForContact((int) $m[1]);
            Rodo::logAccess($email, 'contact', (string) (int) $m[1], 'export', 'rodo_package');
            Rodo::addSubjectRequest((int) $m[1], (string) (($pkg['contact']['email'] ?? '') ?: ''), (string) (($pkg['contact']['phone'] ?? '') ?: ''), 'access', $email, 'eksport JSON');
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="rodo-kontakt-' . (int) $m[1] . '.json"');
            header('Cache-Control: no-store');
            echo json_encode($pkg, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($path === '/api/validate' && $method === 'POST') {
            $body = body_json() ?: [];
            $errors = [];
            if (isset($body['nip'])) {
                $e = Validators::assertNip((string) $body['nip']);
                if ($e) {
                    $errors['nip'] = $e;
                }
            }
            if (isset($body['pesel'])) {
                $e = Validators::assertPesel((string) $body['pesel']);
                if ($e) {
                    $errors['pesel'] = $e;
                }
            }
            json_response(['ok' => $errors === [], 'errors' => $errors]);
        }

        return false;
    }

    public static function force2faRequired(array $user): bool
    {
        if (Config::twoFactorSuspended()) return false;
        if (QaTestWindow::forUser($user)) return false;
        $mode = strtolower(Config::get('FORCE_2FA', 'off'));
        if ($mode === '' || $mode === '0' || $mode === 'off' || $mode === 'false') {
            return false;
        }
        $enabled = (int) ($user['totp_enabled'] ?? 0) === 1;
        if ($enabled) {
            return false;
        }
        if ($mode === 'all') {
            return true;
        }
        // admin | staff | office — wymuś 2FA u ról z pełnym widokiem PII (admin + koordynator)
        if (in_array($mode, ['admin', 'staff', 'office'], true)) {
            return Roles::canSeeAllDeals($user['role'] ?? null, (string) ($user['email'] ?? ''));
        }
        return Roles::isAdmin($user['role'] ?? null, (string) ($user['email'] ?? ''));
    }

    /** Soft reminder: uprzywilejowany użytkownik bez 2FA (gdy FORCE_2FA wyłączone). */
    public static function shouldRemind2fa(array $user): bool
    {
        if (Config::twoFactorSuspended()) return false;
        if ((int) ($user['totp_enabled'] ?? 0) === 1) {
            return false;
        }
        if (self::force2faRequired($user)) {
            return false; // hard gate ma własny komunikat
        }
        return Roles::canSeeAllDeals($user['role'] ?? null, (string) ($user['email'] ?? ''));
    }
}
