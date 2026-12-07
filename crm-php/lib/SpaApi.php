<?php
declare(strict_types=1);

namespace Crm;

/**
 * Thin JSON wrappers for SPA. Same Auth/Roles/CSRF as HTML pages.
 * Does not change SQLite schema or existing /api/* behavior.
 */
final class SpaApi
{
    /** @return bool true = handled (caller should stop) */
    public static function tryApi(string $path, string $method, array $user): bool
    {
        $email = (string) $user['email'];
        $seeAll = Roles::canSeeAllDeals($user['role'] ?? null, $email);
        $isAdmin = Roles::isAdmin($user['role'] ?? null, $email);

        if ($path === '/api/contacts' && $method === 'GET') {
            $q = trim((string) ($_GET['q'] ?? ''));
            json_response([
                'ok' => true,
                'contacts' => Db::listContactsForUser($email, $seeAll, $q !== '' ? $q : null),
            ]);
        }

        if ($path === '/api/contacts/purge-orphans' && $method === 'POST') {
            if (!$isAdmin) {
                json_response(['ok' => false, 'error' => 'admin_only'], 403);
            }
            ReauthGuard::requireFor($email, 'rodo_erase');
            $r = DealLifecycle::purgeOrphanContacts($email);
            json_response(['ok' => true] + $r);
        }

        if (preg_match('#^/api/contacts/(\d+)$#', $path, $m) && $method === 'GET') {
            $contactId = (int) $m[1];
            if (!$seeAll) {
                $allowed = Db::filterAccessibleContactIds([$contactId], $email, false);
                if ($allowed === []) {
                    json_response(['ok' => false, 'error' => 'forbidden'], 403);
                }
            }
            $c = Db::getContact($contactId);
            if (!$c) {
                json_response(['ok' => false, 'error' => 'not_found'], 404);
            }
            $contactDeals = Db::listDealsByContact($contactId);
            if (!$seeAll) {
                $contactDeals = array_values(array_filter(
                    $contactDeals,
                    static fn ($d) => strtolower((string) ($d['partner_email'] ?? '')) === strtolower($email)
                ));
            } elseif (!$isAdmin) {
                $contactDeals = array_values(array_filter(
                    $contactDeals,
                    static fn ($d) => trim((string) ($d['partner_email'] ?? '')) !== ''
                ));
            }
            $recentAudit = [];
            foreach (array_slice($contactDeals, 0, 3) as $d) {
                foreach (Db::listAuditForDeal((int) $d['id'], 5) as $a) {
                    $recentAudit[] = array_merge($a, [
                        'dealTitle' => $d['title'] ?? '',
                        'display' => AuditLabels::describe($a),
                    ]);
                }
            }
            usort($recentAudit, static fn ($a, $b) => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));
            $installs = [];
            foreach ($contactDeals as $d) {
                foreach (InstallJobs::forDeal((int) ($d['id'] ?? 0)) as $job) {
                    $installs[] = [
                        'id' => (int) ($job['id'] ?? 0),
                        'title' => (string) ($job['title'] ?? ''),
                        'scheduled_at' => (string) ($job['scheduled_at'] ?? ''),
                        'address' => (string) ($job['address'] ?? ''),
                        'status' => (string) ($job['status'] ?? ''),
                        'deal_id' => (int) ($d['id'] ?? 0),
                        'pipeline' => Pipelines::slugForTitle($d['title'] ?? null),
                    ];
                }
            }
            usort($installs, static fn ($a, $b) => strcmp((string) ($b['scheduled_at'] ?? ''), (string) ($a['scheduled_at'] ?? '')));
            Rodo::logAccess($email, 'contact', (string) $contactId, 'view', (string) ($c['name'] ?? ''));
            json_response([
                'ok' => true,
                'contact' => $c,
                'deals' => array_map(static function (array $d): array {
                    return [
                        'id' => (int) ($d['id'] ?? 0),
                        'title' => (string) ($d['title'] ?? ''),
                        'stage_id' => $d['stage_id'] ?? null,
                        'stage_label' => StageLabels::format($d['stage_id'] ?? null, Pipelines::slugForTitle($d['title'] ?? null)),
                        'partner_email' => $d['partner_email'] ?? null,
                        'pipeline' => Pipelines::slugForTitle($d['title'] ?? null),
                    ];
                }, $contactDeals),
                'installs' => array_slice($installs, 0, 20),
                'recentAudit' => array_slice($recentAudit, 0, 15),
            ]);
        }

        if ($path === '/api/drive') {
            $cat = trim((string) ($_GET['category'] ?? $_POST['category'] ?? 'dysk'));
            if (!in_array($cat, ['dysk', 'wiedza', 'umowy', 'kalkulator'], true)) {
                $cat = 'dysk';
            }
            if ($method === 'GET') {
                json_response([
                    'ok' => true,
                    'category' => $cat,
                    'can_edit' => Roles::canManageDriveLinks($user['role'] ?? null, $email),
                    'calculator_url' => $cat === 'kalkulator' ? Config::calculatorDriveUrl() : null,
                    'links' => Db::listDriveLinks($cat),
                ]);
            }
            if ($method === 'POST') {
                if (!Roles::canManageDriveLinks($user['role'] ?? null, $email)) {
                    json_response(['ok' => false, 'error' => 'forbidden'], 403);
                }
                $body = body_json();
                $action = (string) ($body['action'] ?? '');
                if ($action === 'add') {
                    $url = trim((string) ($body['url'] ?? ''));
                    if ($url === '' || !preg_match('#^https://#i', $url)) {
                        json_response(['ok' => false, 'error' => 'Podaj poprawny URL https://'], 400);
                    }
                    $id = Db::insertDriveLink([
                        'title' => trim((string) ($body['title'] ?? 'Bez nazwy')),
                        'url' => $url,
                        'category' => $cat,
                        'program' => trim((string) ($body['program'] ?? '')) ?: null,
                        'description' => trim((string) ($body['description'] ?? '')) ?: null,
                        'created_by' => $email,
                    ]);
                    json_response(['ok' => true, 'id' => $id, 'links' => Db::listDriveLinks($cat)]);
                }
                if ($action === 'delete') {
                    Db::deleteDriveLink((int) ($body['id'] ?? 0));
                    json_response(['ok' => true, 'links' => Db::listDriveLinks($cat)]);
                }
                json_response(['ok' => false, 'error' => 'unknown_action'], 400);
            }
        }

