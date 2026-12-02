<?php
// The database side of "allow unless proven otherwise": routing, readings, reservations. Needs a disposable MySQL
// (see placement_mysql.inc); the pure logic is in PlacementEstimateTest.php.
require_once __DIR__ . '/placement_mysql.inc';
require_once __DIR__ . '/../includes/configuration_quote.php';
if (!placement_test_wanted()) { echo "SKIP: requires disposable real MySQL\n"; exit; }
$db = placement_test_connect(); $p = placement_test_prefix(true);
register_shutdown_function(fn() => placement_test_drop($db, $p));
placement_test_create($db, $p, true);
$now = time(); placement_test_seed($db, $p, $now);
$db->query("ALTER TABLE {$p}status_sample ADD is_up INT, ADD cores INT, ADD cpu_pct DOUBLE, ADD mem_total_b BIGINT, ADD mem_used_b BIGINT, ADD disk_total_b BIGINT, ADD disk_used_b BIGINT");

// Host 8 (game5) has never been benchmarked: no calibration, no profile. It reports its usual readings.
$db->query("DELETE FROM {$p}placement_host WHERE remote_server_id=8");
$db->query("DELETE FROM {$p}placement_profile WHERE offer_id=108");
$reading = "is_up=1,cores=6,cpu_pct=3,mem_total_b=8326742016,mem_used_b=800000000,disk_total_b=154205491200,disk_used_b=8200000000,sampled_at=$now";
$db->query("UPDATE {$p}status_sample SET $reading WHERE remote_server_id=8");

// The cart locks the machine's placement_host row. A machine with no row used to fail every add-to-cart with
// "Location no longer available" (found in the browser); placement_host_ensure() creates the missing row and never changes one.
$rowCount = fn(int $id) => (int)$db->query("SELECT COUNT(*) FROM {$p}placement_host WHERE remote_server_id=$id")->fetch_row()[0];
expect_resource($rowCount(8) === 0, 'host 8 starts without a placement_host row');
placement_host_ensure($db, $p, 8);
expect_resource($rowCount(8) === 1 && $db->query("SELECT purpose FROM {$p}placement_host WHERE remote_server_id=8")->fetch_row()[0] === 'bootstrap', 'the missing row is created as bootstrap');
placement_host_ensure($db, $p, 7);
expect_resource($db->query("SELECT purpose FROM {$p}placement_host WHERE remote_server_id=7")->fetch_row()[0] === 'public', 'an existing row is left as it was');
$db->query("DELETE FROM {$p}placement_host WHERE remote_server_id=8");

// Spec 17/23 (test 25): unknown host capacity refuses; this host reports fresh readings, so it is known.
expect_resource(placement_evaluate($db, $p, 108, 16) === '', 'a machine with no calibration and no profile can take an order');
$db->query("UPDATE {$p}config_homes SET game_key='mysterygame' WHERE home_cfg_id=10");
expect_resource(placement_evaluate($db, $p, 108, 16) === '', 'a game nobody has data or a guess for is allowed (needs 0)');
$db->query("UPDATE {$p}config_homes SET game_key='cs2' WHERE home_cfg_id=10");

$db->query("UPDATE {$p}billing_config SET headroom_ram_pct=10");
// Spec 17/23: the reason no longer says "(estimated)".
expect_resource(placement_evaluate($db, $p, 108, 16) === 'not enough RAM left', 'the RAM limit on the Game Catalog page applies');
// CPU never decides: the old CPU allowance column and a 99 percent busy CPU change nothing.
$db->query("UPDATE {$p}billing_config SET headroom_ram_pct=70, headroom_cpu_pct=1");
$db->query("UPDATE {$p}status_sample SET cpu_pct=99, cores=NULL WHERE remote_server_id=8");
expect_resource(placement_evaluate($db, $p, 108, 16) === '', 'the CPU does not decide: only RAM and disk do');
$db->query("UPDATE {$p}billing_config SET headroom_cpu_pct=70");
$db->query("UPDATE {$p}status_sample SET $reading WHERE remote_server_id=8");
$db->query("UPDATE {$p}status_sample SET disk_used_b=140000000000 WHERE remote_server_id=8");
expect_resource(placement_evaluate($db, $p, 108, 16) === 'not enough free disk space for the install and its staging space', 'a machine whose disk is nearly full is refused');
$db->query("UPDATE {$p}status_sample SET $reading, is_up=0 WHERE remote_server_id=8");
expect_resource(placement_evaluate($db, $p, 108, 16) === 'the machine is not answering', 'a fresh reading saying the machine is not answering refuses it');
$db->query("UPDATE {$p}status_sample SET $reading, sampled_at=1, is_up=0 WHERE remote_server_id=8");
// Spec 17/23 (test 25): missing or unknown host capacity must refuse.
expect_resource(placement_evaluate($db, $p, 108, 16) === 'the machine has not reported recently', 'an old reading refuses (host_stale_data)');
$db->query("DELETE FROM {$p}status_sample WHERE remote_server_id=8");
// Spec 17/23 (test 25): missing or unknown host capacity must refuse.
expect_resource(placement_evaluate($db, $p, 108, 16) === 'no reading of the machine yet', 'no reading at all refuses (host_no_data)');
$db->query("INSERT INTO {$p}status_sample (remote_server_id,sampled_at,is_up,cores,cpu_pct,mem_total_b,mem_used_b,disk_total_b,disk_used_b)
    VALUES (8,$now,1,6,3,8326742016,800000000,154205491200,8200000000)");

// Reservations count against the machine: one CS2 server fits, a second does not.
$inv = fn(int $id) => ['invoice_id' => $id, 'home_cfg_id' => 10, 'ip' => 8, 'max_players' => 16, 'catalog_snapshot' => '{"offer_id":108}'];
expect_resource(placement_reserve_invoices($db, $p, [$inv(12)], $now + 900), 'the first order is reserved');
$hold = $db->query("SELECT demand_json FROM {$p}placement_hold WHERE invoice_id=12")->fetch_assoc();
expect_resource(strpos((string)($hold['demand_json'] ?? ''), 'estimate-v1') !== false, 'the reservation records the estimate it used');
expect_resource(!placement_reserve_invoices($db, $p, [$inv(13)], $now + 900), 'a second order is refused once the first holds the room');
expect_resource(placement_reserve_invoices($db, $p, [$inv(12)], PHP_INT_MAX), 'an order reuses its own reservation');

// Machines with a calibration and an approved profile still use the strict gates.
expect_resource(placement_evaluate($db, $p, 107, 16) !== '', 'a machine whose calibration is not approved is still judged strictly');
echo "Estimate placement passed on real MySQL\n";
