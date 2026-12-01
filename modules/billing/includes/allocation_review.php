<?php
/**
 * The review table of the Game Catalog: what to show and how to save it. No HTML here (see allocation_view.php).
 *
 * A game is in the table while it has a pending restriction, which means it does not fit one of the servers it is
 * ticked on. Each row has the game's RAM and disk (GB), the servers whose OS the game's XML supports, and a check mark.
 * Accepting a row saves the RAM and disk as the game's requirement, saves the ticked servers (the same data as the game
 * page's "Available on" list), looks at availability again, and accepts what still does not fit. Ticking a server never
 * overrides RAM or disk: a game that does not fit stays Unavailable on the order page.
 */
require_once __DIR__ . '/allocation_alerts.php';
require_once __DIR__ . '/allocation_measured.php';

/** The smallest slot count among a game's enabled offers (at least 1): the order size the restriction check uses. */
function allocation_game_min_slots(array $offers): int
{
    $slots = array();
    foreach ($offers as $offer) {
        if ((int)$offer['enabled'] === 1) {
            $slots[] = max(1, (int)$offer['slot_min_qty']);
        }
    }
    return $slots ? min($slots) : 1;
}

/** Pending game restrictions as home_cfg_id => agent id => first reason in words. */
function allocation_pending_reasons(mysqli $db, string $prefix): array
{
    $pending = array();
    foreach (allocation_alert_rows($db, $prefix) as $row) {
        if ((int)$row['home_cfg_id'] > 0 && $row['reason_code'] === 'resources' && $row['state'] === 'pending') {
            $detail = json_decode((string)$row['details_json'], true);
            $pending[(int)$row['home_cfg_id']][(int)$row['remote_server_id']] = (string)($detail['decision']['reasons'][0] ?? 'does not fit');
        }
    }
    return $pending;
}

/**
 * The rows of the review table, one per game with a pending restriction:
 * home_cfg_id, game_name, ram_gb, disk_gb, seen_ram (text or ''), servers (list of agent_id, name, location, ticked,
 * reason (why it does not fit, or ''), cpu_seen (percent or null)).
 */
