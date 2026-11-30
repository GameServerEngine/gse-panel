<?php
/**
 * Resource allocation settings for the Game Catalog page: reading and saving the forms, and working out
 * what every game would get on every agent (now, and with changes the administrator has not saved yet).
 * No HTML here. The page is admin_catalog.php and allocation_view.php.
 *
 * The answer always comes from placement_allocation_decide() (placement_estimate.php). This file only
 * gathers the saved settings, swaps in proposed ones when previewing, and asks that same function.
 *
 * Saved in two tables:
 *   placement_limits        allowances: how full an agent may get (remote_server_id 0 or home_cfg_id 0 = all)
 *   placement_requirements  what a game needs (home_cfg_id 0 = the fallback for games of unknown family)
 */
require_once __DIR__ . '/catalog_admin.php';
require_once __DIR__ . '/catalog_os.php';
require_once __DIR__ . '/placement_estimate.php';
require_once __DIR__ . '/storefront_locations.php';

const ALLOCATION_RESOURCES = array('cpu' => 'CPU', 'ram' => 'RAM', 'disk' => 'Disk');
const ALLOCATION_REQUIREMENT_FIELDS = array(
    'ram_base_mb' => 'Base RAM (MB)',
    'ram_slot_mb' => 'RAM per player slot (MB)',
    'cpu_base' => 'Base CPU (cores)',
    'cpu_slot' => 'CPU per player slot (cores)',
    'disk_gb' => 'Installed disk (GB)',
    'staging_gb' => 'Install and update staging (GB)',
);

/** A time as US Central text, for example "2026-11-30 14:05 CST". */
function allocation_central_time(int $timestamp): string
{
    if ($timestamp <= 0) {
        return 'never';
    }
    $time = new DateTime('@' . $timestamp);
    $time->setTimezone(new DateTimeZone('America/Chicago'));
    return $time->format('Y-m-d H:i T');
}

/** "6.51 GB" from bytes, or "unknown". */
function allocation_gb($bytes): string
{
    return $bytes === null ? 'unknown' : number_format((float)$bytes / 1073741824, 2, '.', '') . ' GB';
}

/* ---------------------------------------------------------------------------
   Reading forms
--------------------------------------------------------------------------- */

/** One percent from a form. Returns null for empty or "inherit", a whole number 1 to 100, or false when it is not valid. */
function allocation_parse_percent($raw)
{
    $raw = trim((string)$raw);
    if ($raw === '' || strtolower($raw) === 'inherit') {
        return null;
    }
    if (!ctype_digit($raw) || (int)$raw < 1 || (int)$raw > 100) {
        return false;
    }
    return (int)$raw;
}

/**
 * Reads cpu, ram and disk allowances named "<field>_cpu" and so on. A ticked "<field>_cpu_inherit" box means Inherit.
 * Returns array(values, error). Each value is a percent or null (Inherit).
 */
function allocation_read_limits(array $post, string $field): array
{
    $values = array();
    foreach (ALLOCATION_RESOURCES as $key => $label) {
        if (!empty($post[$field . '_' . $key . '_inherit'])) {
            $values[$key] = null;
            continue;
        }
        $percent = allocation_parse_percent($post[$field . '_' . $key] ?? '');
        if ($percent === false) {
            return array(array(), $label . ' allowance must be a whole number from 1 to 100.');
        }
        $values[$key] = $percent;
    }
    return array($values, '');
}

/**
 * Reads a requirements form: "<field>_mode" and one box per field in ALLOCATION_REQUIREMENT_FIELDS.
 * An empty box means "use the default". Returns array(row, error).
 */
function allocation_read_requirements(array $post, string $field): array
{
    $mode = (string)($post[$field . '_mode'] ?? 'default');
    if (!in_array($mode, array('default', 'manual', 'measured'), true)) {
        return array(array(), 'The requirement mode is not valid.');
    }
    $row = array('mode' => $mode);
    foreach (ALLOCATION_REQUIREMENT_FIELDS as $key => $label) {
        $raw = trim((string)($post[$field . '_' . $key] ?? ''));
        if ($raw === '') {
            $row[$key] = null;
        } elseif (!is_numeric($raw) || (float)$raw < 0 || (float)$raw > 1000000) {
            return array(array(), $label . ' must be a number of 0 or more.');
        } else {
            $row[$key] = (float)$raw;
        }
    }
    return array($row, '');
}

