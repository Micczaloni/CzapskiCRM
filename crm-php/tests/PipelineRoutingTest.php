<?php
declare(strict_types=1);
namespace Crm;

// Isolated in-memory fixtures: never loads production secrets or a disk database.
define('CRM_TEST_MODE', true);
final class Config {
    public static function isProduction(): bool { return true; }
    public static function get(string $key, string $default = ''): string { return $default; }
    public static function adminEmails(): array { return []; }
    public static function aiDefaultOwner(): string { return 'ai@example.com'; }
    public static function energetykaDefaultOwner(): string { return 'energy@example.com'; }
}
final class ServerLog { public static function warn(...$args): void {} }
final class Security { public static function clientIp(): string { return '127.0.0.1'; } }
final class Turnstile {
    public static function enabled(): bool { return true; }
    public static function tokenFromInput(array $input): string { return 'fixture'; }
    public static function verify(string $token): bool { return true; }
}
function body_json(): array { return $GLOBALS['testBody'] ?? []; }
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Crm\\')) require_once __DIR__ . '/../lib/' . substr($class, 4) . '.php';
});
$checks = 0;
function check(bool $ok, string $label): void {
    global $checks;
    if (!$ok) throw new \RuntimeException($label);
    ++$checks;
}
$pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
$fast = PublicLeadCapture::create(['_t' => time(), 'pipeline' => 'www']);
check($fast['ok'] === false && !isset($fast['id']), 'Fast submission reports failure instead of phantom success');
Db::injectPdo($pdo);
$pdo->exec('CREATE TABLE contacts(id INTEGER PRIMARY KEY, name TEXT, phone TEXT, email TEXT);
CREATE TABLE deals(id INTEGER PRIMARY KEY, title TEXT, partner_email TEXT, stage_id TEXT, custom_fields TEXT, contact_id INTEGER, date_create TEXT, date_modify TEXT)');
$insert = $pdo->prepare('INSERT INTO deals VALUES (?, ?, ?, ?, ?, NULL, ?, ?)');
$fixtures = [
    [1, null, 'inne'], [2, '', 'inne'], [3, 'Nieznany formularz 2027', 'inne'],
    [4, 'Inne · nowa.example.com', 'inne'], [5, 'STEP · step.example.com', 'step'],
    [6, 'Energetyka · step.example.com', 'step'], [7, 'Energetyka · step.example.com/kontakt/', 'step'],
    [8, 'AI · step.example.com', 'step'], [9, 'WWW · step.example.com/oferta', 'step'],
    [10, 'Energetyka · step.example.com.evil.example', 'energetyka'],
    [11, 'AI · sales.example.com', 'ai'], [12, 'Energetyka · solar.example.com', 'energetyka'],
    [13, 'Wypełniony formularz CRM "BSE"', 'bse'],
    [14, "' OR 1=1 --", 'inne'], [15, 'ai · niepoprawny-prefix', 'inne'],
];
$id = 20;
foreach (Pipelines::all() as $pipeline) {
    foreach ($pipeline['titles'] as $title) $fixtures[] = [$id++, $title, $pipeline['slug']];
}
foreach ($fixtures as [$id, $title, $slug]) {
    $insert->execute([$id, $title, 'owner@example.com', 'NEW', '{}', '2026-09-08', '2026-09-08']);
    check(Pipelines::slugForTitle($title) === $slug, 'PHP routing: ' . (string) $title);
    check(str_contains(Pipelines::dealAppHref($title, $id), '/deals/' . $slug . '?'), 'Search opens matching inbox');
    $matches = 0;
    foreach (Pipelines::all() as $p) {
        $params = [$id];
        $clause = Pipelines::sqlTitleClause('title', $p['titles'], $params);
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM deals WHERE id = ?' . $clause);
        $stmt->execute($params);
        $sqlMatch = (int) $stmt->fetchColumn() === 1;
        check($sqlMatch === Pipelines::titleMatches($title, $p), 'SQL/PHP scope parity: ' . $p['slug'] . ' / ' . (string) $title);
        $matches += (int) $sqlMatch;
    }
    check($matches === 1, 'Every title belongs to exactly one category');
}
check(PublicLeadCapture::resolvePublicPipeline('www', 'step.example.com')['slug'] === 'step', 'STEP public capture');
check(PublicLeadCapture::resolvePublicPipeline('www', 'WWW.STEP.EXAMPLE.COM')['slug'] === 'step', 'Normalized STEP host');
foreach (['nowa.example.com', 'external.example', '', 'step.example.com.evil.example'] as $host) {
    check(PublicLeadCapture::resolvePublicPipeline('www', $host)['slug'] === 'inne', 'Unknown host goes to Inne');
}
check(PublicLeadCapture::resolvePublicPipeline('www', 'solar.example.com')['slug'] === 'energetyka', 'Energy routing preserved');
check(PublicLeadCapture::resolvePublicPipeline('www', 'sales.example.com')['slug'] === 'ai', 'AI routing preserved');
check(PublicLeadCapture::partnerForPublicLead('inne', '', null) === 'ai@example.com', 'Inne has a responsible office');
check(PublicLeadCapture::partnerForPublicLead('step', '', null) === 'energy@example.com', 'STEP retains energy office');
check(array_column(Pipelines::featured(), 'slug') === ['consulting', 'workshops'], 'Featured consulting + workshops');
check(ProgramInbox::isInboxSlug('consulting') && ProgramInbox::isInboxSlug('workshops'), 'Backend recognizes both inboxes');
foreach (['consulting', 'workshops'] as $slug) {
    check(in_array($slug, array_column(Pipelines::forNav(), 'slug'), true), 'Inbox visible in navigation');
    check(!empty(Pipelines::get($slug)['canCreate']), 'Pipeline can create');
    check(StageLabels::format('IN_PROCESS', $slug) === 'Kontakt', 'Consistent contact stage');
    check(in_array('IN_PROCESS', array_column(StageLabels::columnsForPipeline($slug), 'id'), true), 'Contact filter available');
}
$counts = Pipelines::countsBySlugFromTitles(['Nowy formularz' => 4, 'STEP · step.example.com' => 2]);
check($counts['inne'] === 4 && $counts['step'] === 2, 'Unknown titles included in counters');

// More than one page: unknown leads and their sources must not disappear at 200 rows.
$pdo->exec('DELETE FROM deals');
for ($i = 1; $i <= 241; ++$i) {
    $insert->execute([$i, 'Nieprzypisany formularz ' . $i, $i <= 120 ? 'owner@example.com' : 'other@example.com', 'NEW',
        json_encode(['PUBLIC_FORM_HOST' => $i <= 200 ? 'first.example' : 'last.example']), '2026-09-08', '2026-09-08']);
}
check(Db::listDealsAdmin(40, 240, '', '', '', 'inne')['total'] === 241, 'Inbox total includes all unknown leads');
check(count(Db::listDealsAdmin(40, 240, '', '', '', 'inne')['rows']) === 1, 'Last page remains accessible');
check(Db::countProgramByStage('inne')['NEW'] === 241, 'Stage count spans all pages');
$sources = array_column(Db::listProgramLeadSources('inne'), 'count', 'host');
check(($sources['last.example'] ?? 0) === 41, 'Source appearing after row 200 remains visible');
check(Db::countProgramByStage('inne', null, 'owner@example.com')['NEW'] === 120, 'Assignee count remains scoped');
check(count(Db::listProgramLeadSources('inne', null, 'owner@example.com')) === 1, 'Sources do not leak other assignees');
$user = ['email' => 'owner@example.com', 'role' => 'handlowiec'];
check(ProgramInbox::canAccess('inne', $user), 'Salesperson can open Inne');
$_GET = ['comments_for' => 241];
check(ProgramInbox::handle('inne', 'GET', $user, false)['status'] === 403, 'Cannot open another assignee lead');
$_GET = [];
foreach (['claim', 'take', 'lose', 'next_contact'] as $action) {
    $GLOBALS['testBody'] = ['action' => $action, 'deal_id' => 241];
    check(ProgramInbox::handle('inne', 'POST', $user, false)['status'] === 403, 'Cannot modify another assignee lead: ' . $action);
}
$GLOBALS['testBody'] = ['action' => 'assign', 'deal_id' => 1];
check(ProgramInbox::handle('inne', 'POST', $user, false)['status'] === 403, 'Salesperson cannot reassign leads');
echo "PASS $checks checks (routing, SQL parity, pagination, counters, permissions)\n";
