<?php
/**
 * Assign Prices in the database: loads what price_assign.php needs, and saves the ticked changes.
 * Only catalog_offer, catalog_tier and price_change_log are written. Orders, subscriptions and invoices are never touched.
 */
require_once __DIR__ . '/price_assign.php';
require_once __DIR__ . '/price_group_store.php';
require_once __DIR__ . '/cost_store.php';
require_once __DIR__ . '/allocation_admin.php';
require_once __DIR__ . '/competitor_prices.php';
require_once __DIR__ . '/order_options.php';
require_once dirname(__DIR__, 3) . '/includes/capacity_calc.php';

/** The game rows (config_homes + catalog_game) for some ids, keyed by home_cfg_id. */
function price_assign_game_rows(mysqli $db, string $prefix, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) {
        return array();
    }
    $rows = array();
    foreach (catalog_admin_rows(
        $db,
        "SELECT ch.home_cfg_id, ch.game_name, ch.game_key, ch.home_cfg_file, COALESCE(NULLIF(cg.display_name, ''), ch.game_name) AS shown
         FROM `{$prefix}config_homes` ch LEFT JOIN `{$prefix}catalog_game` cg ON cg.home_cfg_id = ch.home_cfg_id
         WHERE ch.home_cfg_id IN (" . implode(',', $ids) . ') ORDER BY ch.game_name'
    ) as $row) {
        $rows[(int)$row['home_cfg_id']] = $row;
    }
    return $rows;
}

/** For each game, field => the price Assign Prices saved last (the newest log row wins). */
function price_assign_last_assigned(mysqli $db, string $prefix, array $ids): array
{
    $out = array();
    if (!$ids) {
        return $out;
    }
    foreach (catalog_admin_rows($db, "SELECT home_cfg_id, field, new_value FROM `{$prefix}price_change_log` WHERE home_cfg_id IN (" . implode(',', array_map('intval', $ids)) . ') ORDER BY change_id') as $row) {
        $out[(int)$row['home_cfg_id']][(string)$row['field']] = (float)$row['new_value'];
    }
    return $out;
}

/** The stored competitor rows of each game as home_cfg_id => rows (in the shape competitor_range() reads). */
function price_assign_competitor_rows(mysqli $db, string $prefix, array $ids): array
{
    $out = array();
    if (!$ids) {
        return $out;
    }
    foreach (catalog_admin_rows($db, "SELECT * FROM `{$prefix}competitor_price` WHERE home_cfg_id IN (" . implode(',', array_map('intval', $ids)) . ')') as $row) {
        $out[(int)$row['home_cfg_id']][] = array('hoster' => $row['provider'], 'price' => (float)$row['price'], 'currency' => $row['currency'],
            'per' => $row['per'], 'platform' => $row['platform'], 'period' => $row['period'], 'slots_min' => (int)$row['slots_min'], 'slots_max' => (int)$row['slots_max']);
    }
    return $out;
}

/**
 * A function that gives the estimated monthly hosting cost of one server of a game on an offer's agent, or null when
 * the agent has no cost or its capacity is unknown. Cost = agent total / (capacity x occupancy), the phase 4 rule.
 * Machines are looked up once per agent.
 */
function price_assign_cost_function(mysqli $db, string $prefix, array $gameRow, array $settings, array $rows): callable
{
    $machines = array();
    $agents = array();
    foreach (catalog_admin_agents($db, $prefix) as $agent) {
        $agents[(int)$agent['remote_server_id']] = $agent;
    }
    $capacitySettings = capacity_settings(price_assign_headroom($db, $prefix));
    $mainThread = price_assign_main_thread((string)$gameRow['game_key']);
    $osList = catalog_game_os_list((string)$gameRow['home_cfg_file']);
    return function (array $offer, int $slots) use ($db, $prefix, $gameRow, $settings, $rows, &$machines, $agents, $capacitySettings, $mainThread, $osList): ?float {
        $agentId = (int)$offer['remote_server_id'];
        if (!isset($agents[$agentId])) {
            return null;
        }
        $costs = cost_store_agent_costs($db, $prefix, $agentId);
        $total = cost_model_agent_total($costs);
        if ($total === null) {
            return null;
        }
        if (!isset($machines[$agentId])) {
            $sample = placement_load_sample($db, $prefix, $agentId);
            $machines[$agentId] = capacity_machine_from_agent($agents[$agentId], $sample, price_assign_inventory($db, $prefix, $agentId), null);
        }
        $homeId = (int)$gameRow['home_cfg_id'];
        $demand = placement_effective_demand((string)$gameRow['game_key'], $slots, $rows['manual'][$homeId] ?? null, $rows['manual'][0] ?? null, $rows['measured'][$homeId] ?? null);
        $result = capacity_theoretical(array('machine' => $machines[$agentId], 'profile' => capacity_profile_from_demand($demand, $mainThread, $osList),
            'players' => $slots, 'settings' => $capacitySettings));
        $occupancy = ($costs['occupancy_pct'] ?? null) !== null ? (float)$costs['occupancy_pct'] : (float)$settings['occupancy_pct'];
        $per = cost_model_cost_per_instance($total, $result['instances'] === null ? null : (int)$result['instances'], $occupancy);
        return $per['status'] === 'ok' ? $per['cost'] : null;
    };
}

