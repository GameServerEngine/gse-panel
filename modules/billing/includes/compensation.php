<?php
/**
 * Performance compensation: extra service time for a day the machine was measured below the target.
 *
 * Data used: the status history's daily rollup (status_day: samples and up_samples per machine and
 * day). Nothing else is used, and nothing is paid in money: the compensation is more service time.
 *
 * One row in billing_compensation per server and per day (UNIQUE home_id + window_start), so a day is
 * compensated once however often the job runs or two jobs overlap. A row moves through:
 *
 *   applying   one process owns it and is adding the time (a crash leaves it here: an administrator checks)
 *   applied    the time was added. Final.
 *   deferred   the time could not be added yet (a renewal invoice is open). The next run tries again.
 *   review     an administrator decides: the manual preset, or the data is too thin to trust
 *   dismissed  an administrator decided no compensation is due. Final.
 *
 * $applyCredit is a function(orderId, seconds) that returns array('success' => bool, 'error' => string).
 * In production it calls BillingLifecycleService::applyServiceCredit, so tests need no billing tables.
 */
require_once __DIR__ . '/policies.php';

/** The real "add service time" function: moves the term end through the billing lifecycle rules. */
function compensation_credit_function(mysqli $db, string $p): callable
{
    return function (int $orderId, int $seconds) use ($db, $p): array {
        require_once __DIR__ . '/../classes/BillingRepository.php';
        require_once __DIR__ . '/../classes/BillingLifecycleService.php';
        return (new BillingLifecycleService(new BillingRepository($db, $p)))->applyServiceCredit($orderId, $seconds);
    };
}

/** Runs one pass over the last $lookbackDays finished days. Returns counts: applied, review, deferred, duplicate. */
function compensation_run(mysqli $db, string $p, int $now, callable $applyCredit, int $intervalSeconds = 30, int $lookbackDays = 14): array
{
    $counts = array('applied' => 0, 'review' => 0, 'deferred' => 0, 'duplicate' => 0);
    compensation_retry_deferred($db, $p, $applyCredit, $counts);

    foreach (compensation_active_orders($db, $p) as $order) {
        $snapshot = policy_snapshot_read($order['policy_snapshot']);
        if ($snapshot['performance']['preset'] === 'none') {
            continue;
        }
        $firstDay = max($now - $lookbackDays * 86400, (int)strtotime((string)$order['paid_ts']));
        foreach (compensation_days($db, $p, (int)$order['remote_server_id'], $firstDay, $now) as $day) {
            $windowStart = (int)$day['bucket_start'];
            if ($windowStart + 86400 > $now) {
                continue; // the day is not finished
            }
            $minSamples = policy_min_day_samples(compensation_agent_count($db, $p, $windowStart), $intervalSeconds);
            $decision = policy_outage_decision($snapshot, $day, $minSamples);
            if ($decision['result'] !== 'compensate' && $decision['result'] !== 'review') {
                continue;
            }
            $status = $decision['result'] === 'compensate' ? 'applying' : 'review';
            $compId = compensation_record($db, $p, $order, $day, $decision, $status, $now);
            if ($compId === 0) {
                $counts['duplicate']++;
            } elseif ($status === 'review') {
                $counts['review']++;
            } else {
                $counts[compensation_apply($db, $p, $compId, (int)$order['order_id'], $decision['seconds'], $applyCredit)]++;
            }
        }
    }
    return $counts;
}

/** Orders that are active and linked to a server, with the machine the server runs on. */
function compensation_active_orders(mysqli $db, string $p): array
{
    $rows = array();
    $result = $db->query(
        "SELECT o.order_id, o.home_id, o.paid_ts, o.policy_snapshot, h.remote_server_id
         FROM {$p}billing_orders o JOIN {$p}server_homes h ON h.home_id = o.home_id
         WHERE o.status = 'Active' AND o.policy_snapshot IS NOT NULL AND o.policy_snapshot <> ''"
    );
    while ($result && ($row = $result->fetch_assoc())) {
        $rows[] = $row;
    }
    return $rows;
}

/** The daily rollup rows of one machine from $from up to $to. */
function compensation_days(mysqli $db, string $p, int $remoteServerId, int $from, int $to): array
{
    $rows = array();
    $stmt = $db->prepare(
        "SELECT bucket_start, samples, up_samples FROM {$p}status_day
         WHERE remote_server_id = ? AND bucket_start >= ? AND bucket_start < ? ORDER BY bucket_start"
    );
    $stmt->bind_param('iii', $remoteServerId, $from, $to);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($result && ($row = $result->fetch_assoc())) {
        $rows[] = $row;
    }
    $stmt->close();
    return $rows;
}

/** How many machines have a rollup row for that day (the poller shares its time between them). */
function compensation_agent_count(mysqli $db, string $p, int $bucketStart): int
{
    $stmt = $db->prepare("SELECT COUNT(*) AS n FROM {$p}status_day WHERE bucket_start = ?");
    $stmt->bind_param('i', $bucketStart);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    $stmt->close();
    return (int)($row['n'] ?? 1);
}

