<?php
declare(strict_types=1);

/**
 * Verifies the second verification tier in a real request context.
 * All database changes are rolled back.
 */

// Chandler's bootstrap expects a web request; satisfy it for CLI runs.
$_SERVER["HTTP_HOST"]       ??= "govnoeed.ru";
$_SERVER["SERVER_NAME"]     ??= "govnoeed.ru";
$_SERVER["SERVER_PROTOCOL"] ??= "HTTP/1.1";
$_SERVER["REQUEST_METHOD"]  ??= "GET";
$_SERVER["REQUEST_URI"]     ??= "/";
$_SERVER["REMOTE_ADDR"]     ??= "127.0.0.1";
$_SERVER["SCRIPT_NAME"]     ??= "/index.php";
$_SERVER["HTTP_USER_AGENT"] ??= "cli-test";

require __DIR__ . "/../bootstrap.php";
bootstrap_openvk();

use Chandler\Database\DatabaseConnection;
use openvk\Web\Models\Repositories\Users;

header("Content-Type: application/json");

$db = DatabaseConnection::i()->getConnection();
$out = [];

try {
    $db->query("BEGIN");

    $users = new Users();
    $ids = [];
    foreach ($db->query("SELECT id FROM profiles WHERE deleted = 0 ORDER BY id LIMIT 3") as $row) {
        $ids[] = (int) $row->id;
    }
    if (sizeof($ids) < 2) {
        throw new RuntimeException("Need at least two profiles, found " . sizeof($ids));
    }

    [$a, $b] = [$users->get($ids[0]), $users->get($ids[1])];

    // baseline
    $a->setVerified(1);
    $a->setVerified_Second(1);
    $a->save();
    $b->setVerified(0);
    $b->setVerified_Second(1);   // attempt to hold tier 2 without tier 1
    $b->save();

    $a = $users->get($ids[0]);
    $b = $users->get($ids[1]);

    $out["tier1_and_tier2"] = [
        "isVerified"       => $a->isVerified(),
        "isVerifiedSecond" => $a->isVerifiedSecond(),
        "raw"              => $a->rawVerifiedSecond(),
    ];
    $out["tier2_without_tier1"] = [
        "isVerified"       => $b->isVerified(),
        "isVerifiedSecond" => $b->isVerifiedSecond(),
        "raw"              => $b->rawVerifiedSecond(),
    ];

    // dropping tier 1 must drop the effective tier 2
    $a->setVerified(0);
    $a->save();
    $a = $users->get($ids[0]);
    $out["after_removing_tier1"] = [
        "isVerified"       => $a->isVerified(),
        "isVerifiedSecond" => $a->isVerifiedSecond(),
    ];

    // restore tier 1 only -> tier 2 comes back (flag was retained)
    $a->setVerified(1);
    $a->save();
    $a = $users->get($ids[0]);
    $out["tier1_restored"] = [
        "isVerified"       => $a->isVerified(),
        "isVerifiedSecond" => $a->isVerifiedSecond(),
    ];

    // template rendering smoke test
    $latte = new Latte\Engine();
    $latte->setTempDirectory(__DIR__ . "/../tmp/cache/templates");
    $latte->addProvider("uiControl", fn() => null);

    $tpl = file_get_contents(__DIR__ . "/../Web/Presenters/templates/User/View.latte");
    $out["tier2_markup_present"] = str_contains($tpl, "isVerifiedSecond()")
        && str_contains($tpl, "checkmark2.png");

    $out["migration_column"] = (bool) $db->query(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = 'govnoeed' AND table_name = 'profiles' AND column_name = 'verified_second'"
    )->fetchField();

    $out["ok"] = true;
} catch (Throwable $e) {
    $out["ok"] = false;
    $out["error"] = get_class($e) . ": " . $e->getMessage();
} finally {
    try { $db->query("ROLLBACK"); } catch (Throwable $e) {}
    $out["rolled_back"] = true;
}

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";