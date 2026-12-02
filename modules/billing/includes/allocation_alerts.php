<?php
/**
 * Finds resource restrictions before a customer does, and keeps the administrator's review of each one.
 *
 * The status poller calls allocation_recheck() after it stores an agent report. Admin changes call it too.
 * It asks the same allocation decision an order gets (allocation_pairs -> placement_allocation_decide)
 * for every game sold on the agent, at the smallest order size, and keeps one row per game + agent in
 * placement_alert:
 *
 *   pending   a restriction nobody has reviewed. One yellow notice was sent. The game shows in the review table.
 *   accepted  an administrator reviewed it (the check mark in the review table). The game stays unavailable on that
 *             server until it fits; it leaves the review table and the dashboard warning goes away.
 *   resolved  the restriction cleared. The row stays as history and is reused if it returns.
 *
 * "Available" has no row state: a game with no open row is available. An accepted restriction comes back as pending
 * only after it was resolved (the game fitted) and later stopped fitting again. Every event goes into
 * placement_alert_history. Notices are never deleted; closing one only marks it read for the administrators.
 *
 * A host whose numbers are missing, stale or invalid gets ONE telemetry row (home_cfg_id 0), not one per game.
 */
require_once __DIR__ . '/allocation_admin.php';
require_once __DIR__ . '/../../notifications/ntfy_helpers.php';

// The reason codes (from placement_allocation_decide) that say the machine's numbers cannot be trusted.
const ALLOCATION_TELEMETRY_CODES = array('host_no_data', 'host_stale_data', 'host_not_answering', 'ram_unknown', 'disk_unknown');
// The reason codes that say a resource is really too full.
const ALLOCATION_RESOURCE_CODES = array('ram_limit', 'disk_limit', 'disk_physical');

/**
 * What kind of problem a decision shows.
 * kind: 'ok', 'telemetry' (bad machine data), 'resource' (too full) or 'other' (not a resource problem, such as an offer that is off).
 */
function allocation_alert_kind(array $decision): string
{
    if ($decision['allowed']) {
        return 'ok';
    }
    $codes = array_unique($decision['reason_codes']);
    if (array_intersect($codes, ALLOCATION_TELEMETRY_CODES)) {
        return 'telemetry';
    }
    return array_intersect($codes, ALLOCATION_RESOURCE_CODES) ? 'resource' : 'other';
}

/**
 * What to do with one restriction. $row is the saved placement_alert row (or null), $kind comes from allocation_alert_kind().
 * Returns one of:
 *   open      a new restriction, or one that returned after it was resolved: send a notice, wait for review
 *   keep      the same restriction is still there (pending or accepted): only refresh the details, no notice
 *   resolve   the restriction is gone: close it
 *   nothing   no restriction and none saved
 */
function allocation_alert_next_step(?array $row, string $kind): string
{
    $isRestriction = ($kind === 'resource' || $kind === 'telemetry');
    $isOpen = ($row !== null && $row['state'] !== 'resolved');
    if (!$isRestriction) {
        return $isOpen ? 'resolve' : 'nothing';
    }
    return $isOpen ? 'keep' : 'open';
}