        if ($path === '/api/users') {
            if (!$isAdmin) {
                json_response(['ok' => false, 'error' => 'admin_only'], 403);
            }
            if ($method === 'GET') {
                $q = strtolower(trim((string) ($_GET['q'] ?? '')));
                $roleFilter = strtolower(trim((string) ($_GET['role'] ?? '')));
                $rows = Db::listUsers();
                $adminEmails = [];
                foreach (Config::adminEmails() as $ae) {
                    $adminEmails[strtolower(trim($ae))] = true;
                }
                $out = [];
                foreach ($rows as $row) {
                    $re = strtolower((string) ($row['email'] ?? ''));
                    $role = Roles::normalize($row['role'] ?? null);
                    if ($q !== '' && !str_contains($re, $q) && !str_contains(strtolower((string) ($row['display_name'] ?? '')), $q)) {
                        continue;
                    }
                    if (in_array($roleFilter, ['admin', 'koordynator', 'handlowiec'], true) && $role !== $roleFilter) {
                        continue;
                    }
                    $row['role'] = $role;
                    $row['role_label'] = Roles::label($role);
                    $row['role_hint'] = Roles::hint($role);
                    $row['env_admin'] = isset($adminEmails[$re]);
                    $out[] = $row;
                }
                json_response([
                    'ok' => true,
                    'users' => $out,
                    'admin_count' => Db::countActiveAdmins(),
                    'role_hints' => [
                        'handlowiec' => Roles::hint('handlowiec'),
                        'koordynator' => Roles::hint('koordynator'),
                        'admin' => Roles::hint('admin'),
                    ],
                ]);
            }
            if ($method === 'POST') {
                $body = body_json();
                // Walidacja schematu wspólna dla akcji na użytkownikach
                $vUsers = InputValidator::schema([
                    'action'       => ['type' => 'enum', 'required' => true, 'values' => ['create','update','delete','send_reset']],
                    'email'        => ['type' => 'email'],
                    'display_name' => ['type' => 'string', 'maxlen' => 100],
                    'role'         => ['type' => 'enum', 'values' => ['admin','koordynator','handlowiec','partner','viewer']],
                    'password'     => ['type' => 'string', 'maxlen' => 200],
                ], $body);
                if (!$vUsers['ok']) {
                    json_response(['ok' => false, 'error' => $vUsers['error']], 400);
                }
                $action = trim((string) ($body['action'] ?? ''));
                $targetEmail = Security::sanitizeEmail((string) ($body['email'] ?? ''));
                if ($action === 'create') {
                    if ($targetEmail === '') {
                        json_response(['ok' => false, 'error' => 'Podaj prawidłowy e-mail.'], 400);
                    }
                    if (Db::findUserByEmail($targetEmail)) {
                        json_response(['ok' => false, 'error' => 'Konto z tym e-mailem już istnieje.'], 409);
                    }
                    $role = Roles::normalize((string) ($body['role'] ?? 'handlowiec'));
                    if ($role === 'admin' && empty($body['confirm_admin'])) {
                        json_response(['ok' => false, 'error' => 'Potwierdź nadanie roli administratora (confirm_admin).'], 400);
                    }
                    if ($role === 'admin') {
                        ReauthGuard::requireFor($email, 'user_role_change');
                    }
                    $display = trim((string) ($body['display_name'] ?? ''));
                    $newPass = (string) ($body['password'] ?? '');
                    $pwdErr = Security::assertValidPassword($newPass);
                    if ($pwdErr) {
                        json_response(['ok' => false, 'error' => $pwdErr], 400);
                    }
                    Db::upsertUser([
                        'email' => $targetEmail,
                        'display_name' => $display !== '' ? $display : null,
                        'role' => $role,
                        'password_hash' => Password::hash($newPass),
                        'is_active' => 1,
                    ]);
                    Db::setUserPassword($targetEmail, $newPass, true);
                    if (array_key_exists('www_group', $body)) {
                        Db::setUserWwwGroup($targetEmail, (string) ($body['www_group'] ?? ''));
                    }
                    Db::addAudit($email, 'user_create', null, 'email', null, $targetEmail);
                    json_response(['ok' => true, 'message' => 'Utworzono konto ' . $targetEmail]);
                }
                if ($action === 'update' && $targetEmail !== '') {
                    $target = Db::findUserByEmail($targetEmail);
                    if (!$target) {
                        json_response(['ok' => false, 'error' => 'Nie znaleziono użytkownika.'], 404);
                    }
                    $role = Roles::normalize((string) ($body['role'] ?? $target['role'] ?? 'handlowiec'));
                    // Zmiana roli na admin lub reset hasła = operacja wysokiego ryzyka
                    $isRoleEscalation = ($role === 'admin' && Roles::normalize($target['role'] ?? null) !== 'admin');
                    $isPasswordReset  = (string) ($body['password'] ?? '') !== '';
                    if ($isRoleEscalation || $isPasswordReset) {
                        ReauthGuard::requireFor($email, 'user_role_change');
                    }
                    $display = trim((string) ($body['display_name'] ?? ''));
                    $active = !empty($body['is_active']) ? 1 : 0;
                    if ($targetEmail === strtolower($email) && $active === 0) {
                        json_response(['ok' => false, 'error' => 'Nie możesz dezaktywować własnego konta.'], 400);
                    }
                    $wasAdmin = (int) ($target['is_active'] ?? 1) === 1
                        && Roles::isAdmin($target['role'] ?? null, $targetEmail);
                    $willBeAdmin = $active === 1 && Roles::isAdmin($role, $targetEmail);
                    if ($wasAdmin && !$willBeAdmin && Db::countActiveAdmins() <= 1) {
                        json_response(['ok' => false, 'error' => 'Nie można usunąć ostatniego administratora.'], 400);
                    }
                    $wasAdminRole = Roles::normalize($target['role'] ?? null) === 'admin';
                    if ($role === 'admin' && !$wasAdminRole && empty($body['confirm_admin'])) {
                        json_response(['ok' => false, 'error' => 'Potwierdź nadanie roli administratora (confirm_admin).'], 400);
                    }
                    Db::upsertUser([
                        'email' => $targetEmail,
                        'display_name' => $display !== '' ? $display : null,
                        'role' => $role,
                        'is_active' => $active,
                    ]);
                    if (array_key_exists('www_group', $body)) {
                        Db::setUserWwwGroup($targetEmail, (string) ($body['www_group'] ?? ''));
                    }
                    $newPass = (string) ($body['password'] ?? '');
                    if ($newPass !== '') {
                        $pwdErr = Security::assertValidPassword($newPass);
                        if ($pwdErr) {
                            json_response(['ok' => false, 'error' => $pwdErr], 400);
                        }
                        Db::setUserPassword($targetEmail, $newPass, true);
                        Db::addAudit($email, 'user_password_set', null, 'email', null, $targetEmail);
                    }
                    // Zmiana roli, hasła lub deaktywacja → unieważnij wszystkie sesje docelowego użytkownika
                    $roleChanged   = Roles::normalize($target['role'] ?? null) !== $role;
                    $activeChanged = (int) ($target['is_active'] ?? 1) !== $active;
                    if ($newPass !== '' || $roleChanged || $activeChanged) {
                        try {
                            Db::bumpSessionVersion($targetEmail);
                        } catch (\Throwable) {}
                    }
                    if ($activeChanged && $active === 0) {
                        Db::invalidatePasswordResets($targetEmail);
                    }
                    // Log bezpieczeństwa przy zmianie roli
                    if ($roleChanged) {
                        SecurityLog::roleChange(
                            $email,
                            $targetEmail,
                            Roles::normalize($target['role'] ?? null),
                            $role
                        );
                    }
                    Db::addAudit($email, 'user_update', null, 'email', null, $targetEmail);
                    json_response(['ok' => true, 'message' => 'Zapisano zmiany']);
                }
                if ($action === 'send_reset' && $targetEmail !== '') {
                    ReauthGuard::requireFor($email, 'user_pwd_reset');
                    $token = Db::createPasswordResetToken($targetEmail);
                    if (!$token) {
                        json_response(['ok' => false, 'error' => 'Nie znaleziono użytkownika.'], 404);
                    }
                    if (!Mail::enabled()) {
                        json_response(['ok' => false, 'error' => 'SMTP nie jest skonfigurowane.'], 400);
                    }
                    if (!Mail::sendPasswordReset($targetEmail, $token)) {
                        json_response(['ok' => false, 'error' => 'Wysyłka maila nie powiodła się.'], 500);
                    }
                    Db::addAudit($email, 'user_password_reset_mail', null, 'email', null, $targetEmail);
                    json_response(['ok' => true, 'message' => 'Wysłano link resetu']);
                }
                json_response(['ok' => false, 'error' => 'unknown_action'], 400);
            }
        }

        if ($path === '/api/audit/events' && $method === 'GET') {
            if (!Roles::canViewAuditLog($user['role'] ?? null, $email)) {
                json_response(['ok' => false, 'error' => 'admin_only'], 403);
            }
            $filters = array_filter([
                'user' => strtolower(trim((string) ($_GET['user'] ?? ''))),
                'action' => trim((string) ($_GET['action'] ?? '')),
                'q' => trim((string) ($_GET['q'] ?? '')),
                'date' => trim((string) ($_GET['date'] ?? '')),
            ], static fn ($v) => $v !== '');
            $page = max(1, (int) ($_GET['page'] ?? 1));
            $perPage = 80;
            $total = Db::countAudit($filters);
            $totalPages = max(1, (int) ceil($total / $perPage));
            if ($page > $totalPages) {
                $page = $totalPages;
            }
            $events = Db::listAudit($perPage, null, $filters, ($page - 1) * $perPage);
            $labeled = [];
            foreach ($events as $ev) {
                $dealId = (int) ($ev['deal_id'] ?? 0);
                $labeled[] = array_merge($ev, [
                    'display' => AuditLabels::describe($ev),
                    'pipeline' => $dealId > 0 ? Pipelines::slugForTitle($ev['deal_title'] ?? null) : null,
                ]);
            }
            $actionOpts = [];
            foreach (Db::distinctAuditActions() as $code) {
                $code = (string) $code;
                if ($code === '') {
                    continue;
                }
                $actionOpts[] = [
                    'value' => $code,
                    'label' => AuditLabels::actionLabel($code),
                ];
            }
            usort($actionOpts, static fn ($a, $b) => strcmp((string) $a['label'], (string) $b['label']));
            json_response([
                'ok' => true,
                'events' => $labeled,
                'total' => $total,
                'page' => $page,
                'totalPages' => $totalPages,
                'actions' => $actionOpts,
            ]);
        }

        if ($path === '/api/audit/anchor' && $method === 'GET') {
            if (!$isAdmin) {
                json_response(['ok' => false, 'error' => 'admin_only'], 403);
            }
            $verify  = AuditAnchor::verify();
            $history = AuditAnchor::history(10);
            json_response(['ok' => true, 'verify' => $verify, 'history' => $history]);
        }