/**
 * Writes the row for one server and day. Returns its id, or 0 when the day already has a row
 * (the UNIQUE key refuses a second one, whoever wrote the first).
 */
function compensation_record(mysqli $db, string $p, array $order, array $day, array $decision, string $status, int $now): int
{
    $stmt = $db->prepare(
        "INSERT INTO {$p}billing_compensation
         (home_id, order_id, remote_server_id, window_start, window_end, uptime_pct, seconds, status, note, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $homeId = (int)$order['home_id'];
    $orderId = (int)$order['order_id'];
    $serverId = (int)$order['remote_server_id'];
    $start = (int)$day['bucket_start'];
    $end = $start + 86400;
    $uptime = (float)$decision['uptime_pct'];
    $seconds = (int)$decision['seconds'];
    $note = (string)$decision['text'];
    $stmt->bind_param('iiiiidissi', $homeId, $orderId, $serverId, $start, $end, $uptime, $seconds, $status, $note, $now);
    try {
        $stmt->execute();
        $id = (int)$stmt->insert_id;
    } catch (Throwable $e) {
        $id = 0;
    }
    $stmt->close();
    return $id;
}

/** Moves a row from one of $from to $to. Returns true for exactly one caller. */
function compensation_move(mysqli $db, string $p, int $compId, array $from, string $to, string $note = ''): bool
{
    $list = "'" . implode("', '", array_map(array($db, 'real_escape_string'), $from)) . "'";
    $stmt = $db->prepare(
        "UPDATE {$p}billing_compensation SET status = ?, note = CASE WHEN ? = '' THEN note ELSE ? END, applied_at = ?
         WHERE comp_id = ? AND status IN ({$list})"
    );
    $appliedAt = $to === 'applied' ? time() : 0;
    $stmt->bind_param('sssii', $to, $note, $note, $appliedAt, $compId);
    $stmt->execute();
    $moved = $stmt->affected_rows === 1;
    $stmt->close();
    return $moved;
}

/**
 * Adds the time for a row the caller already owns (status applying). Returns 'applied' or 'deferred'.
 * A failure is not final: the row is retried by the next run.
 */
function compensation_apply(mysqli $db, string $p, int $compId, int $orderId, int $seconds, callable $applyCredit): string
{
    try {
        $reply = $applyCredit($orderId, $seconds);
    } catch (Throwable $e) {
        $reply = array('success' => false, 'error' => $e->getMessage());
    }
    if (!empty($reply['success'])) {
        compensation_move($db, $p, $compId, array('applying'), 'applied');
        return 'applied';
    }
    compensation_move($db, $p, $compId, array('applying'), 'deferred', 'Not applied yet: ' . (string)($reply['error'] ?? 'unknown'));
    return 'deferred';
}

/** Tries the deferred rows again. Each row is claimed first, so two runs never add the time twice. */
function compensation_retry_deferred(mysqli $db, string $p, callable $applyCredit, array &$counts): void
{
    $rows = array();
    $result = $db->query("SELECT comp_id, order_id, seconds FROM {$p}billing_compensation WHERE status = 'deferred'");
    while ($result && ($row = $result->fetch_assoc())) {
        $rows[] = $row;
    }
    foreach ($rows as $row) {
        if (compensation_move($db, $p, (int)$row['comp_id'], array('deferred'), 'applying')) {
            $counts[compensation_apply($db, $p, (int)$row['comp_id'], (int)$row['order_id'], (int)$row['seconds'], $applyCredit)]++;
        }
    }
}

/** The administrator accepts a review row: add the measured time. Returns array(ok, message). */
function compensation_accept_review(mysqli $db, string $p, int $compId, callable $applyCredit): array
{
    $stmt = $db->prepare("SELECT order_id, seconds FROM {$p}billing_compensation WHERE comp_id = ? AND status = 'review'");
    $stmt->bind_param('i', $compId);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    $stmt->close();
    if (!$row || !compensation_move($db, $p, $compId, array('review'), 'applying')) {
        return array(false, 'This outage was already handled.');
    }
    $status = compensation_apply($db, $p, $compId, (int)$row['order_id'], (int)$row['seconds'], $applyCredit);
    return $status === 'applied'
        ? array(true, 'Added ' . round($row['seconds'] / 60) . ' minutes of service.')
        : array(true, 'The time could not be added yet (for example a renewal invoice is open). The next daily run tries again.');
}

/** The administrator decides no compensation is due. */
function compensation_dismiss(mysqli $db, string $p, int $compId): array
{
    return compensation_move($db, $p, $compId, array('review'), 'dismissed')
        ? array(true, 'Dismissed.')
        : array(false, 'This outage was already handled.');
}

/** The rows an administrator has to decide. */
function compensation_review_rows(mysqli $db, string $p): array
{
    $rows = array();
    $result = $db->query(
        "SELECT c.*, h.home_name FROM {$p}billing_compensation c LEFT JOIN {$p}server_homes h ON h.home_id = c.home_id
         WHERE c.status = 'review' ORDER BY c.window_start"
    );
    while ($result && ($row = $result->fetch_assoc())) {
        $rows[] = $row;
    }
    return $rows;
}