/** One line per resource problem, in words an administrator can act on. */
function allocation_alert_message(array $pair, array $decision, string $link): string
{
    $lines = array();
    $lines[] = 'Game: ' . $pair['game_name'];
    $lines[] = 'Remote agent: ' . $pair['agent_name'] . ($pair['location'] !== '' ? ' (' . $pair['location'] . ')' : '');
    $lines[] = 'Checked for: ' . $pair['slots'] . ' player slot(s), the smallest order';
    $lines[] = 'Why it is restricted: ' . implode('; ', $decision['reasons']);
    $lines[] = 'Requirement of this game: RAM ' . allocation_gb($decision['requested']['ram_bytes']) . ', disk ' . allocation_gb($decision['requested']['disk_bytes']);
    $lines[] = 'In use now: RAM ' . allocation_gb($decision['current']['ram_bytes']) . ', disk ' . allocation_gb($decision['current']['disk_bytes']);
    $lines[] = 'Reserved by open orders: RAM ' . allocation_gb($decision['reserved']['ram_bytes']) . ', disk ' . allocation_gb($decision['reserved']['disk_bytes']);
    $projected = array();
    $allowance = array();
    foreach (ALLOCATION_RESOURCES as $key => $label) {
        $projected[] = $label . ' ' . ($decision['projected_pct'][$key] === null ? '?' : $decision['projected_pct'][$key] . '%');
        $allowance[] = $label . ' ' . $decision['limits'][$key] . '%';
    }
    $lines[] = 'Projected use after install: ' . implode(', ', $projected);
    $lines[] = 'Allowed: ' . implode(', ', $allowance);
    $lines[] = 'Review it here: ' . $link;
    return implode("\n", $lines);
}

/** Where an administrator reviews a restriction: the review table on the Game Catalog, or (game 0, a whole agent) that agent's resource history. */
function allocation_alert_link(int $homeCfgId, int $agentId): string
{
    if ($homeCfgId === 0) {
        return 'home.php?' . http_build_query(array('m' => 'status_history', 'p' => 'chart', 'rhost_id' => $agentId, 'range' => '24h'));
    }
    return 'home.php?' . http_build_query(array('m' => 'billing', 'p' => 'billing', 's' => 'game_catalog')) . '#allocation-review';
}

/* ---------------------------------------------------------------------------
   Notices (the existing notification tables; ntfy is an extra that may be off)
--------------------------------------------------------------------------- */

/** The user ids of all administrators. */
function allocation_alert_admin_ids(mysqli $db, string $prefix): array
{
    $ids = array();
    $result = $db->query("SELECT user_id FROM `{$prefix}users` WHERE users_role = 'admin'");
    while ($result && ($row = $result->fetch_assoc())) {
        $ids[] = (int)$row['user_id'];
    }
    return $ids;
}

/**
 * Puts a notice on every administrator's Notifications page, then tries ntfy. Returns the notification id (0 if it could not be saved).
 * The in-panel notice does not depend on ntfy. A ntfy failure is only logged.
 */