function price_assign_headroom(mysqli $db, string $prefix): array
{
    $headroom = storefront_load_headroom($db, $prefix);
    return array('headroom_cpu_pct' => $headroom['cpu'], 'headroom_ram_pct' => $headroom['ram'], 'headroom_disk_pct' => $headroom['disk']);
}

/** The share of CPU work on one thread for a game (dataset family), used by the capacity rules. */
function price_assign_main_thread(string $gameKey): float
{
    $family = placement_game_family($gameKey);
    return (float)($family === null ? game_profiles_dataset()['general']['main_thread'] : placement_guess_families()[$family]['main_thread']);
}

function price_assign_inventory(mysqli $db, string $prefix, int $agentId): ?array
{
    require_once dirname(__DIR__, 3) . '/includes/agent_inventory.php';
    try {
        $row = agent_inventory_latest($db, $prefix, $agentId);
    } catch (Throwable $e) {
        return null;
    }
    return $row === null ? null : $row['inventory'];
}

/** Loads everything price_assign_changes() needs for these games. Returns home_cfg_id => game array. */
function price_assign_load_games(mysqli $db, string $prefix, array $ids): array
{
    $gameRows = price_assign_game_rows($db, $prefix, $ids);
    $ids = array_keys($gameRows);
    $offersByGame = catalog_admin_offers_for_games($db, $prefix, $ids);
    $offerIds = array();
    foreach ($offersByGame as $offers) {
        foreach ($offers as $offer) {
            $offerIds[] = (int)$offer['offer_id'];
        }
    }
    $tiers = catalog_admin_tiers($db, $prefix, $offerIds);
    $groups = price_group_store_groups($db, $prefix);
    $assignments = price_group_store_assignments($db, $prefix);
    $rows = array('manual' => allocation_all_requirement_rows($db, $prefix), 'measured' => allocation_all_measured_rows($db, $prefix));
    $last = price_assign_last_assigned($db, $prefix, $ids);
    $competitors = price_assign_competitor_rows($db, $prefix, $ids);
    $discount = order_period_discount_pct(order_period_discounts($db, $prefix), 12);

    $games = array();
    foreach ($gameRows as $id => $row) {
        $key = (string)$row['game_key'];
        $demand = price_group_demand_of_game($key, $rows['manual'][$id] ?? null, $rows['manual'][0] ?? null, $rows['measured'][$id] ?? null);
        $found = price_group_for_game($key, $demand, $groups, $assignments);
        $settings = cost_model_effective_values(cost_store_layers($db, $prefix, $key, price_group_layer($found['group'])));
        $offers = array_values($offersByGame[$id] ?? array());
        usort($offers, function ($a, $b) {
            return (int)$a['remote_server_id'] <=> (int)$b['remote_server_id'];
        });
        foreach ($offers as $index => $offer) {
            $offers[$index]['tiers'] = $tiers[(int)$offer['offer_id']] ?? array();
        }
        $games[$id] = array(
            'home_cfg_id' => $id,
            'name' => (string)$row['shown'],
            'game_key' => $key,
            'config_ok' => (string)$row['home_cfg_file'] !== '' && is_file(dirname(__DIR__, 2) . '/config_games/server_configs/' . basename((string)$row['home_cfg_file'])),
            'group' => $found['group'],
            'group_manual' => $found['manual'],
            'settings' => $settings,
            'offers' => $offers,
            'last_assigned' => $last[$id] ?? array(),
            'competitor' => isset($competitors[$id]) ? competitor_range($competitors[$id]) : null,
            'discount_pct' => $discount,
            'cost_for' => price_assign_cost_function($db, $prefix, $row, $settings, $rows),
        );
    }
    return $games;
}

/** The proposed changes of these games under an overwrite mode, in game order. */
function price_assign_preview(mysqli $db, string $prefix, array $ids, string $mode): array
{
    $changes = array();
    foreach (price_assign_load_games($db, $prefix, $ids) as $game) {
        $changes = array_merge($changes, price_assign_changes($game, $mode));
    }
    return $changes;
}