        if ($path === '/api/audit/anchor' && $method === 'POST') {
            if (!$isAdmin) {
                json_response(['ok' => false, 'error' => 'admin_only'], 403);
            }
            $result = AuditAnchor::anchor();
            json_response(['ok' => $result['ok'], 'anchor' => $result]);
        }

        if ($path === '/api/logs' && $method === 'GET') {
            if (!$isAdmin) {
                json_response(['ok' => false, 'error' => 'admin_only'], 403);
            }
            $page = max(1, (int) ($_GET['page'] ?? 1));
            $perPage = 50;
            $filters = array_filter([
                'level' => trim((string) ($_GET['level'] ?? '')),
                'category' => trim((string) ($_GET['category'] ?? '')),
                'q' => trim((string) ($_GET['q'] ?? '')),
                'date' => trim((string) ($_GET['date'] ?? '')),
            ], static fn ($v) => $v !== '');
            $total = Db::countServerEvents($filters);
            $totalPages = max(1, (int) ceil($total / $perPage));
            if ($page > $totalPages) {
                $page = $totalPages;
            }
            json_response([
                'ok' => true,
                'events' => Db::listServerEvents($perPage, ($page - 1) * $perPage, $filters),
                'page' => $page,
                'totalPages' => $totalPages,
                'total' => $total,
            ]);
        }

        if ($path === '/api/kanban' && $method === 'GET') {
            $slug = (string) ($_GET['pipeline'] ?? 'czyste-powietrze');
            if (!Pipelines::exists($slug)) {
                $slug = 'czyste-powietrze';
            }
            $pipe = Pipelines::get($slug);
            $deals = Db::listDealsForUser($email, $seeAll, null, $pipe['titles'] ?? null, $isAdmin);
            json_response([
                'ok' => true,
                'pipeline' => $slug,
                'columns' => StageLabels::columnsForPipeline($slug),
                'deals' => serialize_deals_for_api($deals, $slug, false),
                'pipelines' => Pipelines::all(),
            ]);
        }

        if ($path === '/api/mapa/geocode' && $method === 'GET') {
            $q = trim((string) ($_GET['q'] ?? ''));
            $geo = self::geocodeAddress($q);
            if ($geo === null) {
                json_response(['ok' => false, 'error' => 'Nie znaleziono tego adresu na mapie'], 404);
            }
            json_response(['ok' => true] + $geo);
        }

        if ($path === '/api/mapa' && $method === 'GET') {
            $installs = Db::listInstallJobs(date('Y-m-d', strtotime('-30 days')), date('Y-m-d', strtotime('+90 days')), '');
            $deals = Db::listDealsForUser($email, $seeAll, null, null, $isAdmin);
            $dealById = [];
            foreach ($deals as $d) {
                $dealById[(int) ($d['id'] ?? 0)] = $d;
            }
            if (!$seeAll) {
                $installs = array_values(array_filter(
                    $installs,
                    static function (array $job) use ($dealById): bool {
                        $did = (int) ($job['deal_id'] ?? 0);
                        return $did > 0 && isset($dealById[$did]);
                    }
                ));
            }
            $points = [];
            $missing = [];
            foreach ($installs as $job) {
                $addr = trim((string) ($job['address'] ?? ''));
                $dealId = (int) ($job['deal_id'] ?? 0);
                $deal = $dealId > 0 ? ($dealById[$dealId] ?? null) : null;
                $pipe = $deal ? Pipelines::slugForTitle($deal['title'] ?? null) : null;
                $row = [
                    'id' => 'install-' . (int) ($job['id'] ?? 0),
                    'kind' => 'install',
                    'install_id' => (int) ($job['id'] ?? 0),
                    'deal_id' => $dealId > 0 ? $dealId : null,
                    'label' => trim((string) ($job['title'] ?? '')) !== ''
                        ? (string) $job['title']
                        : ('Montaż #' . (int) ($job['id'] ?? 0)),
                    'address' => $addr,
                    'when' => (string) ($job['scheduled_at'] ?? ''),
                    'status' => (string) ($job['status'] ?? ''),
                    'pipeline' => $pipe,
                    'osm' => $addr !== ''
                        ? 'https://www.openstreetmap.org/search?query=' . rawurlencode($addr)
                        : '',
                ];
                if ($addr === '') {
                    $missing[] = $row;
                } else {
                    $points[] = $row;
                }
            }
            json_response([
                'ok' => true,
                'points' => $points,
                'missing' => $missing,
                'installs' => $installs,
            ]);
        }

        if ($path === '/api/installs') {
            if (!$seeAll) {
                json_response(['ok' => false, 'error' => 'forbidden'], 403);
            }
            if ($method === 'GET') {
                $from = trim((string) ($_GET['from'] ?? date('Y-m-d')));
                $to = trim((string) ($_GET['to'] ?? date('Y-m-d', strtotime('+21 days'))));
                $statusFilter = trim((string) ($_GET['status'] ?? ''));
                json_response([
                    'ok' => true,
                    'jobs' => InstallJobs::listRange($from . ' 00:00:00', $to . ' 23:59:59', $statusFilter),
                    'statuses' => InstallJobs::STATUSES,
                    'from' => $from,
                    'to' => $to,
                ]);
            }
            if ($method === 'POST') {
                $body = body_json();
                $action = (string) ($body['action'] ?? '');
                try {
                    if ($action === 'create') {
                        $linkDealId = (int) ($body['deal_id'] ?? 0);
                        if ($linkDealId > 0 && !Db::getDeal($linkDealId)) {
                            json_response(['ok' => false, 'error' => 'Lead nie istnieje'], 400);
                        }
                        $id = InstallJobs::create([
                            'deal_id' => $linkDealId > 0 ? $linkDealId : null,
                            'title' => (string) ($body['title'] ?? ''),
                            'scheduled_at' => (string) ($body['scheduled_at'] ?? ''),
                            'status' => (string) ($body['status'] ?? 'planned'),
                            'crew' => (string) ($body['crew'] ?? ''),
                            'address' => (string) ($body['address'] ?? ''),
                            'notes' => (string) ($body['notes'] ?? ''),
                            'created_by' => $email,
                        ]);
                        Db::addAudit($email, 'install_create', $id, 'montaze', null, (string) ($body['title'] ?? ''));
                        json_response(['ok' => true, 'id' => $id]);
                    }
                    if ($action === 'update') {
                        $id = (int) ($body['id'] ?? 0);
                        $linkDealId = (int) ($body['deal_id'] ?? 0);
                        InstallJobs::update($id, [
                            'deal_id' => $linkDealId > 0 ? $linkDealId : null,
                            'title' => (string) ($body['title'] ?? ''),
                            'scheduled_at' => (string) ($body['scheduled_at'] ?? ''),
                            'status' => (string) ($body['status'] ?? 'planned'),
                            'crew' => (string) ($body['crew'] ?? ''),
                            'address' => (string) ($body['address'] ?? ''),
                            'notes' => (string) ($body['notes'] ?? ''),
                        ]);
                        Db::addAudit($email, 'install_update', $id, 'montaze', null, (string) ($body['status'] ?? ''));
                        json_response(['ok' => true]);
                    }
                    if ($action === 'delete') {
                        $id = (int) ($body['id'] ?? 0);
                        Db::deleteInstallJob($id);
                        Db::addAudit($email, 'install_delete', $id, 'montaze', null, null);
                        json_response(['ok' => true]);
                    }
                } catch (\Throwable $e) {
                    json_response(['ok' => false, 'error' => $e->getMessage()], 400);
                }
                json_response(['ok' => false, 'error' => 'unknown_action'], 400);
            }
        }

        if ($path === '/api/commissions' && $method === 'GET') {
            if (!$seeAll) {
                json_response(['ok' => false, 'error' => 'forbidden'], 403);
            }
            $rows = PvCommission::reportRows($email, true, $isAdmin);
            $totalAmount = 0.0;
            $totalKwp = 0.0;
            foreach ($rows as $r) {
                $totalAmount += (float) $r['amount'];
                $totalKwp += (float) $r['kwp'];
            }
            json_response([
                'ok' => true,
                'rows' => $rows,
                'rate' => PvCommission::ratePerKwp(),
                'totalAmount' => $totalAmount,
                'totalKwp' => $totalKwp,
            ]);
        }

