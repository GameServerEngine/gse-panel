<?php
/*
 * Performance compensation on an SQLite stand-in. The "add service time" step is a stub, so no billing tables are needed.
 * Run: php modules/billing/tests/CompensationTest.php
 */
require_once __DIR__ . '/policy_rerun.inc';
policy_test_rerun_without_mysqli(__FILE__);
require_once __DIR__ . '/policy_sqlite.inc';
require_once __DIR__ . '/../includes/compensation.php';
require_once __DIR__ . '/../includes/policy_store.php';

$p = 't_';
$now = strtotime('2026-12-10 12:00:00');
$day = 86400;
$yesterday = strtotime('2026-12-09 00:00:00');
$twoDaysAgo = $yesterday - $day;

function cp_snapshot(string $preset, float $target = 99.0): string
{
    return policy_snapshot_json(policy_snapshot_build(array('performance_preset' => $preset, 'performance_target_pct' => $target), 0));
}

/** One server (home 1 on machine 5) with one active order, bought 5 days before the days tested. */
function cp_world(string $p, string $snapshotJson): mysqli
{
    global $yesterday, $day;
    $db = new mysqli();
    policy_test_schema($db, $p);
    $bought = date('Y-m-d H:i:s', $yesterday - 5 * $day);
    $db->query("INSERT INTO {$p}server_homes (home_id, remote_server_id, user_id_main, home_name) VALUES (1, 5, 7, 'My server')");
    $snap = $snapshotJson === '' ? 'NULL' : "'" . $db->real_escape_string($snapshotJson) . "'";
    $db->query("INSERT INTO {$p}billing_orders (order_id, user_id, home_id, status, price, paid_ts, order_date, end_date, policy_snapshot)
                VALUES (10, 7, '1', 'Active', 30, '{$bought}', '{$bought}', '2027-01-01 00:00:00', {$snap})");
    return $db;
}

function cp_day(mysqli $db, string $p, int $machine, int $start, int $samples, int $up): void
{
    $db->query("INSERT INTO {$p}status_day (remote_server_id, bucket_start, samples, up_samples) VALUES ({$machine}, {$start}, {$samples}, {$up})");
}

/** A day for machine 5 and two healthy machines, so the poller shared its time three ways (960 samples is a full day at 30 s). */
function cp_busy_day(mysqli $db, string $p, int $start, int $samples, int $up): void
{
    cp_day($db, $p, 5, $start, $samples, $up);
    cp_day($db, $p, 6, $start, 960, 960);
    cp_day($db, $p, 7, $start, 960, 960);
}

function cp_rows(mysqli $db, string $sql): array
{
    $rows = array();
    $result = $db->query($sql);
    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }
    return $rows;
}

/** An "add service time" function that records its calls and answers from a script. */
function cp_credit(array &$calls, array &$answers): callable
{
    return function (int $orderId, int $seconds) use (&$calls, &$answers): array {
        $calls[] = array($orderId, $seconds);
        return $answers ? array_shift($answers) : array('success' => true);
    };
}

// ---- automatic: a bad day adds the measured downtime, once
$db = cp_world($p, cp_snapshot('auto'));
cp_busy_day($db, $p, $yesterday, 960, 864); // 90% up
$calls = array();
$answers = array();
$counts = compensation_run($db, $p, $now, cp_credit($calls, $answers), 30);
policy_check($counts['applied'] === 1 && $calls === array(array(10, 8640)), 'a 90% day adds 2.4 hours (8640 s) to order 10');
$row = cp_rows($db, "SELECT * FROM {$p}billing_compensation")[0];
policy_check($row['status'] === 'applied' && (int)$row['window_start'] === $yesterday && (float)$row['uptime_pct'] === 90.0, 'the day is recorded as applied with its measured uptime');
$counts = compensation_run($db, $p, $now, cp_credit($calls, $answers), 30);
policy_check($counts['applied'] === 0 && $counts['duplicate'] === 1 && count($calls) === 1, 'running again does not compensate the same day twice');
policy_check(count(cp_rows($db, "SELECT * FROM {$p}billing_compensation")) === 1, 'one row for the server and the day');

// a second job running at the same moment loses the race on the unique key
$stolen = compensation_record($db, $p, array('home_id' => 1, 'order_id' => 10, 'remote_server_id' => 5),
    array('bucket_start' => $yesterday), array('uptime_pct' => 90, 'seconds' => 8640, 'text' => ''), 'applying', $now);
policy_check($stolen === 0, 'the database refuses a second compensation row for the same server and day');

// ---- days that need nothing
$db = cp_world($p, cp_snapshot('auto'));
cp_busy_day($db, $p, $yesterday, 960, 960);
cp_busy_day($db, $p, $twoDaysAgo, 960, 950); // 98.96% is just under 99%: compensates
$calls = array();
$answers = array();
$counts = compensation_run($db, $p, $now, cp_credit($calls, $answers), 30);
policy_check($counts['applied'] === 1 && count($calls) === 1, 'only the day under the target is compensated');
policy_check($calls[0][1] === 900, 'downtime is the measured share of the day, rounded up to a whole minute');

