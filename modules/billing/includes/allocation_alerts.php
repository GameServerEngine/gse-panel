<?php
/**
 * Finds resource restrictions before a customer does, and keeps the administrator's review of each one.
 *
 * The status poller calls allocation_recheck() after it stores an agent report. Admin changes call it too.
 * It asks the same allocation decision an order gets (allocation_pairs -> placement_allocation_decide)
 * for every game sold on the agent, at the smallest order size, and keeps one row per game + agent in
 * placement_alert:
 *
 *   pending   a restriction nobody has reviewed. One yellow notice was sent.
 *   accepted  an administrator agrees the game stays unavailable. Nothing is enabled by this.
 *   resolved  the restriction cleared. The row stays as history and is reused if it returns.
 *
 * "Available" has no row state: a game with no open row is available. Every event goes into
 * placement_alert_history. Notices are never deleted; closing one only marks it read for the administrators.
 *
 * A host whose numbers are missing, stale or invalid gets ONE telemetry row (home_cfg_id 0), not one per game.
 */
require_once __DIR__ . '/allocation_admin.php';
require_once __DIR__ . '/../../notifications/ntfy_helpers.php';

// The reason codes (from placement_allocation_decide) that say the machine's numbers cannot be trusted.
const ALLOCATION_TELEMETRY_CODES = array('host_no_data', 'host_stale_data', 'host_not_answering', 'ram_unknown', 'cpu_unknown', 'disk_unknown');
// The reason codes that say a resource is really too full.
const ALLOCATION_RESOURCE_CODES = array('ram_limit', 'cpu_limit', 'disk_limit', 'disk_physical');

/**
 * What kind of problem a decision shows, and a signature that changes only when the restriction changes materially.
 * kind: 'ok', 'telemetry' (bad machine data), 'resource' (too full) or 'other' (not a resource problem, such as an offer that is off).
 * The signature uses the failing reason codes, the allowance percentages and where the requirement came from.
 * It does NOT use utilization numbers, so normal fluctuation never reopens an accepted restriction.
 */
function allocation_alert_classify(array $decision): array
{
    if ($decision['allowed']) {
        return array('kind' => 'ok', 'codes' => array(), 'signature' => '');
    }
    $codes = array_values(array_unique($decision['reason_codes']));
    $telemetry = array_values(array_intersect($codes, ALLOCATION_TELEMETRY_CODES));
    if ($telemetry) {
        sort($telemetry);
        return array('kind' => 'telemetry', 'codes' => $telemetry, 'signature' => md5(json_encode($telemetry)));
    }
    $resource = array_values(array_intersect($codes, ALLOCATION_RESOURCE_CODES));
    if ($resource) {
        sort($resource);
        $policy = array($resource, $decision['limits'], $decision['requirement_source']);
        return array('kind' => 'resource', 'codes' => $resource, 'signature' => md5(json_encode($policy)));
    }
    return array('kind' => 'other', 'codes' => $codes, 'signature' => '');
}

/**
 * What to do with one restriction. $row is the saved placement_alert row (or null), $kind and $signature come from
 * allocation_alert_classify(). Returns one of:
 *   open      a new restriction, or one that returned after it was resolved: reopen it and send a new notice
 *   reopen    an accepted restriction that changed materially: back to pending review and send a new notice
 *   keep      the same restriction is still there: only refresh the details, no notice
 *   resolve   the restriction is gone: close it
 *   nothing   no restriction and none saved
 */
function allocation_alert_next_step(?array $row, string $kind, string $signature): string
{
    $isRestriction = ($kind === 'resource' || $kind === 'telemetry');
    $isOpen = ($row !== null && $row['state'] !== 'resolved');
    if (!$isRestriction) {
        return $isOpen ? 'resolve' : 'nothing';
    }
    if (!$isOpen) {
        return 'open';
    }
    if ($row['state'] === 'accepted' && $row['signature'] !== $signature) {
        return 'reopen';
    }
    return 'keep';
}