        if ($path === '/api/goals') {
            if (!$isAdmin) {
                json_response(['ok' => false, 'error' => 'admin_only'], 403);
            }
            $ym = SalesGoals::yearMonth((string) ($_GET['ym'] ?? ''));
            if ($method === 'GET') {
                json_response([
                    'ok' => true,
                    'ym' => $ym,
                    'goals' => SalesGoals::listForMonth($ym),
                    'salesUsers' => Db::listActiveSalesUsers(),
                ]);
            }
            if ($method === 'POST') {
                $body = body_json();
                $ym = SalesGoals::yearMonth((string) ($body['ym'] ?? $ym));
                $targetEmail = Security::sanitizeEmail((string) ($body['user_email'] ?? ''));
                if ($targetEmail === '' || !Db::findUserByEmail($targetEmail)) {
                    json_response(['ok' => false, 'error' => 'Wybierz użytkownika'], 400);
                }
                SalesGoals::upsert($targetEmail, $ym, (int) ($body['target_leads'] ?? 0), (int) ($body['target_won'] ?? 0));
                json_response(['ok' => true, 'goals' => SalesGoals::listForMonth($ym), 'ym' => $ym]);
            }
        }

        if ($path === '/api/activities') {
            if ($method === 'GET') {
                json_response(['ok' => true, 'rows' => Db::listActivities($email, $seeAll)]);
            }
            if ($method === 'POST') {
                $body = body_json();
                $action = (string) ($body['action'] ?? 'add');
                if ($action === 'add') {
                    $clientName = trim((string) ($body['client_name'] ?? ''));
                    if ($clientName === '') {
                        json_response(['ok' => false, 'error' => 'Podaj nazwę klienta.'], 400);
                    }
                    Db::insertActivity([
                        'user_email' => $email,
                        'client_name' => $clientName,
                        'city' => trim((string) ($body['city'] ?? '')),
                        'nip' => trim((string) ($body['nip'] ?? '')),
                        'phone' => trim((string) ($body['phone'] ?? '')),
                        'email' => trim((string) ($body['email'] ?? '')),
                        'start_date' => trim((string) ($body['start_date'] ?? '')) ?: null,
                        'first_contact_flag' => !empty($body['first_contact_flag']),
                        'meeting_flag' => !empty($body['meeting_flag']),
                        'offer_flag' => !empty($body['offer_flag']),
                        'employee_display_name' => (string) ($user['display_name'] ?? $user['name'] ?? ''),
                    ]);
                    json_response(['ok' => true, 'rows' => Db::listActivities($email, $seeAll)]);
                }
                if ($action === 'delete') {
                    Db::deleteActivity((int) ($body['id'] ?? 0), $email, $seeAll);
                    json_response(['ok' => true, 'rows' => Db::listActivities($email, $seeAll)]);
                }
                json_response(['ok' => false, 'error' => 'unknown_action'], 400);
            }
        }

        if ($path === '/api/tasks') {
            if ($method === 'GET') {
                $from = trim((string) ($_GET['from'] ?? ''));
                $to = trim((string) ($_GET['to'] ?? ''));
                json_response([
                    'ok' => true,
                    'rows' => DealTasks::calendarForUser($email, $seeAll, $from, $to),
                    'upcoming' => DealTasks::upcomingForUser($email, $seeAll, 40),
                ]);
            }
            if ($method === 'POST') {
                $body = body_json();
                $action = (string) ($body['action'] ?? 'create');
                if ($action === 'create') {
                    $dealId = (int) ($body['deal_id'] ?? 0);
                    $deal = accessible_deal($dealId, $user);
                    if (!$deal) {
                        json_response(['ok' => false, 'error' => 'Brak dostępu do leada'], 403);
                    }
                    try {
                        $id = DealTasks::create(
                            $dealId,
                            (string) ($body['title'] ?? ''),
                            isset($body['due_at']) ? (string) $body['due_at'] : null,
                            $email,
                            isset($body['assigned_email']) ? (string) $body['assigned_email'] : null
                        );
                    } catch (\InvalidArgumentException $e) {
                        json_response(['ok' => false, 'error' => $e->getMessage()], 400);
                    }
                    FieldHistory::record(
                        $dealId,
                        'task.create',
                        null,
                        mb_substr(trim((string) ($body['title'] ?? '')), 0, 200),
                        $email
                    );
                    json_response(['ok' => true, 'id' => $id, 'rows' => DealTasks::forDeal($dealId)]);
                }
                if ($action === 'status') {
                    $id = (int) ($body['id'] ?? 0);
                    $task = DealTasks::find($id);
                    if (!$task) {
                        json_response(['ok' => false, 'error' => 'Nie znaleziono'], 404);
                    }
                    $deal = accessible_deal((int) $task['deal_id'], $user);
                    if (!$deal) {
                        json_response(['ok' => false, 'error' => 'forbidden'], 403);
                    }
                    $oldStatus = (string) ($task['status'] ?? 'open');
                    DealTasks::setStatus($id, (string) ($body['status'] ?? 'open'));
                    FieldHistory::record(
                        (int) $task['deal_id'],
                        'task.status',
                        $oldStatus,
                        (string) ($body['status'] ?? 'open'),
                        $email
                    );
                    json_response(['ok' => true, 'rows' => DealTasks::forDeal((int) $task['deal_id'])]);
                }
                if ($action === 'delete') {
                    $id = (int) ($body['id'] ?? 0);
                    $task = DealTasks::find($id);
                    if (!$task) {
                        json_response(['ok' => false, 'error' => 'Nie znaleziono'], 404);
                    }
                    $deal = accessible_deal((int) $task['deal_id'], $user);
                    if (!$deal) {
                        json_response(['ok' => false, 'error' => 'forbidden'], 403);
                    }
                    FieldHistory::record(
                        (int) $task['deal_id'],
                        'task.delete',
                        mb_substr((string) ($task['title'] ?? ''), 0, 200),
                        null,
                        $email
                    );
                    DealTasks::delete($id);
                    json_response(['ok' => true]);
                }
                json_response(['ok' => false, 'error' => 'unknown_action'], 400);
            }
        }

        if ($path === '/api/webhooks') {
            if (!$isAdmin) {
                json_response(['ok' => false, 'error' => 'forbidden'], 403);
            }
            if ($method === 'GET') {
                json_response(['ok' => true, 'rows' => Webhooks::listAll(), 'events' => Webhooks::EVENTS]);
            }
            if ($method === 'POST') {
                $body = body_json();
                Csrf::requireValid($body);
                $action = (string) ($body['action'] ?? 'create');
                if ($action === 'create') {
                    try {
                        $created = Webhooks::create(
                            (string) ($body['name'] ?? ''),
                            (string) ($body['url'] ?? ''),
                            is_array($body['events'] ?? null) ? $body['events'] : [],
                            $email
                        );
                    } catch (\InvalidArgumentException $e) {
                        json_response(['ok' => false, 'error' => $e->getMessage()], 400);
                    }
                    Db::addAudit($email, 'webhook_create', $created['id'], null, null, (string) ($body['url'] ?? ''));
                    json_response([
                        'ok' => true,
                        'id' => $created['id'],
                        'secret' => $created['secret'],
                        'rows' => Webhooks::listAll(),
                        'message' => 'Webhook utworzony — skopiuj secret (pokazywany raz).',
                    ]);
                }
                if ($action === 'enable') {
                    Webhooks::setEnabled((int) ($body['id'] ?? 0), !empty($body['enabled']));
                    json_response(['ok' => true, 'rows' => Webhooks::listAll()]);
                }
                if ($action === 'delete') {
                    Webhooks::delete((int) ($body['id'] ?? 0));
                    Db::addAudit($email, 'webhook_delete', (int) ($body['id'] ?? 0), null, null, null);
                    json_response(['ok' => true, 'rows' => Webhooks::listAll()]);
                }
                json_response(['ok' => false, 'error' => 'unknown_action'], 400);
            }
        }

        if ($path === '/api/embed-forms' && $method === 'GET') {
            if (!Roles::canAccessWwwInbox($user['role'] ?? null, $email)) {
                json_response(['ok' => false, 'error' => 'forbidden'], 403);
            }
            $base = rtrim(Config::publicBaseUrl(), '/');
            json_response([
                'ok' => true,
                'publicUrl' => $base,
                'widgetUrl' => $base . '/forms/widget.js',
                'universalIframe' => $base . '/f/www?embed=1',
                'sources' => WwwSources::forApi(Db::listWwwLeadSources()),
                'forms' => array_values(array_filter(
                    PublicLeadCapture::availableForms(),
                    static fn (array $f): bool => $f['slug'] !== 'www'
                )),
            ]);
        }