// ---- not measurable: nothing is invented
$db = cp_world($p, cp_snapshot('auto'));
$calls = array();
$answers = array();
$counts = compensation_run($db, $p, $now, cp_credit($calls, $answers), 30);
policy_check(array_sum($counts) === 0 && !$calls && !cp_rows($db, "SELECT * FROM {$p}billing_compensation"), 'no samples at all: nothing is compensated or recorded');
$db = cp_world($p, cp_snapshot('auto'));
cp_day($db, $p, 5, $yesterday, 40, 20); // far too few samples for a full day
$counts = compensation_run($db, $p, $now, cp_credit($calls, $answers), 30);
$row = cp_rows($db, "SELECT * FROM {$p}billing_compensation")[0];
policy_check($counts['review'] === 1 && $row['status'] === 'review' && !$calls, 'a thin day with a low figure falls back to manual review, never automatic');

// ---- manual and none
$db = cp_world($p, cp_snapshot('manual'));
cp_day($db, $p, 5, $yesterday, 960, 864);
$calls = array();
$counts = compensation_run($db, $p, $now, cp_credit($calls, $answers), 30);
policy_check($counts['review'] === 1 && !$calls, 'the manual preset sends the outage to the review queue');
$db = cp_world($p, cp_snapshot('none'));
cp_day($db, $p, 5, $yesterday, 960, 0);
$counts = compensation_run($db, $p, $now, cp_credit($calls, $answers), 30);
policy_check(array_sum($counts) === 0 && !$calls, 'no guarantee: an outage compensates nothing');
$db = cp_world($p, '');
cp_day($db, $p, 5, $yesterday, 960, 0);
$counts = compensation_run($db, $p, $now, cp_credit($calls, $answers), 30);
policy_check(array_sum($counts) === 0 && !$calls, 'an order from before policies has no performance promise');

// ---- the order keeps its own terms: a day before the purchase is not counted
$db = cp_world($p, cp_snapshot('auto'));
cp_day($db, $p, 5, $yesterday - 8 * $day, 960, 0);
$calls = array();
$counts = compensation_run($db, $p, $now, cp_credit($calls, $answers), 30, 30);
policy_check(array_sum($counts) === 0 && !$calls, 'a day before the customer bought is not compensated');
// another machine's outage does not touch this server
$db = cp_world($p, cp_snapshot('auto'));
cp_day($db, $p, 9, $yesterday, 960, 0);
$counts = compensation_run($db, $p, $now, cp_credit($calls, $answers), 30);
policy_check(array_sum($counts) === 0 && !$calls, 'an outage on another machine is not this server\'s');

// ---- deferred: the time could not be added yet, the next run adds it once
$db = cp_world($p, cp_snapshot('auto'));
cp_busy_day($db, $p, $yesterday, 960, 864);
$calls = array();
$answers = array(array('success' => false, 'error' => 'open_invoice_exists'));
$counts = compensation_run($db, $p, $now, cp_credit($calls, $answers), 30);
policy_check($counts['deferred'] === 1 && cp_rows($db, "SELECT status FROM {$p}billing_compensation")[0]['status'] === 'deferred', 'a refused credit is deferred, not lost');
$counts = compensation_run($db, $p, $now, cp_credit($calls, $answers), 30);
policy_check($counts['applied'] === 1 && count($calls) === 2 && cp_rows($db, "SELECT status FROM {$p}billing_compensation")[0]['status'] === 'applied', 'the next run applies it');
$counts = compensation_run($db, $p, $now, cp_credit($calls, $answers), 30);
policy_check($counts['applied'] === 0 && count($calls) === 2, 'and never a third time');

// ---- administrator decisions on review rows are once only
$db = cp_world($p, cp_snapshot('manual'));
cp_day($db, $p, 5, $yesterday, 960, 864);
$calls = array();
compensation_run($db, $p, $now, cp_credit($calls, $answers), 30);
$compId = (int)cp_rows($db, "SELECT comp_id FROM {$p}billing_compensation")[0]['comp_id'];
list($ok) = compensation_accept_review($db, $p, $compId, cp_credit($calls, $answers));
policy_check($ok && $calls === array(array(10, 8640)), 'accepting a review row adds the measured time');
list($ok) = compensation_accept_review($db, $p, $compId, cp_credit($calls, $answers));
policy_check(!$ok && count($calls) === 1, 'accepting twice (double click) adds nothing more');
list($ok) = compensation_dismiss($db, $p, $compId);
policy_check(!$ok, 'an applied row cannot be dismissed');

exit(($policyFailures ?? 0) > 0 ? 1 : 0);