function allocation_review_rows(mysqli $db, string $prefix, int $now): array
{
    $pending = allocation_pending_reasons($db, $prefix);
    if (!$pending) {
        return array();
    }
    $ids = implode(',', array_map('intval', array_keys($pending)));
    $games = catalog_admin_rows($db, "SELECT home_cfg_id, game_key, game_name, home_cfg_file FROM `{$prefix}config_homes`
        WHERE home_cfg_id IN ({$ids}) ORDER BY game_name");
    $offersByGame = catalog_admin_offers_for_games($db, $prefix, array_keys($pending));
    $requirements = allocation_all_requirement_rows($db, $prefix);
    $seenRam = measured_seen_ram_by_game($db, $prefix, $now);
    $cpuSeen = array();

    $rows = array();
    foreach ($games as $game) {
        $homeCfgId = (int)$game['home_cfg_id'];
        $offers = $offersByGame[$homeCfgId] ?? array();
        $demand = placement_effective_demand((string)$game['game_key'], allocation_game_min_slots($offers),
            $requirements[$homeCfgId] ?? null, $requirements[0] ?? null);
        $gameOs = catalog_game_os_list((string)$game['home_cfg_file']);
        $servers = array();
        foreach (catalog_admin_agents($db, $prefix) as $agent) {
            $agentId = (int)$agent['remote_server_id'];
            if (!catalog_os_matches($gameOs, (string)$agent['server_os'])) {
                continue; // the game's XML does not support this server's OS: not listed
            }
            if (!array_key_exists($agentId, $cpuSeen)) {
                $cpuSeen[$agentId] = placement_load_sample($db, $prefix, $agentId)['cpu_pct'] ?? null;
            }
            $servers[] = array('agent_id' => $agentId, 'name' => (string)$agent['remote_server_name'],
                'location' => (string)($agent['city_name'] ?? ''),
                'ticked' => isset($offers[$agentId]) && (int)$offers[$agentId]['enabled'] === 1,
                'reason' => (string)($pending[$homeCfgId][$agentId] ?? ''), 'cpu_seen' => $cpuSeen[$agentId]);
        }
        $rows[] = array('home_cfg_id' => $homeCfgId, 'game_name' => (string)$game['game_name'],
            'ram_gb' => $demand['ram_bytes'] / 1073741824, 'disk_gb' => $demand['disk_bytes'] / 1073741824,
            'seen_ram' => isset($seenRam[$game['game_key']]) ? measured_gb_text($seenRam[$game['game_key']]) : '',
            'servers' => $servers);
    }
    return $rows;
}

/** A positive GB number from a text box, or null when it is not one (0.1 to 100000). */
function allocation_parse_gb($raw): ?float
{
    $raw = trim(str_replace(',', '.', (string)$raw));
    if (!is_numeric($raw) || (float)$raw < 0.1 || (float)$raw > 100000) {
        return null;
    }
    return (float)$raw;
}

/**
 * Reads the rows to accept from the review form: "ram[<game>]", "disk[<game>]" and "servers[<game>][]" (agent ids).
 * Returns array(rows, error). rows is home_cfg_id => array(ram_gb, disk_gb, servers).
 */
function allocation_read_review(array $post, array $homeCfgIds): array
{
    $rows = array();
    foreach ($homeCfgIds as $homeCfgId) {
        $homeCfgId = (int)$homeCfgId;
        $ram = allocation_parse_gb($post['ram'][$homeCfgId] ?? '');
        $disk = allocation_parse_gb($post['disk'][$homeCfgId] ?? '');
        if ($ram === null || $disk === null) {
            return array(array(), 'RAM and Disk must be numbers of 0.1 GB or more (game #' . $homeCfgId . ').');
        }
        $rows[$homeCfgId] = array('ram_gb' => $ram, 'disk_gb' => $disk,
            'servers' => array_values(array_unique(array_map('intval', (array)($post['servers'][$homeCfgId] ?? array())))));
    }
    return array($rows, '');
}

/** Saves one row: the game's RAM and disk requirement and its servers. The caller has a transaction open. */
function allocation_review_save_row(mysqli $db, string $prefix, int $homeCfgId, array $row, array $allAgentIds): void
{
    $game = catalog_admin_game($db, $prefix, $homeCfgId);
    if ($game === null) {
        throw new RuntimeException('Game #' . $homeCfgId . ' was not found.');
    }
    $requirements = allocation_all_requirement_rows($db, $prefix);
    $slots = allocation_game_min_slots(catalog_admin_offers($db, $prefix, $homeCfgId));
    $slotMb = allocation_ram_slot_mb((string)$game['game_key'], $requirements[$homeCfgId] ?? null, $requirements[0] ?? null);
    allocation_save_requirement($db, $prefix, $homeCfgId, allocation_requirement_from_boxes($row['ram_gb'], $row['disk_gb'], $slotMb, $slots));
    catalog_admin_set_servers($db, $prefix, $homeCfgId, $row['servers'], $allAgentIds);
}

/**
 * Accepts rows (from allocation_read_review): saves them all or none, looks at availability again, and accepts the
 * restrictions that remain. Returns an error text or ''.
 */
function allocation_review_accept(mysqli $db, string $prefix, array $rows, int $userId): string
{
    $allAgentIds = array_map(function ($agent) {
        return (int)$agent['remote_server_id'];
    }, catalog_admin_agents($db, $prefix));
    $db->begin_transaction();
    try {
        foreach ($rows as $homeCfgId => $row) {
            allocation_review_save_row($db, $prefix, (int)$homeCfgId, $row, $allAgentIds);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        return 'Nothing was saved: ' . $e->getMessage();
    }
    allocation_recheck($db, $prefix); // games that now fit are resolved; a newly ticked server that does not fit is found
    foreach (array_keys($rows) as $homeCfgId) {
        allocation_alert_accept_game($db, $prefix, (int)$homeCfgId, $userId);
    }
    return '';
}
