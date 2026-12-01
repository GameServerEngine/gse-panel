#!/usr/bin/env php
<?php
/*
 * Daily policy job: performance compensation.
 *
 *   30 3 * * * php /var/www/html/GSE/Panel/modules/billing/tools/run_policies.php
 *
 * It looks at the last 14 finished days of the machine each server runs on (status history, status_day),
 * and for every server whose order says "automatic compensation" it adds the measured downtime to the
 * service time when the day was below the target. A day with too little data, or a "manual review"
 * policy, goes to Billing > Cancellations for an administrator. A day is never compensated twice
 * (see includes/compensation.php), so running this more often, or twice at once, is safe.
 *
 * Options:  --dry-run  say what would be looked at and change nothing (no database writes)
 *
 * Refunds are not run from here: a refund is made once, when the customer cancels or an administrator
 * approves it (includes/cancellation_flow.php).
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Run this from the command line.\n");
    exit(1);
}

$dryRun = in_array('--dry-run', $argv, true);
$_SERVER['REQUEST_METHOD'] = $_SERVER['REQUEST_METHOD'] ?? 'GET';
require_once dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__) . '/includes/compensation.php';

$db = function_exists('billing_get_db') ? billing_get_db() : null;
if (!($db instanceof mysqli)) {
    fwrite(STDERR, "The database is not reachable.\n");
    exit(1);
}
$prefix = (string)($table_prefix ?? '');

if ($dryRun) {
    $orders = compensation_active_orders($db, $prefix);
    echo 'Dry run: ' . count($orders) . " active orders with a stored policy would be checked. Nothing changed.\n";
    exit(0);
}

$interval = 30;
$result = $db->query("SELECT `value` FROM `{$prefix}settings` WHERE `setting` = 'status_history_interval_seconds'");
$row = $result ? $result->fetch_assoc() : null;
if ($row && is_numeric($row['value'])) {
    $interval = max(10, min(3600, (int)$row['value']));
}

$counts = compensation_run($db, $prefix, time(), compensation_credit_function($db, $prefix), $interval);
echo 'Compensation: ' . $counts['applied'] . ' applied, ' . $counts['review'] . ' sent to review, '
    . $counts['deferred'] . ' deferred, ' . $counts['duplicate'] . " already done.\n";