function allocation_send_notice(mysqli $db, string $prefix, string $level, string $subject, string $message): int
{
    $subjectSql = $db->real_escape_string(ntfy_latin1_safe($subject));
    $messageSql = $db->real_escape_string(ntfy_latin1_safe(nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'))));
    $levelSql = $db->real_escape_string($level);
    $db->query("INSERT INTO `{$prefix}notification` (subject, message, level) VALUES ('{$subjectSql}', '{$messageSql}', '{$levelSql}')");
    $notificationId = (int)$db->insert_id;
    if ($notificationId < 1) {
        return 0;
    }
    $adminIds = allocation_alert_admin_ids($db, $prefix);
    foreach ($adminIds as $adminId) {
        $db->query("INSERT INTO `{$prefix}notification_recipients` (user_id, notification_id, status) VALUES ({$adminId}, {$notificationId}, 0)");
    }
    allocation_alert_push($level, $subject, $message, $adminIds);
    return $notificationId;
}

/** Sends the ntfy copy when ntfy is on. Never throws. Needs the panel's own database object, which only the panel config can build. */
function allocation_alert_push(string $level, string $subject, string $message, array $adminIds): void
{
    try {
        global $db_type, $db_host, $db_user, $db_pass, $db_name, $table_prefix, $db_port;
        if (!function_exists('createDatabaseConnection') || !isset($db_host)) {
            return;
        }
        $panelDb = createDatabaseConnection($db_type, $db_host, $db_user, $db_pass, $db_name, $table_prefix, isset($db_port) ? $db_port : null);
        ntfy_push_to_users($panelDb, $adminIds, $subject, $message, $level);
    } catch (Throwable $e) {
        error_log('allocation notice: ntfy push failed: ' . $e->getMessage());
    }
}

/** Marks the active notice as read for every administrator. The notice itself stays in the history. */
function allocation_alert_close_notice(mysqli $db, string $prefix, int $notificationId): void
{
    if ($notificationId > 0) {
        $db->query("UPDATE `{$prefix}notification_recipients` SET status = 1 WHERE notification_id = {$notificationId}");
    }
}

/* ---------------------------------------------------------------------------
   Saved restrictions
--------------------------------------------------------------------------- */

/** Saved restrictions keyed "game:agent:reason". With $agentId only that agent's rows. */
function allocation_alert_rows(mysqli $db, string $prefix, int $agentId = 0): array
{
    $where = $agentId > 0 ? "WHERE remote_server_id = {$agentId}" : '';
    $rows = array();
    $result = $db->query("SELECT * FROM `{$prefix}placement_alert` {$where}");
    while ($result && ($row = $result->fetch_assoc())) {
        $rows[$row['home_cfg_id'] . ':' . $row['remote_server_id'] . ':' . $row['reason_code']] = $row;
    }
    return $rows;
}

function allocation_alert_history(mysqli $db, string $prefix, int $alertId, string $event, int $notificationId, int $userId, int $now): void
{
    $db->query("INSERT INTO `{$prefix}placement_alert_history` (alert_id, happened_at, event, notification_id, user_id, note)
                VALUES ({$alertId}, {$now}, '{$event}', {$notificationId}, {$userId}, '')");
}

/**
 * Applies one step from allocation_alert_next_step() for one game on one agent. $detail is the saved details
 * (decision plus names), $subject and $message the notice text, $level its colour.
 * Returns the step that was applied, so the caller can count them.
 */
function allocation_alert_apply(mysqli $db, string $prefix, ?array $row, string $step, int $homeCfgId, int $agentId, string $reasonCode,
    array $detail, string $level, string $subject, string $message, int $now): string
{
    $detailSql = $db->real_escape_string(json_encode($detail));
    if ($step === 'keep') {
        $db->query("UPDATE `{$prefix}placement_alert` SET last_seen_at = {$now}, details_json = '{$detailSql}'
                    WHERE alert_id = " . (int)$row['alert_id']);
    } elseif ($step === 'open') {
        $notificationId = allocation_send_notice($db, $prefix, $level, $subject, $message);
        if ($row === null) {
            $reasonSql = $db->real_escape_string($reasonCode);
            $db->query("INSERT INTO `{$prefix}placement_alert`
                (home_cfg_id, remote_server_id, reason_code, state, details_json, first_seen_at, last_seen_at, notification_id)
                VALUES ({$homeCfgId}, {$agentId}, '{$reasonSql}', 'pending', '{$detailSql}', {$now}, {$now}, {$notificationId})");
            $alertId = (int)$db->insert_id;
        } else {
            $alertId = (int)$row['alert_id'];
            $db->query("UPDATE `{$prefix}placement_alert` SET state = 'pending', details_json = '{$detailSql}',
                first_seen_at = {$now}, last_seen_at = {$now}, notification_id = {$notificationId},
                reviewed_by = 0, reviewed_at = 0, review_note = '', resolved_at = 0 WHERE alert_id = {$alertId}");
        }
        allocation_alert_history($db, $prefix, $alertId, 'opened', $notificationId, 0, $now);
    } elseif ($step === 'resolve') {
        $alertId = (int)$row['alert_id'];
        $db->query("UPDATE `{$prefix}placement_alert` SET state = 'resolved', resolved_at = {$now}, last_seen_at = {$now} WHERE alert_id = {$alertId}");
        allocation_alert_close_notice($db, $prefix, (int)$row['notification_id']);
        allocation_alert_history($db, $prefix, $alertId, 'resolved', (int)$row['notification_id'], 0, $now);
    }
    return $step;
}

/**
 * Looks at every game sold on one agent (or on all agents when $agentId is 0) and opens, keeps or resolves restrictions.
 * Returns a count of each step taken. Can throw: use allocation_recheck() from the poller and the admin pages.
 */
function allocation_alert_evaluate(mysqli $db, string $prefix, int $agentId = 0, ?int $now = null): array
{
    $now = $now === null ? time() : $now;
    return allocation_alert_process_pairs($db, $prefix, $agentId, allocation_pairs($db, $prefix, $now, $agentId), $now);
}

/** The second half of allocation_alert_evaluate(): $pairs come from allocation_pairs(). Split off so tests can hand in pairs. */
function allocation_alert_process_pairs(mysqli $db, string $prefix, int $agentId, array $allPairs, int $now): array
{
    $counts = array('open' => 0, 'keep' => 0, 'resolve' => 0, 'nothing' => 0);
    $rows = allocation_alert_rows($db, $prefix, $agentId);
    $pairsByAgent = array();
    foreach ($allPairs as $pair) {
        if ($pair['os_reason'] === '') { // the wrong operating system is not a resource restriction
            $pairsByAgent[$pair['agent_id']][] = $pair;
        }
    }
    $agentIds = $agentId > 0 ? array($agentId) : array_keys($pairsByAgent);

    foreach ($agentIds as $thisAgent) {
        $seen = array();
        $badTelemetry = null;
        foreach ($pairsByAgent[$thisAgent] ?? array() as $pair) {
            if ($badTelemetry === null && allocation_alert_kind($pair['decision']) === 'telemetry') {
                $badTelemetry = $pair;
            }
        }

        if ($badTelemetry !== null) {
            // One warning for the whole host instead of one for each game. Game restrictions are left alone until the data is back.
            $pair = $badTelemetry;
            $key = '0:' . $thisAgent . ':telemetry';
            $step = allocation_alert_next_step($rows[$key] ?? null, 'telemetry');
            $subject = 'No reliable resource data for ' . $pair['agent_name'];
            $message = 'Remote agent: ' . $pair['agent_name'] . ($pair['location'] !== '' ? ' (' . $pair['location'] . ')' : '') . "\n"
                . 'Games on this agent cannot be ordered until its readings are back. ' . implode('; ', $pair['decision']['reasons']) . "\n"
                . 'Look at the agent: ' . allocation_alert_link(0, $thisAgent);
            $counts[allocation_alert_apply($db, $prefix, $rows[$key] ?? null, $step, 0, $thisAgent, 'telemetry',
                array('agent_name' => $pair['agent_name'], 'location' => $pair['location'], 'reasons' => $pair['decision']['reasons']),
                'yellow', $subject, $message, $now)]++;
        } else {
            $key = '0:' . $thisAgent . ':telemetry';
            if (isset($rows[$key])) {
                $counts[allocation_alert_apply($db, $prefix, $rows[$key], allocation_alert_next_step($rows[$key], 'ok'), 0, $thisAgent, 'telemetry',
                    array(), 'yellow', '', '', $now)]++;
            }
            foreach ($pairsByAgent[$thisAgent] ?? array() as $pair) {
                $kind = allocation_alert_kind($pair['decision']);
                $key = $pair['home_cfg_id'] . ':' . $thisAgent . ':resources';
                $seen[$key] = true;
                $step = allocation_alert_next_step($rows[$key] ?? null, $kind);
                if ($step === 'nothing') {
                    $counts['nothing']++;
                    continue;
                }
                $subject = $pair['game_name'] . ' cannot be installed on ' . $pair['agent_name'];
                $message = allocation_alert_message($pair, $pair['decision'], allocation_alert_link($pair['home_cfg_id'], $thisAgent));
                $detail = array('game_name' => $pair['game_name'], 'agent_name' => $pair['agent_name'], 'location' => $pair['location'],
                    'slots' => $pair['slots'], 'decision' => $pair['decision']);
                $counts[allocation_alert_apply($db, $prefix, $rows[$key] ?? null, $step, $pair['home_cfg_id'], $thisAgent, 'resources',
                    $detail, 'yellow', $subject, $message, $now)]++;
            }
            // A game that is no longer sold on this agent has nothing left to restrict.
            foreach ($rows as $key => $row) {
                if ((int)$row['remote_server_id'] === $thisAgent && $row['reason_code'] === 'resources' && !isset($seen[$key]) && $row['state'] !== 'resolved') {
                    $counts[allocation_alert_apply($db, $prefix, $row, 'resolve', (int)$row['home_cfg_id'], $thisAgent, $row['reason_code'],
                        array(), 'yellow', '', '', $now)]++;
                }
            }
        }
    }
    return $counts;
}

/**
 * A paid order that cannot be installed: one RED notice for that invoice (not one per retry). Never throws.
 * Kept as a placement_alert row (reason "paid_order_<invoice>") so a retry finds it and stays quiet.
 */
function allocation_paid_order_failed(mysqli $db, string $prefix, int $invoiceId, int $orderId, int $homeCfgId, int $agentId, string $reason): void
{
    try {
        $reasonCode = 'paid_order_' . $invoiceId;
        $row = allocation_alert_rows($db, $prefix, $agentId)[$homeCfgId . ':' . $agentId . ':' . $reasonCode] ?? null;
        if ($row !== null && $row['state'] !== 'resolved') {
            return;
        }
        $subject = 'A paid order cannot be provisioned (invoice ' . $invoiceId . ')';
        $message = "Invoice {$invoiceId}, order {$orderId}, was paid but no game server could be installed.\n"
            . "Remote agent id: {$agentId}\nReason: {$reason}\nReview it here: " . allocation_alert_link($homeCfgId, $agentId);
        allocation_alert_apply($db, $prefix, $row, 'open', $homeCfgId, $agentId, $reasonCode,
            array('invoice_id' => $invoiceId, 'order_id' => $orderId, 'reason' => $reason), 'red', $subject, $message, time());
    } catch (Throwable $e) {
        error_log('allocation paid order notice failed: ' . $e->getMessage());
    }
}

/**
 * The safe entry point: evaluates and never throws. Whatever goes wrong (no table yet, a notice that cannot be
 * saved) is logged and the caller carries on. Returns the step counts, or null after a failure.
 */
function allocation_recheck(mysqli $db, string $prefix, int $agentId = 0): ?array
{
    try {
        return allocation_alert_evaluate($db, $prefix, $agentId);
    } catch (Throwable $e) {
        error_log('allocation recheck failed: ' . $e->getMessage());
        return null;
    }
}

/* ---------------------------------------------------------------------------
   Administrator action
--------------------------------------------------------------------------- */

/**
 * Accepts every pending restriction of one game (the check mark in the review table). The game stays unavailable
 * on those servers until it fits; this only records that an administrator reviewed it and closes the notices.
 * Returns how many restrictions were accepted.
 */
function allocation_alert_accept_game(mysqli $db, string $prefix, int $homeCfgId, int $userId, ?int $now = null): int
{
    $now = $now === null ? time() : $now;
    $accepted = 0;
    foreach (allocation_alert_rows($db, $prefix) as $row) {
        if ((int)$row['home_cfg_id'] !== $homeCfgId || $row['reason_code'] !== 'resources' || $row['state'] !== 'pending') {
            continue;
        }
        $alertId = (int)$row['alert_id'];
        $db->query("UPDATE `{$prefix}placement_alert` SET state = 'accepted', reviewed_by = {$userId}, reviewed_at = {$now}
                    WHERE alert_id = {$alertId}");
        allocation_alert_close_notice($db, $prefix, (int)$row['notification_id']);
        allocation_alert_history($db, $prefix, $alertId, 'accepted', (int)$row['notification_id'], $userId, $now);
        $accepted++;
    }
    return $accepted;
}