/** Writes one ticked change on every offer of the game, and logs it. $newValue is the proposed number. */
function price_assign_write(mysqli $db, string $prefix, array $game, string $field, float $newValue, string $batch, string $admin, string $reason): void
{
    foreach ($game['offers'] as $offer) {
        $old = price_assign_existing($offer, $field);
        $id = (int)$offer['offer_id'];
        $p = catalog_period_prices($newValue);
        if ($field === 'per_slot') {
            catalog_admin_run($db, "UPDATE `{$prefix}catalog_offer` SET per_slot_price_daily = ?, per_slot_price_monthly = ?, per_slot_price_year = ?, updated_at = NOW() WHERE offer_id = ?", 'dddi', array($p['daily'], $p['monthly'], $p['year'], $id));
        } elseif ($field === 'base_slots') {
            catalog_admin_run($db, "UPDATE `{$prefix}catalog_offer` SET base_slots = ?, updated_at = NOW() WHERE offer_id = ?", 'ii', array((int)$newValue, $id));
        } elseif ($field === 'base_price') {
            catalog_admin_run($db, "UPDATE `{$prefix}catalog_offer` SET base_price_daily = ?, base_price_monthly = ?, base_price_year = ?, updated_at = NOW() WHERE offer_id = ?", 'dddi', array($p['daily'], $p['monthly'], $p['year'], $id));
        } elseif ($field === 'extra_price') {
            catalog_admin_run($db, "UPDATE `{$prefix}catalog_offer` SET extra_price_per_slot_daily = ?, extra_price_per_slot_monthly = ?, extra_price_per_slot_year = ?, updated_at = NOW() WHERE offer_id = ?", 'dddi', array($p['daily'], $p['monthly'], $p['year'], $id));
        } else {
            $tier = substr($field, 5);
            $slots = (int)($offer['tiers'][$tier]['slot_count'] ?? catalog_default_tier_slots(max(1, (int)$offer['slot_max_qty']))[$tier]);
            catalog_admin_run(
                $db,
                "INSERT INTO `{$prefix}catalog_tier` (offer_id, tier_key, slot_count, price_daily, price_monthly, price_year) VALUES (?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE price_daily = VALUES(price_daily), price_monthly = VALUES(price_monthly), price_year = VALUES(price_year)",
                'isiddd',
                array($id, $tier, $slots, $p['daily'], $p['monthly'], $p['year'])
            );
        }
        catalog_admin_run(
            $db,
            "INSERT INTO `{$prefix}price_change_log` (batch, changed_at, admin_user, home_cfg_id, remote_server_id, field, old_value, new_value, reason) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
            'sisiissss',
            array($batch, time(), $admin, (int)$game['home_cfg_id'], (int)$offer['remote_server_id'], $field, (string)$old, (string)$newValue, substr($reason, 0, 200))
        );
    }
}

/**
 * Applies the ticked changes of a posted review form. Everything is built again from the current data inside one
 * transaction (server-side validation): blocked, unchanged, unknown and stale changes are rejected, and nothing is
 * written for them. Returns array(applied => count, rejected => list of texts, error => text).
 */
function price_assign_apply(mysqli $db, string $prefix, array $post, string $admin): array
{
    $read = bulk_read_post($post);
    $mode = price_assign_mode_name((string)($post['mode'] ?? 'missing'));
    $result = array('applied' => 0, 'rejected' => array(), 'error' => '');
    if (!$read['ids']) {
        $result['error'] = 'No games were selected.';
        return $result;
    }
    $batch = substr(bin2hex(random_bytes(8)), 0, 16);
    try {
        $db->begin_transaction();
        $games = price_assign_load_games($db, $prefix, $read['ids']);
        $fresh = array();
        foreach ($games as $game) {
            $fresh = array_merge($fresh, price_assign_changes($game, $mode));
        }
        $checked = bulk_validate_selection($read['keys'], $read['seen'], $fresh);
        foreach ($checked['apply'] as $change) {
            $field = substr($change['key'], strpos($change['key'], '|') + 1);
            $fieldKey = array_search($field, price_assign_fields(), true);
            price_assign_write($db, $prefix, $games[$change['record_id']], (string)$fieldKey, (float)$change['proposed'], $batch, $admin, $change['reason']);
            $result['applied']++;
        }
        foreach ($checked['rejected'] as $key => $why) {
            $result['rejected'][] = $key . ': ' . $why;
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        return array('applied' => 0, 'rejected' => array(), 'error' => 'Nothing was saved: ' . $e->getMessage());
    }
    return $result;
}
