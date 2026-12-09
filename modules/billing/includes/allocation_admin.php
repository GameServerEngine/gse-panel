<?php
/**
 * Resource allocation settings for the Game Catalog page: reading and saving the allowance form, saving a game's
 * requirement, and working out what every game gets on every agent. No HTML here. The page is admin_catalog.php
 * and allocation_view.php.
 *
 * Only RAM and disk decide. The answer always comes from placement_allocation_decide() (placement_estimate.php);
 * this file gathers the saved settings and asks that same function.
 *
 * Saved in:
 *   billing_config '__global__'  the global RAM and disk allowance (headroom_ram_pct, headroom_disk_pct)
 *   placement_limits             one row per agent with its own RAM and disk allowance (NULL = use the global one)
 *   placement_requirements       what a game needs (one row per game; unknown games use the bundled general fallback)
 */
require_once __DIR__ . '/catalog_admin.php';
require_once __DIR__ . '/catalog_os.php';
require_once __DIR__ . '/placement_estimate.php';
require_once __DIR__ . '/storefront_locations.php';

const ALLOCATION_RESOURCES = array('ram' => 'RAM', 'disk' => 'Disk');

/** "6.51 GB" from bytes, or "unknown". */
function allocation_gb($bytes): string
{
    return $bytes === null ? 'unknown' : number_format((float)$bytes / 1073741824, 2, '.', '') . ' GB';
}

/* ---------------------------------------------------------------------------
   Allowances: global and per agent
--------------------------------------------------------------------------- */

/** One percent from a form. Returns null for empty (use the global number), a whole number 1 to 100, or false when it is not valid. */
function allocation_parse_percent($raw)
{
    $raw = trim((string)$raw);
    if ($raw === '') {
        return null;
    }
    if (!ctype_digit($raw) || (int)$raw < 1 || (int)$raw > 100) {
        return false;
    }
    return (int)$raw;
}

/**
 * Reads the allowance form: the global numbers ("headroom_ram_pct", "headroom_disk_pct") and each agent's
 * ("agent<id>_ram", "agent<id>_disk", empty = use the global number).
 * Returns array(global, agents, error). agents is agent id => array(ram, disk).
 */
function allocation_read_allowances(array $post, array $agentIds): array
{
    $global = catalog_read_headroom($post);
    if ($global === null) {
        return array(array(), array(), 'The global RAM and disk allowances must be whole numbers from 1 to 100.');
    }
    $agents = array();
    foreach ($agentIds as $agentId) {
        foreach (ALLOCATION_RESOURCES as $key => $label) {
            $percent = allocation_parse_percent($post['agent' . $agentId . '_' . $key] ?? '');
            if ($percent === false) {
                return array(array(), array(), 'The ' . $label . ' allowance of agent #' . $agentId . ' must be empty or a whole number from 1 to 100.');
            }
            $agents[$agentId][$key] = $percent;
        }
    }
    return array($global, $agents, '');
}

/** Saves one agent's allowance row. Both empty removes the row. */
function allocation_save_agent_limits(mysqli $db, string $prefix, int $agentId, array $values): void
{
    if ($values['ram'] === null && $values['disk'] === null) {
        catalog_admin_run($db, "DELETE FROM `{$prefix}placement_limits` WHERE remote_server_id = ?", 'i', array($agentId));
        return;
    }
    catalog_admin_run(
        $db,
        "INSERT INTO `{$prefix}placement_limits` (remote_server_id, ram_pct, disk_pct, updated_at) VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE ram_pct = VALUES(ram_pct), disk_pct = VALUES(disk_pct), updated_at = VALUES(updated_at)",
        'iiii',
        array($agentId, $values['ram'], $values['disk'], time())
    );
}

/** Saves the global allowance and every agent's allowance (values from allocation_read_allowances). Returns an error text or ''. */
function allocation_save_allowances(mysqli $db, string $prefix, array $global, array $agents): string
{
    $error = catalog_admin_save_headroom($db, $prefix, $global['ram'], $global['disk']);
    if ($error !== '') {
        return $error;
    }
    try {
        foreach ($agents as $agentId => $values) {
            allocation_save_agent_limits($db, $prefix, (int)$agentId, $values);
        }
    } catch (Throwable $e) {
        return 'The allowances were not saved: ' . $e->getMessage();
    }
    return '';
}

/** All saved agent allowance rows keyed by agent id, each array(ram, disk). */
function allocation_all_limit_rows(mysqli $db, string $prefix): array
{
    $rows = array();
    foreach (catalog_admin_rows($db, "SELECT remote_server_id, ram_pct, disk_pct FROM `{$prefix}placement_limits`") as $row) {
        $rows[(int)$row['remote_server_id']] = array('ram' => $row['ram_pct'], 'disk' => $row['disk_pct']);
    }
    return $rows;
}

/* ---------------------------------------------------------------------------
   A game's requirement (RAM and disk)
--------------------------------------------------------------------------- */

/** All saved requirement rows keyed by home_cfg_id. */
function allocation_all_requirement_rows(mysqli $db, string $prefix): array
{
    $rows = array();
    foreach (catalog_admin_rows($db, "SELECT * FROM `{$prefix}placement_requirements`") as $row) {
        $rows[(int)$row['home_cfg_id']] = $row;
    }
    return $rows;
}