/* ---------------------------------------------------------------------------
   Saving
--------------------------------------------------------------------------- */

/** Saves one allowance row. All three Inherit removes the row. $agentId or $homeCfgId 0 means "every". */
function allocation_save_limits(mysqli $db, string $prefix, int $agentId, int $homeCfgId, array $values): void
{
    if ($values['cpu'] === null && $values['ram'] === null && $values['disk'] === null) {
        catalog_admin_run($db, "DELETE FROM `{$prefix}placement_limits` WHERE remote_server_id = ? AND home_cfg_id = ?", 'ii', array($agentId, $homeCfgId));
        return;
    }
    catalog_admin_run(
        $db,
        "INSERT INTO `{$prefix}placement_limits` (remote_server_id, home_cfg_id, cpu_pct, ram_pct, disk_pct, updated_at)
         VALUES (?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE cpu_pct = VALUES(cpu_pct), ram_pct = VALUES(ram_pct), disk_pct = VALUES(disk_pct), updated_at = VALUES(updated_at)",
        'iiiiii',
        array($agentId, $homeCfgId, $values['cpu'], $values['ram'], $values['disk'], time())
    );
}

/** Saves a game's requirement row (home_cfg_id 0 is the general fallback). */
function allocation_save_requirements(mysqli $db, string $prefix, int $homeCfgId, array $row): void
{
    catalog_admin_run(
        $db,
        "INSERT INTO `{$prefix}placement_requirements`
            (home_cfg_id, mode, ram_base_mb, ram_slot_mb, cpu_base, cpu_slot, disk_gb, staging_gb, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE mode = VALUES(mode), ram_base_mb = VALUES(ram_base_mb), ram_slot_mb = VALUES(ram_slot_mb),
            cpu_base = VALUES(cpu_base), cpu_slot = VALUES(cpu_slot), disk_gb = VALUES(disk_gb),
            staging_gb = VALUES(staging_gb), updated_at = VALUES(updated_at)",
        'isddddddi',
        array($homeCfgId, $row['mode'], $row['ram_base_mb'], $row['ram_slot_mb'], $row['cpu_base'], $row['cpu_slot'],
            $row['disk_gb'], $row['staging_gb'], time())
    );
}

/** Reset to defaults: the game goes back to its family guess (or the general fallback). */
function allocation_reset_requirements(mysqli $db, string $prefix, int $homeCfgId): void
{
    catalog_admin_run($db, "DELETE FROM `{$prefix}placement_requirements` WHERE home_cfg_id = ?", 'i', array($homeCfgId));
}

/* ---------------------------------------------------------------------------
   Working out the result
--------------------------------------------------------------------------- */

/** All saved allowance rows keyed "agent:game" (0 = every), each array(cpu, ram, disk). One query for the whole page. */
function allocation_all_limit_rows(mysqli $db, string $prefix): array
{
    $rows = array();
    foreach (catalog_admin_rows($db, "SELECT remote_server_id, home_cfg_id, cpu_pct, ram_pct, disk_pct FROM `{$prefix}placement_limits`") as $row) {
        $rows[(int)$row['remote_server_id'] . ':' . (int)$row['home_cfg_id']] = array(
            'cpu' => $row['cpu_pct'], 'ram' => $row['ram_pct'], 'disk' => $row['disk_pct']);
    }
    return $rows;
}

/** All saved requirement rows keyed by home_cfg_id (0 = general fallback). */
function allocation_all_requirement_rows(mysqli $db, string $prefix): array
{
    $rows = array();
    foreach (catalog_admin_rows($db, "SELECT * FROM `{$prefix}placement_requirements`") as $row) {
        $rows[(int)$row['home_cfg_id']] = $row;
    }
    return $rows;
}

/** The approved measured numbers keyed by home_cfg_id (only games with an approval). */
function allocation_all_measured_rows(mysqli $db, string $prefix): array
{
    $rows = array();
    try {
        foreach (catalog_admin_rows($db, "SELECT * FROM `{$prefix}placement_measured` WHERE approved_at > 0") as $row) {
            $rows[(int)$row['home_cfg_id']] = $row;
        }
    } catch (Throwable $e) {
        // no measured table yet: nothing is approved
    }
    return $rows;
}

/**
 * The answer for one game on one agent. $limitRows is all allowance rows, $requirementRows all requirement rows
 * (both as returned above, with any proposed changes already put in). Same maths as an order gets.
 */
function allocation_decide_pair(?array $sample, array $held, string $gameKey, int $homeCfgId, int $agentId, int $slots,
    array $requirementRows, array $limitRows, array $global, int $now, array $measuredRows = array()): array
{
    $demand = placement_effective_demand($gameKey, $slots, $requirementRows[$homeCfgId] ?? null, $requirementRows[0] ?? null,
        $measuredRows[$homeCfgId] ?? null);
    $limits = placement_resolve_limits(
        $global,
        $limitRows['0:' . $homeCfgId] ?? null,
        $limitRows[$agentId . ':0'] ?? null,
        $limitRows[$agentId . ':' . $homeCfgId] ?? null
    );
    return placement_allocation_decide($sample, $demand, $held, $limits, $now);
}

/**
 * Puts proposed (not yet saved) settings over the saved ones. $changes may hold:
 * global (cpu, ram, disk), limits ("agent:game" => cpu, ram, disk, or null to remove) and requirements (home_cfg_id => row, or null to reset).
 */
function allocation_apply_changes(array $changes, array &$limitRows, array &$requirementRows, array &$global): void
{
    if (isset($changes['global'])) {
        $global = $changes['global'];
    }
    foreach ($changes['limits'] ?? array() as $key => $values) {
        if ($values === null || ($values['cpu'] === null && $values['ram'] === null && $values['disk'] === null)) {
            unset($limitRows[$key]);
        } else {
            $limitRows[$key] = $values;
        }
    }
    foreach ($changes['requirements'] ?? array() as $homeCfgId => $row) {
        if ($row === null) {
            unset($requirementRows[$homeCfgId]);
        } else {
            $requirementRows[$homeCfgId] = $row;
        }
    }
}

/**
 * One entry for each game on each agent: game, agent, location, slots used for the check, OS problem and the decision.
 * Without $onlyGame only games that are sold (have an offer) are listed. With $onlyGame that game is listed on every agent.
 * $changes (see allocation_apply_changes) previews unsaved settings. With $onlyAgent only that agent is looked at.
 */
function allocation_pairs(mysqli $db, string $prefix, array $changes = array(), int $onlyGame = 0, ?int $now = null, int $onlyAgent = 0): array
{
    $now = $now === null ? time() : $now;
    $global = storefront_load_headroom($db, $prefix);
    $limitRows = allocation_all_limit_rows($db, $prefix);
    $requirementRows = allocation_all_requirement_rows($db, $prefix);
    $measuredRows = allocation_all_measured_rows($db, $prefix);
    allocation_apply_changes($changes, $limitRows, $requirementRows, $global);

    $readings = array();
    $agents = array();
    foreach (catalog_admin_agents($db, $prefix) as $agent) {
        $agentId = (int)$agent['remote_server_id'];
        if ($onlyAgent > 0 && $agentId !== $onlyAgent) {
            continue;
        }
        $agents[$agentId] = $agent;
        $heldResult = placement_load_held($db, $prefix, $agentId, 0, 0, 0, false);
        $readings[$agentId] = array('sample' => placement_load_sample($db, $prefix, $agentId), 'held' => $heldResult[0]);
    }

    $where = $onlyGame > 0 ? "ch.home_cfg_id = {$onlyGame}" : "co.enabled = 1";
    $sql = "SELECT ch.home_cfg_id, ch.game_key, ch.game_name, ch.home_cfg_file, co.remote_server_id, co.slot_min_qty
            FROM `{$prefix}config_homes` ch LEFT JOIN `{$prefix}catalog_offer` co ON co.home_cfg_id = ch.home_cfg_id
            WHERE {$where} ORDER BY ch.game_name";
    $games = array();
    foreach (catalog_admin_rows($db, $sql) as $row) {
        $games[(int)$row['home_cfg_id']]['info'] = $row;
        if ($row['remote_server_id'] !== null) {
            $games[(int)$row['home_cfg_id']]['slots'][(int)$row['remote_server_id']] = max(1, (int)$row['slot_min_qty']);
        }
    }

    $pairs = array();
    foreach ($games as $homeCfgId => $game) {
        $info = $game['info'];
        $agentIds = $onlyGame > 0 ? array_keys($agents) : array_keys($game['slots'] ?? array());
        foreach ($agentIds as $agentId) {
            if (!isset($agents[$agentId])) {
                continue;
            }
            $agent = $agents[$agentId];
            $slots = $game['slots'][$agentId] ?? 1; // the smallest order decides general availability
            $osReason = catalog_offer_os_reason(array('home_cfg_file' => $info['home_cfg_file'], 'server_os' => $agent['server_os']));
            $mode = (string)($requirementRows[$homeCfgId]['mode'] ?? 'default');
            $pairs[] = array(
                'home_cfg_id' => $homeCfgId, 'game_name' => (string)$info['game_name'], 'game_key' => (string)$info['game_key'],
                'agent_id' => $agentId, 'agent_name' => (string)$agent['remote_server_name'],
                'location' => (string)($agent['city_name'] ?? ''), 'slots' => $slots,
                'sold' => isset($game['slots'][$agentId]), 'os_reason' => $osReason, 'mode' => $mode,
                'decision' => allocation_decide_pair($readings[$agentId]['sample'], $readings[$agentId]['held'], (string)$info['game_key'],
                    $homeCfgId, $agentId, $slots, $requirementRows, $limitRows, $global, $now, $measuredRows),
            );
        }
    }
    return $pairs;
}

/** The numbers for the top of the page, from allocation_pairs(): how many games are open, restricted, on which requirement source. */
function allocation_summary(array $pairs): array
{
    $open = array();
    $restricted = array();
    $modes = array('default' => array(), 'manual' => array(), 'measured' => array());
    $badAgents = array();
    foreach ($pairs as $pair) {
        if ($pair['os_reason'] !== '') {
            continue; // the wrong operating system is not a resource restriction
        }
        $modes[$pair['mode']][$pair['home_cfg_id']] = true;
        if ($pair['decision']['allowed']) {
            $open[$pair['home_cfg_id']] = true;
        } else {
            $restricted[$pair['home_cfg_id']] = true;
        }
        if (in_array($pair['decision']['confidence'], array('stale', 'incomplete', 'none'), true)) {
            $badAgents[$pair['agent_id']] = true;
        }
    }
    return array(
        'available' => count($open),
        'restricted' => count($restricted),
        'pending_review' => count(array_filter($pairs, function ($pair) {
            return $pair['os_reason'] === '' && !$pair['decision']['allowed'] && ($pair['review'] ?? '') !== 'accepted';
        })),
        'accepted' => count(array_filter($pairs, function ($pair) {
            return $pair['os_reason'] === '' && !$pair['decision']['allowed'] && ($pair['review'] ?? '') === 'accepted';
        })),
        'bad_agents' => count($badAgents),
        'default_games' => count($modes['default']),
        'manual_games' => count($modes['manual']),
        'measured_games' => count($modes['measured']),
    );
}

/** Keeps the restriction rows that match the dashboard filters (game text, agent id, location, resource, status). */
function allocation_filter_pairs(array $pairs, array $filters): array
{
    $out = array();
    foreach ($pairs as $pair) {
        $decision = $pair['decision'];
        if ($pair['os_reason'] !== '') {
            continue;
        }
        $accepted = ($pair['review'] ?? '') === 'accepted';
        if ($filters['status'] === 'available' && !$decision['allowed']) {
            continue;
        }
        if ($filters['status'] === 'pending' && ($decision['allowed'] || $accepted)) {
            continue;
        }
        if ($filters['status'] === 'accepted' && ($decision['allowed'] || !$accepted)) {
            continue;
        }
        if ($filters['game'] !== '' && stripos($pair['game_name'], $filters['game']) === false) {
            continue;
        }
        if ($filters['agent'] > 0 && $pair['agent_id'] !== $filters['agent']) {
            continue;
        }
        if ($filters['location'] !== '' && $pair['location'] !== $filters['location']) {
            continue;
        }
        if ($filters['resource'] !== '' && !in_array($filters['resource'], array_column($decision['failures'], 'resource'), true)) {
            continue;
        }
        $out[] = $pair;
    }
    return $out;
}

/* ---------------------------------------------------------------------------
   Proposed changes from a form (used for both Preview and Save, so they always agree)
--------------------------------------------------------------------------- */

/** True when every box of a requirement row is empty and the mode is default: the row says nothing. */
function allocation_requirement_is_blank(array $row): bool
{
    foreach (ALLOCATION_REQUIREMENT_FIELDS as $key => $label) {
        if ($row[$key] !== null) {
            return false;
        }
    }
    return $row['mode'] === 'default';
}

/**
 * Changes from the game page: the game's requirements ("req_..."), the game's allowance ("game_...")
 * and the game-on-agent allowances ("pair<agent id>_..."). Returns array(changes, error).
 */
function allocation_game_changes(array $post, int $homeCfgId, array $agentIds): array
{
    list($requirement, $error) = allocation_read_requirements($post, 'req');
    if ($error !== '') {
        return array(array(), $error);
    }
    list($gameLimits, $error) = allocation_read_limits($post, 'game');
    if ($error !== '') {
        return array(array(), $error);
    }
    $changes = array(
        'requirements' => array($homeCfgId => allocation_requirement_is_blank($requirement) ? null : $requirement),
        'limits' => array('0:' . $homeCfgId => $gameLimits),
    );
    foreach ($agentIds as $agentId) {
        list($pairLimits, $error) = allocation_read_limits($post, 'pair' . $agentId);
        if ($error !== '') {
            return array(array(), $error);
        }
        $changes['limits'][$agentId . ':' . $homeCfgId] = $pairLimits;
    }
    return array($changes, '');
}

/** Changes from the list page: global allowances ("global_..."), the fallback requirement ("fallback_...") and each agent's allowance ("agent<id>_..."). */
function allocation_global_changes(array $post, array $agentIds): array
{
    // The global allowances have no Inherit: they are what everything else inherits.
    $global = array();
    foreach (ALLOCATION_RESOURCES as $key => $label) {
        $percent = allocation_parse_percent($post['global_' . $key] ?? '');
        if ($percent === false || $percent === null) {
            return array(array(), $label . ' global allowance must be a whole number from 1 to 100.');
        }
        $global[$key] = $percent;
    }
    list($fallback, $error) = allocation_read_requirements($post, 'fallback');
    if ($error !== '') {
        return array(array(), $error);
    }
    $fallback['mode'] = 'default';
    $changes = array('global' => $global, 'requirements' => array(0 => allocation_requirement_is_blank($fallback) ? null : $fallback), 'limits' => array());
    foreach ($agentIds as $agentId) {
        list($agentLimits, $error) = allocation_read_limits($post, 'agent' . $agentId);
        if ($error !== '') {
            return array(array(), $error);
        }
        $changes['limits'][$agentId . ':0'] = $agentLimits;
    }
    return array($changes, '');
}

/** Writes changes from allocation_game_changes() or allocation_global_changes(). Returns an error text or ''. */
function allocation_save_changes(mysqli $db, string $prefix, array $changes): string
{
    try {
        if (isset($changes['global'])) {
            $error = catalog_admin_save_headroom($db, $prefix, $changes['global']['cpu'], $changes['global']['ram'], $changes['global']['disk']);
            if ($error !== '') {
                return $error;
            }
        }
        foreach ($changes['requirements'] ?? array() as $homeCfgId => $row) {
            if ($row === null) {
                allocation_reset_requirements($db, $prefix, (int)$homeCfgId);
            } else {
                allocation_save_requirements($db, $prefix, (int)$homeCfgId, $row);
            }
        }
        foreach ($changes['limits'] ?? array() as $key => $values) {
            list($agentId, $homeCfgId) = array_map('intval', explode(':', (string)$key));
            allocation_save_limits($db, $prefix, $agentId, $homeCfgId, $values);
        }
    } catch (Throwable $e) {
        return 'The allocation settings were not saved: ' . $e->getMessage();
    }
    return '';
}