        if ($path === '/api/www-sources' || $path === '/api/www-groups') {
            if (!Roles::canAccessWwwInbox($user['role'] ?? null, $email)) {
                json_response(['ok' => false, 'error' => 'forbidden'], 403);
            }
            if ($method === 'GET') {
                $scoped = WwwSources::scopedHostsForUser($user);
                json_response([
                    'ok' => true,
                    'sources' => WwwSources::forApi(Db::listWwwLeadSources($scoped)),
                    'scoped_hosts' => $scoped,
                    'can_edit' => Roles::isAdmin($user['role'] ?? null, $email),
                    'owners' => array_values(array_map(
                        static fn (array $u): array => [
                            'email' => (string) ($u['email'] ?? ''),
                            'display_name' => (string) ($u['display_name'] ?? ''),
                            'role' => Roles::normalize($u['role'] ?? null),
                        ],
                        array_filter(
                            Db::listUsers(),
                            static fn (array $u): bool =>
                                (int) ($u['is_active'] ?? 0) === 1
                                && in_array(Roles::normalize($u['role'] ?? null), ['koordynator', 'admin'], true)
                        )
                    )),
                    'catalog' => [
                        'ai_owner' => WwwSources::ownerAi(),
                        'energy_owner' => WwwSources::ownerEnergy(),
                    ],
                ]);
            }
            if ($method === 'POST') {
                if (!Roles::isAdmin($user['role'] ?? null, $email)) {
                    json_response(['ok' => false, 'error' => 'admin_only'], 403);
                }
                $body = body_json();
                try {
                    if (isset($body['host'])) {
                        WwwSources::setHostOwner((string) $body['host'], (string) ($body['owner_email'] ?? ''));
                    } elseif (isset($body['hosts']) && is_array($body['hosts'])) {
                        WwwSources::save(['hosts' => $body['hosts']]);
                    } else {
                        json_response(['ok' => false, 'error' => 'Podaj host lub hosts.'], 400);
                    }
                } catch (\InvalidArgumentException $e) {
                    json_response(['ok' => false, 'error' => $e->getMessage()], 400);
                }
                Db::addAudit($email, 'www_sources_save', null, null, null, null);
                json_response([
                    'ok' => true,
                    'sources' => WwwSources::forApi(Db::listWwwLeadSources()),
                ]);
            }
        }

        if ($path === '/api/www-leads') {
            json_response([
                'ok' => false,
                'error' => 'gone',
                'message' => 'Skrzynka WWW wycofana. Użyj skrzynki programu: /inbox/ai, /inbox/energetyka itd.',
            ], 410);
        }

        if (preg_match('#^/api/inbox/([a-z0-9\-]+)$#', $path, $m)) {
            try {
                $result = ProgramInbox::handle($m[1], $method, $user, $isAdmin);
                json_response($result['body'], $result['status']);
            } catch (\Throwable $e) {
                crm_log_exception($e, 'api:inbox');
                json_response([
                    'ok' => false,
                    'error' => Security::publicError('Inbox programu niedostępny', $e),
                ], 500);
            }
        }

        if ($path === '/api/programy' && $method === 'GET') {
            $programs = [];
            foreach (Pipelines::all() as $p) {
                if (empty($p['canCreate']) || ($p['slug'] ?? '') === 'www') {
                    continue;
                }
                $programs[] = [
                    'slug' => $p['slug'],
                    'label' => $p['label'],
                    'shortLabel' => $p['shortLabel'] ?? $p['label'],
                    'canCreate' => true,
                    'hasSchema' => ProgramForms::has($p['slug']),
                ];
            }
            json_response(['ok' => true, 'programs' => $programs]);
        }

        if (preg_match('#^/api/programy/([a-z0-9\-]+)$#', $path, $m)) {
            $slug = $m[1];
            if (!Pipelines::exists($slug)) {
                json_response(['ok' => false, 'error' => 'not_found'], 404);
            }
            $pipeline = Pipelines::get($slug);
            $formSchema = ProgramForms::get($slug);
            if ($method === 'GET') {
                json_response([
                    'ok' => true,
                    'pipeline' => $pipeline,
                    'schema' => $formSchema,
                ]);
            }
            if ($method === 'POST') {
                if ($slug === 'www') {
                    json_response(['ok' => false, 'error' => 'Leady ze stron WWW powstają z publicznego formularza'], 400);
                }
                if (empty($pipeline['canCreate'])) {
                    json_response(['ok' => false, 'error' => 'Ten program nie pozwala na tworzenie'], 400);
                }
                if (!$formSchema) {
                    json_response(['ok' => false, 'error' => 'Brak schematu formularza'], 400);
                }
                $body = body_json();
                $parsed = ProgramForms::collectFromPost($body, $formSchema, $user);
                if ($parsed['errors'] !== []) {
                    json_response([
                        'ok' => false,
                        'error' => 'Popraw zaznaczone pola.',
                        'fieldErrors' => $parsed['fieldErrors'],
                    ], 400);
                }
                $dups = LocalCrm::findDuplicates($parsed['client_phone'], $parsed['client_email']);
                if ($dups !== [] && empty($body['force_duplicate'])) {
                    json_response([
                        'ok' => false,
                        'error' => 'possible_duplicate',
                        'duplicates' => $dups,
                    ], 409);
                }
                $partner = LocalCrm::partnerForProgramCreate($slug, $email);
                $createInput = [
                    'pipeline' => $slug,
                    'partner_email' => $partner,
                    'client_name' => $parsed['client_name'],
                    'client_email' => $parsed['client_email'],
                    'client_phone' => $parsed['client_phone'],
                    'fields' => $parsed['fields'],
                ];
                if ($partner === '') {
                    $createInput['allow_unassigned'] = true;
                }
                $created = LocalCrm::createDeal($createInput);
                Db::addAudit($email, 'deal_create', $created['id'], 'programy', null, $parsed['client_name']);
                json_response(['ok' => true, 'id' => $created['id'], 'pipeline' => $slug]);
            }
        }

        if ($path === '/api/backup') {
            if (!$isAdmin) {
                json_response(['ok' => false, 'error' => 'admin_only'], 403);
            }
            if ($method === 'GET') {
                json_response([
                    'ok'               => true,
                    'files'            => Backup::listFiles(),
                    'encrypted_enabled' => Backup::encryptionEnabled(),
                ]);
            }
            if ($method === 'POST') {
                $body = body_json();
                $action = (string) ($body['action'] ?? '');
                if ($action === 'run') {
                    $r = Backup::run(true);
                    json_response($r + ['files' => Backup::listFiles()], !empty($r['ok']) ? 200 : 500);
                }
                if ($action === 'restore') {
                    ReauthGuard::requireFor($email, 'backup_download');
                    $r = Backup::restore((string) ($body['file'] ?? ''));
                    if (!empty($r['ok'])) {
                        Db::addAudit($email, 'backup_restore', null, null, null, (string) ($body['file'] ?? ''));
                    }
                    json_response($r + ['files' => Backup::listFiles()], !empty($r['ok']) ? 200 : 400);
                }
                if ($action === 'test_restore') {
                    ReauthGuard::requireFor($email, 'backup_download');
                    $r = Backup::testRestore((string) ($body['file'] ?? ''));
                    if (!empty($r['ok'])) {
                        Db::addAudit($email, 'backup_test_restore', null, null, null, (string) ($body['file'] ?? ''));
                    }
                    json_response($r, !empty($r['ok']) ? 200 : 400);
                }
                if ($action === 'status') {
                    // Informacja o konfiguracji backupów (bez danych wrażliwych)
                    json_response([
                        'ok'               => true,
                        'encrypted'        => Backup::encryptionEnabled(),
                        'key_configured'   => strlen(Config::get('BACKUP_ENCRYPT_KEY', '')) === 64,
                        'keep_days'        => (int) Config::get('BACKUP_KEEP_DAYS', '14'),
                        'files'            => Backup::listFiles(),
                    ]);
                }
                if ($action === 'secure_plaintext') {
                    ReauthGuard::requireFor($email, 'backup_download');
                    $delete = !empty($body['delete']);
                    $r = Backup::securePlaintextBackups($delete);
                    Db::addAudit($email, 'backup_secure_plaintext', null, null, null, json_encode($r));
                    json_response(['ok' => true] + $r + ['files' => Backup::listFiles()]);
                }
                json_response(['ok' => false, 'error' => 'unknown_action'], 400);
            }
        }