/** RAM per player slot in MB that a game uses now (its saved number or the default). */
function allocation_ram_slot_mb(string $gameKey, ?array $requirementRow): float
{
    $none = placement_effective_demand($gameKey, 0, $requirementRow, 'per_slot')['ram_bytes'];
    $one = placement_effective_demand($gameKey, 1, $requirementRow, 'per_slot')['ram_bytes'];
    return ($one - $none) / 1048576;
}

/**
 * The saved numbers for the RAM (GB) and disk (GB) typed in the review table. The RAM box is what the smallest order
 * ($slots players) needs, so the base RAM is the box minus the per-player part. When the box is smaller than the
 * per-player part, the per-player part shrinks to fit. Returns array(ram_base_mb, ram_slot_mb, disk_gb).
 */
function allocation_requirement_from_boxes(float $ramGb, float $diskGb, float $ramSlotMb, int $slots): array
{
    $slots = max(1, $slots);
    $ramMb = $ramGb * 1024;
    if ($ramSlotMb * $slots > $ramMb) {
        $ramSlotMb = $ramMb / $slots;
    }
    return array(round($ramMb - $ramSlotMb * $slots, 1), round($ramSlotMb, 2), round($diskGb, 1));
}

/** Saves a game's RAM and disk requirement. The game then uses these numbers (mode manual). Other saved fields are left alone. */
function allocation_save_requirement(mysqli $db, string $prefix, int $homeCfgId, array $numbers): void
{
    catalog_admin_run(
        $db,
        "INSERT INTO `{$prefix}placement_requirements` (home_cfg_id, mode, ram_base_mb, ram_slot_mb, ram_max_mb, disk_gb, updated_at)
         VALUES (?, 'manual', ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE mode = 'manual', ram_base_mb = VALUES(ram_base_mb), ram_slot_mb = VALUES(ram_slot_mb),
            ram_max_mb = VALUES(ram_max_mb), disk_gb = VALUES(disk_gb), updated_at = VALUES(updated_at)",
        'iddddi',
        array($homeCfgId, $numbers[0], $numbers[1], $numbers[3] ?? null, $numbers[2], time())
    );
}

/* ---------------------------------------------------------------------------
   Working out the result
--------------------------------------------------------------------------- */

/**
 * The answer for one game on one agent. $limitRows is allocation_all_limit_rows(), $requirementRows
 * allocation_all_requirement_rows(). Same maths as an order gets.
 */
function allocation_decide_pair(?array $sample, array $held, string $gameKey, int $homeCfgId, int $agentId, int $slots,
    array $requirementRows, array $limitRows, array $global, int $now): array
{
    $demand = placement_effective_demand($gameKey, $slots, $requirementRows[$homeCfgId] ?? null, 'per_slot');
    $limits = placement_resolve_limits($global, $limitRows[$agentId] ?? null);
    return placement_allocation_decide($sample, $demand, $held, $limits, $now);
}

/**
 * One entry for each game that is sold on each agent: game, agent, location, slots used for the check, OS problem and the decision.
 * With $onlyAgent only that agent is looked at.
 */
function allocation_pairs(mysqli $db, string $prefix, ?int $now = null, int $onlyAgent = 0): array
{
    $now = $now === null ? time() : $now;
    $global = storefront_load_headroom($db, $prefix);
    $limitRows = allocation_all_limit_rows($db, $prefix);
    $requirementRows = allocation_all_requirement_rows($db, $prefix);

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

    $sql = "SELECT ch.home_cfg_id, ch.game_key, ch.game_name, ch.home_cfg_file, co.remote_server_id, co.slot_min_qty
            FROM `{$prefix}config_homes` ch JOIN `{$prefix}catalog_offer` co ON co.home_cfg_id = ch.home_cfg_id
            WHERE co.enabled = 1 ORDER BY ch.game_name";
    $pairs = array();
    foreach (catalog_admin_rows($db, $sql) as $row) {
        $agentId = (int)$row['remote_server_id'];
        if (!isset($agents[$agentId])) {
            continue;
        }
        $agent = $agents[$agentId];
        $slots = max(1, (int)$row['slot_min_qty']); // the smallest order decides general availability
        $homeCfgId = (int)$row['home_cfg_id'];
        $pairs[] = array(
            'home_cfg_id' => $homeCfgId, 'game_name' => (string)$row['game_name'], 'game_key' => (string)$row['game_key'],
            'agent_id' => $agentId, 'agent_name' => (string)$agent['remote_server_name'],
            'location' => (string)($agent['city_name'] ?? ''), 'slots' => $slots,
            'os_reason' => catalog_offer_os_reason(array('home_cfg_file' => $row['home_cfg_file'], 'server_os' => $agent['server_os'])),
            'decision' => allocation_decide_pair($readings[$agentId]['sample'], $readings[$agentId]['held'], (string)$row['game_key'],
                $homeCfgId, $agentId, $slots, $requirementRows, $limitRows, $global, $now),
        );
    }
    return $pairs;
}
