<?php
declare(strict_types=1);

require dirname(__DIR__) . "/bootstrap.php";
require __DIR__ . "/_qa-lib.php";

$base = "http://127.0.0.1:8080";
$c = tempnam(sys_get_temp_dir(), "qa");
@unlink($c);
$l = qa_api_login($c, $base, "admin@example.com", "local-crm-demo");
$csrf = $l["csrf"];
$fail = 0;

function ok(string $label, bool $pass, string $detail = ""): void {
    global $fail;
    if (!$pass) { $fail++; }
    echo ($pass ? "[PASS] " : "[FAIL] ") . $label . ($detail !== "" ? " — $detail" : "") . PHP_EOL;
}

$create = qa_api($c, $base, "POST", "/api/deals/create", [
    "pipeline" => "czyste-powietrze",
    "client_name" => "QA Full Ops " . date("H:i:s"),
    "phone" => "+48123400099",
    "email" => "qa.ops." . time() . "@example.com",
    "city" => "Gdansk",
], $csrf);
$id = (int) ($create["json"]["id"] ?? 0);
ok("create", $id > 0, (string) $id);

$comment = qa_api($c, $base, "POST", "/api/deals/$id/comments", ["text" => "QA komentarz z exercise"], $csrf);
ok("comment", !empty($comment["json"]["ok"]), "status=" . $comment["status"] . " " . substr($comment["body"], 0, 120));

$listC = qa_api($c, $base, "GET", "/api/deals/$id/comments");
ok("list comments", !empty($listC["json"]["ok"]) && is_array($listC["json"]["comments"] ?? null), "status=" . $listC["status"]);

$offer = qa_api($c, $base, "POST", "/api/deals/$id/offer-fields", [
    "offer_price" => "18900",
    "offer_power" => "8 kWp",
    "offer_terms" => "30 dni",
], $csrf);
ok("offer-fields", !empty($offer["json"]["ok"]), "status=" . $offer["status"]);

$task = qa_api($c, $base, "POST", "/api/deals/$id/tasks", [
    "title" => "Oddzwonic do klienta",
    "due_at" => date("Y-m-d", strtotime("+1 day")),
], $csrf);
ok("deal tasks create", !empty($task["json"]["ok"]), "status=" . $task["status"] . " " . substr($task["body"], 0, 140));

$stage = qa_api($c, $base, "POST", "/api/deals/$id/stage", ["stage_id" => "C1:PREPARATION"], $csrf);
ok("stage Oferta", !empty($stage["json"]["ok"]), "status=" . $stage["status"]);

$detail = qa_api($c, $base, "GET", "/api/deals/$id");
ok("deal detail", !empty($detail["json"]["ok"]), "status=" . $detail["status"]);

$mp = qa_api($c, $base, "POST", "/api/deals/create", [
    "pipeline" => "moj-prad",
    "client_name" => "QA MojPrad " . date("H:i:s"),
    "phone" => "+48987654321",
    "email" => "qa.mp2." . time() . "@example.com",
    "city" => "Poznan",
], $csrf);
ok("create moj-prad", !empty($mp["json"]["ok"]), "id=" . ($mp["json"]["id"] ?? "?"));

foreach (["/api/kanban?pipeline=czyste-powietrze","/api/forecast","/api/analytics/summary","/api/backup","/api/users","/api/contacts"] as $p) {
    $r = qa_api($c, $base, "GET", $p);
    ok($p, $r["status"] === 200 && (!empty($r["json"]["ok"]) || isset($r["json"]["users"]) || isset($r["json"]["contacts"]) || isset($r["json"]["rows"])), "status=" . $r["status"]);
}

echo PHP_EOL . "=== lead-ops fail=$fail id=$id ===" . PHP_EOL;
exit($fail > 0 ? 1 : 0);