        if ($path === '/api/merge' && $method === 'POST') {
            if (!$seeAll) {
                json_response(['ok' => false, 'error' => 'forbidden'], 403);
            }
            $body = body_json();
            try {
                $kind = (string) ($body['kind'] ?? 'contact');
                $keep = (int) ($body['keep_id'] ?? 0);
                $drop = (int) ($body['drop_id'] ?? 0);
                if ($kind === 'deal') {
                    ContactMerge::mergeDeals($keep, $drop, $email);
                    json_response(['ok' => true, 'message' => "Połączono leady → #{$keep}"]);
                }
                ContactMerge::mergeContacts($keep, $drop, $email);
                json_response(['ok' => true, 'message' => "Połączono kontakty → #{$keep}"]);
            } catch (\Throwable $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 400);
            }
        }

        if ($path === '/api/reply-templates' && $method === 'POST') {
            if (!$seeAll) {
                json_response(['ok' => false, 'error' => 'forbidden'], 403);
            }
            $body = body_json();
            $action = (string) ($body['action'] ?? 'create');
            try {
                if ($action === 'create') {
                    ReplyTemplates::create((string) ($body['title'] ?? ''), (string) ($body['body'] ?? ''), $email);
                } elseif ($action === 'delete') {
                    ReplyTemplates::delete((int) ($body['id'] ?? 0));
                }
                json_response(['ok' => true, 'templates' => ReplyTemplates::all()]);
            } catch (\Throwable $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 400);
            }
        }

        if ($path === '/api/offer-templates') {
            if (!$seeAll) {
                json_response(['ok' => false, 'error' => 'forbidden'], 403);
            }
            if ($method === 'GET') {
                json_response(['ok' => true, 'templates' => OfferTemplates::all()]);
            }
            if ($method === 'POST') {
                $body = body_json();
                $action = (string) ($body['action'] ?? 'save');
                try {
                    if ($action === 'delete') {
                        OfferTemplates::delete((int) ($body['id'] ?? 0));
                    } else {
                        OfferTemplates::save(
                            (string) ($body['name'] ?? ''),
                            is_array($body['field_keys'] ?? null) ? $body['field_keys'] : [],
                            (string) ($body['body'] ?? ''),
                            (string) ($body['price'] ?? ''),
                            (string) ($body['power'] ?? ''),
                            (string) ($body['terms'] ?? ''),
                            $email,
                            isset($body['id']) ? (int) $body['id'] : null
                        );
                    }
                    json_response(['ok' => true, 'templates' => OfferTemplates::all()]);
                } catch (\Throwable $e) {
                    json_response(['ok' => false, 'error' => $e->getMessage()], 400);
                }
            }
        }

        if ($path === '/api/email-templates') {
            if (!$seeAll) {
                json_response(['ok' => false, 'error' => 'forbidden'], 403);
            }
            if ($method === 'GET') {
                json_response(['ok' => true, 'templates' => EmailTemplates::all()]);
            }
            if ($method === 'POST') {
                $body = body_json();
                $action = (string) ($body['action'] ?? 'create');
                try {
                    if ($action === 'delete') {
                        EmailTemplates::delete((int) ($body['id'] ?? 0));
                    } else {
                        EmailTemplates::create(
                            (string) ($body['name'] ?? ''),
                            (string) ($body['subject'] ?? ''),
                            (string) ($body['body'] ?? ''),
                            $email
                        );
                    }
                    json_response(['ok' => true, 'templates' => EmailTemplates::all()]);
                } catch (\Throwable $e) {
                    json_response(['ok' => false, 'error' => $e->getMessage()], 400);
                }
            }
        }

        if ($path === '/api/analytics/summary' && $method === 'GET') {
            $periodParam = (string) ($_GET['period'] ?? '30');
            $program = (string) ($_GET['program'] ?? 'all');
            if ($program !== 'all' && !Pipelines::exists($program)) {
                $program = 'all';
            }
            $data = Analytics::build($email, $seeAll, $periodParam, $program, $isAdmin);
            unset($data['deals']);
            json_response(['ok' => true] + $data);
        }

        if ($path === '/api/forecast' && $method === 'GET') {
            $program = (string) ($_GET['program'] ?? 'all');
            if ($program !== 'all' && !Pipelines::exists($program)) {
                $program = 'all';
            }
            json_response([
                'ok' => true,
                'data' => Forecast::build($email, $seeAll, $program, $isAdmin),
            ]);
        }

        if ($path === '/api/mail') {
            if ($method === 'GET') {
                $dealId = isset($_GET['deal_id']) ? (int) $_GET['deal_id'] : 0;
                if ($dealId > 0) {
                    if (!accessible_deal($dealId, $user)) {
                        json_response(['ok' => false, 'error' => 'Brak dostępu do leada'], 403);
                    }
                    $rows = ImapMail::listMessages($dealId, 80);
                } else {
                    if (!$seeAll) {
                        json_response(['ok' => false, 'error' => 'Lista całej skrzynki: koordynator lub admin'], 403);
                    }
                    $rows = ImapMail::listMessages(null, 80);
                }
                $payload = [
                    'ok' => true,
                    'smtp' => Mail::enabled(),
                    'rows' => $rows,
                ];
                // Host/user IMAP tylko dla admina — handlowiec nie potrzebuje.
                $payload['imap'] = $isAdmin
                    ? ImapMail::status()
                    : ['enabled' => ImapMail::enabled()];
                json_response($payload);
            }
            if ($method === 'POST') {
                $body = body_json();
                $action = (string) ($body['action'] ?? 'sync');
                if ($action === 'sync') {
                    if (!$isAdmin && !$seeAll) {
                        json_response(['ok' => false, 'error' => 'Sync IMAP: koordynator lub admin'], 403);
                    }
                    $result = ImapMail::syncRecent((int) ($body['limit'] ?? 30));
                    json_response([
                        'ok' => !empty($result['ok']),
                        'fetched' => $result['fetched'] ?? 0,
                        'saved' => $result['saved'] ?? 0,
                        'error' => $result['error'] ?? null,
                        'rows' => $seeAll ? ImapMail::listMessages(null, 80) : [],
                        'imap' => $isAdmin ? ImapMail::status() : ['enabled' => ImapMail::enabled()],
                        'message' => !empty($result['ok'])
                            ? ('Pobrano ' . ($result['fetched'] ?? 0) . ', zapisano ' . ($result['saved'] ?? 0))
                            : ($result['error'] ?? 'Sync nieudany'),
                    ], !empty($result['ok']) ? 200 : 400);
                }
                json_response(['ok' => false, 'error' => 'unknown_action'], 400);
            }
        }

        if ($path === '/api/profile') {
            $dbUser = Db::findUserByEmail($email);
            if ($method === 'GET') {
                json_response([
                    'ok' => true,
                    'profile' => [
                        'email' => $email,
                        'display_name' => $dbUser['display_name'] ?? '',
                        'role' => Roles::normalize($dbUser['role'] ?? null),
                        'role_label' => Roles::label($dbUser['role'] ?? null),
                        'totp_enabled' => (int) ($dbUser['totp_enabled'] ?? 0) === 1,
                        'totp_suspended' => Config::twoFactorSuspended(),
                        'must_change_password' => (int) ($dbUser['must_change_password'] ?? 0) === 1,
                    ],
                ]);
            }
            if ($method === 'POST') {
                $body = body_json();
                $action = (string) ($body['action'] ?? '');
                if ($action === 'profile' && $dbUser) {
                    $v = InputValidator::schema([
                        'display_name' => ['type' => 'string', 'maxlen' => 100],
                    ], $body);
                    if (!$v['ok']) {
                        json_response(['ok' => false, 'error' => $v['error']], 400);
                    }
                    Db::upsertUser([
                        'email' => $email,
                        'display_name' => trim((string) ($body['display_name'] ?? '')),
                    ]);
                    json_response(['ok' => true, 'message' => 'Zapisano profil.']);
                }
                if ($action === 'password' && $dbUser) {
                    $forceMode = (int) ($dbUser['must_change_password'] ?? 0) === 1;
                    // Re-auth wymagany przy dobrowolnej zmianie hasła (nie przy force-change)
                    if (!$forceMode) {
                        ReauthGuard::requireFor($email, 'password_change');
                    }
                    $current = (string) ($body['current'] ?? '');
                    $next = (string) ($body['next'] ?? '');
                    if (!$forceMode && !Password::verify($current, $dbUser['password_hash'] ?? null)) {
                        json_response(['ok' => false, 'error' => 'Błędne obecne hasło.'], 400);
                    }
                    $policyErr = Security::assertValidPassword($next);
                    if ($policyErr !== null) {
                        json_response(['ok' => false, 'error' => $policyErr], 400);
                    }
                    Db::setUserPassword($email, $next, false);
                    // Zmiana własnego hasła → rotacja sesji (stary token traci ważność)
                    $fresh = Db::findUserByEmail($email) ?: $user;
                    $newToken = Auth::rotateSession($fresh);
                    Auth::setCookie($newToken);
                    ReauthGuard::revoke(); // unieważnij reauth cookie
                    json_response(['ok' => true, 'message' => 'Hasło zmienione.', 'csrf' => Csrf::token()]);
                }
                if (Config::twoFactorSuspended() && str_starts_with($action, 'totp_')) {
                    json_response(['ok' => false, 'error' => '2FA jest tymczasowo wyłączone przez administratora.'], 409);
                }
                if ($action === 'totp_start' && $dbUser && (int) ($dbUser['must_change_password'] ?? 0) !== 1) {
                    $forcedSetup = FeatureRoutes::force2faRequired($user)
                        && (int) ($dbUser['totp_enabled'] ?? 0) !== 1;
                    if (!$forcedSetup) {
                        ReauthGuard::requireFor($email, 'totp_setup');
                    }
                    $secret = Totp::generateSecret();
                    Db::setTotpPending($email, $secret);
                    json_response([
                        'ok' => true,
                        'message' => 'Dodaj konto w Authenticatorze, potem wpisz kod.',
                        'totpSetup' => [
                            'secret' => $secret,
                            'uri' => Totp::provisioningUri($secret, $email),
                        ],
                    ]);
                }
                if ($action === 'totp_confirm' && $dbUser) {
                    $pendingSetup = (int) ($dbUser['totp_enabled'] ?? 0) !== 1
                        && trim((string) ($dbUser['totp_secret'] ?? '')) !== '';
                    $forcedSetup = FeatureRoutes::force2faRequired($user) && $pendingSetup;
                    if (!$forcedSetup) {
                        ReauthGuard::requireFor($email, 'totp_setup');
                    }
                    $secret = (string) ($dbUser['totp_secret'] ?? '');
                    $code = (string) ($body['code'] ?? '');
                    if ($secret === '' || !Totp::verify($secret, $code)) {
                        json_response(['ok' => false, 'error' => 'Nieprawidłowy kod.'], 400);
                    }
                    $backupCodes = Totp::generateBackupCodes(8);
                    Db::enableTotp($email, $secret, $backupCodes);
                    Db::addAudit($email, 'totp_enabled', null, null, null, 'self');
                    SecurityLog::totpEnabled($email);
                    ReauthGuard::revoke();
                    json_response([
                        'ok' => true,
                        'message' => '2FA włączone. Zapisz kody zapasowe.',
                        'backupCodes' => $backupCodes,
                    ]);
                }
                if ($action === 'totp_disable' && $dbUser) {
                    ReauthGuard::requireFor($email, 'totp_disable');
                    $code = (string) ($body['code'] ?? '');
                    $password = (string) ($body['password'] ?? '');
                    $pwdOk = Password::verify($password, $dbUser['password_hash'] ?? null);
                    $codeOk = Db::verifyUserTotp($email, $code);
                    if (!$pwdOk || !$codeOk) {
                        json_response(['ok' => false, 'error' => 'Aby wyłączyć 2FA, podaj hasło i aktualny kod.'], 400);
                    }
                    Db::disableTotp($email);
                    $fresh = Db::findUserByEmail($email) ?: $user;
                    $newToken = Auth::rotateSession($fresh);
                    Auth::setCookie($newToken);
                    Db::addAudit($email, 'totp_disabled', null, null, null, 'self');
                    SecurityLog::totpDisabled($email);
                    ReauthGuard::revoke();
                    json_response(['ok' => true, 'message' => '2FA wyłączone.']);
                }
                json_response(['ok' => false, 'error' => 'unknown_action'], 400);
            }
        }

        if ($path === '/api/rodo/consent' && $method === 'POST') {
            $body = body_json();
            if (!empty($body['revoke'])) {
                Rodo::revokeConsent($email);
                json_response(['ok' => true, 'revoked' => true, 'message' => 'Wycofano akceptację polityki.']);
            }
            if (empty($body['accept'])) {
                json_response(['ok' => false, 'error' => 'Zaznacz zgodę, aby kontynuować.'], 400);
            }
            Rodo::acceptConsent($email);
            json_response(['ok' => true]);
        }

        if ($path === '/api/rodo') {
            if (!$isAdmin) {
                json_response(['ok' => false, 'error' => 'admin_only'], 403);
            }
            if ($method === 'GET') {
                $q = trim((string) ($_GET['q'] ?? ''));
                json_response([
                    'ok' => true,
                    'retentionDays' => Rodo::retentionDays(),
                    'accessLog' => Rodo::recentAccess(100),
                    'checklist' => Rodo::checklist(),
                    'activities' => Rodo::processingActivities(),
                    'processors' => Rodo::processors(),
                    'requests' => Rodo::recentSubjectRequests(40),
                    'breaches' => Rodo::recentBreaches(40),
                    'contacts' => $q !== '' ? Rodo::findContacts($q) : [],
                ]);
            }
            if ($method === 'POST') {
                $body = body_json();
                $action = (string) ($body['action'] ?? '');
                if ($action === 'retention') {
                    Rodo::setRetentionDays((int) ($body['days'] ?? 365));
                    Db::addAudit($email, 'rodo_retention', null, null, null, (string) Rodo::retentionDays());
                    json_response(['ok' => true, 'retentionDays' => Rodo::retentionDays(), 'message' => 'Zapisano retencję.']);
                }
                if ($action === 'purge') {
                    $purgeResult = Rodo::purgeExpired();
                    Db::addAudit($email, 'rodo_purge', null, null, null, json_encode($purgeResult));
                    json_response(['ok' => true, 'purgeResult' => $purgeResult, 'message' => 'Purge zakończony.']);
                }
                if ($action === 'erase') {
                    ReauthGuard::requireFor($email, 'rodo_erase');
                    $cid = (int) ($body['contact_id'] ?? 0);
                    if ($cid <= 0) {
                        json_response(['ok' => false, 'error' => 'Podaj kontakt.'], 400);
                    }
                    try {
                        $result = Rodo::eraseContact($cid, $email);
                    } catch (\Throwable $e) {
                        json_response(['ok' => false, 'error' => Security::publicError('Nie udało się zanonimizować', $e)], 400);
                    }
                    json_response(['ok' => true, 'result' => $result, 'message' => 'Zanonimizowano kontakt #' . $cid . ' i ' . (int) ($result['deals'] ?? 0) . ' lead(ów).']);
                }
                if ($action === 'breach') {
                    try {
                        $id = Rodo::addBreach(
                            $email,
                            (string) ($body['description'] ?? ''),
                            (string) ($body['categories'] ?? ''),
                            (int) ($body['estimated_subjects'] ?? 0),
                            !empty($body['notified_authority']),
                            !empty($body['notified_subjects'])
                        );
                    } catch (\Throwable $e) {
                        json_response(['ok' => false, 'error' => Security::publicError('Nie zapisano naruszenia', $e)], 400);
                    }
                    json_response(['ok' => true, 'id' => $id, 'message' => 'Zapisano naruszenie #' . $id . '.']);
                }
                json_response(['ok' => false, 'error' => 'unknown_action'], 400);
            }
        }

        if ($path === '/api/biuro') {
            if (!$seeAll) {
                json_response(['ok' => false, 'error' => 'forbidden'], 403);
            }
            if ($method === 'GET') {
                $q = trim((string) ($_GET['q'] ?? ''));
                $stageFilter = trim((string) ($_GET['stage'] ?? ''));
                $partnerFilter = trim((string) ($_GET['partner'] ?? ''));
                if (!in_array($partnerFilter, ['', 'none', 'assigned'], true)) {
                    $partnerFilter = '';
                }
                if (!$isAdmin) {
                    $partnerFilter = 'assigned';
                }
                $page = max(1, (int) ($_GET['page'] ?? 1));
                $perPage = 40;
                $result = Db::listDealsAdmin($perPage, ($page - 1) * $perPage, $q, $stageFilter, $partnerFilter, '', '', '', true);
                foreach ($result['rows'] as &$biuroRow) {
                    $biuroRow['stage_label'] = StageLabels::format((string) ($biuroRow['stage_id'] ?? ''), Pipelines::slugForTitle((string) ($biuroRow['title'] ?? '')));
                }
                unset($biuroRow);
                json_response([
                    'ok' => true,
                    'rows' => $result['rows'],
                    'total' => $result['total'],
                    'page' => $page,
                    'perPage' => $perPage,
                    'unassignedCount' => $isAdmin ? Db::countDealsWithoutPartner(true) : 0,
                    'canSeeUnassigned' => $isAdmin,
                    'salesUsers' => Db::listActiveSalesUsers(),
                ]);
            }
            if ($method === 'POST') {
                $body = body_json();
                $action = (string) ($body['action'] ?? 'save');
                try {
                    if (in_array($action, ['assign', 'take', 'round_robin'], true)) {
                        $ids = is_array($body['deal_ids'] ?? null)
                            ? array_values(array_filter(array_map('intval', $body['deal_ids']), static fn ($n) => $n > 0))
                            : [];
                        $single = (int) ($body['deal_id'] ?? 0);
                        if ($single > 0) {
                            $ids[] = $single;
                        }
                        $ids = array_values(array_unique($ids));
                        if ($ids === []) {
                            json_response(['ok' => false, 'error' => 'Zaznacz co najmniej jeden lead'], 400);
                        }
                        $n = 0;
                        foreach ($ids as $did) {
                            if (!Db::getDeal($did)) {
                                continue;
                            }
                            $partner = $action === 'take'
                                ? strtolower($email)
                                : ($action === 'round_robin'
                                    ? LocalCrm::nextRoundRobinPartner()
                                    : Security::sanitizeEmail((string) ($body['assign_email'] ?? '')));
                            if ($action === 'assign' && ($partner === '' || !Db::findUserByEmail($partner))) {
                                json_response(['ok' => false, 'error' => 'Wybierz aktywnego handlowca'], 400);
                            }
                            if ($action === 'round_robin' && !$isAdmin) {
                                json_response(['ok' => false, 'error' => 'Round-robin tylko dla administratora'], 403);
                            }
                            LocalCrm::assignPartner($did, $partner);
                            Db::addAudit($email, 'lead_assign', $did, 'partner_email', null, $partner);
                            $n++;
                        }
                        json_response(['ok' => true, 'message' => 'Przypisano ' . $n . ' lead(ów)']);
                    }
                    $dealId = (int) ($body['deal_id'] ?? 0);
                    if ($dealId <= 0 || !Db::getDeal($dealId)) {
                        json_response(['ok' => false, 'error' => 'Nie znaleziono leada'], 404);
                    }
                    $stageId = trim((string) ($body['stage_id'] ?? ''));
                    $note = trim(strip_tags((string) ($body['admin_note'] ?? '')));
                    if ($stageId !== '') {
                        $dealRow = Db::getDeal($dealId);
                        $slug = Pipelines::slugForTitle((string) ($dealRow['title'] ?? ''));
                        if (!StageLabels::isAllowedStage($stageId, $slug ?: '')) {
                            json_response(['ok' => false, 'error' => 'Nieprawidłowy etap'], 400);
                        }
                        $oldStage = (string) ($dealRow['stage_id'] ?? '');
                        LocalCrm::setStage($dealId, $stageId);
                        FieldHistory::record($dealId, 'stage_id', $oldStage, $stageId, $email);
                        Db::addAudit($email, 'admin_stage', $dealId, 'STAGE_ID', $oldStage, $stageId);
                        $fresh = Db::getDeal($dealId) ?: $dealRow;
                        StageAutomations::onStageChanged($fresh, $oldStage, $stageId, $email);
                    }
                    LocalCrm::setAdminNote($dealId, $note);
                    Db::addAudit($email, 'admin_note', $dealId, 'UF_CRM_1738748190', null, mb_substr($note, 0, 500));
                    json_response(['ok' => true, 'message' => 'Zapisano lead #' . $dealId]);
                } catch (\Throwable $e) {
                    json_response(['ok' => false, 'error' => $e->getMessage()], 400);
                }
            }
        }

        if ($path === '/api/import' && $method === 'POST') {
            if (!$seeAll) {
                json_response(['ok' => false, 'error' => 'forbidden'], 403);
            }
            $body = body_json();
            $commit = !empty($body['commit']);
            $csv = (string) ($body['csv'] ?? '');
            try {
                $result = CsvImport::import($csv, $email, $commit);
                json_response(['ok' => true, 'result' => $result]);
            } catch (\Throwable $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 400);
            }
        }

        if ($path === '/api/stages' && $method === 'GET') {
            $slug = trim((string) ($_GET['pipeline'] ?? 'czyste-powietrze'));
            if (!Pipelines::exists($slug)) {
                $slug = 'czyste-powietrze';
            }
            json_response(['ok' => true, 'pipeline' => $slug, 'columns' => StageLabels::columnsForPipeline($slug)]);
        }

        return false;
    }

    private static function idleDays(string $iso): int
    {
        $t = $iso !== '' ? strtotime($iso) : false;
        if ($t === false) {
            return 0;
        }
        return max(0, (int) floor((time() - $t) / 86400));
    }

    private static function idleMinutes(string $iso): int
    {
        $t = $iso !== '' ? strtotime($iso) : false;
        if ($t === false) {
            return 0;
        }
        return max(0, (int) floor((time() - $t) / 60));
    }

    /** @return array{lat:float,lon:float,label:string}|null */
    private static function geocodeAddress(string $q): ?array
    {
        $q = trim($q);
        if (mb_strlen($q) < 3) {
            return null;
        }
        $dir = Config::dataDir() . '/cache';
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $file = $dir . '/geo-' . hash('sha256', mb_strtolower($q)) . '.json';
        if (is_file($file)) {
            $cached = json_decode((string) file_get_contents($file), true);
            if (is_array($cached) && isset($cached['lat'], $cached['lon'])) {
                return [
                    'lat' => (float) $cached['lat'],
                    'lon' => (float) $cached['lon'],
                    'label' => (string) ($cached['label'] ?? $q),
                ];
            }
        }
        $url = 'https://nominatim.openstreetmap.org/search?format=json&limit=1&countrycodes=pl&q=' . rawurlencode($q);
        $raw = null;
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch !== false) {
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_CONNECTTIMEOUT => 4,
                    CURLOPT_TIMEOUT => 8,
                    CURLOPT_HTTPHEADER => ['Accept: application/json'],
                    CURLOPT_USERAGENT => 'CzapskiCRM-CRM/1.0 (mapa montazy)',
                ]);
                $body = curl_exec($ch);
                curl_close($ch);
                $raw = is_string($body) ? $body : null;
            }
        }
        if ($raw === null) {
            return null;
        }
        $rows = json_decode($raw, true);
        if (!is_array($rows) || $rows === [] || !isset($rows[0]['lat'], $rows[0]['lon'])) {
            return null;
        }
        $out = [
            'lat' => (float) $rows[0]['lat'],
            'lon' => (float) $rows[0]['lon'],
            'label' => (string) ($rows[0]['display_name'] ?? $q),
        ];
        @file_put_contents($file, json_encode($out, JSON_UNESCAPED_UNICODE));
        return $out;
    }

    /**
     * Panel alertów bezpieczeństwa (tylko admin).
     * GET  /api/security-alerts          → lista
     * POST /api/security-alerts          → markReviewed / markAll
     * GET  /api/security-alerts/count    → liczba nierozpatrzonych (badge)
     */
    public static function trySecurityAlerts(string $path, string $method, array $user): bool
    {
        $email   = strtolower((string) $user['email']);
        $isAdmin = Roles::isAdmin($user['role'] ?? null, $email);

        if ($path === '/api/security-alerts/count' && $method === 'GET') {
            if (!$isAdmin) {
                json_response(['ok' => true, 'count' => 0]);
            }
            json_response(['ok' => true, 'count' => SecurityLog::unreviewed()]);
        }

        if ($path === '/api/security-alerts') {
            if (!$isAdmin) {
                json_response(['ok' => false, 'error' => 'admin_only'], 403);
            }
            if ($method === 'GET') {
                $onlyUnreviewed = ($_GET['unreviewed'] ?? '') === '1';
                $limit  = min(500, max(1, (int) ($_GET['limit'] ?? 100)));
                $offset = max(0, (int) ($_GET['offset'] ?? 0));
                $events = SecurityLog::list($limit, $offset, $onlyUnreviewed);
                json_response(['ok' => true, 'events' => $events, 'unreviewed' => SecurityLog::unreviewed()]);
            }
            if ($method === 'POST') {
                $body = body_json();
                $action = (string) ($body['action'] ?? '');
                if ($action === 'mark_reviewed') {
                    $id = (int) ($body['id'] ?? 0);
                    if ($id <= 0) {
                        json_response(['ok' => false, 'error' => 'Brak id zdarzenia'], 400);
                    }
                    SecurityLog::markReviewed($id, $email);
                    json_response(['ok' => true, 'unreviewed' => SecurityLog::unreviewed()]);
                }
                if ($action === 'mark_all_reviewed') {
                    $eventType = ($body['event_type'] ?? null) !== null ? (string) $body['event_type'] : null;
                    $count = SecurityLog::markAllReviewed($email, $eventType);
                    json_response(['ok' => true, 'marked' => $count, 'unreviewed' => SecurityLog::unreviewed()]);
                }
                json_response(['ok' => false, 'error' => 'unknown_action'], 400);
            }
        }

        return false;
    }
}