/** One line per resource problem, in words an administrator can act on. */
function allocation_alert_message(array $pair, array $decision, string $link): string
{
    $lines = array();
    $lines[] = 'Game: ' . $pair['game_name'];
    $lines[] = 'Remote agent: ' . $pair['agent_name'] . ($pair['location'] !== '' ? ' (' . $pair['location'] . ')' : '');
    $lines[] = 'Checked for: ' . $pair['slots'] . ' player slot(s), the smallest order';
    $lines[] = 'Why it is restricted: ' . implode('; ', $decision['reasons']);
    $lines[] = 'Requirement of this game: RAM ' . allocation_gb($decision['requested']['ram_bytes']) . ', CPU ' . $decision['requested']['cpu_cores']
        . ', disk ' . allocation_gb($decision['requested']['disk_bytes']);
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

/** The Game Catalog page for one game with the agent section open. Game 0 (a whole agent) goes to the restriction list for that agent. */
function allocation_alert_link(int $homeCfgId, int $agentId): string
{
    if ($homeCfgId === 0) {
        return 'home.php?' . http_build_query(array('m' => 'billing', 'p' => 'billing', 's' => 'game_catalog', 'f_agent' => $agentId, 'f_status' => 'pending')) . '#allocation-dashboard';
    }
    return 'home.php?' . http_build_query(array('m' => 'billing', 'p' => 'billing', 's' => 'game_catalog', 'home_cfg_id' => $homeCfgId, 'agent' => $agentId)) . '#allocation';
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

function allocation_alert_history(mysqli $db, string $prefix, int $alertId, string $event, int $notificationId, int $userId, string $note, int $now): void
{
    $noteSql = $db->real_escape_string(substr($note, 0, 500));
    $db->query("INSERT INTO `{$prefix}placement_alert_history` (alert_id, happened_at, event, notification_id, user_id, note)
                VALUES ({$alertId}, {$now}, '{$event}', {$notificationId}, {$userId}, '{$noteSql}')");
}

/**
 * Applies one step from allocation_alert_next_step() for one game on one agent. $found is the classification, $detail the
 * saved details (decision plus names), $subject and $message the notice text, $level its colour.
 * Returns the step that was applied, so the caller can count them.
 */
function allocation_alert_apply(mysqli $db, string $prefix, ?array $row, string $step, int $homeCfgId, int $agentId, string $reasonCode,
    string $signature, array $detail, string $level, string $subject, string $message, int $now): string
{
    $detailSql = $db->real_escape_string(json_encode($detail));
    $signatureSql = $db->real_escape_string($signature);
    if ($step === 'keep') {
        $db->query("UPDATE `{$prefix}placement_alert` SET last_seen_at = {$now}, details_json = '{$detailSql}', signature = '{$signatureSql}'
                    WHERE alert_id = " . (int)$row['alert_id']);
    } elseif ($step === 'open' || $step === 'reopen') {
        $notificationId = allocation_send_notice($db, $prefix, $level, $subject, $message);
        if ($row === null) {
            $reasonSql = $db->real_escape_string($reasonCode);
            $db->query("INSERT INTO `{$prefix}placement_alert`
                (home_cfg_id, remote_server_id, reason_code, state, signature, details_json, first_seen_at, last_seen_at, notification_id)
                VALUES ({$homeCfgId}, {$agentId}, '{$reasonSql}', 'pending', '{$signatureSql}', '{$detailSql}', {$now}, {$now}, {$notificationId})");
            $alertId = (int)$db->insert_id;
        } else {
            $alertId = (int)$row['alert_id'];
            $db->query("UPDATE `{$prefix}placement_alert` SET state = 'pending', signature = '{$signatureSql}', details_json = '{$detailSql}',
                first_seen_at = CASE WHEN state = 'resolved' THEN {$now} ELSE first_seen_at END, last_seen_at = {$now}, notification_id = {$notificationId},
                reviewed_by = 0, reviewed_at = 0, review_note = '', resolved_at = 0 WHERE alert_id = {$alertId}");
        }
        allocation_alert_history($db, $prefix, $alertId, $step === 'open' ? 'opened' : 'reopened', $notificationId, 0, '', $now);
    } elseif ($step === 'resolve') {
        $alertId = (int)$row['alert_id'];
        $db->query("UPDATE `{$prefix}placement_alert` SET state = 'resolved', resolved_at = {$now}, last_seen_at = {$now} WHERE alert_id = {$alertId}");
        allocation_alert_close_notice($db, $prefix, (int)$row['notification_id']);
        allocation_alert_history($db, $prefix, $alertId, 'resolved', (int)$row['notification_id'], 0, '', $now);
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
    return allocation_alert_process_pairs($db, $prefix, $agentId, allocation_pairs($db, $prefix, array(), 0, $now, $agentId), $now);
}

/** The second half of allocation_alert_evaluate(): $pairs come from allocation_pairs(). Split off so tests can hand in pairs. */
function allocation_alert_process_pairs(mysqli $db, string $prefix, int $agentId, array $allPairs, int $now): array
{
    $counts = array('open' => 0, 'reopen' => 0, 'keep' => 0, 'resolve' => 0, 'nothing' => 0);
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
            $found = allocation_alert_classify($pair['decision']);
            if ($found['kind'] === 'telemetry' && $badTelemetry === null) {
                $badTelemetry = array($pair, $found);
            }
        }

        if ($badTelemetry !== null) {
            // One warning for the whole host instead of one for each game. Game restrictions are left alone until the data is back.
            list($pair, $found) = $badTelemetry;
            $key = '0:' . $thisAgent . ':telemetry';
            $step = allocation_alert_next_step($rows[$key] ?? null, 'telemetry', $found['signature']);
            $link = allocation_alert_link(0, $thisAgent);
            $subject = 'Yellow: no reliable resource data for ' . $pair['agent_name'];
            $message = 'Remote agent: ' . $pair['agent_name'] . ($pair['location'] !== '' ? ' (' . $pair['location'] . ')' : '') . "\n"
                . 'Games on this agent cannot be ordered until its readings are back. ' . implode('; ', $pair['decision']['reasons']) . "\n"
                . 'Look at the agent: ' . $link;
            $counts[allocation_alert_apply($db, $prefix, $rows[$key] ?? null, $step, 0, $thisAgent, 'telemetry', $found['signature'],
                array('agent_name' => $pair['agent_name'], 'location' => $pair['location'], 'codes' => $found['codes'], 'reasons' => $pair['decision']['reasons']),
                'yellow', $subject, $message, $now)]++;
        } else {
            $key = '0:' . $thisAgent . ':telemetry';
            if (isset($rows[$key])) {
                $counts[allocation_alert_apply($db, $prefix, $rows[$key], allocation_alert_next_step($rows[$key], 'ok', ''), 0, $thisAgent, 'telemetry', '', array(), 'yellow', '', '', $now)]++;
            }
            foreach ($pairsByAgent[$thisAgent] ?? array() as $pair) {
                $found = allocation_alert_classify($pair['decision']);
                $key = $pair['home_cfg_id'] . ':' . $thisAgent . ':resources';
                $seen[$key] = true;
                $step = allocation_alert_next_step($rows[$key] ?? null, $found['kind'], $found['signature']);
                if ($step === 'nothing') {
                    $counts['nothing']++;
                    continue;
                }
                $link = allocation_alert_link($pair['home_cfg_id'], $thisAgent);
                $subject = 'Yellow: ' . $pair['game_name'] . ' cannot be installed on ' . $pair['agent_name'];
                $message = allocation_alert_message($pair, $pair['decision'], $link);
                $detail = array('game_name' => $pair['game_name'], 'agent_name' => $pair['agent_name'], 'location' => $pair['location'],
                    'slots' => $pair['slots'], 'codes' => $found['codes'], 'decision' => $pair['decision']);
                $counts[allocation_alert_apply($db, $prefix, $rows[$key] ?? null, $step, $pair['home_cfg_id'], $thisAgent, 'resources',
                    $found['signature'], $detail, 'yellow', $subject, $message, $now)]++;
            }
            // A game that is no longer sold on this agent has nothing left to restrict.
            foreach ($rows as $key => $row) {
                if ((int)$row['remote_server_id'] === $thisAgent && $row['reason_code'] === 'resources' && !isset($seen[$key]) && $row['state'] !== 'resolved') {
                    $counts[allocation_alert_apply($db, $prefix, $row, 'resolve', (int)$row['home_cfg_id'], $thisAgent, $row['reason_code'], '', array(), 'yellow', '', '', $now)]++;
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
        $subject = 'Red: a paid order cannot be provisioned (invoice ' . $invoiceId . ')';
        $message = "Invoice {$invoiceId}, order {$orderId}, was paid but no game server could be installed.\n"
            . "Remote agent id: {$agentId}\nReason: {$reason}\nReview it here: " . allocation_alert_link($homeCfgId, $agentId);
        allocation_alert_apply($db, $prefix, $row, 'open', $homeCfgId, $agentId, $reasonCode, md5($reason),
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
   Administrator actions
--------------------------------------------------------------------------- */

/**
 * Accept Restriction. The game stays unavailable; this only records that an administrator reviewed it and stops
 * the notice. Only a pending restriction can be accepted. Returns an error text or ''.
 */
function allocation_alert_accept(mysqli $db, string $prefix, int $homeCfgId, int $agentId, int $userId, string $note, ?int $now = null): string
{
    $now = $now === null ? time() : $now;
    $row = allocation_alert_rows($db, $prefix, $agentId)[$homeCfgId . ':' . $agentId . ':' . ($homeCfgId === 0 ? 'telemetry' : 'resources')] ?? null;
    if ($row === null || $row['state'] !== 'pending') {
        return 'There is no restriction waiting for review here.';
    }
    $noteSql = $db->real_escape_string(substr(trim($note), 0, 500));
    $alertId = (int)$row['alert_id'];
    $db->query("UPDATE `{$prefix}placement_alert` SET state = 'accepted', reviewed_by = {$userId}, reviewed_at = {$now}, review_note = '{$noteSql}'
                WHERE alert_id = {$alertId}");
    allocation_alert_close_notice($db, $prefix, (int)$row['notification_id']);
    allocation_alert_history($db, $prefix, $alertId, 'accepted', (int)$row['notification_id'], $userId, $note, $now);
    return '';
}

/** Adds 'review' (available, pending or accepted) to each pair, from the saved restrictions. */
function allocation_add_review_state(mysqli $db, string $prefix, array $pairs): array
{
    $rows = allocation_alert_rows($db, $prefix);
    foreach ($pairs as $index => $pair) {
        $own = $rows[$pair['home_cfg_id'] . ':' . $pair['agent_id'] . ':resources'] ?? null;
        $host = $rows['0:' . $pair['agent_id'] . ':telemetry'] ?? null;
        $row = ($own !== null && $own['state'] !== 'resolved') ? $own : $host;
        $state = ($row !== null && $row['state'] !== 'resolved') ? $row['state'] : 'pending';
        $pairs[$index]['review'] = $pair['decision']['allowed'] ? 'available' : $state;
    }
    return $pairs;
}

/** The review rows for one game, keyed by agent id, for the Game Catalog page. Open ones only. */
function allocation_alert_open_for_game(mysqli $db, string $prefix, int $homeCfgId): array
{
    $found = array();
    foreach (allocation_alert_rows($db, $prefix) as $row) {
        if ((int)$row['home_cfg_id'] === $homeCfgId && $row['state'] !== 'resolved') {
            $found[(int)$row['remote_server_id']] = $row;
        }
    }
    return $found;
}
